<?php

namespace App\Models\Survey;

use Illuminate\Database\Eloquent\Model;

/** One stage reset on a survey plan (user, 2026-11-22): which stage was reopened, why, by whom, and what it held before. */
class SurveyPlanStageReset extends Model
{
    protected $connection = 'sqlsrv';

    protected $table = 'survey_plan_stage_resets';

    protected $guarded = ['id'];

    protected $casts = ['before' => 'array', 'reset_stage' => 'integer', 'from_stage' => 'integer', 'files_set_aside' => 'integer'];

    public function plan()
    {
        return $this->belongsTo(SurveyPlanUpload::class, 'survey_plan_upload_id');
    }
}
