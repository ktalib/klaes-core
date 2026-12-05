<?php

namespace App\Http\Controllers\SurveyorPortal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Survey\FeatureLayerController;
use App\Services\Survey\FeatureDomainSources;
use App\Services\Survey\FeatureLayerExport;
use Illuminate\Http\Request;

/**
 * The map's layer tools on the KN-MLPP-SG portal (user, 2026-11-23): the Shapefile / File Geodatabase writer for layers
 * kept on the surveyor's computer, and the domains. Layers on the KLAES server are PortalFeatureLayerController.
 * Domains are read-only and only from the safe KLAES lists (FeatureDomainSources::PORTAL); domains saved by staff on
 * the maps are not offered.
 */
class FeatureLayerToolsController extends Controller
{
    public function domains()
    {
        return response()->json(['lists' => FeatureDomainSources::catalog(FeatureDomainSources::PORTAL), 'domains' => [], 'portal' => true]);
    }

    public function domainValues(Request $r)
    {
        $key = (string) $r->query('list', '');
        abort_unless(in_array($key, FeatureDomainSources::PORTAL, true) && FeatureDomainSources::exists($key), 404);
        if (FeatureDomainSources::isLarge($key)) {
            $limit = max(1, min(200, (int) $r->query('limit', 200)));

            return response()->json(['name' => FeatureDomainSources::label($key), 'remote' => true,
                'values' => FeatureDomainSources::search($key, mb_substr((string) $r->query('q', ''), 0, 100), $limit)]);
        }

        return response()->json(['name' => FeatureDomainSources::label($key), 'values' => FeatureDomainSources::values($key)]);
    }

    /** The layer as a zipped Shapefile / File Geodatabase: the same writer as KLAES; nothing is kept. */
    public function export(Request $r, FeatureLayerExport $export)
    {
        // Only the safe lists' values may go into a portal file; domains saved by staff never do.
        return app(FeatureLayerController::class)->exportLayer($r, $export, FeatureDomainSources::PORTAL);
    }
}
