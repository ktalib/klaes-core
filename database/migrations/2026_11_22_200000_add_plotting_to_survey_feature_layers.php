<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plotting layers (Daniel via the user, 2026-11-22): a plotting layer is one named layer made of three, Points (the
 * beacons), Lines (the legs between them) and Polygon (the plot). The plotting layer is a survey_feature_layers row of
 * geometry_type 'plotting'; its three layers point to it with parent_id and say which they are in plotting_role.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasColumn('survey_feature_layers', 'parent_id')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->unsignedBigInteger('parent_id')->nullable()->index();
                $t->string('plotting_role', 10)->nullable();   // points | lines | polygon
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_feature_layers', 'parent_id')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->dropIndex(['parent_id']);
                $t->dropColumn(['parent_id', 'plotting_role']);
            });
        }
    }
};
