<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Kano GIS layers for the Survey Plan card's Layers panel (user, 2026-11-15: "add the rest" of F:\GIS Data).
 *
 * PMTiles files made by resources/gis/make_vector_tiles.py into storage/app/gis-tiles, served to signed-in
 * users only (they are not in public/). The map reads them in byte ranges; BinaryFileResponse answers Range
 * requests itself.
 *
 * Parcels (user): KLAES staff get every attribute (file numbers, deeds details); MLPP-SG surveyors get the
 * public set (shape, plot, block, TP plan, layout, district, LGA).
 */
class GisTilesController extends Controller
{
    private const FILES = [
        'parcels' => 'kano_parcels',
        'beacons' => 'kano_beacons',
        'roads' => 'kano_roads',
        'lga' => 'kano_lga',          // the 44 LGAs (user, 2026-11-24)
        'state' => 'kano_state',      // the Kano State outline
        'control-beacons' => 'kano_control_beacons',
    ];

    public function show(Request $request, string $layer)
    {
        abort_unless(isset(self::FILES[$layer]), 404);

        $file = self::FILES[$layer];
        if ($layer === 'parcels' && $request->routeIs('surveyor-portal.*')) {
            $file = 'kano_parcels_public';
        }

        $path = storage_path('app/gis-tiles/' . $file . '.pmtiles');
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/vnd.pmtiles',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * The georeferenced 1:2,000 sheets (F:\KLEAS MJB, 2026-12-01), one tile set per sheet (user, 2026-12-02: listed, not
     * combined), cut by resources/gis/make_sheet_tiles.py --each into storage/app/gis-tiles/cadastral-sheets-each:
     * signed-in KLAES staff only (user, 2026-12-01; some sheets carry handwritten file numbers), so not in public/ and
     * not on the MLPP-SG portal.
     */
    private const SHEETS = 'app/gis-tiles/cadastral-sheets-each';

    public function sheetIndex()
    {
        $path = storage_path(self::SHEETS . '/index.json');
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-cache']);
    }

    public function sheetInfo(string $sheet)
    {
        $path = storage_path(self::SHEETS . "/{$sheet}/tiles.json");
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-cache']);
    }

    public function sheetTile(string $sheet, int $z, int $x, int $y)
    {
        $path = storage_path(self::SHEETS . "/{$sheet}/{$z}/{$x}/{$y}.webp");
        // Around a sheet there are no tiles: an empty answer, which the map skips.
        if (! is_file($path)) {
            return response('', 204, ['Cache-Control' => 'private, max-age=86400']);
        }

        return response()->file($path, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=604800']);
    }
}
