<?php

namespace App\Models\Survey;

/**
 * A survey plan uploaded for checking (Survey Update 5g-5i, user 2026-11-10), from KLAES or the MLPP-SG
 * portal. The unit chosen on upload (GKN for public / government, Examination/Verification for private)
 * receives it under Checking & Passing (Survey Plan) > Uploaded Survey Plan.
 */
class SurveyPlanUpload extends SurveyModel
{
    protected $table = 'survey_plan_uploads';

    public const DISK = 'local';

    public const UNIT_GKN = 'GKN';
    public const UNIT_EV = 'Examination/Verification';

    /** Unit => the label on the form. */
    public const UNITS = [
        self::UNIT_GKN => 'GKN (Public)',
        self::UNIT_EV  => 'Examination/Verification (Private)',
    ];

    /** The role whose holders receive a unit's uploads. */
    public const UNIT_ROLES = [
        self::UNIT_GKN => 'Survey - GKN',
        self::UNIT_EV  => 'Survey - Examination/Verification',
    ];

    /**
     * Checking & Passing (Survey Plan) is for the head of each unit only (user, 2026-11-21): under GKN > Head of GKN
     * Unit, and Examination/Verification > Head of Examination/Verification.
     */
    public const HEAD_ROLES = [
        self::UNIT_GKN => 'Survey - Head of GKN Unit',
        self::UNIT_EV  => 'Survey - Head of Examination/Verification',
    ];

    public static function isUnitHead(?\App\Models\User $u, string $unit): bool
    {
        if (! $u) return false;

        return $u->isSuperAdmin() || (isset(self::HEAD_ROLES[$unit]) && $u->canDo(self::HEAD_ROLES[$unit], 'view'));
    }

    public const TYPES = ['Final Survey Plan', 'Application Plan'];

    /**
     * What Stage 1 uploads (Kunle, 2026-12-02: "what they are uploading is application plan"; it becomes the Final
     * Survey Plan only at stage 3). Older plans keep the type they were given.
     */
    public const UPLOAD_TYPES = ['Application Plan'];

