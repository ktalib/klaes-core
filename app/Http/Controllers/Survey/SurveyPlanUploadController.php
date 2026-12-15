<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Survey\SurveyorListEntry;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Services\Survey\CompensationListReader;
use App\Services\Survey\SurveyPlanUploads;
use App\Services\Survey\SurveyPlanStages as Stages;
use App\Models\Survey\SurveyPlanFile as PlanFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Survey Plan Upload (Survey Update 5g-5i, user 2026-11-10). One page per place on the sidebar:
 *   Survey > Survey Plan Upload                                         every upload, with the short form;
 *   GKN > Checking & Passing (Survey Plan) > Uploaded Survey Plan       those sent to GKN;
 *   Examination/Verification > Checking & Passing > Uploaded Survey Plan  those sent to Examination/Verification.
 */
class SurveyPlanUploadController extends Controller
{
    use \App\Http\Controllers\Survey\Concerns\ExportsRecords;

    public function __construct(private SurveyPlanUploads $plans)
    {
    }

    public function index(Request $r)
    {
        return $this->page($r, null);
    }

    // Checking & Passing (Survey Plan): the head of each unit only (user, 2026-11-21).
    public function gkn(Request $r)
    {
        abort_unless(Plan::isUnitHead(Auth::user(), Plan::UNIT_GKN), 403, 'Checking & Passing is for the Head of GKN Unit.');

        return $this->page($r, Plan::UNIT_GKN);
    }

    public function examination(Request $r)
    {
        abort_unless(Plan::isUnitHead(Auth::user(), Plan::UNIT_EV), 403, 'Checking & Passing is for the Head of Examination/Verification.');

        return $this->page($r, Plan::UNIT_EV);
    }

    /** SG/DSG > Signing and Upload (Survey Plan): plans at stage 3 (to sign) and 4 (signed). CR 11112026-2. */
    public function signing(Request $r)
    {
        abort_unless(Stages::isSigner(Auth::user()), 403, 'This page is for the Surveyor General and the DSG.');

        return $this->page($r, null, 'signing');
    }

    /** MLPP-SG Portal Admin > Uploaded Survey: the plans private surveyors sent from the portal. CR 11112026-2. */
    public function portalPlans(Request $r)
    {
        abort_unless(Stages::isSigner(Auth::user()), 403, 'This page is for the Surveyor General and the DSG.');

        return $this->page($r, null, 'portal');
    }

    private function page(Request $r, ?string $unit, ?string $scope = null)
    {
        abort_unless(Plan::installed(), 404);

        $base = $this->scoped(Plan::query(), $unit, $scope);

        return view('survey_module.survey_plans.index', [
            'unit'      => $unit,
            'listScope' => $scope,
            // Survey Plan Management (Recording 5, 2026-11-16): a table each for Manual Upload and Digital Plotting.
            'method'    => $this->method($r),
            'methodCounts' => [
                Plan::METHOD_MANUAL  => (clone $base)->ofMethod(Plan::METHOD_MANUAL)->count(),
                Plan::METHOD_DIGITAL => (clone $base)->ofMethod(Plan::METHOD_DIGITAL)->count(),
            ],
            'rows'      => $this->listQuery($r, $unit, $scope)
                ->when(\App\Models\Survey\SurveyApplicationPlan::installed(), fn ($q) => $q->with('applicationPlan'))
                ->when(\App\Models\Survey\SurveyPublicPlan::installed(), fn ($q) => $q->with(['publicPlan', 'referenceBeacons']))
                ->with('files')   // the row menu's plotted data (2026-11-18)
                ->paginate(25)->withQueryString(),
            'term'      => trim((string) $r->query('q', '')),
            'stats'     => [
                'total'   => (clone $base)->count(),
                'final'   => (clone $base)->where('plan_type', 'Final Survey Plan')->count(),
                'app'     => (clone $base)->where('plan_type', 'Application Plan')->count(),
                'portal'  => (clone $base)->where('source', 'portal')->count(),
            ],
            'districts' => LookupController::options('districts'),
            'lgas'      => CompensationListReader::LGAS,
            'surveyors' => $this->surveyors(),
        ]);
    }

    private function surveyors()
    {
        return SurveyorListEntry::query()->where('is_active', true)->orderBy('first_name')->orderBy('surname')->get(['id', 'first_name', 'surname', 'other_name', 'rank']);
    }

    /** The list's tab: Manual Upload (default) or Digital Plotting. */
    private function method(Request $r): string
    {
        return $r->query('method') === Plan::METHOD_DIGITAL ? Plan::METHOD_DIGITAL : Plan::METHOD_MANUAL;
    }

    /**
     * Digital Plotting (Recording 5, 2026-11-16): its own page, for the room the map needs. 1 coordinate system,
     * 2 the beacons (X / Y or traverse; the first is the reference), 3 map, 4 plan details (no file), 5 export.
     */
    public function digital()
    {
        abort_unless(Plan::installed(), 404);

        return view('survey_module.survey_plans.digital', [
            'districts' => LookupController::options('districts'),
            'lgas'      => CompensationListReader::LGAS,
            'surveyors' => $this->surveyors(),
        ]);
    }

