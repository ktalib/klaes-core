<?php

namespace App\Models\Survey;

/**
 * The map's Layout View of one plan (user, 2026-11-25): see App\Services\Survey\PlanLayouts for the JSON.
 * One row per plan; written by the web map, Digital Plotting (with the plan) and the desktop app.
 */
class SurveyPlanLayout extends SurveyModel
{
    protected $table = 'survey_plan_layouts';

    protected $casts = ['layout' => 'array'];

    public static function installed(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plan_layouts');
    }
}