    /** Digital Upload's Raw Upload (2026-12-02): the plan's raw survey data as well as a plan image or PDF. */
    public const RAW_FILE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'csv', 'txt', 'dxf', 'zip'];

    public const FILE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff'];

    /** The coordinate systems a plan's X / Y can be in (Survey Plan Check, user 2026-11-12), by EPSG code. */
    public const COORD_SYSTEMS = [
        // Minna / UTM Zone 32N first: the default (user's surveyor, 2026-11-13; the Beacon Register's own system).
        '26332' => 'Minna / UTM Zone 32N',
        '26391' => 'NTM West Belt (Minna)',
        '26392' => 'NTM Mid Belt (Minna)',
        '26393' => 'NTM East Belt (Minna)',
        '32632' => 'UTM 32N (WGS 84)',
    ];

    public function getCoordSystemLabelAttribute(): ?string
    {
        return $this->coord_system ? (self::COORD_SYSTEMS[$this->coord_system] ?? $this->coord_system) : null;
    }

    protected $casts = ['file_size' => 'integer', 'plot_data' => 'array', 'checked_at' => 'datetime', 'submitted_at' => 'datetime'];

    /*
     | Survey Plan Management (user, Recording 5, 2026-11-16): a Manual Upload is a scanned / hard copy plan with its
     | coordinate system and one reference beacon; a Digital Plotting has no file, its beacons and traverse are plotted
     | on the map (plot_data). Plans from before have no method: they are all manual uploads.
     */
    public const METHOD_MANUAL = 'manual';
    public const METHOD_DIGITAL = 'digital';

    public const METHODS = [
        self::METHOD_MANUAL => 'Manual Upload',
        self::METHOD_DIGITAL => 'Digital Plotting',
    ];

    /**
     * Digital Plotting sends the plotting to the checking unit in one of these (Kunle, 2026-11-17: "automatically send the
     * data in the selected format to the person that will check ... either the format or the traverse with the reference
     * beacon details"). The traverse sheet is made from the saved plotting; the others are built by the card and attached.
     */
    public const CHECK_FORMATS = [
        'traverse' => 'Traverse + reference beacon details (CSV)',
        'shp'      => 'Shapefile',
        'gdb'      => 'Geodatabase',
        'dxf'      => 'DXF (CAD)',
        'geojson'  => 'GeoJSON',
        'kml'      => 'KML (Google Earth)',
        'csv'      => 'CSV (points)',
    ];
    public const CHECK_FILE_TYPES = ['zip', 'dxf', 'geojson', 'json', 'kml', 'csv'];

    public function getMethodAttribute(): string
    {
        return $this->plan_method === self::METHOD_DIGITAL ? self::METHOD_DIGITAL : self::METHOD_MANUAL;
    }

    public function getMethodLabelAttribute(): string
    {
        return self::METHODS[$this->method];
    }

    public function isDigital(): bool
    {
        return $this->method === self::METHOD_DIGITAL;
    }

    /** Manual includes the plans from before the split (no method). */
    public function scopeOfMethod($q, ?string $method)
    {
        return match ($method) {
            self::METHOD_DIGITAL => $q->where('plan_method', self::METHOD_DIGITAL),
            self::METHOD_MANUAL => $q->where(fn ($w) => $w->whereNull('plan_method')->orWhere('plan_method', '<>', self::METHOD_DIGITAL)),
            default => $q,
        };
    }

    public static function installed(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plan_uploads');
    }

    public function portalAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SurveyorPortalAccount::class, 'surveyor_portal_account_id');
    }

    public function getSourceLabelAttribute(): string
    {
        return $this->source === 'portal' ? 'KN-MLPP-SG Portal' : 'KLAES (Web)';
    }

    /*
     | The four stages (Kunle, 2026-11-18; reworked by the user's whiteboard, 2026-12-15), each with its own owner:
     |   1 Submission/Upload    the surveyor: Upload (manual), or Plot then Upload (digital);
     |   2 Checking and Passing the checking unit: Download, Check, then
     |                            corrections:    Mark for corrections, Upload corrections -> back to the surveyor (stage 3);
     |                            no corrections: Sign (Checked By / Passed By), Upload for final signing -> the SG (stage 4);
     |   3 Correction           only when stage 2 found corrections: the surveyor downloads, effects the corrections and
     |                          uploads back to stage 2, which checks it again (as many rounds as it takes);
     |   4 SG Signature         SG/DSG only: download and check, sign electronically, upload / print.
     | `stage` holds the last stage done, so 1 = uploaded (or corrected) and waiting for the check, 4 = signed.
     | Stage 2 done with no corrections skips stage 3: the plan goes straight to stage 4. stage = 3 is only left by plans
     | from before 2026-12-15, whose surveyor uploaded a final survey plan; they wait for the SG as before.
     */
    public const STAGE_UPLOADED = 1;
    /** Checked: with corrections it waits for the surveyor (stage 3), without them for the SG (stage 4). */
    public const STAGE_CORRECTION = 2;
    /** Kept for plans from before 2026-12-15 (final survey plan uploaded); the correction stage never stops here. */
    public const STAGE_FINAL = 3;
    public const STAGE_SIGNED = 4;

    /** The stage names, by stage (user's whiteboard, 2026-12-15). */
    public const STAGES = [
        1 => 'Submission/Upload',
        2 => 'Checking and Passing',
        3 => 'Correction',
        4 => 'SG Signature',
    ];

    /** Whose step it is, by stage. */
    public const STAGE_OWNERS = [
        1 => 'Surveyor',
        2 => 'Checking unit',
        3 => 'Surveyor',
        4 => 'SG/DSG only',
    ];

    /**
     * The steps listed on a stage's box in the tracker, as [step number, label] (user's whiteboard, 2026-12-15).
     * Stage 2 has two step 3s: one for each answer to "Any corrections?".
     */
    public const STAGE_STEPS = [
        2 => [
            [1, 'Download'],
            [2, 'Check'],
            [3, 'Mark for corrections (if corrections)'],
            [3, 'Sign (if no corrections)'],
            [4, 'Upload corrections, back to the surveyor (if corrections) or Upload for final signing, to the SG (if no corrections)'],
        ],
        3 => [[1, 'Download'], [2, 'Effect corrections'], [3, 'Upload back to Stage 2']],
        4 => [[1, 'Download and check'], [2, 'Sign'], [3, 'Upload / Print']],
    ];

    /** Stage 1's steps by method: a manual plan is one upload; a digital one is plotted, then uploaded. */
    public const STAGE1_STEPS = [
        self::METHOD_MANUAL => [[1, 'Upload (Manual)']],
        self::METHOD_DIGITAL => [[1, 'Plot (Digital)'], [2, 'Upload (Digital)']],
    ];

    /** The steps of a stage for this plan, as [step number, label]. */
    public function stageSteps(int $n): array
    {
        return $n === 1 ? (self::STAGE1_STEPS[$this->method] ?? []) : (self::STAGE_STEPS[$n] ?? []);
    }

    /** What the plan is waiting for, by `stage`. */
    public const STAGE_STATUS = [
        self::STAGE_UPLOADED => 'Awaiting check',
        self::STAGE_CORRECTION => 'With the surveyor for correction (stage 3)',
        self::STAGE_FINAL => 'Awaiting SG signature',
        self::STAGE_SIGNED => 'Signed',
    ];

    /** The status column's value per stage (30 characters at most). */
    public const STAGE_CODES = [
        self::STAGE_UPLOADED => 'Submitted',
        self::STAGE_CORRECTION => 'Corrections Sent',
        self::STAGE_FINAL => 'Awaiting Signature',
        self::STAGE_SIGNED => 'Signed',
    ];

    /** Stage 2's two questions (Kunle, 2026-11-18). */
    public const CHECK_LOCATIONS = [
        'falls'     => 'Map falls on location',
        'not_falls' => 'Map does not fall on location (redraw)',
    ];
    public const CHECK_RESULTS = [
        'corrections' => 'Corrections',
        'none'        => 'No corrections',
    ];

    public const SIGN_DIGITAL = 'digital';
    public const SIGN_MANUAL = 'manual';

    /** Holders of these roles sign at stage 4 (SG Signature). */
    public const SIGNING_ROLES = ['Survey - SG', 'Survey - DSG'];

    public function files()
    {
        // A reset stage's files are kept but set aside (reset_at), so they no longer count as the plan's current ones.
        return $this->hasMany(SurveyPlanFile::class, 'survey_plan_upload_id')->whereNull('reset_at')->orderBy('id');
    }

    /** Stage resets, newest first (user, 2026-11-22). */
    public function stageResets()
    {
        return $this->hasMany(SurveyPlanStageReset::class, 'survey_plan_upload_id')->orderByDesc('id');
    }

    /** The Application Plan's entries saved from the pop-up (user, 2026-11-17). */
    public function applicationPlan()
    {
        return $this->hasOne(SurveyApplicationPlan::class, 'survey_plan_upload_id');
    }

    /** The public (GKN) plan print's saved entries (user, 2026-11-21). */
    public function publicPlan()
    {
        return $this->hasOne(SurveyPublicPlan::class, 'survey_plan_upload_id');
    }

    public function referenceBeacons()
    {
        return $this->hasMany(SurveyPlanReferenceBeacon::class, 'survey_plan_upload_id')->orderBy('sort')->orderBy('id');
    }

    public function getStageNoAttribute(): int
    {
        return max(1, min(4, (int) ($this->stage ?: 1)));
    }

    /**
     * Stages below the furthest one that were reset on their own (user, 2026-11-22), e.g. [2] when a signed plan's
     * Check was reset: stage 2 is open again while 3 and 4 stay done.
     */
    public function reopenedStages(): array
    {
        $out = array_map('intval', array_filter(explode(',', (string) ($this->reopened_stages ?? '')), 'strlen'));
        $out = array_values(array_unique(array_filter($out, fn ($n) => $n >= 2 && $n < $this->stage_no)));
        sort($out);

        return $out;
    }

    /** Stage 2 passed the plan with no corrections: it goes to the SG (stage 4) without stage 3. */
    public function passedCheck(): bool
    {
        return $this->stage_no >= self::STAGE_CORRECTION && $this->check_result === 'none';
    }

    /** How many times the surveyor sent a corrected plan back to stage 2. */
    public function correctionRounds(): int
    {
        return $this->files->where('kind', SurveyPlanFile::KIND_CORRECTED)->count();
    }

    /**
     * Stage 3 was never needed: the plan passed its first check. A plan corrected in an earlier round, or one from
     * before 2026-12-15 with a final survey plan, did go through it.
     */
    public function correctionSkipped(): bool
    {
        return $this->passedCheck() && $this->correctionRounds() === 0 && ! $this->latestFile(SurveyPlanFile::KIND_FINAL);
    }

    public function isStageDone(int $n): bool
    {
        if ($n === 1 && ! $this->isSubmitted()) return false;   // a digital plan still with its surveyor (2026-12-02)
        if ($n === 3 && $this->passedCheck()) {
            // Stage 3 is done only if the plan went through it (an earlier round, or the old final survey plan).
            return ! $this->correctionSkipped() && ! in_array(3, $this->reopenedStages(), true);
        }

        return $n <= $this->stage_no && ! in_array($n, $this->reopenedStages(), true);
    }

    /** The stage can be worked now: the next one, or one reset on its own. */
    public function isStageOpen(int $n): bool
    {
        if ($n < 2 || $n > 4) return false;
        // A KLAES digital plan is still with its surveyor until its Application Plan is uploaded (2026-12-02).
        if ($n === 2 && ! $this->isSubmitted()) return false;
        if (in_array($n, $this->reopenedStages(), true)) return true;

        return match ($n) {
            2 => $this->stage_no === self::STAGE_UPLOADED,
            // Correction: only after a check that found corrections.
            3 => $this->stage_no === self::STAGE_CORRECTION && ! $this->passedCheck(),
            // SG Signature: straight after a check with no corrections (or an old plan's final survey plan).
            4 => $this->stage_no === self::STAGE_FINAL || ($this->stage_no === self::STAGE_CORRECTION && $this->passedCheck()),
        };
    }

    /**
     * Generate Plan makes the Final Survey Plan (and Composite) only once the plan has passed its check; before that,
     * and while it is being corrected (stage 3), it makes the Application Plan.
     */
    public function generatesFinal(): bool
    {
        return $this->isStageDone(self::STAGE_CORRECTION) && ! $this->isStageOpen(3);
    }

    /**
     * Sent to the checking unit (2026-12-02). Every manual plan, portal plan and plan from before is sent when uploaded;
     * a KLAES digital plan only at Stage 1 step 2 (Upload).
     */
    public function isSubmitted(): bool
    {
        return ! array_key_exists('submitted_at', $this->attributes) || $this->submitted_at !== null;
    }

    /** The stage open now (a reset stage first); a signed plan stays on 4. */
    public function getStepNoAttribute(): int
    {
        if (! $this->isSubmitted()) return 1;
        if ($re = $this->reopenedStages()) return $re[0];
        if ($this->stage_no === self::STAGE_SIGNED) return 4;
        if ($this->stage_no === self::STAGE_CORRECTION && $this->passedCheck()) return 4;

        return $this->stage_no + 1;
    }

    public function getStageLabelAttribute(): string
    {
        if ($this->reopenedStages()) return self::STAGES[$this->step_no] . ' (reset)';

        return $this->stage_no === self::STAGE_SIGNED ? 'Signed' : self::STAGES[$this->step_no];
    }

    public function getCheckLocationLabelAttribute(): ?string
    {
        return self::CHECK_LOCATIONS[$this->check_location] ?? null;
    }

    public function getCheckResultLabelAttribute(): ?string
    {
        return self::CHECK_RESULTS[$this->check_result] ?? null;
    }

    public function getStageStatusAttribute(): string
    {
        if (! $this->isSubmitted()) return 'With the surveyor: Plot, then Upload';
        if ($re = $this->reopenedStages()) {
            return 'Stage ' . implode(' and ', $re) . ' reset: awaiting ' . implode(' and ', array_map(fn ($n) => self::STAGES[$n], $re)) . ' again';
        }
        if ($this->stage_no === self::STAGE_CORRECTION && $this->passedCheck()) return 'Passed: awaiting SG signature (stage 4)';
        if ($this->stage_no === self::STAGE_UPLOADED && $this->check_result === 'corrections') return 'Corrected: awaiting check again';

        return self::STAGE_STATUS[$this->stage_no];
    }

    /** The plan's signatures (stage 2 Checked By / Passed By, stage 4 SG), the ones not set aside by a reset. */
    public function signatures()
    {
        return $this->hasMany(SurveyPlanSignature::class, 'survey_plan_upload_id')->whereNull('reset_at')->orderBy('id');
    }

    /** The current signature in a slot (checked | passed), or null. */
    public function signatureIn(string $slot): ?SurveyPlanSignature
    {
        if (! SurveyPlanSignature::installed()) return null;

        return $this->signatures->where('slot', $slot)->sortByDesc('id')->first();
    }

    /**
     * Stage 2's marked pages for the current round: those sent after the last corrected plan came back, so stage 3 shows
     * only what is still to be corrected. Earlier rounds stay in the Files tab.
     */
    public function currentCorrections()
    {
        $after = $this->latestFile(SurveyPlanFile::KIND_CORRECTED)?->id ?? 0;

        return $this->files->where('kind', SurveyPlanFile::KIND_CORRECTION)->filter(fn ($f) => $f->id > $after)->values();
    }

    /**
     * The plan the SG signs on (stage 4, user 2026-12-15): the newest copy of the surveyor's plan, i.e. stage 2's
     * signed copy, the last corrected plan, a legacy final, the digital Application Plan, or else the first upload.
     * ['path' => disk path, 'name' => file name, 'file' => SurveyPlanFile or null for the first upload], or null.
     */
    public function signBase(): ?array
    {
        $f = $this->files->whereIn('kind', [SurveyPlanFile::KIND_CHECKED, SurveyPlanFile::KIND_CORRECTED, SurveyPlanFile::KIND_FINAL, SurveyPlanFile::KIND_APPLICATION])
            ->filter(fn ($x) => $x->file_path && $x->file_path !== SurveyPlanFile::GENERATED_TRAVERSE)->sortByDesc('id')->first();
        if ($f) {
            return ['path' => $f->file_path, 'name' => $f->file_name ?: basename($f->file_path), 'file' => $f];
        }

        return $this->file_path ? ['path' => $this->file_path, 'name' => $this->file_name ?: basename($this->file_path), 'file' => null] : null;
    }

    /** The newest file of a kind (final / signed / correction), or null. */
    public function latestFile(string $kind): ?SurveyPlanFile
    {
        return $this->files->where('kind', $kind)->sortByDesc('id')->first();
    }
}
