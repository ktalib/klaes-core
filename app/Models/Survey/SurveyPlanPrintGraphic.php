<?php

namespace App\Models\Survey;

/**
 * Map Graphics on a plan print (Kunle, 2026-11-21), for looks only.
 * `graphics` = {items: [{t: text|arrow|box|north, p: [[x, y], ...], s?: text, u: g|mm}], hidden: ['dist-0', ...]}.
 * u = g: the points are ground co-ordinates (E, N), so they stay on the ground when the scale changes;
 * u = mm: millimetres in the drawing frame (a plan with no beacons to place them by).
 * hidden: the plan's own labels taken off this print (distances, bearings, beacon numbers, plot no., area).
 */
class SurveyPlanPrintGraphic extends SurveyModel
{
    protected $table = 'survey_plan_print_graphics';

    protected $casts = ['graphics' => 'array'];

    public const PRINTS = ['application' => 'Application Plan', 'final' => 'Final Survey Plan', 'composite' => 'Final Survey Plan (Composite)'];

    public const TYPES = ['text', 'arrow', 'box', 'north'];

    public static function installed(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plan_print_graphics');
    }

    /** The saved graphics of one print, or an empty set. */
    public static function for(SurveyPlanUpload $plan, string $print): array
    {
        $g = self::installed() ? self::query()->where('survey_plan_upload_id', $plan->id)->where('print', $print)->value('graphics') : null;
        $g = is_string($g) ? json_decode($g, true) : $g;

        return ['items' => array_values((array) ($g['items'] ?? [])), 'hidden' => array_values((array) ($g['hidden'] ?? []))];
    }
}
