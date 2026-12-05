<?php

namespace App\Http\Controllers\CadastralDept;

use App\Http\Controllers\Controller;
use App\Models\CadastralDept\CadastralFirstChartingCheck as Check;
use App\Services\AuditService;
use App\Services\Cadastral\CadastralDocuments as Docs;
use App\Services\Cadastral\FileNumberFormat;
use App\Services\CadastralDept\DeskAccess;
use App\Services\CadastralDept\IntakeLookup;
use App\Services\CadastralDept\MetricSheets;
use App\Services\Survey\LayoutPlanNumbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cadastral > GIS > 1st Charting Check (user, 2026-12-01): a small data entry card for
 * plots already charted, one tab each for Direct Allocation (the Composite Plan) and Conversion.
 * Picking the file number backfills Land Use and File Title (and Plot No. when the
 * records hold it). A file number is entered once.
 *
 * Under Cadastral Information, after the FMC (user, 2026-12-01; first built under GIS). Its own module in the users'
 * roles, Cad - 1st Charting Check (user_roles, Cadastral department); Central Admin and Super Admin pass.
 */
class FirstChartingCheckController extends Controller
{
    public const MODULE = 'Cad - 1st Charting Check';

    public function __construct(private DeskAccess $access, private Docs $docs)
    {
    }

    public function index(Request $request)
    {
        $this->gate($request);

        $type = $this->type($request->query('type'));
        $search = trim((string) $request->query('q', ''));
        $installed = Schema::connection('sqlsrv')->hasTable('cadastral_first_charting_checks');

        $rows = null;
        $counts = [];
        if ($installed) {
            $this->fillFromIndexing();
            $rows = Check::query()->with('creator')
                ->where('check_type', $type)
                ->when($search !== '', function ($q) use ($search) {
                    $like = '%' . $search . '%';
                    $q->where(fn ($w) => $w->where('file_number', 'like', $like)->orWhere('file_title', 'like', $like)
                        ->orWhere('plot_no', 'like', $like)->orWhere('layout_plot_no', 'like', $like)->orWhere('layout_name', 'like', $like)
                        ->orWhere('tp_no', 'like', $like)->orWhere('utm_sheet', 'like', $like));
                })
                ->orderByDesc('id')->paginate(25)->withQueryString();
            $counts = Check::query()->select('check_type', DB::raw('COUNT(*) AS n'))->groupBy('check_type')->pluck('n', 'check_type')->all();
        }

        $tpNos = LayoutPlanNumbers::both()->all();
        $layoutNames = collect($tpNos)->pluck('name')->filter()->unique(fn ($n) => mb_strtoupper($n))->sort()->values()->all();

        return view('cadastral_dept.first_charting_check.index', [
            'type' => $type,
            'types' => Check::TYPES,
            'rows' => $rows,
            'counts' => $counts,
            'search' => $search,
            'installed' => $installed,
            'tpNos' => $tpNos,
            'layoutNames' => $layoutNames,
            'sheets' => (new MetricSheets())->all(),
            // Each entry's plan (the current one; a replaced plan stays in EDMS, superseded).
            'plans' => $rows ? $this->plansFor($rows) : collect(),
            // Land Use drop-down (user, 2026-12-01): the shared list (FileNumberLandUse), plus Other (specify) on the card.
            'landUses' => collect(\App\Support\FileNumberLandUse::LABELS)->map(fn ($l) => mb_strtoupper($l))->unique()->values()->all(),
            'canUploadPlan' => Docs::installed(),
        ]);
    }

