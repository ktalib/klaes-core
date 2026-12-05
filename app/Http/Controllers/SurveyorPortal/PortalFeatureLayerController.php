<?php

namespace App\Http\Controllers\SurveyorPortal;

use App\Http\Controllers\Survey\FeatureLayerController;

/**
 * Feature layers saved on the KLAES server from the KN-MLPP-SG portal (user, 2026-11-23: "on the portal the save as
 * should be 3 too"; seen by "their company + KLAES staff"). The same checks as KLAES's FeatureLayerController, scoped:
 * a surveyor sees, makes and changes only their company's layers (a surveyor with no company: their own); KLAES staff
 * see them on their maps, and only a Super Admin changes them there. Never KLAES's own layers. Point, line and polygon
 * layers only (no plotting layers, no picture fields; drop-downs from the safe KLAES lists).
 */
class PortalFeatureLayerController extends FeatureLayerController
{
    use Concerns\PortalLayerScope;
}
