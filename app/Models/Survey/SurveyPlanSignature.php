<?php

namespace App\Models\Survey;

use Illuminate\Database\Eloquent\Model;

/**
 * A signature on a survey plan, signed digitally after the signer's Digital Signature Control check:
 * stage 2's "Checked By" and "Passed By" (Kunle, 2026-12-02), and stage 4's Surveyor-General (user, 2026-12-15).
 * Set aside (reset_at) when its stage, or its signatures, are reset.
 */
class SurveyPlanSignature extends Model
{
    protected $connection = 'sqlsrv';

    protected $table = 'survey_plan_signatures';

    protected $guarded = ['id'];

    protected $casts = ['signed_at' => 'datetime', 'reset_at' => 'datetime'];

    public const SLOT_CHECKED = 'checked';
    public const SLOT_PASSED = 'passed';

    /** Stage 4 (SG Signature): the SG or DSG, on the plan's SURVEYOR - GENERAL line with the day and month. */
    public const SLOT_SG = 'sg';

    /** Stage 2's two slots (Checking and Passing). */
    public const SLOTS = [self::SLOT_CHECKED => 'Checked By', self::SLOT_PASSED => 'Passed By'];

    /** Every slot, with the stage it is signed at. */
    public const ALL_SLOTS = [self::SLOT_CHECKED => 'Checked By', self::SLOT_PASSED => 'Passed By', self::SLOT_SG => 'Surveyor-General'];

    public static function stageOf(string $slot): int
    {
        return $slot === self::SLOT_SG ? 4 : 2;
    }

    /** The slots signed at a stage. */
    public static function slotsOf(int $stage): array
    {
        return array_keys(array_filter(self::ALL_SLOTS, fn ($l, $k) => self::stageOf($k) === $stage, ARRAY_FILTER_USE_BOTH));
    }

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
