{{-- Generate Plan (Kunle, 2026-11-22; by stage since 2026-12-02): one button that opens the plan card for $gpPlan. Until
     the check (stage 2) is done only the Application Plan is offered; from stage 3 only the Final Survey Plan and its
     Composite ("Once it gets to stage three ... application plan will no longer be available"). data-plan-phase tells
     spOpenPlan which. $gpClass: the button's classes; $gpLabel / $gpIcon: its face; $gpClick: Alpine click prefix. --}}
@php
  // While the plan is being corrected (stage 3, 2026-12-15) the corrections go on the Application Plan.
  $gpPhase = $gpPlan->generatesFinal() ? 'final' : 'application';
  $gpAp = \App\Models\Survey\SurveyApplicationPlan::installed();
  $gpPp = \App\Models\Survey\SurveyPublicPlan::installed();
@endphp
@if (($gpPhase === 'application' && $gpAp) || ($gpPhase === 'final' && $gpPp))
<button type="button" class="{{ $gpClass ?? '' }}" @if (! empty($gpClick)) @click="{{ $gpClick }} spOpenPlan($el)" @else onclick="spOpenPlan(this)" @endif
        data-plan-phase="{{ $gpPhase }}"
        @if ($gpAp)
        data-ap-ref="{{ $gpPlan->upload_ref }}" data-ap-save="{{ route('survey-module.survey-plans.application-plan.save', $gpPlan) }}"
        data-ap="{{ json_encode(\App\Models\Survey\SurveyApplicationPlan::entriesFor($gpPlan)) }}"
        @endif
        @if ($gpPp)
        data-pp-ref="{{ $gpPlan->upload_ref }}" data-pp-save="{{ route('survey-module.survey-plans.public-plan.save', $gpPlan) }}"
        data-pp-beacons="{{ json_encode($gpPlan->referenceBeacons->pluck('beacon_no')->map(fn ($b) => (string) $b)->values()) }}"
        data-pp="{{ json_encode(\App\Models\Survey\SurveyPublicPlan::entriesFor($gpPlan)) }}"
        @endif
        data-road="{{ json_encode(['sides' => \App\Services\Survey\PlanAccessRoad::sides($gpPlan), 'on' => \App\Services\Survey\PlanAccessRoad::selected($gpPlan), 'style' => \App\Services\Survey\PlanAccessRoad::style($gpPlan)]) }}">
    <i class="{{ $gpIcon ?? 'fas fa-file-lines' }}"></i> {{ $gpLabel ?? 'Generate Plan' }}{{ ($gpShowKind ?? false) ? ' · ' . ($gpPhase === 'final' ? 'Final Survey Plan' : 'Application Plan') : '' }}
</button>
@endif
