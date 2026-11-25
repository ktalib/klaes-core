<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Plotting layers (Daniel via the user, 2026-11-22). "Create a plotting layer" gives one named layer made of three:
 * Points (each beacon; its number is its name, with X, Y and Z), Lines (each leg: from, to, bearing, distance) and
 * Polygon (the plot: plot no., area). A plotting is saved into all three at once, from the card's Save button or with
 * the Digital Plotting when it is submitted; several parcels can go into one plotting layer. A beacon or line that is
 * already in the layer (same number, same pair) is kept once, so neighbouring parcels share their common beacons.
 */
class PlottingLayers
{
    public const MAX_POINTS = 500;

    /** A plotting layer and its three layers, each with its attribute table (by default, the fields the plotting fills in). */
    /**
     * @param array       $stamp  owner columns for the plotting layer and its three layers (a KN-MLPP-SG surveyor's
     *                            portal_account_id / portal_company_id, user 2026-11-23: seen by their company + KLAES staff)
     * @param string|null $byName who made it, when not a KLAES user
     */
    public function create(string $name, ?string $alias, string $color, ?User $by, ?array $partsFields = null, array $stamp = [], ?string $byName = null): Layer
    {
        return DB::connection('sqlsrv')->transaction(function () use ($name, $alias, $color, $by, $partsFields, $stamp, $byName) {
            $byName = mb_substr($byName ?? (string) $by?->name, 0, 255);
            $parent = Layer::create(['name' => $name, 'alias' => $alias, 'geometry_type' => Layer::PLOTTING, 'fields' => [], 'color' => $color, 'created_by_name' => $byName] + $stamp);
            foreach (Layer::PLOTTING_ROLES as $role => $def) {
                Layer::create([
                    'name' => $name . ' ' . $def['suffix'], 'alias' => null, 'geometry_type' => $def['geometry'], 'fields' => $partsFields[$role] ?? $def['fields'],
                    'color' => $color, 'parent_id' => $parent->id, 'plotting_role' => $role, 'created_by_name' => $byName,
                ] + $stamp);
            }
            Log::info('Survey plotting layer created', ['layer' => $parent->id, 'name' => $name, 'by' => $by?->id, 'portal' => $stamp['portal_account_id'] ?? null]);

            return $parent;
        });
    }

    /** A new name or colour reaches the three layers too; so do their attribute tables when given. */
    public function rename(Layer $parent, string $name, ?string $alias, string $color, ?array $partsFields = null): void
    {
        DB::connection('sqlsrv')->transaction(function () use ($parent, $name, $alias, $color, $partsFields) {
            $parent->update(['name' => $name, 'alias' => $alias, 'color' => $color]);
            foreach ($parent->parts()->get() as $part) {
                $part->update(['name' => $name . ' ' . Layer::PLOTTING_ROLES[$part->plotting_role]['suffix'], 'color' => $color]
                    + (isset($partsFields[$part->plotting_role]) ? ['fields' => $partsFields[$part->plotting_role]] : []));
            }
        });
    }

    public function destroy(Layer $parent): void
    {
        DB::connection('sqlsrv')->transaction(function () use ($parent) {
            foreach ($parent->parts()->get() as $part) {
                $part->features()->delete();
                $part->delete();
            }
            $parent->delete();
        });
    }

    /* ------------------------------------------------------------------ the plotting */

