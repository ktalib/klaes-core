<?php

namespace App\Console\Commands;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Services\Survey\PlottingLayers;
use App\Services\Survey\PolygonMeasures;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;

/**
 * The Kano GIS parcels (storage/app/gis-tiles/kano_gis_tables.sqlite, 41,180) into the general e-Charting layer's Plots as
 * its starting plots (user 2026-11-29: "ok import"): each gets a Plot ID at once, so KADCA buildings can be drawn in them;
 * the back-digitising unit corrects them over time.
 *
 *  - Only the plot fields the e-Charting Plots have (plot no., block, TP plan, layout, district, LGA, surveyed / drawn /
 *    checked / passed by, sheets, controls, land use, street, house no., file nos.). No owner, contact or document data.
 *  - A multi-part parcel: each part its own plot with the same details (nothing lost). A GeometryCollection: its polygons.
 *    Lines and empty shapes are skipped and listed.
 *  - Area (m², ha) from the shape, as KLAES works it out. SheetID stays blank (the parcels carry no metric sheet id).
 *  - Plots only: no corner points or lines (they can be made later).
 *  - Marked created_by_name "Kano GIS import" and _gis_fid (the parcel's fid): a second run skips what is in; --undo
 *    soft-deletes the imported plots (deleted_at), never anything else.
 *  - Written in chunks of 200, each its own short transaction (klas has no snapshot isolation: no long write lock).
 *  - Since 2026-11-30 (migration 2026_11_30_120000) they live in their own layer "Kano GIS Plots" (layer_kind gis_plots),
 *    not in e-Charting, so the plots charted in KLAES number from 1; this command reads and writes that layer.
 */
class ImportGisPlots extends Command
{
    protected $signature = 'survey:import-gis-plots {--dry-run : Count and check only, write nothing} {--limit=0 : At most this many parcels} {--undo : Soft-delete the imported plots}';

    protected $description = 'Import the Kano GIS parcels into the general e-Charting layer as its starting plots';

    public const BY = 'Kano GIS import';

    /** Parcel column => e-Charting Plots field (same name unless given). */
    private const MAP = [
        'plotNo' => 'plotNo', 'mlsfNo' => 'mlsfNo', 'kangisFileNo' => 'kangisFileNo', 'blockNo' => 'blockNo', 'approvedPlanNo' => 'approvedPlanNo',
        'plotYearCreated' => 'plotYearCreated', 'beaconControlName' => 'beaconControlName', 'beaconControlX' => 'beaconControlX', 'beaconControlY' => 'beaconControlY',
        'townshipControlName' => 'townshipControlName', 'townshipX' => 'townshipX', 'townshipY' => 'townshipY', 'metricSheetIndex' => 'metricSheetIndex',
        'metricSheetNo' => 'metricSheetNo', 'imperialSheet' => 'imperialSheet', 'imperialSheetNo' => 'imperialSheetNo', 'districtName' => 'districtName',
        'lgaName' => 'lgaName', 'landUse' => 'landUse', 'streetName' => 'streetName', 'houseNo' => 'houseNo', 'tpPlanNo' => 'TPPlanNo',
        'surveyedBy' => 'SurveyedBy', 'drawnBy' => 'DrawnBy', 'checkedBy' => 'CheckedBy', 'passedBy' => 'PassedBy', 'layoutName' => 'LayoutName', 'scaleTo' => 'Scale',
    ];

