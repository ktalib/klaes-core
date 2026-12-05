<?php

namespace App\Models\Survey;

use App\Services\Survey\MapSheets;

/**
 * The entries of a public (GKN) plan's print (user, 2026-11-21), in the format of the Ministry's samples: GURJIYA for a
 * single plot (final survey plan) and BIGGIE 1 for a layout (composite plan). The Application Plan is the private one.
 * One row per survey plan upload; `fields` holds the pop-up's entries by the keys of FIELDS.
 */
class SurveyPublicPlan extends SurveyModel
{
    protected $table = 'survey_public_plans';

    protected $casts = ['fields' => 'array'];

    public const KIND_SINGLE = 'Final Survey Plan';
    public const KIND_LAYOUT = 'Layout (Composite) Plan';
    public const KINDS = [self::KIND_SINGLE, self::KIND_LAYOUT];

    /** The names on the row menu and the pop-up (Kunle, 2026-11-21); the stored values stay as they are. */
    public const KIND_LABELS = [self::KIND_SINGLE => 'Final Survey Plan', self::KIND_LAYOUT => 'Final Survey Plan (Composite)'];

    /** Form entry => label. */
    public const FIELDS = [
        'kind'           => 'Plan kind',
        'file_number'    => 'File Number',
        'computation_no' => 'Computation No.',
        'plan_no'        => 'Plan No.',
        'granted_to'     => 'Land granted to',
        'description'    => 'Layout description',
        'tp_no'          => 'Based on approved TP No.',
        'place'          => 'At (place)',
        'district'       => 'District',
        'lga'            => 'LGA',
        'plot_no'        => 'Plot No.',
        'scale'          => 'Scale',
        'origin'         => 'Origin',
        'coord_beacon'   => 'UTM coordinates of beacon',
        'note'           => 'Note',
        'total_plots'    => 'Total No. of Plots',
        'surveyor'       => 'Surveyor',
        'reg_no'         => 'Registration No.',
        'survey_date'    => 'Date',
        'surveyed_by'    => 'Surveyed by',
        'drawn_by'       => 'Drawn (Charted) by',
        'checked_by'     => 'Checked by',
        'passed_by'      => 'Passed by',
        'metric_sheet'   => 'Metric sheet No.',
        'metric_scale'   => 'Metric sheet scale',
        'imperial_sheet' => 'Imperial sheet',
        'imperial_scale' => 'Imperial sheet scale',
        'prepared_by'    => 'Plan prepared by',
    ];

    /** Names picked from the Survey staff list, or Other + specify (as on the Application Plan). */
    public const PEOPLE_FIELDS = ['surveyor', 'surveyed_by', 'drawn_by', 'checked_by', 'passed_by'];

    public const PREPARED_BY = 'Survey Department, Ministry of Land and Physical Planning Kano State.';

    public static function installed(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_public_plans');
    }

    /** What KLAES already holds for the form, from the upload (development standard 5). */
    public static function fromUpload(SurveyPlanUpload $plan): array
    {
        $beacons = $plan->relationLoaded('referenceBeacons') ? $plan->referenceBeacons : $plan->referenceBeacons()->get();

        return [
            'kind'           => self::KIND_SINGLE,
            'tp_no'          => (string) $plan->tp_no,
            'district'       => (string) $plan->district,
            'lga'            => (string) $plan->lga,
            'plot_no'        => (string) $plan->plot_no,
            // The sample gives the UTM coordinates of the last beacon.
            'coord_beacon'   => (string) ($beacons->last()?->beacon_no ?? ''),
            'surveyor'       => (string) $plan->drawn_by,
            'surveyed_by'    => (string) $plan->drawn_by,
            'drawn_by'       => (string) $plan->drawn_by,
            'metric_sheet'   => (string) $plan->map_sheet_metric,
            'imperial_sheet' => (string) $plan->map_sheet_imperial,
            'imperial_scale' => '1:50,000',
            'prepared_by'    => self::PREPARED_BY,
        ];
    }

    /** The saved entries, with the upload's own details filling anything not yet saved. A saved entry wins. */
    public static function entriesFor(SurveyPlanUpload $plan): array
    {
        $saved = (array) ($plan->relationLoaded('publicPlan') ? $plan->publicPlan?->fields : (self::installed() ? $plan->publicPlan()->first()?->fields : null));
        $own = self::fromUpload($plan);
        $out = [];
        foreach (array_keys(self::FIELDS) as $k) {
            $out[$k] = array_key_exists($k, $saved) ? (string) $saved[$k] : (string) ($own[$k] ?? '');
        }
        $fileNo = trim($out['file_number']);
        if (trim($out['plot_no']) === '' && $fileNo !== '') {
            $out['plot_no'] = SurveyApplicationPlan::plotForFile($fileNo) ?? '';
        }

        return $out;
    }

    /** "57NE" => ['sheet' => 'BICHI NE', 'no' => '57'], as the sample prints it ("WUDIL NW", No. 81). */
    public static function imperialParts(string $code): array
    {
        $code = strtoupper(trim($code));
        if (! isset(MapSheets::IMPERIAL[$code]) || ! preg_match('/^(\d+)([NS][EW])$/', $code, $m)) {
            return ['sheet' => $code, 'no' => ''];
        }

        return ['sheet' => mb_strtoupper(MapSheets::IMPERIAL[$code]) . ' ' . $m[2], 'no' => $m[1]];
    }
}
