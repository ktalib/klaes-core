<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Moving or deleting a point of a plotting / e-Charting layer (user, 2026-11-29: "your recommendation"):
 *
 *  - Move: every copy of the point at that place (one per plot: a corner two plots share is kept once per plot) moves
 *    with it; the lines that start or end there and the plots that have the corner follow; the keys stay the same;
 *    bearing, distance and area are worked out again from the points' X / Y.
 *  - Delete: the corner leaves every plot that has it; in each, the two lines meeting there become one line (from the
 *    corner before to the corner after), the Sequence is numbered again and the plot loses that corner. Refused when a
 *    plot would be left with fewer than three corners (delete the plot instead).
 *
 * Lines never point at a point that is not there. Points without a plot (PlotID blank) are moved / deleted on their own.
 */
class PlotFabricEdits
{
    /** The Points part this feature is in, with its plotting layer's Lines and Polygon; null for any other layer. */
    public function partsOf(Feature $f): ?array
    {
        $l = Layer::find($f->survey_feature_layer_id);
        if (! $l || $l->plotting_role !== 'points' || ! $l->parent_id) return null;
        // Only the three parts: an e-Charting layer also has a Plan / Sheet table, which made this null (2026-11-30).
        $parts = Layer::query()->where('parent_id', $l->parent_id)->whereIn('plotting_role', ['points', 'lines', 'polygon'])->get()->keyBy('plotting_role');

        return $parts->count() === 3 ? ['points' => $parts['points'], 'lines' => $parts['lines'], 'polygon' => $parts['polygon']] : null;
    }

    /** The plot (Polygon part) of a plotting / e-Charting layer with its layer's Points and Lines; null for any other feature. */
    public function plotPartsOf(Feature $f): ?array
    {
        $l = Layer::find($f->survey_feature_layer_id);
        if (! $l || $l->plotting_role !== 'polygon' || ! $l->parent_id) return null;
        $parts = Layer::query()->where('parent_id', $l->parent_id)->whereIn('plotting_role', ['points', 'lines', 'polygon'])->get()->keyBy('plotting_role');

        return $parts->count() === 3 ? ['points' => $parts['points'], 'lines' => $parts['lines'], 'polygon' => $parts['polygon']] : null;
    }

    /**
     * Deletes a plot with its own corner points and lines (those carrying its PlotID), as the .gdb's composite Plot ->
     * Points / Lines relationships do (user, 2026-11-29: "make it easier to delete"). A neighbour's copies of a shared
     * corner or side carry the neighbour's PlotID and stay. Soft deletes. Returns how many points and lines went.
     */
    public function deletePlot(Feature $plot): array
    {
        $p = $this->plotPartsOf($plot);
        if (! $p) { $plot->delete(); return ['points' => 0, 'lines' => 0]; }
        $n = ['points' => 0, 'lines' => 0];
        DB::connection('sqlsrv')->transaction(function () use ($p, $plot, &$n) {
            foreach (['points', 'lines'] as $role) {
                foreach (Feature::where('survey_feature_layer_id', $p[$role]->id)->where('rel_plot_id', $plot->id)->get() as $x) { $x->delete(); $n[$role]++; }
            }
            $plot->delete();
        });
        Log::info('Plot fabric plot deleted with its points and lines', ['plot' => $plot->id] + $n);

        return $n;
    }

    /** The plots that would change if this point were deleted or moved: [plot OBJECTID => plot no.]. */
    public function plotsOf(Feature $f): array
    {
        $p = $this->partsOf($f);
        if (! $p) return [];
        $out = [];
        foreach ($this->copies($p, $f) as $c) {
            $pid = $this->pid($c);
            if ($pid !== null) $out[$pid] = (string) (((array) (Feature::find($pid)?->attribute_values ?? []))['plot_no'] ?? '');
        }

        return $out;
    }

