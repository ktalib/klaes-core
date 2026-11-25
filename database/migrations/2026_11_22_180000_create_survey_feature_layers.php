<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feature layers on the survey maps (Kunle via the user, 2026-11-22): Create Feature defines a layer (point, line or
 * polygon) and its attribute table (field name, alias, type, length); it shows in the map's Layers panel for everyone;
 * shapes are digitised into it and their attributes filled in. Geometry is GeoJSON in WGS84; attributes are JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('survey_feature_layers')) {
            $s->create('survey_feature_layers', function (Blueprint $t) {
                $t->id();
                $t->string('name', 60);
                $t->string('alias', 120)->nullable();
                $t->string('geometry_type', 20);           // point | line | polygon
                $t->text('fields');                         // JSON: [{name, alias, type, length}]
                $t->string('color', 9)->default('#7c3aed');
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        if (! $s->hasTable('survey_layer_features')) {
            $s->create('survey_layer_features', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('survey_feature_layer_id')->index();
                $t->text('geometry');                       // GeoJSON geometry, WGS84
                $t->text('attribute_values')->nullable();   // JSON: {field: value}
                $t->unsignedBigInteger('survey_plan_upload_id')->nullable()->index();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        $s->dropIfExists('survey_layer_features');
        $s->dropIfExists('survey_feature_layers');
    }
};
