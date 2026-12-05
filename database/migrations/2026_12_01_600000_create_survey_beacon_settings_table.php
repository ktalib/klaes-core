<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable Entries > Survey > Public Beacon Pool (user, 2026-12-01: "the starting serial number should be
 * configurable so that they can be editable"): the beacon settings, one row per key. First key: public_pool_start,
 * {"prefix": "KDJ", "seq": 1}, the number the Public beacon pool issues from. Additive: a new table, no rows (no row =
 * the pool's first number, as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_beacon_settings')) return;

        $s->create('survey_beacon_settings', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('key', 100)->unique('ux_survey_beacon_settings_key');
            $t->string('value', 1000)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_beacon_settings');
    }
};
