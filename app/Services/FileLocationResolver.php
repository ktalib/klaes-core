<?php

namespace App\Services;

use App\Models\FileIndexing;
use App\Models\FileTracker;
use App\Models\MissingFile;
use App\Services\FileIndexing\RelatedFileSightings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quick Search & File Location engine.
 *
 * Given a file number, returns a definitive location + status + next action so
 * that no search ever ends without a clear outcome. Shared by the web Quick
 * Search and the Registry Monitor mobile endpoints.
 *
 * Precedence:
 *   1. file_tracker.status = ACTIVE -> logged out -> IN_TRANSIT (ground truth:
 *      a physically logged-out file wins over a stale SCB found/not-found override).
 *   2. Manual override (location_status_manual + tracking_status on the indexing row).
 *   3. file_tracker.status = COMPLETED -> logged in -> IN_ARCHIVE
 *        - file_tracker.status = CANCELLED -> ignore, fall through
 *   3b. Never tracked but commissioned in KLAES (mls_file_no) -> IN_TRANSIT at the
 *       File Commissioning Office (DIIT — see FileCommissioningTrackingService).
 *   4. No active tracker -> parse prefix + year, match config/file_ranges.php
 *        - zone=archive + scanned/indexed -> IN_ARCHIVE
 *        - zone=archive + not scanned      -> FILE_NOT_FOUND (archive-missing)
 *        - zone=pool                        -> IN_POOL_OFFICE
 *   3. No tracker and no range match       -> REFER_TO_ORIGINAL_REGISTRY
 */
class FileLocationResolver
{
    public const STATUS_IN_TRANSIT  = 'IN_TRANSIT';
    public const STATUS_IN_ARCHIVE  = 'IN_ARCHIVE';
    public const STATUS_IN_POOL     = 'IN_POOL_OFFICE';
    public const STATUS_NOT_FOUND   = 'FILE_NOT_FOUND';
    public const STATUS_REFER       = 'REFER_TO_ORIGINAL_REGISTRY';

    // SCB-response outcome statuses (set when an Registry Monitor replies Found / Not Found).
    public const STATUS_IN_ARCHIVE_FOUND     = 'IN_ARCHIVE_FOUND';
    public const STATUS_IN_ARCHIVE_NOT_FOUND = 'IN_ARCHIVE_NOT_FOUND';
    public const STATUS_IN_POOL_FOUND        = 'IN_POOL_OFFICE_FOUND';
    public const STATUS_IN_POOL_NOT_FOUND    = 'IN_POOL_OFFICE_NOT_FOUND';

    // File is recorded in missing_files — SCB already searched and confirmed missing.
    public const STATUS_MISSING_FILE = 'MISSING_FILE';

    // Non-indexed files: cannot be located by normal search → blind request to SCB.
    public const STATUS_PENDING_FILE       = 'PENDING_FILE';
    public const STATUS_BLIND_REQUEST_SENT = 'BLIND_REQUEST_SENT';
    // Blind-request outcomes after SCB responds Found.
    public const STATUS_BLIND_FOUND_INDEXED      = 'BLIND_FOUND_INDEXED';
    public const STATUS_BLIND_FOUND_FOR_INDEXING = 'BLIND_FOUND_FOR_INDEXING';

    // Generic holding office a KANGIS approval-workflow file parks in after DG
    // approval. It is not the file's real destination — that is stored on the
    // tracker's workflow_config (see resolveTransitLocation()).
    protected const KANGIS_QUEUE_OFFICE = 'Department Queue';

    /** Cache of shelf lookups within a single request. */
    protected array $rackShelfCache = [];

    /** Duplicate-registry flag for the file currently being resolved (set per resolve()). */
    protected ?array $currentDuplicateFlag = null;

    /**
     * Resolve the location/status for a file number.
     *
     * @return array{
     *   file_number:string, status:string, registry:?string, zone:?string,
     *   current_location:?string, rack_shelf:?string, file_tracker_id:?int,
     *   tracker:?FileTracker, indexing:?FileIndexing,
     *   next_action:string, slip_variant:?string, can_send_fr:bool
     * }
     */
    public function resolve(string $fileNumber): array
    {
        $fileNumber = trim($fileNumber);
        $variants   = $this->variants($fileNumber);

        // Flag if this file number is registered in duplicate_fileno (CofO collected/ready,
        // duplicate, temporary, or withdrawn/cancelled/revoked). Surfaced on every outcome.
        // Matched on the EXACT number (temp "(T)" preserved): a temporary file is its own
        // record, so it must only inherit a flag registered against the "(T)" number itself —
        // never the one on its stripped base. Otherwise a "(T)" file whose base is a Duplicate
        // would be wrongly diverted to the Director Land instead of showing the requester form.
        $this->currentDuplicateFlag = $this->duplicateFlagFor($this->duplicateVariants($fileNumber));

        $indexing = $this->findIndexing($variants);
        $tracker  = $this->findTracker($variants);

        // ── 1. A non-terminal tracker means the file is physically logged out -> IN_TRANSIT.
        //        This is the ground truth: once the file has been logged, it wins over
        //        any stale SCB found/not-found override left on the indexing row (which
        //        was set while the file was still in the archive awaiting collection).
        //        A tracker is "still out" for any status except COMPLETED (logged back
        //        in) or CANCELLED — this matches the rest of the app (see the file-tracker
        //        API's "NOT IN ('COMPLETED','CANCELLED')" logged-out test). Approval-
        //        workflow files carry statuses like submitted / recommended / approved /
        //        in_processing while they sit at another office, and those are all "out".
        if ($tracker
            && !$this->isTerminalTrackerStatus($tracker->status)
            && !$this->isRangeHomeTracker($tracker)  // at rest in its own registry, not logged out
            && !empty($tracker->movement_log)   // guard against a stuck tracker whose movements were all deleted
        ) {                                     // (a movement still "pending_acceptance" at its destination is still in transit)
            $location  = $this->resolveTransitLocation($tracker);
            $heldSince = $this->holderSince($tracker);

            return $this->result($fileNumber, self::STATUS_IN_TRANSIT, [
                'registry'         => $tracker->origin_office_name,
                'current_location' => $location,
                // The file's assigned home shelf still applies while it is out — it is
                // where the file returns to — so surface it for in-transit files too.
                'rack_shelf'       => $this->getRackShelf($fileNumber, $indexing),
                'file_tracker_id'  => $tracker->id,
                'tracker'          => $tracker,
                'indexing'         => $indexing,
                'next_action'      => 'Print Tracking Confirmation Slip',
                'slip_variant'     => 'tracking_confirmation',
                // How long the file has been with the current holder.
                'held_since'           => $heldSince?->format('Y-m-d g:i A'),
                'days_with_holder'     => $this->daysWithHolder($heldSince),
                'duration_with_holder' => $this->durationLabel($heldSince),
            ]);
        }

        // ── 0. Manual override set from the File Quick Search interface ──
        //      Only while it is the newest word on the file. A tracker completed /
        //      cancelled / logged back in AFTER the stamp outranks it: completing a
        //      tracker does not touch the indexing row, so without this check a stamp
        //      saying IN_TRANSIT outlived the file's return and blocked new requests
        //      (RES-1991-814, 2026-10-16).
        $manualIsStale = $indexing && $tracker
            && !empty($indexing->location_status_manual)
            && $this->isTerminalTrackerStatus($tracker->status)
            && !empty($tracker->updated_at)
            && strtotime((string) $tracker->updated_at) > strtotime((string) $indexing->location_status_manual);

        // A "Not With KLAES" stamp only stands while the file still has an open missing report: once the
        // report is marked Found or deleted the file is no longer missing, whichever screen did it
        // (RES-2023-5062, 2026-11-11).
        if ($indexing && !$manualIsStale && $indexing->tracking_status === self::STATUS_MISSING_FILE
            && !$this->hasOpenMissingReport($fileNumber)) {
            $manualIsStale = true;
        }

        if ($indexing && !$manualIsStale && !empty($indexing->location_status_manual) && !empty($indexing->tracking_status)) {
            $meta = $this->actionMetaFor($indexing->tracking_status, $this->indexingRegistry($indexing), $this->isDcivFile($indexing));
            return $this->result($fileNumber, $indexing->tracking_status, array_merge([
                'current_location' => $indexing->current_location,
                'file_tracker_id'  => $indexing->file_tracker_id,
                'indexing'         => $indexing,
                'tracker'          => $tracker,
                'manual'           => true,
            ], $meta));
        }

        // ── 2. Tracker logged back in -> with us ──
        if ($tracker && strtoupper((string) $tracker->status) === FileTracker::STATUS_COMPLETED) {
            // Logged back in / with us (must be confirmed by SCB before logging out).
            // WHERE with us still comes from the range: a pool-zone file that was
            // logged back in went back to the Pool Office, not to the archive.
            // Since FileRangeTrackingService now writes a COMPLETED "at rest" row
            // for every indexed file, this branch answers for pool files too.
            $range    = $this->matchRange($fileNumber);
            $registry = $range['registry'] ?? null;
            $isPool   = ($range['zone'] ?? 'archive') === 'pool';

            if ($isPool) {
                return $this->result($fileNumber, self::STATUS_IN_POOL, array_merge([
                    'registry'         => $registry,
                    'zone'             => 'pool',
                    'current_location' => ($registry ?: 'Pool Office') . ' — Pool Office',
                    'file_tracker_id'  => $tracker->id,
                    'tracker'          => $tracker,
                    'indexing'         => $indexing,
                ], $this->actionMetaFor(self::STATUS_IN_POOL, $registry, $this->isDcivFile($indexing))));
            }

            $rackShelf = $this->getRackShelf($fileNumber, $indexing);

            return $this->result($fileNumber, self::STATUS_IN_ARCHIVE, array_merge([
                'registry'         => $registry,
                'zone'             => 'archive',
                'current_location' => $this->archiveLocation($registry, $rackShelf),
                'rack_shelf'       => $rackShelf,
                'file_tracker_id'  => $tracker->id,
                'tracker'          => $tracker,
                'indexing'         => $indexing,
            ], $this->actionMetaFor(self::STATUS_IN_ARCHIVE, $registry, $this->isDcivFile($indexing))));
        }

        // ── 2b. Default In-process In-transit Tracking (DIIT) ──
        //        A file commissioned through KLAES that has never been tracked is a NEW
        //        file: it was created at the File Commissioning Office and is moving from
        //        office to office for processing and documentation, so it cannot be in the
        //        archive yet. Report it as in transit at the commissioning office, with the
        //        clock running from its commissioning date. Placed AFTER the tracker
        //        branches on purpose: the file's first real tracking record ends the DIIT
        //        state and takes over the location from there.
        if ($tracker === null) {
            $commissioning = app(FileCommissioningTrackingService::class)->infoFor($fileNumber);

            if ($commissioning !== null) {
                $heldSince = $commissioning['commissioned_at'];

                return $this->result($fileNumber, self::STATUS_IN_TRANSIT, [
                    // The FCO for Land; a Survey file's unit office (user, 2026-11-09).
                    'registry'         => FileCommissioningTrackingService::officeOf($commissioning)[1],
                    'current_location' => FileCommissioningTrackingService::officeOf($commissioning)[1],
                    // The file's assigned home shelf still applies — it is where the file
                    // will be filed once processing is done.
                    'rack_shelf'       => $this->getRackShelf($fileNumber, $indexing),
                    'indexing'         => $indexing,
                    'next_action'      => 'Print Tracking Confirmation Slip',
                    'slip_variant'     => 'tracking_confirmation',
                    'held_since'           => $heldSince->format('Y-m-d g:i A'),
                    'days_with_holder'     => $this->daysWithHolder($heldSince),
                    'duration_with_holder' => $this->durationLabel($heldSince),
                    'is_diit'              => true,
                ]);
            }
        }

        // ── 3. Not indexed at all -> Pending File (blind request) ──
        if ($indexing === null) {
            // A file that was decommissioned/superseded by a land transaction has its indexing
            // hard-deleted, so it lands here. Annotate it with its successor instead of treating
            // it as an ordinary un-indexed file, so the requester is pointed to the live file.
            $superseded = $this->supersededInfoFor($variants);
            if ($superseded !== null) {
                return $this->result($fileNumber, self::STATUS_PENDING_FILE, array_merge([
                    'current_location'   => $superseded['successor']
                        ? 'Superseded by ' . $superseded['successor']
                        : 'Superseded / decommissioned',
                    'superseded_by'      => $superseded['successor'],
                    'superseded_reason'  => $superseded['reason'],
                ], $this->actionMetaFor(self::STATUS_PENDING_FILE)));
            }

            return $this->result($fileNumber, self::STATUS_PENDING_FILE, array_merge([
                'current_location' => 'Not indexed',
            ], $this->actionMetaFor(self::STATUS_PENDING_FILE)));
        }

        // ── 4. Indexed -> registry range lookup ──
        $range = $this->matchRange($fileNumber);

        if ($range === null) {
            // Indexed but outside any known registry range -> refer.
            $registryFallback = $this->indexingRegistry($indexing);
            return $this->result($fileNumber, self::STATUS_REFER, array_merge([
                'indexing'         => $indexing,
                'registry'         => $registryFallback,
                'current_location' => $registryFallback,
            ], $this->actionMetaFor(self::STATUS_REFER, $registryFallback, $this->isDcivFile($indexing))));
        }

        $registryName = $range['registry'] ?? $this->indexingRegistry($indexing);

        if ($range['zone'] === 'archive') {
            $rackShelf = $this->getRackShelf($fileNumber, $indexing);
            return $this->result($fileNumber, self::STATUS_IN_ARCHIVE, array_merge([
                'registry'         => $registryName,
                'zone'             => 'archive',
                'current_location' => $this->archiveLocation($registryName, $rackShelf),
                'rack_shelf'       => $rackShelf,
                'indexing'         => $indexing,
            ], $this->actionMetaFor(self::STATUS_IN_ARCHIVE, $registryName, $this->isDcivFile($indexing))));
        }

        // zone = pool
        return $this->result($fileNumber, self::STATUS_IN_POOL, array_merge([
            'registry'         => $registryName,
            'zone'             => 'pool',
            'current_location' => ($registryName ?: 'Pool Office') . ' — Pool Office',
            'indexing'         => $indexing,
        ], $this->actionMetaFor(self::STATUS_IN_POOL, $registryName, $this->isDcivFile($indexing))));
    }