    public function store(Request $r)
    {
        abort_unless(Plan::installed(), 404);
        $method = $r->input('plan_method') === Plan::METHOD_DIGITAL ? Plan::METHOD_DIGITAL : Plan::METHOD_MANUAL;
        $fields = $this->plans->validated($r, true, $method);
        // Digital Plotting into a plotting layer (Daniel via the user, 2026-11-22): its Points, Lines and Polygon go
        // with the submission, linked to the plan. Checked before the plan is saved.
        $plotting = null;
        if ($method === Plan::METHOD_DIGITAL && ctype_digit((string) $r->input('plotting_layer')) && \App\Models\Survey\SurveyFeatureLayer::plottingInstalled()) {
            $layer = \App\Models\Survey\SurveyFeatureLayer::findOrFail((int) $r->input('plotting_layer'));
            $plotting = app(\App\Services\Survey\PlottingLayers::class)->validated($layer, $r->input('plotting_layer_data'));
        }
        $plan = $this->plans->store($fields, $r->file('plan_file'), Auth::user());
        // The map's Layout View made before the plan existed goes in with it (user, 2026-11-25: saved per plan).
        if ($method === Plan::METHOD_DIGITAL) {
            app(\App\Services\Survey\PlanLayouts::class)->saveWithNewPlan($plan, $r->input('map_layout'), Auth::id(), 'web');
        }
        $also = '';
        if ($plotting) {
            try {
                $res = app(\App\Services\Survey\PlottingLayers::class)->saveAny($plotting, $plan->id, Auth::user(), $r->input('gdb_version'));
                $also = " The plotting is in {$plotting['parent']->name}: {$res['points']} new beacon(s), {$res['lines']} new line(s)"
                    . ($res['polygon'] === 'added' ? ', the plot' : ($res['polygon'] === 'kept' ? ', the plot (already there)' : '')) . '.';
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Digital Plotting: the plotting layer was not filled', ['plan' => $plan->id, 'layer' => $plotting['parent']->id, 'error' => $e->getMessage()]);
                $also = " The plotting could not be saved into {$plotting['parent']->name}: " . ($e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : 'please try again from the map.');
            }
        }

        if (! $plan->isSubmitted()) {
            // Digital Upload (Kunle, 2026-12-02): plotting and raw upload done; Generate Plan and Upload are on its page.
            return redirect()->route('survey-module.survey-plans.show', $plan)
                ->with('success', "{$plan->upload_ref} saved: Plotting and Raw Upload done. Now Generate Plan (step 3) and Upload it (step 4) to send it to {$plan->unit}." . $also);
        }

        return redirect()->route('survey-module.survey-plans.index', ['method' => $method])
            ->with('success', "{$plan->upload_ref} " . ($plan->isDigital() ? 'plotted' : 'uploaded') . " and sent to {$plan->unit}." . $also);
    }

    /** The plan file, from the private disk. */
    public function file(Plan $plan)
    {
        // A Digital Plotting without a file opens on the map; its file is optional (2026-11-16).
        if ($plan->isDigital() && ! $plan->file_path) {
            return redirect()->route('survey-module.survey-plans.check-plan', $plan);
        }
        abort_unless($plan->file_path && Storage::disk(Plan::DISK)->exists($plan->file_path), 404);

        return Storage::disk(Plan::DISK)->response($plan->file_path, $plan->file_name ?: basename($plan->file_path), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A unit's list, the SG/DSG signing list (passed the check, or signed) or the portal's uploads. */
    private function scoped($q, ?string $unit, ?string $scope)
    {
        // A KLAES digital plan still with its surveyor (Stage 1 steps 2-4, 2026-12-02) is not on the unit's lists yet.
        $q->when(($unit || $scope) && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_plan_uploads', 'submitted_at'),
            fn ($w) => $w->whereNotNull('submitted_at'));

        return $q->when($unit, fn ($w) => $w->where('unit', $unit))
            // SG Signature (2026-12-15): a plan reaches the SG once stage 2 passes it with no corrections.
            ->when($scope === 'signing', fn ($w) => $w->where(fn ($s) => $s->where('stage', '>=', Plan::STAGE_FINAL)
                ->orWhere(fn ($p) => $p->where('stage', Plan::STAGE_CORRECTION)->where('check_result', 'none'))))
            ->when($scope === 'portal', fn ($w) => $w->where('source', 'portal'));
    }

    /** The list's filters and order, shared with Export Records. */
    private function listQuery(Request $r, ?string $unit, ?string $scope = null)
    {
        $term = trim(preg_replace('/\s+/', ' ', (string) $r->query('q', '')));
        $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $term) . '%';

        return $this->scoped(Plan::query(), $unit, $scope)
            ->ofMethod($this->method($r))
            ->when(ctype_digit((string) $r->query('stage')), fn ($q) => $q->where('stage', (int) $r->query('stage')))
            ->when(! $unit && in_array($r->query('unit'), array_keys(Plan::UNITS), true), fn ($q) => $q->where('unit', $r->query('unit')))
            ->when(in_array($r->query('type'), Plan::TYPES, true), fn ($q) => $q->where('plan_type', $r->query('type')))
            ->when(in_array($r->query('source'), ['klaes', 'portal'], true), fn ($q) => $q->where('source', $r->query('source')))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('upload_ref', 'like', $like)->orWhere('plot_no', 'like', $like)
                ->orWhere('district', 'like', $like)->orWhere('lga', 'like', $like)->orWhere('drawn_by', 'like', $like)->orWhere('uploaded_by_name', 'like', $like)))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    public function export(Request $r)
    {
        $unit = match ($r->query('scope')) { 'gkn' => Plan::UNIT_GKN, 'ev' => Plan::UNIT_EV, default => null };
        $scope = in_array($r->query('scope'), ['signing', 'portal'], true) ? $r->query('scope') : null;

        return $this->exportRecords($r, fn () => $this->listQuery($r, $unit, $scope), [
            'ref' => 'Upload Ref', 'method' => 'Method', 'type' => 'Type', 'unit' => 'Sent To', 'plot_no' => 'Plot No.', 'district' => 'District', 'lga' => 'LGA',
            'location' => 'Location', 'drawn_by' => 'Drawn By', 'source' => 'From', 'uploaded_by' => 'Uploaded By', 'uploaded' => 'Uploaded', 'status' => 'Status', 'stage' => 'Stage',
        ], fn ($x) => [
            'ref' => $x->upload_ref, 'method' => $x->method_label, 'type' => $x->plan_type, 'unit' => $x->unit, 'plot_no' => $x->plot_no, 'district' => $x->district, 'lga' => $x->lga,
            'location' => $x->location, 'drawn_by' => $x->drawn_by, 'source' => $x->source_label, 'uploaded_by' => $x->uploaded_by_name,
            'uploaded' => $this->exportDate($x->created_at), 'status' => $x->status, 'stage' => $x->step_no . ' ' . $x->stage_label,
        ], 'created_at');
    }

    /* ------------------------------------------------------------------------------------------------
     | The plan's own page and its four stages (CR 11112026-2, item 5).
     * ------------------------------------------------------------------------------------------------ */

