<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Services\Survey\GisAreas;
use App\Services\Survey\SurveySettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GIS bridge (user, 2026-12-03): the KLAES values the KAMMA / KADCA copy of the Digital Map page is drawn with.
 */
class GisBridgeController extends Controller
{
    public function config(Request $request): JsonResponse
    {
        $u = $request->user();
        $area = (string) $request->attributes->get('gis_bridge');

        return response()->json([
            'area' => $area,
            'label' => GisAreas::AREAS[$area]['label'] ?? $area,
            'me' => $u->username ?? trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
            'super_admin' => method_exists($u, 'isSuperAdmin') && $u->isSuperAdmin(),
            'plot_colours' => SurveySettings::plotTypeColourRules(),
            'feature_layers' => \App\Models\Survey\SurveyFeatureLayer::installed(),
        ]);
    }
}
