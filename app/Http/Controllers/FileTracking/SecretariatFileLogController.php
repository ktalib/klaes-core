<?php

namespace App\Http\Controllers\FileTracking;

use App\Http\Controllers\Controller;
use App\Services\FileTracking\FileProfileService;
use App\Services\FileTracking\FileQrResolver;
use App\Services\FileTracking\RelatedFileMovement;
use App\Services\FileTracking\SecretariatFileLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * File Movement (Department) — standalone in/out file register for the
 * HC, PS and Directors' offices. Thin: the work is in SecretariatFileLogService
 * (writes) and FileQrResolver (scan lookup, read-only).
 */
class SecretariatFileLogController extends Controller
{
    public const MODULE = 'File Movement (Department)';

    public function __construct(private SecretariatFileLogService $log, private FileQrResolver $resolver)
    {
        // The route middleware only enforces delete for now, so gate view here.
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            abort_unless($user && ($user->isSuperAdmin() || $user->canDo(self::MODULE, 'view')), 403, 'You do not have access to File Movement (Department).');

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $user = $request->user();

        return view('secretariat_file_log.index', [
            'offices'         => $this->log->offices(),
            // Same lists the main Log a File page offers when sending a file on.
            'requestPurposes' => \App\Models\RequestPurpose::active()->orderBy('name')->get(['id', 'name']),
            'officers'        => $this->log->receivingOfficers(),
            'externalSenders' => $this->log->externalSenders(),
            // Units inside a department for "Send to" (optional; CR 30102026 item 34).
            'units'           => \App\Services\FileTracking\FileMovementUnits::active(),
            'officerRanks'    => $this->log->officerRanks(),
            'lgas'            => $this->log->lgas(),
            // Only a super admin may choose an office; everyone else is fixed to the
            // office their Rank/Department maps to (config/file_movement.php).
            'canChooseOffice' => $user->isSuperAdmin(),
            'canDeleteLogs'   => $user->isSuperAdmin(),
            'canEditLogs'     => $this->canEditLogs($user),
            'myOffice'        => $this->log->officeFor($user),
            'PageTitle'       => 'File Movement (Department)',
            'PageDescription' => 'Receive and send files between offices — scan any KLAES QR or log manually.',
        ]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $request->validate(['q' => 'required|string|max:4000']);

        $result = $this->resolver->resolve($request->input('q'));

        // Attach the live tracker state so the card can say where the file is now.
        foreach ($result['matches'] as &$match) {
            $match['tracker'] = null;
            if (!$match['file_number']) {
                continue;
            }
            $tracker = \App\Models\FileTracker::whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [strtoupper($match['file_number'])])
                ->whereRaw("UPPER(ISNULL(status,'')) NOT IN ('CANCELLED')")
                ->orderByDesc('id')
                ->first(['id', 'tracking_id', 'current_office_code', 'current_office_name', 'movement_log', 'file_title']);
            if ($tracker) {
                $log = $tracker->movement_log ?: [];
                $last = $log ? end($log) : null;
                $match['tracker'] = [
                    'id'          => $tracker->id,
                    'tracking_id' => $tracker->tracking_id,
                    'office_code' => $tracker->current_office_code,
                    'office_name' => $tracker->current_office_name,
                    'status'      => $last['status'] ?? null,
                ];
                $match['file_title'] = $match['file_title'] ?: $tracker->file_title;
            }
        }
        unset($match);

        return response()->json(['success' => true] + $result);
    }

    public function profile(Request $request, FileProfileService $profiles): JsonResponse
    {
        $request->validate([
            'file_number' => 'nullable|string|max:255',
            'tracker_id'  => 'nullable|integer',
        ]);

        if (!$request->filled('file_number') && !$request->filled('tracker_id')) {
            return response()->json(['success' => false, 'message' => 'A file number or tracker is required.'], 422);
        }

        return response()->json(['success' => true] + $profiles->build($request->input('file_number'), $request->integer('tracker_id') ?: null));
    }

