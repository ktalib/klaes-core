<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Digital Upload, Stage 1 (Kunle, 2026-12-02): Plotting (COGO) → Raw Upload → Generate Plan → Upload. A digital plan
 * saved in KLAES stays with its surveyor until the Application Plan is uploaded (step 4); only then does it go to the
 * checking unit. submitted_at is that moment. Every plan already there went to its unit when it was uploaded, so it
 * gets its upload time.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasColumn('survey_plan_uploads', 'submitted_at')) {
            $s->table('survey_plan_uploads', fn (Blueprint $t) => $t->dateTime('submitted_at')->nullable());
            DB::connection('sqlsrv')->table('survey_plan_uploads')->whereNull('submitted_at')->update(['submitted_at' => DB::raw('created_at')]);
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_plan_uploads', 'submitted_at')) {
            $s->table('survey_plan_uploads', fn (Blueprint $t) => $t->dropColumn('submitted_at'));
        }
    }
};
