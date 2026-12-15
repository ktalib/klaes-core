<?php

namespace App\Http\Controllers\SurveyorPortal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Survey\LookupController;
use App\Models\Survey\SurveyApplicationPlan as AP;
use App\Models\Survey\SurveyPlanFile as PlanFile;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Services\Survey\CompensationListReader;
use App\Services\Survey\SurveyPlanUploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Survey Plan Upload on the MLPP-SG portal (Survey Update 5g/5h, user 2026-11-10: "both" KLAES and the
 * portal). The same short form as KLAES; "Drawn by" starts as the surveyor's own name. The surveyor sees
 * only their own uploads; the unit chosen gets them in KLAES.
 */
class SurveyPlanController extends Controller
{
    public function __construct(private SurveyPlanUploads $plans)
    {
    }

    private function me()
    {
        return Auth::guard('surveyor')->user();
    }

    /**
     * Survey Plan Management (Recording 5, 2026-11-16): Manual Upload (the short form, the plan file, the coordinate
     * system and one reference beacon) and the surveyor's uploads, a table each for Manual Upload and Digital Plotting.
     */
    public function index(Request $r)
    {
        abort_unless(Plan::installed(), 404);
        $method = $r->query('method') === Plan::METHOD_DIGITAL ? Plan::METHOD_DIGITAL : Plan::METHOD_MANUAL;
        $mine = fn () => Plan::where('surveyor_portal_account_id', $this->me()->id);
        // The four stages on the sidebar (user, 2026-11-19): Stage 2 = plans that have been checked; Stage 3 = checked
        // plans waiting for this surveyor's final survey plan. Either lists both methods.
        $stageView = in_array((int) $r->query('stage'), [2, 3], true) ? (int) $r->query('stage') : null;
        $rows = $mine()->when($stageView === null, fn ($q) => $q->ofMethod($method))
            ->when($stageView === 2, fn ($q) => $q->where('stage', '>=', Plan::STAGE_CORRECTION))
            // Stage 3 = Correction (2026-12-15): checked plans with corrections, waiting for this surveyor.
            ->when($stageView === 3, fn ($q) => $q->where('stage', Plan::STAGE_CORRECTION)->where(fn ($w) => $w->whereNull('check_result')->orWhere('check_result', '<>', 'none')));

        return view('surveyor_portal.survey_plans.index', [
            'rows' => $rows->orderByDesc('id')->paginate(20)->withQueryString(),
            'stageView' => $stageView,
            'method' => $method,
            'methodCounts' => [
                Plan::METHOD_MANUAL => $mine()->ofMethod(Plan::METHOD_MANUAL)->count(),
                Plan::METHOD_DIGITAL => $mine()->ofMethod(Plan::METHOD_DIGITAL)->count(),
            ],
            'districts' => LookupController::options('districts'),
            'lgas' => CompensationListReader::LGAS,
            'me' => $this->me(),
        ]);
    }

    /** Digital Plotting: its own page, for the map's room. No file: the plotting is the plan. */
    public function digital()
    {
        abort_unless(Plan::installed(), 404);

        return view('surveyor_portal.survey_plans.digital', [
            'districts' => LookupController::options('districts'),
            'lgas' => CompensationListReader::LGAS,
            'me' => $this->me(),
        ]);
    }

