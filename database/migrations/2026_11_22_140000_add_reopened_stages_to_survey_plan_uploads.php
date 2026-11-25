<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stages reset on their own (user, 2026-11-22): resetting stage 2 of a signed plan reopens the Check only; stages 3
 * and 4 stay done. `stage` keeps the furthest stage reached; reopened_stages lists the stages below it opened again
 * ("2" or "2,3"), cleared as each is redone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasColumn('survey_plan_uploads', 'reopened_stages')) {
            Schema::connection('sqlsrv')->table('survey_plan_uploads', fn (Blueprint $t) => $t->string('reopened_stages', 20)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('survey_plan_uploads', 'reopened_stages')) {
            Schema::connection('sqlsrv')->table('survey_plan_uploads', fn (Blueprint $t) => $t->dropColumn('reopened_stages'));
        }
    }
};
