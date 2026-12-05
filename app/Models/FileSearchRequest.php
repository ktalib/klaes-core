<?php

namespace App\Models;

use App\Services\FileLocationResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * File Request (FR) raised from web Quick Search to the SCB Monitor (the
 * mobile-only file searcher). The monitor runs the physical search and feeds
 * back Found / Not Found.
 */
class FileSearchRequest extends Model
{
    protected $connection = 'sqlsrv';
    protected $table      = 'file_search_requests';

    const STATUS_PENDING   = 'PENDING';
    const STATUS_SEARCHING = 'SEARCHING';
    const STATUS_FOUND     = 'FOUND';
    const STATUS_NOT_FOUND = 'NOT_FOUND';
    const STATUS_CLOSED    = 'CLOSED';

    const SOURCE_QUICK_SEARCH = 'QUICK_SEARCH';
    const SOURCE_DFR          = 'DFR';

    // Kind of "Not Found" the SCB Monitor reports when a physical search fails.
    const NOT_FOUND_MISSING = 'MISSING';   // file genuinely cannot be located
    const NOT_FOUND_PENDING = 'PENDING';   // search not yet concluded / expected to turn up

    // Which monitor searches for the file (user, 2026-11-20). A file whose number falls
    // in an archive range of config/file_ranges.php goes to the Archive Monitor, indexed
    // or blind; everything else (Pool Office ranges, no range at all) to the SCB Monitor.
    // NULL = raised before the split, and reads as SCB. users.fr_permissions holds the
    // same value for the monitor.
    const DESK_SCB     = 'SCB';
    const DESK_ARCHIVE = 'ARCHIVE';
    // KANGIS Registry Monitor (user, 2026-11-23): KANGIS files, and land files kept inside one.
    const DESK_KANGIS  = 'KANGIS';
    const DESKS        = [self::DESK_SCB, self::DESK_ARCHIVE, self::DESK_KANGIS];

    protected $fillable = [
        'request_no',
        'file_number',
        'file_title',
        'requester_user_id',
        'assigned_monitor_id',
        'status',
        'resolved_status',
        'current_location',
        'feedback_note',
        'not_found_type',
        'responded_by',
        'responded_at',
        'source',
        'front_desk_acted_at',
        'front_desk_acted_by',
        'priority',
        'receiving_officer',
        'requester_office',
        'requester_department',
        'registry',
        'registry_code',
        'is_ofs',
        'ofs_rank',
        'request_purpose_id',
        'request_purpose_name',
        'expected_return_date',
        'location_status',
        'location_status_at',
        'location_status_by',
        'search_desk',
    ];

    protected $casts = [
        'responded_at'        => 'datetime',
        'front_desk_acted_at' => 'datetime',
        'created_at'          => 'datetime',
        'updated_at'          => 'datetime',
        'is_ofs'              => 'boolean',
        'expected_return_date' => 'date',
        'location_status_at'  => 'datetime',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function monitor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_monitor_id');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    public function locationStatusUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'location_status_by');
    }

    /**
     * The file's location status as last set by hand on Quick Search (Update
     * Location Status), for the request logs. Null when it was never updated.
     *
     * @return array{status:string,label:string,at:?string,by:?string}|null
     */
    public function locationUpdatePayload(): ?array
    {
        if (! $this->location_status) {
            return null;
        }
        $by = $this->locationStatusUser;

        return [
            'status' => $this->location_status,
            'label'  => self::locationStatusLabel($this->location_status),
            'at'     => optional($this->location_status_at)->format('Y-m-d g:i A'),
            'by'     => $by ? trim($by->first_name . ' ' . $by->last_name) : null,
        ];
    }

    /** Labels match the Update Location Status dropdown on Quick Search. */
    public static function locationStatusLabel(string $status): string
    {
        return match ($status) {
            'IN_TRANSIT'                 => 'In Transit',
            'IN_ARCHIVE'                 => 'In Archive',
            'IN_POOL_OFFICE'             => 'In Pool Office',
            'FILE_NOT_FOUND'             => 'File Not Found',
            'REFER_TO_ORIGINAL_REGISTRY' => 'Refer to Original Registry',
            'MISSING_FILE'               => 'Not With KLAES (NWK)',
            default                      => ucwords(strtolower(str_replace('_', ' ', $status))),
        };
    }

