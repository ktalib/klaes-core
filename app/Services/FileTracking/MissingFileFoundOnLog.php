<?php

namespace App\Services\FileTracking;

use App\Models\FileSearchRequest;
use App\Models\MissingFile;
use App\Services\FileLocationResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A file reported Not Found (NWK) that is then logged on the File Log has been found (user, 2026-12-04, RES-2017-1373:
 * "the user complete the file log, the state will change from [NWK] to completed or something when they search for
 * it again on the quick search").
 *
 * So saving a real log for the file:
 *  - marks its open missing_files reports Found (by the officer who logged it, now), as Missing Files › Mark Found does;
 *  - clears the Not Found outcome stamped on its indexing row (MissingFileController::markFound's statuses);
 *  - closes its still-open Not Found File Search Requests (front_desk_acted_at), so Quick Search no longer warns
 *    "This file has already been requested". Their answer stays NOT_FOUND in the history; nobody is texted.
 * Quick Search then shows the file where the log put it. Never throws: a log is never refused because of this.
 * Also used by Quick Search › Update Location Status when a found status is saved (user, 2026-12-04: "a simple way to
 * just update the status in case they found the file").
 */
class MissingFileFoundOnLog
{
    /** $how: what found it, for the Missing report's remark (default: the File Log). */
    public function handle(?string $fileNumber, ?string $requestType = null, ?string $how = null): void
    {
        $fn = strtoupper(trim((string) $fileNumber));
        if ($fn === '' || strtoupper(trim((string) $requestType)) === 'SYSTEM') return;

        try {
            $open = MissingFile::whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [$fn])
                ->where('status', '!=', MissingFile::STATUS_FOUND)->get();
            $stamped = DB::connection('sqlsrv')->table('file_indexings')
                ->whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [$fn])
                ->whereIn('tracking_status', self::NOT_FOUND_STAMPS)->exists();
            $requests = FileSearchRequest::where('status', FileSearchRequest::STATUS_NOT_FOUND)
                ->whereNull('front_desk_acted_at')
                ->whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [$fn])->get(['id', 'request_no']);
            if ($open->isEmpty() && ! $stamped && $requests->isEmpty()) return;

            $user = Auth::user();
            $name = $user ? trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? null) : null;
            $now = now();

            $how = $how ?: 'logged on the File Log';
            DB::connection('sqlsrv')->transaction(function () use ($open, $fn, $requests, $user, $name, $now, $how) {
                foreach ($open as $m) {
                    $m->update([
                        'status' => MissingFile::STATUS_FOUND,
                        'found_at' => $now,
                        'found_by' => $user->id ?? null,
                        'found_by_name' => $name,
                        'remarks' => trim(($m->remarks ? $m->remarks . ' ' : '') . "Found: {$how} {$now->format('Y-m-d H:i')}" . ($name ? " by {$name}" : '') . '.'),
                    ]);
                }
                DB::connection('sqlsrv')->table('file_indexings')
                    ->whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [$fn])
                    ->whereIn('tracking_status', self::NOT_FOUND_STAMPS)
                    ->update(['tracking_status' => null, 'location_status_manual' => null]);
                if ($requests->isNotEmpty()) {
                    FileSearchRequest::whereIn('id', $requests->pluck('id'))->update([
                        'front_desk_acted_at' => $now,
                        'front_desk_acted_by' => $user->id ?? null,
                    ]);
                }
            });

            Log::info('NWK file found', ['how' => $how,
                'file_number' => $fn, 'missing_reports' => $open->pluck('id')->all(),
                'requests_closed' => $requests->pluck('request_no')->all(), 'by' => $user->id ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('MissingFileFoundOnLog failed', ['file_number' => $fn, 'error' => $e->getMessage()]);
        }
    }

    /** The Not Found outcomes stamped on file_indexings (as MissingFileController::markFound clears). */
    private const NOT_FOUND_STAMPS = [
        FileLocationResolver::STATUS_MISSING_FILE,
        FileLocationResolver::STATUS_IN_ARCHIVE_NOT_FOUND,
        FileLocationResolver::STATUS_IN_POOL_NOT_FOUND,
        FileLocationResolver::STATUS_NOT_FOUND,
    ];
}
