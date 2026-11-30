<?php

namespace App\Http\Controllers\SurveyorPortal;

use App\Http\Controllers\Survey\GdbVersionController;

/**
 * Versioning on the KN-MLPP-SG portal (user 2026-11-27: portal layers "they should have" it). The same versions,
 * edits, Reconcile, Conflicts and Version Changes as KLAES, scoped as the portal's feature layers: a surveyor works on
 * their company's layers in their own versions (they see DEFAULT and their company's versions, never KLAES staff's).
 * Register As Versioned and Post stay with a KLAES Super Admin; privileges and editor tracking are KLAES only. Replicas
 * (2026-11-27) are on the portal too: a surveyor's own check-outs of the layers they can see.
 */
class PortalGdbVersionController extends GdbVersionController
{
    use Concerns\PortalLayerScope;
}
