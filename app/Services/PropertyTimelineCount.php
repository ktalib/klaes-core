<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * The number the "Timeline (N)" badges show: how many rows the Property Timeline modal
 * lists for the same file.
 *
 * The modal reads its rows from LegalSearchService::buildPrintReport(), which adds the
 * File Commissioning and Related File rows on top of the four old tables. The badges
 * used to count only those four tables (TimelineWeightingService), so a file whose
 * newer rows lived elsewhere showed e.g. "Timeline (3)" over a modal of 8
 * (RES-2015-4336; user, 2026-11-20).
 *
 * The report costs a few seconds per file, too slow to run for every row while a list
 * renders, so the badges fetch it afterwards (public/js/property-timeline-modal.js)
 * and the result is cached. Opening the modal refreshes the cached number.
 */
class PropertyTimelineCount
{
    private const TTL_SECONDS = 1800;

    public function __construct(
        private LegalSearchService $legalSearch,
        private TimelineWeightingService $timelineService
    ) {
    }

    /**
     * The report query for a badge's identifiers, keyed exactly as
     * PropertySearchController::buildTimelineFromLegalSearch() keys the modal:
     * the file number when there is one, else the Prop ID.
     */
    public static function reportQuery(string $fileNumber, string $propId): array
    {
        $fileNumber = trim($fileNumber);
        $propId = trim($propId);

        if ($fileNumber !== '') {
            return ['file_number' => $fileNumber];
        }

        return $propId !== '' ? ['prop_id' => $propId] : [];
    }

    public static function cacheKey(string $fileNumber, string $propId): string
    {
        $query = self::reportQuery($fileNumber, $propId);

        return 'property_timeline_count:' . md5(strtoupper(json_encode($query)));
    }

    /** Record a count the modal has just worked out, so the badges agree with it. */
    public static function remember(string $fileNumber, string $propId, int $count): void
    {
        if (self::reportQuery($fileNumber, $propId) === []) {
            return;
        }

        Cache::put(self::cacheKey($fileNumber, $propId), $count, self::TTL_SECONDS);
    }

    public function count(string $fileNumber, string $propId): int
    {
        $query = self::reportQuery($fileNumber, $propId);
        if ($query === []) {
            return 0;
        }

        return (int) Cache::remember(
            self::cacheKey($fileNumber, $propId),
            self::TTL_SECONDS,
            fn () => $this->compute($query, trim($fileNumber), trim($propId))
        );
    }

    private function compute(array $query, string $fileNumber, string $propId): int
    {
        try {
            $report = $this->legalSearch->buildPrintReport($query);
            $rows = ($report['status'] ?? null) === 200
                ? ($report['payload']['data']['rows'] ?? [])
                : [];

            if (! empty($rows)) {
                return count($rows);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // The modal falls back to the old four-table pipeline when the report has no
        // rows; count the same way.
        return $this->timelineService->getWeightedCount(
            $this->timelineService->getRawRecords($fileNumber ?: null, $propId ?: null)
        );
    }
}
