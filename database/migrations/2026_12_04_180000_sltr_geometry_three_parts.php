<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use App\Services\Survey\SltrPlotIds;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * SLTR_Geometry with Points, Lines and Plots (user, 2026-12-04: "the point lines and all those things ... just those 3
 * layers", no Sheet table). Made as an e-Charting-type layer (geometry_type charting, layer_kind sltr_geometry) without a
 * Plan part, so a plot drawn on the SLTR map gets its corner points and sides: Points / Lines as Final e-Charting's,
 * the Polygon = Plot ID (start - 1 + OBJECTID, SltrPlotIds) + the SLTR plot fields. The one-part SLTR_Geometry it
 * replaces had no plots: renamed and retired (soft delete), only while empty. Backup in storage/backups.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::layerKindInstalled() || ! Layer::generalInstalled() || ! Layer::geodatabaseInstalled()) return;
        if (Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'sltr_geometry')->exists()) return;
        $old = Layer::query()->whereNull('parent_id')->where('name', 'SLTR_Geometry')->where('geometry_type', 'polygon')->first();
        if ($old && DB::connection('sqlsrv')->table('survey_layer_features')->where('survey_feature_layer_id', $old->id)->whereNull('deleted_at')->exists()) {
            throw new RuntimeException('SLTR_Geometry already has plots: not rebuilt.');
        }
        $final = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_final')->first();
        $finalPart = fn ($role) => $final ? array_values((array) ($final->part($role)?->fields ?: [])) : [];
        if ($old) Storage::disk('local')->put('backups/sltr_geometry_one_part_' . date('Ymd_His') . '.json', json_encode($old->getAttributes(), JSON_PRETTY_PRINT));

        $f = fn ($name, $alias, $type, $length = null, array $more = []) => ['name' => $name, 'alias' => $alias, 'type' => $type, 'length' => $length, 'domain' => null] + $more;
        $polygon = [
            $f('PlotID', 'Plot ID', 'integer', 18, ['key' => true, 'auto' => SltrPlotIds::AUTO]),
            $f('plot_no', 'Plot No.', 'text', 100),
            $f('area_sqm', 'Area (m²)', 'decimal', 18),
            $f('area_ha', 'Area (ha)', 'decimal', 18),
            $f('file_no', 'File No.', 'text', 100),
            $f('layout_name', 'Layout / Scheme', 'text', 150),
            $f('land_use', 'Land Use', 'text', 100),
            $f('zoning', 'Zoning', 'text', 100),
            $f('district', 'District', 'text', 100),
            $f('lga', 'LGA', 'text', 100),
            $f('remarks', 'Remarks', 'text', 400),
        ];
        $admin = \App\Models\User::find(1);
        $common = ['color' => '#16a34a', 'geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'SLTR', 'is_general' => 1,
            'created_by' => $admin?->id, 'created_by_name' => 'KLAES (SLTR map)'];

        DB::connection('sqlsrv')->transaction(function () use ($old, $common, $polygon, $finalPart) {
            if ($old) {
                DB::connection('sqlsrv')->table('survey_feature_layers')->where('id', $old->id)
                    ->update(['name' => 'SLTR_Geometry (one part, retired)', 'alias' => null, 'is_general' => 0, 'deleted_at' => now(), 'updated_at' => now()]);
            }
            $parent = Layer::create($common + ['name' => 'SLTR_Geometry', 'alias' => 'SLTR_Geometry', 'geometry_type' => Layer::CHARTING, 'layer_kind' => 'sltr_geometry', 'fields' => []]);
            foreach (['points' => 'point', 'lines' => 'line', 'polygon' => 'polygon'] as $role => $geom) {
                Layer::create($common + ['name' => 'SLTR_Geometry ' . Layer::PLOTTING_ROLES[$role]['suffix'], 'geometry_type' => $geom, 'parent_id' => $parent->id,
                    'plotting_role' => $role, 'fields' => $role === 'polygon' ? $polygon : $finalPart($role)]);
            }
        });
        Log::info('SLTR_Geometry rebuilt with Points, Lines and Plots (2026-12-04)');
    }

    public function down(): void
    {
        // Left in place: plots may be on it. The retired one-part layer is in the backup.
    }
};
