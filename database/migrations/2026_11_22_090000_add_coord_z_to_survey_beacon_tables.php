<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Z (height) wherever a beacon has X and Y (user, 2026-11-22). Optional: not every beacon has a height.
 * survey_beacon_numbers already has coord_z; the ITS / LPKN / chart coordinates already have elevation.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['survey_beacon_register', 'survey_control_point_register'] as $table) {
            if (Schema::connection('sqlsrv')->hasTable($table) && ! Schema::connection('sqlsrv')->hasColumn($table, 'coord_z')) {
                Schema::connection('sqlsrv')->table($table, fn (Blueprint $t) => $t->decimal('coord_z', 18, 4)->nullable());
            }
        }
        // Plan reference beacons keep their coordinates as typed (nvarchar 40), so Z does too.
        if (Schema::connection('sqlsrv')->hasTable('survey_plan_reference_beacons') && ! Schema::connection('sqlsrv')->hasColumn('survey_plan_reference_beacons', 'coord_z')) {
            Schema::connection('sqlsrv')->table('survey_plan_reference_beacons', fn (Blueprint $t) => $t->string('coord_z', 40)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['survey_beacon_register', 'survey_control_point_register', 'survey_plan_reference_beacons'] as $table) {
            if (Schema::connection('sqlsrv')->hasColumn($table, 'coord_z')) {
                Schema::connection('sqlsrv')->table($table, fn (Blueprint $t) => $t->dropColumn('coord_z'));
            }
        }
    }
};
