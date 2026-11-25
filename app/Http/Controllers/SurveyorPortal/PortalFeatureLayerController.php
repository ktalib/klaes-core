<?php

namespace App\Http\Controllers\SurveyorPortal;

use App\Http\Controllers\Survey\FeatureLayerController;
use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Models\Survey\SurveyorPortalAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Feature layers saved on the KLAES server from the KN-MLPP-SG portal (user, 2026-11-23: "on the portal the save as
 * should be 3 too"; seen by "their company + KLAES staff"). The same checks as KLAES's FeatureLayerController, scoped:
 * a surveyor sees, makes and changes only their company's layers (a surveyor with no company: their own); KLAES staff
 * see them on their maps, and only a Super Admin changes them there. Never KLAES's own layers. Point, line and polygon
 * layers only (no plotting layers, no picture fields; drop-downs from the safe KLAES lists).
 */
class PortalFeatureLayerController extends FeatureLayerController
{
    private ?string $companyName = null;

    protected function portal(): ?SurveyorPortalAccount
    {
        $me = Auth::guard('surveyor')->user();
        abort_unless($me instanceof SurveyorPortalAccount, 403);

        return $me;
    }

    protected function visible($q)
    {
        abort_unless(Layer::portalInstalled(), 404);
        $me = $this->portal();

        return $me->company_id
            ? $q->where('portal_company_id', (int) $me->company_id)
            : $q->where('portal_account_id', $me->id)->whereNull('portal_company_id');
    }

    protected function sameOwner($q)
    {
        return $this->visible($q);
    }

    protected function inScope(Layer $l): bool
    {
        $me = $this->portal();
        if (! $l->portal_account_id) return false;

        return $me->company_id ? (int) $l->portal_company_id === (int) $me->company_id
            : (int) $l->portal_account_id === (int) $me->id && ! $l->portal_company_id;
    }

    protected function canManageLayer(Layer $l): bool
    {
        return $this->inScope($l);
    }

    protected function isMine(Feature $f, Layer $l): bool
    {
        return $this->inScope($l);
    }

    protected function abortUnlessVisible(Layer $l): void
    {
        abort_unless($this->inScope($l), 404);
    }

    protected function byName(): string
    {
        $me = $this->portal();
        if ($this->companyName === null) {
            $this->companyName = $me->company_id ? trim((string) DB::connection('sqlsrv')->table('survey_companies')->where('id', $me->company_id)->value('name')) : '';
        }

        return mb_substr(trim($me->holder_name ?: $me->name) . ($this->companyName !== '' ? ' (' . $this->companyName . ')' : '') . ' · KN-MLPP-SG', 0, 255);
    }

    protected function ownerStamp(bool $layer): array
    {
        $me = $this->portal();

        return ['portal_account_id' => $me->id, 'created_by' => null, 'updated_by' => null]
            + ($layer ? ['portal_company_id' => $me->company_id ? (int) $me->company_id : null] : []);
    }

    /** Without the staff created_by / updated_by stamp (the portal account is not a KLAES user). */
    protected function quietly(callable $fn)
    {
        return Model::withoutEvents($fn);
    }
}
