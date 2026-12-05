<?php

namespace App\Services\Gis;

use App\Services\Survey\GisAreas;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * GIS › GIS Reports: the GIS dashboard (user, 2026-12-04: "go on with nice gis dashboard, with map or something").
 * Reads the KLAES map's shapes (survey_layer_features) and layers (survey_feature_layers); writes nothing.
 *  - Reference plots are the Kano GIS import (layer_kind gis_plots), kept apart from the work drawn by hand.
 *  - A shape belongs to the department whose dataset holds its layer (a part takes its parent's, GisAreas).
 *  - Attribute tables (geometry 'table') are records, not shapes, and are not counted.
 */
class GisDashboard
{
    public const REFERENCE_KIND = 'gis_plots';
    public const OTHER = 'Other layers';
    public const REFERENCE = 'Reference (Kano GIS)';

    /** Department label => colour, in the order the dashboard shows them. */
    public static function departments(): array
    {
        $colours = ['cadastral' => '#b91c1c', 'survey' => '#0f766e', 'sltr' => '#65a30d', 'st' => '#7c3aed', 'kamma' => '#ea580c',
            'kadca' => '#0891b2', 'pp' => '#dc2626', 'kangis' => '#ca8a04', 'gis' => '#2563eb'];
        $out = [];
        foreach (GisAreas::AREAS as $area => $a) {
            $out[$a['dataset']] = ['area' => $area, 'label' => $a['label'], 'colour' => $colours[$area] ?? '#475569'];
        }
        $out[self::OTHER] = ['area' => null, 'label' => self::OTHER, 'colour' => '#64748b'];

        return $out;
    }

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    /** The department dataset of a shape's layer (its own, else its parent's), as SQL. */
    private const DS_SQL = "COALESCE(NULLIF(l.feature_dataset, ''), NULLIF(p.feature_dataset, ''))";

    /**
     * Hand-drawn shapes (not the reference import, not tables, not deleted), with department and dates filtered.
     * $f: from, to (Y-m-d), dept (dataset name or OTHER).
     */
    private function shapes(array $f)
    {
        $q = $this->db()->table('survey_layer_features as f')
            ->join('survey_feature_layers as l', 'l.id', '=', 'f.survey_feature_layer_id')
            ->leftJoin('survey_feature_layers as p', 'p.id', '=', 'l.parent_id')
            ->whereNull('f.deleted_at')
            ->where('l.geometry_type', '<>', 'table')
            ->whereRaw("COALESCE(l.layer_kind, p.layer_kind, '') <> ?", [self::REFERENCE_KIND]);
        if (! empty($f['from'])) $q->where('f.created_at', '>=', $f['from'] . ' 00:00:00');
        if (! empty($f['to'])) $q->where('f.created_at', '<=', $f['to'] . ' 23:59:59.997');
        if (! empty($f['dept'])) {
            $f['dept'] === self::OTHER
                ? $q->whereRaw(self::DS_SQL . ' IS NULL')
                : $q->whereRaw(self::DS_SQL . ' = ?', [$f['dept']]);
        }

        return $q;
    }

    /** Filters from the request: dates as Y-m-d (to before from is swapped), department only if known. */
    public static function filters(array $in): array
    {
        $date = function ($v) {
            try {
                return $v ? Carbon::parse($v)->format('Y-m-d') : null;
            } catch (\Throwable $e) {
                return null;
            }
        };
        $from = $date($in['from'] ?? null);
        $to = $date($in['to'] ?? null);
        if ($from && $to && $from > $to) [$from, $to] = [$to, $from];
        $dept = $in['dept'] ?? null;

        return ['from' => $from, 'to' => $to, 'dept' => isset(self::departments()[$dept]) ? $dept : null];
    }

    public function cards(array $f): array
    {
        $now = now();
        $count = fn (array $extra) => (int) $this->shapes(array_merge($f, $extra))->count();
        $digitizers = fn (array $extra) => (int) $this->shapes(array_merge($f, $extra))->distinct()->count('f.created_by_name');

        $layers = $this->db()->table('survey_feature_layers')->whereNull('deleted_at')->whereNull('parent_id')
            ->where('geometry_type', '<>', 'table')->where(fn ($q) => $q->whereNull('layer_kind')->orWhere('layer_kind', '<>', self::REFERENCE_KIND))->count();
        $reference = (int) $this->db()->table('survey_layer_features as f')->join('survey_feature_layers as l', 'l.id', '=', 'f.survey_feature_layer_id')
            ->whereNull('f.deleted_at')->where('l.layer_kind', self::REFERENCE_KIND)->count();

        return [
            'shapes' => $count([]),
            'today' => $count(['from' => max($f['from'] ?? '', $now->toDateString()), 'to' => $f['to'] && $f['to'] < $now->toDateString() ? $f['to'] : $now->toDateString()]),
            'week' => $count(['from' => max($f['from'] ?? '', $now->copy()->startOfWeek()->toDateString())]),
            'month' => $count(['from' => max($f['from'] ?? '', $now->copy()->startOfMonth()->toDateString())]),
            'digitizers' => $digitizers([]),
            'digitizers_month' => $digitizers(['from' => max($f['from'] ?? '', $now->copy()->startOfMonth()->toDateString())]),
            'layers' => (int) $layers,
            'reference' => $reference,
            'overlaps' => (int) $this->db()->table('survey_plot_overlap_reports')->count(),
        ];
    }

    /** Shapes per department (label, colour, count, polygons / lines / points). */
    public function byDepartment(array $f): array
    {
        $rows = $this->shapes(array_merge($f, ['dept' => null]))
            ->selectRaw(self::DS_SQL . " AS ds, l.geometry_type AS g, COUNT(*) AS n")
            ->groupByRaw(self::DS_SQL . ', l.geometry_type')->get();
        $deps = self::departments();
        $out = [];
        foreach ($rows as $r) {
            $key = $r->ds && isset($deps[$r->ds]) ? $r->ds : self::OTHER;
            if (! empty($f['dept']) && $f['dept'] !== $key) continue;
            $out[$key] ??= ['dataset' => $key, 'label' => $deps[$key]['label'], 'colour' => $deps[$key]['colour'], 'n' => 0, 'polygon' => 0, 'line' => 0, 'point' => 0];
            $out[$key]['n'] += (int) $r->n;
            $g = in_array($r->g, ['polygon', 'line', 'point'], true) ? $r->g : 'polygon';
            $out[$key][$g] += (int) $r->n;
        }
        uasort($out, fn ($a, $b) => $b['n'] <=> $a['n']);

        return array_values($out);
    }

    /** Shapes per day and department over the range (default: the last 30 days). */
    public function trend(array $f): array
    {
        $to = Carbon::parse($f['to'] ?? now()->toDateString());
        $from = Carbon::parse($f['from'] ?? $to->copy()->subDays(29)->toDateString());
        if ($from->diffInDays($to) > 366) $from = $to->copy()->subDays(366);
        $rows = $this->shapes(array_merge($f, ['from' => $from->toDateString(), 'to' => $to->toDateString()]))
            ->selectRaw('CAST(f.created_at AS date) AS d, ' . self::DS_SQL . ' AS ds, COUNT(*) AS n')
            ->groupByRaw('CAST(f.created_at AS date), ' . self::DS_SQL)->get();
        $deps = self::departments();
        $days = [];
        for ($d = $from->copy(); $d <= $to; $d->addDay()) $days[] = $d->toDateString();
        $series = [];
        foreach ($rows as $r) {
            $key = $r->ds && isset($deps[$r->ds]) ? $r->ds : self::OTHER;
            $series[$key] ??= array_fill_keys($days, 0);
            $day = substr((string) $r->d, 0, 10);
            if (isset($series[$key][$day])) $series[$key][$day] += (int) $r->n;
        }

        return ['days' => $days, 'series' => array_map(fn ($k) => ['name' => $deps[$k]['label'], 'colour' => $deps[$k]['colour'], 'data' => array_values($series[$k])], array_keys($series))];
    }

    /** Digitizing output: one row per person who drew, most shapes first. */
    public function digitizers(array $f): array
    {
        $rows = $this->shapes($f)
            ->selectRaw("COALESCE(NULLIF(f.created_by_name, ''), 'Unknown') AS who,
                COUNT(*) AS n,
                SUM(CASE WHEN l.geometry_type = 'polygon' THEN 1 ELSE 0 END) AS polygons,
                SUM(CASE WHEN l.geometry_type = 'line' THEN 1 ELSE 0 END) AS lines,
                SUM(CASE WHEN l.geometry_type = 'point' THEN 1 ELSE 0 END) AS points,
                COUNT(DISTINCT CAST(f.created_at AS date)) AS days,
                COUNT(DISTINCT l.id) AS layers,
                MIN(f.created_at) AS first_at, MAX(f.created_at) AS last_at,
                MAX(f.portal_account_id) AS portal")
            ->groupByRaw("COALESCE(NULLIF(f.created_by_name, ''), 'Unknown')")
            ->orderByDesc('n')->get();
        $deps = $this->shapes($f)->selectRaw("COALESCE(NULLIF(f.created_by_name, ''), 'Unknown') AS who, " . self::DS_SQL . ' AS ds')
            ->distinct()->get()->groupBy('who');
        $labels = self::departments();

        return $rows->map(fn ($r) => [
            'who' => $r->who,
            'portal' => (bool) $r->portal,
            'n' => (int) $r->n, 'polygons' => (int) $r->polygons, 'lines' => (int) $r->lines, 'points' => (int) $r->points,
            'days' => (int) $r->days, 'layers' => (int) $r->layers,
            'per_day' => $r->days ? round($r->n / $r->days, 1) : 0,
            'first_at' => $r->first_at ? Carbon::parse($r->first_at)->format('d M Y') : '',
            'last_at' => $r->last_at ? Carbon::parse($r->last_at)->format('d M Y, H:i') : '',
            'departments' => collect($deps[$r->who] ?? [])->map(fn ($d) => $labels[$d->ds]['label'] ?? self::OTHER)->unique()->sort()->values()->all(),
        ])->all();
    }

    /** Layers: one row per top-level layer, with its shapes (parts included) and when it was last drawn in. */
    public function layers(array $f): array
    {
        $deps = self::departments();
        $layers = $this->db()->table('survey_feature_layers')->whereNull('deleted_at')->whereNull('parent_id')
            ->get(['id', 'name', 'alias', 'geometry_type', 'layer_kind', 'feature_dataset', 'is_general', 'created_by_name', 'created_at']);
        $parts = $this->db()->table('survey_feature_layers')->whereNull('deleted_at')->whereNotNull('parent_id')->pluck('parent_id', 'id');
        $counts = $this->db()->table('survey_layer_features as f')->whereNull('f.deleted_at')
            ->when(! empty($f['from']), fn ($q) => $q->where('f.created_at', '>=', $f['from'] . ' 00:00:00'))
            ->when(! empty($f['to']), fn ($q) => $q->where('f.created_at', '<=', $f['to'] . ' 23:59:59.997'))
            ->selectRaw('f.survey_feature_layer_id AS id, COUNT(*) AS n, MAX(f.created_at) AS last_at')
            ->groupBy('f.survey_feature_layer_id')->get();
        $tot = [];
        foreach ($counts as $c) {
            $top = (int) ($parts[$c->id] ?? $c->id);
            $tot[$top] ??= ['n' => 0, 'last' => null];
            $tot[$top]['n'] += (int) $c->n;
            if ($c->last_at && (! $tot[$top]['last'] || $c->last_at > $tot[$top]['last'])) $tot[$top]['last'] = $c->last_at;
        }
        $kind = fn ($l) => match (true) {
            $l->layer_kind === self::REFERENCE_KIND => 'Reference plots',
            $l->layer_kind === 'charting' || $l->geometry_type === 'charting' => 'e-Charting',
            $l->layer_kind === 'planning' => 'Charting layer',
            $l->layer_kind === 'building' => 'Building layer',
            $l->geometry_type === 'plotting' => 'Plotting layer',
            $l->geometry_type === 'table' => 'Table',
            default => ucfirst((string) $l->geometry_type),
        };
        $out = [];
        foreach ($layers as $l) {
            $ds = $l->feature_dataset && isset($deps[$l->feature_dataset]) ? $l->feature_dataset : null;
            $dept = $l->layer_kind === self::REFERENCE_KIND ? self::REFERENCE : ($ds ? $deps[$ds]['label'] : self::OTHER);
            if (! empty($f['dept']) && ($ds ?? self::OTHER) !== $f['dept']) continue;
            $t = $tot[(int) $l->id] ?? ['n' => 0, 'last' => null];
            $out[] = [
                'id' => (int) $l->id, 'name' => $l->alias ?: $l->name, 'department' => $dept,
                'colour' => $l->layer_kind === self::REFERENCE_KIND ? '#94a3b8' : ($deps[$ds ?? self::OTHER]['colour']),
                'type' => $kind($l), 'general' => (bool) $l->is_general,
                'n' => $t['n'], 'last_at' => $t['last'] ? Carbon::parse($t['last'])->format('d M Y, H:i') : '',
                'made_by' => (string) $l->created_by_name,
            ];
        }
        usort($out, fn ($a, $b) => [$b['n'], $a['name']] <=> [$a['n'], $b['name']]);

        return $out;
    }

    /** Overlap reports (newest first). */
    public function overlaps(array $f, int $limit = 200): array
    {
        return $this->db()->table('survey_plot_overlap_reports')
            ->when(! empty($f['from']), fn ($q) => $q->where('created_at', '>=', $f['from'] . ' 00:00:00'))
            ->when(! empty($f['to']), fn ($q) => $q->where('created_at', '<=', $f['to'] . ' 23:59:59.997'))
            ->orderByDesc('created_at')->limit($limit)
            ->get(['id', 'layer_name', 'file_number', 'plot_no', 'area_sqm', 'answer', 'detected_count', 'created_by_name', 'created_at'])
            ->map(fn ($r) => (array) $r + ['when' => $r->created_at ? Carbon::parse($r->created_at)->format('d M Y, H:i') : ''])->all();
    }

    /**
     * The map: hand-drawn shapes as GeoJSON (newest first, at most $limit), and the reference plots as centre points
     * (cached for a day: the import does not change; one key, never a flush).
     */
    public function map(array $f, int $limit = 5000): array
    {
        $deps = self::departments();
        $rows = $this->shapes($f)->whereNotNull('f.geometry')
            ->orderByDesc('f.created_at')->limit($limit + 1)
            ->get(['f.id', 'f.oid', 'f.geometry', 'f.created_by_name', 'f.created_at', 'l.name as layer', 'l.geometry_type as g', 'l.feature_dataset as ds', 'p.feature_dataset as pds', 'p.name as parent']);
        $more = $rows->count() > $limit;
        $features = [];
        foreach ($rows->take($limit) as $r) {
            $geo = json_decode((string) $r->geometry, true);
            if (! is_array($geo) || empty($geo['type']) || $geo['type'] === 'GeometryCollection') continue;
            $ds = $r->ds ?: $r->pds;
            $key = $ds && isset($deps[$ds]) ? $ds : self::OTHER;
            $features[] = ['type' => 'Feature', 'geometry' => $geo, 'properties' => [
                'id' => (int) $r->id, 'oid' => $r->oid !== null ? (int) $r->oid : null, 'layer' => $r->layer, 'dept' => $deps[$key]['label'],
                'colour' => $deps[$key]['colour'], 'who' => (string) $r->created_by_name,
                'when' => $r->created_at ? Carbon::parse($r->created_at)->format('d M Y, H:i') : '',
                'area' => $deps[$key]['area'],
            ]];
        }
        $reference = Cache::remember('gis_dashboard.reference_points.v1', now()->addDay(), function () {
            return $this->db()->table('survey_layer_features as f')->join('survey_feature_layers as l', 'l.id', '=', 'f.survey_feature_layer_id')
                ->whereNull('f.deleted_at')->where('l.layer_kind', self::REFERENCE_KIND)->whereNotNull('f.bbox_w')
                ->selectRaw('ROUND((f.bbox_w + f.bbox_e) / 2, 5) AS x, ROUND((f.bbox_s + f.bbox_n) / 2, 5) AS y')
                ->get()->map(fn ($r) => [(float) $r->x, (float) $r->y])->all();
        });

        return ['drawn' => ['type' => 'FeatureCollection', 'features' => $features], 'more' => $more, 'limit' => $limit, 'reference' => $reference];
    }
}