    /**
     * Quick Search (web and mobile): resolve(), recognising old file numbers.
     *
     * A number with no record of its own that is the old number of exactly one file
     * answers with that file, and searched_old_number says so. A number that IS a record
     * keeps its own result, the Duplicate Files register included: COM-2014-172 is
     * registered to one holder while COM-2026-292 belongs to another, so answering with
     * the new file would show the wrong person's. old_number_of only points at the
     * current file, for the officer to open.
     *
     * Kept apart from resolve(), which runs per row in the bulk paths.
     */
    public function resolveForSearch(string $fileNumber): array
    {
        $result = $this->resolve($fileNumber);
        $old    = app(OldFileNumberService::class);

        $searched = null;
        $current  = $old->currentFilesFor($result['file_number']);

        $hasOwnRecord = $result['status'] !== self::STATUS_PENDING_FILE
            || !empty($result['indexing'])
            || !empty($result['tracker'])
            || !empty($result['duplicate_flag'])
            || !empty($result['superseded_by'])
            || !empty($result['superseded_reason']);

        if (!$hasOwnRecord && count($current) === 1) {
            $searched = [
                'file_number'  => $result['file_number'],
                'is_duplicate' => $current[0]['is_duplicate'],
                'label'        => $current[0]['label'],
            ];
            $result  = $this->resolve($current[0]['file_number']);
            $current = $old->currentFilesFor($result['file_number']);
        }

        $result['searched_old_number'] = $searched;
        $result['old_number_of']       = $current;
        $result['old_file_numbers']    = $old->oldNumbersFor($result['file_number']);

        return $result;
    }

    /**
     * Persist the resolved snapshot onto the matching file_indexings row.
     */
    public function persist(array $result): void
    {
        /** @var FileIndexing|null $indexing */
        $indexing = $result['indexing'] ?? null;
        if (!$indexing) {
            return;
        }

        $indexing->forceFill([
            'tracking_status'  => $result['status'],
            'current_location' => $result['current_location'],
            'file_tracker_id'  => $result['file_tracker_id'],
        ])->save();
    }

    /**
     * Parse a file number into a registry range, longest-prefix first.
     *
     * @return array{zone:string, registry:string}|null
     */
    public function matchRange(string $fileNumber): ?array
    {
        $parsed = $this->parse($fileNumber);
        if ($parsed === null) {
            return null;
        }
        [$prefix, $year] = $parsed;

        $ranges = (array) config('file_ranges.ranges', []);

        // Candidate prefixes from longest to shortest (e.g. CON-RES-RC, CON-RES, CON, ...).
        $segments = explode('-', $prefix);
        for ($take = count($segments); $take >= 1; $take--) {
            $candidate = implode('-', array_slice($segments, 0, $take));
            if (!isset($ranges[$candidate])) {
                continue;
            }
            foreach ($ranges[$candidate] as $range) {
                if ($year >= (int) $range['from'] && $year <= (int) $range['to']) {
                    return ['zone' => $range['zone'], 'registry' => $range['registry']];
                }
            }
        }

        return null;
    }

    /**
     * Split "PREFIX-YYYY-..." into [prefix, year]. Returns null if no 4-digit
     * year segment is present.
     *
     * @return array{0:string,1:int}|null
     */
    public function parse(string $fileNumber): ?array
    {
        $normalized = strtoupper(trim($fileNumber));
        // Strip a trailing temp marker like "(T)".
        $normalized = preg_replace('/\s*\(\s*T\s*\)\s*$/', '', $normalized);

        if (preg_match('/^([A-Z][A-Z\-]*?)-(\d{4})(?:\-|$)/', $normalized, $m)) {
            return [$m[1], (int) $m[2]];
        }

        return null;
    }

    /**
     * Public rack/shelf lookup for a file number — its assigned home shelf,
     * independent of whether the file is currently in transit. Resolves the
     * indexing row itself for the fallback path.
     */
    public function rackShelfFor(string $fileNumber): ?string
    {
        $indexing = $this->findIndexing($this->variants($fileNumber));
        return $this->getRackShelf($fileNumber, $indexing);
    }

    /**
     * The related counterpart file number stored on the indexing row.
     *
     * KANGIS files carry their land file number in related_fileno (and the
     * backfilled land files carry their KANGIS number), so this reads back the
     * "other" number in the pair. Shared by web Quick Search and mobile File
     * Search so both can render "KANGIS FileNo (Land FileNo)" when a KANGIS
     * number is searched — and "Land FileNo (KANGIS FileNo)" when the land
     * number is searched (the same pairing shown from either direction).
     *
     * Returns null when there is no indexing row or no distinct related number,
     * so callers fall back to the plain file number.
     */
    public function linkedFileNumber(string $fileNumber, ?FileIndexing $indexing): ?string
    {
        return $this->firstRelatedFileno($indexing, $fileNumber);
    }

