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
    public function create(string $name, ?string $alias, string $color, ?User $by, ?array $partsFields = null, array $stamp = [], ?string $byName = null, string $kind = Layer::PLOTTING): Layer
    {
        $kind = $kind === Layer::CHARTING ? Layer::CHARTING : Layer::PLOTTING;

        return DB::connection('sqlsrv')->transaction(function () use ($name, $alias, $color, $by, $partsFields, $stamp, $byName, $kind) {
            $byName = mb_substr($byName ?? (string) $by?->name, 0, 255);
            $parent = Layer::create(['name' => $name, 'alias' => $alias, 'geometry_type' => $kind, 'fields' => [], 'color' => $color, 'created_by_name' => $byName] + $stamp);
            foreach (Layer::PLOTTING_ROLES as $role => $def) {
                Layer::create([
                    'name' => $name . ' ' . $def['suffix'], 'alias' => null, 'geometry_type' => $def['geometry'],
                    'fields' => $partsFields[$role] ?? app(PlottingFieldDefaults::class)->forNewLayer($role, $kind),   // Configurable Entries (2026-11-27)
                    'color' => $color, 'parent_id' => $parent->id, 'plotting_role' => $role, 'created_by_name' => $byName,
                ] + $stamp);
            }
            if ($kind === Layer::CHARTING) $this->addPlanPart($parent, $byName, $stamp, $partsFields[Layer::PLAN_ROLE] ?? null);
            Log::info('Survey plotting layer created', ['layer' => $parent->id, 'kind' => $kind, 'name' => $name, 'by' => $by?->id, 'portal' => $stamp['portal_account_id'] ?? null]);

            return $parent;
        });
    }

    /** An e-Charting layer's Plan table (Kunle, 2026-11-29): rows, no shapes; made with the layer, or added to an older one. */
    public function addPlanPart(Layer $parent, ?string $byName = null, array $stamp = [], ?array $given = null): Layer
    {
        if ($have = $parent->planPart()) return $have;

        // Its fields from Configurable Entries (Plotting Layer Fields > e-Charting > Plan); the units keep their drop-downs.
        $doms = collect(Layer::chartingPlanFields())->keyBy('name');
        $fields = array_map(fn ($f) => isset($doms[$f['name']]) && ! empty($doms[$f['name']]['domain']) && $f['type'] === $doms[$f['name']]['type'] ? ['domain' => $doms[$f['name']]['domain']] + $f : $f,
            $given ?? app(PlottingFieldDefaults::class)->forNewLayer(Layer::PLAN_ROLE, Layer::CHARTING)) ?: Layer::chartingPlanFields();

        return Layer::create([
            'name' => $parent->name . ' Plan', 'alias' => null, 'geometry_type' => Layer::TABLE, 'fields' => $fields,
            'color' => $parent->color, 'parent_id' => $parent->id, 'plotting_role' => Layer::PLAN_ROLE,
            'created_by_name' => $byName ?? $parent->created_by_name,
        ] + ($stamp ?: array_filter(['created_by' => $parent->created_by, 'is_general' => Layer::generalInstalled() ? $parent->is_general : null], fn ($v) => $v !== null)));
    }

    /** A new name or colour reaches the three layers too; so do their attribute tables when given. */
    public function rename(Layer $parent, string $name, ?string $alias, string $color, ?array $partsFields = null): void
    {
        DB::connection('sqlsrv')->transaction(function () use ($parent, $name, $alias, $color, $partsFields) {
            $parent->update(['name' => $name, 'alias' => $alias, 'color' => $color]);
            foreach ($parent->parts()->get() as $part) {
                $part->update(['name' => $name . ' ' . (Layer::PLOTTING_ROLES[$part->plotting_role]['suffix'] ?? ucfirst((string) $part->plotting_role)), 'color' => $color]
                    + (isset($partsFields[$part->plotting_role]) ? ['fields' => $partsFields[$part->plotting_role]] : []));
            }
        });
    }

    /**
     * The general layer of its kind (Kunle, 2026-11-29): the plotting layer everybody in the state plots into (the
     * default of Plot into, KN-MLPP-SG too), or the general e-Charting layer of the cadastral departments. One per kind:
     * making one general makes the one before an ordinary layer again. The flag goes on its Points, Lines and Polygon too.
     */
    public function setGeneral(Layer $parent, bool $on): void
    {
        if (! Layer::generalInstalled() || ! $parent->isPlotting()) return;
        DB::connection('sqlsrv')->transaction(function () use ($parent, $on) {
            if ($on) {
                // One per kind, and for e-Charting one per stage (user, 2026-11-30): Preliminary and Final e-Charting are both general.
                $kind = Layer::layerKindInstalled() ? ($parent->layer_kind ?? null) : null;
                $old = Layer::query()->where('is_general', 1)->where('geometry_type', $parent->geometry_type)->whereKeyNot($parent->id)
                    ->when(Layer::layerKindInstalled(), fn ($q) => $kind === null ? $q->whereNull('layer_kind') : $q->where('layer_kind', $kind))->pluck('id')->all();
                if ($old) Layer::query()->whereIn('id', $old)->orWhereIn('parent_id', $old)->update(['is_general' => 0]);
            }
            Layer::query()->where('id', $parent->id)->orWhere('parent_id', $parent->id)->update(['is_general' => $on ? 1 : 0]);
        });
        Log::info('Survey general layer set', ['layer' => $parent->id, 'kind' => $parent->geometry_type, 'on' => $on]);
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
        if (! $parts->has(['points', 'lines', 'polygon'])) throw ValidationException::withMessages(['plotting_layer' => 'This plotting layer is missing one of its three layers.']);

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
            // A plot marked by a point (Preliminary e-Charting, CR item 10, 2026-12-01): the point carries the plot's details
            // (file numbers, plot no., land use ...) in the Points layer's own fields; never its keys.
            if (is_array($p['attributes'] ?? null)) $in += array_diff_key($p['attributes'], array_flip(Layer::REF_KEYS));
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
                // A curved side (Kunle, 2026-12-04, as ArcMap's Parcel Details): its radius (+ right, - left), arc length and chord.
                'radius' => $l['radius'] ?? null, 'arc_length' => $l['arc_length'] ?? null, 'chord' => $l['chord'] ?? null,
            ], 'Line ' . ($i + 1))];
        }
        if ($poly) {
            $ring = (array) ($poly['ring'] ?? []);
            if ($ring && $ring[0] !== end($ring)) $ring[] = $ring[0];
            $g = $this->geometry(['type' => 'Polygon', 'coordinates' => [$ring]], 'polygon');
            if (! $g) throw ValidationException::withMessages(['plotting_layer' => 'The plot is not a closed shape of at least three beacons.']);
            // The attributes typed for the plot when it was drawn (e-Charting: the attribute form after the shape).
            $typed = array_diff_key(is_array($poly['attributes'] ?? null) ? $poly['attributes'] : [], array_flip(Layer::REF_KEYS + ['SheetID' => 'SheetID']));
            $in = ['plot_no' => $poly['plot_no'] ?? null, 'area_sqm' => $poly['area_sqm'] ?? null, 'area_ha' => $poly['area_ha'] ?? null] + $typed;
            $out['polygon'] = ['geometry' => $g, 'values' => $this->values($parts['polygon'], $in, 'The plot')];
            if ($parent->isCharting()) {
                // The active sheet (Sheet Directory, Kunle 2026-11-29: the UTM sheet in place of the plan): the plot's SheetID.
                // Sent as a plan (desktop 0.4.9, or a map that names the plan): the plan's sheet. The plot keeps no PlanID.
                $sid = $poly['sheet_id'] ?? null;
                if (($sid === null || $sid === '') && ctype_digit((string) ($poly['plan_id'] ?? '')) && ($pp = $parent->planPart())) {
                    $planRow = Feature::where('survey_feature_layer_id', $pp->id)->whereKey((int) $poly['plan_id'])->first();
                    if (! $planRow) throw ValidationException::withMessages(['plotting_layer' => 'The active plan is not in this e-Charting layer: choose it again in the Plan Directory.']);
                    $sid = ((array) $planRow->attribute_values)['SheetID'] ?? null;
                }
                $out['sheet_id'] = $this->sheetId($sid);
                if ($out['sheet_id'] === null && collect((array) $parts['polygon']->fields)->contains(fn ($f) => ($f['name'] ?? null) === 'SheetID')) {
                    throw ValidationException::withMessages(['plotting_layer' => 'Set the plan first: Plan Directory, then Set as Active Plan (the plan needs its Sheet).']);
                }
            }
        }

        return $out + ['parent' => $parent, 'parts' => $parts];
    }

    /**
     * Writes the plotting into the three layers in one go, with the Plot Fabric keys (Kunle, 2026-11-28). The plot
     * first (an e-Charting plot carries its SheetID); then its points, each with the plot's OBJECTID as PlotID; then
     * its lines, each with PlotID, Sequence (its order round the plot) and the OBJECTIDs of its two end points. Points and lines are kept per plot: a corner or boundary shared with a neighbouring
     * plot is saved again for this plot, with this plot's PlotID, on top of the neighbour's. Within the plot, a beacon
     * already there (same number, or the same place when it has none) and a line already there (same two beacons,
     * either way round) are kept once; the same plot shape is kept once. A plot no. already used for a different
     * shape is refused. With a plan, the shapes are linked to it (those already saved without a plan too).
     *
     * @return array{points:int, points_kept:int, lines:int, lines_kept:int, polygon:string}
     */
    public function save(array $v, ?int $planId, ?User $by, array $stamp = [], ?string $byName = null): array
    {
        $parts = $v['parts'];
        $byName = mb_substr($byName ?? (string) $by?->name, 0, 255);
        $res = ['points' => 0, 'points_kept' => 0, 'lines' => 0, 'lines_kept' => 0, 'polygon' => 'none'];
        // The KLAES user who drew it, so the map counts the shapes as theirs and offers Delete / Move Point (2026-12-01:
        // every plotted shape had been saved with the name only, so nobody but the layer's maker could delete one).
        // A portal save's stamp sets created_by null itself, and the stamp wins.
        $stamp += $by ? ['created_by' => (int) $by->id, 'updated_by' => (int) $by->id] : [];

        DB::connection('sqlsrv')->transaction(function () use ($v, $parts, $planId, $byName, $stamp, &$res) {
            $add = fn (Layer $l, array $geometry, array $values) => Feature::create(['survey_feature_layer_id' => $l->id, 'geometry' => $geometry,
                'attribute_values' => $values, 'survey_plan_upload_id' => $planId, 'created_by_name' => $byName] + $stamp);
            $link = function (Feature $f) use ($planId) { if ($planId && ! $f->survey_plan_upload_id) { $f->survey_plan_upload_id = $planId; $f->save(); } };
            // A shape kept from before: its keys filled in where blank (saved before the keys existed).
            $fill = function (Feature $f, array $keys) {
                $vals = (array) $f->attribute_values; $changed = false;
                foreach ($keys as $k => $val) { if (array_key_exists($k, $vals) && ($vals[$k] === null || $vals[$k] === '') && $val !== null) { $vals[$k] = $val; $changed = true; } }
                if ($changed) { $f->attribute_values = $vals; $f->save(); }
            };

            // The plot: the same shape is kept once; its plot no. may not belong to another shape.
            $plot = null;
            if ($v['polygon']) {
                $ring = $this->ringKey($v['polygon']['geometry']);
                $no = $this->key($v['polygon']['values']['plot_no'] ?? null);
                foreach (Feature::where('survey_feature_layer_id', $parts['polygon']->id)->get() as $f) {
                    if ($this->ringKey($f->geometry) === $ring) { $plot = $f; break; }
                    if ($no !== null && $this->key(((array) $f->attribute_values)['plot_no'] ?? null) === $no) {
                        throw ValidationException::withMessages(['plotting_layer' => 'Plot ' . $v['polygon']['values']['plot_no'] . ' is already in ' . $v['parent']->name . ' with a different shape.']);
                    }
                }
                $sheet = $this->withSheet($v);
                if ($plot) { $link($plot); $fill($plot, $sheet); $res['polygon'] = 'kept'; }
                else { $plot = $add($parts['polygon'], $v['polygon']['geometry'], $this->keyed($v['polygon']['values'], $sheet)); $res['polygon'] = 'added'; }
            }
            $pid = $plot ? (int) $plot->id : null;
            $res['plot_id'] = $pid;   // the map opens the new plot's attribute card (2026-11-29)

            // Points: this plot's own, by number; one without a number (X1, X2 ...) by its place.
            $seen = []; $at = [];
            foreach ($this->plotFeatures($parts['points'], $pid) as $f) {
                if (($k = $this->key(((array) $f->attribute_values)['beacon_no'] ?? null)) !== null) $seen[$k] ??= $f;
                $seen[$this->placeKey($f->geometry)] ??= $f;
            }
            foreach ($v['points'] as $p) {
                $k = (! $p['auto'] ? $this->key($p['values']['beacon_no'] ?? null) : null) ?? $this->placeKey($p['geometry']);
                if (isset($seen[$k])) { $f = $seen[$k]; $link($f); $fill($f, ['PlotID' => $pid]); $res['points_kept']++; }
                else { $f = $add($parts['points'], $p['geometry'], $this->keyed($p['values'], ['PlotID' => $pid])); $res['points']++; $seen[$k] = $f; $seen[$this->placeKey($p['geometry'])] ??= $f; }
                $at[$this->placeKey($p['geometry'])] = (int) $f->id;
                if (($bk = $this->key($p['values']['beacon_no'] ?? null)) !== null) $at['#' . $bk] ??= (int) $f->id;
            }

            // Lines: this plot's own, by the pair of beacon numbers, either way round; by their ends when a beacon has no number.
            $seen = [];
            foreach ($this->plotFeatures($parts['lines'], $pid) as $f) {
                $seen[$this->lineKey((array) $f->attribute_values, $f->geometry, false)] ??= $f;
                $seen[$this->lineKey([], $f->geometry, true)] ??= $f;
            }
            foreach ($v['lines'] as $i => $l) {
                $keys = ['PlotID' => $pid, 'Sequence' => $i + 1] + $this->endIds($l, $at);
                $k = $this->lineKey($l['values'], $l['geometry'], $l['auto']);
                if (isset($seen[$k])) { $f = $seen[$k]; $link($f); $fill($f, $keys); $res['lines_kept']++; continue; }
                $f = $add($parts['lines'], $l['geometry'], $this->keyed($l['values'], $keys)); $res['lines']++;
                $seen[$k] = $f; $seen[$this->lineKey([], $l['geometry'], true)] ??= $f;
            }
        });
        Log::info('Survey plotting saved into a plotting layer', ['layer' => $v['parent']->id, 'plan' => $planId, 'result' => $res]);

        return $res;
    }

    /**
     * save() for an ordinary plotting layer; for one registered as versioned, saveInVersion() into the version chosen
     * on the map ($versionId). DEFAULT is protected: a versioned plotting layer without a version is refused.
     */
    public function saveAny(array $v, ?int $planId, $by, $versionId = null, array $stamp = [], ?string $byName = null): array
    {
        $vs = \App\Services\Survey\Gdb\Versions::installed() ? app(\App\Services\Survey\Gdb\Versions::class) : null;
        if (! $vs || ! $vs->isRegistered((int) $v['parent']->id)) {
            // $by is a KLAES user, or a portal surveyor (whose shapes carry the portal stamp instead).
            return $this->save($v, $planId, $by instanceof User ? $by : null, $stamp, $byName);
        }
        // A Super Admin works on DEFAULT itself (user, 2026-11-30): saved as an ordinary plotting is, and kept in DEFAULT's
        // history so the versions reconcile with it.
        $onDefault = $versionId === null || $versionId === '' || (string) $versionId === (string) \App\Services\Survey\Gdb\Versions::DEFAULT_ID;
        if ($onDefault && $by instanceof User && \App\Services\Survey\Gdb\DefaultEdits::allowed($by)) {
            return app(\App\Services\Survey\Gdb\DefaultEdits::class)->run($by, "Super Admin plotting on DEFAULT in {$v['parent']->name}",
                fn () => $this->save($v, $planId, $by, $stamp, $byName));
        }
        $version = ctype_digit((string) $versionId) ? $vs->find((int) $versionId) : null;
        if (! $version || (int) $version->id === \App\Services\Survey\Gdb\Versions::DEFAULT_ID || ! $vs->canEdit($version, $by)) {
            throw ValidationException::withMessages(['plotting_layer' => "{$v['parent']->name} is registered as versioned: Change Version on the map to your own version first (a Super Admin posts it to DEFAULT)."]);
        }
        $res = $this->saveInVersion($v, $version, $planId, $by, $vs);
        // Straight on to DEFAULT (2026-11-30): everybody sees the plot at once; a conflict holds it for a manual Reconcile.
        $auto = $vs->autoPost($vs->find((int) $version->id), $by);

        return $auto === null ? $res : $res + ['auto_post' => $auto];
    }

    /**
     * The same save into a version (2026-11-27: a plotting layer registered as versioned is drawn into only in a
     * version; a Super Admin posts it). The same rules and keys. A shape new in the version has no OBJECTID yet: its
     * key is its version id as a negative number (Versions::keyToId, "n12" = -12), which Versions::post() turns into
     * the real OBJECTID when it reaches DEFAULT. A plan is linked to the shapes made here; those already there keep their own.
     */
    public function saveInVersion(array $v, object $version, ?int $planId, $by, \App\Services\Survey\Gdb\Versions $vs): array
    {
        $parts = $v['parts'];
        $res = ['points' => 0, 'points_kept' => 0, 'lines' => 0, 'lines_kept' => 0, 'polygon' => 'none'];
        $add = function (Layer $l, array $geometry, array $values) use ($vs, $version, $by, $planId) {
            [$key] = $vs->edit($version, $l, 'insert', null, $geometry, $values, $by, $planId);

            return \App\Services\Survey\Gdb\Versions::keyToId($key);
        };
        $inPlot = fn (array $rows, ?int $pid) => array_filter($rows, fn ($f) => ($x = $f['v']['PlotID'] ?? null) === null ? $pid === null : (int) $x === $pid);

        $pid = null;
        if ($v['polygon']) {
            $ring = $this->ringKey($v['polygon']['geometry']);
            $no = $this->key($v['polygon']['values']['plot_no'] ?? null);
            foreach ($vs->read($version, (int) $parts['polygon']->id) as $key => $f) {
                if ($this->ringKey($f['g']) === $ring) { $pid = \App\Services\Survey\Gdb\Versions::keyToId($key); break; }
                if ($no !== null && $this->key($f['v']['plot_no'] ?? null) === $no) {
                    throw ValidationException::withMessages(['plotting_layer' => 'Plot ' . $v['polygon']['values']['plot_no'] . ' is already in ' . $v['parent']->name . ' (' . $vs->fullName($version) . ') with a different shape.']);
                }
            }
            if ($pid !== null) $res['polygon'] = 'kept';
            else { $pid = $add($parts['polygon'], $v['polygon']['geometry'], $this->keyed($v['polygon']['values'], $this->withSheet($v))); $res['polygon'] = 'added'; }
        }

        $seen = []; $at = [];
        foreach ($inPlot($vs->read($version, (int) $parts['points']->id), $pid) as $key => $f) {
            $id = \App\Services\Survey\Gdb\Versions::keyToId($key);
            if (($k = $this->key($f['v']['beacon_no'] ?? null)) !== null) $seen[$k] ??= $id;
            $seen[$this->placeKey($f['g'])] ??= $id;
        }
        foreach ($v['points'] as $p) {
            $k = (! $p['auto'] ? $this->key($p['values']['beacon_no'] ?? null) : null) ?? $this->placeKey($p['geometry']);
            if (isset($seen[$k])) { $id = $seen[$k]; $res['points_kept']++; }
            else { $id = $add($parts['points'], $p['geometry'], $this->keyed($p['values'], ['PlotID' => $pid])); $res['points']++; $seen[$k] = $id; $seen[$this->placeKey($p['geometry'])] ??= $id; }
            $at[$this->placeKey($p['geometry'])] = $id;
            if (($bk = $this->key($p['values']['beacon_no'] ?? null)) !== null) $at['#' . $bk] ??= $id;
        }
        $seen = [];
        foreach ($inPlot($vs->read($version, (int) $parts['lines']->id), $pid) as $f) {
            $seen[$this->lineKey($f['v'], $f['g'], false)] ??= true;
            $seen[$this->lineKey([], $f['g'], true)] ??= true;
        }
        foreach ($v['lines'] as $i => $l) {
            $k = $this->lineKey($l['values'], $l['geometry'], $l['auto']);
            if (isset($seen[$k])) { $res['lines_kept']++; continue; }
            $add($parts['lines'], $l['geometry'], $this->keyed($l['values'], ['PlotID' => $pid, 'Sequence' => $i + 1] + $this->endIds($l, $at))); $res['lines']++;
            $seen[$k] = true; $seen[$this->lineKey([], $l['geometry'], true)] ??= true;
        }
        Log::info('Survey plotting saved into a plotting layer, in a version', ['layer' => $v['parent']->id, 'version' => $version->id, 'plan' => $planId, 'result' => $res]);

        return $res;
    }

    /* ------------------------------------------------------------------ Plot Fabric keys */

    /** The values with these keys set, where the layer has them (a layer made before the keys keeps its own fields). */
    private function keyed(array $values, array $keys): array
    {
        foreach ($keys as $k => $val) if (array_key_exists($k, $values)) $values[$k] = $val;

        return $values;
    }

    /** An e-Charting plot's SheetID (validated()), set where its Polygon has the field. */
    private function withSheet(array $v): array
    {
        return array_filter(['SheetID' => $v['sheet_id'] ?? null], fn ($x) => $x !== null);
    }

    /** A metric_sheets row (UTM / Intelligent Sheet) by id, or null; a wrong id is refused. */
    private function sheetId($id): ?int
    {
        if ($id === null || $id === '') return null;
        $ok = ctype_digit((string) $id) && DB::connection('sqlsrv')->table('metric_sheets')->where('id', (int) $id)->exists();
        if (! $ok) throw ValidationException::withMessages(['plotting_layer' => 'Choose the sheet (UTM / Intelligent Sheet) from the list.']);

        return (int) $id;
    }

    /** The shapes of one plot in a part (those without a plot when $pid is null). */
    private function plotFeatures(Layer $part, ?int $pid)
    {
        $q = Feature::where('survey_feature_layer_id', $part->id);
        if (\Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_layer_features', 'rel_plot_id')) {
            return $pid === null ? $q->whereNull('rel_plot_id')->get() : $q->where('rel_plot_id', $pid)->get();
        }

        return $q->get()->filter(fn ($f) => ($x = ((array) $f->attribute_values)['PlotID'] ?? null) === null ? $pid === null : (int) $x === $pid)->values();
    }

    /** FromPointID / ToPointID of a line: the points at its two ends (by place, else by beacon number). */
    private function endIds(array $l, array $at): array
    {
        $c = $l['geometry']['coordinates'];
        $end = function ($xy, $no) use ($at) {
            $id = $at[$this->placeKey(['coordinates' => $xy])] ?? null;
            if ($id === null && ($k = $this->key($no)) !== null) $id = $at['#' . $k] ?? null;

            return $id;
        };

        return ['FromPointID' => $end(reset($c), $l['values']['from_beacon'] ?? null), 'ToPointID' => $end(end($c), $l['values']['to_beacon'] ?? null)];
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
                // The outline, and any holes (a Buffer's Outside Only, 2026-11-29): each ring closed, at least four points.
                'Polygon' => count($c) >= 1 && count($c) <= 200 && collect($c)->every(fn ($r) => is_array($r) && count($r) >= 4 && count($r) <= 5000 && collect($r)->every($pt)),
            };
        }
        if (! $ok) return null;
        $round = fn ($c) => [round((float) $c[0], 8), round((float) $c[1], 8)];

        return ['type' => $want, 'coordinates' => match ($want) {
            'Point' => $round($g['coordinates']),
            'LineString' => array_map($round, $g['coordinates']),
            'Polygon' => array_map(fn ($r) => array_map($round, $r), array_values($g['coordinates'])),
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
            if ($f['type'] === 'image' || ! empty($f['key'])) { $out[$f['name']] = null; continue; }   // a key: filled on save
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
