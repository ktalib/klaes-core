<?php

namespace App\Services\FileTracking;

use App\Models\FileTracker;
use App\Models\PreKlaesFileRequest;
use App\Services\FileLocationResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pre-KLAES File Requests in File Tracker (user, 2026-12-03).
 *
 * A captured paper request becomes one log entry in the file's tracker row: the newest live file_tracker
 * row for the file number, or a new row (status Completed) when the file has none. The entry is dated
 * from the paper sheet, so the printed File Tracking Sheet (which orders rows by date) shows it in its
 * place in the file's history.
 *
 * The entry is history only. It is flagged `_pre_klaes` and has status `completed`, it never changes the
 * tracker's status or current office, and it is never put last in a row that already has entries (several
 * screens read the last entry as "where the file is now"). The File Tracker page keeps flagged entries out
 * of the live log and prints them as display-only lines, like the re-commissioning lines.
 */
class PreKlaesTrackerLog
{
    public const FLAG = '_pre_klaes';
    public const LABEL = 'Pre-KLAES File Request';
    public const SEED_TAG = 'PRE_KLAES';

    /** Put the record's entry in its file's tracker (or move / refresh it after an edit). */
    public function attach(PreKlaesFileRequest $r): void
    {
        DB::connection('sqlsrv')->transaction(function () use ($r) {
            $current = $r->file_tracker_id ? FileTracker::lockForUpdate()->find($r->file_tracker_id) : null;

            // Same file as before: refresh the entry in place (its date may have moved).
            if ($current && strcasecmp(trim((string) $current->file_number), trim((string) $r->file_number)) === 0 && !$this->isDeleted($current)) {
                $this->writeEntry($current, $r);

                return;
            }

            // New record, or the file number changed: take it out of the old row first.
            if ($current) {
                $this->removeEntry($current, $r);
            }

            $tracker = $this->trackerFor($r->file_number, true);
            $created = false;
            if (!$tracker) {
                $tracker = $this->newTracker($r);
                $created = true;
            }
            $this->writeEntry($tracker, $r);

            $r->forceFill([
                'file_tracker_id' => $tracker->id,
                'tracker_log_id' => $this->logId($r),
                'tracker_created' => $created,
            ])->saveQuietly();
        });
    }

    /** Take the record's entry out of its tracker (on delete). A row made only for it goes too (flagged deleted). */
    public function detach(PreKlaesFileRequest $r): void
    {
        if (!$r->file_tracker_id) {
            return;
        }
        DB::connection('sqlsrv')->transaction(function () use ($r) {
            $t = FileTracker::lockForUpdate()->find($r->file_tracker_id);
            if ($t) {
                $this->removeEntry($t, $r);
            }
        });
    }

    /**
     * The file's tracker history for the capture card: a status banner, then every log entry of every
     * live tracker row of the file, oldest first.
     */
    public function historyFor(string $fileNumber, ?int $ownRecordId = null): array
    {
        $fileNumber = trim($fileNumber);
        $rows = FileTracker::query()
            ->whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [mb_strtoupper($fileNumber)])
            ->where(fn ($w) => $w->whereNull('is_deleted')->orWhere('is_deleted', 0))
            ->orderBy('id')
            ->get(['id', 'tracking_id', 'status', 'movement_log', 'current_office_name', 'date_requested', 'created_at']);

        $entries = [];
        foreach ($rows as $t) {
            foreach ((array) $t->movement_log as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $pre = !empty($e[self::FLAG]);
                $date = $e['log_in_date'] ?? null ?: ($e['log_out_date'] ?? null);
                $time = ($e['log_in_date'] ?? null) ? ($e['log_in_time'] ?? null) : ($e['log_out_time'] ?? null);
                $entries[] = [
                    'tracking_id' => $t->tracking_id,
                    'date' => $date ?: (isset($e['timestamp']) ? substr((string) $e['timestamp'], 0, 10) : null),
                    'time' => $time,
                    'from' => $e['origin_office_name'] ?? null,
                    'to' => $e['receiving_office_name'] ?? ($e['office_name'] ?? null),
                    'officer' => $e['receiving_officer_name'] ?? null,
                    'status' => $e['status_label'] ?? $this->statusLabel($e['status'] ?? null),
                    'notes' => $e['notes'] ?? null,
                    'purpose' => $e['purpose'] ?? ($e['request_purpose_name'] ?? null),
                    'by' => $e['user_name'] ?? null,
                    'pre_klaes' => $pre,
                    'this_record' => $pre && $ownRecordId && (int) ($e['pre_klaes_id'] ?? 0) === $ownRecordId,
                    '_sort' => $this->sortKey($e),
                ];
            }
        }
        usort($entries, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);
        $entries = array_map(function ($x) { unset($x['_sort']); return $x; }, $entries);