    /**
     * All related file numbers attached to an indexing record, with each indexed
     * file's title where it is known.  Quick Search uses this instead of showing
     * only the first KANGIS/Land counterpart, so officers do not lose the rest of
     * a file's history when a record has multiple links.
     *
     * @return array<int, array{file_number:string,file_title:?string}>
     */
    public function relatedFilesWithTitles(?FileIndexing $indexing, string $exclude = ''): array
    {
        if (!$indexing) {
            return [];
        }

        $raw = trim((string) ($indexing->related_fileno ?? ''));
        if ($raw === '') {
            return [];
        }

        $items = json_decode($raw, true);
        if (!is_array($items)) {
            // Legacy records stored one number as plain text. A few backfills used
            // commas, so accept that harmless variant too.
            $items = str_contains($raw, ',') ? explode(',', $raw) : [$raw];
        }

        $excludeKey = strtoupper(trim($exclude));
        $numbers = collect($items)
            ->map(fn ($number) => trim((string) $number))
            ->filter(fn ($number) => $number !== '' && strtoupper($number) !== $excludeKey)
            ->unique(fn ($number) => strtoupper($number))
            ->values();

        if ($numbers->isEmpty()) {
            return [];
        }

        $titles = FileIndexing::query()
            ->whereIn('file_number', $numbers->all())
            ->get(['file_number', 'file_title'])
            ->mapWithKeys(fn ($row) => [strtoupper(trim((string) $row->file_number)) => trim((string) $row->file_title) ?: null]);

        $npf = $this->npfPairs(array_merge([(string) $indexing->file_number], $numbers->all()));

        return $numbers
            ->map(function ($number) use ($titles, $npf, $indexing) {
                // Answered No ("not in the file") with this record: NPF when the related
                // file was never indexed, "Physical File Indexed" when it was.
                $category = $npf[RelatedFileSightings::pairKey((string) $indexing->file_number, $number)] ?? null;

                return [
                    'file_number' => $number,
                    'file_title' => $titles->get(strtoupper($number)),
                    'npf' => $category === RelatedFileSightings::NOT_IN_FILE,
                    'sighting' => $category,
                    'sighting_label' => $category ? RelatedFileSightings::CATEGORY_LABELS[$category] : null,
                ];
            })
            ->all();
    }

    /**
     * NPF (No Physical File) pairs among these file numbers, from the File Indexing
     * "Related File (Physical File is Sighted)" answer. An NPF pair is not "kept inside"
     * each other, so the KANGIS / Land container lookups below skip it. Unanswered pairs
     * (indexed before the answer existed) keep the old behaviour.
     *
     * @return array<string, true>
     */
    protected function npfPairs(array $fileNumbers): array
    {
        return app(RelatedFileSightings::class)->npfPairs($fileNumbers);
    }

    /**
     * KANGIS file(s) a land file is kept inside, each resolved to where it is now.
     *
     * A land file usually sits physically inside its KANGIS file, so the KANGIS
     * file's location is the land file's real location. The link is usually stored
     * on the KANGIS side (its related_fileno lists the land number); a few land
     * rows carry it the other way, so both directions are read. A KANGIS file
     * searched directly has no container. Read-only: nothing is persisted.
     *
     * @return array<int, array{file_number:string, file_title:?string, registry:?string, status:string, current_location:?string, rack_shelf:?string, is_in_transit:bool, has_tracker:bool, receiving_officer_name:?string}>
     */
    public function kangisContainersFor(string $fileNumber, ?FileIndexing $indexing): array
    {
        if ($indexing && $this->isKangisIndexing($indexing)) {
            return [];
        }
        // An ST file stays in the ST Registry even when its land file is a KANGIS file.
        if ($this->isStFileNumber($fileNumber)) {
            return [];
        }

        $key     = strtoupper(trim($fileNumber));
        $numbers = $this->kangisContainerNumbers([$fileNumber])[$key] ?? [];

        // 181 land numbers sit in two KANGIS files; none in more than a handful. A KANGIS
        // Block land file holds them all by design (RES-2014-241 has 6), so it lists every
        // one - the cap hid the sixth (user, 2026-11-17).
        $limit = 5;
        if (count($numbers) > $limit && FileIndexing::query()->where('file_number', trim($fileNumber))
            ->where('allow_multiple_kangis', 1)->exists()) {
            $limit = count($numbers);
        }

        return $this->describeLinkedFiles(array_slice($numbers, 0, $limit), 'KANGIS Registry');
    }

    /**
     * The reverse of kangisContainersFor(): the land file(s) kept inside a KANGIS
     * file, each resolved to where it is now. Read from the KANGIS row's own
     * related_fileno and from land rows that list the KANGIS number. Empty for a
     * file that is not a KANGIS file. Read-only.
     *
     * @return array<int, array{file_number:string, file_title:?string, registry:?string, status:string, current_location:?string, rack_shelf:?string, is_in_transit:bool, has_tracker:bool, receiving_officer_name:?string}>
     */
    public function landFilesFor(string $fileNumber, ?FileIndexing $indexing): array
    {
        if (!$indexing || !$this->isKangisIndexing($indexing)) {
            return [];
        }

        $self    = strtoupper(trim($fileNumber));
        $numbers = [];
        $add = function ($number) use (&$numbers, $self) {
            $number = trim((string) $number);
            $key    = strtoupper($number);
            // An ST file made from this KANGIS file is not a land file kept in it (see stFilesFor).
            if ($number !== '' && $key !== $self && !isset($numbers[$key]) && !$this->isStFileNumber($number)) {
                $numbers[$key] = $number;
            }
        };

        // 1. The KANGIS row's own related_fileno (the usual direction).
        foreach ($this->relatedEntries($indexing->related_fileno) as $entry) {
            $add($entry);
        }

        // 2. Non-KANGIS rows that list this KANGIS number.
        $reverse = FileIndexing::query()
            ->where('related_fileno', 'like', '%' . $this->escapeLike($self) . '%')
            ->orderBy('id')
            ->get(['file_number', 'related_fileno', 'general_registry', 'physical_registry']);
        foreach ($reverse as $row) {
            if ($this->isKangisIndexing($row)) {
                continue;
            }
            foreach ($this->relatedEntries($row->related_fileno) as $entry) {
                if (strtoupper($entry) === $self) {
                    $add($row->file_number);
                }
            }
        }

        // Answered No (not in this file; NPF or indexed on its own): not kept inside it, so
        // the land file is shown where it really is, never referred to the KANGIS file.
        $npf = $this->npfPairs(array_merge([$self], array_values($numbers)));
        $numbers = array_filter($numbers, fn ($n) => !isset($npf[RelatedFileSightings::pairKey($self, $n)]));

        if (!$numbers) {
            return [];
        }

        // Another KANGIS file listed alongside is not a land file.
        $kangisKeys = FileIndexing::query()
            ->whereIn('file_number', array_values($numbers))
            ->where(fn ($q) => $q->where('general_registry', 'like', '%KANGIS%')
                ->orWhere('physical_registry', 'like', '%KANGIS%'))
            ->pluck('file_number')
            ->map(fn ($n) => strtoupper(trim((string) $n)))
            ->all();
        $land = array_values(array_diff_key($numbers, array_flip($kangisKeys)));

        return $this->describeLinkedFiles(array_slice($land, 0, 5), null);
    }

    /**
     * Batch form of kangisContainersFor(), for a page of file numbers (File Tracker
     * log cards). Same links, same NPF exclusions; a number that is itself a KANGIS
     * file gets none. Keyed by the upper-cased file number; numbers with no KANGIS
     * file are absent. Read-only.
     *
     * @param  array<int,string>  $fileNumbers
     * @return array<string, array<int, array>>
     */
    public function kangisContainersForMany(array $fileNumbers): array
    {
        $map = $this->kangisContainerNumbers($fileNumbers);
        if (!$map) {
            return [];
        }

        $selfKangis = FileIndexing::query()
            ->whereIn('file_number', array_keys($map))
            ->where(fn ($q) => $q->where('general_registry', 'like', '%KANGIS%')
                ->orWhere('physical_registry', 'like', '%KANGIS%'))
            ->pluck('file_number')
            ->map(fn ($n) => strtoupper(trim((string) $n)))
            ->flip();

        $out = [];
        foreach ($map as $key => $numbers) {
            if (!$selfKangis->has($key) && !$this->isStFileNumber($key)) {
                $out[$key] = $this->describeLinkedFiles(array_slice($numbers, 0, 5), 'KANGIS Registry');
            }
        }

        return $out;
    }

    /**
     * The block a file belongs to (Land Block or KANGIS Block), for the "Files in this
     * Block" card on Quick Search (user, 2026-11-17). Same list as the block's tracking
     * sheet (BlockTrackingGroup). A KANGIS block's files are separate jackets, so each is
     * resolved to where it is now - all of them, no 5-file cap. A Land Block is one
     * physical file: its entries carry holder and plot only. Read-only; null when the
     * file is not in a block.
     */
    public function blockFilesFor(string $fileNumber): ?array
    {
        $group = app(\App\Services\FileIndexing\BlockTrackingGroup::class)->forFileNumber($fileNumber);
        if (!$group || empty($group['files'])) {
            return null;
        }

        $self = \App\Services\FileIndexing\KangisBlockIndexing::key($fileNumber);
        $where = [];
        if ($group['type'] === 'kangis') {
            $others = [];
            foreach ($group['files'] as $f) {
                $k = \App\Services\FileIndexing\KangisBlockIndexing::key($f['file_number'] ?? '');
                if ($k !== '' && $k !== $self) {
                    $others[$k] = $f['file_number'];
                }
            }
            foreach ($this->describeLinkedFiles(array_values($others), null) as $d) {
                $where[\App\Services\FileIndexing\KangisBlockIndexing::key($d['file_number'])] = $d;
            }
        }

        $group['files'] = array_map(function ($f) use ($self, $where) {
            $k = \App\Services\FileIndexing\KangisBlockIndexing::key($f['file_number'] ?? '');
            $d = $where[$k] ?? null;

            return $f + [
                'is_self'                => $k === $self,
                'status'                 => $d['status'] ?? null,
                'registry'               => $d['registry'] ?? null,
                'current_location'       => $d['current_location'] ?? null,
                'rack_shelf'             => $d['rack_shelf'] ?? null,
                'is_in_transit'          => $d['is_in_transit'] ?? false,
                'receiving_officer_name' => $d['receiving_officer_name'] ?? null,
            ];
        }, $group['files']);

        return $group;
    }

