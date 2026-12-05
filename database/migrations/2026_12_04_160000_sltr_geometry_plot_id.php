<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\SltrPlotIds;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * SLTR_Geometry's PlotID (Kunle's layer list + the user's choice, 2026-12-04): a plain number, start - 1 + OBJECTID,
 * filled by KLAES (App\Services\Survey\SltrPlotIds via SurveyLayerFeature::creating). The field goes first on the layer,
 * read-only ('key'); the start (1) is set in Configurable Entries > Survey. Additive: the layer had no plots.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::layerKindInstalled() || ! SltrPlotIds::installed()) return;
        $l = Layer::query()->whereNull('parent_id')->where('layer_kind', Layer::PLANNING)->where('feature_dataset', 'SLTR')->where('is_general', 1)->orderBy('id')->first();
        if ($l && ! collect((array) $l->fields)->contains(fn ($f) => ($f['name'] ?? null) === 'PlotID')) {
            $l->fields = array_merge([['name' => 'PlotID', 'alias' => 'Plot ID', 'type' => 'integer', 'length' => 18, 'domain' => null, 'key' => true, 'auto' => SltrPlotIds::AUTO]], array_values((array) $l->fields));
            $l->saveQuietly();
        }
        if (! DB::connection('sqlsrv')->table('survey_beacon_settings')->where('key', SltrPlotIds::KEY)->exists()) {
            SltrPlotIds::saveStart(1, \App\Models\User::find(1)?->id);
        }
    }

    public function down(): void
    {
        // Left in place: plots may carry their PlotIDs.
    }
};
