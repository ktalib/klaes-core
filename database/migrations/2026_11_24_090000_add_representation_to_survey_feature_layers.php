<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Representations on feature layers, as in ArcGIS (Kunle, 2026-11-23, Recording 88 + "What are representations"):
 * the layer's representation rules (symbol layers: fill, line with a gap for double lines, marker, text) kept with
 * the layer; each feature names its rule in its RuleID field and keeps its own changes in its Override field. JSON.
 * Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'representation')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->text('representation')->nullable());
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_feature_layers', 'representation')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->dropColumn('representation'));
        }
    }
};
