<?php

namespace App\Http\Controllers\Gis;

use App\Http\Controllers\Controller;
use App\Services\Gis\GisDashboard;
use Illuminate\Http\Request;

/**
 * GIS › GIS Reports: the GIS dashboard (user, 2026-12-04). Cards, a map of the shapes drawn, the daily trend, the
 * digitizing output per person, the layers and the overlap reports. Read-only. Holders of "GIS Reports" (the module
 * the sidebar entry has always been under) and Super Admins.
 */
class GisDashboardController extends Controller
{
    public const MODULE = 'GIS Reports';

    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $u = auth()->user();
            abort_unless($u && ($u->isSuperAdmin() || $u->canDo(self::MODULE, 'view')), 403, 'GIS Reports: ask for access to this module.');

            return $next($request);
        });
    }

    public function index(Request $request, GisDashboard $gd)
    {
        $f = GisDashboard::filters($request->only(['from', 'to', 'dept']));

        return view('gis.dashboard.index', [
            'PageTitle' => 'GIS Report Dashboard',   // user, 2026-12-04
            'PageDescription' => 'What has been drawn on the KLAES maps: by department, by day and by person.',
            'f' => $f,
            'departments' => GisDashboard::departments(),
            'cards' => $gd->cards($f),
            'byDept' => $gd->byDepartment($f),
            'trend' => $gd->trend($f),
            'digitizers' => $gd->digitizers($f),
            'layers' => $gd->layers($f),
            'overlaps' => $gd->overlaps($f),
        ]);
    }

    /** The map's data: the shapes drawn (GeoJSON) and the reference plots' centre points. */
    public function map(Request $request, GisDashboard $gd)
    {
        return response()->json($gd->map(GisDashboard::filters($request->only(['from', 'to', 'dept']))));
    }
}
