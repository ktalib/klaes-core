<?php

use App\Models\Survey\SurveyLayerFeature as Feature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Each shape's box (west / south / east / north, longitude / latitude), filled on save (SurveyLayerFeature::saving), so a
 * large layer is read by area (the map's view; the plot a KADCA building sits in) instead of whole (2026-11-29: the Kano
 * GIS parcels go into the general e-Charting layer as its starting plots, 41,180 of them). Additive: four nullable
 * columns and an index; the shapes already saved get their box here.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasColumn('survey_layer_features', 'bbox_w')) {
            $s->table('survey_layer_features', function (Blueprint $t) {
                $t->decimal('bbox_w', 11, 8)->nullable();
                $t->decimal('bbox_s', 11, 8)->nullable();
                $t->decimal('bbox_e', 11, 8)->nullable();
                $t->decimal('bbox_n', 11, 8)->nullable();
            });
        }
        $db = DB::connection('sqlsrv');
        if (! $db->selectOne("SELECT 1 AS x FROM sys.indexes WHERE object_id = OBJECT_ID('survey_layer_features') AND name = 'survey_layer_features_bbox_index'")) {
            $s->table('survey_layer_features', function (Blueprint $t) {
                $t->index(['survey_feature_layer_id', 'bbox_w', 'bbox_e', 'bbox_s', 'bbox_n'], 'survey_layer_features_bbox_index');
            });
        }
        foreach ($db->table('survey_layer_features')->whereNull('bbox_w')->get(['id', 'geometry']) as $r) {
            $b = Feature::bboxOf(json_decode((string) $r->geometry, true) ?: []);
            if ($b) $db->table('survey_layer_features')->where('id', $r->id)->update(array_combine(['bbox_w', 'bbox_s', 'bbox_e', 'bbox_n'], $b));
        }
    }

    public function down(): void
    {
        // Left in place (additive).
    }
};
