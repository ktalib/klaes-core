<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * Kunle's "GIS Interface Layers per Module" (user, 2026-12-04), ST left for later:
 *  - Survey:  general Plotting            -> Plotting_COGO (parts "Plotting_COGO Points / Lines / Polygon")
 *  - KANGIS:  Kano GIS Plots (41,264)     -> Plots, into the KANGIS dataset (still a reference layer elsewhere)
 *             KANGIS                      -> Geometry
 *  - SLTR:    SLTR                        -> SLTR_Geometry (its PlotID field: App\Services\Survey\SltrPlotIds)
 *  - PP & KAMMA: JSI PP                   -> Site Plan_Sketch, one layer for both (GisAreas::SHARED); the empty
 *             KAMMA layer is retired (soft delete) only while it has no shapes.
 * Data only. Each step checks its row first (by id and kind, never by name alone). Backup in
 * storage/app/backups/gis_layers_per_module_<time>.json.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled()) return;
        $db = DB::connection('sqlsrv');
        $general = fn (string $type, ?string $kind, ?string $ds) => Layer::query()->whereNull('parent_id')->where('is_general', 1)->where('geometry_type', $type)
            ->when($kind === null, fn ($q) => $q->whereNull('layer_kind'), fn ($q) => $q->where('layer_kind', $kind))
            ->when($ds, fn ($q) => $q->where('feature_dataset', $ds))->orderBy('id')->first();

        $plotting = $general('plotting', null, 'Survey');
        $gisPlots = Layer::query()->whereNull('parent_id')->where('layer_kind', Layer::GIS_PLOTS)->orderBy('id')->first();
        $kangis = $general('polygon', Layer::PLANNING, 'KANGIS');
        $sltr = $general('polygon', Layer::PLANNING, 'SLTR');
        $jsi = $general('polygon', Layer::PLANNING, 'JSI_PP');
        $kamma = $general('polygon', Layer::PLANNING, 'KAMMA');

        $ids = array_filter([$plotting?->id, $gisPlots?->id, $kangis?->id, $sltr?->id, $jsi?->id, $kamma?->id]);
        $rows = $db->table('survey_feature_layers')->whereIn('id', $ids)->orWhereIn('parent_id', $ids)->get();
        Storage::disk('local')->put('backups/gis_layers_per_module_' . date('Ymd_His') . '.json', json_encode($rows, JSON_PRETTY_PRINT));

        $db->transaction(function () use ($db, $plotting, $gisPlots, $kangis, $sltr, $jsi, $kamma) {
            $set = fn (?Layer $l, array $v) => $l ? $db->table('survey_feature_layers')->where('id', $l->id)->update($v + ['updated_at' => now()]) : 0;

            if ($plotting) {
                $set($plotting, ['name' => 'Plotting_COGO', 'alias' => 'Plotting_COGO']);
                foreach ($plotting->parts()->get() as $p) {
                    $suffix = Layer::PLOTTING_ROLES[$p->plotting_role]['suffix'] ?? null;
                    if ($suffix) $set($p, ['name' => 'Plotting_COGO ' . $suffix]);
                }
            }
            $set($gisPlots, ['name' => 'Plots', 'alias' => 'Plots', 'geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'KANGIS']);
            $set($kangis, ['name' => 'Geometry', 'alias' => 'Geometry']);
            $set($sltr, ['name' => 'SLTR_Geometry', 'alias' => 'SLTR_Geometry']);
            $set($jsi, ['name' => 'Site Plan_Sketch', 'alias' => 'Site Plan_Sketch']);
            if ($kamma && ! $db->table('survey_layer_features')->where('survey_feature_layer_id', $kamma->id)->whereNull('deleted_at')->exists()) {
                $set($kamma, ['deleted_at' => now()]);
            }
        });
        Log::info('GIS layers per module renamed (2026-12-04)');
    }

    public function down(): void
    {
        // Data: put back from the backup file if ever needed.
    }
};
