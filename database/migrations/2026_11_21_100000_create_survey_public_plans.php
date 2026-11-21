<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | Public Plan details (user, 2026-11-21): the public (GKN) survey plan, printed in the format of the Ministry's samples
 | GURJIYA (a single plot) and BIGGIE 1 (a layout / composite plan). The Application Plan stays the private one.
 | A pop-up shows the entries, backfilled from the upload; the rest are typed and saved here, one row per upload.
 | `fields` = the entries as JSON (keys as in SurveyPublicPlan::FIELDS). Additive: a new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasTable('survey_public_plans')) {
            return;
        }
        Schema::connection('sqlsrv')->create('survey_public_plans', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_plan_upload_id');
            $t->text('fields')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index('survey_plan_upload_id');
        });
        // One live row per upload.
        DB::connection('sqlsrv')->statement('CREATE UNIQUE INDEX ux_survey_public_plans_upload ON survey_public_plans (survey_plan_upload_id) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_public_plans');
    }
};
