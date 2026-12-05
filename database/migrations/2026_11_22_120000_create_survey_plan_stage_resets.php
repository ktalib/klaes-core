<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage Reset on survey plans (user, 2026-11-22): a stage that is done can be set back. Nothing is deleted: the
 * stage's files get reset_at (kept, no longer shown as current) and each reset is a row here, with the reason and
 * what the plan held before.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasColumn('survey_plan_files', 'reset_at')) {
            $s->table('survey_plan_files', fn (Blueprint $t) => $t->dateTime('reset_at')->nullable());
        }
        if (! $s->hasTable('survey_plan_stage_resets')) {
            $s->create('survey_plan_stage_resets', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('survey_plan_upload_id')->index();
                $t->unsignedTinyInteger('reset_stage');      // the stage reopened (2, 3 or 4)
                $t->unsignedTinyInteger('from_stage');       // the last stage done before the reset
                $t->string('reason', 1000);
                $t->text('before')->nullable();              // the plan's stage fields before, as JSON
                $t->unsignedInteger('files_set_aside')->default(0);
                $t->unsignedBigInteger('reset_by')->nullable();
                $t->string('reset_by_name')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        $s->dropIfExists('survey_plan_stage_resets');
        if ($s->hasColumn('survey_plan_files', 'reset_at')) {
            $s->table('survey_plan_files', fn (Blueprint $t) => $t->dropColumn('reset_at'));
        }
    }
};