    /**
     * Resolve each linked file number to where it is now, for the KANGIS / Land
     * panels on Quick Search. Restores the caller's duplicate flag, which
     * resolve() overwrites.
     */
    protected function describeLinkedFiles(array $numbers, ?string $defaultRegistry): array
    {
        if (!$numbers) {
            return [];
        }

        $savedFlag = $this->currentDuplicateFlag;
        $files = [];
        foreach ($numbers as $number) {
            $r       = $this->resolve($number);
            $tracker = $r['tracker'] ?? null;
            $files[] = [
                'file_number'            => $number,
                'file_title'             => trim((string) ($r['indexing']->file_title ?? '')) ?: null,
                'registry'               => trim((string) ($r['indexing']->physical_registry ?? '')) ?: ($r['registry'] ?? $defaultRegistry),
                'status'                 => $r['status'],
                'current_location'       => $r['current_location'],
                'rack_shelf'             => $r['rack_shelf'],
                'is_in_transit'          => $r['status'] === self::STATUS_IN_TRANSIT,
                'has_tracker'            => $tracker !== null,
                'receiving_officer_name' => $tracker->receiving_officer_name ?? null,
            ];
        }
        $this->currentDuplicateFlag = $savedFlag;

        return $files;
    }

    /**
     * Batch form of the KANGIS link lookup: for each land file number, the KANGIS
     * file numbers it is linked to (either direction). Keyed by the upper-cased
     * land number; numbers with no KANGIS link are absent.
     *
     * @param  array<int,string>  $fileNumbers
     * @return array<string, array<int,string>>
     */
    public function kangisContainerNumbers(array $fileNumbers): array
    {
        $wanted = collect($fileNumbers)
            ->map(fn ($n) => strtoupper(trim((string) $n)))
            ->filter()
            ->unique()
            ->values();
        if ($wanted->isEmpty()) {
            return [];
        }

        $found = [];
        $add = function (string $land, string $kangis) use (&$found) {
            $kangis = trim($kangis);
            if ($kangis === '') {
                return;
            }
            $found[$land] ??= [];
            foreach ($found[$land] as $existing) {
                if (strcasecmp($existing, $kangis) === 0) {
                    return;
                }
            }
            $found[$land][] = $kangis;
        };

        // 1. KANGIS rows that list the land number in their related_fileno. LIKE
        //    narrows the scan; the exact match is made on the parsed entries.
        $reverse = FileIndexing::query()
            ->where(fn ($q) => $q->where('general_registry', 'like', '%KANGIS%')
                ->orWhere('physical_registry', 'like', '%KANGIS%'))
            ->where(function ($q) use ($wanted) {
                foreach ($wanted as $number) {
                    $q->orWhere('related_fileno', 'like', '%' . $this->escapeLike($number) . '%');
                }
            })
            ->orderBy('id')
            ->get(['file_number', 'related_fileno']);

        foreach ($reverse as $row) {
            foreach ($this->relatedEntries($row->related_fileno) as $entry) {
                $entryKey = strtoupper($entry);
                if ($wanted->contains($entryKey)) {
                    $add($entryKey, (string) $row->file_number);
                }
            }
        }

        // 2. Land rows that list a KANGIS number in their own related_fileno.
        $forward = FileIndexing::query()
            ->whereIn('file_number', $wanted->all())
            ->whereNotNull('related_fileno')
            ->get(['file_number', 'related_fileno']);

        $forwardPairs = [];
        foreach ($forward as $row) {
            foreach ($this->relatedEntries($row->related_fileno) as $entry) {
                $forwardPairs[] = [strtoupper(trim((string) $row->file_number)), $entry];
            }
        }

        if ($forwardPairs) {
            $kangisRows = FileIndexing::query()
                ->whereIn('file_number', array_values(array_unique(array_column($forwardPairs, 1))))
                ->where(fn ($q) => $q->where('general_registry', 'like', '%KANGIS%')
                    ->orWhere('physical_registry', 'like', '%KANGIS%'))
                ->pluck('file_number')
                ->mapWithKeys(fn ($n) => [strtoupper(trim((string) $n)) => trim((string) $n)]);

            foreach ($forwardPairs as [$land, $entry]) {
                if ($kangisRows->has(strtoupper($entry))) {
                    $add($land, $kangisRows->get(strtoupper($entry)));
                }
            }
        }

        // Answered No (not in that KANGIS file; NPF or indexed on its own): not kept inside it,
        // so the requester is shown the land file's own location, not the KANGIS Registry.
        if ($found) {
            $npf = $this->npfPairs(array_merge(array_keys($found), ...array_values($found)));
            foreach ($found as $land => $kangisFiles) {
                $kept = array_values(array_filter($kangisFiles, fn ($k) => !isset($npf[RelatedFileSightings::pairKey($land, $k)])));
                if ($kept) {
                    $found[$land] = $kept;
                } else {
                    unset($found[$land]);
                }
            }
        }

        return $found;
    }

    /**
     * The ST primary file(s) made from this land file, each resolved to where it is
     * now. Once a land file has an ST file it is kept in the ST Registry, so Quick
     * Search sends its request there. Read from st_file_numbers (PRIMARY rows whose
     * fileno / mls_fileno is the land number). Empty for an ST number. Read-only.
     *
     * @return array<int, array{file_number:string, file_title:?string, registry:?string, status:string, current_location:?string, rack_shelf:?string, is_in_transit:bool, has_tracker:bool, receiving_officer_name:?string}>
     */
    public function stFilesFor(string $fileNumber): array
    {
        $fileNumber = trim($fileNumber);
        if ($fileNumber === '' || $this->isStFileNumber($fileNumber)) {
            return [];
        }

        $numbers = DB::connection('sqlsrv')->table('st_file_numbers')
            ->where('file_no_type', 'PRIMARY')
            ->whereIn('status', ['ACTIVE', 'USED'])
            ->where('np_fileno', 'like', 'ST-%')
            ->where(fn ($q) => $q->where('fileno', $fileNumber)->orWhere('mls_fileno', $fileNumber))
            ->orderBy('id')
            ->pluck('np_fileno')
            ->map(fn ($n) => trim((string) $n))
            ->unique(fn ($n) => strtoupper($n))
            ->values()
            ->all();

        return $this->describeLinkedFiles(array_slice($numbers, 0, 5), 'ST Registry');
    }

    /**
     * The reverse of stFilesFor(): the land file an ST primary was made from, each
     * resolved to where it is now. Read from the PRIMARY st_file_numbers row
     * (mls_fileno, else fileno; whichever is not an ST number). Empty for a unit and
     * for a non-ST number. Read-only.
     *
     * @return array<int, array{file_number:string, file_title:?string, registry:?string, status:string, current_location:?string, rack_shelf:?string, is_in_transit:bool, has_tracker:bool, receiving_officer_name:?string}>
     */
    public function stLandFilesFor(string $fileNumber): array
    {
        $fileNumber = trim($fileNumber);
        if (!$this->isStFileNumber($fileNumber)) {
            return [];
        }

        $numbers = [];
        $rows = DB::connection('sqlsrv')->table('st_file_numbers')
            ->where('file_no_type', 'PRIMARY')
            ->whereIn('status', ['ACTIVE', 'USED'])
            ->where('np_fileno', $fileNumber)
            ->orderBy('id')
            ->get(['fileno', 'mls_fileno']);
        foreach ($rows as $row) {
            foreach ([$row->mls_fileno, $row->fileno] as $candidate) {
                $candidate = trim((string) $candidate);
                if ($candidate !== '' && !$this->isStFileNumber($candidate)) {
                    $numbers[strtoupper($candidate)] = $candidate;
                    break;
                }
            }
        }

        return $this->describeLinkedFiles(array_slice(array_values($numbers), 0, 5), null);
    }

    /** ST primary or unit file number (ST-RES-2026-10, ST-RES-2026-9-004). */
    public function isStFileNumber(string $fileNumber): bool
    {
        return (bool) preg_match('/^ST[-\/ ]/i', trim($fileNumber));
    }

    /**
     * Which monitor a File Request for this file goes to:
     *  - 'KANGIS' (KANGIS Registry Monitor, user 2026-11-23): a KANGIS file, or a land file kept inside one;
     *  - 'ARCHIVE': an archive-range number (user, 2026-11-20);
     *  - 'SCB' (Registry Monitor): everything else.
     * The ST Registry wins over KANGIS (an ST file, or a land / KANGIS file that has an ST file), as on Quick Search.
     */
    public function searchDeskFor(string $fileNumber, ?FileIndexing $indexing = null): string
    {
        $fileNumber = trim($fileNumber);
        try {
            if ($fileNumber !== '' && !$this->isStFileNumber($fileNumber)) {
                $indexing = $indexing ?: FileIndexing::where('file_number', $fileNumber)
                    ->where(fn ($q) => $q->whereNull('is_deleted')->orWhere('is_deleted', 0))->first();
                // Only whether a KANGIS file holds it (the numbers, not where each one is now: that is slow).
                $kangis = $this->isKangisFileNumber($fileNumber) || ($indexing && $this->isKangisIndexing($indexing))
                    || !empty($this->kangisContainerNumbers([$fileNumber])[strtoupper($fileNumber)]);
                // ST wins: a KANGIS (or land) file that has an ST file goes to the ST Registry wording, Registry Monitor.
                if ($kangis && !$this->stFilesFor($fileNumber)) {
                    return 'KANGIS';
                }
            }
        } catch (\Throwable $e) {
            report($e);   // fall back to the range rule
        }

        return (($this->matchRange($fileNumber)['zone'] ?? null) === 'archive') ? 'ARCHIVE' : 'SCB';
    }

    /** A KANGIS file number (KNML / MLKN / MNKL / KNGP / KN + digits), as Quick Search reads them. */
    public function isKangisFileNumber(string $fileNumber): bool
    {
        return (bool) preg_match('/^(KNML|MLKN|MNKL|KNGP|KN\s*\d)/i', trim($fileNumber));
    }

    /** True when the indexing row belongs to the KANGIS registry. */
    public function isKangisIndexing(FileIndexing $indexing): bool
    {
        return stripos((string) $indexing->general_registry, 'KANGIS') !== false
            || stripos((string) $indexing->physical_registry, 'KANGIS') !== false;
    }

