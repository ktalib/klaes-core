<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The general layers (Kunle, 2026-11-29): one general plotting layer everybody in the state plots into (the default of
 * Plot into, KN-MLPP-SG surveyors included) and one general e-Charting layer for the cadastral departments. People may
 * still make their own plotting / e-Charting layer. The flag is on the plotting layer and on its Points, Lines and
 * Polygon. Set by a Super Admin; one general layer per kind. Additive: a new column, default 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'is_general')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->boolean('is_general')->default(false);
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_feature_layers', 'is_general')) {
            $s->table('survey_feature_layers', fn (Blueprint $t) => $t->dropColumn('is_general'));
        }
    }
};
