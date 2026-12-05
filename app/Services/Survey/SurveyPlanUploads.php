<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyorListEntry;
use App\Models\Survey\SurveyorPortalAccount;
use App\Models\Survey\SurveyorPortalNotification;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Models\User;
use App\Services\UserNotificationService;
use App\Support\AddressBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Survey Plan Upload (Survey Update 5g-5i, user 2026-11-10), shared by the KLAES page and the MLPP-SG
 * portal: the short form's rules, the save, and the notices: the unit chosen (GKN or
 * Examination/Verification), the SG and DSG and the Super Admins on the staff bell; the uploader gets a confirmation.
 */
class SurveyPlanUploads
{
    public const OTHER = 'other';

    public function __construct(private UserNotificationService $bell)
    {
    }

    /**
     * The short form's fields, validated. $staff adds the surveyor pick for "Drawn by".
     * $method (Recording 5, 2026-11-16): a Manual Upload needs the plan file and one reference beacon; a Digital
     * Plotting has no file, but the plotted beacons in traverse order (the first is the reference) and its lines.
     */
    public function validated(Request $r, bool $staff, string $method = Plan::METHOD_MANUAL): array
    {
        $digital = $method === Plan::METHOD_DIGITAL;
        $districts = \App\Http\Controllers\Survey\LookupController::options('districts');
        $d = $r->validate([
            'unit'           => ['required', Rule::in(array_keys(Plan::UNITS))],
            // Stage 1 uploads the Application Plan (Kunle, 2026-12-02); the Final Survey Plan comes at stage 3.
            'plan_type'      => ['required', Rule::in(Plan::UPLOAD_TYPES)],
            'plot_no'        => 'nullable|string|max:100',
            // TP No. (user, 2026-11-18): the TP list (as the Application Plan's Plan No.), or Other + specify.
            'tp_no'          => ['nullable', 'string', 'max:120', function ($attr, $v, $fail) {
                if ($v !== self::OTHER && ! in_array(mb_strtoupper(trim((string) $v)), array_map('mb_strtoupper', \App\Models\Survey\SurveyApplicationPlan::planNoChoices()), true)) {
                    $fail('Choose the TP No. from the list, or Other.');
                }
            }],
            'tp_no_other'    => ['nullable', 'string', 'max:120', Rule::requiredIf(fn () => $r->input('tp_no') === self::OTHER)],
            'district'       => ['required', 'string', 'max:150', Rule::in(array_merge($districts, [self::OTHER]))],
            'district_other' => ['nullable', 'string', 'max:150', Rule::requiredIf(fn () => $r->input('district') === self::OTHER)],
            'lga'            => ['required', Rule::in(CompensationListReader::LGAS)],
            // Digital Plotting: the format the checker receives, and the file the card built in it (2026-11-18).
            'checker_format' => [$digital ? 'required' : 'nullable', Rule::in(array_keys(Plan::CHECK_FORMATS))],
            'checker_file'   => ['nullable', 'file', 'max:51200', Rule::requiredIf(fn () => $digital && $r->filled('checker_format') && $r->input('checker_format') !== 'traverse'),
                function ($attr, $file, $fail) {
                    if (! in_array(strtolower($file->getClientOriginalExtension()), Plan::CHECK_FILE_TYPES, true)) $fail('The plotted data file is not in a format the checker can open.');
                }],
            'drawn_by'       => ['required', 'string', 'max:255'],
            'drawn_by_other' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn () => $staff && $r->input('drawn_by') === self::OTHER)],
            'remarks'        => 'nullable|string|max:1000',
            // Map sheet, Metric and Imperial (CR 141102026 item 3): optional, from the lists.
            'map_sheet_metric'   => ['nullable', Rule::in(MapSheets::METRIC)],
            'map_sheet_imperial' => ['nullable', Rule::in(array_keys(MapSheets::IMPERIAL))],
            // The system the plan's X / Y are in (Survey Plan Check, user 2026-11-12).
            'coord_system'   => ['required', Rule::in(array_keys(Plan::COORD_SYSTEMS))],
            // Digital Plotting: the plan file was optional (user, 2026-11-16). It is now Stage 1 step 2, the Raw Upload, and
            // required (Kunle, 2026-12-02; on the portal too since the user's "we have to update the portal too", same day);
            // raw survey data (CSV, TXT, DXF, ZIP) is taken as well as a plan.
            'plan_file'     => $digital
                ? ['required', 'file', 'max:51200', function ($attr, $file, $fail) {
                    if (! in_array(strtolower($file->getClientOriginalExtension()), Plan::RAW_FILE_TYPES, true)) {
                        $fail('The raw upload can be a PDF, JPG, PNG, TIFF, CSV, TXT, DXF or ZIP.');
                    }
                }]
                : ['required', 'file', 'max:25600', 'mimes:' . implode(',', Plan::FILE_TYPES), function ($attr, $file, $fail) {
                    // mimes reads the contents; a wrong name is refused too.
                    if (! in_array(strtolower($file->getClientOriginalExtension()), Plan::FILE_TYPES, true)) {
                        $fail('Upload the plan as a PDF, JPG, PNG or TIFF.');
                    }
                }],
        ], [
            'unit.required'           => 'Choose the unit the plan is going to.',
            'checker_format.required' => 'Choose the format the checker receives the plotting in.',
            'checker_file.required'   => 'The plotting file for the checker was not made: plot the plan first, or send the traverse sheet.',
            'plan_type.required'      => 'The type is Application Plan.',
            'plan_type.in'            => 'Stage 1 uploads the Application Plan; the Final Survey Plan is uploaded at stage 3.',
            'district.required'       => 'Choose the district.',
            'district.in'             => 'Choose a district from the list, or Other.',
            'district_other.required' => 'Specify the district.',
            'tp_no_other.required'    => 'Specify the TP No.',
            'lga.required'            => 'Choose the LGA.',
            'drawn_by.required'       => 'Say who drew the plan.',
            'drawn_by_other.required' => "Type the name of who drew the plan.",
            'coord_system.required'   => 'Choose the coordinate system of the plan.',
            'coord_system.in'         => 'Choose the coordinate system of the plan: NTM (West, Mid or East Belt) or UTM (WGS 84).',
            'plan_file.required'      => $digital ? 'Add the raw upload (the raw survey data or the plan).' : 'Upload the survey plan.',
            'plan_file.mimes'         => 'Upload the plan as a PDF, JPG, PNG or TIFF.',
            'plan_file.max'           => 'The plan can be at most 25 MB.',
            'map_sheet_metric.in'     => 'Choose the Metric map sheet from the list.',
            'map_sheet_imperial.in'   => 'Choose the Imperial map sheet from the list.',
        ]);

        $beacons = $digital ? $this->validatedPlot($r) : $this->validatedBeacons($r);
        $plot = $digital ? $this->plotData($r, $beacons) : null;

        $one = fn ($v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v))) === '' ? null : $v;
        $district = $d['district'] === self::OTHER ? $one($d['district_other'] ?? null) : $d['district'];
        // A listed district typed under Other becomes that district.
        if ($d['district'] === self::OTHER && ($hit = collect($districts)->first(fn ($x) => mb_strtolower($x) === mb_strtolower((string) $district)))) {
            $district = $hit;
        }

        // TP No.: a listed number keeps the list's spelling; one typed under Other that is on the list becomes it.
        $tpNo = null;
        if (! empty($d['tp_no'])) {
            $AP = \App\Models\Survey\SurveyApplicationPlan::class;
            $typed = $d['tp_no'] === self::OTHER ? (string) $one($d['tp_no_other'] ?? null) : (string) $d['tp_no'];
            $tpNo = $typed === '' ? null : mb_substr($AP::matchChoice($typed, $AP::planNoChoices()), 0, 120);
        }

        $surveyorId = null;
        $drawnBy = $one($d['drawn_by']);
        if ($staff) {
            if ($d['drawn_by'] === self::OTHER) {
                $drawnBy = $one($d['drawn_by_other'] ?? null);
            } elseif (ctype_digit((string) $d['drawn_by']) && ($s = SurveyorListEntry::find((int) $d['drawn_by']))) {
                [$surveyorId, $drawnBy] = [$s->id, $s->full_name];
            } else {
                throw ValidationException::withMessages(['drawn_by' => 'Choose who drew the plan, or Other.']);
            }
        }

        return [
            'unit'              => $d['unit'],
            'plan_type'         => $d['plan_type'],
            // An identifier: spacing tidied, case kept.
            'plot_no'           => $one($d['plot_no'] ?? null),
            'tp_no'             => $tpNo,
            'district'          => $district,
            'lga'               => $d['lga'],
            'location'          => AddressBuilder::propertyLocation(['district' => $district, 'lga' => $d['lga'], 'state' => 'Kano']),
            'surveyors_list_id' => $surveyorId,
            'drawn_by'          => $drawnBy,
            'remarks'           => \App\Services\CadastralDept\Normalise::text($d['remarks'] ?? null) ?: null,
            'coord_system'      => $d['coord_system'],
            'map_sheet_metric'   => $d['map_sheet_metric'] ?? null,
            'map_sheet_imperial' => $d['map_sheet_imperial'] ?? null,
            'beacons'           => $beacons,
            'plan_method'       => $digital ? Plan::METHOD_DIGITAL : Plan::METHOD_MANUAL,
            'plot_data'         => $plot,
            // Not columns: store() files them for the checker.
            '_checker_format'   => $digital ? ($d['checker_format'] ?? null) : null,
            '_checker_file'     => $digital && ! empty($d['checker_format']) && $d['checker_format'] !== 'traverse' ? $r->file('checker_file') : null,
        ];
    }

    /**
     * Digital Plotting: every plotted beacon in traverse order (X1, X2 ...), the first being the reference.
     * At least three, each with a number (X1 ... when none was given) and X / Y. Same clean-up as the reference.
     *
     * @return array<int, array{beacon_no:string, coord_x:string, coord_y:string, source:string}>
     */
    public function validatedPlot(Request $r): array
    {
        $rows = [];
        $errors = [];
        // Digitized by hand on the map (CR 201102026 item 1a): the corners of the shape drawn there are sent as the
        // beacons (X1 ...). The reference-beacon and three-beacon checks are released for these; only the numbers are checked.
        $digitized = $r->input('digitized') === '1';
        foreach (array_values((array) $r->input('beacons', [])) as $i => $b) {
            $no = strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($b['beacon_no'] ?? ''))));
            $x = trim(str_replace([',', ' '], '', (string) ($b['x'] ?? '')));
            $y = trim(str_replace([',', ' '], '', (string) ($b['y'] ?? '')));
            $z = trim(str_replace([',', ' '], '', (string) ($b['z'] ?? '')));
            if ($no === '' && $x === '' && $y === '') {
                continue;
            }
            [$x, $y] = SurveyCoordinates::orient($x, $y);
            $n = count($rows) + 1;
            if (! is_numeric($x) || ! is_numeric($y)) {
                $errors["beacons.$i"] = "Beacon {$n}: X and Y must be numbers.";
            }
            if ($z !== '' && ! is_numeric($z)) {
                $errors["beacons.$i"] = "Beacon {$n}: Z (height) must be a number, or left blank.";
            }
            $rows[] = [
                'beacon_no' => mb_substr($no !== '' ? $no : 'X' . $n, 0, 60),
                'coord_x'   => mb_substr($x, 0, 40),
                'coord_y'   => mb_substr($y, 0, 40),
                'coord_z'   => $z === '' ? null : mb_substr($z, 0, 40),
                'source'    => $digitized ? 'digitized' : (in_array($b['source'] ?? '', ['captured', 'extant'], true) ? $b['source'] : 'typed'),
            ];
        }
        if ($digitized && ! $rows) {
            $errors['beacons'] = 'Digitize the plot on the map first: draw it with the Polygon or Line tool.';
        } elseif (! $digitized && count($rows) < 3) {
            $errors['beacons'] = 'Plot the plan first: at least three beacons by X / Y or by bearing and distance, or digitize it on the map.';
        }
        if (count($rows) > 500) {
            $errors['beacons'] = 'A plan can have at most 500 beacons.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * The plotting as it was entered, for the record and to open it again: how (X / Y or traverse), whether it closes,
     * and each traverse line (from, to, whole-circle bearing in decimal degrees, distance in metres). Sent as JSON.
     */
    private function plotData(Request $r, array $beacons): array
    {
        $in = json_decode((string) $r->input('plot', ''), true);
        $in = is_array($in) ? $in : [];
        $num = fn ($v, $min, $max) => is_numeric($v) && (float) $v >= $min && (float) $v < $max ? round((float) $v, 6) : null;
        $lines = [];
        foreach (array_slice((array) ($in['lines'] ?? []), 0, 500) as $l) {
            if (! is_array($l)) continue;
            $az = $num($l['azimuth'] ?? null, 0, 360);
            $dist = $num($l['distance'] ?? null, 0.0001, 1e6);
            if ($az === null || $dist === null) continue;
            $lines[] = [
                'from' => mb_substr(strtoupper(trim((string) ($l['from'] ?? ''))), 0, 60),
                'to' => mb_substr(strtoupper(trim((string) ($l['to'] ?? ''))), 0, 60),
                'azimuth' => $az,
                'distance' => round($dist, 3),
            ];
        }

        return [
            'mode' => in_array($in['mode'] ?? '', ['brg', 'digitized'], true) ? $in['mode'] : 'xy',
            'closed' => (bool) ($in['closed'] ?? false),
            'lines' => $lines,
            'closing_error_m' => $num($in['closing_error'] ?? null, 0, 1e6),
            'area_m2' => $num($in['area'] ?? null, 0, 1e12),
            'beacons' => count($beacons),
            // Access road (Kunle, 2026-11-22): the plot sides it runs along (side i = beacon i to the next) and the
            // roads drawn on the map, X / Y in the plan's system. The printed plan draws the road on those sides.
            'road_sides' => PlanAccessRoad::cleanSides($in['road_sides'] ?? [], count($beacons)),
            // The road's label and width as set on the map (Road properties), for the prints.
            'road_style' => PlanAccessRoad::cleanStyle($in['road_style'] ?? []),
            'roads' => collect(array_slice((array) ($in['roads'] ?? []), 0, 20))
                ->map(fn ($r) => collect(array_slice((array) $r, 0, 500))
                    ->filter(fn ($c) => is_array($c) && is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null))
                    ->map(fn ($c) => [round((float) $c[0], 3), round((float) $c[1], 3)])->values()->all())
                ->filter(fn ($r) => count($r) >= 2)->values()->all(),
        ];
    }

    /**
     * Reference beacons (CR 11112026-2, item 4): one row or more, each a beacon number (picked from the
     * captured / extant lists or typed when it is not there) with its X and Y as written on the plan.
     * Blank rows are dropped; a row with a number needs both coordinates.
     *
     * @return array<int, array{beacon_no:string, coord_x:string, coord_y:string, source:string}>
     */
    public function validatedBeacons(Request $r): array
    {
        $rows = [];
        $errors = [];
        foreach ((array) $r->input('beacons', []) as $i => $b) {
            $no = strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($b['beacon_no'] ?? ''))));
            $x = trim(str_replace([',', ' '], '', (string) ($b['x'] ?? '')));
            $y = trim(str_replace([',', ' '], '', (string) ($b['y'] ?? '')));
            // Z (height) is optional (user, 2026-11-22).
            $z = trim(str_replace([',', ' '], '', (string) ($b['z'] ?? '')));
            if ($no === '' && $x === '' && $y === '') {
                continue;
            }
            [$x, $y] = SurveyCoordinates::orient($x, $y);   // X = Easting, Y = Northing (item 10)
            if ($z !== '' && ! is_numeric($z)) $errors["beacons.$i.z"] = 'Reference coordinate: Z (height) must be a number, or left blank.';
            $n = count($rows) + 1;
            if ($no === '') $errors["beacons.$i.beacon_no"] = 'Reference coordinate: enter the beacon number.';
            if (! is_numeric($x)) $errors["beacons.$i.x"] = 'Reference coordinate: X must be a number.';
            if (! is_numeric($y)) $errors["beacons.$i.y"] = 'Reference coordinate: Y must be a number.';
            $rows[] = [
                'beacon_no' => mb_substr($no, 0, 60),
                'coord_x'   => mb_substr($x, 0, 40),
                'coord_y'   => mb_substr($y, 0, 40),
                'coord_z'   => $z === '' ? null : mb_substr($z, 0, 40),
                'source'    => in_array($b['source'] ?? '', ['captured', 'extant'], true) ? $b['source'] : 'typed',
            ];
        }
        // One reference coordinate (user, 2026-11-12); the other beacons are plotted by the checker.
        if (! $rows) {
            $errors['beacons'] = 'Enter the reference coordinate: its beacon number, X and Y.';
        }
        if (count($rows) > 1) {
            $errors['beacons'] = 'Enter one reference coordinate.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * Beacon numbers for the reference beacon dropdown: captured in KLAES (Beacon Register, with X / Y
     * when it holds them) first, then the Extant Beacons list. Each name once.
     *
     * @return array<int, array{beacon_no:string, x:?string, y:?string, source:string}>
     */
    public function searchBeacons(string $term, int $limit = 30): array
    {
        // No minimum length (user, 2026-11-13): an opened dropdown lists the beacons in order straight away, and
        // typing narrows it. Before, under 2 characters gave nothing, so only "Other (specify)" showed.
        $key = strtoupper(str_replace(' ', '', trim($term)));
        $like =str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $key) . '%';
        $db = DB::connection('sqlsrv');
        $out = [];

        $captured = $db->table('survey_beacon_numbers')->whereNull('deleted_at')
            ->whereRaw("REPLACE(UPPER(beacon_no), ' ', '') LIKE ?", [$like])
            ->orderBy('beacon_no')->limit($limit)->get(['beacon_no', 'coord_x', 'coord_y']);
        foreach ($captured as $c) {
            $k = strtoupper(str_replace(' ', '', (string) $c->beacon_no));
            $out[$k] ??= ['beacon_no' => (string) $c->beacon_no, 'x' => $c->coord_x !== null ? (string) $c->coord_x : null,
                'y' => $c->coord_y !== null ? (string) $c->coord_y : null, 'source' => 'captured'];
        }

        if (count($out) < $limit && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_extant_beacons')) {
            $extant = $db->table('survey_extant_beacons')->where('name_key', 'like', $like)
                ->select('name_key', DB::raw('MIN(beacon_name) AS beacon_name'))->groupBy('name_key')
                ->orderBy('name_key')->limit($limit)->get();
            foreach ($extant as $e) {
                $out[$e->name_key] ??= ['beacon_no' => (string) $e->beacon_name, 'x' => null, 'y' => null, 'source' => 'extant'];
            }
        }

        // Beacons typed on survey plans (not in either list) are offered too, with the X / Y the plan gave (user,
        // 2026-11-18: "when they enter it like that, it has to be available"). The first plan to type a number wins.
        if (count($out) < $limit && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plan_reference_beacons')) {
            $typed = $db->table('survey_plan_reference_beacons')
                ->whereRaw("REPLACE(UPPER(beacon_no), ' ', '') LIKE ?", [$like])
                ->whereNotNull('coord_x')->whereNotNull('coord_y')
                ->orderBy('beacon_no')->orderBy('id')->limit($limit * 3)->get(['beacon_no', 'coord_x', 'coord_y']);
            foreach ($typed as $t) {
                $k = strtoupper(str_replace(' ', '', (string) $t->beacon_no));
                if ($k === '' || isset($out[$k])) continue;
                $ok = SurveyCoordinates::isEasting((float) $t->coord_x) && SurveyCoordinates::isNorthing((float) $t->coord_y);
                $out[$k] = ['beacon_no' => (string) $t->beacon_no, 'x' => $ok ? (string) $t->coord_x : null, 'y' => $ok ? (string) $t->coord_y : null, 'source' => 'plan'];
            }
        }

        $out = array_slice($out, 0, $limit, true);

        // X / Y from the Beacon Register (then the Control Point Register) where the beacon has a valid pair:
        // X a six-digit Easting, Y a seven-digit Northing (user, 2026-11-12, after the item 10 switch-back).
        // A pair that is still wrong is not offered; the officer types the plan's own X / Y.
        // Keys back to strings: an all-digit beacon number becomes an int key, and SQL Server would then cast every
        // beacon name to int and fail.
        $need = array_map('strval', array_keys(array_filter($out, fn ($b) => $b['x'] === null || $b['y'] === null)));
        if ($need) {
            foreach (['survey_beacon_register', 'survey_control_point_register'] as $table) {
                $rows = $db->table($table)->whereNull('deleted_at')->whereNotNull('coord_x')->whereNotNull('coord_y')
                    ->whereIn(DB::raw("REPLACE(UPPER(beacon_from), ' ', '')"), $need)
                    ->orderBy('id')->get(['beacon_from', 'coord_x', 'coord_y']);
                foreach ($rows as $r) {
                    $k = strtoupper(str_replace(' ', '', (string) $r->beacon_from));
                    if (! isset($out[$k]) || $out[$k]['x'] !== null) continue;
                    if (! SurveyCoordinates::isEasting((float) $r->coord_x) || ! SurveyCoordinates::isNorthing((float) $r->coord_y)) continue;
                    $out[$k]['x'] = (string) $r->coord_x;
                    $out[$k]['y'] = (string) $r->coord_y;
                }
            }
        }

        return array_values($out);
    }

    /**
     * Save the plan and tell the unit. From the portal, $account says whose it is; saved quietly there,
     * because SurveyModel would stamp the portal account id into created_by, which holds staff ids.
     */
    public function store(array $fields, ?UploadedFile $file, ?User $staff, ?SurveyorPortalAccount $account = null): Plan
    {
        $stored = null;
        $beacons = $fields['beacons'] ?? [];
        $checkFormat = $fields['_checker_format'] ?? null;
        $checkFile = $fields['_checker_file'] ?? null;
        $checkStored = null;
        unset($fields['beacons'], $fields['_checker_format'], $fields['_checker_file']);
        try {
            $plan = DB::connection('sqlsrv')->transaction(function () use ($fields, $beacons, $file, $staff, $account, &$stored, $checkFormat, $checkFile, &$checkStored) {
                // A digital plotting's file is optional (2026-11-16).
                if ($file) {
                    $ext = strtolower($file->getClientOriginalExtension() ?: ($file->extension() ?: 'pdf'));
                    $stored = Storage::disk(Plan::DISK)->putFileAs('app/survey/survey-plans/' . now()->format('Y/m'), $file, Str::uuid() . '.' . $ext);
                    if (! $stored) {
                        throw new \RuntimeException('The plan could not be stored.');
                    }
                }
                for ($try = 1; ; $try++) {
                    try {
                        $plan = new Plan($fields + [
                            'upload_ref'                 => Plan::nextRef('upload_ref', 'SPU', 4),
                            'file_path'                  => $stored,
                            'file_name'                  => $file ? mb_substr($file->getClientOriginalName(), 0, 255) : null,
                            'file_mime'                  => $file ? mb_substr((string) $file->getMimeType(), 0, 120) : null,
                            'file_size'                  => $file?->getSize(),
                            'source'                     => $account ? 'portal' : 'klaes',
                            'surveyor_portal_account_id' => $account?->id,
                            'uploaded_by_name'           => $account ? $account->name : $staff?->name,
                            'created_by'                 => $staff?->id,
                            'updated_by'                 => $staff?->id,
                        ] + ($this->hasSubmittedAt() ? ['submitted_at' => $this->holdsForStage1($fields, $account) ? null : now()] : []));
                        $plan->saveQuietly();
                        break;
                    } catch (QueryException $e) {
                        // Two uploads at the same moment can take one ref; the unique index refuses the second.
                        if ($try >= 3 || ! str_contains($e->getMessage(), 'upload_ref')) throw $e;
                    }
                }
                foreach (array_values($beacons) as $i => $b) {
                    \App\Models\Survey\SurveyPlanReferenceBeacon::create($b + ['survey_plan_upload_id' => $plan->id, 'sort' => $i + 1]);
                }
                // Typed beacons go into the Beacon Register (user, 2026-11-18).
                app(PlanBeaconsToRegister::class)->record($plan, $beacons, $staff?->id);
                // Digital Plotting: the plotting goes to the checker in the chosen format (2026-11-18). The traverse
                // sheet is made from the saved plotting when it is opened; any other format is the card's file.
                if ($checkFormat) {
                    if ($checkFile) {
                        $ext = strtolower($checkFile->getClientOriginalExtension());
                        $checkStored = Storage::disk(Plan::DISK)->putFileAs('app/survey/survey-plans/' . now()->format('Y/m'), $checkFile, Str::uuid() . '.' . $ext);
                        if (! $checkStored) throw new \RuntimeException('The plotted data could not be stored.');
                    }
                    \App\Models\Survey\SurveyPlanFile::create([
                        'survey_plan_upload_id' => $plan->id,
                        'stage'                 => Plan::STAGE_UPLOADED,
                        'kind'                  => \App\Models\Survey\SurveyPlanFile::KIND_PLOTTED,
                        'file_path'             => $checkStored ?? \App\Models\Survey\SurveyPlanFile::GENERATED_TRAVERSE,
                        'file_name'             => $checkFile ? mb_substr($plan->upload_ref . '-' . $checkFile->getClientOriginalName(), 0, 255) : $plan->upload_ref . '-traverse.csv',
                        'file_mime'             => $checkFile ? mb_substr((string) $checkFile->getMimeType(), 0, 120) : 'text/csv',
                        'file_size'             => $checkFile?->getSize(),
                        'note'                  => $checkFormat,
                        'by_user_id'            => $staff?->id,
                        'by_portal_account_id'  => $account?->id,
                        'by_name'               => $account ? $account->name : $staff?->name,
                    ]);
                }
                // A KLAES digital plan is told to the unit at Stage 1 step 4 (submit()), not now.
                if ($plan->isSubmitted()) $this->notifyUnit($plan, $staff?->id, $checkFormat);

                return $plan;
            });
        } catch (\Throwable $e) {
            if ($stored) Storage::disk(Plan::DISK)->delete($stored);
            if ($checkStored) Storage::disk(Plan::DISK)->delete($checkStored);
            throw $e;
        }
        Log::info('Survey plan uploaded', ['ref' => $plan->upload_ref, 'unit' => $plan->unit, 'source' => $plan->source]);

        return $plan;
    }

    /**
     * Digital Upload, Stage 1 (Kunle, 2026-12-02): Plotting (COGO) → Raw Upload → Generate Plan → Upload. A digital plan
     * stays with its surveyor until step 4, in KLAES and on the portal (user, 2026-12-02: "we have to update the portal
     * too"); a manual plan goes to the unit when uploaded.
     */
    private function holdsForStage1(array $fields, ?SurveyorPortalAccount $account): bool
    {
        return ($fields['plan_method'] ?? null) === Plan::METHOD_DIGITAL;
    }

    private function hasSubmittedAt(): bool
    {
        static $has;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_plan_uploads', 'submitted_at');
    }

    /** Stage 1 step 4 sent a digital plan to its unit: tell the unit now, as an upload is told. */
    public function notifySubmitted(Plan $plan, ?int $by): void
    {
        $this->notifyUnit($plan, $by, optional($plan->latestFile(\App\Models\Survey\SurveyPlanFile::KIND_PLOTTED))->note);
    }

    /** The unit's role holders (Survey - GKN or Survey - Examination/Verification). */
    public function recipients(string $unit)
    {
        $role = Plan::UNIT_ROLES[$unit] ?? null;
        if (! $role) return collect();

        return User::query()
            ->whereRaw("',' + REPLACE(ISNULL(assign_role, ''), ', ', ',') + ',' LIKE ?", ['%,' . $role . ',%'])
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
            ->get(['id']);
    }

    /** Survey heads told of every upload (user, 2026-11-11), whichever unit it goes to. */
    public const HEAD_ROLES = [SurveyorPortalNotifier::SG_ROLE, 'Survey - DSG'];

    /** Holders of any of $roles, active. */
    private function roleHolders(array $roles)
    {
        return User::query()
            ->where(function ($q) use ($roles) {
                foreach ($roles as $role) {
                    $q->orWhereRaw("',' + REPLACE(ISNULL(assign_role, ''), ', ', ',') + ',' LIKE ?", ['%,' . $role . ',%']);
                }
            })
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
            ->get(['id']);
    }

    /** Super Admins, as User::isSuperAdmin() reads them (type or assigned role). */
    private function superAdmins()
    {
        return User::query()
            ->where(function ($q) {
                $q->whereRaw("LOWER(ISNULL(type, '')) IN ('super admin', 'supper admin')");
                foreach (['Super Admin', 'Supper Admin'] as $role) {
                    $q->orWhereRaw("',' + REPLACE(ISNULL(assign_role, ''), ', ', ',') + ',' LIKE ?", ['%,' . $role . ',%']);
                }
            })
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
            ->get(['id']);
    }

    /**
     * Bell notices once the upload has committed (user, 2026-11-11): everyone in the unit chosen, the Surveyor-General
     * and DSG, and the Super Admins, once each; the uploader gets a confirmation instead (a portal uploader on the
     * portal bell).
     */
    private function notifyUnit(Plan $plan, ?int $uploaderId, ?string $checkFormat = null): void
    {
        DB::connection('sqlsrv')->afterCommit(function () use ($plan, $uploaderId, $checkFormat) {
            try {
                $route = $plan->unit === Plan::UNIT_GKN ? 'survey-module.gkn.uploaded-plans' : 'survey-module.workflow.uploaded-plans';
                $unitPath = parse_url(route($route), PHP_URL_PATH);
                $allPath = parse_url(route('survey-module.survey-plans.index'), PHP_URL_PATH);
                $who = $plan->source === 'portal' ? ($plan->uploaded_by_name . ' (KN-MLPP-SG Portal)') : (string) $plan->uploaded_by_name;
                $where = trim(($plan->plot_no ? 'Plot ' . $plan->plot_no . ', ' : '') . (string) $plan->location, ', ');
                $title = "{$plan->plan_type} uploaded: {$plan->upload_ref}";
                $body = trim("{$who} sent a {$plan->plan_type} to {$plan->unit} for checking" . ($where !== '' ? " ({$where})" : '') . '. Drawn by ' . $plan->drawn_by . '.'
                    . ($checkFormat ? ' Plotted data attached: ' . (Plan::CHECK_FORMATS[$checkFormat] ?? $checkFormat) . '.' : ''));

                // Unit holders open the unit's list; the heads and Super Admins open the list of every upload.
                $to = [];
                foreach ($this->recipients($plan->unit) as $u) $to[(int) $u->id] ??= $unitPath;
                foreach ($this->roleHolders(self::HEAD_ROLES) as $u) $to[(int) $u->id] ??= $allPath;
                foreach ($this->superAdmins() as $u) $to[(int) $u->id] ??= $allPath;
                if ($uploaderId) unset($to[$uploaderId]);

                foreach ($to as $id => $path) {
                    $this->bell->create($id, 'survey_plan_upload', $title, $body, ['open_path' => $path], ['module' => 'survey']);
                }

                $sent = "Your {$plan->plan_type} {$plan->upload_ref} was sent to {$plan->unit} for checking" . ($where !== '' ? " ({$where})" : '') . '.';
                if ($uploaderId) {
                    $this->bell->create($uploaderId, 'survey_plan_upload', "{$plan->plan_type} sent: {$plan->upload_ref}", $sent,
                        ['open_path' => $allPath], ['module' => 'survey']);
                } elseif ($plan->surveyor_portal_account_id) {
                    SurveyorPortalNotification::create(['surveyor_portal_account_id' => $plan->surveyor_portal_account_id,
                        'title' => "{$plan->plan_type} sent: {$plan->upload_ref}", 'body' => $sent,
                        'link' => route('surveyor-portal.survey-plans.index')]);
                }
            } catch (\Throwable $e) {
                Log::warning('Survey plan upload: the unit could not be told', ['ref' => $plan->upload_ref, 'error' => $e->getMessage()]);
            }
        });
    }
}
