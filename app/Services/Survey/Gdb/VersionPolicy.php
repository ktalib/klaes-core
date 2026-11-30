<?php

namespace App\Services\Survey\Gdb;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Who may create versions (user 2026-11-27, set in Configurable Entries > Survey Versions). One of:
 *
 *  - anyone:      anyone signed in, as many as they like (ArcGIS's default; what KLAES did before the setting).
 *  - per_person:  one version at a time per person (a portal surveyor counts as a person): delete it to make another.
 *  - per_plan:    every version belongs to a survey plan (Survey Plan Upload, SPU-…), at most one per plan; named after
 *                 the plan's reference unless a name is typed.
 *  - super_admin: only a Super Admin creates versions.
 *
 * A Super Admin is never limited (they reconcile and post). Replica versions (R_<name>) are not counted and need no
 * plan, but under super_admin only a Super Admin makes a replica either. Stored in KLAES_GDB gdb_settings.
 */
class VersionPolicy
{
    public const KEY = 'versions.create_mode';
    public const DEFAULT_MODE = 'anyone';
    public const MODES = [
        'anyone'      => 'Anyone signed in, any number of versions',
        'per_person'  => 'One version per person',
        'per_plan'    => 'One version per survey plan (SPU-…)',
        'super_admin' => 'Super Admin only',
    ];

    public static function installed(): bool
    {
        static $ok = null;
        try {
            $ok ??= Schema::connection('gdb')->hasTable('gdb_settings') && Schema::connection('gdb')->hasColumn('gdb_versions', 'survey_plan_upload_id');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return $ok;
    }

    public function mode(): string
    {
        if (! self::installed()) {
            return self::DEFAULT_MODE;
        }
        $v = DB::connection('gdb')->table('gdb_settings')->where('key', self::KEY)->value('value');

        return isset(self::MODES[$v]) ? $v : self::DEFAULT_MODE;
    }

    public function save(string $mode, ?int $by): void
    {
        if (! isset(self::MODES[$mode])) {
            throw ValidationException::withMessages(['mode' => 'Choose one of the listed options.']);
        }
        if (! self::installed()) {
            throw ValidationException::withMessages(['mode' => 'The geodatabase settings table is not set up on the server yet.']);
        }
        $db = DB::connection('gdb');
        $row = ['value' => $mode, 'updated_by' => $by, 'updated_at' => now()];
        $db->table('gdb_settings')->where('key', self::KEY)->exists()
            ? $db->table('gdb_settings')->where('key', self::KEY)->update($row)
            : $db->table('gdb_settings')->insert($row + ['key' => self::KEY]);
    }

    /** For Configurable Entries: the setting, who changed it last, and how many versions each rule would touch. */
    public function tabData(): array
    {
        $row = self::installed() ? DB::connection('gdb')->table('gdb_settings')->where('key', self::KEY)->first() : null;
        $by = $row && $row->updated_by ? DB::connection('sqlsrv')->table('users')->where('id', $row->updated_by)->value(DB::raw("CONCAT(first_name, ' ', last_name)")) : null;

        return ['installed' => self::installed(), 'mode' => $this->mode(), 'modes' => self::MODES,
            'updated_at' => $row->updated_at ?? null, 'updated_by' => $by ? trim($by) : null,
            'versions' => self::installed() ? DB::connection('gdb')->table('gdb_versions')->whereNull('deleted_at')->where('id', '<>', Versions::DEFAULT_ID)->count() : 0];
    }

    /**
     * Refuses a new version the setting does not allow. Returns the survey plan the version belongs to (per_plan) as
     * [id, upload_ref], or null. $planRef: the plan's id or its SPU-… reference.
     */
    public function check($user, Versions $vs, $planRef, bool $replica): ?array
    {
        $mode = $this->mode();
        if ($vs->isSuperAdmin($user)) {
            return $mode === 'per_plan' && ! $replica && $planRef !== null && $planRef !== '' ? $this->plan($user, $planRef) : null;
        }
        if ($mode === 'super_admin') {
            throw ValidationException::withMessages(['version' => 'Only a Super Admin creates versions (Configurable Entries > Survey Versions).']);
        }
        if ($replica || $mode === 'anyone') {
            return null;
        }
        if ($mode === 'per_person') {
            $q = DB::connection('gdb')->table('gdb_versions')->whereNull('deleted_at')->where('id', '<>', Versions::DEFAULT_ID)
                ->whereNotIn('id', DB::connection('gdb')->table('gdb_replicas')->select('version_id'));
            Versions::isPortal($user) ? $q->where('owner_portal_account_id', $user->id) : $q->whereNull('owner_portal_account_id')->where('owner_user_id', optional($user)->id);
            if ($have = $q->first()) {
                throw ValidationException::withMessages(['version' => "You already have a version ({$have->name}); one version per person is allowed. Delete it (or have it posted and deleted) before making another."]);
            }

            return null;
        }
        // per_plan
        if ($planRef === null || $planRef === '') {
            throw ValidationException::withMessages(['plan' => 'Each version belongs to a survey plan: choose the plan (SPU-…).']);
        }

        return $this->plan($user, $planRef);
    }

    /** The survey plan (id or SPU-… reference) the person may tie a version to, with no other version on it. */
    private function plan($user, $ref): array
    {
        $q = DB::connection('sqlsrv')->table('survey_plan_uploads')->whereNull('deleted_at');
        ctype_digit((string) $ref) ? $q->where('id', (int) $ref) : $q->whereRaw('UPPER(upload_ref) = ?', [strtoupper(trim((string) $ref))]);
        $p = $q->first(['id', 'upload_ref', 'surveyor_portal_account_id']);
        if (! $p) {
            throw ValidationException::withMessages(['plan' => "No survey plan {$ref}."]);
        }
        if (Versions::isPortal($user)) {
            $accounts = $user->company_id
                ? DB::connection('sqlsrv')->table('surveyor_portal_accounts')->where('company_id', $user->company_id)->pluck('id')->map(fn ($i) => (int) $i)->all()
                : [(int) $user->id];
            if (! in_array((int) $p->surveyor_portal_account_id, $accounts, true)) {
                throw ValidationException::withMessages(['plan' => "{$p->upload_ref} is not one of your company's plans."]);
            }
        }
        $taken = DB::connection('gdb')->table('gdb_versions')->whereNull('deleted_at')->where('survey_plan_upload_id', $p->id)->first();
        if ($taken) {
            throw ValidationException::withMessages(['plan' => "{$p->upload_ref} already has a version ({$taken->owner_name}.{$taken->name}): one version per survey plan."]);
        }

        return [(int) $p->id, $p->upload_ref];
    }

    /** A version name made from a plan reference: SPU-2026-0005 → SPU_2026_0005. */
    public static function nameFor(string $ref): string
    {
        $n = preg_replace('/[^A-Za-z0-9_]/', '_', $ref);

        return preg_match('/^[A-Za-z]/', $n) ? substr($n, 0, 64) : substr('P_' . $n, 0, 64);
    }
}
