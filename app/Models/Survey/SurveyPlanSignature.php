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

    /**
     * Where each signature goes on the surveyor's plan by default, as fractions of the page (user, 2026-12-15):
     * the SG's on the SURVEYOR GENERAL line near the top, under the heading, with the day and month on the
     * "........20.." line below it. Checked By / Passed By sit at the bottom left. The signer drags them into place.
     */
    public const DEFAULT_PLACE = [
        'sg' => ['page' => 1, 'x' => 0.50, 'y' => 0.115, 'w' => 0.17, 'date_x' => 0.505, 'date_y' => 0.163, 'date_w' => 0.13],
        'checked' => ['page' => 1, 'x' => 0.18, 'y' => 0.865, 'w' => 0.14, 'date_x' => null, 'date_y' => null, 'date_w' => null],
        'passed' => ['page' => 1, 'x' => 0.18, 'y' => 0.895, 'w' => 0.14, 'date_x' => null, 'date_y' => null, 'date_w' => null],
    ];

    /** The placement columns are there (migration 2026_12_15_100000). */
    public static function placeable(): bool
    {
        static $has;

        return $has ??= self::installed() && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_plan_signatures', 'place_x');
    }

    /** Where this signature goes on the plan: as saved, or its slot's default. */
    public function placement(): array
    {
        $d = self::DEFAULT_PLACE[$this->slot] ?? self::DEFAULT_PLACE['sg'];
        $v = fn ($col, $key) => self::placeable() && $this->{$col} !== null ? (float) $this->{$col} : $d[$key];

        return [
            'page' => self::placeable() && $this->place_page ? (int) $this->place_page : $d['page'],
            'x' => $v('place_x', 'x'), 'y' => $v('place_y', 'y'), 'w' => $v('place_w', 'w'),
            'date_x' => $v('date_x', 'date_x'), 'date_y' => $v('date_y', 'date_y'), 'date_w' => $v('date_w', 'date_w'),
            'saved' => self::placeable() && $this->place_x !== null,
        ];
    }

    /** The day and month written on the plan's "........20.." line: the year is printed already. */
    public function getDayMonthAttribute(): string
    {
        return $this->signed_at?->format('jS F') ?? '';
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
