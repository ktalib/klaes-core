<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Layer Properties kept in KLAES (user, 2026-11-24: "do the layer properties settings"): each person's settings for a
 * layer on the survey maps (scale range, symbology, transparency, fields, labels, name), whoever they are signed in as
 * (a KLAES user or a KN-MLPP-SG account); and a feature layer's own default settings for everyone, set by its maker or
 * a Super Admin (as an ArcGIS layer file). JSON. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('survey_map_layer_settings')) {
            $s->create('survey_map_layer_settings', function (Blueprint $t) {
                $t->id();
                $t->string('owner_type', 10);            // user | portal
                $t->unsignedBigInteger('owner_id');
                $t->string('layer_key', 80);             // the Layers panel's key: fl-12, sv, gis-parcels ...
                $t->text('settings');
                $t->timestamps();
                $t->unique(['owner_type', 'owner_id', 'layer_key'], 'survey_map_layer_settings_owner_key');
            });
        }
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'display')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->text('display')->nullable());
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_feature_layers', 'display')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->dropColumn('display'));
        }
        $s->dropIfExists('survey_map_layer_settings');
    }
};
