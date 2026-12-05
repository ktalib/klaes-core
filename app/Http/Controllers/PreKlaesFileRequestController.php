<?php

namespace App\Http\Controllers;

use App\Models\PreKlaesFileRequest;
use App\Services\FileTracking\PreKlaesTrackerLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pre-KLAES File Requests (user, 2026-12-03): capture the paper file requests made before
 * KLAES into their own table: one form for every paper sheet (user: "make it one, no difference").
 * File Tracking › File Tracker; its own module "Pre-KLAES File Requests" (user_roles, 2026-12-03): view from
 * assign_role, create/edit/delete through module_permissions (config/module_permissions.php maps pre-klaes-file-requests.*).
 */
class PreKlaesFileRequestController extends Controller
{
    public const MODULE = 'Pre-KLAES File Requests';

    public function __construct()
    {
        // Every page and call needs the module (the route middleware checks the actions as well).
        $this->middleware(function ($request, $next) {
            $u = $request->user();
            abort_unless($u && $u->canDo(self::MODULE, 'view'), 403,
                'Pre-KLAES File Requests is not assigned to your account. Ask an administrator for the "Pre-KLAES File Requests" module.');

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $q = PreKlaesFileRequest::query();

        if ($s = trim((string) $request->get('search', ''))) {
            $like = '%' . str_replace(['%', '_'], ['[%]', '[_]'], $s) . '%';
            $q->where(function ($w) use ($like) {
                foreach (['reference', 'file_number', 'other_file_numbers', 'file_title', 'requested_by', 'receiving_officer',
                          'request_purpose_name', 'request_purpose_other', 'destination_department', 'requester_department'] as $c) {
                    $w->orWhere($c, 'like', $like);                 // SQL Server collation: case-insensitive
                }
            });
        }
        if ($p = $request->get('priority')) {
            $q->where('priority', $p);
        }
        if ($d = $request->get('department')) {
            $q->where('destination_department', $d);
        }
        if ($from = $request->get('date_from')) {
            $q->whereDate('request_date', '>=', $from);
        }
        if ($to = $request->get('date_to')) {
            $q->whereDate('request_date', '<=', $to);
        }

        $sort = in_array($request->get('sort'), ['request_date', 'reference', 'file_number', 'created_at'], true) ? $request->get('sort') : 'created_at';
        $dir = $request->get('dir') === 'asc' ? 'asc' : 'desc';
        $records = $q->orderBy($sort, $dir)->orderBy('id', $dir)->paginate(20)->withQueryString();

        $stats = [
            'total' => PreKlaesFileRequest::count(),
            'this_month' => PreKlaesFileRequest::where('created_at', '>=', now()->startOfMonth())->count(),
            'high' => PreKlaesFileRequest::where('priority', 'HIGH')->count(),
            'not_in_klaes' => PreKlaesFileRequest::where('file_in_klaes', false)->count(),
        ];

        return view('pre_klaes_file_requests.index', array_merge(self::lookups(), [
            'records' => $records,
            'stats' => $stats,
            'filters' => $request->only(['search', 'priority', 'department', 'date_from', 'date_to', 'sort', 'dir']),
            'PageTitle' => 'Pre-KLAES File Requests',
            'PageDescription' => 'File requests made on paper before KLAES, captured as records.',
        ]));
    }

    public function show(PreKlaesFileRequest $preKlaesFileRequest): JsonResponse
    {
        $r = $preKlaesFileRequest;

        return response()->json(['success' => true, 'data' => array_merge($r->toArray(), [
            'purpose_label' => $r->purpose_label,
            'request_date' => optional($r->request_date)->format('Y-m-d'),
            'requester_signed_date' => optional($r->requester_signed_date)->format('Y-m-d'),
            'requester_director_signed_date' => optional($r->requester_director_signed_date)->format('Y-m-d'),
            'director_land_signed_date' => optional($r->director_land_signed_date)->format('Y-m-d'),
            'created_by_name' => self::userName($r->created_by),
            'updated_by_name' => self::userName($r->updated_by),
            'tracking_id' => $r->file_tracker_id ? DB::connection('sqlsrv')->table('file_tracker')->where('id', $r->file_tracker_id)->value('tracking_id') : null,
        ])]);
    }

    /** The picked file's File Tracker history for the capture card: status banner + every log, oldest first. */
    public function history(Request $request, PreKlaesTrackerLog $log): JsonResponse
    {
        $no = trim((string) $request->query('file_number', ''));
        abort_if($no === '', 422, 'Choose a file number.');

        return response()->json(['success' => true, 'data' => $log->historyFor($no, (int) $request->query('record') ?: null)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['created_by'] = Auth::id();

        // The record and its File Tracker log entry are saved together, or not at all.
        $row = DB::connection('sqlsrv')->transaction(function () use ($data) {
            $data['reference'] = PreKlaesFileRequest::nextReference();
            $row = PreKlaesFileRequest::create($data);
            app(PreKlaesTrackerLog::class)->attach($row);

            return $row;
        });
        $tid = DB::connection('sqlsrv')->table('file_tracker')->where('id', $row->file_tracker_id)->value('tracking_id');

        return response()->json(['success' => true, 'message' => "{$row->reference} saved and logged on File Tracker {$tid}.", 'id' => $row->id, 'tracking_id' => $tid]);
    }

    public function update(Request $request, PreKlaesFileRequest $preKlaesFileRequest): JsonResponse
    {
        $data = $this->validated($request);
        $data['updated_by'] = Auth::id();
        DB::connection('sqlsrv')->transaction(function () use ($preKlaesFileRequest, $data) {
            $preKlaesFileRequest->update($data);
            app(PreKlaesTrackerLog::class)->attach($preKlaesFileRequest->refresh());   // moves / refreshes its log entry
        });

        return response()->json(['success' => true, 'message' => "{$preKlaesFileRequest->reference} updated (File Tracker log updated)."]);
    }

    public function destroy(PreKlaesFileRequest $preKlaesFileRequest): JsonResponse
    {
        DB::connection('sqlsrv')->transaction(function () use ($preKlaesFileRequest) {
            app(PreKlaesTrackerLog::class)->detach($preKlaesFileRequest);   // its log entry leaves File Tracker
            $preKlaesFileRequest->deleted_by = Auth::id();
            $preKlaesFileRequest->save();
            $preKlaesFileRequest->delete();                                 // soft delete: the row stays
        });

        return response()->json(['success' => true, 'message' => "{$preKlaesFileRequest->reference} deleted."]);
    }

    /** Validates, then normalises per field; the file title comes from KLAES whenever KLAES knows the file. */
    private function validated(Request $request): array
    {
        $lk = self::lookups();
        $v = $request->validate([
            'request_date' => ['required', 'date', 'before_or_equal:today'],
            'file_number' => ['required', 'string', 'max:100'],
            'file_title' => ['nullable', 'string', 'max:255'],
            'other_file_numbers' => ['nullable', 'array', 'max:20'],
            'other_file_numbers.*' => ['string', 'max:100'],
            'request_purpose_id' => ['nullable', 'required_without:request_purpose_other', 'integer', Rule::in($lk['purposes']->pluck('id')->all())],
            'request_purpose_other' => ['nullable', 'required_without:request_purpose_id', 'string', 'max:255'],
            'request_timeline' => ['nullable', 'string', 'max:100'],
            'priority' => ['nullable', Rule::in(array_keys(PreKlaesFileRequest::PRIORITIES))],
            'origin_registry_id' => ['nullable', 'integer', Rule::in($lk['registries']->pluck('id')->all())],
            'requested_by' => ['required', 'string', 'max:200'],
            'requester_rank' => ['nullable', 'string', 'max:120'],
            'requester_rank_other' => ['nullable', 'required_if:requester_rank,Other', 'string', 'max:120'],
            'requester_department' => ['nullable', 'string', 'max:150'],
            'requester_department_other' => ['nullable', 'required_if:requester_department,Other', 'string', 'max:150'],
            'destination_department' => ['nullable', 'string', 'max:150'],
            'receiving_office_id' => ['nullable', 'integer', Rule::in($lk['offices']->pluck('id')->all())],
            'receiving_officer' => ['nullable', 'string', 'max:200'],
            'receiving_officer_rank' => ['nullable', 'string', 'max:120'],
            'receiving_officer_rank_other' => ['nullable', 'required_if:receiving_officer_rank,Other', 'string', 'max:120'],
            'requester_signed' => ['nullable', 'boolean'],
            'requester_signed_date' => ['nullable', 'date', 'before_or_equal:today'],
            'requester_director_signed' => ['nullable', 'boolean'],
            'requester_director_signed_date' => ['nullable', 'date', 'before_or_equal:today'],
            'director_land_signed' => ['nullable', 'boolean'],
            'director_land_signed_date' => ['nullable', 'date', 'before_or_equal:today'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], [
            'request_purpose_id.required_without' => 'Choose the File Request Purpose, or Other and type it.',
            'request_purpose_other.required_without' => 'Choose the File Request Purpose, or Other and type it.',
            '*.required_if' => 'Type the value for Other.',
        ]);

        $sq = fn ($x) => ($x = trim((string) preg_replace('/\s+/u', ' ', (string) $x))) === '' ? null : $x;
        $up = fn ($x) => ($x = $sq($x)) === null ? null : mb_strtoupper($x);        // names and titles as KLAES keeps them
        $ranks = $lk['ranks'];
        $rank = function ($val, $other) use ($sq, $ranks) {
            if ($val === 'Other') {
                $o = $sq($other);                                                       // a listed rank typed under Other is the listed one
                $hit = $o ? $ranks->first(fn ($r) => mb_strtolower($r) === mb_strtolower($o)) : null;
                return $hit ?: $o;
            }
            return $sq($val);
        };

        // The file: KLAES's own title when KLAES has the file (the field is locked on the form too).
        $fileNumber = $sq($v['file_number']);
        $known = self::fileTitle($fileNumber);
        // Other file numbers (the "+" beside File Number): each once, never the main number again.
        $others = [];
        foreach ((array) ($v['other_file_numbers'] ?? []) as $o) {
            $o = $sq($o);
            if ($o && strcasecmp($o, (string) $fileNumber) !== 0 && !in_array(mb_strtoupper($o), array_map('mb_strtoupper', $others), true)) {
                $others[] = $o;
            }
        }

        $purpose = !empty($v['request_purpose_id']) ? $lk['purposes']->firstWhere('id', (int) $v['request_purpose_id']) : null;
        $purposeOther = $purpose ? null : $up($v['request_purpose_other'] ?? null);
        if (!$purpose && $purposeOther) {                                              // typed value that is on the list = the listed one
            $purpose = $lk['purposes']->first(fn ($p) => mb_strtoupper($p->name) === $purposeOther);
            if ($purpose) {
                $purposeOther = null;
            }
        }
        $registry = !empty($v['origin_registry_id']) ? $lk['registries']->firstWhere('id', (int) $v['origin_registry_id']) : null;
        $office = !empty($v['receiving_office_id']) ? $lk['offices']->firstWhere('id', (int) $v['receiving_office_id']) : null;
        $dept = ($v['requester_department'] ?? null) === 'Other' ? $sq($v['requester_department_other'] ?? null) : $sq($v['requester_department'] ?? null);
        $destDept = $sq($v['destination_department'] ?? null) ?? ($office->department ?? null);

        return [
            'request_date' => $v['request_date'],
            'file_number' => $fileNumber,
            'file_title' => $known['title'] ?? $up($v['file_title'] ?? null),
            'file_in_klaes' => (bool) $known,
            'other_file_numbers' => $others ?: null,                                    // from the global selector; exact format
            'request_purpose_id' => $purpose->id ?? null,
            'request_purpose_name' => $purpose->name ?? null,
            'request_purpose_other' => $purposeOther,
            'request_timeline' => $sq($v['request_timeline'] ?? null),
            'priority' => $v['priority'] ?? null,
            'origin_registry_id' => $registry->id ?? null,
            'origin_registry_name' => $registry->name ?? null,
            'requested_by' => $up($v['requested_by']),
            'requester_rank' => $rank($v['requester_rank'] ?? null, $v['requester_rank_other'] ?? null),
            'requester_department' => $dept,
            'destination_department' => $destDept,
            'receiving_office_id' => $office->id ?? null,
            'receiving_office_name' => $office->name ?? null,
            'receiving_officer' => $up($v['receiving_officer'] ?? null),
            'receiving_officer_rank' => $rank($v['receiving_officer_rank'] ?? null, $v['receiving_officer_rank_other'] ?? null),
            'requester_signed' => (bool) ($v['requester_signed'] ?? false),
            'requester_signed_date' => !empty($v['requester_signed']) ? ($v['requester_signed_date'] ?? null) : null,
            'requester_director_signed' => (bool) ($v['requester_director_signed'] ?? false),
            'requester_director_signed_date' => !empty($v['requester_director_signed']) ? ($v['requester_director_signed_date'] ?? null) : null,
            'director_land_signed' => (bool) ($v['director_land_signed'] ?? false),
            'director_land_signed_date' => !empty($v['director_land_signed']) ? ($v['director_land_signed_date'] ?? null) : null,
            'remarks' => isset($v['remarks']) ? (trim((string) $v['remarks']) ?: null) : null,
        ];
    }

    /** What KLAES holds for a file number (the global selector's own lookup), or null. */
    public static function fileTitle(?string $fileNumber): ?array
    {
        if (!$fileNumber) {
            return null;
        }
        try {
            $res = app(FileNumberApiController::class)->lookup(Request::create('/api/file-numbers/lookup', 'GET', ['file_number' => $fileNumber]));
            $j = $res->getData(true);
        } catch (\Throwable $e) {
            return null;
        }
        if (empty($j['success']) || empty($j['data'])) {
            return null;
        }
        $title = trim((string) ($j['data']['file_name'] ?? $j['data']['file_title'] ?? ''));

        return ['title' => $title !== '' ? $title : null];
    }

    /** The form's lists, all from existing lookup tables. */
    public static function lookups(): array
    {
        $db = DB::connection('sqlsrv');

        return [
            'purposes' => $db->table('request_purposes')->where('is_active', 1)->orderBy('name')->get(['id', 'name']),
            'registries' => $db->table('physical_registries')->where('is_active', 1)->orderBy('name')->get(['id', 'name']),
            'departments' => $db->table('offices')->where('is_external', 0)->where('is_active', 1)->whereNotNull('department')
                ->distinct()->orderBy('department')->pluck('department'),
            'offices' => $db->table('offices')->where('is_external', 0)->where('is_active', 1)->orderBy('office_name')->get(['id', 'office_name as name', 'department']),
            'ranks' => $db->table('officer_ranks')->where('is_active', 1)->where('name', '<>', 'ALL')
                ->orderByDesc('sort_order')->pluck('name'),
            'priorities' => PreKlaesFileRequest::PRIORITIES,
        ];
    }

    private static function userName(?int $id): ?string
    {
        if (!$id) {
            return null;
        }
        $u = DB::connection('sqlsrv')->table('users')->where('id', $id)->first(['first_name', 'last_name']);

        return $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: null) : null;
    }
}