        return ['banner' => $this->banner($fileNumber, $rows->last()), 'entries' => $entries, 'trackers' => $rows->count()];
    }

    // ---------------------------------------------------------------------------------------------------

    /** The status banner: where the file is now, as Quick Search sees it. */
    private function banner(string $fileNumber, ?FileTracker $latest): array
    {
        try {
            $res = app(FileLocationResolver::class)->resolve($fileNumber);
        } catch (\Throwable $e) {
            $res = ['status' => null, 'current_location' => null];
        }
        $status = (string) ($res['status'] ?? '');
        $where = $res['current_location'] ?? null;
        $lastDate = $latest ? $this->lastDate($latest) : null;
        $latestStatus = strtoupper(trim((string) ($latest->status ?? '')));

        // Quick Search's own labels and colours (quick_search.blade.php STATUS_META).
        $qs = [
            FileLocationResolver::STATUS_IN_POOL => ['blue', 'In Pool Office'],
            FileLocationResolver::STATUS_IN_POOL_FOUND => ['green', 'In Pool Office — Found'],
            FileLocationResolver::STATUS_IN_POOL_NOT_FOUND => ['red', 'In Pool Office — Not Found'],
            FileLocationResolver::STATUS_IN_ARCHIVE => ['green', 'In Archive'],
            FileLocationResolver::STATUS_IN_ARCHIVE_FOUND => ['green', 'In Archive — Found'],
            FileLocationResolver::STATUS_IN_ARCHIVE_NOT_FOUND => ['red', 'Not Found In Archive'],
            FileLocationResolver::STATUS_PENDING_FILE => ['gray', 'Pending (Not Indexed)'],
            FileLocationResolver::STATUS_BLIND_REQUEST_SENT => ['gray', 'Blind Request Sent'],
            FileLocationResolver::STATUS_NOT_FOUND => ['red', 'File Not Found'],
            FileLocationResolver::STATUS_REFER => ['gray', 'Refer to Original Registry'],
        ];
        [$qsTone, $qsLabel] = $qs[$status] ?? ['gray', $status !== '' ? ucwords(strtolower(str_replace('_', ' ', $status))) : 'Status Unknown'];
        $tid = $latest->tracking_id ?? null;

        if ($status === FileLocationResolver::STATUS_IN_TRANSIT) {
            return ['tone' => 'amber', 'icon' => 'truck', 'label' => 'In Transit', 'detail' => trim(($where ? "At {$where}" : '') . (!empty($res['held_since']) ? ", since {$res['held_since']}" : '')), 'tracking_id' => $tid];
        }
        // Missing (user, 2026-12-03): Quick Search's NWK stamp, whether or not the file was ever tracked.
        if ($status === FileLocationResolver::STATUS_MISSING_FILE) {
            return ['tone' => 'red', 'icon' => 'alert-triangle', 'label' => 'Missing · Not With KLAES (NWK)', 'detail' => $where ? "Expected at {$where}" : 'Marked missing in Quick Search.', 'tracking_id' => $tid];
        }
        if ($latest && $latestStatus === FileTracker::STATUS_COMPLETED) {
            return ['tone' => 'green', 'icon' => 'check-circle', 'label' => 'Completed · Returned to Registry', 'detail' => trim(($where ?: '') . ($lastDate ? " (last movement {$lastDate})" : '')), 'tracking_id' => $tid];
        }
        if ($latest && in_array($latestStatus, [FileTracker::STATUS_CANCELLED, 'CANCELED'], true)) {
            return ['tone' => 'gray', 'icon' => 'x-circle', 'label' => 'Request Cancelled', 'detail' => $where, 'tracking_id' => $tid];
        }
        // Never tracked (user, 2026-12-03): no File Tracker row at all; where Quick Search puts the file.
        if (!$latest) {
            return ['tone' => 'slate', 'icon' => 'file-x', 'label' => 'Not Tracked', 'detail' => 'No File Tracker record for this file yet · ' . $qsLabel . ($where && $where !== $qsLabel ? ": {$where}" : ''), 'tracking_id' => null];
        }

        return ['tone' => $qsTone, 'icon' => 'info', 'label' => $qsLabel, 'detail' => $where, 'tracking_id' => $tid];
    }

    /** The file's newest live tracker row (the "existing file request"). */
    private function trackerFor(string $fileNumber, bool $lock = false): ?FileTracker
    {
        $q = FileTracker::query()
            ->whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [mb_strtoupper(trim($fileNumber))])
            ->where(fn ($w) => $w->whereNull('is_deleted')->orWhere('is_deleted', 0))
            ->orderByDesc('id');

        return ($lock ? $q->lockForUpdate() : $q)->first();
    }

    /** A tracker row for a file that has none: Completed (the paper request is long over), tagged PRE_KLAES. */
    private function newTracker(PreKlaesFileRequest $r): FileTracker
    {
        $u = Auth::user();
        $when = $r->request_date ? Carbon::parse($r->request_date)->startOfDay() : now();
        $t = new FileTracker();
        $t->forceFill([
            'tracking_id' => FileTracker::generateTrackingId(),
            'file_number' => $r->file_number,
            'file_title' => $r->file_title,
            'priority' => $r->priority ?: 'MEDIUM',
            'created_by' => $u->id ?? null,
            'created_by_name' => $u ? trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) : 'System',
            'department' => $r->requester_department,
            'description' => self::LABEL . ' ' . $r->reference,
            'status' => 'Completed',
            'date_created' => $when,
            'date_requested' => $when,
            'movement_log' => [],
            'current_office_name' => $r->origin_registry_name,
            'origin_office_name' => $r->origin_registry_name,
            'receiving_office_name' => $r->receiving_office_name,
            'receiving_officer_name' => $r->receiving_officer,
            'destination' => $r->destination_department,
            'module' => 'pre_klaes',
            'file_request_type' => 'PRE_KLAES',
            'request_purpose_id' => $r->request_purpose_id,
            'request_purpose_name' => $r->purpose_label,
            'seed_tag' => self::SEED_TAG,
            'is_deleted' => 0,
            'printed' => 0,
        ]);
        $t->save();

        return $t;
    }

    /** Add or refresh the record's entry, in date order, never after the row's newest real entry. */
    private function writeEntry(FileTracker $t, PreKlaesFileRequest $r): void
    {
        $id = $this->logId($r);
        $log = array_values(array_filter((array) $t->movement_log, fn ($e) => !(is_array($e) && ($e['log_id'] ?? null) === $id)));
        $entry = $this->entry($r);
        $key = $this->sortKey($entry);

        $at = count($log);
        foreach ($log as $i => $e) {
            if (is_array($e) && $this->sortKey($e) > $key) {
                $at = $i;
                break;
            }
        }
        // Several screens read the last entry as the file's current place: keep a real entry last.
        $lastReal = null;
        foreach ($log as $i => $e) {
            if (is_array($e) && empty($e[self::FLAG])) {
                $lastReal = $i;
            }
        }
        if ($lastReal !== null && $at > $lastReal) {
            $at = $lastReal;
        }
        array_splice($log, $at, 0, [$entry]);

        $t->movement_log = $log;
        $t->save();
    }

    private function removeEntry(FileTracker $t, PreKlaesFileRequest $r): void
    {
        $id = $r->tracker_log_id ?: $this->logId($r);
        $log = array_values(array_filter((array) $t->movement_log, fn ($e) => !(is_array($e) && ($e['log_id'] ?? null) === $id)));
        $t->movement_log = $log;
        // A row made only for this request, now empty, is flagged deleted (never removed).
        if ($r->tracker_created && $t->seed_tag === self::SEED_TAG && !$log) {
            $t->is_deleted = 1;
            $t->deleted_at = now();
            $t->deleted_by = Auth::id();
        }
        $t->save();
    }

    private function entry(PreKlaesFileRequest $r): array
    {
        $u = Auth::user();
        $date = $r->request_date ? Carbon::parse($r->request_date) : null;
        $officeCode = $r->receiving_office_id
            ? DB::connection('sqlsrv')->table('offices')->where('id', $r->receiving_office_id)->value('office_code')
            : null;
        $to = $r->receiving_office_name ?: ($r->destination_department ?: null);
        $bits = array_filter([
            $r->purpose_label ? 'Purpose: ' . $r->purpose_label : null,
            $r->request_timeline ? 'Timeline: ' . $r->request_timeline : null,
            $r->requested_by ? 'Requested by ' . $r->requested_by . ($r->requester_rank ? " ({$r->requester_rank})" : '') . ($r->requester_department ? ', ' . $r->requester_department : '') : null,
            !empty($r->other_file_numbers) ? 'Other file numbers: ' . implode(', ', $r->other_file_numbers) : null,
        ]);

        return [
            'log_id' => $this->logId($r),
            'office_code' => $officeCode,
            'office_name' => $to,
            'log_in_date' => $date ? $date->format('Y-m-d') : null,
            'log_in_time' => null,
            'log_out_date' => null,
            'log_out_time' => null,
            'status' => 'completed',
            'status_label' => self::LABEL,
            'notes' => self::LABEL . ' ' . $r->reference . ' (captured from the paper sheet)' . ($bits ? '. ' . implode('. ', $bits) . '.' : '.'),
            'purpose' => $r->purpose_label ?: null,
            'timestamp' => $date ? $date->copy()->startOfDay()->toIso8601String() : now()->toIso8601String(),
            'user_id' => $u->id ?? null,
            'user_name' => $u ? trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) : 'System',
            'receiving_office_code' => $officeCode,
            'receiving_office_name' => $to,
            'receiving_officer_id' => null,
            'receiving_officer_name' => $r->receiving_officer,
            'origin_office_code' => null,
            'origin_office_name' => $r->origin_registry_name,
            'origin_office_department' => $r->requester_department,
            'requested_by' => $r->requested_by,
            'priority' => $r->priority,
            'pre_klaes_id' => $r->id,
            'pre_klaes_reference' => $r->reference,
            'captured_at' => now()->toIso8601String(),
            self::FLAG => true,
        ];
    }

    private function logId(PreKlaesFileRequest $r): string
    {
        return 'PKFR-LOG-' . $r->id;
    }

    /** Date order as the printed sheet uses it: log-in date + time, else log-out, else the timestamp. */
    private function sortKey(array $e): string
    {
        $d = $e['log_in_date'] ?? null;
        $tm = $e['log_in_time'] ?? null;
        if (!$d) {
            $d = $e['log_out_date'] ?? null;
            $tm = $e['log_out_time'] ?? null;
        }
        if ($d) {
            try {
                return Carbon::parse(trim($d . ' ' . ($tm ?: '00:00')))->format('Y-m-d H:i:s');
            } catch (\Throwable $x) {
            }
        }
        if (!empty($e['timestamp'])) {
            try {
                return Carbon::parse($e['timestamp'])->format('Y-m-d H:i:s');
            } catch (\Throwable $x) {
            }
        }

        return '9999-12-31 23:59:59';
    }

    private function lastDate(FileTracker $t): ?string
    {
        $keys = array_map(fn ($e) => is_array($e) ? $this->sortKey($e) : '', (array) $t->movement_log);
        $max = $keys ? max($keys) : null;

        return $max && $max !== '9999-12-31 23:59:59' ? Carbon::parse($max)->format('d M Y') : null;
    }

    private function statusLabel(?string $s): string
    {
        return [
            'completed' => 'Completed', 'active' => 'Active', 'pending_acceptance' => 'Pending Acceptance', 'logged_out' => 'Logged Out',
        ][strtolower((string) $s)] ?? ucwords(str_replace('_', ' ', (string) $s));
    }

    private function isDeleted(FileTracker $t): bool
    {
        return (int) ($t->is_deleted ?? 0) === 1;
    }
}