    /**
     * The plotting as the card sends it: points [{lon, lat, beacon_no, x, y, z, auto}], lines [{from, to, coords: [[lon,
     * lat], [lon, lat]], bearing, distance, auto}] and polygon {ring: [[lon, lat] ...], plot_no, area_sqm, area_ha} or
     * null. "auto" marks a beacon without a number (named X1, X2 ... by its place in the traverse) and its lines.
     * Checked against each layer's fields; returns what save() takes.
     */
    public function validated(Layer $parent, $data): array
    {
        if (is_string($data)) $data = json_decode($data, true);
        if (! $parent->isPlotting() || ! is_array($data)) throw ValidationException::withMessages(['plotting_layer' => 'Choose a plotting layer.']);
        $parts = $parent->parts()->get()->keyBy('plotting_role');
        if ($parts->count() !== 3) throw ValidationException::withMessages(['plotting_layer' => 'This plotting layer is missing one of its three layers.']);

        $points = array_values(array_filter((array) ($data['points'] ?? []), 'is_array'));
        $lines = array_values(array_filter((array) ($data['lines'] ?? []), 'is_array'));
        $poly = is_array($data['polygon'] ?? null) ? $data['polygon'] : null;
        if (! $points) throw ValidationException::withMessages(['plotting_layer' => 'Plot the beacons first.']);
        if (count($points) > self::MAX_POINTS || count($lines) > self::MAX_POINTS) throw ValidationException::withMessages(['plotting_layer' => 'At most ' . self::MAX_POINTS . ' beacons at a time.']);

        $out = ['points' => [], 'lines' => [], 'polygon' => null];
        // Beacon type (Kunle, 2026-11-23): the first beacon is X1, the reference; the others take the field's Default
        // Value. Left to the default when the field has a drop-down of its own.
        $bt = collect((array) $parts['points']->fields)->firstWhere('name', 'beacon_type');
        $fillType = $bt && empty($bt['domain']) && ($bt['type'] ?? null) === 'text';
        foreach ($points as $i => $p) {
            $g = $this->geometry(['type' => 'Point', 'coordinates' => [$p['lon'] ?? null, $p['lat'] ?? null]], 'point');
            if (! $g) throw ValidationException::withMessages(['plotting_layer' => 'Beacon ' . ($i + 1) . ' is not on the map.']);
            $in = ['beacon_no' => $p['beacon_no'] ?? null, 'x' => $p['x'] ?? null, 'y' => $p['y'] ?? null, 'z' => $p['z'] ?? null];
            if ($fillType && $i === 0) $in['beacon_type'] = 'Reference (X1)';
            $out['points'][] = ['geometry' => $g, 'auto' => ! empty($p['auto']), 'values' => $this->values($parts['points'], $in, 'Beacon ' . ($i + 1))];
        }
        foreach ($lines as $i => $l) {
            $g = $this->geometry(['type' => 'LineString', 'coordinates' => $l['coords'] ?? null], 'line');
            if (! $g) throw ValidationException::withMessages(['plotting_layer' => 'Line ' . ($i + 1) . ' is not on the map.']);
            $out['lines'][] = ['geometry' => $g, 'auto' => ! empty($l['auto']), 'values' => $this->values($parts['lines'], [
                'from_beacon' => $l['from'] ?? null, 'to_beacon' => $l['to'] ?? null,
                'bearing' => $l['bearing'] ?? null, 'distance' => $l['distance'] ?? null,
                'from_x' => $l['from_x'] ?? null, 'from_y' => $l['from_y'] ?? null, 'from_z' => $l['from_z'] ?? null,
                'to_x' => $l['to_x'] ?? null, 'to_y' => $l['to_y'] ?? null, 'to_z' => $l['to_z'] ?? null,
            ], 'Line ' . ($i + 1))];
        }
        if ($poly) {
            $ring = (array) ($poly['ring'] ?? []);
            if ($ring && $ring[0] !== end($ring)) $ring[] = $ring[0];
            $g = $this->geometry(['type' => 'Polygon', 'coordinates' => [$ring]], 'polygon');
            if (! $g) throw ValidationException::withMessages(['plotting_layer' => 'The plot is not a closed shape of at least three beacons.']);
            $out['polygon'] = ['geometry' => $g, 'values' => $this->values($parts['polygon'], ['plot_no' => $poly['plot_no'] ?? null, 'area_sqm' => $poly['area_sqm'] ?? null, 'area_ha' => $poly['area_ha'] ?? null], 'The plot')];
        }

        return $out + ['parent' => $parent, 'parts' => $parts];
    }