    /** Survey Plan Check, blank: the coordinate system and reference coordinate entered by hand (user, 2026-11-12). */
    /** Geo-informatics > Digital Map (CR 201102026 item 1h): the Digital Plotting map on its own, as a tool. */
    public function digitalMap()
    {
        // A department's GIS map (Change Request 02122026 item 9) opens for that department (and a Super Admin) only.
        $area = \App\Services\Survey\GisAreas::fromUrl(request('url'));
        abort_unless(\App\Services\Survey\GisAreas::canUse(auth()->user(), $area), 403, 'This is the ' . \App\Services\Survey\GisAreas::AREAS[$area]['label'] . ' map: ask for access to its GIS.');

        return view('survey_module.survey_plans.digital_map');
    }

    public function check()
    {
        return view('survey_module.survey_plans.check', ['plan' => null, 'prefill' => null]);
    }

    /**
     * Survey Plan Check filled in from an upload: its coordinate system and reference coordinate. Plans uploaded
     * before one reference was asked for bring their first beacon as the reference and the rest as other beacons.
     */
    public function checkPlan(Plan $plan)
    {
        $plan->load('referenceBeacons');
        $row = fn ($b) => ['beacon_no' => (string) $b->beacon_no, 'x' => (string) $b->coord_x, 'y' => (string) $b->coord_y, 'z' => (string) $b->coord_z, 'source' => (string) $b->source];
        $beacons = $plan->referenceBeacons->values();
        $place = collect([$plan->plot_no ? 'plot ' . $plan->plot_no : null, $plan->district, $plan->lga])->filter()->implode(', ');
        if ($plan->isDigital()) {
            $pd = (array) $plan->plot_data;

            return view('survey_module.survey_plans.check', ['plan' => $plan, 'prefill' => [
                'sys'    => $plan->coord_system,
                'ref'    => $beacons->isNotEmpty() ? $row($beacons->first()) : null,
                'others' => $beacons->map($row)->values()->all(),
                'closed' => ! empty($pd['closed']),
                'note'   => 'Digital plotting <b>' . e($plan->upload_ref) . '</b> (' . e($plan->plan_type) . ($place !== '' ? ', ' . e($place) : '') . '): '
                    . $beacons->count() . (($pd['mode'] ?? '') === 'digitized' ? ' corners digitized by hand on the map (no beacon numbers).'
                        : ' beacons as plotted' . (($pd['mode'] ?? '') === 'brg' ? ' by bearing and distance' : '') . ', in traverse order.'),
            ]]);
        }
        $note = 'Filled in from upload <b>' . e($plan->upload_ref) . '</b> (' . e($plan->plan_type) . ($place !== '' ? ', ' . e($place) : '') . ')'
            . ($plan->coord_system
                ? ': the coordinate system and the reference coordinate are as the uploader entered them. Add the other beacons under the map.'
                : '. It was uploaded before the coordinate system was asked for: choose the system its X / Y are in.');

        return view('survey_module.survey_plans.check', ['plan' => $plan, 'prefill' => [
            'sys'    => $plan->coord_system,
            'ref'    => $beacons->isNotEmpty() ? $row($beacons->first()) : null,
            'others' => $beacons->slice(1)->map($row)->values()->all(),
            'note'   => $note,
        ]]);
    }

    /**
     * The Ministry's Application Plan (A4), filled from the upload (user, 2026-11-17): its particulars, and in the big
     * frame the parcel plotted to scale over the map. Blanks print as lines to fill by hand.
     */
    public function applicationPlan(Plan $plan)
    {
        $plan->load(['referenceBeacons', 'files']);

        // The uploaded plan shows in the frame (user, 2026-11-17): the newest copy (signed, then final, then the
        // upload itself) that is an image or a PDF. TIFF scans cannot be shown by a browser.
        $kind = fn (?string $mime, ?string $name) => match (true) {
            str_starts_with((string) $mime, 'image/') && ! str_contains((string) $mime, 'tif') => 'image',
            $mime === 'application/pdf' || str_ends_with(strtolower((string) $name), '.pdf') => 'pdf',
            default => null,
        };
        $planImage = null;
        foreach ([PlanFile::KIND_SIGNED, PlanFile::KIND_FINAL] as $k) {
            $f = $plan->latestFile($k);
            if ($f && $f->file_path && ($t = $kind($f->file_mime, $f->file_name))) {
                $planImage = ['url' => route('survey-module.survey-plans.stage-file', [$plan, $f]), 'type' => $t, 'name' => $f->file_name];
                break;
            }
        }
        if (! $planImage && $plan->file_path && ($t = $kind($plan->file_mime, $plan->file_name))) {
            $planImage = ['url' => route('survey-module.survey-plans.file', $plan), 'type' => $t, 'name' => $plan->file_name];
        }

        $ap = \App\Models\Survey\SurveyApplicationPlan::entriesFor($plan);
        // The QR at the top right (user, 2026-11-17): readable text plus the plan's page in KLAES; with the land file's
        // tracking ID when a file number is given (user, 2026-11-18).
        $trackingId = $this->trackingIdFor($ap['file_number'] ?? '');
        $qrPayload = collect([
            'KLAES Application Plan',
            $trackingId ? 'Tracking ID: ' . $trackingId : null,
            ($ap['file_number'] ?? '') !== '' ? 'File No: ' . $ap['file_number'] : null,
            'Ref: ' . $plan->upload_ref,
            $ap['plan_no'] !== '' ? 'Plan No: ' . $ap['plan_no'] : null,
            $ap['plot_no'] !== '' ? 'Plot No: ' . $ap['plot_no'] : null,
            $ap['location'] !== '' ? 'Location: ' . $ap['location'] : null,
            route('survey-module.survey-plans.show', $plan),
        ])->filter()->implode("\n");

        return view('survey_module.survey_plans.application_plan', [
            'planImage' => $planImage,
            'qrPayload' => $qrPayload,
            'ap' => $ap,
            'beacons' => $plan->referenceBeacons
                ->map(fn ($b) => ['no' => (string) $b->beacon_no, 'e' => $b->coord_x, 'n' => $b->coord_y])->all(),
            'coordSystem' => $plan->coord_system ?: '26332',
            'coordSystemLabel' => $plan->coord_system_label ?: Plan::COORD_SYSTEMS['26332'],
            'printGraphics' => $this->printGraphicsFor($plan, 'application'),
            // Checked By / Passed By, signed at stage 2 (2026-12-02): name and image on their lines.
            'signatures' => \App\Models\Survey\SurveyPlanSignature::installed()
                ? collect(\App\Models\Survey\SurveyPlanSignature::SLOTS)->mapWithKeys(fn ($l, $k) => [$k => $plan->signatureIn($k)])->all() : [],
            'roadSides' => \App\Services\Survey\PlanAccessRoad::selected($plan),
            'roadStyle' => \App\Services\Survey\PlanAccessRoad::style($plan),
        ]);
    }

