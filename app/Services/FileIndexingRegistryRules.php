<?php

namespace App\Services;

use App\Models\FileIndexing;

/**
 * The registry rules for one file_indexings row, shared by the FileIndexing model (every save) and
 * `registry:fix-file-indexings` (the nightly sweep), so the two can never disagree.
 *
 * Source of truth: config/file_ranges.php via RegistryDetector (user 2026-11-25: "config/file_ranges.php is the
 * correct one to use", not the grouping table). Lands/SIT family only; other registries are left alone.
 *
 * - registry: always the 1/2/3 the file number maps to.
 * - general_registry: always the canonical label (FileIndexing::detectRegistryFromFileNumber). The indexing form's
 *   dropdown offers registries.name "Land  Registry" (double space), which re-broke ~730 rows a day after each fix.
 * - physical_registry: filled only when empty; an existing value can carry a sub-class ("Registry 1 - Deed").
 */
class FileIndexingRegistryRules
{
    public function __construct(protected RegistryDetector $detector)
    {
    }

    /**
     * @return array{reason: string, updates: array<string, string>}
     *   reason is RegistryDetector's reason; updates maps field => corrected value (empty when already right).
     */
    public function corrections(?string $fileNumber, ?string $tempFileNo, ?string $mlsFileNo, $registry, $generalRegistry, $physicalRegistry): array
    {
        $candidate = $this->firstNonEmpty([$fileNumber, $tempFileNo, $mlsFileNo]);
        $detected = $this->detector->detect($candidate);

        if ($detected['registry'] === null) {
            return ['reason' => $detected['reason'], 'updates' => []];
        }

        $updates = [];
        $expectedRegistry = (string) $detected['registry'];
        if (trim((string) $registry) !== $expectedRegistry) {
            $updates['registry'] = $expectedRegistry;
        }

        $generalLabel = FileIndexing::detectRegistryFromFileNumber($candidate);
        if ($generalLabel !== null && trim((string) $generalRegistry) !== $generalLabel) {
            $updates['general_registry'] = $generalLabel;
        }

        if (trim((string) $physicalRegistry) === '') {
            $updates['physical_registry'] = $generalLabel === 'SIT Registry' ? 'SIT Registry' : "Registry {$detected['registry']} - Land";
        }

        return ['reason' => 'matched', 'updates' => $updates];
    }

    private function firstNonEmpty(array $values): ?string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