    /**
     * Entries saved before their file was indexed (user, 2026-12-02: "these shld automatically be updated once the files are
     * indexed"): a blank File Title, Plot No. (records) or Land Use, and the missing indexing link, are filled from
     * file_indexings and saved, so the list, its search and the card show them. Matched on the file-number string, or
     * temp_file_no for a (T) file; the first live indexing of a number wins. Only blanks are filled: what was typed or
     * backfilled before stays. Runs when the list opens; a failure is logged and never stops the page.
     */
    private function fillFromIndexing(): void
    {
        try {
            $blank = fn ($col) => fn ($w) => $w->whereNull($col)->orWhereRaw("LTRIM(RTRIM($col)) = ''");
            $need = Check::query()->whereNotNull('file_number')->whereRaw("LTRIM(RTRIM(file_number)) <> ''")
                ->where(fn ($q) => $q->where($blank('file_title'))->orWhere($blank('plot_no'))->orWhere($blank('land_use'))->orWhereNull('file_indexing_id'))
                ->get(['id', 'file_number', 'file_title', 'plot_no', 'land_use', 'file_indexing_id']);
            if ($need->isEmpty()) return;

            $key = fn ($v) => mb_strtoupper(trim((string) $v));
            $by = [];
            foreach ($need->map(fn ($r) => trim((string) $r->file_number))->unique()->chunk(500) as $nums) {
                $found = DB::connection('sqlsrv')->table('file_indexings')
                    ->where(fn ($w) => $w->whereNull('is_deleted')->orWhere('is_deleted', 0))
                    ->where(fn ($w) => $w->whereIn('file_number', $nums->values()->all())->orWhereIn('temp_file_no', $nums->values()->all()))
                    ->orderBy('id')->get(['id', 'file_number', 'temp_file_no', 'file_title', 'plot_number', 'land_use_type']);
                foreach ($found as $f) {
                    foreach ([$f->file_number, $f->temp_file_no] as $k) {
                        $k = $key($k);
                        if ($k !== '' && ! isset($by[$k])) $by[$k] = $f;
                    }
                }
            }

            $filled = 0;
            foreach ($need as $r) {
                $f = $by[$key($r->file_number)] ?? null;
                if (! $f) continue;
                $set = [];
                if (trim((string) $r->file_title) === '' && trim((string) $f->file_title) !== '') $set['file_title'] = mb_substr(trim($f->file_title), 0, 500);
                if (trim((string) $r->plot_no) === '' && trim((string) $f->plot_number) !== '') $set['plot_no'] = mb_substr(trim($f->plot_number), 0, 100);
                if (trim((string) $r->land_use) === '' && trim((string) $f->land_use_type) !== '') $set['land_use'] = mb_strtoupper(trim($f->land_use_type));
                if (! $r->file_indexing_id) $set['file_indexing_id'] = $f->id;
                if (! $set) continue;
                Check::whereKey($r->id)->update($set);
                $filled++;
            }
            if ($filled) \Illuminate\Support\Facades\Log::info('1st Charting Check: filled from indexing', ['entries' => $filled]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('1st Charting Check: fill from indexing failed', ['error' => $e->getMessage()]);
        }
    }

    /** The picked file's Land Use, File Title and Plot No. from the records. READ ONLY. */
    public function lookup(Request $request, IntakeLookup $intake)
    {
        $this->gate($request);

        $type = $this->type($request->query('type'));
        $number = trim((string) $request->query('file_number', ''));
        if ($number === '') {
            return response()->json(['ok' => false, 'message' => 'Select a file number first.']);
        }

        $r = $intake->resolve(['file_number' => $number, 'tab' => (string) $request->query('tab', ''), 'workflow' => 'verification']);
        $file = $r['file'] ?? null;

        $landUse = null;
        if ($file && !empty($file['file_indexing_id'])) {
            $landUse = trim((string) DB::connection('sqlsrv')->table('file_indexings')->where('id', $file['file_indexing_id'])->value('land_use_type')) ?: null;
        }
        $landUse = $landUse ?: FileNumberFormat::landUseLabel($number);

        $existing = $this->existing($number);

        return response()->json([
            'ok' => true,
            'found' => (bool) $file,
            'message' => $file ? null : ($r['message'] ?? 'No record found for this file number; type the details.'),
            'candidates' => $r['status'] === 'ambiguous' ? $r['candidates'] : [],
            'file_number' => $file['file_number'] ?? $number,
            'file_indexing_id' => $file['file_indexing_id'] ?? null,
            'file_title' => $file['title'] ?? null,
            'plot_no' => $file['plot'] ?? null,
            'land_use' => $landUse ? mb_strtoupper($landUse) : null,
            'duplicate' => $existing ? $this->duplicateMessage($existing) : null,
        ]);
    }

    /**
     * Conversion's File No. drop-down (user, 2026-12-01: "for conversion the file number be drop down, for SLTR and
     * CON- files only"): the indexed files of the type's prefixes whose number or title holds what was typed, first 50.
     * READ ONLY.
     */
    public function files(Request $request)
    {
        $this->gate($request);

        $type = $this->type($request->query('type', 'conversion'));
        $q = trim(preg_replace('/\s+/u', ' ', (string) $request->query('q', '')));
        $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q) . '%';

        $db = DB::connection('sqlsrv');
        $prefixes = Check::TYPES[$type]['prefixes'];
        $starts = str_replace('%', '', $like) . '%';
        $search = fn (string $table, string $num, string $title) => $db->table($table)->lock('WITH (NOLOCK)')
            ->select(DB::raw("LTRIM(RTRIM($num)) AS file_number"), DB::raw("MAX($title) AS file_title"))
            ->where(function ($w) use ($prefixes, $num) {
                foreach ($prefixes as $p) $w->orWhere($num, 'like', $p . '%');
            })
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where($num, 'like', $like)->orWhere($title, 'like', $like)))
            ->groupBy(DB::raw("LTRIM(RTRIM($num))"))
            ->orderByRaw("CASE WHEN LTRIM(RTRIM($num)) LIKE ? THEN 0 ELSE 1 END", [$starts])
            ->orderBy(DB::raw("LTRIM(RTRIM($num))"))
            ->limit(50)->get();
        // Indexed files first; the file register adds the ones not indexed yet (user, 2026-12-01: no validation on
        // file numbers, "especially for files that have not been indexed").
        $indexed = $search('file_indexings', 'file_number', 'file_title');
        $register = $search('fileNumber', 'mlsfNo', 'FileName');
        $rows = $indexed->concat($register)->unique(fn ($r) => mb_strtoupper($r->file_number))
            ->sortBy(fn ($r) => [stripos($r->file_number, trim($q)) === 0 ? 0 : 1, $r->file_number])->take(50);

        return response()->json($rows->map(fn ($r) => ['v' => $r->file_number, 't' => $r->file_number . ($r->file_title ? ' — ' . trim($r->file_title) : '')])->values());
    }

    public function store(Request $request, AuditService $audit)
    {
        $this->gate($request);
        $data = $this->validated($request);

        if ($existing = $this->existing($data['file_number'])) {
            return back()->withInput()->with('error', $this->duplicateMessage($existing));
        }

        // No upload: the plan already on its TP No. / sheet, copied into this file's folder (user, 2026-12-01).
        [$plan, $shared] = $this->planToFile($request, $data);
        $indexing = $this->planIndexing($plan, $data);
        $check = $this->withPlan($plan, $indexing, fn () => Check::create($data + ['created_by' => auth()->id(), 'updated_by' => auth()->id()]));
        $audit->logAction('Cadastral 1st Charting Check Added', 'CadastralFirstChartingCheck', $check->id, null, $data + ['plan' => $plan ? ($shared ? 'from ' . $shared->from : 'uploaded') : null],
            "1st Charting Check ({$check->typeLabel()}) for {$check->fileLabel()}");

        return redirect()->route('cadastral-dept.first-charting-check.index', ['type' => $check->check_type])
            ->with('success', "Saved the 1st Charting Check for {$check->fileLabel()}" . $this->planNote($request, $shared, $check, ', with its plan.'));
    }

    public function update(Request $request, Check $check, AuditService $audit)
    {
        $this->gate($request);
        $data = $this->validated($request, $check->check_type);

        if ($existing = $this->existing($data['file_number'], $check->id)) {
            return back()->withInput()->with('error', $this->duplicateMessage($existing));
        }

        $old = $check->only(array_keys($data));
        // An entry with no plan of its own takes its TP No.'s / sheet's, copied in, as a new one does.
        [$plan, $shared] = $this->planToFile($request, $data, $check);
        $indexing = $this->planIndexing($plan, $data);
        $this->withPlan($plan, $indexing, function () use ($check, $data) { $check->update($data + ['updated_by' => auth()->id()]); return $check; });
        $audit->logAction('Cadastral 1st Charting Check Edited', 'CadastralFirstChartingCheck', $check->id, $old, $data + ['plan_replaced' => $plan ? ($shared ? 'from ' . $shared->from : 'uploaded') : null],
            "1st Charting Check ({$check->typeLabel()}) for {$check->fileLabel()} edited");

        return redirect()->route('cadastral-dept.first-charting-check.index', ['type' => $check->check_type])
            ->with('success', "Updated the 1st Charting Check for {$check->fileLabel()}" . $this->planNote($request, $shared, $check, ', with the new plan.'));
    }

    /**
     * The plan (user, 2026-12-01: "add where to upload plan on the two cards"). An indexed file's plan goes into its
     * EDMS folder as a scan (CadastralDocuments: Cadastral Registry, Scan Upload / Page Typing see it). A file with no
     * index record is never refused ("don't put validation on the file numbers, especially for files that have not
     * been indexed"): its plan is written to the same EDMS folder and pointed at from the entry (plan_path), since a
     * scan row needs an index record.
     */
    private function planIndexing(?\Illuminate\Http\UploadedFile $plan, array $data): ?object
    {
        if (! $plan || ! Docs::installed() || ! $data['file_number']) return null;

        return $this->docs->indexingFor($data['file_indexing_id'], $data['file_number']);
    }

    /** A plan for a file with no index record: into the file's EDMS folder (Cadastral Registry), path kept on the entry. */
    private function storeLoosePlan(\Illuminate\Http\UploadedFile $up, Check $check): void
    {
        $ext = Docs::ALLOWED[(string) $up->getMimeType()] ?? 'pdf';
        if ($check->file_number) {
            $paths = app(\App\Services\Edms\EdmsDocumentPathResolver::class);
            $folder = app(\App\Services\EdmsScanUploadFolderService::class)->folderName($check->file_number);
            $dir = $paths->scanUploadFolder($paths->registryName('Cadastral Registry'), $folder, Docs::PAPER_SIZE, null);
        } else {
            // Out of Design with no file number: no file folder to file it in, so it stays with the entry.
            $dir = 'cadastral/first_charting_check/out_of_design';
        }
        $slug = $check->file_number ? \Illuminate\Support\Str::slug($check->file_number) : 'entry-' . $check->id;
        $path = $up->storeAs($dir, 'cad-1cc-' . $slug . '_' . now()->timestamp . '_' . \Illuminate\Support\Str::random(6) . '.' . $ext, 'public');
        if (! $path) throw new \RuntimeException('The plan could not be written to the EDMS folder.');
        $this->loose[] = $path;
        $check->forceFill(['plan_path' => $path, 'plan_name' => mb_substr((string) $up->getClientOriginalName(), 0, 255), 'plan_mime' => $up->getMimeType()])->save();
    }

    /**
     * Each entry's current plan as {url, original_name, mime, shared, from}: its own (the EDMS scan, or the plan kept
     * on the entry when the file is not indexed), else the plan of its TP No. / UTM sheet (user, 2026-12-01: "all the
     * plans are the same per TP number ... the one I selected before should backfill instead of uploading again").
     */
    private function plansFor($rows): \Illuminate\Support\Collection
    {
        $own = $this->ownPlans($rows);
        $shared = [];
        $out = collect();
        foreach ($rows as $r) {
            if ($p = $own->get($r->id)) { $out[$r->id] = $p; continue; }
            $key = $this->planKey($r->check_type, (Check::TYPES[$r->check_type]['sheet'] ?? false) ? $r->utm_sheet : $r->tp_no);
            if ($key === '') continue;
            $shared[$r->check_type . '|' . $key] ??= $this->sharedPlan($r->check_type, $key);
            if ($p = $shared[$r->check_type . '|' . $key]) $out[$r->id] = $p;
        }

        return $out;
    }

    /** The entries' own plans (no sharing), keyed by entry id. */
    private function ownPlans($rows): \Illuminate\Support\Collection
    {
        $scans = Docs::installed()
            ? $this->docs->for(Docs::OWNER_FIRST_CHARTING_CHECK, collect($rows)->pluck('id')->all(), Docs::KIND_CHARTING_CHECK_PLAN)
                ->where('is_superseded', 0)->groupBy('owner_id')->map->first()
            : collect();
        $out = collect();
        foreach ($rows as $r) {
            if ($r->plan_path) {
                $out[$r->id] = (object) ['url' => route('cadastral-dept.first-charting-check.plan', $r->id), 'original_name' => $r->plan_name,
                    'mime' => $r->plan_mime, 'at' => (string) $r->updated_at, 'shared' => false, 'from' => $r->fileLabel(), 'path' => $r->plan_path];
            } elseif ($d = $scans->get($r->id)) {
                $out[$r->id] = (object) ['url' => $d->url, 'original_name' => $d->original_name, 'mime' => $d->mime, 'at' => (string) $d->created_at,
                    'shared' => false, 'from' => $r->fileLabel(), 'path' => $d->document_path];
            }
        }

        return $out;
    }

    /** A TP No. / sheet compared without case or spaces. */
    private function planKey(string $type, ?string $value): string
    {
        return mb_strtoupper(str_replace(' ', '', trim((string) $value)));
    }

    /** The latest plan uploaded with any entry on this TP No. (Direct Allocation) or UTM sheet (Conversion), or null. */
    private function sharedPlan(string $type, string $key, ?int $exceptId = null): ?object
    {
        if ($key === '' || ! isset(Check::TYPES[$type]) || ! Schema::connection('sqlsrv')->hasTable('cadastral_first_charting_checks')) return null;
        $col = Check::TYPES[$type]['sheet'] ? 'utm_sheet' : 'tp_no';
        $rows = Check::query()->where('check_type', $type)->whereRaw("UPPER(REPLACE($col, ' ', '')) = ?", [$key])
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->get();
        $plan = $this->ownPlans($rows)->sortByDesc('at')->first();
        if ($plan) $plan->shared = true;

        return $plan;
    }

    /**
     * The plan to file with this save: the one uploaded, else (an entry with no plan of its own) the plan already on its
     * TP No. / UTM sheet, as a file to copy into this file's EDMS folder (user, 2026-12-01: the plan is the same per TP
     * No.; a copy in each file's folder so Scan Upload and Page Typing show it there too).
     *
     * @return array{0: ?\Illuminate\Http\UploadedFile, 1: ?object} the file, and the shared plan it was copied from
     */
    private function planToFile(Request $request, array $data, ?Check $check = null): array
    {
        if ($request->hasFile('plan')) return [$request->file('plan'), null];
        if ($check && $this->ownPlans([$check])->isNotEmpty()) return [null, null];
        $type = $data['check_type'];
        $p = $this->sharedPlan($type, $this->planKey($type, Check::TYPES[$type]['sheet'] ? $data['utm_sheet'] : $data['tp_no']), $check?->id);
        $abs = $p && $p->path ? \Illuminate\Support\Facades\Storage::disk('public')->path($p->path) : null;
        if (! $abs || ! is_file($abs)) return [null, null];

        return [new \Illuminate\Http\UploadedFile($abs, $p->original_name ?: basename($abs), $p->mime ?: null, null, true), $p];
    }

    /** The end of the saved message: the upload, or the TP No.'s / sheet's plan copied in. */
    private function planNote(Request $request, ?object $shared, Check $check, string $uploaded): string
    {
        if ($request->hasFile('plan')) return $uploaded;
        if (! $shared) return '.';
        $sheet = Check::TYPES[$check->check_type]['sheet'];

        return ', with the plan already on ' . ($sheet ? 'sheet ' . $check->utm_sheet : 'TP No. ' . $check->tp_no) . " (from {$shared->from}), filed into this file's folder too.";
    }
    /** The card asks for it when a TP No. / sheet is picked. READ ONLY. */
    public function sharedPlanJson(Request $request)
    {
        $this->gate($request);
        $type = $this->type($request->query('type'));
        $p = $this->sharedPlan($type, $this->planKey($type, $request->query('key')), $request->integer('except') ?: null);

        return response()->json(['plan' => $p ? ['url' => $p->url, 'name' => $p->original_name, 'mime' => $p->mime, 'from' => $p->from] : null]);
    }

    /** The plan of an entry whose file had no index record (plan_path). */
    public function plan(Request $request, Check $check)
    {
        $this->gate($request);
        abort_unless($check->plan_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($check->plan_path), 404, 'No plan on this entry.');

        return \Illuminate\Support\Facades\Storage::disk('public')->response($check->plan_path, $check->plan_name ?: basename($check->plan_path));
    }

    /** Plan files written outside CadastralDocuments in this request, removed if the save fails. */
    private array $loose = [];

    /** Saves the entry and its plan together; a failed save removes the plan file written. */
    private function withPlan(?\Illuminate\Http\UploadedFile $plan, ?object $indexing, \Closure $save): Check
    {
        try {
            return DB::connection('sqlsrv')->transaction(function () use ($plan, $indexing, $save) {
                $check = $save();
                if ($plan && $indexing) {
                    $this->docs->file($plan, $indexing, Docs::OWNER_FIRST_CHARTING_CHECK, (int) $check->id,
                        Docs::KIND_CHARTING_CHECK_PLAN, '1st Charting Check (' . $check->typeLabel() . ')');
                    if ($check->plan_path) $check->forceFill(['plan_path' => null, 'plan_name' => null, 'plan_mime' => null])->save();
                } elseif ($plan) {
                    $this->storeLoosePlan($plan, $check);
                }

                return $check;
            });
        } catch (\Throwable $e) {
            $this->docs->discardWritten();
            foreach ($this->loose as $f) \Illuminate\Support\Facades\Storage::disk('public')->delete($f);
            throw $e;
        }
    }

    public function destroy(Request $request, Check $check, AuditService $audit)
    {
        $this->gate($request);

        $check->delete();
        $audit->logAction('Cadastral 1st Charting Check Deleted', 'CadastralFirstChartingCheck', $check->id, $check->toArray(), null,
            "1st Charting Check ({$check->typeLabel()}) for {$check->fileLabel()} deleted");

        return redirect()->route('cadastral-dept.first-charting-check.index', ['type' => $check->check_type])
            ->with('success', "Deleted the 1st Charting Check for {$check->fileLabel()}.");
    }

    private function gate(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && ($user->canDo(self::MODULE, 'view') || DeskAccess::isCentralAdmin($user)), 403,
            'The 1st Charting Check needs the module ' . self::MODULE . ' (User Management › roles).');
    }

    private function type(?string $type): string
    {
        return isset(Check::TYPES[$type]) ? $type : 'direct';
    }

    private function validated(Request $request, ?string $type = null): array
    {
        $type = $type ?? $this->type($request->input('check_type'));
        $sheet = Check::TYPES[$type]['sheet'];
        $clean = fn ($v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v))) === '' ? null : $v;

        // A pick of "Other" posts the typed value in *_other.
        $tp = $request->input('tp_no') === '__other' ? $request->input('tp_no_other') : $request->input('tp_no');
        $sheetNo = $request->input('utm_sheet') === '__other' ? $request->input('utm_sheet_other') : $request->input('utm_sheet');
        $layout = $request->input('layout_name') === '__other' ? $request->input('layout_name_other') : $request->input('layout_name');
        $landUse = $request->input('land_use') === '__other' ? $request->input('land_use_other') : $request->input('land_use');
        $request->merge([
            'tp_no_value' => $clean($tp), 'utm_sheet_value' => $clean($sheetNo), 'layout_name_value' => $clean($layout),
            'land_use_value' => $clean($landUse),
        ]);
        // Composite Plan (Direct Allocation): NEW CHECKING or CAPTURE EXISTING; a new checking says On / Out of Design.
        $modes = Check::TYPES[$type]['modes'] ?? false;
        // Out of Design = not on the sheet (user, 2026-12-01): "the validations shld be dropped & the user can save
        // the form without all those details". Every field is optional then.
        $out = $modes && $request->input('entry_mode') === 'new' && $request->input('design_status') === 'out';
        $need = fn (bool $required) => $required && ! $out ? 'required' : 'nullable';

        $request->validate([
            'file_number' => [$need(true), 'string', 'max:100'],
            'tp_no_value' => [$need(! $sheet), 'string', 'max:120'],
            'utm_sheet_value' => [$need($sheet), 'string', 'max:255'],
            'layout_name_value' => [$need(true), 'string', 'max:255'],
            // Plot No. as seen on the Layout: typed, required; the Plot No. backfilled from the records: kept as it comes,
            // may be blank (user, 2026-12-01; a Block No. briefly added was a dictation slip and went the same day).
            'layout_plot_no' => [$need(true), 'string', 'max:100'],
            'plot_no' => ['nullable', 'string', 'max:100'],
            'land_use_value' => ['nullable', 'string', 'max:100'],
            'entry_mode' => [$modes ? 'required' : 'nullable', 'in:new,existing'],
            'design_status' => [$modes && $request->input('entry_mode') === 'new' ? 'required' : 'nullable', 'in:on,out'],
            'file_title' => ['nullable', 'string', 'max:500'],
            'plan' => array_merge(['nullable'], Docs::fileRule()),
        ], Docs::messages('plan'), [
            'tp_no_value' => 'TP No.', 'utm_sheet_value' => 'UTM / Topo Sheet', 'layout_name_value' => 'Layout Name', 'plot_no' => 'Plot No. (backfilled)',
            'layout_plot_no' => 'Plot No. (as seen on the Layout)',
            'land_use_value' => 'Land Use', 'entry_mode' => 'New Checking / Capture Existing', 'design_status' => 'On the Design / Out of Design',
        ]);

        // No check on the file number beyond its being chosen (user, 2026-12-01): any prefix, indexed or not.
        // An Out of Design entry may have none.
        $number = $clean($request->input('file_number'));

        return [
            'check_type' => $type,
            'tp_no' => $sheet ? null : $request->input('tp_no_value'),
            'utm_sheet' => $sheet ? $request->input('utm_sheet_value') : null,
            'layout_name' => $request->input('layout_name_value'),
            'file_number' => $number,
            'file_indexing_id' => $number ? ($request->integer('file_indexing_id') ?: null) : null,
            // Land use is a code-like label; the plot number and file title keep the records' spelling.
            'land_use' => ($v = $request->input('land_use_value')) ? mb_strtoupper($v) : null,
            'entry_mode' => $modes ? $request->input('entry_mode') : null,
            'design_status' => $modes && $request->input('entry_mode') === 'new' ? $request->input('design_status') : null,
            'plot_no' => $clean($request->input('plot_no')),
            'layout_plot_no' => $clean($request->input('layout_plot_no')),
            'file_title' => $clean($request->input('file_title')),
        ];
    }

    private function existing(?string $number, ?int $exceptId = null): ?Check
    {
        $key = mb_strtoupper(str_replace(' ', '', trim((string) $number)));
        if ($key === '' || !Schema::connection('sqlsrv')->hasTable('cadastral_first_charting_checks')) {
            return null;
        }

        return Check::query()->whereRaw("UPPER(REPLACE(file_number, ' ', '')) = ?", [$key])
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->first();
    }

    private function duplicateMessage(Check $c): string
    {
        return "{$c->file_number} already has a 1st Charting Check ({$c->typeLabel()}, entered "
            . optional($c->created_at)->format('d/m/Y') . '). A file is entered once.';
    }
}