    /** Map Graphics for one print (Kunle, 2026-11-21): the saved set and where to save it, or null before the migration. */
    private function printGraphicsFor(Plan $plan, string $print): ?array
    {
        $G = \App\Models\Survey\SurveyPlanPrintGraphic::class;

        return $G::installed() ? $G::for($plan, $print) + ['print' => $print, 'save' => route('survey-module.survey-plans.print-graphics.save', [$plan, $print])] : null;
    }

    /**
     * Save the Map Graphics of one print (Kunle, 2026-11-21): text, arrows, boxes and north arrows, and the plan
     * labels taken off it. For looks only: the plan's beacons, area and checks are not touched.
     */
    /** The map's Layout View of this plan (user, 2026-11-25: saved per plan). */
    public function layout(Plan $plan, \App\Services\Survey\PlanLayouts $layouts)
    {
        return response()->json(['data' => $layouts->get($plan)]);
    }

    public function saveLayout(Request $r, Plan $plan, \App\Services\Survey\PlanLayouts $layouts)
    {
        $r->validate(['layout' => 'required']);

        return response()->json(['data' => $layouts->save($plan, $r->input('layout'), Auth::id(), 'web'), 'message' => 'Layout saved.']);
    }

    public function savePrintGraphics(Request $r, Plan $plan, string $print)
    {
        $G = \App\Models\Survey\SurveyPlanPrintGraphic::class;
        abort_unless($G::installed() && array_key_exists($print, $G::PRINTS), 404);
        $d = $r->validate([
            'items'       => ['present', 'array', 'max:300'],
            'items.*.t'   => ['required', \Illuminate\Validation\Rule::in($G::TYPES)],
            'items.*.u'   => ['required', 'in:g,mm'],
            'items.*.p'   => ['required', 'array', 'min:1', 'max:2'],
            'items.*.p.*' => ['required', 'array', 'size:2'],
            'items.*.p.*.*' => ['required', 'numeric', 'between:-100000000,100000000'],
            'items.*.s'   => ['nullable', 'string', 'max:120'],
            'hidden'      => ['present', 'array', 'max:500'],
            'hidden.*'    => ['string', 'regex:/^[a-z]+(-[0-9]+)?$/'],
        ]);
        $items = collect($d['items'])->map(function ($g) {
            $out = ['t' => $g['t'], 'u' => $g['u'], 'p' => array_map(fn ($p) => [round((float) $p[0], 3), round((float) $p[1], 3)], $g['p'])];
            if ($g['t'] === 'text') $out['s'] = \App\Services\CadastralDept\Normalise::text($g['s'] ?? '') ?: 'TEXT';

            return $out;
        })->values()->all();
        $row = $G::query()->firstOrNew(['survey_plan_upload_id' => $plan->id, 'print' => $print]);
        $row->graphics = ['items' => $items, 'hidden' => array_values(array_unique($d['hidden']))];
        $row->exists ? $row->updated_by = Auth::id() : $row->created_by = Auth::id();
        $row->save();

        return response()->json(['ok' => true, 'items' => count($items), 'hidden' => count($row->graphics['hidden'])]);
    }

    /**
     * The public (GKN) plan, printed in the format of the Ministry's samples (user, 2026-11-21): GURJIYA for a single
     * plot, BIGGIE 1 for a layout. The Application Plan stays the private one.
     */
    public function publicPlan(Plan $plan)
    {
        abort_unless(\App\Models\Survey\SurveyPublicPlan::installed(), 404);
        $plan->load('referenceBeacons');

        return view('survey_module.survey_plans.public_plan', [
            'pp' => \App\Models\Survey\SurveyPublicPlan::entriesFor($plan),
            'beacons' => $plan->referenceBeacons
                ->map(fn ($b) => ['no' => (string) $b->beacon_no, 'e' => $b->coord_x, 'n' => $b->coord_y])->all(),
            'coordSystem' => $plan->coord_system ?: '26332',
            'coordSystemLabel' => $plan->coord_system_label ?: Plan::COORD_SYSTEMS['26332'],
            'planRef' => $plan->upload_ref,
            'roadSides' => \App\Services\Survey\PlanAccessRoad::selected($plan),
            'roadStyle' => \App\Services\Survey\PlanAccessRoad::style($plan),
            'printGraphics' => $this->printGraphicsFor($plan, (\App\Models\Survey\SurveyPublicPlan::entriesFor($plan)['kind'] ?? '') === \App\Models\Survey\SurveyPublicPlan::KIND_LAYOUT ? 'composite' : 'final'),
        ]);
    }

