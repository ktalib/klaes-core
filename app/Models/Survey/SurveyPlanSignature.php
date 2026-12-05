<?php

namespace App\Models\Survey;

use Illuminate\Database\Eloquent\Model;

/**
 * A stage 2 signature on a survey plan (Kunle, 2026-12-02): "Checked By" or "Passed By", signed digitally after the
 * signer's Digital Signature Control check. Set aside (reset_at) when stage 2 is reset.
 */
class SurveyPlanSignature extends Model
{
    protected $connection = 'sqlsrv';

    protected $table = 'survey_plan_signatures';

    protected $guarded = ['id'];

    protected $casts = ['signed_at' => 'datetime', 'reset_at' => 'datetime'];

    public const SLOT_CHECKED = 'checked';
    public const SLOT_PASSED = 'passed';

    public const SLOTS = [self::SLOT_CHECKED => 'Checked By', self::SLOT_PASSED => 'Passed By'];

    public static function installed(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plan_signatures');
    }

    /** The signature image as an inline data URI, for the page and the print (blank when it cannot be read). */
    public function getImageAttribute(): ?string
    {
        return \App\Support\SignatureImage::embeddable($this->signature_path);
    }

    public function plan()
    {
        return $this->belongsTo(SurveyPlanUpload::class, 'survey_plan_upload_id');
    }
}
