<?php

namespace App\Console\Commands;

use App\Models\Survey\SurveyorPortalAccount;
use App\Services\Survey\Gdb\AutoVersions;
use Illuminate\Console\Command;

/**
 * Backfill for CR 02122026 item 11 (user 2026-12-03): a version for every map user who has none yet, staff with a map
 * role (AutoVersions::ROLES) and active portal accounts. New users and role changes get theirs as they are saved.
 */
class SurveyAutoVersions extends Command
{
    protected $signature = 'survey:auto-versions {--dry-run : List who would get a version, make none}';

    protected $description = 'Make each survey map user (map role or active portal account) their own geodatabase version';

    public function handle(AutoVersions $auto): int
    {
        if (! AutoVersions::ready()) {
            $this->error('KLAES_GDB has no gdb_versions.auto_made_at yet: run migration 2026_12_03_130000 first.');

            return self::FAILURE;
        }
        $rows = [];
        $made = 0;
        foreach ($auto->missing() as $h) {
            $portal = $h instanceof SurveyorPortalAccount;
            $name = trim($portal ? (string) $h->name : trim($h->first_name . ' ' . $h->last_name));
            $why = $portal ? 'Portal ' . ($h->isCompany() ? 'company login' : 'surveyor')
                : implode(', ', array_values(array_filter(AutoVersions::ROLES, fn ($r) => in_array(mb_strtolower($r), array_map(fn ($x) => mb_strtolower(trim($x)), explode(',', (string) $h->assign_role)), true))));
            $version = '';
            if (! $this->option('dry-run')) {
                $v = $auto->ensureFor($h);
                $version = $v ? $v->owner_name . '.' . $v->name : '(not made)';
                $made += $v ? 1 : 0;
            } else {
                $version = ($portal ? 'SG_' : '') . strtoupper(preg_replace('/[^A-Za-z0-9_]+/', '_', (string) ($h->username ?: 'user' . $h->id))) . '.' . AutoVersions::versionName($h);
            }
            $rows[] = [$portal ? 'Portal' : 'Staff', $h->id, $h->username, $name, $why, $version];
        }
        $this->table(['Who', 'ID', 'Username', 'Name', 'Why', 'Version'], $rows);
        $this->info($this->option('dry-run') ? count($rows) . ' would get a version (dry run: none made).' : "{$made} version(s) made.");

        return self::SUCCESS;
    }
}
