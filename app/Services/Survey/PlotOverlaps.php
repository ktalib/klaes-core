<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use Illuminate\Support\Facades\DB;

/**
 * Overlaps of a plot with the other plots (user, 2026-12-01: Overlap Report; "if the system can auto detect overlap
 * then a report card will pop up"). The plots are those BuildingPlots reads (the general plotting layer's Polygon, the
 * general e-Charting layers' Plots, the Kano GIS plots) plus the plot's own layer. Candidates come from the stored
 * boxes; the shared area is worked out by SQL Server in UTM metres (PolygonMeasures::utm), so a plot touching its
 * neighbour along a boundary is no overlap. Less than MIN_SQM is taken as a digitising sliver. READ ONLY.
 */
class PlotOverlaps
{
    public const MIN_SQM = 1.0;
    public const SAME_SHAPE = 0.95;   // shares 95% of both areas: most likely the same plot charted again

    private const FILE_KEYS = ['mlsfNo', 'NewKANGISFileno', 'kangisFileNo'];

    /** The plot layers checked (ids), the plot's own first. */
    public function layerIds(?int $own = null): array
    {
        $ids = array_map(fn (Layer $l) => (int) $l->id, app(BuildingPlots::class)->plotsLayers());
        if (Layer::generalInstalled()) {
            // Every general plotting / e-Charting layer's Plots (Preliminary and Final both).
            $parents = Layer::query()->where('is_general', 1)->whereIn('geometry_type', [Layer::PLOTTING, Layer::CHARTING])->pluck('id');
            $ids = array_merge($ids, Layer::query()->whereIn('parent_id', $parents)->where('plotting_role', 'polygon')->pluck('id')->map(fn ($x) => (int) $x)->all());
        }

        return array_values(array_unique(array_merge($own ? [$own] : [], $ids)));
    }

    public function isPlotLayer(Layer $l): bool
    {
        return in_array((int) $l->id, $this->layerIds(), true) || ($l->geometry_type === 'polygon' && $l->plotting_role === 'polygon');
    }

    /** A saved plot against the others. */
    public function forFeature(Feature $plot): array
    {
        return $this->check((array) $plot->geometry, (int) $plot->survey_feature_layer_id, (int) $plot->id, (array) $plot->attribute_values);
    }

