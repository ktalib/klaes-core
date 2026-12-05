<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * A land (MLS) file: not a KANGIS / SLTR / ST / SIT / DCIV number, and, when indexed, indexed in the
 * Lands Registry. A commissioned land file not yet indexed counts as a land file.
 *
 * Land FC's Parcel Update types (Subdivision, Separation, Merger, Change of Purpose, Duplex,
 * Extension) pick land files only (Change Request 02122026 item 1).
 */
class LandFile
{
    public static function is(?string $fileNo): bool
    {
        $fileNo = trim((string) $fileNo);
        if ($fileNo === '' || FileNumberLandUse::isKangisNumber($fileNo)
            || preg_match('/^(KN|MNKL|GKN|ST|SLTR|SLRT|SIT|DCIV|LPCC)[\s\-]*\d|^(ST|SLTR|SLRT|SIT)-/i', $fileNo)) {
            return false;
        }

        $registries = DB::connection('sqlsrv')->table('file_indexings')
            ->whereRaw('UPPER(LTRIM(RTRIM(file_number))) = ?', [mb_strtoupper($fileNo)])
            ->where(fn ($q) => $q->whereNull('is_deleted')->orWhere('is_deleted', 0))
            ->pluck('general_registry');
        if ($registries->isEmpty()) {
            return true;
        }

        return $registries->contains(fn ($r) => preg_match('/^LANDS?\s+REGISTRY$/i', trim((string) $r)) || trim((string) $r) === '');
    }

    /** Every non-blank number in the list is a land file. */
    public static function all(iterable $fileNos): bool
    {
        foreach ($fileNos as $fileNo) {
            if (trim((string) $fileNo) !== '' && !self::is($fileNo)) {
                return false;
            }
        }

        return true;
    }
}