    /** Admin only: delete one log entry from a tracker (audited). */
    public function deleteLog(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only an administrator can delete logs.');

        $data = $request->validate([
            'tracker_id' => 'required|integer',
            'index'      => 'required|integer|min:0',
            'key'        => 'required|string|size:32',
            'reason'     => 'required|string|max:500',
        ]);

        try {
            $tracker = $this->log->deleteLogEntry((int) $data['tracker_id'], (int) $data['index'], $data['key'], $data['reason'], $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Log deleted. The file is now at ' . ($tracker->current_office_name ?: 'its previous office') . '.',
        ]);
    }

    /**
     * Edit one log entry. An admin may edit any log; a user with the module's
     * edit action only logs at their own office. The original is kept in the
     * hidden file_movement_log_edits history.
     */
    public function editLog(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canEditLogs($user), 403, 'You do not have permission to edit logs.');

        $data = $request->validate([
            'tracker_id'              => 'required|integer',
            'index'                   => 'required|integer|min:0',
            'key'                     => 'required|string|size:32',
            'reason'                  => 'required|string|max:500',
            'office_code'             => 'nullable|string|max:50',
            'log_in_date'             => 'prohibited',
            'log_in_time'             => 'prohibited',
            'log_out_date'            => 'nullable|date_format:Y-m-d',
            'log_out_time'            => 'nullable|date_format:H:i',
            'receiving_officer_id'    => 'nullable|integer',
            'receiving_officer_other' => 'nullable|string|max:255',
            'request_purpose_id'      => 'nullable|integer|exists:sqlsrv.request_purposes,id',
            'request_purpose_other'   => 'nullable|string|max:255',
            'notes'                   => 'nullable|string|max:1000',
            'completion_notes'        => 'nullable|string|max:1000',
        ]);

        $onlyOffice = null;
        if (!$user->isSuperAdmin()) {
            $office = $this->log->officeFor($user);
            abort_unless($office, 403, 'No office is assigned to your account. Ask the administrator to set your Department and Rank.');
            $onlyOffice = $office['code'];
        }

        // Notes are always sent by the form, so an emptied box clears them.
        $changes = array_intersect_key($data, array_flip([
            'office_code', 'log_out_date', 'log_out_time',
            'receiving_officer_id', 'receiving_officer_other', 'request_purpose_id', 'request_purpose_other',
        ]));
        foreach (['notes', 'completion_notes'] as $field) {
            if ($request->exists($field)) {
                $changes[$field] = $data[$field] ?? null;
            }
        }

        try {
            $this->log->editLogEntry((int) $data['tracker_id'], (int) $data['index'], $data['key'], $changes, $data['reason'], $user,
                $onlyOffice, ['ip' => $request->ip(), 'user_agent' => $request->userAgent()]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('File movement log edit failed', ['error' => $e->getMessage(), 'tracker_id' => $data['tracker_id']]);
            return response()->json(['success' => false, 'message' => 'Could not save the change: ' . $e->getMessage()], 500);
        }

        return response()->json(['success' => true, 'message' => 'Log updated.']);
    }

    /** Correct a "Not a regular File/Mail" entry's Mail/File and mail type. */
    public function editDetails(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canEditLogs($user), 403, 'You do not have permission to edit logs.');

        $data = $request->validate([
            'tracker_id'    => 'required|integer',
            'document_kind' => 'required|in:' . implode(',', array_keys(SecretariatFileLogService::DOCUMENT_KINDS)),
            'mail_type'     => 'nullable|string|max:100',
            'file_title'    => 'required|string|max:255',
            'reference'     => 'nullable|string|max:255',
            'related_file_number' => 'nullable|string|max:255',
            'reason'        => 'required|string|max:500',
        ]);

        $onlyOffice = null;
        if (!$user->isSuperAdmin()) {
            $office = $this->log->officeFor($user);
            abort_unless($office, 403, 'No office is assigned to your account. Ask the administrator to set your Department and Rank.');
            $onlyOffice = $office['code'];
        }