    public function handle(PlottingLayers $plotting): int
    {
        $part = Layer::layerKindInstalled() ? Layer::query()->where('layer_kind', Layer::GIS_PLOTS)->orderBy('id')->first() : null;
        if (! $part) {
            $parent = Layer::query()->where('is_general', 1)->where('geometry_type', Layer::CHARTING)->whereNull('parent_id')->orderBy('id')->first();
            $part = $parent ? Layer::query()->where('parent_id', $parent->id)->where('plotting_role', 'polygon')->first() : null;
        }
        if (! $part) { $this->error('There is no Kano GIS Plots layer and no general e-Charting layer.'); return 1; }
        $db = DB::connection('sqlsrv');

        if ($this->option('undo')) {
            $n = $db->table('survey_layer_features')->where('survey_feature_layer_id', $part->id)->where('created_by_name', self::BY)->whereNull('deleted_at')->update(['deleted_at' => now()]);
            Log::warning('Kano GIS plots import undone (soft-deleted)', ['layer' => $part->id, 'plots' => $n]);
            $this->info("{$n} imported plot(s) soft-deleted in {$part->name}.");
            return 0;
        }

        $src = storage_path('app/gis-tiles/kano_gis_tables.sqlite');
        if (! is_file($src)) { $this->error("No $src."); return 1; }
        $pdo = new PDO('sqlite:' . $src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $fields = collect((array) $part->fields)->keyBy('name');
        $have = $db->table('survey_layer_features')->where('survey_feature_layer_id', $part->id)->where('created_by_name', self::BY)
            ->selectRaw("JSON_VALUE(attribute_values, '$._gis_fid') AS fid")->pluck('fid')->map(fn ($x) => (int) $x)->flip()->all();

        $dry = (bool) $this->option('dry-run');
        $limit = (int) $this->option('limit');
        $stats = ['parcels' => 0, 'already' => 0, 'plots' => 0, 'split' => 0, 'collections' => 0, 'blanked' => 0];
        $skipped = [];
        $blankBy = [];
        $rows = [];
        $now = now();
        $flush = function () use (&$rows, $db, $dry) {
            if (! $rows || $dry) { $rows = []; return; }
            $db->transaction(function () use (&$rows, $db) {
                if (Feature::oidInstalled()) foreach (Feature::nextOids((int) $rows[0]['survey_feature_layer_id'], count($rows)) as $i => $oid) $rows[$i]['oid'] = $oid;
                $db->table('survey_layer_features')->insert($rows);
            });
            $rows = [];
        };
        $cols = implode(', ', array_map(fn ($c) => '"' . $c . '"', array_keys(self::MAP)));
        $bar = $this->output->createProgressBar($limit ?: 41180);
        foreach ($pdo->query("SELECT fid, geom, $cols FROM parcels ORDER BY fid", PDO::FETCH_ASSOC) as $p) {
            if ($limit && $stats['parcels'] >= $limit) break;
            $stats['parcels']++;
            $bar->advance();
            $fid = (int) $p['fid'];
            if (isset($have[$fid])) { $stats['already']++; continue; }
            $polys = $this->polygons(json_decode((string) $p['geom'], true) ?: [], $stats);
            if (! $polys) { $skipped[] = $fid; continue; }
            if (count($polys) > 1) $stats['split']++;
            $base = ['_gis_fid' => $fid];
            foreach (self::MAP as $col => $field) {
                if (! $fields->has($field)) continue;
                $v = is_string($p[$col]) ? trim($p[$col]) : $p[$col];
                if ($v === '' || $v === null || (is_string($v) && strcasecmp($v, '<Null>') === 0)) continue;
                // Light cleaning only: a number written with its unit ("16669.31m"), a scale inside words ("1CM TO 5 METERS
                // OR 1:500"). Anything else that does not fit is left blank and counted (the parcel table keeps it).
                if ($fields[$field]['type'] === 'decimal' && is_string($v) && preg_match('/^(-?\d+(?:\.\d+)?)\s*m$/i', $v, $mm)) $v = $mm[1];
                if ($field === 'Scale' && is_string($v) && mb_strlen($v) > (int) ($fields[$field]['length'] ?? 20) && preg_match('/1\s*:\s*[\d,]+/', $v, $mm)) $v = str_replace(' ', '', $mm[0]);
                [$val, $err] = $plotting->value($fields[$field], $v);
                if ($err) { $stats['blanked']++; $blankBy[$field][] = mb_substr((string) $v, 0, 40); continue; }
                $base[$field] = $val;
            }
            if ($fields->has('plot_no') && isset($base['plotNo'])) $base['plot_no'] = $base['plotNo'];
            foreach ($polys as $g) {
                $m = PolygonMeasures::of($g);
                $vals = $base + ($m ? ['area_sqm' => $m['area_sqm'], 'area_ha' => round($m['area_sqm'] / 10000, 4)] : []);
                $b = Feature::bboxOf($g);
                $rows[] = ['survey_feature_layer_id' => $part->id, 'geometry' => json_encode($g), 'attribute_values' => json_encode($vals),
                    'created_by_name' => self::BY, 'created_at' => $now, 'updated_at' => $now,
                    'bbox_w' => $b[0], 'bbox_s' => $b[1], 'bbox_e' => $b[2], 'bbox_n' => $b[3]];
                $stats['plots']++;
                if (count($rows) >= 180) $flush();   // 11 columns: under SQL Server's 2,100 parameters
            }
        }
        $flush();
        $bar->finish();
        $this->newLine();
        $this->table(['', 'count'], collect($stats + ['skipped (not a polygon)' => count($skipped)])->map(fn ($v, $k) => [$k, $v])->values()->all());
        if ($skipped) $this->line('Skipped parcel fids: ' . implode(', ', $skipped));
        foreach ($blankBy as $f => $vs) $this->line("Left blank, did not fit {$f}: " . count($vs) . ' (e.g. ' . implode(' | ', array_slice(array_unique($vs), 0, 4)) . ')');
        if (! $dry) {
            $file = storage_path('app/maintenance/gis_plots_import_' . now()->format('Ymd_His') . '.json');
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, json_encode(['layer' => $part->id, 'by' => self::BY, 'stats' => $stats, 'skipped_fids' => $skipped, 'blank_by_field' => array_map('count', $blankBy), 'at' => (string) $now], JSON_PRETTY_PRINT));
            Log::info('Kano GIS plots imported into the general e-Charting layer', ['layer' => $part->id] + $stats + ['skipped' => count($skipped)]);
            $this->info("Written to {$part->name}. Report: $file");
        } else {
            $this->warn('Dry run: nothing written.');
        }

        return 0;
    }

    /** The polygons of a parcel's shape: a Polygon, each part of a MultiPolygon, the polygons of a GeometryCollection. */
    private function polygons(array $g, array &$stats): array
    {
        $rings = [];
        $type = $g['type'] ?? null;
        if ($type === 'Polygon') $rings = [$g['coordinates'] ?? []];
        elseif ($type === 'MultiPolygon') $rings = $g['coordinates'] ?? [];
        elseif ($type === 'GeometryCollection') {
            $stats['collections']++;
            foreach ($g['geometries'] ?? [] as $x) {
                if (($x['type'] ?? null) === 'Polygon') $rings[] = $x['coordinates'] ?? [];
                elseif (($x['type'] ?? null) === 'MultiPolygon') foreach ($x['coordinates'] ?? [] as $pp) $rings[] = $pp;
            }
        }
        $out = [];
        foreach ($rings as $poly) {
            $poly = array_values(array_filter((array) $poly, fn ($r) => is_array($r) && count($r) >= 3));
            if (! $poly) continue;
            $poly = array_map(function ($r) {
                $r = array_map(fn ($c) => [round((float) $c[0], 8), round((float) $c[1], 8)], array_values($r));
                if ($r[0] !== $r[count($r) - 1]) $r[] = $r[0];
                return $r;
            }, $poly);
            if (count($poly[0]) < 4) continue;
            $out[] = ['type' => 'Polygon', 'coordinates' => $poly];
        }

        return $out;
    }
}