    /** Moves a point (and its copies, lines, plots) to $geometry with $values (its X / Y / Z). Returns the parts changed. */
    public function move(Feature $f, array $geometry, array $values): array
    {
        $p = $this->partsOf($f);
        $old = (array) $f->geometry;
        if (! $p || $this->place($old) === $this->place($geometry)) {
            $f->geometry = $geometry; $f->attribute_values = $values; $f->save();

            return [];
        }
        DB::connection('sqlsrv')->transaction(function () use ($p, $f, $old, $geometry, $values) {
            $xyz = array_intersect_key($values, array_flip(['x', 'y', 'z']));
            $copies = $this->copies($p, $f);
            $ids = array_map(fn ($c) => (int) $c->id, $copies);
            foreach ($copies as $c) {
                $c->geometry = $geometry;
                $c->attribute_values = (int) $c->id === (int) $f->id ? $values : array_merge((array) $c->attribute_values, $xyz);
                $c->save();
            }
            $at = $geometry['coordinates'];
            foreach ($this->lines($p, null) as $ln) {
                $v = (array) $ln->attribute_values; $g = (array) $ln->geometry; $changed = false;
                if (in_array((int) ($v['FromPointID'] ?? 0), $ids, true)) { $g['coordinates'][0] = $at; $v = $this->ends($v, 'from', $xyz); $changed = true; }
                if (in_array((int) ($v['ToPointID'] ?? 0), $ids, true)) { $g['coordinates'][count($g['coordinates']) - 1] = $at; $v = $this->ends($v, 'to', $xyz); $changed = true; }
                if ($changed) { $ln->geometry = $g; $ln->attribute_values = $this->measured($v); $ln->save(); }
            }
            foreach ($this->plotIds($copies) as $pid) {
                $plot = Feature::find($pid); if (! $plot) continue;
                $g = (array) $plot->geometry;
                foreach ($g['coordinates'][0] as $i => $c) if ($this->place(['coordinates' => $c]) === $this->place($old)) $g['coordinates'][0][$i] = $at;
                $plot->geometry = $g; $plot->attribute_values = $this->area((array) $plot->attribute_values, $p, $pid); $plot->save();
            }
        });
        Log::info('Plot fabric point moved', ['point' => $f->id, 'from' => $old['coordinates'] ?? null, 'to' => $geometry['coordinates']]);

        return ['points', 'lines', 'polygon'];
    }

    /** Deletes a point (and its copies); merges the two lines at it in each plot. Returns the parts changed. */
    public function delete(Feature $f): array
    {
        $p = $this->partsOf($f);
        if (! $p) { $f->delete(); return []; }
        $copies = $this->copies($p, $f);
        // Refused when a plot would keep fewer than three corners.
        foreach ($this->plotIds($copies) as $pid) {
            $plot = Feature::find($pid);
            $corners = $plot ? count($plot->geometry['coordinates'][0]) - 1 : 0;
            if ($plot && $corners - 1 < 3) {
                $no = ((array) $plot->attribute_values)['plot_no'] ?? null;
                throw ValidationException::withMessages(['feature' => 'Plot ' . ($no ?: '#' . $pid) . ' would be left with fewer than three corners: delete the plot instead.']);
            }
        }
        DB::connection('sqlsrv')->transaction(function () use ($p, $copies) {
            foreach ($copies as $c) {
                $pid = $this->pid($c);
                if ($pid !== null) {
                    $lines = $this->lines($p, $pid)->sortBy(fn ($l) => (int) (((array) $l->attribute_values)['Sequence'] ?? 0))->values();
                    $in = $lines->first(fn ($l) => (int) (((array) $l->attribute_values)['ToPointID'] ?? 0) === (int) $c->id);
                    $out = $lines->first(fn ($l) => (int) (((array) $l->attribute_values)['FromPointID'] ?? 0) === (int) $c->id);
                    if ($in && $out && (int) $in->id !== (int) $out->id) {
                        // One line from the corner before to the corner after.
                        $v = (array) $in->attribute_values; $o = (array) $out->attribute_values; $g = (array) $in->geometry;
                        $oc = ((array) $out->geometry)['coordinates']; $g['coordinates'][count($g['coordinates']) - 1] = $oc[count($oc) - 1];
                        foreach (['ToPointID', 'to_beacon', 'to_x', 'to_y', 'to_z'] as $k) if (array_key_exists($k, $v)) $v[$k] = $o[$k] ?? null;
                        $in->geometry = $g; $in->attribute_values = $this->measured($v); $in->save();
                        $out->delete();
                    } else {
                        foreach ([$in, $out] as $x) if ($x) $x->delete();   // an open end: its line goes
                    }
                    // Sequence numbered again round the plot.
                    $n = 0;
                    foreach ($this->lines($p, $pid)->sortBy(fn ($l) => (int) (((array) $l->attribute_values)['Sequence'] ?? 0)) as $l) {
                        $v = (array) $l->attribute_values; if (array_key_exists('Sequence', $v) && (int) $v['Sequence'] !== ++$n) { $v['Sequence'] = $n; $l->attribute_values = $v; $l->save(); }
                    }
                    if ($plot = Feature::find($pid)) {
                        $g = (array) $plot->geometry; $ring = array_values(array_filter(array_slice($g['coordinates'][0], 0, -1), fn ($q) => $this->place(['coordinates' => $q]) !== $this->place((array) $c->geometry)));
                        $ring[] = $ring[0]; $g['coordinates'][0] = $ring;
                        $plot->geometry = $g; $plot->attribute_values = $this->area((array) $plot->attribute_values, $p, $pid); $plot->save();
                    }
                }
                $c->delete();
            }
        });
        Log::info('Plot fabric point deleted', ['point' => $f->id, 'copies' => array_map(fn ($c) => $c->id, $copies)]);

        return ['points', 'lines', 'polygon'];
    }

