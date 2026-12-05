<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subtypes on feature layers, as in ArcGIS (user, 2026-11-23): a layer's subtype field (an Integer field), its subtype
 * codes and descriptions, the default subtype, and each subtype's default values and domains per field. JSON. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'subtypes')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->text('subtypes')->nullable());
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_feature_layers', 'subtypes')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->dropColumn('subtypes'));
        }
    }
};
