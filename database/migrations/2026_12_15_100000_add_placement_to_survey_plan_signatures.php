<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Where a signature sits on the surveyor's plan (user, 2026-12-15): the SG signs on the plan itself, on its
 | SURVEYOR GENERAL line near the top, and KLAES writes the signature and the day and month into the plan.
 | Positions are fractions of the page (0-1) from the top-left, so they hold whatever size the plan is drawn at.
 | place_*: the signature image (x, y = its top-left; w = its width). date_*: the day-and-month text (w sets its size).
 | Additive only; nothing stored changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('sqlsrv');
        if (! $schema->hasTable('survey_plan_signatures') || $schema->hasColumn('survey_plan_signatures', 'place_x')) {
            return;
        }
        $schema->table('survey_plan_signatures', function (Blueprint $t) {
            $t->unsignedSmallInteger('place_page')->nullable();
            $t->decimal('place_x', 7, 5)->nullable();
            $t->decimal('place_y', 7, 5)->nullable();
            $t->decimal('place_w', 7, 5)->nullable();
            $t->decimal('date_x', 7, 5)->nullable();
            $t->decimal('date_y', 7, 5)->nullable();
            $t->decimal('date_w', 7, 5)->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('sqlsrv');
        if ($schema->hasColumn('survey_plan_signatures', 'place_x')) {
            $schema->table('survey_plan_signatures', function (Blueprint $t) {
                $t->dropColumn(['place_page', 'place_x', 'place_y', 'place_w', 'date_x', 'date_y', 'date_w']);
            });
        }
    }
};
