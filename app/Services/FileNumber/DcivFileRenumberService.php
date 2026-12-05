<?php

namespace App\Services\FileNumber;

use App\Models\AuditLog;
use App\Models\DcivFileNo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Correct the file number of a DCIV / LPCC file captured by hand (user, 2026-12-04: "for Manual which is indexed DCIV
 * files, the file number should be editable, and also update everywhere it normally goes").
 *
 * Only an INDEXED FILE row (dciv_file_no.origin manual / indexing) may change its number: it was typed by an officer.
 * A COMMISSIONED (Auto) number was issued by the counter and stays.
 *
 * The new number follows the Manual rules (DCIV / LPCC, an earlier year, serial digits with no leading 0), must be in
 * dciv_grouping and not issued yet. The old number was a mistake, so its grouping row is freed (mapping 0) and the new
 * one mapped. Each grouping row owns its tracking ID, so the file takes the new number's tracking ID (as Move
 * Commissioned File does) and the old one is replaced wherever it is stored. Every other column holding the number is
 * rewritten (CommissionedFileMoveService::footprint: indexing, fileNumber, PropID_Master, master links, related-file
 * lists ...). Files on disk are not renamed.
 */
class DcivFileRenumberService
{
    public const AUDIT_ACTION = 'DCIV FILE NUMBER CORRECTED';
    private const PATTERN = '/^(DCIV|LPCC)-(\d{4})-([1-9]\d*)$/';

    public function __construct(private CommissionedFileMoveService $move)
    {
    }

    /** May this record's number be changed here? */
    public static function editable(?DcivFileNo $record): bool
    {
        return $record !== null && ! $record->is_deleted
            && ! \App\Http\Controllers\DcivGenerationController::isCommissionedOrigin($record->origin ?? null);
    }

