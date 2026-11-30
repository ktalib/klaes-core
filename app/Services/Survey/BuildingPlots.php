<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use Illuminate\Validation\ValidationException;

/**
 * The plot a KADCA building outline sits in (Kunle: "the building will carry the plot ID"; user 2026-11-29: refused
 * outside a plot). The plots are the general plotting layer's Polygon, then the general e-Charting layer's Plots (user
 * 2026-11-29: "go on with Recommendation": Cadastral back-digitises the existing plots into e-Charting). The plot is the one
 * holding the building's centre (or a corner well inside it); every corner of the outline must be inside it (or within
 * TOLERANCE metres of its boundary, for clicks that land on the line). Returns the plot's OBJECTID (its PlotID): one
 * numbering for both layers, so a PlotID points at one plot only.
 */
class BuildingPlots
{
    public const TOLERANCE = 0.10;   // metres

    public function plotFor(array $geometry): int
    {
        $ring = $geometry['coordinates'][0] ?? null;
        if (($geometry['type'] ?? null) !== 'Polygon' || ! is_array($ring) || count($ring) < 4) {
            throw ValidationException::withMessages(['geometry' => 'A building outline is a polygon.']);
        }
        $parts = $this->plotsLayers();
        if (! $parts) {
            throw ValidationException::withMessages(['geometry' => 'There is no general plotting or e-Charting layer to take the Plot ID from: a Super Admin sets one (General layer).']);
        }
        $pts = array_slice($ring, 0, -1);
        $cx = array_sum(array_column($pts, 0)) / count($pts);
        $cy = array_sum(array_column($pts, 1)) / count($pts);
        [$minX, $minY, $maxX, $maxY] = [min(array_column($pts, 0)), min(array_column($pts, 1)), max(array_column($pts, 0)), max(array_column($pts, 1))];

        $crosses = null;   // the first plot the outline was found across, said only when no plot holds it whole
        foreach ($parts as $part) {
            // The plots whose box meets the building's box; the plot is the one holding its centre or one of its corners.
            // Only plots whose stored box meets the building's (2026-11-29: tens of thousands of plots), and any without one.
            $q = Feature::where('survey_feature_layer_id', $part->id);
            if (Feature::bboxInstalled()) {
                $q->where(fn ($w) => $w->whereNull('bbox_w')->orWhere(fn ($x) => $x->where('bbox_e', '>=', $minX)->where('bbox_w', '<=', $maxX)->where('bbox_n', '>=', $minY)->where('bbox_s', '<=', $maxY)));
            }
            foreach ($q->get(['id', 'geometry', 'attribute_values']) as $plot) {
                $g = (array) $plot->geometry;
                $outer = $g['coordinates'][0] ?? null;
                if (($g['type'] ?? null) !== 'Polygon' || ! is_array($outer) || count($outer) < 4) continue;
                $xs = array_column($outer, 0); $ys = array_column($outer, 1);
                if ($maxX < min($xs) || $minX > max($xs) || $maxY < min($ys) || $minY > max($ys)) continue;
                $holds = $this->inside([$cx, $cy], $g['coordinates']) || collect($pts)->contains(fn ($p) => $this->inside($p, $g['coordinates']) && $this->edgeDistance($p, $outer) > self::TOLERANCE);
                if (! $holds) continue;
                $out = collect($pts)->contains(fn ($p) => ! $this->inside($p, $g['coordinates']) && $this->edgeDistance($p, $outer) > self::TOLERANCE);
                if (! $out) return (int) $plot->id;
                $crosses ??= ((array) $plot->attribute_values)['plot_no'] ?? null ?: '#' . $plot->id;
            }
        }
        if ($crosses !== null) {
            throw ValidationException::withMessages(['geometry' => "The building crosses the boundary of plot {$crosses}: draw it inside the plot."]);
        }

        throw ValidationException::withMessages(['geometry' => 'The building is not inside a plot of the general plotting or e-Charting layer ('
            . collect($parts)->pluck('name')->implode(', ') . '): draw it inside a plot.']);
    }

    /** The general plotting layer's Polygon (the plots), or null. */
    public function plotsLayer(): ?Layer
    {
        return $this->plotsLayers()[0] ?? null;
    }

    /** The plots a building may sit in: the general plotting layer's Polygon, then the general e-Charting layer's Plots. */
    public function plotsLayers(): array
    {
        if (! Layer::generalInstalled()) return [];
        $out = [];
        foreach ([Layer::PLOTTING, Layer::CHARTING] as $kind) {
            $parent = Layer::query()->where('is_general', 1)->where('geometry_type', $kind)->orderBy('id')->first();
            $poly = $parent ? Layer::query()->where('parent_id', $parent->id)->where('plotting_role', 'polygon')->first() : null;
            if ($poly) $out[] = $poly;
        }
        // Then the Kano GIS plots, moved out of e-Charting into their own layer (2026-11-30).
        if (Layer::layerKindInstalled() && ($gis = Layer::query()->where('layer_kind', Layer::GIS_PLOTS)->orderBy('id')->first())) $out[] = $gis;

        return $out;
    }

    /** Inside the outer ring and outside its holes (ray casting on longitude / latitude). */
    private function inside(array $p, array $rings): bool
    {
        foreach (array_values($rings) as $i => $ring) {
            $in = false;
            for ($a = 0, $b = count($ring) - 1; $a < count($ring); $b = $a++) {
                [$xa, $ya] = $ring[$a]; [$xb, $yb] = $ring[$b];
                if (($ya > $p[1]) !== ($yb > $p[1]) && $p[0] < ($xb - $xa) * ($p[1] - $ya) / (($yb - $ya) ?: 1e-15) + $xa) $in = ! $in;
            }
            if ($i === 0 && ! $in) return false;
            if ($i > 0 && $in) return false;
        }

        return true;
    }

    /** Metres from a point to the nearest side of a ring (local flat metres: fine at plot size). */
    private function edgeDistance(array $p, array $ring): float
    {
        $kx = 111320 * cos(deg2rad($p[1])); $ky = 110574;
        $best = INF;
        for ($i = 0; $i < count($ring) - 1; $i++) {
            $ax = ($ring[$i][0] - $p[0]) * $kx; $ay = ($ring[$i][1] - $p[1]) * $ky;
            $bx = ($ring[$i + 1][0] - $p[0]) * $kx; $by = ($ring[$i + 1][1] - $p[1]) * $ky;
            $dx = $bx - $ax; $dy = $by - $ay; $len = $dx * $dx + $dy * $dy;
            $t = $len ? max(0, min(1, -($ax * $dx + $ay * $dy) / $len)) : 0;
            $best = min($best, hypot($ax + $t * $dx, $ay + $t * $dy));
        }

        return $best;
    }
}
