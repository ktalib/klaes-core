<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * SLTR_Geometry gets e-Charting's Plan (Sheet) table (Kunle via the user, 2026-12-04: "where is the plan table for
 * SLTR_Geometry please?"; it follows e-Charting's data model). The Plan part copies Preliminary e-Charting's Plan fields
 * and its Plots take SheetID after their Plot ID, as e-Charting's do. Only while the Plots part is empty; the fields
 * before are kept in storage/backups.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled() || ! Layer::generalInstalled()) return;
        $sltr = Layer::query()->whereNull('parent_id')->where('feature_dataset', 'SLTR')->whereRaw('LOWER(name) = ?', ['sltr_geometry'])->first();
        $src = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_preliminary')->orderBy('id')->first();
        if (! $sltr || ! $src || $sltr->parts()->where('plotting_role', Layer::PLAN_ROLE)->exists()) return;
        $srcPlan = $src->parts()->where('plotting_role', Layer::PLAN_ROLE)->first();
        $srcPoly = $src->parts()->where('plotting_role', 'polygon')->first();
        $poly = $sltr->parts()->where('plotting_role', 'polygon')->first();
        if (! $srcPlan || ! $poly) return;
        if (DB::connection('sqlsrv')->table('survey_layer_features')->where('survey_feature_layer_id', $poly->id)->whereNull('deleted_at')->exists()) {
            throw new RuntimeException('SLTR_Geometry Plots holds plots: SheetID not added.');
        }
        Storage::disk('local')->put('backups/sltr_geometry_plan_' . date('Ymd_His') . '.json', json_encode(['polygon_' . $poly->id => $poly->fields], JSON_PRETTY_PRINT));

        DB::connection('sqlsrv')->transaction(function () use ($sltr, $srcPlan, $srcPoly, $poly) {
            Layer::create([
                'name' => $sltr->name . ' Plan', 'geometry_type' => $srcPlan->geometry_type, 'parent_id' => $sltr->id, 'plotting_role' => Layer::PLAN_ROLE,
                'fields' => $srcPlan->fields ?: [], 'color' => $sltr->color, 'geodatabase' => $sltr->geodatabase, 'feature_dataset' => $sltr->feature_dataset,
                'is_general' => 1, 'created_by' => $sltr->created_by, 'created_by_name' => $sltr->created_by_name,
            ]);
            $fields = $poly->fields ?: [];
            if (! in_array('SheetID', array_column($fields, 'name'), true)) {
                $sheet = collect($srcPoly->fields ?: [])->firstWhere('name', 'SheetID');
                $at = array_search('PlotID', array_column($fields, 'name'), true);
                array_splice($fields, $at === false ? 0 : $at + 1, 0, [$sheet]);
                $poly->fields = $fields; $poly->save();
            }
        });
        Log::info('SLTR_Geometry Plan table added');
    }

    public function down(): void
    {
        // Left in place: the backup in storage/backups holds the Plots fields before.
    }
};