    /**
     * @return array{old_file_number:string,new_file_number:string,old_tracking_id:?string,new_tracking_id:string,updated:array}
     */
    public function renumber(DcivFileNo $record, string $newNo, ?int $userId, string $by): array
    {
        $old = trim((string) $record->full_file_number);
        $new = strtoupper(preg_replace('/\s+/', '', $newNo));
        $fail = fn (string $m) => throw ValidationException::withMessages(['new_file_number' => $m]);

        if (! self::editable($record)) $fail('Only an INDEXED FILE (Manual) number can be changed. A commissioned number stays as issued.');
        if (strcasecmp($old, $new) === 0) $fail('The new file number is the same as the old one.');
        if (! preg_match(self::PATTERN, $new, $m)) $fail('Use DCIV-YEAR-SERIAL or LPCC-YEAR-SERIAL, e.g. LPCC-2012-23 (serial digits only, no leading 0).');
        [, $prefix, $year, $serial] = $m;
        if ((int) $year >= (int) date('Y')) $fail("{$prefix} {$year} numbers are issued by Auto only. A manual number is in an earlier year.");
        if ((int) $year < 1900) $fail('That year is not in the register.');

        $db = DB::connection('sqlsrv');
        if ($this->issued($new)) $fail("{$new} is already issued to another file.");
        $row = $db->table('dciv_grouping')->where('dciv_awaiting_fileno', $new)->orderBy('id')->first(['id', 'mapping', 'dciv_fileno', 'tracking_id']);
        if (! $row) $fail("{$new} is not in the DCIV grouping register.");
        if ((int) ($row->mapping ?? 0) === 1 && strcasecmp(trim((string) $row->dciv_fileno), $new) !== 0) $fail("{$new} is already mapped in the grouping register.");

        // Where the number and the tracking ID are stored: read-only NOLOCK probes, before the short write transaction.
        // The grouping register is handled here (its rows keep their own numbers and tracking IDs).
        $oldTracking = trim((string) ($record->tracking_id ?? ''));
        $footprint = array_values(array_filter($this->move->footprint($old), fn ($h) => $h['table'] !== 'dciv_grouping'));
        $trkFootprint = $oldTracking !== '' ? array_values(array_filter($this->move->trackingFootprint($oldTracking), fn ($h) => $h['table'] !== 'dciv_grouping')) : [];

        $db->beginTransaction();
        try {
            $row = $db->table('dciv_grouping')->where('id', $row->id)->lockForUpdate()->first(['id', 'mapping', 'dciv_fileno', 'tracking_id']);
            if ((int) ($row->mapping ?? 0) === 1 && strcasecmp(trim((string) $row->dciv_fileno), $new) !== 0) $fail("{$new} was just mapped by someone else.");
            if ($this->issued($new)) $fail("{$new} was just issued to another file.");

            $newTracking = trim((string) ($row->tracking_id ?? ''));
            if ($newTracking === '') {
                $newTracking = 'TRK-' . strtoupper(substr(md5(uniqid((string) mt_rand(), true)), 0, 8)) . '-' . strtoupper(substr(md5(uniqid((string) mt_rand(), true)), 0, 5));
            }
            $trackersBefore = $db->table('file_tracker')->where('file_number', $old)->get(['id', 'tracking_id', 'movement_log', 'notes', 'current_office_code']);

            // The register: the mistyped number is free again, the right one mapped to this file.
            $db->table('dciv_grouping')->where('dciv_awaiting_fileno', $old)->where('dciv_fileno', $old)
                ->update(['mapping' => 0, 'dciv_fileno' => null, 'updated_at' => now()]);
            $db->table('dciv_grouping')->where('id', $row->id)
                ->update(['mapping' => 1, 'dciv_fileno' => $new, 'tracking_id' => $newTracking, 'created_by' => $userId, 'updated_at' => now()]);

            $updated = $this->move->rewriteFootprint($footprint, $old, $new);
            if ($oldTracking !== '' && strcasecmp($oldTracking, $newTracking) !== 0) {
                $updated = array_merge($updated, $this->move->rewriteTrackingFootprint($trkFootprint, $oldTracking, $newTracking));
            }
            $db->table('dciv_file_no')->where('id', $record->id)->update([
                'prefix' => $prefix, 'year' => (int) $year, 'serial_number' => (int) $serial, 'tracking_id' => $newTracking, 'updated_at' => now(),
            ]);
            $db->table('fileNumber')->where('mlsfNo', $new)->update(['dciv_fileno' => $new, 'type' => $prefix, 'tracking_id' => $newTracking]);
            $db->table('file_indexings')->where('file_number', $new)->update(['tracking_id' => $newTracking]);

            if (! $db->table('dciv_file_no')->where('id', $record->id)->where('full_file_number', $new)->exists()) {
                throw new \RuntimeException("The register row for {$old} did not change. Nothing was changed.");
            }

            $this->logOnTrackers($trackersBefore, $old, $new, $oldTracking, $newTracking, $userId, $by);

            AuditLog::create([
                'user_id' => $userId,
                'action' => self::AUDIT_ACTION,
                'resource_type' => 'dciv_file_no',
                'resource_id' => $record->id,
                'old_values' => ['file_number' => $old, 'tracking_id' => $oldTracking ?: null, 'grouping_freed' => $old],
                'new_values' => ['file_number' => $new, 'tracking_id' => $newTracking, 'updated' => $updated],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        Cache::forever('file_numbers_datatable_version', (string) microtime(true));
        Log::info('DCIV file number corrected', ['old' => $old, 'new' => $new, 'old_tracking' => $oldTracking, 'new_tracking' => $newTracking, 'user_id' => $userId]);

        return ['old_file_number' => $old, 'new_file_number' => $new, 'old_tracking_id' => $oldTracking ?: null, 'new_tracking_id' => $newTracking, 'updated' => $updated];
    }

    /** Issued already: a live DCIV register row or a live indexed file under that number. */
    private function issued(string $fileNo): bool
    {
        $db = DB::connection('sqlsrv');

        return $db->table('dciv_file_no')->where('full_file_number', $fileNo)->where('is_deleted', 0)->exists()
            || $db->table('file_indexings')->where('file_number', $fileNo)->where(fn ($q) => $q->where('is_deleted', 0)->orWhereNull('is_deleted'))->exists();
    }

    /** A line on each tracker's notes and a tracker change-log row (file_movement_log_edits), as Move Commissioned File does. */
    private function logOnTrackers($trackersBefore, string $old, string $new, string $oldTracking, string $newTracking, ?int $userId, string $by): void
    {
        $db = DB::connection('sqlsrv');
        $stamp = now();
        foreach ($trackersBefore as $t) {
            $after = $db->table('file_tracker')->where('id', $t->id)->first(['tracking_id', 'notes']);
            if (! $after) continue;
            $line = "[{$stamp->format('Y-m-d H:i')}] File number corrected from {$old} to {$new} (DCIV); tracking ID "
                . ($oldTracking ?: '-') . " → {$newTracking} by {$by}.";
            $notes = trim((string) $after->notes);
            $db->table('file_tracker')->where('id', $t->id)->update(['notes' => $notes === '' ? $line : $notes . "\n" . $line, 'updated_at' => $stamp]);

            $log = json_decode((string) $t->movement_log, true);
            $log = is_array($log) ? array_values($log) : [];
            $index = max(count($log) - 1, 0);
            $entry = $log[$index] ?? [];
            $db->table('file_movement_log_edits')->insert([
                'file_tracker_id' => $t->id, 'tracking_id' => $after->tracking_id, 'file_number' => $new, 'entry_index' => $index,
                'log_id' => $entry['log_id'] ?? null, 'office_code' => $entry['office_code'] ?? ($t->current_office_code ?? null),
                'changed_fields' => json_encode(['file_number', 'tracking_id']),
                'before_entry' => json_encode($entry), 'after_entry' => json_encode($entry),
                'tracker_before' => json_encode(['file_number' => $old, 'tracking_id' => $t->tracking_id]),
                'tracker_after' => json_encode(['file_number' => $new, 'tracking_id' => $after->tracking_id]),
                'reason' => "DCIV file number corrected: {$old} → {$new}",
                'edited_by' => $userId ?? 0, 'edited_by_name' => mb_substr($by, 0, 150),
                'ip_address' => request()->ip(), 'user_agent' => mb_substr((string) request()->userAgent(), 0, 500),
                'created_at' => $stamp,
            ]);
        }
    }
}
