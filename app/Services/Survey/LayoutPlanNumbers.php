<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyTpNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The layout numbers a beacon can be tied to (user, 2026-11-20):
 *
 *   Public   the Public Layout Plans register (survey_tp_numbers, listed sources)
 *   Private  every Private Layout (survey_private_layouts), whatever its status
 *
 * On the Surveyor Portal's beacon request the list follows the Beacon Type: Public
 * (Government) loads the Public layouts, Private the private ones. In KLAES (the Beacon
 * Register's Plan No.) staff see both together.
 *
 * Each item is ['no' => ..., 'name' => ..., 'kind' => 'Government'|'Private'].
 */
class LayoutPlanNumbers
{
    public const KIND_LABELS = ['Government' => 'Public', 'Private' => 'Private'];

    public static function public(): Collection
    {
        return SurveyTpNumber::listed()->whereNotNull('tp_no')->where('tp_no', '<>', '')
            ->serialOrder()->get(['tp_no', 'layout_name'])
            ->map(fn ($row) => ['no' => trim((string) $row->tp_no), 'name' => trim((string) $row->layout_name), 'kind' => 'Government'])
            ->filter(fn ($row) => $row['no'] !== '')
            ->unique(fn ($row) => self::key($row['no']))
            ->values();
    }

    /** Every private layout. One with no layout number is listed by its PVL reference. */
    public static function private(): Collection
    {
        return DB::connection('sqlsrv')->table('survey_private_layouts')->whereNull('deleted_at')
            ->orderBy('layout_no')->orderBy('id')
            ->get(['layout_no', 'layout_ref', 'layout_name'])
            ->map(function ($row) {
                $no = trim((string) $row->layout_no);
                return ['no' => $no !== '' ? $no : trim((string) $row->layout_ref), 'name' => trim((string) $row->layout_name), 'kind' => 'Private'];
            })
            ->filter(fn ($row) => $row['no'] !== '')
            ->unique(fn ($row) => self::key($row['no']))
            ->values();
    }

    /** One beacon type's list: 'Government' (Public) or 'Private'. */
    public static function forType(?string $type): Collection
    {
        return $type === 'Government' ? self::public() : self::private();
    }

    /** Both lists, Public first. A number on both stays once, as Public. */
    public static function both(): Collection
    {
        return self::public()->concat(self::private())
            ->unique(fn ($row) => self::key($row['no']))
            ->values();
    }

    private static function key(string $no): string
    {
        return mb_strtoupper(str_replace(' ', '', $no));
    }
}
