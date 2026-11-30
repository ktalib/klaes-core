<?php

/**
 * One-off (user, 2026-11-26): File Movement External destinations as offices rows (is_external = 1).
 *
 *   php database/migrations/manual/2026_11_26_file_movement_external_offices.php          preview only
 *   php database/migrations/manual/2026_11_26_file_movement_external_offices.php --apply  insert
 *
 * Groups (offices.department), in the user's order, which office_code keeps:
 *   External · KAMMA (KNUPDA) · <department>   EXT1-KAMMA-dd-uu (uu 00 = the department itself)
 *   External · KADCA (KNUPDA) · <department>   EXT2-KADCA-dd-uu
 *   External · Other MDAs                      EXT3-MDA-nnn (kano_mdas, its KNUPDA row left out)
 * Rows whose office_code already exists are skipped, so it can be run again. The rows to insert are
 * written to storage/app/deleted_records/offices-external-<stamp>.csv first.
 */

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$apply = in_array('--apply', $argv, true);
$db = DB::connection('sqlsrv');

if (!$db->getSchemaBuilder()->hasColumn('offices', 'is_external')) {
    fwrite(STDERR, "Run the migration 2026_11_26_120000_add_is_external_to_offices first.\n");
    exit(1);
}

$bodies = [
    ['EXT1-KAMMA', 'KAM', 'KAMMA (KNUPDA)', [
        'MD Office' => ['Internal Audit Unit', 'Technical Advisory Unit', 'Procurement Unit', 'Communications and Public Relations Unit'],
        'Department of Development Permit' => ['Site Assessment and EIA Review', 'Plan Vetting and Billing', 'Permit Conveyance and Documentation', 'Tele-communications Masts and Fibre Optics'],
        'Department of Urban Planning' => ['Metropolitan Kano Management', 'Urban Centres Management', 'Urban Design', 'Urban Services and Amenities'],
        'Department of Market Planning and Development' => ['Market Design and Development', 'Informal Market Management'],
        'Department of Administration and Finance' => ['Human Resources and General Administration', 'Finance and Accounts', 'Revenue Optimization and Reconciliation', 'Stores and Logistics'],
        'Department of Legal Services' => ['Board Secretariat and Corporate Affairs', 'Legal Advisory, Instruments and Regulations', 'Litigation, Appeals and Prosecution'],
        'Department of GIS and ICT' => ['Charting and Cartography', 'Database Management and Documentation', 'Planning Register, Records and Archive', 'e-Permitting Systems and ICT Infrastructure', 'Research, Statistics and Innovation'],
    ]],
    ['EXT2-KADCA', 'KDC', 'KADCA (KNUPDA)', [
        'MD Office' => ['Internal Audit Unit', 'Technical Advisory Unit', 'Procurement Unit', 'Public Relations Unit'],
        'Department of Development Control' => ['Monitoring and Enforcement', 'Zonal Development Control', 'Land Use Contravention'],
        'Department of Building Construction and Inspection' => ['Building Inspectorate', 'Structural Integrity and Stability', 'Monitoring & Compliance'],
        'Department of Parks and Gardens' => ['Parks Planning and Design', 'Parks Development', 'Parks Maintenance', 'Trees Management', 'Nursery & Landscape Production'],
        'Department of Administration and Finance' => ['Human Resources Management', 'Finance and Accounts', 'General Services'],
        'Department of Legal Services' => ['Legal Advisory', 'Litigation and Prosecution', 'Regulatory Compliance'],
        // "Database & Digital Records" was unindented in the user's paste; taken as a unit.
        'Department of GIS and ICT' => ['GIS and Spatial Data Management', 'ICT Infrastructure', 'Database & Digital Records', 'Research, Planning and Support'],
    ]],
];

$rows = [];
foreach ($bodies as [$prefix, $abbr, $body, $departments]) {
    $d = 0;
    foreach ($departments as $department => $units) {
        $d++;
        $group = 'External · ' . $body . ' · ' . $department;
        $dd = str_pad((string) $d, 2, '0', STR_PAD_LEFT);
        $rows[] = ['office_code' => "{$prefix}-{$dd}-00", 'office_name' => $department, 'office_abbreviation' => "{$abbr}-{$dd}", 'department' => $group];
        foreach (array_values($units) as $u => $unit) {
            $uu = str_pad((string) ($u + 1), 2, '0', STR_PAD_LEFT);
            $rows[] = ['office_code' => "{$prefix}-{$dd}-{$uu}", 'office_name' => $unit, 'office_abbreviation' => "{$abbr}-{$dd}{$uu}", 'department' => $group];
        }
    }
}

// The other MDAs: kano_mdas in its own order; its KNUPDA row is replaced by KAMMA / KADCA above.
$n = 0;
foreach ($db->table('kano_mdas')->where('is_active', 1)->orderBy('sort_order')->orderBy('name')->get(['name']) as $mda) {
    if (stripos($mda->name, 'KNUPDA') !== false) continue;
    $n++;
    $nnn = str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    $rows[] = ['office_code' => "EXT3-MDA-{$nnn}", 'office_name' => $mda->name, 'office_abbreviation' => "MDA-{$nnn}", 'department' => 'External · Other MDAs'];
}

foreach ($rows as $r) {
    if (mb_strlen($r['office_code']) > 20 || mb_strlen($r['office_abbreviation']) > 10 || mb_strlen($r['department']) > 100 || mb_strlen($r['office_name']) > 255) {
        fwrite(STDERR, 'Too long for the offices columns: ' . json_encode($r) . "\n");
        exit(1);
    }
}

$existing = $db->table('offices')->whereIn('office_code', array_column($rows, 'office_code'))->pluck('office_code')->all();
$new = array_values(array_filter($rows, fn ($r) => !in_array($r['office_code'], $existing, true)));
echo count($rows) . ' External offices, ' . count($existing) . ' already there, ' . count($new) . " to insert.\n";
foreach ($new as $r) echo "  {$r['office_code']}  {$r['department']}  >  {$r['office_name']}\n";

if (!$apply || !$new) {
    echo $apply ? "Nothing to insert.\n" : "Preview only. Run with --apply to insert.\n";
    exit(0);
}

$stamp = date('Ymd-His');
$csv = storage_path("app/deleted_records/offices-external-{$stamp}.csv");
@mkdir(dirname($csv), 0775, true);
$fh = fopen($csv, 'w');
fputcsv($fh, array_keys($new[0]));
foreach ($new as $r) fputcsv($fh, $r);
fclose($fh);

$now = now();
$db->transaction(function () use ($db, $new, $now) {
    foreach (array_chunk($new, 50) as $chunk) {
        $db->table('offices')->insert(array_map(fn ($r) => $r + ['is_active' => 1, 'is_external' => 1, 'created_at' => $now, 'updated_at' => $now], $chunk));
    }
});
echo 'Inserted ' . count($new) . " rows. Log: {$csv}\n";
