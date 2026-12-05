<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * Plotting_COGO gets a Plan table too (Kunle via the user, 2026-12-04, on the .gdb: "lets add plan here"; SLTR_Geometry
 * and KANGIS Geometry have theirs), so its plots can refer to it: the Plan part copies Preliminary e-Charting's Plan
 * fields and its Polygon takes SheetID after Plot ID, as e-Charting's does. The plots already there keep SheetID blank.
 * The Polygon's fields before are kept in storage/backups.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled() || ! Layer::generalInstalled()) return;
        $cogo = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::PLOTTING)->where('feature_dataset', 'Survey')->whereRaw('LOWER(name) = ?', ['plotting_cogo'])->first();
        $src = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_preliminary')->orderBy('id')->first();
        if (! $cogo || ! $src || $cogo->parts()->where('plotting_role', Layer::PLAN_ROLE)->exists()) return;
        $srcPlan = $src->parts()->where('plotting_role', Layer::PLAN_ROLE)->first();
        $srcPoly = $src->parts()->where('plotting_role', 'polygon')->first();
        $poly = $cogo->parts()->where('plotting_role', 'polygon')->first();
        if (! $srcPlan || ! $srcPoly || ! $poly) return;
        Storage::disk('local')->put('backups/plotting_cogo_plan_' . date('Ymd_His') . '.json', json_encode(['polygon_' . $poly->id => $poly->fields], JSON_PRETTY_PRINT));

        DB::connection('sqlsrv')->transaction(function () use ($cogo, $srcPlan, $srcPoly, $poly) {
            Layer::create([
                'name' => $cogo->name . ' Plan', 'geometry_type' => $srcPlan->geometry_type, 'parent_id' => $cogo->id, 'plotting_role' => Layer::PLAN_ROLE,
                'fields' => $srcPlan->fields ?: [], 'color' => $cogo->color, 'geodatabase' => $cogo->geodatabase, 'feature_dataset' => $cogo->feature_dataset,
                'is_general' => 1, 'created_by' => $cogo->created_by, 'created_by_name' => $cogo->created_by_name,
            ]);
            $fields = $poly->fields ?: [];
            if (! in_array('SheetID', array_column($fields, 'name'), true)) {
                $sheet = collect($srcPoly->fields ?: [])->firstWhere('name', 'SheetID');
                $at = array_search('PlotID', array_column($fields, 'name'), true);
                array_splice($fields, $at === false ? 0 : $at + 1, 0, [$sheet]);
                $poly->fields = $fields; $poly->save();
            }
        });
        Log::info('Plotting_COGO Plan table added');
    }

    public function down(): void
    {
        // Left in place: the backup in storage/backups holds the Polygon fields before.
    }
};