    /** Survey Plan Upload > Signed (user, 2026-11-12): the surveyor's plans with a signed copy. */
    public function signed(Request $r)
    {
        abort_unless(Plan::installed(), 404);
        $term = trim((string) $r->query('q', ''));

        return view('surveyor_portal.survey_plans.signed', [
            'rows' => Plan::with('files')->where('surveyor_portal_account_id', $this->me()->id)->where('stage', Plan::STAGE_SIGNED)
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('upload_ref', 'like', "%{$term}%")->orWhere('plot_no', 'like', "%{$term}%")
                    ->orWhere('district', 'like', "%{$term}%")->orWhere('lga', 'like', "%{$term}%")->orWhere('location', 'like', "%{$term}%")))
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'search' => $term,
        ]);
    }

    public function store(Request $r)
    {
        abort_unless(Plan::installed(), 404);
        $method = $r->input('plan_method') === Plan::METHOD_DIGITAL ? Plan::METHOD_DIGITAL : Plan::METHOD_MANUAL;
        $fields = $this->plans->validated($r, false, $method);
        // Digital Plotting into a plotting layer of the surveyor's company (user, 2026-11-23: plotting layers on the
        // portal, seen by the company and KLAES staff), as on KLAES: checked first, filled and linked to the plan.
        $me = $this->me();
        $plotting = null;
        if ($method === Plan::METHOD_DIGITAL && ctype_digit((string) $r->input('plotting_layer')) && \App\Models\Survey\SurveyFeatureLayer::plottingInstalled() && \App\Models\Survey\SurveyFeatureLayer::portalInstalled()) {
            $layer = \App\Models\Survey\SurveyFeatureLayer::findOrFail((int) $r->input('plotting_layer'));
            $ours = $layer->portal_account_id && ($me->company_id ? (int) $layer->portal_company_id === (int) $me->company_id
                : (int) $layer->portal_account_id === (int) $me->id && ! $layer->portal_company_id);
            $ours = $ours || in_array((int) $layer->id, \App\Models\Survey\SurveyFeatureLayer::generalPlottingIds(), true);   // the general plotting layer (2026-11-29)
            abort_unless($ours, 404);
            $plotting = app(\App\Services\Survey\PlottingLayers::class)->validated($layer, $r->input('plotting_layer_data'));
        }
        $plan = $this->plans->store($fields, $r->file('plan_file'), null, $me);
        // The map's Layout View goes in with the plan (user, 2026-11-25: saved per plan).
        if ($method === Plan::METHOD_DIGITAL) {
            app(\App\Services\Survey\PlanLayouts::class)->saveWithNewPlan($plan, $r->input('map_layout'), null, 'portal');
        }
        $also = '';
        if ($plotting) {
            try {
                $company = $me->company_id ? trim((string) \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('survey_companies')->where('id', $me->company_id)->value('name')) : '';
                $by = mb_substr(trim($me->holder_name ?: $me->name) . ($company !== '' ? " ($company)" : '') . ' · KN-MLPP-SG', 0, 255);
                $res = \Illuminate\Database\Eloquent\Model::withoutEvents(fn () => app(\App\Services\Survey\PlottingLayers::class)
                    // A plotting layer registered as versioned (2026-11-27) goes into the version chosen on the map.
                    ->saveAny($plotting, $plan->id, $me, $r->input('gdb_version'), ['portal_account_id' => $me->id, 'created_by' => null, 'updated_by' => null], $by));
                $also = " The plotting is in {$plotting['parent']->name}: {$res['points']} new beacon(s), {$res['lines']} new line(s)"
                    . ($res['polygon'] === 'added' ? ', the plot' : ($res['polygon'] === 'kept' ? ', the plot (already there)' : '')) . '.';
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Portal Digital Plotting: the plotting layer was not filled', ['plan' => $plan->id, 'layer' => $plotting['parent']->id, 'error' => $e->getMessage()]);
                $also = " The plotting could not be saved into {$plotting['parent']->name}: " . ($e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : 'please try again from the map.');
            }
        }

        if (! $plan->isSubmitted()) {
            // Digital Upload (Kunle, 2026-12-02; the portal too, same day): plotting and raw upload done; Generate Plan
            // and Upload are on the plan's page.
            return redirect()->route('surveyor-portal.survey-plans.show', $plan->id)
                ->with('status', "{$plan->upload_ref} saved: Plotting and Raw Upload done. Now Generate Plan (step 3) and Upload it (step 4) to send it to {$plan->unit}." . $also);
        }

        return redirect()->route('surveyor-portal.survey-plans.index', ['method' => $method])
            ->with('status', "{$plan->upload_ref} " . ($plan->isDigital() ? 'plotted' : 'uploaded') . " and sent to {$plan->unit}." . $also);
    }

    /*
     | Digital Upload, Stage 1 on the portal (Kunle, 2026-12-02; user, same day: "we have to update the portal too"), as in
     | KLAES: 1 Plotting (COGO) and 2 Raw Upload on save, 3 Generate Plan (the Application Plan), 4 Upload, which sends the
     | plan to its checking unit. The surveyor fills in the application's details; the office-use entries (Checked by,
     | Passed by, Rank, Date, Amount Paid, Receipt No.) are the office's and are not shown here. The file is looked up by
     | its number only: the records' plot comes back, never the owner (user's pick, 2026-12-02).
     */

    /** The office's entries on the Application Plan: kept as they are by the portal's save. */
    private const AP_OFFICE = ['checked_by', 'amount_paid', 'receipt_no', 'passed_by', 'rank', 'date'];

    /** The surveyor's own digital plan, for its Application Plan. */
    private function ownForApplicationPlan(int $plan): Plan
    {
        abort_unless(AP::installed(), 404);
        $p = Plan::with(['files', 'referenceBeacons'])->where('surveyor_portal_account_id', $this->me()->id)->findOrFail($plan);
        abort_unless($p->isDigital(), 404);

        return $p;
    }

    /** Stage 1 step 3: the Application Plan's details (only before the check is done, as in KLAES). */
    public function applicationPlanForm(int $plan)
    {
        $p = $this->ownForApplicationPlan($plan);
        if ($p->generatesFinal()) {
            return redirect()->route('surveyor-portal.survey-plans.show', $p->id)->withErrors(['plan' => "{$p->upload_ref} is past the check: the Application Plan can no longer be changed."]);
        }
        $ap = AP::entriesFor($p);
        if (trim((string) ($ap['surveyed_by'] ?? '')) === '') $ap['surveyed_by'] = (string) $this->me()->name;

        return view('surveyor_portal.survey_plans.application_plan_form', [
            'plan' => $p,
            'ap' => $ap,
            'road' => ['sides' => \App\Services\Survey\PlanAccessRoad::sides($p), 'on' => \App\Services\Survey\PlanAccessRoad::selected($p), 'style' => \App\Services\Survey\PlanAccessRoad::style($p)],
        ]);
    }

    /** Stage 1 step 3: save the details; the printout is then on the plan's page (Print), as KLAES's Save & Print. */
    public function saveApplicationPlan(Request $r, int $plan)
    {
        $p = $this->ownForApplicationPlan($plan);
        if ($p->generatesFinal()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan' => "{$p->upload_ref} is past the check: the Application Plan can no longer be changed."]);
        }
        $mine = array_values(array_diff(array_keys(AP::FIELDS), self::AP_OFFICE));
        $rules = [];
        foreach ($mine as $k) {
            $rules[$k] = ['nullable', 'string', 'max:' . (in_array($k, ['address', 'location', 'purpose'], true) ? 300 : 120)];
        }
        $rules['scale'] = ['nullable', 'in:' . implode(',', AP::SCALES)];
        $rules['ground_open'] = ['nullable', 'in:Yes,No'];
        // Purpose and Plan No.: the lists, or one Other with the value specified (development standard 6).
        $planNos = AP::planNoChoices();
        $rules['purpose'] = ['nullable', \Illuminate\Validation\Rule::in([...AP::PURPOSES, AP::OTHER])];
        $rules['purpose_other'] = ['nullable', 'required_if:purpose,' . AP::OTHER, 'string', 'max:300'];
        $rules['plan_no'] = ['nullable', \Illuminate\Validation\Rule::in([...$planNos, AP::OTHER])];
        $rules['plan_no_other'] = ['nullable', 'required_if:plan_no,' . AP::OTHER, 'string', 'max:120'];
        $rules['ap_sheet_metric'] = ['nullable', \Illuminate\Validation\Rule::in(\App\Services\Survey\MapSheets::METRIC)];
        $rules['ap_sheet_imperial'] = ['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Services\Survey\MapSheets::IMPERIAL))];
        $d = $r->validate($rules, [
            'ap_sheet_metric.in' => 'Choose the Metric map sheet from the list.',
            'ap_sheet_imperial.in' => 'Choose the Imperial map sheet from the list.',
            'scale.in' => 'Choose a scale from the list, or Auto.',
            'purpose.in' => 'Choose the purpose from the list, or Other.',
            'purpose_other.required_if' => 'Specify the purpose.',
            'plan_no.in' => 'Choose the Plan No. from the list, or Other.',
            'plan_no_other.required_if' => 'Specify the Plan No.',
        ], AP::FIELDS + ['purpose_other' => 'Specify purpose', 'plan_no_other' => 'Specify Plan No.']);
        // The file number must be one the records hold; it is kept exactly as typed (an identifier).
        $fileNo = trim((string) ($d['file_number'] ?? ''));
        if ($fileNo !== '' && ! $this->fileKnown($fileNo)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['file_number' => "File number {$fileNo} is not in the records. Check it, or leave it blank."]);
        }
        $d['map_sheet'] = collect([$d['ap_sheet_metric'] ?? null, $d['ap_sheet_imperial'] ?? null])->filter()->implode(' / ');
        \App\Services\Survey\PlanAccessRoad::saveFromForm($p, $r->input('road_sides'));
        \App\Services\Survey\PlanAccessRoad::saveStyleFromForm($p, $r->only(['road_label', 'road_width', 'road_pos', 'road_offset', 'road_size']));
        $N = \App\Services\CadastralDept\Normalise::class;
        if (($d['purpose'] ?? null) === AP::OTHER) $d['purpose'] = AP::matchChoice($N::text($d['purpose_other']), AP::PURPOSES);
        if (($d['plan_no'] ?? null) === AP::OTHER) $d['plan_no'] = AP::matchChoice($N::text($d['plan_no_other']), $planNos);

        $row = AP::query()->firstOrNew(['survey_plan_upload_id' => $p->id]);
        $before = $row->exists ? $row->fields : null;
        $fields = array_fill_keys(array_keys(AP::FIELDS), '');
        foreach (self::AP_OFFICE as $k) $fields[$k] = (string) (((array) $before)[$k] ?? '');
        foreach ($mine as $k) {
            $v = $k === 'file_number' ? $fileNo : $N::text($d[$k] ?? null);
            // People's names in title case (initials kept), as KLAES saves them.
            $fields[$k] = in_array($k, ['applicant', 'surveyed_by', 'drawn_by'], true) ? app(CompensationListReader::class)->personName($v) : $v;
        }
        if ($fields['ground_open'] !== 'No') {
            foreach (AP::LIES_ON as $k) $fields[$k] = '';
        }
        $row->fields = $fields;
        $row->save();
        \Illuminate\Support\Facades\Log::info('Application Plan details saved (portal)', ['plan' => $p->upload_ref, 'portal_account' => $this->me()->id, 'before' => $before, 'after' => $fields]);

        // Back to the plan's page: Print is on step 3 there, and the printed plan is uploaded at step 4.
        return redirect()->route('surveyor-portal.survey-plans.show', $p->id)
            ->with('status', "Application Plan of {$p->upload_ref} saved. Print it (step 3), then upload it (step 4)" . ($p->isSubmitted() ? '.' : " to send the plan to {$p->unit}."));
    }

    /** The Application Plan printout of the surveyor's own plan: the same form KLAES prints. */
    public function applicationPlan(int $plan)
    {
        $p = $this->ownForApplicationPlan($plan);
        $kind = fn (?string $mime, ?string $name) => match (true) {
            str_starts_with((string) $mime, 'image/') && ! str_contains((string) $mime, 'tif') => 'image',
            $mime === 'application/pdf' || str_ends_with(strtolower((string) $name), '.pdf') => 'pdf',
            default => null,
        };
        $planImage = null;
        foreach ([PlanFile::KIND_SIGNED, PlanFile::KIND_FINAL] as $k) {
            $f = $p->latestFile($k);
            if ($f && $f->file_path && ($t = $kind($f->file_mime, $f->file_name))) {
                $planImage = ['url' => route('surveyor-portal.survey-plans.stage-file', [$p->id, $f->id]), 'type' => $t, 'name' => $f->file_name];
                break;
            }
        }
        if (! $planImage && $p->file_path && ($t = $kind($p->file_mime, $p->file_name))) {
            $planImage = ['url' => route('surveyor-portal.survey-plans.file', $p->id), 'type' => $t, 'name' => $p->file_name];
        }
        $ap = AP::entriesFor($p);
        $trackingId = $this->trackingIdFor($ap['file_number'] ?? '');
        $qrPayload = collect([
            'KLAES Application Plan',
            $trackingId ? 'Tracking ID: ' . $trackingId : null,
            ($ap['file_number'] ?? '') !== '' ? 'File No: ' . $ap['file_number'] : null,
            'Ref: ' . $p->upload_ref,
            $ap['plan_no'] !== '' ? 'Plan No: ' . $ap['plan_no'] : null,
            $ap['plot_no'] !== '' ? 'Plot No: ' . $ap['plot_no'] : null,
            $ap['location'] !== '' ? 'Location: ' . $ap['location'] : null,
            route('survey-module.survey-plans.show', $p),
        ])->filter()->implode("\n");

        return view('survey_module.survey_plans.application_plan', [
            'planImage' => $planImage,
            'qrPayload' => $qrPayload,
            'ap' => $ap,
            'beacons' => $p->referenceBeacons->map(fn ($b) => ['no' => (string) $b->beacon_no, 'e' => $b->coord_x, 'n' => $b->coord_y])->all(),
            'coordSystem' => $p->coord_system ?: '26332',
            'coordSystemLabel' => $p->coord_system_label ?: Plan::COORD_SYSTEMS['26332'],
            'printGraphics' => null,   // Map Graphics are edited in KLAES only
            'signatures' => \App\Models\Survey\SurveyPlanSignature::installed()
                ? collect(\App\Models\Survey\SurveyPlanSignature::SLOTS)->mapWithKeys(fn ($l, $k) => [$k => $p->signatureIn($k)])->all() : [],
            'roadSides' => \App\Services\Survey\PlanAccessRoad::selected($p),
            'roadStyle' => \App\Services\Survey\PlanAccessRoad::style($p),
        ]);
    }

    /** Stage 1 step 4: upload the Application Plan; the plan goes to its checking unit. */
    public function submit(Request $r, int $plan, \App\Services\Survey\SurveyPlanStages $stages)
    {
        $p = $this->ownForApplicationPlan($plan);
        $r->validate(['application_file' => 'required|file|max:25600', 'note' => 'nullable|string|max:2000'],
            ['application_file.required' => 'Choose the Application Plan to upload.']);
        $stages->submit($p, null, $r->file('application_file'), $r->input('note'), $this->me());

        return redirect()->route('surveyor-portal.survey-plans.show', $p->id)->with('status', "{$p->upload_ref} sent to {$p->unit} for checking.");
    }

    /** The file number looked up by number only: found or not, and the plot the records hold. Never the owner. */
    public function lookupFile(Request $r)
    {
        $no = trim(mb_substr((string) $r->query('file_number', ''), 0, 100));
        if ($no === '') return response()->json(['found' => false]);
        $found = $this->fileKnown($no);

        return response()->json(['found' => $found, 'file_number' => $no, 'plot' => $found ? (AP::plotForFile($no) ?? '') : '']);
    }

    /** Is the file number in the records (indexing, or File Commissioning not deleted)? */
    private function fileKnown(string $no): bool
    {
        $db = \Illuminate\Support\Facades\DB::connection('sqlsrv');
        if ($db->table('file_indexings')->where(fn ($q) => $q->where('file_number', $no)->orWhere('temp_file_no', $no))->exists()) return true;

        return $db->table('fileNumber')->where(fn ($q) => $q->where('mlsfNo', $no)->orWhere('kangisFileNo', $no)->orWhere('NewKANGISFileNo', $no))
            ->where(fn ($q) => $q->whereNull('is_deleted')->orWhere('is_deleted', 0))->exists();
    }

    /** The land file's tracking ID for the QR, as KLAES's print. */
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

    /** The surveyor's own plan: its stage, reference beacons, corrections and signed copy (CR 11112026-2). */
    public function show(int $plan)
    {
        $p = Plan::with(['files', 'referenceBeacons'])->where('surveyor_portal_account_id', $this->me()->id)->findOrFail($plan);

        return view('surveyor_portal.survey_plans.show', ['plan' => $p]);
    }

    /** Stage 3 (Correction, 2026-12-15): the corrected plan, uploaded back to stage 2 for checking again. */
    public function final(Request $r, int $plan, \App\Services\Survey\SurveyPlanStages $stages)
    {
        $p = Plan::where('surveyor_portal_account_id', $this->me()->id)->findOrFail($plan);
        $r->validate(['final_file' => 'required|file|max:25600', 'produced' => 'nullable|in:manual,digital', 'note' => 'nullable|string|max:2000'],
            ['final_file.required' => 'Choose the corrected plan.']);
        $how = ['manual' => 'Corrected manually (other software)', 'digital' => 'Corrected by digital plotting'][$r->input('produced')] ?? null;
        $note = collect([$how, trim((string) $r->input('note')) ?: null])->filter()->implode('. ');
        $stages->uploadFinal($p, $r->file('final_file'), null, $this->me(), $note ?: null);

        return redirect()->route('surveyor-portal.survey-plans.show', $p->id)->with('status', "Corrected plan {$p->upload_ref} sent back to {$p->unit} for checking.");
    }

    /** A stage file of the surveyor's own plan. */
    public function stageFile(int $plan, int $file)
    {
        $p = Plan::where('surveyor_portal_account_id', $this->me()->id)->findOrFail($plan);
        $f = \App\Models\Survey\SurveyPlanFile::where('survey_plan_upload_id', $p->id)->findOrFail($file);
        if ($f->file_path === \App\Models\Survey\SurveyPlanFile::GENERATED_TRAVERSE) {
            return response(app(\App\Services\Survey\PlanTraverseSheet::class)->csv($p), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $p->upload_ref . '-traverse.csv"', 'Cache-Control' => 'private, no-store']);
        }
        abort_unless($f->file_path && Storage::disk(Plan::DISK)->exists($f->file_path), 404);

        return Storage::disk(Plan::DISK)->response($f->file_path, $f->file_name ?: basename($f->file_path), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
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

    public function beacons(Request $r)
    {
        return response()->json(['data' => $this->plans->searchBeacons((string) $r->query('q', ''))]);
    }

    /** The surveyor's own plan file. */
    public function file(int $plan)
    {
        $p = Plan::where('surveyor_portal_account_id', $this->me()->id)->findOrFail($plan);
        if ($p->isDigital() && ! $p->file_path) {
            return redirect()->route('surveyor-portal.survey-plans.show', $p->id);
        }
        abort_unless($p->file_path && Storage::disk(Plan::DISK)->exists($p->file_path), 404);

        return Storage::disk(Plan::DISK)->response($p->file_path, $p->file_name ?: basename($p->file_path), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
