<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TP No. on a beacon request (user, 2026-11-19): every survey job has one, and surveyors were typing it into
 * Plot No. for want of a field (BRQ-2026-0002). Additive and nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasColumn('survey_beacon_requests', 'tp_no')) {
            Schema::connection('sqlsrv')->table('survey_beacon_requests', function (Blueprint $t) {
                $t->string('tp_no', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('survey_beacon_requests', 'tp_no')) {
            Schema::connection('sqlsrv')->table('survey_beacon_requests', function (Blueprint $t) {
                $t->dropColumn('tp_no');
            });
        }
    }
};
