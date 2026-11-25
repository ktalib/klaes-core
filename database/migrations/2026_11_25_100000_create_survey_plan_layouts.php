<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | The map's Layout View saved per plan (user, 2026-11-25: "per plan"): paper size and orientation, the data frame,
 | the map's centre and scale, and the page elements (Title, Text, Neatline, Legend, North Arrow, Scale Bar, Scale
 | Text, Picture). One row per plan; `layout` is JSON (App\Services\Survey\PlanLayouts). Web map, portal Digital
 | Plotting and the desktop app all read and write it. Additive: a new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasTable('survey_plan_layouts')) {
            return;
        }
        Schema::connection('sqlsrv')->create('survey_plan_layouts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_plan_upload_id');
            $t->text('layout')->nullable();
            $t->string('source', 20)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index('survey_plan_upload_id');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_plan_layouts');
    }
};
