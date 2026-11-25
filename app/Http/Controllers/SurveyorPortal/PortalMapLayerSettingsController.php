<?php

namespace App\Http\Controllers\SurveyorPortal;

use App\Http\Controllers\Survey\MapLayerSettingsController;
use App\Models\Survey\SurveyorPortalAccount;
use Illuminate\Support\Facades\Auth;

/** Layer Properties kept in KLAES for a KN-MLPP-SG account (2026-11-24): the same as KLAES staff, owned by the account. */
class PortalMapLayerSettingsController extends MapLayerSettingsController
{
    protected function owner(): array
    {
        $me = Auth::guard('surveyor')->user();
        abort_unless($me instanceof SurveyorPortalAccount, 403);

        return ['portal', (int) $me->id];
    }
}