    /**
     * Entries of a related_fileno value: a JSON array string, or legacy plain
     * text (one number, or a comma list).
     *
     * @return array<int,string>
     */
    protected function relatedEntries($raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [];
        }
        $items = json_decode($raw, true);
        if (!is_array($items)) {
            $items = str_contains($raw, ',') ? explode(',', $raw) : [$raw];
        }

        return array_values(array_filter(array_map(fn ($i) => trim((string) $i), $items), fn ($i) => $i !== ''));
    }

    /** Escape SQL Server LIKE wildcards in a literal. */
    protected function escapeLike(string $value): string
    {
        return str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $value);
    }

    /**
     * First distinct related file number on the indexing row's related_fileno
     * column — a JSON array string like ["RES-1982-1302"], or a plain file
     * number. Skips any entry equal to the searched number. Null when none.
     */
    protected function firstRelatedFileno(?FileIndexing $indexing, string $exclude = ''): ?string
    {
        if (!$indexing) {
            return null;
        }

        $raw = trim((string) ($indexing->related_fileno ?? ''));
        if ($raw === '') {
            return null;
        }

        $items = json_decode($raw, true);
        if (!is_array($items)) {
            $items = [$raw];
        }

        $excludeKey = strtoupper(trim($exclude));
        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item === '' || strtoupper($item) === $excludeKey) {
                continue;
            }
            return $item;
        }

        return null;
    }

    // ───────────────────────────── helpers ─────────────────────────────

    protected function result(string $fileNumber, string $status, array $extra): array
    {
        $base = [
            'file_number'      => $fileNumber,
            'status'           => $status,
            'registry'         => null,
            'zone'             => null,
            'current_location' => null,
            'rack_shelf'       => null,
            'file_tracker_id'  => null,
            'tracker'          => null,
            'indexing'         => null,
            'next_action'      => '',
            'slip_variant'     => null,
            'can_send_fr'      => false,
            'can_log'          => false,
            'is_blind'         => false,
            'manual'           => false,
            'duplicate_flag'   => $this->currentDuplicateFlag,
            // Temporary file — the searched number carries the "(T)" suffix. Such a
            // file is a standalone record (see variants()); the UI badges it.
            'is_temp_file'     => (bool) preg_match('/\(\s*T\s*\)\s*$/i', trim($fileNumber)),
            'is_missing_file'  => false,
            // Default In-process In-transit Tracking: the file is at the File
            // Commissioning Office purely because it was commissioned in KLAES and
            // has not been tracked yet (no real movement recorded).
            'is_diit'          => false,
            'superseded_by'    => null,
            'superseded_reason' => null,
            // Holder-duration fields — only populated on the IN_TRANSIT outcome.
            'held_since'           => null,
            'days_with_holder'     => null,
            'duration_with_holder' => null,
        ];

        $merged = array_merge($base, $extra);

        // Fill in registry/location defaults from indexing when not provided.
        if (($merged['registry'] ?? null) === null && isset($merged['indexing']) && $merged['indexing'] instanceof FileIndexing) {
            $fallback = $this->indexingRegistry($merged['indexing']);
            if ($fallback) {
                $merged['registry'] = $fallback;
                if (($merged['current_location'] ?? null) === null) {
                    $merged['current_location'] = $fallback;
                }
            }
        }

        // Always surface the file's home Rack/Shelf when one exists, on EVERY
        // outcome — not just the archive branches that resolve it inline. This is
        // the assigned shelf, independent of whether the file is currently logged
        // out (IN_TRANSIT), so the UI can show "Rack/Shelf" right after Registry
        // for every file number that has one. Cached per request, so cheap.
        if (empty($merged['rack_shelf'])) {
            $indexingRow = ($merged['indexing'] ?? null) instanceof FileIndexing ? $merged['indexing'] : null;
            $merged['rack_shelf'] = $this->getRackShelf($fileNumber, $indexingRow);
        }

        // Check if this file number exists in the missing_files table (marked as
        // missing/not-yet-found). When it does, the status is overridden to MISSING_FILE,
        // and the "Send Blind Request to Registry Monitor" button changes to
        // "Send Blind Request to the Original Registry" instead,
        // and the record saves without sending the request to the SCB.
        $merged['is_missing_file'] = $this->hasOpenMissingReport($fileNumber);

        // Override status when the file is confirmed missing — SCB already searched and
        // could not find it. This takes precedence over the resolver's inferred status
        // (IN_ARCHIVE, FILE_NOT_FOUND, etc.) so the UI shows "Missing File" consistently.
        //
        // EXCEPTION: a physically logged-out file (IN_TRANSIT) is ground truth — its
        // location is known via the File Tracker, so it is NOT actually missing even if a
        // stale missing_files record exists (e.g. it was reported missing, then found and
        // logged out, or logged out first and reported missing by mistake). Keep the
        // IN_TRANSIT outcome so Quick Search displays where the file is and the action
        // routes the requester to that location, not the SCB/blind-request flow.
        if ($merged['is_missing_file'] && $merged['status'] !== self::STATUS_IN_TRANSIT) {
            $merged['status'] = self::STATUS_MISSING_FILE;
            // Merge in the action meta for MISSING_FILE so next_action etc. are correct.
            $meta = $this->actionMetaFor(self::STATUS_MISSING_FILE);
            foreach ($meta as $k => $v) {
                $merged[$k] = $v;
            }
        }

        // Which monitor searches for this file: an archive-range number goes to the
        // Archive Monitor, everything else to the Registry Monitor (user, 2026-11-20; see
        // FileSearchRequest::deskForFile). The action names that monitor.
        // KANGIS files, and land files kept inside one, go to the KANGIS Registry Monitor
        // (user, 2026-11-23); see searchDeskFor().
        $merged['search_desk'] = $this->searchDeskFor($fileNumber, ($merged['indexing'] ?? null) instanceof FileIndexing ? $merged['indexing'] : null);
        if ($merged['search_desk'] !== 'SCB' && is_string($merged['next_action'])) {
            $name = $merged['search_desk'] === 'KANGIS' ? 'KANGIS Registry Monitor' : 'Archive Monitor';
            $merged['next_action'] = str_replace(
                ['Registry Monitor', 'Awaiting SCB feedback'],
                [$name, "Awaiting {$name} feedback"],
                $merged['next_action']
            );
        }

        return $merged;
    }

    /** The file number has a missing_files report not yet marked Found. Fails open (false) on error. */
    protected function hasOpenMissingReport(string $fileNumber): bool
    {
        try {
            if (Schema::connection('sqlsrv')->hasTable('missing_files')) {
                return DB::connection('sqlsrv')
                    ->table('missing_files')
                    ->where('file_number', $fileNumber)
                    ->where('status', '!=', MissingFile::STATUS_FOUND)
                    ->exists();
            }
        } catch (\Throwable $e) {
            // Fail open — treat as not in missing_files if the table is missing.
        }

        return false;
    }

    /**
     * If any variant of the file number was genuinely decommissioned/superseded by a land
     * transaction, return ['successor' => ?string, 'reason' => ?string]; otherwise null.
     * false_decommissioning = 1 rows are Title-Status flags, not real decommissions.
     */
    protected function supersededInfoFor(array $variants): ?array
    {
        $variants = array_values(array_filter(array_map('trim', $variants), fn($v) => $v !== ''));
        if (empty($variants)) {
            return null;
        }

        try {
            if (!Schema::connection('sqlsrv')->hasTable('decommissioned_files')) {
                return null;
            }

            $hasSuccessor = Schema::connection('sqlsrv')->hasColumn('decommissioned_files', 'successor_file_no');

            $query = DB::connection('sqlsrv')->table('decommissioned_files')
                ->where(function ($q) use ($variants) {
                    $q->whereIn('file_no', $variants)->orWhereIn('mls_file_no', $variants);
                });

            if (Schema::connection('sqlsrv')->hasColumn('decommissioned_files', 'false_decommissioning')) {
                $query->where(function ($q) {
                    $q->where('false_decommissioning', '<>', \App\Support\DecommissionScope::FALSE_DECOMMISSIONING)->orWhereNull('false_decommissioning');
                });
            }

            $row = $query->orderByDesc('id')->first();
            if (!$row) {
                return null;
            }

            $successor = $hasSuccessor ? ($row->successor_file_no ?: null) : null;
            $reason = $row->decommissioning_reason ?? null;

            // Legacy fallback: many older reasons embed the successor at the end
            // (e.g. "Plot Merger to CON-COM-2023-197" or "... → CON-COM-2023-197").
            if (!$successor && $reason && preg_match('/(?:to|→|->)\s*([A-Z0-9\/\-]+)\s*$/i', $reason, $m)) {
                $successor = $m[1];
            }

            return ['successor' => $successor, 'reason' => $reason];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Derive a registry/location label from the indexing row.
     */
    protected function indexingRegistry(?FileIndexing $indexing): ?string
    {
        if (!$indexing) {
            return null;
        }

        $candidates = [
            trim((string) ($indexing->physical_registry ?? '')),
            trim((string) ($indexing->registry ?? '')),
            trim((string) ($indexing->general_registry ?? '')),
        ];

        foreach ($candidates as $value) {
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * True when the file is flagged as under DCIV investigation (dciv_status=1)
     * — i.e. it was linked as a related file on a DCIV record via
     * master_dciv_links (see DcivGenerationController::store()).
     */
    protected function isDcivFile(?FileIndexing $indexing): bool
    {
        return (bool) $indexing && (int) ($indexing->dciv_status ?? 0) === 1;
    }

    /**
     * Full "Under Investigation" payload for the Quick Search / mobile File
     * Search result card. A file is under DCIV investigation two ways:
     *   (a) it's a related file flagged dciv_status=1 on its own indexing row
     *       (linked to a DCIV master via master_dciv_links), or
     *   (b) it IS the DCIV master record itself — either its own registry is
     *       the DCIV Registry, or it has related files linked to it. The
     *       master's own indexing row is never stamped with dciv_status/
     *       dciv_reason (only the related files are), so its reason is looked
     *       up from dciv_file_no instead.
     * Shared by web Quick Search and mobile File Search so both show the same
     * red badge + reason for the same file.
     *
     * @return array{status:bool, fileno:?string, reason:?string, related_files:array}
     */
    public function dcivInfoFor(string $fileNumber, ?FileIndexing $indexing, ?string $registry): array
    {
        $relatedFiles = \App\Models\MasterDcivLink::whereRaw(
                'UPPER(LTRIM(RTRIM(dciv_file_number))) = ?', [strtoupper(trim($fileNumber))]
            )
            ->orderBy('id')
            ->get(['related_file_number', 'related_file_title', 'related_file_type', 'dciv_reason']);

        // A related file's dciv_status/dciv_reason are normally stamped onto its own
        // file_indexings row when it's linked — but an unindexed related file (Pending
        // / Not Indexed) has no such row to stamp, so isDcivFile($indexing) alone would
        // miss it. Fall back to looking the file up directly in master_dciv_links by
        // its own number, so searching the related file shows "Under Investigation"
        // the same way searching the DCIV master does.
        $ownLinkAsRelated = $this->isDcivFile($indexing)
            ? null
            : \App\Models\MasterDcivLink::whereRaw(
                'UPPER(LTRIM(RTRIM(related_file_number))) = ?', [strtoupper(trim($fileNumber))]
            )->first(['dciv_file_number', 'dciv_reason']);

        $flaggedAsRelated = $this->isDcivFile($indexing) || (bool) $ownLinkAsRelated;
        $isMaster = $relatedFiles->isNotEmpty() || (is_string($registry) && stripos($registry, 'DCIV') !== false);

        $reason = $indexing?->dciv_reason
            ?: optional($relatedFiles->first())?->dciv_reason
            ?: $ownLinkAsRelated?->dciv_reason
            ?: ($isMaster
                ? \App\Models\DcivFileNo::whereRaw(
                    'UPPER(LTRIM(RTRIM(full_file_number))) = ?', [strtoupper(trim($fileNumber))]
                )->where(function ($q) {
                    $q->where('is_deleted', 0)->orWhereNull('is_deleted');
                })->value('dciv_reason')
                : null);

        return [
            'status'        => $flaggedAsRelated || $isMaster,
            'fileno'        => $indexing?->dciv_fileno ?: $ownLinkAsRelated?->dciv_file_number,
            'reason'        => $reason,
            'related_files' => $relatedFiles
                ->map(fn ($r) => $r->only(['related_file_number', 'related_file_title', 'related_file_type']))
                ->toArray(),
        ];
    }

    /** Source tags saved with a request so the exact physical file is identifiable. */
    public const SOURCE_INDEXED   = 'file_indexings';
    public const SOURCE_DUPLICATE = 'duplicate_fileno';

    /**
     * Every physical file registered under the searched number, but ONLY when the
     * number exists in BOTH file_indexings and duplicate_fileno. In that case the
     * front desk cannot act on the number alone — two different physical files
     * carry it — so Quick Search lists the matches and makes the user pick one
     * before the request can be sent to the Director Land.
     *
     * Returns an empty array whenever the number is in just one of the tables, so
     * a file with no duplicate keeps the existing workflow untouched.
     *
     * A TEMP FILES registration is deliberately excluded (`directs_to_land` is
     * false for it): a temporary file is a record in its own right with no
     * duplication to resolve, and it keeps the normal SCB search — the same
     * exception duplicateCategoryMeta() already makes for the badge.
     *
     * @param  array  $result  a resolved result from resolve()
     * @return array<int,array{record_id:int,source:string,source_label:string,file_number:string,holder:?string,registry:?string,rack_shelf:?string,current_location:?string,status:?string,status_label:string,is_resolved:bool}>
     */
    public function duplicateCandidates(array $result): array
    {
        $flag = $result['duplicate_flag'] ?? null;
        if (! $flag || empty($flag['directs_to_land'])) {
            return [];
        }

        $fileNumber = trim((string) ($result['file_number'] ?? ''));
        if ($fileNumber === '') {
            return [];
        }

        $query = $this->indexingQuery($this->variants($fileNumber));
        $indexed = $query === null ? collect() : $query->get();

        $duplicates = DB::connection('sqlsrv')
            ->table('duplicate_fileno')
            ->whereIn('file_number', $this->duplicateVariants($fileNumber))
            ->orderByDesc('id')
            ->get(['id', 'registry', 'file_number', 'file_title', 'plot_number', 'location', 'category', 'comment']);

        // "Exists in both tables" is the whole trigger. One side empty means there
        // is nothing to choose between.
        if ($indexed->isEmpty() || $duplicates->isEmpty()) {
            return [];
        }

        $resolvedId = $result['indexing']->id ?? null;
        $candidates = [];

        foreach ($indexed as $row) {
            // Only the row the resolver actually worked on carries a live location
            // and status; a second indexed row was never resolved, so report what
            // is on the row itself rather than borrowing the other file's status.
            $isResolved = $resolvedId !== null && (int) $row->id === (int) $resolvedId;

            $candidates[] = [
                'record_id'        => (int) $row->id,
                'source'           => self::SOURCE_INDEXED,
                'source_label'     => 'Indexed File',
                'file_number'      => trim((string) ($row->file_number ?: $fileNumber)),
                'holder'           => $this->candidateHolder($row->file_title ?? null, $row->owner_name ?? null),
                'registry'         => $this->registryLabel($isResolved ? ($result['registry'] ?? $row->registry) : $row->registry),
                'rack_shelf'       => $isResolved
                    ? ($result['rack_shelf'] ?? null)
                    : $this->getRackShelf((string) $row->file_number, $row),
                'current_location' => $isResolved ? ($result['current_location'] ?? null) : null,
                'status'           => $isResolved ? ($result['status'] ?? null) : null,
                'status_label'     => $isResolved
                    ? $this->statusLabel((string) ($result['status'] ?? ''))
                    : 'Indexed — location not resolved',
                'is_resolved'      => $isResolved,
            ];
        }

        foreach ($duplicates as $row) {
            // duplicate_fileno carries no tracker and no shelf column of its own:
            // its "status" IS the registration category, and its whereabouts are
            // the registry / location recorded against the entry.
            $meta = $this->duplicateCategoryMeta((string) ($row->category ?? ''));
            $registry = $this->registryLabel($row->registry ?? null);
            $where = array_values(array_filter([$registry, trim((string) ($row->location ?? '')) ?: null]));

            $candidates[] = [
                'record_id'        => (int) $row->id,
                'source'           => self::SOURCE_DUPLICATE,
                'source_label'     => 'Duplicate File',
                'file_number'      => trim((string) $row->file_number),
                'holder'           => $this->candidateHolder($row->file_title ?? null, null),
                'registry'         => $registry,
                // No shelf is recorded against a duplicate entry — the plot number
                // is the only physical identifier the register holds.
                'rack_shelf'       => trim((string) ($row->plot_number ?? '')) ?: null,
                'current_location' => $where ? implode(' — ', $where) : null,
                'status'           => $meta['category'] ?? null,
                'status_label'     => $meta['label'] ?? 'Duplicate File',
                'is_resolved'      => false,
            ];
        }

        return $candidates;
    }

    /** File title / holder name for a candidate row, whichever the table records. */
    protected function candidateHolder(?string $title, ?string $owner): ?string
    {
        return trim((string) ($title ?? '')) ?: (trim((string) ($owner ?? '')) ?: null);
    }

    /** "3" is a registry number, "KANGIS" is already a name — label only the former. */
    protected function registryLabel($registry): ?string
    {
        $registry = trim((string) ($registry ?? ''));
        if ($registry === '') {
            return null;
        }

        return ctype_digit($registry) ? "Registry {$registry}" : $registry;
    }

    /** Human label for a resolver status constant, for the candidate list. */
    protected function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_IN_TRANSIT   => 'In Transit',
            self::STATUS_IN_ARCHIVE   => 'In Archive',
            self::STATUS_PENDING_FILE => 'Not Indexed',
            '' => 'Unknown',
            default => ucwords(strtolower(str_replace('_', ' ', $status))),
        };
    }

    /**
     * Look up the file in duplicate_fileno and, if present, return a normalized
     * badge payload (category + display label + colour). Surfaced on every Quick
     * Search / mobile File Search result so the front desk can see at a glance
     * that the file is flagged as CofO-collected/ready, a duplicate, a temporary
     * file, or withdrawn/cancelled/revoked.
     *
     * @return array{category:string,label:string,color:string,comment:?string,registry:?string,file_title:?string,entries:array}|null
     */
    protected function duplicateFlagFor(array $variants): ?array
    {
        if (empty($variants)) {
            return null;
        }

        $rows = DB::connection('sqlsrv')
            ->table('duplicate_fileno')
            ->whereIn('file_number', $variants)
            ->orderByDesc('id')
            ->get(['file_number', 'file_title', 'category', 'comment', 'registry']);

        if ($rows->isEmpty()) {
            return null;
        }

        // Prefer the latest row that actually carries a category for the badge — but
        // still surface every matching row below so a genuinely duplicated file number
        // (multiple holders/titles registered under the same number) isn't collapsed
        // down to just one of them.
        $row = $rows->first(fn ($r) => !empty($r->category)) ?? $rows->first();

        if (empty($row->category)) {
            return null;
        }

        // The comment chip is only useful when it adds information beyond the category
        // itself (the import often copies the category into the comment column verbatim).
        $comment = trim((string) ($row->comment ?? ''));
        if ($comment === '' || strtoupper($comment) === strtoupper(trim((string) $row->category))) {
            $comment = null;
        }

        // All distinct (file_number, file_title) pairs registered under this file number —
        // lets the front end list every duplicate entry, not just the latest one.
        $entries = $rows
            ->map(fn ($r) => [
                'file_number' => trim((string) $r->file_number),
                'file_title'  => trim((string) ($r->file_title ?? '')) ?: null,
            ])
            ->unique(fn ($e) => strtoupper($e['file_number']) . '|' . strtoupper((string) $e['file_title']))
            ->values()
            ->toArray();

        return array_merge(
            $this->duplicateCategoryMeta($row->category),
            [
                'comment'    => $comment,
                'registry'   => $row->registry ?: null,
                'file_title' => trim((string) ($row->file_title ?? '')) ?: null,
                'entries'    => $entries,
            ]
        );
    }

    /**
     * Map a raw duplicate_fileno.category value to a display label + badge colour.
     *
     * `directs_to_land` controls whether a flagged file is pulled out of the normal
     * SCB search and instead re-directed to the Director Land (Land Department) to
     * resolve the duplication. Only genuine duplicates carry a duplication to
     * resolve — a Temporary File has none, so it follows the normal SCB workflow
     * (Send File Search Request) while still showing its "Temporary File" badge.
     */
    protected function duplicateCategoryMeta(string $category): array
    {
        $key = strtoupper(trim($category));

        return match ($key) {
            '[COFO_COLLECTED]' => ['category' => $category, 'label' => 'CofO Collected', 'color' => '#16a34a', 'directs_to_land' => true],
            '[COFO_READY]'     => ['category' => $category, 'label' => 'CofO Ready',     'color' => '#2563eb', 'directs_to_land' => true],
            'DUPLICATE FILES'  => ['category' => $category, 'label' => 'Duplicate File', 'color' => '#d97706', 'directs_to_land' => true],
            'TEMP FILES'       => ['category' => $category, 'label' => 'Temporary File', 'color' => '#7c3aed', 'directs_to_land' => false],
            'W/C/R FILES'      => ['category' => $category, 'label' => 'Withdrawn / Cancelled / Revoked', 'color' => '#dc2626', 'directs_to_land' => true],
            default            => ['category' => $category, 'label' => trim($category, '[]'), 'color' => '#475569', 'directs_to_land' => true],
        };
    }

    /**
     * Map a status to its next-action label, slip variant, and the available
     * actions (send FSR, log file, blind request). Used for manual/SCB-driven
     * statuses and by callers.
     *
     * A file routed to the DCIV Registry — either because that IS its own
     * registry, or because it is flagged dciv_status=1 (linked as a related
     * file on a DCIV investigation via master_dciv_links) — is searched by the
     * DCIV Director rather than the generic Registry Monitor pool, so the action
     * label reflects that instead.
     *
     * @return array{next_action:string, slip_variant:?string, can_send_fr:bool, can_log:bool, is_blind:bool}
     */
    public function actionMetaFor(string $status, ?string $registry = null, bool $isDciv = false): array
    {
        $base = ['next_action' => '', 'slip_variant' => null, 'can_send_fr' => false, 'can_log' => false, 'is_blind' => false];

        $isDciv = $isDciv || (is_string($registry) && stripos($registry, 'DCIV') !== false);
        $searcher = $isDciv ? 'DCIV Director' : 'Registry Monitor';

        return array_merge($base, match ($status) {
            self::STATUS_IN_TRANSIT =>
                ['next_action' => 'Print Tracking Confirmation Slip', 'slip_variant' => 'tracking_confirmation'],

            // Archive / Pool both require a physical confirmation before logging.
            self::STATUS_IN_ARCHIVE, self::STATUS_IN_POOL =>
                ['next_action' => "Send File Search Request to {$searcher}", 'can_send_fr' => true],

            // SCB replied FOUND -> log the file (no slip yet; not logged out).
            self::STATUS_IN_ARCHIVE_FOUND, self::STATUS_IN_POOL_FOUND =>
                ['next_action' => 'Log the file', 'can_log' => true],

            // SCB replied NOT FOUND -> refer to original registry.
            self::STATUS_IN_ARCHIVE_NOT_FOUND, self::STATUS_IN_POOL_NOT_FOUND =>
                ['next_action' => 'Refer to Original Registry', 'slip_variant' => 'refer_registry'],

            // Non-indexed file -> blind request.
            self::STATUS_PENDING_FILE =>
                ['next_action' => "Send Blind Request to {$searcher}", 'can_send_fr' => true, 'is_blind' => true],
            self::STATUS_BLIND_REQUEST_SENT =>
                ['next_action' => 'Awaiting SCB feedback', 'is_blind' => true],
            self::STATUS_BLIND_FOUND_INDEXED =>
                ['next_action' => 'Log the file', 'can_log' => true, 'is_blind' => true],
            self::STATUS_BLIND_FOUND_FOR_INDEXING =>
                ['next_action' => 'Ready for Indexing', 'is_blind' => true],

            self::STATUS_NOT_FOUND =>
                ['next_action' => 'Print Not With KLAES (NWK) Confirmation Slip', 'slip_variant' => 'missing'],

            // File is recorded in missing_files — SCB already searched and confirmed
            // missing. The next step is to send a request to the Original Registry.
            self::STATUS_MISSING_FILE =>
                ['next_action' => 'Request to Original Registry', 'can_send_fr' => true, 'is_blind' => true],

            // Indexed but outside any known registry range — send it to be
            // physically searched first. Only if reported Not Found does the
            // outcome (IN_ARCHIVE_NOT_FOUND) offer the Refer-to-Original-Registry slip.
            self::STATUS_REFER =>
                ['next_action' => "Send File Search Request to {$searcher}", 'can_send_fr' => true],

            default => [],
        });
    }

    /**
     * Combine a base location status (IN_ARCHIVE / IN_POOL_OFFICE / PENDING_FILE)
     * with an SCB found/not-found result into the outcome status.
     */
    public function combineScbOutcome(?string $resolvedStatus, bool $found): string
    {
        $isPool = $resolvedStatus === self::STATUS_IN_POOL;
        if ($found) {
            return $isPool ? self::STATUS_IN_POOL_FOUND : self::STATUS_IN_ARCHIVE_FOUND;
        }
        return $isPool ? self::STATUS_IN_POOL_NOT_FOUND : self::STATUS_IN_ARCHIVE_NOT_FOUND;
    }

    /**
     * True when a file-search request originated from the blind/not-indexed path.
     */
    public function isBlindRequestStatus(?string $resolvedStatus): bool
    {
        return in_array($resolvedStatus, [
            self::STATUS_PENDING_FILE,
            self::STATUS_BLIND_REQUEST_SENT,
            self::STATUS_BLIND_FOUND_INDEXED,
            self::STATUS_BLIND_FOUND_FOR_INDEXING,
        ], true);
    }

    protected function archiveLocation(?string $registry, ?string $rackShelf): string
    {
        $parts = array_filter([$registry, $rackShelf ? 'Rack/Shelf ' . $rackShelf : null]);
        return $parts ? implode(' — ', $parts) : ($registry ?? 'Digital Archive');
    }

    /**
     * Build file-number match variants (handles temp "(T)" suffix + casing).
     */
    protected function variants(string $fileNumber): array
    {
        // A temporary "(T)" file is a record in its own right — it has its own
        // indexing row (matched via temp_file_no), its own trackers and its own
        // shelf. Never fall back to the stripped base number: doing so made a
        // "(T)" search inherit the PARENT file's tracker/indexing, showing the
        // parent's In-Transit holder instead of acting as a standalone request.
        $candidates = [$fileNumber];

        $variants = [];
        foreach ($candidates as $candidate) {
            $variants[] = $candidate;
            $variants[] = strtoupper($candidate);
            $variants[] = strtolower($candidate);
        }

        return array_values(array_unique(array_filter($variants)));
    }

    /**
     * Build EXACT match variants for the duplicate_fileno lookup — casing only, with
     * the temp "(T)" suffix preserved (never stripped to the base). A temporary file
     * is a record in its own right, so it must only pick up a duplicate_fileno flag
     * registered against the "(T)" number itself.
     */
    protected function duplicateVariants(string $fileNumber): array
    {
        $fileNumber = trim($fileNumber);
        if ($fileNumber === '') {
            return [];
        }

        return array_values(array_unique(array_filter([
            $fileNumber,
            strtoupper($fileNumber),
            strtolower($fileNumber),
        ])));
    }

    protected function findIndexing(array $variants): ?FileIndexing
    {
        $query = $this->indexingQuery($variants);

        return $query === null ? null : $query->first();
    }

    /**
     * The file_indexings lookup shared by findIndexing() (which takes the newest
     * match) and duplicateCandidates() (which needs EVERY match, because a file
     * number registered in duplicate_fileno may be indexed more than once and the
     * user has to pick the exact physical file). Null when there is nothing to
     * match on.
     */
    protected function indexingQuery(array $variants)
    {
        if (empty($variants)) {
            return null;
        }

        return FileIndexing::on('sqlsrv')
            ->where(function ($query) use ($variants) {
                $query->whereIn('file_number', $variants)
                    ->orWhereIn('new_kangis_file_no', $variants)
                    ->orWhereIn('kangis_file_no', $variants)
                    ->orWhereIn('mls_file_no', $variants)
                    ->orWhereIn('st_fillno', $variants)
                    // Temporary file numbers (e.g. "RES-2007-63(T)") are indexed on
                    // their own column, so an indexed temp file must match here too —
                    // otherwise it falls through to PENDING_FILE ("Not Indexed"),
                    // mirroring the Create File Tracker lookup.
                    ->orWhereIn('temp_file_no', $variants);
            })
            // The file's own row first: an ST row carries its land file in mls_file_no and
            // is newer, so the land search answered with the ST record (CON-RES-1983-241 ->
            // ST-RES-2026-6, 2026-11-17) and persist() wrote onto it.
            ->orderByRaw(
                'CASE WHEN file_number IN (' . implode(',', array_fill(0, count($variants), '?')) . ') THEN 0 ELSE 1 END',
                $variants
            )
            ->orderByDesc('id');
    }

    /**
     * A tracker is "terminal" (no longer holding the file out) once the file has
     * been logged back into the registry (COMPLETED / "Log-in") or the movement
     * was cancelled. Every other status — ACTIVE plus the approval-workflow states
     * (submitted, recommended, approved, rejected, in_processing, cross_*) — means
     * the file is still physically out of the registry and therefore IN_TRANSIT.
     * Mirrors the file-tracker API's "NOT IN ('COMPLETED','CANCELLED')" logged-out
     * test, extended with the manual log-back statuses ("Log-in", "Canceled").
     */
    /**
     * True for the opening "home" tracker written at indexing by
     * FileRangeTrackingService — the row that records which registry/zone the file
     * number belongs to (see config/file_ranges.php).
     *
     * Such a tracker is carried as ACTIVE so the File Log Table lists it under
     * Active Files, but the file was never logged out to anybody: it is sitting in
     * its own registry. So it must NOT satisfy the in-transit test above — the file
     * falls through to the range lookup and reports IN_ARCHIVE / IN_POOL_OFFICE.
     *
     * file_request_type = SYSTEM is the marker; operators only ever choose MANUAL
     * or SUBMITTED. The moment the file is genuinely logged out, that movement is
     * recorded on a normal tracker and this stops applying.
     */
    public function isRangeHomeTracker(?FileTracker $tracker): bool
    {
        return $tracker !== null
            && strtoupper(trim((string) $tracker->file_request_type)) === 'SYSTEM';
    }

    /**
     * The File Request Type of the file's current movement cycle: how it came to be
     * moving, as opposed to the per-row log status. Shown on Quick Search and the
     * mobile File Search, and printed on the Tracking Sheet (resolveFileRequestType
     * in the tracker page JS uses the same rules).
     *
     *   Requested   file_request_type SUBMITTED, i.e. an officer asked for the file
     *   In-Transit  everything else (MANUAL, the legacy literal, NULL), the same
     *               split as the In-transit / Submitted Request tabs
     *
     * Null when nothing is moving: no tracker, the range-home SYSTEM tracker, or a
     * cycle that has already closed. DIIT is not a request type here; it is shown
     * through its own existing markers.
     *
     * @return array{key: string, label: string}|null
     */
    public function requestTypeFor(?FileTracker $tracker): ?array
    {
        if ($tracker === null
            || $this->isRangeHomeTracker($tracker)
            || $this->isTerminalTrackerStatus($tracker->status)) {
            return null;
        }

        if (strtoupper(trim((string) $tracker->file_request_type)) === 'SUBMITTED') {
            return ['key' => 'REQUESTED', 'label' => 'Requested'];
        }

        return ['key' => 'IN_TRANSIT', 'label' => 'In-Transit'];
    }

    public function isTerminalTrackerStatus(?string $status): bool
    {
        return in_array(strtoupper(trim((string) $status)), [
            FileTracker::STATUS_COMPLETED,   // COMPLETED
            FileTracker::STATUS_CANCELLED,   // CANCELLED
            'CANCELED',                      // manual-update spelling variant
            'LOG-IN',                        // manually logged back into the Registry (Origin)
        ], true);
    }

    protected function findTracker(array $variants): ?FileTracker
    {
        if (empty($variants)) {
            return null;
        }

        return FileTracker::whereIn('file_number', $variants)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Human-readable "where is it now" for a logged-out tracker.
     *
     * A KANGIS approval-workflow file parks in the generic "Department Queue"
     * office (current_office_name) after DG approval, but its real destination
     * (e.g. "Honorable Commissioners Office") lives on the tracker's
     * workflow_config. Mirror the Create File Tracker page, which resolves the
     * queue label back to that office, so Quick Search / mobile / PHS show the
     * same destination instead of the internal "Department Queue" placeholder.
     */
    protected function resolveTransitLocation(FileTracker $tracker): ?string
    {
        $location = $tracker->current_office_name
            ?: $tracker->receiving_office_name
            ?: $tracker->destination;

        if (trim((string) $location) !== self::KANGIS_QUEUE_OFFICE) {
            return $location;
        }

        $config = (array) ($tracker->workflow_config ?? []);
        foreach (['original_destination_office_name', 'destination_office_name'] as $key) {
            $dest = trim((string) ($config[$key] ?? ''));
            if ($dest !== '' && $dest !== self::KANGIS_QUEUE_OFFICE) {
                return $dest;
            }
        }

        return $location;
    }

    /**
     * When the current holder took possession of the file. Prefers the active
     * movement's acceptance/log-in time (when they physically collected it), then
     * the log-out time, and finally the request/creation time as a floor. This is
     * the anchor for "how long has the file been with this holder".
     */
    protected function holderSince(FileTracker $tracker): ?\Carbon\Carbon
    {
        $current = method_exists($tracker, 'getCurrentMovement') ? $tracker->getCurrentMovement() : null;
        if (is_array($current)) {
            $candidates = [
                $current['accepted_at'] ?? null,
                !empty($current['log_in_date'])  ? trim($current['log_in_date']  . ' ' . ($current['log_in_time']  ?? '')) : null,
                !empty($current['log_out_date']) ? trim($current['log_out_date'] . ' ' . ($current['log_out_time'] ?? '')) : null,
            ];
            foreach ($candidates as $raw) {
                if (!empty($raw)) {
                    try {
                        return \Carbon\Carbon::parse($raw);
                    } catch (\Throwable $e) {
                        // fall through to the next candidate
                    }
                }
            }
        }

        $fallback = $tracker->date_requested ?? $tracker->date_created ?? $tracker->created_at;
        try {
            return $fallback ? \Carbon\Carbon::parse($fallback) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whole calendar days the file has been with the current holder (0 = today).
     */
    protected function daysWithHolder(?\Carbon\Carbon $heldSince): ?int
    {
        if (!$heldSince) {
            return null;
        }

        return (int) $heldSince->copy()->startOfDay()->diffInDays(now()->startOfDay());
    }

    /**
     * Human label for the holder duration: "Today", "1 day", "5 days".
     */
    protected function durationLabel(?\Carbon\Carbon $heldSince): ?string
    {
        $days = $this->daysWithHolder($heldSince);
        if ($days === null) {
            return null;
        }

        return $days === 0 ? 'Today' : $days . ' day' . ($days === 1 ? '' : 's');
    }

    /**
     * Per-registry "printed label" tables that carry a file's home shelf. Each
     * has the same file_number + shelf_location shape. The registry-specific
     * tables are checked before the generic Lands/MLS table; the first non-empty
     * shelf wins. A file number lives in exactly one of them, so ordering only
     * matters for the rare cross-registry duplicate.
     */
    protected const LABEL_TABLES = [
        'kangis_print_label_batch_items',
        'sltr_print_label_batch_items',
        'st_print_label_batch_items',
        'cadastral_print_label_batch_items',
        'dciv_print_label_batch_items',
        'print_label_batch_items',
    ];

    /** Cache of which LABEL_TABLES actually exist on this connection. */
    protected ?array $existingLabelTables = null;

    /**
     * Physical rack/shelf for the file, most authoritative source first:
     * every registry's print-label table (KANGIS / SLTR / ST / Cadastral /
     * DCIV / Lands), then file_indexings.shelf_location, then the shelf
     * recorded on a Missing File report, and finally the rack workbooks via
     * ShelfRackLocator — recorded beats derived at every step.
     */
    protected function getRackShelf(string $fileNumber, ?FileIndexing $indexing): ?string
    {
        $key = strtoupper(trim($fileNumber));
        if ($key === '') {
            return null;
        }
        if (array_key_exists($key, $this->rackShelfCache)) {
            return $this->rackShelfCache[$key];
        }

        // Match on the search key plus every alternate number on the indexing row.
        // A file's shelf label may be stored under its registry-specific number
        // (e.g. a KANGIS file's shelf is keyed on the KANGIS number) rather than
        // the number the user searched with, so widen the match to all of them.
        $keys = [$key];
        if ($indexing) {
            foreach ([
                $indexing->file_number ?? null,
                $indexing->new_kangis_file_no ?? null,
                $indexing->kangis_file_no ?? null,
                $indexing->mls_file_no ?? null,
                $indexing->st_fillno ?? null,
            ] as $kn) {
                $kn = strtoupper(trim((string) $kn));
                if ($kn !== '') {
                    $keys[] = $kn;
                }
            }
        }
        $keys = array_values(array_unique($keys));

        $shelf = null;
        foreach ($this->labelTables() as $table) {
            $shelf = DB::connection('sqlsrv')
                ->table($table)
                ->whereIn(DB::raw('UPPER(LTRIM(RTRIM(file_number)))'), $keys)
                ->orderByDesc('id')
                ->value('shelf_location');
            if ($shelf) {
                break;
            }
        }

        if (!$shelf && $indexing) {
            $shelf = $indexing->shelf_location;
        }

        // Last resort: the shelf captured on the file's Missing File report
        // (rack/shelf recorded when it was physically re-shelved), for files
        // with no print-label batch entry or indexing shelf_location.
        if (!$shelf) {
            try {
                if (Schema::connection('sqlsrv')->hasTable('missing_files')) {
                    $shelf = DB::connection('sqlsrv')
                        ->table('missing_files')
                        ->whereIn(DB::raw('UPPER(LTRIM(RTRIM(file_number)))'), $keys)
                        ->orderByDesc('id')
                        ->value('shelf_location');
                }
            } catch (\Throwable $e) {
                // Fail open — leave shelf null if the table is missing.
            }
        }

        // Nothing recorded anywhere: derive the shelf from the rack workbooks,
        // the same map the Digital Archive cards read. Ranked last so a recorded
        // shelf always wins — this is an inference, and the workbooks carry a
        // known rack-level drift for part of the set (see ShelfRackLocator).
        // Without it the archive card and Quick Search disagree about the same
        // file, since the map covers ~1,100 files that have no shelf on record.
        if (!$shelf && $indexing) {
            $shelf = app(ShelfRackLocator::class)->resolve(
                $indexing->file_number ?? $fileNumber,
                $indexing->registry ?? null
            );
        }

        return $this->rackShelfCache[$key] = ($shelf ?: null);
    }

    /**
     * The subset of LABEL_TABLES that exist on the connection (resolved once).
     */
    protected function labelTables(): array
    {
        if ($this->existingLabelTables === null) {
            $this->existingLabelTables = array_values(array_filter(
                self::LABEL_TABLES,
                fn ($table) => Schema::connection('sqlsrv')->hasTable($table)
            ));
        }

        return $this->existingLabelTables;
    }
}