    /**
     * Writes the plotting into the three layers in one go. A beacon already in the layer (same number, or the same
     * place when it has none) and a line already there (same two beacons, either way round) are kept once; the same
     * plot shape is kept once. A plot no. already used for a different shape is refused. With a plan, the shapes are
     * linked to it (those already saved without a plan too).
     *
     * @return array{points:int, points_kept:int, lines:int, lines_kept:int, polygon:string}
     */
    public function save(array $v, ?int $planId, ?User $by, array $stamp = [], ?string $byName = null): array
    {
        $parts = $v['parts'];
        $byName = mb_substr($byName ?? (string) $by?->name, 0, 255);
        $res = ['points' => 0, 'points_kept' => 0, 'lines' => 0, 'lines_kept' => 0, 'polygon' => 'none'];

        DB::connection('sqlsrv')->transaction(function () use ($v, $parts, $planId, $byName, $stamp, &$res) {
            $add = fn (Layer $l, array $f) => Feature::create(['survey_feature_layer_id' => $l->id, 'geometry' => $f['geometry'], 'attribute_values' => $f['values'],
                'survey_plan_upload_id' => $planId, 'created_by_name' => $byName] + $stamp);
            $link = function (Feature $f) use ($planId) { if ($planId && ! $f->survey_plan_upload_id) { $f->survey_plan_upload_id = $planId; $f->save(); } };

            // Beacons: by number; one without a number (X1, X2 ...) by its place, since every parcel has an X1.
            $seen = [];
            foreach (Feature::where('survey_feature_layer_id', $parts['points']->id)->get() as $f) {
                if (($k = $this->key(((array) $f->attribute_values)['beacon_no'] ?? null)) !== null) $seen[$k] ??= $f;
                $seen[$this->placeKey($f->geometry)] ??= $f;
            }
            foreach ($v['points'] as $p) {
                $k = (! $p['auto'] ? $this->key($p['values']['beacon_no'] ?? null) : null) ?? $this->placeKey($p['geometry']);
                if (isset($seen[$k])) { $link($seen[$k]); $res['points_kept']++; continue; }
                $f = $add($parts['points'], $p); $res['points']++;
                $seen[$k] = $f; $seen[$this->placeKey($p['geometry'])] ??= $f;
            }

            // Lines: by the pair of beacon numbers, either way round; by their ends when a beacon has no number.
            $seen = [];
            foreach (Feature::where('survey_feature_layer_id', $parts['lines']->id)->get() as $f) {
                $seen[$this->lineKey((array) $f->attribute_values, $f->geometry, false)] ??= $f;
                $seen[$this->lineKey([], $f->geometry, true)] ??= $f;
            }
            foreach ($v['lines'] as $l) {
                $k = $this->lineKey($l['values'], $l['geometry'], $l['auto']);
                if (isset($seen[$k])) { $link($seen[$k]); $res['lines_kept']++; continue; }
                $f = $add($parts['lines'], $l); $res['lines']++;
                $seen[$k] = $f; $seen[$this->lineKey([], $l['geometry'], true)] ??= $f;
            }

            // The plot: the same shape is kept once; its plot no. may not belong to another shape.
            if ($v['polygon']) {
                $ring = $this->ringKey($v['polygon']['geometry']);
                $no = $this->key($v['polygon']['values']['plot_no'] ?? null);
                $same = null;
                foreach (Feature::where('survey_feature_layer_id', $parts['polygon']->id)->get() as $f) {
                    if ($this->ringKey($f->geometry) === $ring) { $same = $f; break; }
                    if ($no !== null && $this->key(((array) $f->attribute_values)['plot_no'] ?? null) === $no) {
                        throw ValidationException::withMessages(['plotting_layer' => 'Plot ' . $v['polygon']['values']['plot_no'] . ' is already in ' . $v['parent']->name . ' with a different shape.']);
                    }
                }
                if ($same) { $link($same); $res['polygon'] = 'kept'; }
                else { $add($parts['polygon'], $v['polygon']); $res['polygon'] = 'added'; }
            }
        });
        Log::info('Survey plotting saved into a plotting layer', ['layer' => $v['parent']->id, 'plan' => $planId, 'result' => $res]);

        return $res;
    }

    /** The plotting layer's three layers, keyed by role, for the card to redraw. */
    public function parts(Layer $parent)
    {
        return $parent->parts()->get()->keyBy('plotting_role');
    }

    /* ------------------------------------------------------------------ checks shared with FeatureLayerController */

    /** A GeoJSON geometry of the layer's type in WGS84 (rounded), or null. */
    public function geometry($g, string $type): ?array
    {
        if (is_string($g)) $g = json_decode($g, true);
        $want = ['point' => 'Point', 'line' => 'LineString', 'polygon' => 'Polygon'][$type] ?? null;
        $ok = $want && is_array($g) && ($g['type'] ?? null) === $want && is_array($g['coordinates'] ?? null);
        $pt = fn ($c) => is_array($c) && count($c) >= 2 && is_numeric($c[0]) && is_numeric($c[1]) && abs((float) $c[0]) <= 180 && abs((float) $c[1]) <= 90;
        if ($ok) {
            $c = $g['coordinates'];
            $ok = match ($want) {
                'Point' => $pt($c),
                'LineString' => count($c) >= 2 && count($c) <= 5000 && collect($c)->every($pt),
                'Polygon' => count($c) >= 1 && is_array($c[0]) && count($c[0]) >= 4 && count($c[0]) <= 5000 && collect($c[0])->every($pt),
            };
        }
        if (! $ok) return null;
        $round = fn ($c) => [round((float) $c[0], 8), round((float) $c[1], 8)];

        return ['type' => $want, 'coordinates' => match ($want) {
            'Point' => $round($g['coordinates']),
            'LineString' => array_map($round, $g['coordinates']),
            'Polygon' => [array_map($round, $g['coordinates'][0])],
        }];
    }