        try {
            $this->log->editDocumentDetails((int) $data['tracker_id'], $data['document_kind'], $data['mail_type'] ?? null, $data['reason'], $user,
                $onlyOffice, ['ip' => $request->ip(), 'user_agent' => $request->userAgent()], [
                    'file_title'          => $data['file_title'],
                    'reference'           => $data['reference'] ?? null,
                    'related_file_number' => $data['related_file_number'] ?? null,
                ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('File movement details edit failed', ['error' => $e->getMessage(), 'tracker_id' => $data['tracker_id']]);
            return response()->json(['success' => false, 'message' => 'Could not save the change: ' . $e->getMessage()], 500);
        }

        return response()->json(['success' => true, 'message' => 'Details updated.']);
    }

    private function canEditLogs($user): bool
    {
        return $user->isSuperAdmin() || $user->canDo(self::MODULE, 'edit');
    }

    /** Admin only: delete a whole tracker and its logs (audited). */
    public function deleteTracker(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only an administrator can delete trackers.');

        $data = $request->validate([
            'tracker_id' => 'required|integer',
            'reason'     => 'required|string|max:500',
        ]);

        try {
            $deleted = $this->log->deleteTracker((int) $data['tracker_id'], $data['reason'], $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tracker for ' . ($deleted['file_number'] ?: ($deleted['file_title'] ?: 'the document')) . ' deleted.',
        ]);
    }

    /** Indexed files for the manual log's file-number dropdown. */
    public function indexed(Request $request): JsonResponse
    {
        $request->validate(['q' => 'nullable|string|max:100']);

        return response()->json(['success' => true, 'files' => $this->log->searchIndexed((string) $request->input('q', ''))]);
    }

    /**
     * The office this request acts for. A super admin's choice is honoured; for
     * anyone else the office sent by the browser is ignored and their own is used,
     * so a user can never receive or send files on another office's behalf.
     */
    private function actingOffice(Request $request): string
    {
        $user = $request->user();

        if ($user->isSuperAdmin() && $request->filled('office')) {
            return (string) $request->input('office');
        }

        $office = $this->log->officeFor($user);
        abort_unless($office, 403, 'No office is assigned to your account. Ask the administrator to set your Department and Rank.');

        return $office['code'];
    }

    public function lists(Request $request): JsonResponse
    {
        $request->validate([
            'office' => 'nullable|string|max:50',
            'days'   => 'nullable|integer|min:1|max:365',
            'from'   => 'nullable|date_format:Y-m-d',
            'to'     => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'q'      => 'nullable|string|max:100',
        ]);

        $office = $this->actingOffice($request);

        try {
            return response()->json(['success' => true] + $this->log->lists(
                $office,
                (int) $request->input('days', 7),
                $request->input('from') ?: null,
                $request->input('to') ?: null,
                $request->input('q') ?: null
            ));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function receive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'office'       => 'nullable|string|max:50',
            'entry_type'   => 'required|in:file,unindexed,non_file',
            'tracker_id'   => 'nullable|integer',
            'file_number'  => 'nullable|string|max:255',
            'related_file_number' => 'nullable|string|max:255',
            // A manual log names who took the file and why, as a send does.
            // A manual log names who took the file and why, as a send does; "Other"
            // sends the typed text instead of an id (checked in the service).
            'receiving_officer_id'    => 'nullable|integer',
            'receiving_officer_other' => 'nullable|string|max:255',
            'request_purpose_id'      => 'nullable|integer|exists:sqlsrv.request_purposes,id',
            'request_purpose_other'   => 'nullable|string|max:255',
            // Timeline (Days), as on Log a File: sets the Expected Return Date.
            'timeline_days'           => 'nullable|integer|min:0|max:365',
            'from_office_other'       => 'nullable|string|max:255',
            'file_title'   => 'nullable|string|max:255',
            'from_office'  => 'nullable|string|max:50',
            'from_department' => 'nullable|string|max:255',
            // Receive card, External (2026-11-26): the External office the file came back from.
            'from_external' => 'nullable|string|max:50',
            'manual_form'  => 'nullable|boolean',
            // "Not a regular File/Mail": Mail or File (required for a new one, checked
            // in the service), and where it came from.
            'document_kind' => 'nullable|in:' . implode(',', array_keys(SecretariatFileLogService::DOCUMENT_KINDS)),
            'mail_type'    => 'nullable|string|max:100',
            'sender_type'  => 'nullable|in:' . implode(',', SecretariatFileLogService::SENDER_TYPES),
            'sender'       => 'nullable|string|max:255',
            'sender_name'  => 'nullable|string|max:255',
            'sender_rank'  => 'nullable|string|max:100',
            'sender_lga'   => 'nullable|string|max:100',
            'reference'    => 'nullable|string|max:255',
            'notes'        => 'nullable|string|max:1000',
            'received_via' => 'nullable|in:scan,manual',
            // Send mode on the manual log: log it here and send it on in one step.
            'send_to_office' => 'nullable|string|max:50',
            // In-Unit: the department whose unit it goes to, with no office.
            'to_department'  => 'nullable|string|max:150',
            'receiving_unit_id'    => 'nullable|integer',
            'receiving_unit_other' => 'nullable|string|max:150',
            // Incoming: the unit it came from inside the sending department (user, 2026-11-02).
            'from_unit_id'         => 'nullable|integer',
            'from_unit_other'      => 'nullable|string|max:150',
            // In-Unit receipt: the unit of my department taking the file.
            'in_unit_receive'      => 'nullable|boolean',
            'received_unit_id'     => 'nullable|integer',
            'received_unit_other'  => 'nullable|string|max:150',
            // Log a file manually: related files ticked to move with it (user, 2026-11-19).
            'related'              => 'nullable|array|max:50',
            'related.*'            => 'string|max:255',
        ]);

        $office = $this->actingOffice($request);
        $sendTo = $data['send_to_office'] ?? null;
        $toDepartment = $data['to_department'] ?? null;
        $sending = $sendTo || $toDepartment;

        // Checked before anything is written; stamped on the receipt below.
        try {
            $fromUnit = $sending ? null : \App\Services\FileTracking\FileMovementUnits::choice(
                isset($data['from_unit_id']) ? (int) $data['from_unit_id'] : null, $data['from_unit_other'] ?? null, $data['from_department'] ?? null);
        } catch (RuntimeException $e) {
            $message = str_replace('the department the file is going to', 'the department it came from', $e->getMessage());

            return response()->json(['success' => false, 'message' => $message], 422);
        }

        // In-Unit receipt: the unit is required, checked before anything is written.
        $receivedUnit = null;
        if (!$sending && !empty($data['in_unit_receive'])) {
            try {
                $receivedUnit = \App\Services\FileTracking\FileMovementUnits::choice(
                    isset($data['received_unit_id']) ? (int) $data['received_unit_id'] : null, $data['received_unit_other'] ?? null,
                    $this->log->office($office)['department']);
                if (!$receivedUnit) {
                    throw new RuntimeException('Select the unit before receiving this file.');
                }
            } catch (RuntimeException $e) {
                $message = str_replace('the department the file is going to', 'your department', $e->getMessage());

                return response()->json(['success' => false, 'message' => $message], 422);
            }
        }

        try {
            if ($sending) {
                // The receipt here is logged by the user; the receiving officer chosen is
                // the one at the office it goes to. Both steps commit together or not at all.
                $user = $request->user();
                $result = \Illuminate\Support\Facades\DB::connection('sqlsrv')->transaction(function () use ($office, $data, $user, $sendTo, $toDepartment) {
                    // The timeline runs from the send, so it is stamped once, on the forward.
                    $receipt = array_merge($data, ['receiving_officer_id' => $user->id, 'receiving_officer_other' => null, 'timeline_days' => null]);
                    $result = $this->log->receive($office, $receipt, $user);
                    $send = [$sendTo,
                        isset($data['request_purpose_id']) ? (int) $data['request_purpose_id'] : null,
                        isset($data['receiving_officer_id']) ? (int) $data['receiving_officer_id'] : null, null, $user,
                        $data['request_purpose_other'] ?? null, $data['receiving_officer_other'] ?? null,
                        isset($data['timeline_days']) ? (int) $data['timeline_days'] : null,
                        isset($data['receiving_unit_id']) ? (int) $data['receiving_unit_id'] : null, $data['receiving_unit_other'] ?? null, $toDepartment];
                    $tracker = $this->log->forward($office, (int) $result['tracker']->id, ...$send);
                    // Related files ticked on the form go in the same movement.
                    $group = !empty($data['related']) ? app(RelatedFileMovement::class)->sendAlong($office, $tracker, $data['related'], $send, $user) : null;

                    return ['tracker' => $tracker, 'action' => 'sent', 'group' => $group];
                });
            } elseif (!empty($data['related'])) {
                // Receiving with related files: all logged in here together, or none.
                $user = $request->user();
                $result = \Illuminate\Support\Facades\DB::connection('sqlsrv')->transaction(function () use ($office, $data, $user, $fromUnit, $receivedUnit) {
                    $result = $this->log->receive($office, $data, $user);
                    if ($fromUnit) $this->log->stampFromUnit($result['tracker'], $fromUnit, $data['from_department'] ?? null);
                    if ($receivedUnit) $this->log->stampReceivedUnit($result['tracker'], $receivedUnit);
                    $result['group'] = app(RelatedFileMovement::class)->receiveAlong($office, $result['tracker']->refresh(), $data['related'], $user);

                    return $result;
                });
            } else {
                $result = $this->log->receive($office, $data, $request->user());
                if ($fromUnit) {
                    $this->log->stampFromUnit($result['tracker'], $fromUnit, $data['from_department'] ?? null);
                }
                if ($receivedUnit) {
                    $this->log->stampReceivedUnit($result['tracker'], $receivedUnit);
                }
            }
        } catch (\App\Services\FileTracking\MissingReceiptDetailsException $e) {
            // The page asks for what is missing and sends the receipt again.
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'needs' => $e->needs], 422);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Secretariat file log receive failed', ['error' => $e->getMessage(), 'data' => $data]);
            return response()->json(['success' => false, 'message' => 'Could not log the file: ' . $e->getMessage()], 500);
        }

        $messages = [
            'created'      => 'File logged in and received.',
            'accepted'     => 'File received.',
            'logged_in'    => 'Movement completed and file received at this office.',
            'already_here' => 'This file is already held at this office.',
            'sent'         => 'Logged and sent to ' . ($this->sentTo($result['tracker']) ?? 'the next office') . '.',
        ];

        return response()->json([
            'success' => true,
            'action'  => $result['action'],
            'message' => ($messages[$result['action']] ?? 'Done.') . ' Tracking ID: ' . $result['tracker']->tracking_id
                . (!empty($result['group']) ? ' With ' . (count($result['group']['files']) - 1) . ' related file(s) in movement ' . $result['group']['group'] . ': ' . implode(', ', array_slice($result['group']['files'], 1)) . '.' : ''),
            'tracker' => $result['tracker']->only(['id', 'tracking_id', 'file_number', 'file_title', 'current_office_name', 'receiving_office_name']),
            // Came with related files in one movement: the ones still waiting here, offered to receive too.
            'group_waiting' => $sending ? [] : app(RelatedFileMovement::class)->waitingWith($result['tracker'], $office),
        ]);
    }

    public function forward(Request $request): JsonResponse
    {
        $data = $request->validate([
            'office'     => 'nullable|string|max:50',
            'tracker_id' => 'required|integer',
            'to_office'            => 'nullable|required_without:to_department|string|max:50',
            // In-Unit: the department whose unit it goes to, with no office or officer.
            'to_department'        => 'nullable|string|max:150',
            'request_purpose_id'      => 'nullable|integer|exists:sqlsrv.request_purposes,id',
            'request_purpose_other'   => 'nullable|string|max:255',
            'receiving_officer_id'    => 'nullable|integer',
            'receiving_officer_other' => 'nullable|string|max:255',
            'notes'                => 'nullable|string|max:1000',
            'receiving_unit_id'    => 'nullable|integer',
            'receiving_unit_other' => 'nullable|string|max:150',
            // Related files ticked to go along (user, 2026-11-19), by file number.
            'related'              => 'nullable|array|max:50',
            'related.*'            => 'string|max:255',
        ]);

        $office = $this->actingOffice($request);
        $group = null;

        try {
            // The same send for the file and each related file: one transaction, so a refusal sends none.
            $send = [$data['to_office'] ?? null,
                isset($data['request_purpose_id']) ? (int) $data['request_purpose_id'] : null,
                isset($data['receiving_officer_id']) ? (int) $data['receiving_officer_id'] : null,
                $data['notes'] ?? null, $request->user(),
                $data['request_purpose_other'] ?? null, $data['receiving_officer_other'] ?? null, null,
                isset($data['receiving_unit_id']) ? (int) $data['receiving_unit_id'] : null, $data['receiving_unit_other'] ?? null,
                $data['to_department'] ?? null];
            $tracker = \Illuminate\Support\Facades\DB::connection('sqlsrv')->transaction(function () use ($office, $data, $send, $request, &$group) {
                $tracker = $this->log->forward($office, (int) $data['tracker_id'], ...$send);
                if (!empty($data['related'])) {
                    $group = app(RelatedFileMovement::class)->sendAlong($office, $tracker, $data['related'], $send, $request->user());
                }

                return $tracker;
            });
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Secretariat file log forward failed', ['error' => $e->getMessage(), 'data' => $data]);
            return response()->json(['success' => false, 'message' => 'Could not send the file: ' . $e->getMessage()], 500);
        }

        $many = $group ? count($group['files']) : 1;

        return response()->json([
            'success' => true,
            'message' => ($many > 1 ? "{$many} files sent together to " : 'File sent to ') . $this->sentTo($tracker)
                . ($tracker->receiving_officer_name ? ' (' . $tracker->receiving_officer_name . ')' : '')
                . $this->unitNote($tracker) . '.' . ($group ? ' Movement ' . $group['group'] . ': ' . implode(', ', $group['files']) . '.' : ''),
            'tracker' => $tracker->only(['id', 'tracking_id', 'file_number', 'file_title', 'receiving_office_name']),
            'group'   => $group,
        ]);
    }

    /** The file's related files, with where each is and whether it can go along from this office. */
    public function related(Request $request): JsonResponse
    {
        $data = $request->validate(['office' => 'nullable|string|max:50', 'file_number' => 'required|string|max:255']);

        return response()->json(['success' => true, 'files' => app(RelatedFileMovement::class)->candidates($data['file_number'], $this->actingOffice($request))]);
    }

    /**
     * Add a related file at the movement (user, 2026-11-20): picked with the global file number selector; a file
     * that is not indexed needs its title. Saved to file_movement_related_files; returns the refreshed list.
     */
    public function addRelated(Request $request): JsonResponse
    {
        $data = $request->validate([
            'office'              => 'nullable|string|max:50',
            'file_number'         => 'required|string|max:150',
            'related_file_number' => 'required|string|max:150',
            'file_title'          => 'nullable|string|max:255',
        ]);
        $office = $this->actingOffice($request);
        $moves = app(RelatedFileMovement::class);
        try {
            $added = $moves->addRelated($data['file_number'], $data['related_file_number'], $data['file_title'] ?? null, $office, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $added['added'] ? $added['file_number'] . ' added as a related file.' : $added['file_number'] . ' is already a related file.',
            'added'   => $added,
            'files'   => $moves->candidates($data['file_number'], $office),
        ]);
    }

    /** The office a file was sent to, or for an In-Unit send its unit and department. */
    private function sentTo($tracker): ?string
    {
        $log = $tracker->movement_log ?: [];
        $last = $log ? end($log) : [];

        return !empty($last['unit_destination'])
            ? $last['receiving_unit_name'] . ', ' . $last['receiving_department']
            : $tracker->receiving_office_name;
    }

    /** ", In-Unit · Recommendation" on the send message, from the entry just added. */
    private function unitNote($tracker): string
    {
        $log = $tracker->movement_log ?: [];
        $last = $log ? end($log) : [];
        if (!empty($last['unit_destination'])) {
            return ''; // sentTo() has named it
        }
        $unit = $last['receiving_unit_name'] ?? null;
        $inUnit = ($last['movement_category'] ?? null) === \App\Services\FileTracking\FileMovementUnits::IN_UNIT;

        return $inUnit ? ', In-Unit' . ($unit ? ' · ' . $unit : '') : ($unit ? ', ' . $unit : '');
    }
}
