{{-- Survey Versions (user, 2026-11-27): who may create geodatabase versions on the survey maps (web, KN-MLPP-SG portal,
     desktop). Saved by SystemAdmin\SurveySettingsController::saveVersionPolicy, enforced by App\Services\Survey\Gdb\VersionPolicy. --}}
@php
    $vp = $versionPolicy;
    $help = [
        'anyone' => 'Anyone signed in may create as many versions as they like (the ArcGIS default).',
        'per_person' => 'Each person (a portal surveyor too) may hold one version at a time: they delete it before making another.',
        'per_plan' => 'Every version belongs to a survey plan (SPU-…), at most one version per plan. It is named after the plan unless a name is typed. A portal surveyor picks only their company\'s plans.',
        'super_admin' => 'Only a Super Admin creates versions; everyone else edits in the versions they are given (public versions).',
    ];
    $icons = ['anyone' => 'users', 'per_person' => 'user', 'per_plan' => 'file-text', 'super_admin' => 'shield'];
@endphp

@unless($vp['installed'])
    <div class="iw-card" style="padding:18px 22px">The geodatabase settings table has not been created yet (migration 2026_11_28_090000).</div>
@else
<form method="POST" action="{{ route('configurable-entries.survey-versions.save') }}" class="iw-card">
    @csrf
    <div class="iw-card-head" style="align-items:center">
        <div>
            <div class="iw-card-title"><span class="iw-icon-tile blue"><i data-lucide="git-branch" class="h-5 w-5"></i></span> Who can create versions</div>
            <div class="iw-card-sub">
                Survey maps: Digital Plotting, Plan Check, Digital Map, the KN-MLPP-SG portal and the desktop app.
                {{ $vp['versions'] }} version(s) exist besides DEFAULT.
                @if($vp['updated_at']) Last changed {{ \Carbon\Carbon::parse($vp['updated_at'])->format('d M Y H:i') }}@if($vp['updated_by']) by {{ $vp['updated_by'] }}@endif. @endif
            </div>
        </div>
        <button type="submit" class="iw-btn iw-btn-primary iw-btn-sm"><i data-lucide="save" class="h-4 w-4"></i> Save</button>
    </div>
    <div style="padding:6px 20px 18px;display:grid;gap:10px">
        @foreach($vp['modes'] as $key => $label)
            <label style="display:flex;gap:12px;align-items:flex-start;border:1px solid {{ $vp['mode'] === $key ? '#1d4ed8' : '#e5e7eb' }};border-radius:10px;padding:12px 14px;cursor:pointer;background:{{ $vp['mode'] === $key ? '#eff6ff' : '#fff' }}">
                <input type="radio" name="mode" value="{{ $key }}" {{ $vp['mode'] === $key ? 'checked' : '' }} style="margin-top:3px">
                <i data-lucide="{{ $icons[$key] }}" class="h-5 w-5" style="color:#1d4ed8;flex:none"></i>
                <span><b>{{ $label }}</b>@if($key === 'anyone') <span style="color:#6b7280">(default)</span>@endif<br><span style="color:#4b5563;font-size:13px">{{ $help[$key] }}</span></span>
            </label>
        @endforeach
        <div class="iw-card-sub" style="line-height:1.6">
            A <b>Super Admin</b> is never limited (they reconcile and post). <b>Replicas</b> make their own version and are not counted; under Super Admin only, only a Super Admin makes replicas.
            Versions already made stay as they are when the setting changes.
        </div>
    </div>
</form>
@endunless