    /**
     * @return array{plot: array, overlaps: array<int, array>, alert: bool}  alert: an overlap with a different plot
     *   (not the same file, not the same shape), the ones that open the card by themselves.
     */
    public function check(array $geometry, ?int $ownLayer, ?int $exceptId, array $values = []): array
    {
        // The shape goes with it, so the map can shade the new plot red over the existing ones in blue (user, 2026-12-01).
        $plot = $this->summary($exceptId, $ownLayer, $values, $geometry) + ['geometry' => $geometry];
        $outer = $geometry['coordinates'][0] ?? null;
        if (($geometry['type'] ?? null) !== 'Polygon' || ! is_array($outer) || count($outer) < 4) {
            return ['plot' => $plot, 'overlaps' => [], 'alert' => false];
        }
        $box = Feature::bboxOf($geometry);
        $zone = (int) floor(((array_sum(array_column($outer, 0)) / count($outer)) + 180) / 6) + 1;
        $me = $this->wkt($geometry, $zone);
        $myArea = (float) (PolygonMeasures::of($geometry)['area_sqm'] ?? 0);
        $myFiles = $this->files($values);

        $layers = Layer::query()->whereIn('id', $this->layerIds($ownLayer))->get()->keyBy('id');
        $q = Feature::query()->whereIn('survey_feature_layer_id', $layers->keys())
            ->when($exceptId, fn ($w) => $w->where('id', '<>', $exceptId));
        if (Feature::bboxInstalled()) {
            $q->where('bbox_e', '>=', $box[0])->where('bbox_w', '<=', $box[2])->where('bbox_n', '>=', $box[1])->where('bbox_s', '<=', $box[3]);
        }
        $cands = $q->limit(500)->get(array_merge(['id', 'survey_feature_layer_id', 'geometry', 'attribute_values'], Feature::oidInstalled() ? ['oid'] : []))
            ->filter(fn ($f) => (((array) $f->geometry)['type'] ?? null) === 'Polygon' && count(((array) $f->geometry)['coordinates'][0] ?? []) >= 4)
            ->values();
        if ($cands->isEmpty() || ! $me) return ['plot' => $plot, 'overlaps' => [], 'alert' => false];

        // The shared areas, 200 candidates a query.
        $shared = [];
        foreach ($cands->chunk(200) as $chunk) {
            $rows = []; $bind = [$me];
            foreach ($chunk as $f) {
                if (! ($w = $this->wkt((array) $f->geometry, $zone))) continue;
                $rows[] = '(?, ?)'; array_push($bind, (int) $f->id, $w);
            }
            if (! $rows) continue;
            $sql = 'SELECT v.id, m.g.STIntersection(geometry::STGeomFromText(v.w, 0).MakeValid()).STArea() AS shared, '
                . 'geometry::STGeomFromText(v.w, 0).MakeValid().STArea() AS area '
                . 'FROM (SELECT geometry::STGeomFromText(?, 0).MakeValid() AS g) m CROSS JOIN (VALUES ' . implode(',', $rows) . ') v(id, w) '
                . 'WHERE m.g.STIntersects(geometry::STGeomFromText(v.w, 0).MakeValid()) = 1';
            foreach (DB::connection('sqlsrv')->select($sql, $bind) as $r) $shared[(int) $r->id] = [(float) $r->shared, (float) $r->area];
        }

        $out = [];
        foreach ($cands as $f) {
            [$s, $area] = $shared[(int) $f->id] ?? [0, 0];
            if ($s < self::MIN_SQM) continue;
            $v = (array) $f->attribute_values;
            $files = $this->files($v);
            $pctMe = $myArea > 0 ? $s / $myArea : 0;
            $pctOther = $area > 0 ? $s / $area : 0;
            $l = $layers->get($f->survey_feature_layer_id);
            $out[] = [
                'id' => (int) $f->id,
                'oid' => $f->oid ?? null,
                'layer_id' => (int) $f->survey_feature_layer_id,
                'layer' => $l ? ($l->alias ?: $l->name) : '',
                'file_number' => $files[0] ?? null,
                'plot_no' => $this->plotNo($v),
                'layout' => $v['LayoutName'] ?? null,
                'district' => $v['districtName'] ?? null,
                'lga' => $v['lgaName'] ?? null,
                'area_sqm' => round($area, 2),
                'overlap_sqm' => round($s, 2),
                'pct_this' => round($pctMe * 100, 1),
                'pct_other' => round($pctOther * 100, 1),
                'same_file' => (bool) array_intersect($myFiles, $files),
                'same_shape' => $pctMe >= self::SAME_SHAPE && $pctOther >= self::SAME_SHAPE,
                'geometry' => (array) $f->geometry,
            ];
        }
        usort($out, fn ($a, $b) => $b['overlap_sqm'] <=> $a['overlap_sqm']);

        return ['plot' => $plot, 'overlaps' => $out,
            'alert' => collect($out)->contains(fn ($o) => ! $o['same_file'] && ! $o['same_shape'])];
    }

    private function summary(?int $id, ?int $layerId, array $v, array $geometry): array
    {
        $l = $layerId ? Layer::find($layerId) : null;

        return ['id' => $id, 'layer_id' => $layerId, 'layer' => $l ? ($l->alias ?: $l->name) : '',
            'file_number' => $this->files($v)[0] ?? null, 'plot_no' => $this->plotNo($v),
            'layout' => $v['LayoutName'] ?? null, 'district' => $v['districtName'] ?? null, 'lga' => $v['lgaName'] ?? null,
            'area_sqm' => PolygonMeasures::of($geometry)['area_sqm'] ?? null];
    }

    private function plotNo(array $v): ?string
    {
        $p = trim((string) ($v['plot_no'] ?? $v['plotNo'] ?? ''));

        return $p === '' ? null : $p;
    }

    /** The plot's file numbers, as typed (MLS, New KANGIS, KANGIS). */
    private function files(array $v): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($k) => trim((string) ($v[$k] ?? '')), self::FILE_KEYS))));
    }

    /** POLYGON WKT in UTM metres of the given zone, or null. */
    private function wkt(array $g, int $zone): ?string
    {
        if (($g['type'] ?? null) !== 'Polygon' || empty($g['coordinates'][0])) return null;
        $rings = [];
        foreach ($g['coordinates'] as $ring) {
            if (! is_array($ring) || count($ring) < 4) continue;
            $pts = array_map(function ($c) use ($zone) {
                [$x, $y] = PolygonMeasures::utm((float) $c[0], (float) $c[1], $zone);

                return round($x, 3) . ' ' . round($y, 3);
            }, $ring);
            if ($pts[0] !== end($pts)) $pts[] = $pts[0];
            $rings[] = '(' . implode(', ', $pts) . ')';
        }

        return $rings ? 'POLYGON(' . implode(', ', $rings) . ')' : null;
    }
}