    public function savePublicPlan(Request $r, Plan $plan)
    {
        $PP = \App\Models\Survey\SurveyPublicPlan::class;
        $AP = \App\Models\Survey\SurveyApplicationPlan::class;
        // The Final Survey Plan comes once the plan has passed its check (Kunle, 2026-12-02; Correction stage 2026-12-15).
        if (! $plan->generatesFinal()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan' => "{$plan->upload_ref} has not been checked yet: generate the Application Plan."]);
        }
        abort_unless($PP::installed(), 404);
        $rules = [];
        foreach (array_keys($PP::FIELDS) as $k) {
            $rules[$k] = ['nullable', 'string', 'max:' . (in_array($k, ['description', 'note', 'prepared_by', 'granted_to'], true) ? 300 : 120)];
        }
        $rules['kind'] = ['required', \Illuminate\Validation\Rule::in($PP::KINDS)];
        $rules['scale'] = ['nullable', 'in:' . implode(',', $AP::SCALES)];
        $rules['survey_date'] = ['nullable', 'date'];
        $rules['total_plots'] = ['nullable', 'integer', 'min:1', 'max:100000'];
        $rules['metric_sheet'] = ['nullable', \Illuminate\Validation\Rule::in(\App\Services\Survey\MapSheets::METRIC)];
        $rules['imperial_sheet'] = ['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Services\Survey\MapSheets::IMPERIAL))];
        // The beacon whose UTM coordinates are printed: one of the plan's own.
        $rules['coord_beacon'] = ['nullable', \Illuminate\Validation\Rule::in($plan->referenceBeacons()->pluck('beacon_no')->map(fn ($b) => (string) $b)->all())];
        // TP No. and the names: a list, or Other + specify (development standard 6), as on the Application Plan.
        $tpNos = $AP::planNoChoices();
        $rules['tp_no'] = ['nullable', \Illuminate\Validation\Rule::in([...$tpNos, $AP::OTHER])];
        $rules['tp_no_other'] = ['nullable', 'required_if:tp_no,' . $AP::OTHER, 'string', 'max:120'];
        $people = $AP::peopleChoices();
        $peopleKeys = array_map('mb_strtolower', $people);
        foreach ($PP::PEOPLE_FIELDS as $k) {
            $rules[$k] = ['nullable', 'string', 'max:120', function ($attr, $v, $fail) use ($peopleKeys, $AP) {
                if ($v !== $AP::OTHER && ! in_array(mb_strtolower(trim((string) $v)), $peopleKeys, true)) $fail('Choose a name from the list, or Other.');
            }];
            $rules[$k . '_other'] = ['nullable', 'required_if:' . $k . ',' . $AP::OTHER, 'string', 'max:120'];
        }
        $d = $r->validate($rules, [
            'kind.required' => 'Choose the Plan Type: Final Survey Plan or Final Survey Plan (Composite).',
            'scale.in' => 'Choose a scale from the list, or Auto.',
            'survey_date.date' => 'Date must be a date.',
            'total_plots.integer' => 'Total No. of Plots must be a whole number.',
            'metric_sheet.in' => 'Choose the Metric map sheet from the list.',
            'imperial_sheet.in' => 'Choose the Imperial map sheet from the list.',
            'coord_beacon.in' => 'Choose one of the plan\'s beacons for the UTM coordinates.',
            'tp_no.in' => 'Choose the TP No. from the list, or Other.',
            'tp_no_other.required_if' => 'Specify the TP No.',
            '*_other.required_if' => 'Specify the name.',
        ], $PP::FIELDS + ['tp_no_other' => 'Specify TP No.']);
        // The access road sides (Kunle, 2026-11-22): kept on the plan, shared by all three prints.
        \App\Services\Survey\PlanAccessRoad::saveFromForm($plan, $r->input('road_sides'));
        \App\Services\Survey\PlanAccessRoad::saveStyleFromForm($plan, $r->only(['road_label', 'road_width', 'road_pos', 'road_offset', 'road_size']));
        foreach ($PP::PEOPLE_FIELDS as $k) {
            if (($d[$k] ?? null) === $AP::OTHER) $d[$k] = $AP::matchChoice(\App\Services\CadastralDept\Normalise::text($d[$k . '_other']), $people);
        }
        if (($d['tp_no'] ?? null) === $AP::OTHER) {
            $d['tp_no'] = $AP::matchChoice(\App\Services\CadastralDept\Normalise::text($d['tp_no_other']), $tpNos);
        }

        $N = \App\Services\CadastralDept\Normalise::class;
        $fields = [];
        foreach (array_keys($PP::FIELDS) as $k) {
            $v = $N::text($d[$k] ?? null);
            $fields[$k] = match (true) {
                in_array($k, [...$PP::PEOPLE_FIELDS, 'granted_to'], true) => app(\App\Services\Survey\CompensationListReader::class)->personName($v),
                default => $v,
            };
        }

        $row = $PP::query()->firstOrNew(['survey_plan_upload_id' => $plan->id]);
        $before = $row->exists ? $row->fields : null;
        $row->fields = $fields;
        $row->save();
        \Illuminate\Support\Facades\Log::info('Public Plan details saved', ['plan' => $plan->upload_ref, 'by' => Auth::id(), 'before' => $before, 'after' => $fields]);

        return redirect()->route('survey-module.survey-plans.public-plan', $plan);
    }

    /** The tracking ID of an indexed file, by its file number (or the temporary number of a (T) file); null if none. */
    private function trackingIdFor(string $fileNo): ?string
    {
        $fileNo = trim($fileNo);
        if ($fileNo === '') return null;

        $id = \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('file_indexings')
            ->where(fn ($q) => $q->where('file_number', $fileNo)->orWhere('temp_file_no', $fileNo))
            ->whereNotNull('tracking_id')->where('tracking_id', '<>', '')
            ->when(\Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('file_indexings', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->orderByDesc('id')->value('tracking_id');

        return $id !== null ? (string) $id : null;
    }

    /**
     * Save the Application Plan pop-up (user, 2026-11-17), then open the printout. Text is tidied per field
     * (development standard 3): names capitalised word by word, numbers and references kept as typed.
     */
    /** The plan page's parameters, keeping the list it was opened from (?from=..., user 2026-11-19). */
    private function showParams(Plan $plan): array
    {
        $from = request('from');

        return array_filter(['plan' => $plan->id, 'from' => in_array($from, ['gkn', 'ev', 'portal', 'signing'], true) ? $from : null]);
    }

    public function saveApplicationPlan(Request $r, Plan $plan)
    {
        $AP = \App\Models\Survey\SurveyApplicationPlan::class;
        abort_unless($AP::installed(), 404);
        // Application Plan before the check passes it, and while it is being corrected (stage 3); after that only the
        // Final Survey Plan (Kunle, 2026-12-02; Correction stage 2026-12-15).
        if ($plan->generatesFinal()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan' => "{$plan->upload_ref} is past the check: generate the Final Survey Plan instead."]);
        }
        $rules = [];
        foreach (array_keys($AP::FIELDS) as $k) {
            $rules[$k] = ['nullable', 'string', 'max:' . (in_array($k, ['address', 'location', 'purpose'], true) ? 300 : 120)];
        }
        $rules['scale'] = ['nullable', 'in:' . implode(',', $AP::SCALES)];
        $rules['ground_open'] = ['nullable', 'in:Yes,No'];
        $rules['date'] = ['nullable', 'date'];
        // Purpose and Plan No. are dropdowns with one Other + specify (user, 2026-11-17; development standard 6).
        $planNos = $AP::planNoChoices();
        $rules['purpose'] = ['nullable', \Illuminate\Validation\Rule::in([...$AP::PURPOSES, $AP::OTHER])];
        $rules['purpose_other'] = ['nullable', 'required_if:purpose,' . $AP::OTHER, 'string', 'max:300'];
        $rules['plan_no'] = ['nullable', \Illuminate\Validation\Rule::in([...$planNos, $AP::OTHER])];
        $rules['plan_no_other'] = ['nullable', 'required_if:plan_no,' . $AP::OTHER, 'string', 'max:120'];
        // Surveyed by / Checked by / Passed by: the Survey staff list, or Other + specify (user, 2026-11-18). A name saved
        // before (title case) still counts as listed.
        $people = $AP::peopleChoices();
        $peopleKeys = array_map('mb_strtolower', $people);
        foreach ($AP::PEOPLE_FIELDS as $k) {
            $rules[$k] = ['nullable', 'string', 'max:120', function ($attr, $v, $fail) use ($peopleKeys, $AP) {
                if ($v !== $AP::OTHER && ! in_array(mb_strtolower(trim((string) $v)), $peopleKeys, true)) $fail('Choose a name from the list, or Other.');
            }];
            $rules[$k . '_other'] = ['nullable', 'required_if:' . $k . ',' . $AP::OTHER, 'string', 'max:120'];
        }
        $rules['amount_paid'] = ['nullable', 'numeric', 'min:0', 'max:999999999999'];
        // Map Sheet: the upload form's two sheet lists (user, 2026-11-21), kept as one entry "A1 / 35SE".
        $rules['ap_sheet_metric'] = ['nullable', \Illuminate\Validation\Rule::in(\App\Services\Survey\MapSheets::METRIC)];
        $rules['ap_sheet_imperial'] = ['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Services\Survey\MapSheets::IMPERIAL))];
        $d = $r->validate($rules, [
            'ap_sheet_metric.in' => 'Choose the Metric map sheet from the list.',
            'ap_sheet_imperial.in' => 'Choose the Imperial map sheet from the list.',
            'surveyed_by_other.required_if' => 'Specify who surveyed it.',
            'checked_by_other.required_if' => 'Specify who checked it.',
            'passed_by_other.required_if' => 'Specify who passed it.',
            'scale.in' => 'Choose a scale from the list, or Auto.',
            'amount_paid.numeric' => 'Amount Paid must be a number.',
            'date.date' => 'Date must be a date.',
            'purpose.in' => 'Choose the purpose from the list, or Other.',
            'purpose_other.required_if' => 'Specify the purpose.',
            'plan_no.in' => 'Choose the Plan No. from the list, or Other.',
            'plan_no_other.required_if' => 'Specify the Plan No.',
        ], $AP::FIELDS + ['purpose_other' => 'Specify purpose', 'plan_no_other' => 'Specify Plan No.', 'surveyed_by_other' => 'Specify Surveyed by', 'checked_by_other' => 'Specify Checked by', 'passed_by_other' => 'Specify Passed by']);
        $d['map_sheet'] = collect([$d['ap_sheet_metric'] ?? null, $d['ap_sheet_imperial'] ?? null])->filter()->implode(' / ');
        // The access road sides (Kunle, 2026-11-22): kept on the plan, shared by all three prints.
        \App\Services\Survey\PlanAccessRoad::saveFromForm($plan, $r->input('road_sides'));
        \App\Services\Survey\PlanAccessRoad::saveStyleFromForm($plan, $r->only(['road_label', 'road_width', 'road_pos', 'road_offset', 'road_size']));
        foreach ($AP::PEOPLE_FIELDS as $k) {
            if (($d[$k] ?? null) === $AP::OTHER) $d[$k] = $AP::matchChoice(\App\Services\CadastralDept\Normalise::text($d[$k . '_other']), $people);
        }
        // Other: the typed value is kept; one that matches a listed choice (any case or spacing) becomes that choice.
        if (($d['purpose'] ?? null) === $AP::OTHER) {
            $d['purpose'] = $AP::matchChoice(\App\Services\CadastralDept\Normalise::text($d['purpose_other']), $AP::PURPOSES);
        }
        if (($d['plan_no'] ?? null) === $AP::OTHER) {
            $d['plan_no'] = $AP::matchChoice(\App\Services\CadastralDept\Normalise::text($d['plan_no_other']), $planNos);
        }

        $N = \App\Services\CadastralDept\Normalise::class;
        $fields = [];
        foreach (array_keys($AP::FIELDS) as $k) {
            $v = $N::text($d[$k] ?? null);
            // People's names in title case (initials kept), the Survey module's rule; Rank keeps acronyms (SSG, DSG).
            $fields[$k] = match (true) {
                in_array($k, ['applicant', 'surveyed_by', 'drawn_by', 'checked_by', 'passed_by'], true) => app(\App\Services\Survey\CompensationListReader::class)->personName($v),
                $k === 'rank' => $N::name($v),
                default => $v,
            };
        }
        // The "lies on" entries only count when the ground is not open.
        if ($fields['ground_open'] !== 'No') {
            foreach ($AP::LIES_ON as $k) $fields[$k] = '';
        }

        $row = $AP::query()->firstOrNew(['survey_plan_upload_id' => $plan->id]);
        $before = $row->exists ? $row->fields : null;
        $row->fields = $fields;
        $row->save();
        \Illuminate\Support\Facades\Log::info('Application Plan details saved', ['plan' => $plan->upload_ref, 'by' => Auth::id(), 'before' => $before, 'after' => $fields]);

        return redirect()->route('survey-module.survey-plans.application-plan', $plan);
    }

    public function show(Plan $plan)
    {
        $plan->load(array_merge(['files', 'referenceBeacons'], \App\Models\Survey\SurveyPlanSignature::installed() ? ['signatures'] : []));
        $u = Auth::user();

        return view('survey_module.survey_plans.show', [
            'plan'     => $plan,
            'canCheck' => Stages::isChecker($u, $plan),
            'canSign'  => Stages::isSigner($u, $plan),
            'canFinal' => Stages::isStaffUploader($u, $plan),
            'canReset' => Stages::canReset($u, $plan),
            // Stage 2 and stage 4 Sign: which slots this user may sign, and their own signature image.
            'canSlot'  => collect(\App\Models\Survey\SurveyPlanSignature::ALL_SLOTS)->mapWithKeys(fn ($l, $k) => [$k => Stages::canSignSlot($u, $plan, $k)])->all(),
            'mySigner' => $u ? Stages::signerOf($u) : null,
            'traverse' => app(\App\Services\Survey\PlanTraverseSheet::class)->lines($plan),
        ]);
    }

    /** Stage 2, Check: falls on location or not; corrections back to the surveyor (stage 3), none to the SG (stage 4). */
    public function corrections(Request $r, Plan $plan, Stages $stages)
    {
        abort_unless(Stages::isChecker(Auth::user(), $plan), 403, 'Only the checking unit can check a plan, and never its own uploader.');
        $r->validate([
            'check_location'  => ['required', \Illuminate\Validation\Rule::in(array_keys(Plan::CHECK_LOCATIONS))],
            'check_result'    => ['required', \Illuminate\Validation\Rule::in(array_keys(Plan::CHECK_RESULTS))],
            'note'            => 'nullable|required_if:check_result,corrections|string|max:2000',
            'markups'         => 'array|max:20',
            'correction_file' => 'nullable|file|max:25600',
            'signed_file'     => 'nullable|file|max:25600',
        ], [
            'check_location.required' => 'Say whether the map falls on location.',
            'check_result.required'   => 'Say whether there are corrections.',
            'note.required_if'        => 'Say what has to be corrected.',
        ]);
        if ($r->input('check_result') === 'corrections' && $r->hasFile('correction_file')) $stages->checkFile($r->file('correction_file'), 'correction_file');
        $none = $r->input('check_result') === 'none';
        $stages->check($plan, Auth::user(), (string) $r->input('check_result'), (string) $r->input('check_location'), $r->input('note'),
            (array) $r->input('markups', []), $r->file($none ? 'signed_file' : 'correction_file'));

        return redirect()->route('survey-module.survey-plans.show', $this->showParams($plan))->with('success', $none
            ? "{$plan->upload_ref} passed and sent to the SG/DSG for signing (stage 4)."
            : "{$plan->upload_ref} sent back to {$plan->uploaded_by_name} for correction (stage 3).");
    }

    /** Stage 1 step 4 of a KLAES digital plan (2026-12-02): upload the Application Plan; it goes to the unit. */
    public function submit(Request $r, Plan $plan, Stages $stages)
    {
        abort_unless(Stages::isStaffUploader(Auth::user(), $plan), 403, 'Only the surveyor who plotted the plan can send it.');
        $r->validate(['application_file' => 'required|file|max:25600', 'note' => 'nullable|string|max:2000'],
            ['application_file.required' => 'Choose the Application Plan to upload.']);
        $stages->submit($plan, Auth::user(), $r->file('application_file'), $r->input('note'));

        return redirect()->route('survey-module.survey-plans.show', $this->showParams($plan))->with('success', "{$plan->upload_ref} sent to {$plan->unit} for checking.");
    }

    /** Stage 2 step 3 / stage 4 step 2: sign Checked By, Passed By or the SG line after a password or email OTP. JSON. */
    public function signSlot(Request $r, Plan $plan, string $slot, Stages $stages)
    {
        $d = $r->validate(['method' => 'required|in:password,email', 'password' => 'nullable|string|max:200', 'otp' => 'nullable|string|max:10']);
        $row = $stages->signSlot($plan, Auth::user(), $slot, $d['method'], $d['otp'] ?? null, $d['password'] ?? null);

        return response()->json(['ok' => true, 'name' => $row->signer_name, 'rank' => $row->signer_rank, 'image' => $row->image,
            'at' => $row->signed_at?->format('d M Y H:i'), 'day' => $row->signed_at?->format('jS F'), 'place' => $row->placement(),
            'message' => \App\Models\Survey\SurveyPlanSignature::ALL_SLOTS[$slot] . " signed by {$row->signer_name}."]);
    }

    /** Stage 4 step 2: where the signature (and the day and month) go on the surveyor's plan. JSON. */
    public function placeSlot(Request $r, Plan $plan, string $slot, Stages $stages)
    {
        $d = $r->validate([
            'page' => 'nullable|integer|min:1|max:500',
            'x' => 'required|numeric|between:0,1', 'y' => 'required|numeric|between:0,1', 'w' => 'required|numeric|between:0,1',
            'date_x' => 'nullable|numeric|between:0,1', 'date_y' => 'nullable|numeric|between:0,1', 'date_w' => 'nullable|numeric|between:0,1',
        ]);
        $row = $stages->placeSignature($plan, Auth::user(), $slot, $d);

        return response()->json(['ok' => true, 'place' => $row->placement()]);
    }

    /** The plan the SG signs on (stage 4): the newest copy of the surveyor's plan. */
    public function signBase(Plan $plan)
    {
        $base = $plan->signBase();
        abort_unless($base && Storage::disk(Plan::DISK)->exists($base['path']), 404);

        return Storage::disk(Plan::DISK)->response($base['path'], $base['name'], [
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function unsignSlot(Plan $plan, string $slot, Stages $stages)
    {
        $stages->unsignSlot($plan, Auth::user(), $slot);

        return response()->json(['ok' => true]);
    }

    public function signOtp(Plan $plan, string $slot, Stages $stages)
    {
        $res = $stages->signOtp($plan, Auth::user(), $slot);

        return response()->json($res, ($res['success'] ?? false) ? 200 : 422);
    }

    /** Stage Reset (user, 2026-11-22): set a done stage back, with the stages after it; a reason is required. */
    public function resetStage(Request $r, Plan $plan, Stages $stages)
    {
        abort_unless(Stages::canReset(Auth::user(), $plan), 403, 'Only the SG/DSG, the head of the unit or a Super Admin can reset a stage.');
        $data = $r->validate(['stage' => 'required|integer|between:2,4', 'reason' => 'required|string|max:1000', 'what' => 'nullable|in:stage,signatures'],
            ['reason.required' => 'Say why the stage is being reset.']);
        $n = (int) $data['stage'];
        // Reset signatures (2026-12-15): a stage's signatures on their own (the stage too, once it is done).
        if (($data['what'] ?? 'stage') === 'signatures') {
            $wasDone = $plan->isStageDone($n);
            $stages->resetSignatures($plan, Auth::user(), $n, $data['reason']);

            return redirect()->route('survey-module.survey-plans.show', $this->showParams($plan))
                ->with('success', "The stage {$n} signatures of {$plan->upload_ref} were taken off" . ($wasDone ? " and stage {$n} (" . Plan::STAGES[$n] . ') opened again.' : '; they can be signed again.'));
        }
        $stages->reset($plan, Auth::user(), $n, $data['reason']);

        return redirect()->route('survey-module.survey-plans.show', $this->showParams($plan))
            ->with('success', "{$plan->upload_ref} is back at stage {$n} (" . Plan::STAGES[$n] . ').');
    }

    /** The old "No corrections" button: now the same check, without corrections. */
    public function pass(Request $r, Plan $plan, Stages $stages)
    {
        $r->merge(['check_result' => 'none']);

        return $this->corrections($r, $plan, $stages);
    }

    /** Stage 3 (Correction), step 3: the corrected plan, uploaded back to stage 2 for checking again. */
    public function final(Request $r, Plan $plan, Stages $stages)
    {
        abort_unless(Stages::isStaffUploader(Auth::user(), $plan), 403, 'Only the surveyor who uploaded the plan can send the corrected plan.');
        $r->validate(['final_file' => 'required|file|max:25600', 'produced' => 'nullable|in:manual,digital', 'note' => 'nullable|string|max:2000'],
            ['final_file.required' => 'Choose the corrected plan.']);
        $how = ['manual' => 'Corrected manually (other software)', 'digital' => 'Corrected by digital plotting'][$r->input('produced')] ?? null;
        $note = collect([$how, trim((string) $r->input('note')) ?: null])->filter()->implode('. ');
        $stages->uploadFinal($plan, $r->file('final_file'), Auth::user(), null, $note ?: null);

        return redirect()->route('survey-module.survey-plans.show', $this->showParams($plan))->with('success', "Corrected plan {$plan->upload_ref} sent back to {$plan->unit} for checking (stage 2).");
    }

    public function sign(Request $r, Plan $plan, Stages $stages)
    {
        abort_unless(Stages::isSigner(Auth::user(), $plan), 403, 'Only the SG or DSG can sign, and never their own upload.');
        // Signed electronically at step 2, the upload is optional (2026-12-15); the service still asks for it when signed by hand.
        $r->validate(['signing_method' => 'required|in:digital,manual', 'signed_file' => 'nullable|file|max:25600', 'note' => 'nullable|string|max:2000'],
            ['signing_method.required' => 'Choose Digital or Manual.']);
        $stages->sign($plan, Auth::user(), (string) $r->input('signing_method'), $r->file('signed_file'), $r->input('note'));

        return redirect()->route('survey-module.survey-plans.show', $this->showParams($plan))->with('success', "{$plan->upload_ref} is signed.");
    }

    /** A stage file (correction, final, signed). */
    public function stageFile(Plan $plan, PlanFile $file)
    {
        abort_unless((int) $file->survey_plan_upload_id === (int) $plan->id, 404);
        if ($file->file_path === PlanFile::GENERATED_TRAVERSE) return $this->traverse($plan);
        abort_unless($file->file_path && Storage::disk(Plan::DISK)->exists($file->file_path), 404);

        return Storage::disk(Plan::DISK)->response($file->file_path, $file->file_name ?: basename($file->file_path), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A Digital Plotting's traverse with the reference beacon details, as CSV (Kunle, 2026-11-17). */
    public function traverse(Plan $plan)
    {
        abort_unless($plan->isDigital(), 404);

        return response(app(\App\Services\Survey\PlanTraverseSheet::class)->csv($plan), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $plan->upload_ref . '-traverse.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Add layer > Geodatabase (Recording 5, 2026-11-16): the zipped .gdb's catalog, its datasets and layers. */
    public function gdbCatalog(Request $r, \App\Services\Survey\GdbCatalog $catalog)
    {
        $r->validate(['gdb' => 'required|file|max:' . (\App\Services\Survey\GdbCatalog::MAX_MB * 1024)], ['gdb.max' => 'The geodatabase zip can be at most ' . \App\Services\Survey\GdbCatalog::MAX_MB . ' MB.']);
        try {
            return response()->json($catalog->open($r->file('gdb'), $r->boolean('tables')));   // tables: replica Synchronize
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** The layers picked in the catalog, as GeoJSON in their own coordinates (the card converts them). */
    public function gdbCatalogRead(Request $r, \App\Services\Survey\GdbCatalog $catalog)
    {
        $d = $r->validate(['token' => 'required|string|max:40', 'layers' => 'required|array|max:50', 'layers.*' => 'string|max:160', 'bbox' => 'nullable|array|size:4', 'bbox.*' => 'numeric']);
        try {
            return response()->json($catalog->read($d['token'], $d['layers'], $d['bbox'] ?? null));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Reference beacon dropdown: captured beacons (with X / Y) and the Extant Beacons list. */
    public function beacons(Request $r)
    {
        return response()->json(['data' => $this->plans->searchBeacons((string) $r->query('q', ''))]);
    }

    /** Survey Plan Check > Export > Geodatabase (user, 2026-11-15): the card's features as a zipped File GDB. */
    public function gdb(Request $r, \App\Services\Survey\PlanCheckGdb $gdb)
    {
        $data = $r->validate(['epsg' => 'required|string|max:10', 'name' => 'nullable|string|max:60', 'layers' => 'required|array']);
        try {
            $zip = $gdb->make($data['layers'], $data['epsg'], $data['name'] ?? 'survey_plan');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 500);
        }

        return response()->download($zip, 'survey-plan-' . now()->format('YmdHi') . '-geodatabase.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