    /**
     * Generate a sequential request number: FR-2026-00001
     */
    public static function generateRequestNo(): string
    {
        $prefix = 'FR-' . now()->format('Y') . '-';

        $last = static::where('request_no', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('request_no');

        $next = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix . str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * A file search request has no countdown. The return clock starts when the file is
     * logged OUT (file_tracker.created_at → file_tracker.deadline) — not when the request
     * was raised. Counting from created_at meant a request sitting unanswered burned days
     * off a window the requesting office had not yet received the file for.
     *
     * Always null, so nothing renders a "N days left" badge against a request.
     */
    public function getDaysUntilDeadlineAttribute()
    {
        return null;
    }

    /**
     * Timeline state for a request: 'pending' — the clock has not started. The Expected
     * Return Date is still shown as the date the requester asked for; it just does not
     * tick until the file is logged out and a FileTracker takes over the timeline.
     * Null when no date was captured at all, so the row simply shows "—".
     */
    public function getTimelineStatusAttribute()
    {
        return $this->expected_return_date ? 'pending' : null;
    }

    /** The desk a new request for this file number goes to. */
    public static function deskForFile(?string $fileNumber): string
    {
        return app(FileLocationResolver::class)->searchDeskFor((string) $fileNumber);
    }

    /** This request's desk; requests raised before the split are SCB. */
    public function deskOrDefault(): string
    {
        return in_array($this->search_desk, [self::DESK_ARCHIVE, self::DESK_KANGIS], true) ? $this->search_desk : self::DESK_SCB;
    }

    public static function deskLabel(string $desk): string
    {
        return ['ARCHIVE' => 'Archive', 'KANGIS' => 'KANGIS Registry'][$desk] ?? 'Registry';
    }

    /** The monitor's name in messages: "Registry Monitor", "Archive Monitor", "KANGIS Registry Monitor". */
    public static function monitorName(string $desk): string
    {
        return self::deskLabel($desk) . ' Monitor';
    }

    /** Requests sent to one desk. NULL rows belong to SCB. */
    public function scopeForDesk($q, string $desk)
    {
        if (in_array($desk, [self::DESK_ARCHIVE, self::DESK_KANGIS], true)) {
            return $q->where('search_desk', $desk);
        }

        return $q->where(function ($w) {
            $w->whereNull('search_desk')->orWhereNotIn('search_desk', [self::DESK_ARCHIVE, self::DESK_KANGIS]);
        });
    }

    /** Active monitors who work one desk (users.fr_permissions = SCB | ARCHIVE | KANGIS). */
    public static function monitorsFor(string $desk)
    {
        return User::where('fr_permissions', in_array($desk, self::DESKS, true) ? $desk : self::DESK_SCB)
            ->where(function ($q) {
                $q->whereNull('is_active')->orWhere('is_active', 1);
            });
    }

    public function scopePending($q)   { return $q->where('status', self::STATUS_PENDING); }
    public function scopeOpen($q)      { return $q->whereIn('status', [self::STATUS_PENDING, self::STATUS_SEARCHING]); }

    /** Open (pending/searching) requests for a given file number. */
    public function scopeOpenForFile($q, ?string $fileNumber)
    {
        return $q->open()->where('file_number', $fileNumber);
    }

    /**
     * Active requests for a file: still in the live queue — i.e. open, or already
     * responded by SCB (FOUND/NOT_FOUND) but not yet acted on by the Front Desk and
     * not closed. Used to catch a re-send so the user updates the existing request
     * instead of raising a duplicate row.
     *
     * A FOUND request is finished once the file has been logged after it was found, even when the
     * Front Desk stamp was never set (Create File Tracker did not set it before 2026-11-26), so a new
     * request can go out to log the file to someone else (RES-2017-528; user, 2026-11-26). The opening
     * line indexing writes (SYSTEM) is not a log. Same test as the SCB Feedback queue.
     */
    public function scopeActiveForFile($q, ?string $fileNumber)
    {
        return $q->where('file_number', $fileNumber)
                 ->whereNull('front_desk_acted_at')
                 ->where('status', '!=', self::STATUS_CLOSED)
                 ->where(function ($open) {
                     $open->where('status', '!=', self::STATUS_FOUND)
                         ->orWhereNull('responded_at')
                         ->orWhereNotExists(function ($logged) {
                             $logged->selectRaw('1')
                                 ->from('file_tracker')
                                 ->whereRaw('UPPER(LTRIM(RTRIM(file_tracker.file_number))) = UPPER(LTRIM(RTRIM(file_search_requests.file_number)))')
                                 ->whereColumn('file_tracker.created_at', '>=', 'file_search_requests.responded_at')
                                 ->whereRaw("ISNULL(UPPER(file_tracker.file_request_type), '') <> 'SYSTEM'");
                         });
                 });
    }

    /**
     * Resolve a requester's seniority weight from config/file_request_priority.php.
     * Matches the given officer string (a name and/or rank) case-insensitively
     * against the configured rank keys; returns the configured default otherwise.
     */
    public static function priorityFor(?string $officer): int
    {
        $officer = trim((string) $officer);
        $default = (int) config('file_request_priority.default', 0);
        if ($officer === '') {
            return $default;
        }

        $haystack = mb_strtolower($officer);
        foreach ((array) config('file_request_priority.ranks', []) as $rank => $weight) {
            if (mb_strpos($haystack, mb_strtolower((string) $rank)) !== false) {
                return (int) $weight;
            }
        }

        return $default;
    }
}