    /* ------------------------------------------------------------------ helpers */

    /** The point and its copies at the same place in the same Points layer (one per plot). */
    private function copies(array $p, Feature $f): array
    {
        $here = $this->place((array) $f->geometry);

        return Feature::where('survey_feature_layer_id', $p['points']->id)->get()->filter(fn ($c) => $this->place((array) $c->geometry) === $here)->values()->all() ?: [$f];
    }

    private function lines(array $p, ?int $pid)
    {
        $q = Feature::where('survey_feature_layer_id', $p['lines']->id);
        if ($pid !== null) $q->where('rel_plot_id', $pid);

        return $q->get();
    }

    private function plotIds(array $copies): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($c) => $this->pid($c), $copies), fn ($x) => $x !== null)));
    }

    private function pid(Feature $f): ?int
    {
        $x = ((array) $f->attribute_values)['PlotID'] ?? null;

        return is_numeric($x) && (int) $x > 0 ? (int) $x : null;
    }

    private function place(array $g): string
    {
        $c = $g['coordinates'] ?? [0, 0];

        return round((float) $c[0], 7) . ',' . round((float) $c[1], 7);
    }

    /** A line's from_ / to_ X, Y, Z from the moved point's. */
    private function ends(array $v, string $end, array $xyz): array
    {
        foreach (['x', 'y', 'z'] as $k) if (array_key_exists("{$end}_{$k}", $v) && array_key_exists($k, $xyz)) $v["{$end}_{$k}"] = $xyz[$k];

        return $v;
    }

    /** Bearing (whole circle, as the card writes it) and distance from the line's from / to X, Y. */
    private function measured(array $v): array
    {
        $fx = $v['from_x'] ?? null; $fy = $v['from_y'] ?? null; $tx = $v['to_x'] ?? null; $ty = $v['to_y'] ?? null;
        if (! is_numeric($fx) || ! is_numeric($fy) || ! is_numeric($tx) || ! is_numeric($ty)) return $v;
        if (array_key_exists('distance', $v)) $v['distance'] = round(hypot($tx - $fx, $ty - $fy), 2);
        if (array_key_exists('bearing', $v)) $v['bearing'] = self::wcb(fmod(rad2deg(atan2($tx - $fx, $ty - $fy)) + 360, 360));

        return $v;
    }

    /** The card's whole-circle bearing text: 123° 04′ 05″. */
    public static function wcb(float $az): string
    {
        $az = fmod(fmod($az, 360) + 360, 360);
        $d = (int) floor($az); $m = (int) floor(($az - $d) * 60); $s = (int) round((($az - $d) * 60 - $m) * 60);
        if ($s === 60) { $s = 0; $m++; } if ($m === 60) { $m = 0; $d++; } if ($d === 360) $d = 0;

        return sprintf('%d° %02d′ %02d″', $d, $m, $s);
    }

    /** The plot's area again, from its lines' from X / Y in Sequence order. */
    private function area(array $v, array $p, int $pid): array
    {
        $pts = $this->lines($p, $pid)->sortBy(fn ($l) => (int) (((array) $l->attribute_values)['Sequence'] ?? 0))
            ->map(fn ($l) => [((array) $l->attribute_values)['from_x'] ?? null, ((array) $l->attribute_values)['from_y'] ?? null])->values()->all();
        if (count($pts) < 3 || collect($pts)->contains(fn ($q) => ! is_numeric($q[0]) || ! is_numeric($q[1]))) return $v;
        $a = 0.0;
        foreach ($pts as $i => $q) { $n = $pts[($i + 1) % count($pts)]; $a += $q[0] * $n[1] - $n[0] * $q[1]; }
        $a = abs($a) / 2;
        if (array_key_exists('area_sqm', $v)) $v['area_sqm'] = round($a, 2);
        if (array_key_exists('area_ha', $v)) $v['area_ha'] = round($a / 10000, 4);

        return $v;
    }
}
