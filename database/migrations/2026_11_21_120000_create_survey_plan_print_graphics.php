<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Map Graphics on the plan prints (Kunle, 2026-11-21): text, arrows, boxes and north arrows added on the Application
 | Plan, Final Survey Plan and Final Survey Plan (Composite) prints, plus the plan labels taken off the print. For looks
 | only: nothing here changes the plan's beacons, area or checks. One row per plan per print; `graphics` is JSON
 | {items: [...], hidden: [...]}. Additive: a new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasTable('survey_plan_print_graphics')) {
            return;
        }
        Schema::connection('sqlsrv')->create('survey_plan_print_graphics', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_plan_upload_id');
            $t->string('print', 20);
            $t->text('graphics')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['survey_plan_upload_id', 'print']);
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_plan_print_graphics');
    }
};
