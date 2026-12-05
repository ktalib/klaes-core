<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * Kunle on the Data Catalog (via the user, 2026-12-04):
 *  - "change the 2nd KADCA to Building_Plan": the KADCA dataset's building layer is renamed Building_Plan.
 *  - "Geometry and Plots will follow the same data model as e-Charting": KANGIS › Geometry (an empty 10-field planning
 *    layer) is retired and made again as an e-Charting layer (Plan, Points, Lines, Polygon, Preliminary's fields);
 *    KANGIS › Plots already has e-Charting's polygon fields and gets the two it lacked (Original / Current Allottee).
 *  - "same with SLTR_Geometry": its Points and Polygon take Preliminary e-Charting's fields (its Plot ID stays first and
 *    auto; no SheetID, as SLTR has no Sheet table). Only while empty.
 * Every row changed is kept in storage/backups first. Additive otherwise; nothing with shapes on it is reshaped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled() || ! Layer::generalInstalled()) return;
        $db = DB::connection('sqlsrv');
        $has = fn ($id) => $db->table('survey_layer_features')->where('survey_feature_layer_id', $id)->whereNull('deleted_at')->exists();
        $top = fn ($ds, $name) => Layer::query()->whereNull('parent_id')->where('feature_dataset', $ds)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        $src = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_preliminary')->orderBy('id')->first();
        if (! $src) return;
        $srcParts = $src->parts()->orderBy('id')->get()->keyBy('plotting_role');
        $backup = [];

        $db->transaction(function () use ($db, $has, $top, $src, $srcParts, &$backup) {
            // 1. KADCA › KADCA -> Building_Plan
            if ($k = $top('KADCA', 'KADCA')) {
                $backup['kadca'] = $k->getAttributes();
                $k->name = 'Building_Plan'; $k->alias = 'Building_Plan'; $k->save();
            }

            // 2. KANGIS › Geometry as an e-Charting layer
            $old = $top('KANGIS', 'Geometry');
            if ($old && $old->geometry_type !== Layer::CHARTING) {
                if ($has($old->id)) throw new RuntimeException('KANGIS Geometry #' . $old->id . ' holds shapes: not remade.');
                $backup['kangis_geometry_old'] = $old->getAttributes();
                $db->table('survey_feature_layers')->where('id', $old->id)
                    ->update(['name' => 'Geometry (planning, retired)', 'alias' => null, 'is_general' => 0, 'deleted_at' => now(), 'updated_at' => now()]);
                $common = ['color' => $old->color ?: '#0f766e', 'geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'KANGIS', 'is_general' => 1,
                    'created_by' => \App\Models\User::find(1)?->id, 'created_by_name' => 'KLAES (KANGIS map)'];
                $parent = Layer::create($common + ['name' => 'Geometry', 'alias' => 'Geometry', 'geometry_type' => Layer::CHARTING, 'layer_kind' => 'kangis_geometry', 'fields' => []]);
                foreach ($srcParts as $role => $part) {
                    $suffix = trim(substr($part->name, strlen($src->name)));
                    Layer::create($common + ['name' => 'Geometry ' . $suffix, 'geometry_type' => $part->geometry_type, 'parent_id' => $parent->id,
                        'plotting_role' => $role, 'fields' => $part->fields ?: []]);
                }
            }

            // 3. KANGIS › Plots: the allottee fields e-Charting's polygon has
            if (($plots = Layer::query()->whereNull('parent_id')->where('layer_kind', Layer::GIS_PLOTS)->first()) && ($pp = $srcParts->get('polygon'))) {
                $names = array_column($plots->fields ?: [], 'name');
                $add = array_values(array_filter($pp->fields ?: [], fn ($f) => in_array($f['name'], ['OriginalAllottee', 'CurrentAllottee'], true) && ! in_array($f['name'], $names, true)));
                if ($add) { $backup['kangis_plots_fields'] = $plots->fields; $plots->fields = array_merge($plots->fields ?: [], $add); $plots->save(); }
            }

            // 4. SLTR › SLTR_Geometry: Points and Polygon fields as e-Charting's
            if ($sltr = $top('SLTR', 'SLTR_Geometry')) {
                foreach ($sltr->parts()->get() as $part) {
                    $from = $srcParts->get($part->plotting_role);
                    if (! $from || ! in_array($part->plotting_role, ['points', 'polygon'], true) || $has($part->id)) continue;
                    $fields = array_values(array_filter($from->fields ?: [], fn ($f) => $f['name'] !== 'SheetID'));
                    if ($part->plotting_role === 'polygon') {
                        $plotId = collect($part->fields ?: [])->firstWhere('name', 'PlotID');
                        if ($plotId) $fields = array_merge([$plotId], array_values(array_filter($fields, fn ($f) => $f['name'] !== 'PlotID')));
                    }
                    $backup['sltr_' . $part->plotting_role . '_' . $part->id] = $part->fields;
                    $part->fields = $fields; $part->save();
                }
            }
        });

        if ($backup) Storage::disk('local')->put('backups/gis_catalog_kunle_fixes_' . date('Ymd_His') . '.json', json_encode($backup, JSON_PRETTY_PRINT));
        Log::info('GIS catalog fixes (Kunle, 2026-12-04)', ['changed' => array_keys($backup)]);
    }

    public function down(): void
    {
        // Left in place: the backup in storage/backups holds the earlier rows and fields.
    }
};
