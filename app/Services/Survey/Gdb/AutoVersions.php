<?php

namespace App\Services\Survey\Gdb;

use App\Models\Survey\SurveyorPortalAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Each map user gets their own version without a Super Admin making it (Change Request 02122026 item 11, user
 * 2026-12-03): "once a survey or cadastral user is created and they have that particular role ... the system should
 * automatically create the version for that user by default. And also ... the users on the portal."
 *
 *  - Staff: an active KLAES user holding one of ROLES (Digital Plotting, e-Charting, the department maps).
 *  - Portal: an active KN-MLPP-SG account (surveyors and company logins).
 *  - One per person: someone who already owns a version (made by hand or by KLAES; replicas don't count) gets none.
 *  - A child of DEFAULT, private, named after the person. The map opens in it by itself (verInit picks their own).
 *  - Losing the role (or the portal account no longer active) keeps the version and its edits; they can't use it
 *    (Versions::canSee / canEdit). Getting the role back opens it again.
 * Made when a user is saved (AppServiceProvider), and for everyone already there by `survey:auto-versions`.
 */
class AutoVersions
{
    /** user_roles modules that open the survey maps (user 2026-12-03, "yes to all"). */
    public const ROLES = [
        'Survey - GIS',              // Digital Plotting
        'Cad - Drawing & Charting',  // e-Charting
        'Cad - 1st Charting Check',  // e-Charting (Preliminary)
        'Cad - GIS',
        'SLTR - GIS',                // SLTR department map
        'ST - GIS',                  // ST department map
        'KANGIS - GIS',              // KANGIS map (2026-12-04)
        'GIS Interface',             // GIS › GIS Interface: its own GIS map (module was "GIS - GIS" until 2026-12-04)
    ];

    /** Staff who hold the map roles but get no version: the Commissioner, Permanent Secretary and Director ICT (user, 2026-12-04). */
    public const EXCLUDED_USERNAMES = ['HC', 'PS', 'DICT'];

    /** The longest name KLAES gives a version or an owner, SG_ not counted (user, 2026-12-04: "it should be 11 characters"). */
    public const NAME_MAX = 11;

    /** False until KLAES_GDB has the versioning tables and the auto_made_at column. */
    public static function ready(): bool
    {
        static $ok = null;
        try {
            $ok ??= Versions::installed() && \Illuminate\Support\Facades\Schema::connection('gdb')->hasColumn('gdb_versions', 'auto_made_at');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return $ok;
    }

    /** Does this person get (and may use) an automatic version? */
    public static function qualifies($holder): bool
    {
        if ($holder instanceof SurveyorPortalAccount) {
            return $holder->isActive();
        }
        if (! $holder instanceof User || ($holder->is_active !== null && (int) $holder->is_active === 0)) {
            return false;
        }
        if (in_array(mb_strtoupper(trim((string) $holder->username)), self::EXCLUDED_USERNAMES, true)) {
            return false;
        }
        $held = array_map(fn ($r) => mb_strtolower(trim($r)), explode(',', (string) $holder->assign_role));
        foreach (self::ROLES as $role) {
            if (in_array(mb_strtolower($role), $held, true)) {
                return true;
            }
        }

        return false;
    }

    /** The version this person already owns (not a replica's), if any. */
    public function existing($holder): ?object
    {
        $q = DB::connection('gdb')->table('gdb_versions')->whereNull('deleted_at')->where('id', '<>', Versions::DEFAULT_ID);
        if ($holder instanceof SurveyorPortalAccount) {
            $q->where('owner_portal_account_id', (int) $holder->id);
        } else {
            $q->whereNull('owner_portal_account_id')->where('owner_user_id', (int) $holder->id);
        }
        if (\Illuminate\Support\Facades\Schema::connection('gdb')->hasTable('gdb_replicas')) {
            $q->whereNotIn('id', DB::connection('gdb')->table('gdb_replicas')->whereNotNull('version_id')->select('version_id'));
        }

        return $q->orderBy('id')->first();
    }

    /** Make this person's version when they qualify and have none. Returns the new version, or null. */
    public function ensureFor($holder): ?object
    {
        if (! self::qualifies($holder) || ! self::ready() || $this->existing($holder)) {
            return null;
        }

        return app(Versions::class)->createAuto($holder, self::versionName($holder));
    }

    /** ensureFor() for a model event: a failure is logged, never stops the user's save. */
    public static function ensureQuietly($holder): void
    {
        try {
            if ($v = app(self::class)->ensureFor($holder)) {
                Log::info('Survey gdb version made automatically', ['version' => $v->id, 'owner' => $v->owner_name]);
            }
        } catch (\Throwable $e) {
            Log::warning('Survey gdb automatic version not made', ['holder' => get_class($holder) . '#' . $holder->id, 'error' => $e->getMessage()]);
        }
    }

    /** Everyone who qualifies and has no version yet (what `survey:auto-versions` makes). */
    public function missing(): array
    {
        $out = [];
        $staff = User::query()->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', '<>', 0))
            ->where(function ($q) {
                foreach (self::ROLES as $role) {
                    $q->orWhere('assign_role', 'like', '%' . $role . '%');
                }
            })->orderBy('id')->get();
        foreach ($staff as $u) {
            if (self::qualifies($u) && ! $this->existing($u)) {
                $out[] = $u;
            }
        }
        foreach (SurveyorPortalAccount::query()->where('status', SurveyorPortalAccount::ACTIVE)->orderBy('id')->get() as $a) {
            if (! $this->existing($a)) {
                $out[] = $a;
            }
        }

        return $out;
    }

    /** The version's name: the person's username, as a version name may be written (letters, digits, _). */
    public static function versionName($holder): string
    {
        $n = self::shortName($holder);
        if (! preg_match('/^[A-Za-z]/', $n)) {
            $n = rtrim(substr('U' . $n, 0, self::NAME_MAX), '_');
        }

        return $n;
    }

    /**
     * A username as a short version / owner name: an e-mail keeps only the part before the @ (portal logins are
     * e-mails), then letters, digits and _ only, upper case, at most NAME_MAX. A longer one keeps its trailing digits
     * (up to 4) and loses letters from the end of the rest, so DEMO_SURVEY60 / DEMO_SURVEY73 stay apart (user, 2026-12-04).
     */
    public static function handle(string $username): string
    {
        $n = trim($username);
        if (str_contains($n, '@')) {
            $n = strstr($n, '@', true);
        }
        $n = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $n), '_'));
        if (strlen($n) <= self::NAME_MAX) {
            return $n;
        }
        $digits = preg_match('/\d{1,4}$/', $n, $m) ? $m[0] : '';
        $head = rtrim(substr($n, 0, strlen($n) - strlen($digits)), '_');

        return rtrim(substr($head, 0, self::NAME_MAX - strlen($digits)), '_') . $digits;
    }

    /**
     * This person's short name (no SG_): handle(), or, when that is already another person's owner name, cut to make
     * room for their account id (JOUTINGS14 taken -> JOUTIN10068).
     */
    public static function shortName($holder): string
    {
        $portal = $holder instanceof SurveyorPortalAccount;
        $n = self::handle((string) ($holder->username ?? $holder->name ?? '')) ?: 'USER' . $holder->id;
        if (self::ready()) {
            $taken = DB::connection('gdb')->table('gdb_versions')->whereNull('deleted_at')->where('owner_name', ($portal ? 'SG_' : '') . $n)
                ->where(fn ($q) => $portal
                    ? $q->whereNull('owner_portal_account_id')->orWhere('owner_portal_account_id', '<>', (int) $holder->id)
                    : $q->whereNotNull('owner_portal_account_id')->orWhereNull('owner_user_id')->orWhere('owner_user_id', '<>', (int) $holder->id))
                ->exists();
            if ($taken) {
                $id = (string) $holder->id;
                $n = rtrim(substr($n, 0, max(1, self::NAME_MAX - strlen($id))), '_') . $id;
            }
        }

        return $n;
    }
}
