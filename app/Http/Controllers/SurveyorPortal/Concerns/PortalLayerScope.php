<?php

namespace App\Http\Controllers\SurveyorPortal\Concerns;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Models\Survey\SurveyorPortalAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The KN-MLPP-SG portal's scope over the survey feature layers (2026-11-23), shared by PortalFeatureLayerController
 * and PortalGdbVersionController (2026-11-27: portal layers are versioned too): a surveyor sees, makes and changes
 * only their company's layers (a surveyor with no company: their own).
 */
trait PortalLayerScope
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

        $general = Layer::generalPlottingIds();   // the general plotting layer: everybody in the state plots into it (2026-11-29)

        return $q->where(fn ($w) => ($me->company_id
            ? $w->where('portal_company_id', (int) $me->company_id)
            : $w->where('portal_account_id', $me->id)->whereNull('portal_company_id'))
            ->when($general, fn ($x) => $x->orWhereIn('id', $general)));
    }

    /** The general plotting layer or one of its parts. */
    protected function isGeneral(Layer $l): bool
    {
        return in_array((int) $l->id, Layer::generalPlottingIds(), true);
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

    /** On the portal the company that owns a layer changes any shape in it (unchanged by the KLAES rule of 2026-12-02). */
    protected function changesAnyShape(Layer $l): bool
    {
        return $this->canManageLayer($l);
    }

    protected function isMine(Feature $f, Layer $l): bool
    {
        // In the general plotting layer a surveyor changes only the shapes they plotted.
        if (! $this->inScope($l) && $this->isGeneral($l)) return (int) ($f->portal_account_id ?? 0) === (int) $this->portal()->id;

        return $this->inScope($l);
    }

    protected function abortUnlessVisible(Layer $l): void
    {
        abort_unless($this->inScope($l) || $this->isGeneral($l), 404);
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
