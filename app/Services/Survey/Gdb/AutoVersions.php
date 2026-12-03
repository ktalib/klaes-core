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
    ];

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
        $n = preg_replace('/[^A-Za-z0-9_]+/', '_', (string) ($holder->username ?: ('user' . $holder->id)));
        $n = trim((string) $n, '_') ?: 'user' . $holder->id;
        if (! preg_match('/^[A-Za-z]/', $n)) {
            $n = 'U' . $n;
        }

        return mb_substr(strtoupper($n), 0, 64);
    }
}
