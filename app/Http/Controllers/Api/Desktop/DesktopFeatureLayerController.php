<?php

namespace App\Http\Controllers\Api\Desktop;

use App\Http\Controllers\Survey\FeatureLayerController;
use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Support\Permissions\ModuleRoutes;
use Illuminate\Support\Facades\Auth;

/**
 * Feature layers for KLAES-CORE Survey Desktop (user, 2026-11-23: "the desktop app: none of today's layer changes are in
 * it yet"). The same layers, checks and JSON as the web maps (FeatureLayerController), signed in with the desktop
 * token (routes/desktop.php: Sanctum + DesktopToken). Deleting needs the same module permission as on the web (the
 * web's EnforceModulePermission does not run on the API); pictures come through the desktop's own route.
 */
class DesktopFeatureLayerController extends FeatureLayerController
{
    private const DELETE_ROUTE = 'survey-module.survey-plans.feature-layers.features.destroy';

    protected function attachmentRoute(): string
    {
        return 'desktop.feature-layers.attachment';
    }

    private function abortUnlessMayDelete(): void
    {
        $u = Auth::user();
        if ($u && $u->isSuperAdmin()) return;
        foreach (array_merge(['Survey - Records'], ModuleRoutes::alternativesFor(self::DELETE_ROUTE)) as $module) {
            if ($u && $u->canDo($module, 'delete')) return;
        }
        abort(403, 'You do not have permission to delete in Survey.');
    }

    /**
     * The web list, plus the maps this person may open (the desktop's map drop-down, user 2026-12-03: "on the desktop we
     * do not have department like we have under the web ... based on what they select"). The desktop sends the chosen
     * map as X-GIS-Area, as the web's department maps do, so the list is that map's layers.
     */
    public function index()
    {
        $res = parent::index();
        $data = $res->getData(true);
        $u = Auth::user();
        $data['gis_areas'] = array_values(array_filter(array_keys(\App\Services\Survey\GisAreas::AREAS),
            fn ($a) => ! in_array($a, ['kamma', 'kadca'], true) && \App\Services\Survey\GisAreas::canUse($u, $a)));

        return $res->setData($data);
    }

    public function destroy(Layer $layer)
    {
        $this->abortUnlessMayDelete();

        return parent::destroy($layer);
    }

    public function destroyFeature(Feature $feature)
    {
        $this->abortUnlessMayDelete();

        return parent::destroyFeature($feature);
    }
}