    /** One value checked against its field: [value] or [null, error]. A blank stays blank. Not for image fields. */
    public function value(array $f, $v): array
    {
        $label = ($f['alias'] ?? '') ?: $f['name'];
        if ($v === null || (is_string($v) && trim($v) === '')) return [null, null];
        // A drop-down (domain / subtype): typed or imported coded values, or a list already in KLAES.
        if (! empty($f['domain'])) {
            $hit = FeatureDomainSources::match($f['domain'], $v);
            if ($hit === null) return [null, "$label: choose a value from {$f['domain']['name']}."];
            if ($hit !== false) $v = $hit;   // stored as the list spells it
        }
        switch ($f['type']) {
            case 'integer':
                if (! preg_match('/^-?\d+$/', trim((string) $v)) || strlen(ltrim(trim((string) $v), '-')) > (int) $f['length']) return [null, "$label: a whole number of at most {$f['length']} digits."];
                return [(int) $v, null];
            case 'decimal':
                $t = str_replace(',', '', trim((string) $v));
                if (! is_numeric($t) || strlen(preg_replace('/\D/', '', $t)) > (int) $f['length']) return [null, "$label: a number of at most {$f['length']} digits."];
                return [(float) $t, null];
            case 'date':
                $d = \DateTime::createFromFormat('!Y-m-d', (string) $v);
                if (! $d || $d->format('Y-m-d') !== (string) $v) return [null, "$label: a date."];
                return [(string) $v, null];
            case 'boolean':
                return [in_array($v, [true, 1, '1', 'true', 'yes', 'Yes'], true), null];
            default:
                $t = trim(preg_replace('/\s+/u', ' ', (string) $v));
                if (mb_strlen($t) > (int) $f['length']) return [null, "$label: at most {$f['length']} characters."];
                return [$t, null];
        }
    }

    /** The automatic values for a layer: its own fields only (a field the user removed is skipped; added ones stay blank). */
    private function values(Layer $layer, array $in, string $what): array
    {
        $out = [];
        foreach ((array) $layer->fields as $f) {
            if ($f['type'] === 'image') { $out[$f['name']] = null; continue; }
            // A field the plotting does not fill takes its Default Value (Kunle, 2026-11-23).
            [$val, $err] = $this->value($f, $in[$f['name']] ?? ($f['default'] ?? null));
            if ($err) throw ValidationException::withMessages(['plotting_layer' => "$what · $err"]);
            $out[$f['name']] = $val;
        }

        return $out;
    }

    private function key($v): ?string
    {
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $v)));

        return $t === '' ? null : $t;
    }

    private function placeKey(array $g): string
    {
        $c = $g['coordinates'];

        return '@' . round((float) $c[0], 7) . ',' . round((float) $c[1], 7);
    }

    private function lineKey(array $vals, array $g, bool $byPlace): string
    {
        $a = $this->key($vals['from_beacon'] ?? null);
        $b = $this->key($vals['to_beacon'] ?? null);
        if (! $byPlace && $a !== null && $b !== null) {
            $p = [$a, $b];
            sort($p);

            return implode('|', $p);
        }
        $ends = array_map(fn ($c) => round((float) $c[0], 7) . ',' . round((float) $c[1], 7), [reset($g['coordinates']), end($g['coordinates'])]);
        sort($ends);

        return '@' . implode('|', $ends);
    }

    /** The corners of a plot, in any order and from any start. */
    private function ringKey(array $g): string
    {
        $r = $g['coordinates'][0];
        if (count($r) > 1 && $r[0] == end($r)) array_pop($r);
        $k = array_map(fn ($c) => round((float) $c[0], 7) . ',' . round((float) $c[1], 7), $r);
        sort($k);

        return implode(';', $k);
    }
}
