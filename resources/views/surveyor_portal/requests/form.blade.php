@extends('surveyor_portal.layouts.portal')

@section('title', 'Beacon Request — KN-MLPP-SG Portal')
@section('heading', 'Beacon Request')

@push('styles')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
          integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    <style>
        #brqMap { height: 340px; border-radius: 8px; border: 1px solid #B8BEC5; z-index: 0; font: inherit; }
        /* Tailwind's preflight shrinks Leaflet's tiles and markers. */
        #brqMap img { max-width: none !important; max-height: none !important; }
        #brqMap .leaflet-control-attribution { font-size: 9px; }
        .ks-district-select + .select2-container, .ks-tp-select + .select2-container { width: 100% !important; }
        .ks-tp-select + .select2-container .select2-selection--single { height: 42px; border: 1px solid #B8BEC5; border-radius: 8px; }
        .ks-tp-select + .select2-container .select2-selection__rendered { line-height: 40px; padding-left: 12px; color: var(--ks-ink); font-size: 14px; }
        .ks-tp-select + .select2-container .select2-selection__arrow { height: 40px; }
        .ks-district-select + .select2-container .select2-selection--single { height: 42px; border: 1px solid #B8BEC5; border-radius: 8px; }
        .ks-district-select + .select2-container .select2-selection__rendered { line-height: 40px; padding-left: 12px; color: var(--ks-ink); font-size: 14px; }
        .ks-district-select + .select2-container .select2-selection__arrow { height: 40px; }
        .ks-district-select + .select2-container.select2-container--focus .select2-selection--single,
        .ks-district-select + .select2-container.select2-container--open .select2-selection--single { border-color: var(--ks-gold); }
        .ks-request-type-trigger { display:flex; width:100%; align-items:center; justify-content:space-between; gap:12px; padding:12px 14px; border:1px solid #B8BEC5; border-radius:8px; background:#fff; color:var(--ks-ink); text-align:left; cursor:pointer; }
        .ks-request-type-trigger:hover, .ks-request-type-trigger:focus-visible { border-color:var(--ks-blue); outline:2px solid rgba(11,58,126,.12); }
        .ks-request-type-dialog { width:min(540px,calc(100% - 28px)); max-width:540px; padding:0; border:0; border-radius:16px; background:transparent; color:var(--ks-ink); box-shadow:0 24px 70px rgba(13,25,40,.28); }
        .ks-request-type-dialog::backdrop { background:rgba(16,25,38,.56); backdrop-filter:blur(3px); }
        .ks-request-type-panel { padding:22px; border:1px solid var(--ks-line); border-radius:16px; background:#fff; }
        .ks-request-type-options { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; margin-top:17px; }
        .ks-request-type-option { display:flex; min-height:145px; flex-direction:column; align-items:flex-start; padding:16px; border:1px solid var(--ks-line); border-radius:12px; background:#fff; color:var(--ks-ink); text-align:left; cursor:pointer; transition:border-color .15s ease,background .15s ease,transform .15s ease; }
        .ks-request-type-option:hover, .ks-request-type-option:focus-visible { transform:translateY(-2px); border-color:var(--ks-blue); outline:0; }
        .ks-request-type-option.selected { border-color:var(--ks-blue); background:#F0F5FB; box-shadow:0 0 0 2px rgba(11,58,126,.1); }
        .ks-request-type-option svg { margin-bottom:13px; color:var(--ks-blue); }
        .ks-request-type-option strong { font-size:15px; }
        .ks-request-type-option span { margin-top:5px; color:var(--ks-soft); font-size:12px; line-height:1.45; }
        /* Beacon type in the same pop-up (user, 2026-11-19): Single/Bulk and Private/Public picked at once. */
        .ks-dialog-step { display:flex; align-items:center; gap:8px; margin-top:18px; font-size:12px; font-weight:800; letter-spacing:.04em; text-transform:uppercase; color:var(--ks-soft); }
        .ks-dialog-step b { display:inline-flex; width:20px; height:20px; align-items:center; justify-content:center; border-radius:999px; background:var(--ks-blue); color:#fff; font-size:11px; }
        .ks-request-type-options.ks-beacon-options .ks-request-type-option { min-height:96px; }
        .ks-dialog-done { display:flex; justify-content:flex-end; margin-top:18px; }
        .ks-balance { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:14px 24px; margin-bottom:16px; padding:16px 20px; border-left:4px solid var(--ks-green); }
        .ks-balance.blocked { border-left-color:#E0A100; background:#FFFBEB; }
        .ks-balance-figures { display:flex; gap:28px; }
        .ks-balance-value { display:block; font-size:24px; font-weight:800; line-height:1.1; font-variant-numeric:tabular-nums; }
        .ks-balance-label { display:block; margin-top:3px; color:var(--ks-soft); font-size:12px; font-weight:650; }
        .ks-balance-note { margin:0; color:var(--ks-soft); font-size:13px; line-height:1.5; }
        .ks-balance-note svg { display:inline; margin-right:4px; vertical-align:-3px; }
        .ks-balance-note a { color:var(--ks-blue); font-weight:700; }
        @media (max-width:480px) { .ks-request-type-options { grid-template-columns:1fr; } .ks-request-type-option { min-height:112px; } }
    </style>
@endpush

@section('main')
    @php
        $me = auth('surveyor')->user();
        $blocked = $balance['left'] > 0;
    @endphp
    {{-- Like the PHS token balance (user, 2026-11-09): a new request waits until every issued beacon is used. --}}
    <section class="ks-card ks-balance {{ $blocked ? 'blocked' : '' }}" aria-label="Beacon balance">
        <div class="ks-balance-figures">
            <div><span class="ks-balance-value">{{ number_format($balance['issued']) }}</span><span class="ks-balance-label">Issued to you</span></div>
            <div><span class="ks-balance-value">{{ number_format($balance['used']) }}</span><span class="ks-balance-label">Used</span></div>
            <div><span class="ks-balance-value">{{ number_format($balance['left']) }}</span><span class="ks-balance-label">Balance</span></div>
        </div>
        <p class="ks-balance-note">
            @if ($blocked)
                <i data-lucide="lock" class="w-4 h-4"></i>
                You can request more beacons when your balance is 0. Enter the beacons you use on a
                <a href="{{ route('surveyor-portal.reports.index') }}">Surveyor's Report</a>.
            @else
                <i data-lucide="check-circle-2" class="w-4 h-4"></i>
                Every issued beacon is used. You can request more.
            @endif
        </p>
    </section>
    <div>@include('surveyor_portal.partials._unused_beacons')</div>
    <form method="POST" action="{{ route('surveyor-portal.requests.store') }}" class="ks-card p-6 space-y-4" enctype="multipart/form-data">
        @csrf
        @error('request')<div class="ks-flash bad" role="alert">{{ $message }}</div>@enderror
        {{-- The fixed "Beacon Type" (the account's type) is gone: the type is chosen below the Request Type (2026-11-19). --}}
        <div class="grid sm:grid-cols-2 gap-4">
            <div>
                <span class="ks-label">Company</span>
                <div class="ks-input" style="background:#F1F3F5;">{{ $me->company_name ?: '—' }}</div>
            </div>
            <div>
                <span class="ks-label">Surveyor</span>
                <div class="ks-input" style="background:#F1F3F5;">{{ $me->name }}</div>
            </div>
        </div>
        {{-- Survey Update 5b (user, 2026-11-10): a Single request quotes the Job No of the survey's Computation File.
             A Bulk request has none (user, 2026-11-17): the beacons are used later, on different surveys. --}}
        <div id="brqJobBlock">
            <label class="ks-label" for="job_no">Job No. <span class="ks-req">*</span></label>
            @if ($jobs)
                <select class="ks-input" id="job_no" name="job_no">
                    <option value="">Select Job No…</option>
                    @foreach ($jobs as $no => $j)
                        <option value="{{ $no }}" data-plot="{{ $j['plot_no'] }}" data-district="{{ $j['district'] }}" data-lga="{{ $j['lga'] }}" @selected(old('job_no') === $no)>{{ $j['label'] }} ({{ $j['kind'] }})</option>
                    @endforeach
                </select>
                <p class="ks-help" style="margin-top:4px;">The Job No given when the Computation File for this survey was commissioned. Its plot, district and LGA fill in.</p>
            @else
                <div class="ks-input" style="background:#FFF8E6;">No Job No has been given to you yet.</div>
                <p class="ks-help" style="margin-top:4px;">A beacon request quotes the Job No of the Computation File commissioned for your survey. Ask the Survey Department for it.</p>
            @endif
            @error('job_no')<p class="ks-error">{{ $message }}</p>@enderror
        </div>
        <div class="grid sm:grid-cols-2 gap-4 items-start">
        <div>
            <label class="ks-label" for="requestTypeOpen">Request Type <span class="ks-req">*</span></label>
            @php($requestType = old('request_type'))
            <input type="hidden" id="request_type" name="request_type" value="{{ $requestType }}">
            <button type="button" class="ks-request-type-trigger" id="requestTypeOpen" aria-haspopup="dialog" aria-controls="requestTypeDialog" aria-describedby="requestTypeHelp" aria-required="true">
                <span id="requestTypeValue">{{ $requestType === 'single' ? 'Single request' : ($requestType === 'bulk' ? 'Bulk request' : 'Choose Single or Bulk…') }}{{ $requestType ? ' · ' . (old('layout_type', 'Private') === 'Government' ? 'Public' : 'Private') : '' }}</span>
                <i data-lucide="chevron-down" class="w-4 h-4" aria-hidden="true"></i>
            </button>
            <dialog class="ks-request-type-dialog" id="requestTypeDialog" aria-labelledby="requestTypeDialogTitle" aria-describedby="requestTypeDialogDescription">
                <div class="ks-request-type-panel">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 id="requestTypeDialogTitle" style="margin:0;font-size:19px;font-weight:800;">Choose request type</h2>
                            <p id="requestTypeDialogDescription" class="ks-help" style="margin:5px 0 0;">Select the option that best describes this beacon request.</p>
                        </div>
                        <button type="button" class="ks-btn ks-btn-light" id="requestTypeClose" aria-label="Close request type selection" style="padding:7px;"><i data-lucide="x" class="w-4 h-4"></i></button>
                    </div>
                    <div class="ks-dialog-step"><b>1</b> Request type</div>
                    <div class="ks-request-type-options" style="margin-top:8px;">
                        <button type="button" class="ks-request-type-option {{ $requestType === 'single' ? 'selected' : '' }}" data-request-type="single" aria-pressed="{{ $requestType === 'single' ? 'true' : 'false' }}">
                            <i data-lucide="map-pin" class="w-5 h-5" aria-hidden="true"></i>
                            <strong>Single</strong>
                            <span>For one site. District and LGA are required.</span>
                        </button>
                        <button type="button" class="ks-request-type-option {{ $requestType === 'bulk' ? 'selected' : '' }}" data-request-type="bulk" aria-pressed="{{ $requestType === 'bulk' ? 'true' : 'false' }}">
                            <i data-lucide="layers-3" class="w-5 h-5" aria-hidden="true"></i>
                            <strong>Bulk</strong>
                            <span>For multiple sites. Location details are optional.</span>
                        </button>
                    </div>
                    @php($dlgBeacon = old('layout_type', 'Private'))
                    <div class="ks-dialog-step"><b>2</b> Beacon type</div>
                    <div class="ks-request-type-options ks-beacon-options" style="margin-top:8px;">
                        <button type="button" class="ks-request-type-option {{ $dlgBeacon === 'Private' ? 'selected' : '' }}" data-beacon-type="Private" aria-pressed="{{ $dlgBeacon === 'Private' ? 'true' : 'false' }}">
                            <i data-lucide="lock" class="w-5 h-5" aria-hidden="true"></i>
                            <strong>Private</strong>
                            <span>For a private layout. CON-RES files take Private only.</span>
                        </button>
                        <button type="button" class="ks-request-type-option {{ $dlgBeacon === 'Government' ? 'selected' : '' }}" data-beacon-type="Government" aria-pressed="{{ $dlgBeacon === 'Government' ? 'true' : 'false' }}">
                            <i data-lucide="landmark" class="w-5 h-5" aria-hidden="true"></i>
                            <strong>Public</strong>
                            <span>For a government layout.</span>
                        </button>
                    </div>
                    <div class="ks-dialog-done"><button type="button" class="ks-btn ks-btn-primary" id="requestTypeDone">Done</button></div>
                </div>
            </dialog>
            @error('request_type')<p class="ks-error" role="alert">{{ $message }}</p>@enderror
            <p class="ks-help" id="requestTypeHelp">For a Single request, provide the district and LGA. Location is optional for Bulk requests because the beacons may be used at different sites.</p>
        </div>
        {{-- Beacon Type (user, 2026-11-19): Private or Public; requests were Private only before. CON-RES files stay Private. --}}
        <div>
            <label class="ks-label" for="layout_type">Beacon Type <span class="ks-req">*</span></label>
            @php($beaconType = old('layout_type', 'Private'))
            <select class="ks-input" id="layout_type" name="layout_type" required>
                @foreach (\App\Models\Survey\SurveyBeaconRegister::LAYOUT_TYPES as $btValue => $btLabel)
                    <option value="{{ $btValue }}" @selected($beaconType === $btValue)>{{ $btLabel }}</option>
                @endforeach
            </select>
            @error('layout_type')<p class="ks-error" role="alert">{{ $message }}</p>@enderror
            <p class="ks-help">Private for a private layout, Public for a government layout. A CON-RES file takes Private beacons only.</p>
        </div>
        <div>
            <label class="ks-label" for="quantity">Number of Beacons <span class="ks-req">*</span></label>
            <input class="ks-input" id="quantity" type="number" name="quantity" min="1" value="{{ old('quantity') }}" required>
        </div>
        </div>
        <div>
            <label class="ks-label" for="payment_evidence">SURCON Payment Evidence <span class="ks-req ks-pay-req">*</span> <span class="ks-pay-opt" style="font-weight:500;color:var(--ks-soft);">(optional for Public)</span></label>
            <p class="ks-help" style="margin-bottom:6px;">Payment for requested beacons is made to the State’s surveyors body (SURCON). Enter the payment amount and date, then upload your payment receipt or transfer confirmation. PDF, JPG or PNG; maximum 5 MB.</p>
            <div class="grid sm:grid-cols-2 gap-4" style="margin-bottom:12px;">
                <div>
                    <label class="ks-label" for="amount_paid">Amount Paid (₦) <span class="ks-req ks-pay-req">*</span> <span class="ks-pay-opt" style="font-weight:500;color:var(--ks-soft);">(optional for Public)</span></label>
                    <input class="ks-input" id="amount_paid" type="number" name="amount_paid" min="0.01" max="9999999999999.99" step="0.01" value="{{ old('amount_paid') }}" required>
                    @error('amount_paid')<p class="ks-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="ks-label" for="payment_date">Date Paid <span class="ks-req ks-pay-req">*</span> <span class="ks-pay-opt" style="font-weight:500;color:var(--ks-soft);">(optional for Public)</span></label>
                    <input class="ks-input" id="payment_date" type="date" name="payment_date" max="{{ now()->toDateString() }}" value="{{ old('payment_date') }}" required>
                    @error('payment_date')<p class="ks-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <input class="ks-input" id="payment_evidence" type="file" name="payment_evidence" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
            @error('payment_evidence')<p class="ks-error">{{ $message }}</p>@enderror
        </div>
        <div class="grid sm:grid-cols-4 gap-4">
            <div>
                <label class="ks-label" for="plot_no">Plot No.</label>
                <input class="ks-input" id="plot_no" name="plot_no" value="{{ old('plot_no') }}" maxlength="100">
            </div>
            {{-- TP No. (user, 2026-11-19), or Other + specify. The list follows the Beacon Type (user, 2026-11-20):
                 Public loads the Public Layout Plans, Private every Private Layout. --}}
            @php($tpLists = ['Government' => \App\Services\Survey\LayoutPlanNumbers::public()->pluck('no')->all(), 'Private' => \App\Services\Survey\LayoutPlanNumbers::private()->pluck('no')->all()])
            @php($tpChoices = $tpLists[old('layout_type', 'Private')] ?? $tpLists['Private'])
            <div>
                <label class="ks-label" for="tp_no">TP No.</label>
                <select class="ks-input ks-tp-select" id="tp_no" name="tp_no" data-lists='@json($tpLists)'>
                    <option value="">Search or select TP No.…</option>
                    @foreach ($tpChoices as $tp)<option value="{{ $tp }}" @selected(old('tp_no') === $tp)>{{ $tp }}</option>@endforeach
                    <option value="Other" @selected(old('tp_no') === 'Other')>Other (specify)</option>
                </select>
                <input class="ks-input" id="tp_no_other" name="tp_no_other" value="{{ old('tp_no_other') }}" maxlength="100" placeholder="Specify TP No. *"
                       style="margin-top:6px;{{ old('tp_no') === 'Other' ? '' : 'display:none;' }}" @if (old('tp_no') === 'Other') required @endif>
                @error('tp_no')<p class="ks-error">{{ $message }}</p>@enderror
                @error('tp_no_other')<p class="ks-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="ks-label" for="district">District <span class="ks-req" data-single-required>*</span></label>
                <select class="ks-input ks-district-select" id="district" name="district" data-url="{{ route('surveyor-portal.lookup.districts') }}" @if (old('request_type') === 'single') required @endif>
                    <option value="">Search or select district…</option>
                    @if (old('district'))
                        <option value="{{ old('district') }}" selected>{{ old('district') === 'Other' ? 'Other (specify)' : old('district') }}</option>
                    @endif
                </select>
                <p class="ks-error" id="districtSearchError" role="alert" style="display:none;">District search is unavailable. Reload the page or contact support.</p>
                <input class="ks-input" id="district_other" name="district_other" value="{{ old('district_other') }}" maxlength="255" placeholder="Specify district" style="margin-top:6px;{{ old('district') === 'Other' ? '' : 'display:none;' }}" @if (old('district') === 'Other') required @else disabled @endif>
                @error('district')<p class="ks-error">{{ $message }}</p>@enderror
                @error('district_other')<p class="ks-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="ks-label" for="lga">LGA <span class="ks-req" data-single-required>*</span></label>
                <select class="ks-input" id="lga" name="lga" @if (old('request_type') === 'single') required @endif>
                    <option value="">Select LGA…</option>
                    @foreach ($lgas as $l)<option value="{{ $l }}" @selected(old('lga') === $l)>{{ $l }}</option>@endforeach
                </select>
            </div>
        </div>
        {{-- Where the survey is (user, 2026-11-06). Optional, as the location fields above are.
             Not shown for a Bulk request: its beacons go to several sites (user, 2026-11-09). --}}
        <div id="brqMapBlock" @if (old('request_type') === 'bulk') style="display:none" @endif>
            <span class="ks-label">Location on the Map</span>
            <p class="ks-help" style="margin:0 0 6px;">Optional map pin. Selecting an LGA places the pin near its approximate center; drag it to the survey location.</p>
            <div id="brqMap"></div>
            <p class="ks-help" style="margin:6px 0 0;">Approximate center data: geoBoundaries (GRID3), via <a href="https://github.com/andresgmg/World-GeoJSON" target="_blank" rel="noopener">World GeoJSON</a>, CC BY 4.0.</p>
            <div class="flex flex-wrap items-center justify-between gap-3" style="margin-top:6px;">
                <span class="ks-help" id="brqPinText">No pin yet.</span>
                <span class="flex gap-2">
                    <button type="button" class="ks-btn ks-btn-light" id="brqPinLga" style="padding:6px 12px;">Pin on Map</button>
                    <button type="button" class="ks-btn ks-btn-light" id="brqLocate" style="padding:6px 12px;">Use my location</button>
                    <button type="button" class="ks-btn ks-btn-light" id="brqClear" style="padding:6px 12px;" hidden>Remove pin</button>
                </span>
            </div>
            <input type="hidden" name="latitude" id="brqLat" value="{{ old('latitude') }}">
            <input type="hidden" name="longitude" id="brqLng" value="{{ old('longitude') }}">
            @error('latitude')<div class="ks-error">{{ $message }}</div>@enderror
        </div>
        <div>
            <label class="ks-label" for="remarks">Remarks</label>
            <textarea class="ks-input" id="remarks" name="remarks" rows="3" maxlength="2000">{{ old('remarks') }}</textarea>
        </div>
        <div class="flex justify-end">
            <button class="ks-btn ks-btn-primary" id="brqSend" data-no-jobs="{{ $jobs ? '0' : '1' }}" @disabled($blocked || (! $jobs && old('request_type') !== 'bulk'))>
                {{ $blocked ? 'Use your balance first' : (! $jobs && old('request_type') !== 'bulk' ? 'No Job No yet' : 'Send to the Surveyor General') }}
            </button>
        </div>
    </form>
@endsection

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
// TP No.: searchable list; Other opens the required specify box (development standard 6).
(function () {
    var sel = document.getElementById('tp_no'), other = document.getElementById('tp_no_other');
    if (!sel || !other) return;
    function sync() { var on = sel.value === 'Other'; other.style.display = on ? '' : 'none'; other.required = on; if (!on) other.value = ''; }
    if (window.jQuery && jQuery.fn.select2) {
        jQuery(sel).select2({ width: '100%', placeholder: 'Search or select TP No.…', allowClear: true }).on('change', sync);
    } else {
        sel.addEventListener('change', sync);
    }

    // The list follows the Beacon Type (user, 2026-11-20): Public layouts or Private layouts.
    // A TP No. from the other list is cleared; Other and its typed value stay.
    var lists = {};
    try { lists = JSON.parse(sel.dataset.lists || '{}'); } catch (e) {}
    var shownType = (document.getElementById('layout_type') || {}).value || 'Private';
    window.ksTpForType = function () {
        var type = (document.getElementById('layout_type') || {}).value || 'Private';
        if (type === shownType) return;
        shownType = type;
        var keep = sel.value, nos = lists[type] || [];
        while (sel.options.length) sel.remove(0);
        sel.add(new Option('Search or select TP No.…', ''));
        nos.forEach(function (no) { sel.add(new Option(no, no)); });
        sel.add(new Option('Other (specify)', 'Other'));
        sel.value = (keep === 'Other' || nos.indexOf(keep) !== -1) ? keep : '';
        if (window.jQuery) jQuery(sel).trigger('change'); else sync();
    };
    var beacon = document.getElementById('layout_type');
    if (beacon) beacon.addEventListener('change', window.ksTpForType);
})();
</script>
<script>
// Job No: fill plot, district and LGA from the job; clear what the previous job filled (rule 5).
(function () {
    var job = document.getElementById('job_no');
    if (!job) return;
    var filled = {};
    job.addEventListener('change', function () {
        var o = job.options[job.selectedIndex] || {}, d = o.dataset || {};
        var plot = document.getElementById('plot_no'), lga = document.getElementById('lga'), district = document.getElementById('district');
        if (plot) { if (filled.plot && plot.value === filled.plot) plot.value = ''; if (d.plot && !plot.value) plot.value = d.plot; filled.plot = d.plot || ''; }
        if (lga) {
            if (filled.lga && lga.value === filled.lga) lga.value = '';
            var match = d.lga ? Array.prototype.find.call(lga.options, function (x) { return x.value.toLowerCase() === d.lga.toLowerCase(); }) : null;
            if (match && !lga.value) lga.value = match.value;
            filled.lga = match ? match.value : '';
            lga.dispatchEvent(new Event('change'));
        }
        if (district && window.jQuery) {
            var $d = window.jQuery(district);
            if (filled.district && district.value === filled.district) $d.val('').trigger('change');
            if (d.district && !district.value) {
                if (!Array.prototype.some.call(district.options, function (x) { return x.value === d.district; })) district.appendChild(new Option(d.district, d.district));
                $d.val(d.district).trigger('change');
            }
            filled.district = d.district || '';
        }
    });
})();
(function () {
    var district = document.getElementById('district'), districtOther = document.getElementById('district_other'),
        requestType = document.getElementById('request_type'), lgaField = document.getElementById('lga'),
        requestTypeOpen = document.getElementById('requestTypeOpen'), requestTypeDialog = document.getElementById('requestTypeDialog');
    function syncRequestLocation() {
        var single = requestType && requestType.value === 'single';
        if (district) district.required = single;
        if (lgaField) lgaField.required = single;
        document.querySelectorAll('[data-single-required]').forEach(function (el) {
            el.style.display = single ? '' : 'none';
        });
        // No map for a Bulk request; a pin dropped before switching is cleared, not sent.
        var bulk = requestType && requestType.value === 'bulk', mapBlock = document.getElementById('brqMapBlock');
        // Job No: needed for a Single request only; hidden and not sent for Bulk.
        var jobBlock = document.getElementById('brqJobBlock'), jobSel = document.getElementById('job_no'), send = document.getElementById('brqSend');
        if (jobBlock) jobBlock.style.display = bulk ? 'none' : '';
        if (jobSel) { jobSel.required = !bulk; jobSel.disabled = bulk; }
        if (send && send.textContent.trim() !== 'Use your balance first') {
            var noJob = send.dataset.noJobs === '1' && !bulk;
            send.disabled = noJob;
            send.textContent = noJob ? 'No Job No yet' : 'Send to the Surveyor General';
        }
        if (mapBlock) {
            mapBlock.style.display = bulk ? 'none' : '';
            document.dispatchEvent(new CustomEvent(bulk ? 'brq:map-hidden' : 'brq:map-shown'));
        }
    }
    if (requestType) {
        syncRequestLocation();
    }
    if (requestTypeOpen && requestTypeDialog && typeof requestTypeDialog.showModal === 'function') {
        var requestTypeValue = document.getElementById('requestTypeValue');
        var requestTypeClose = document.getElementById('requestTypeClose');
        requestTypeOpen.addEventListener('click', function () {
            requestTypeDialog.showModal();
            var selected = requestTypeDialog.querySelector('[data-request-type="' + (requestType.value || 'single') + '"]');
            if (selected) selected.focus();
        });
        requestTypeClose.addEventListener('click', function () { requestTypeDialog.close(); requestTypeOpen.focus(); });
        requestTypeDialog.addEventListener('click', function (event) {
            if (event.target === requestTypeDialog) requestTypeDialog.close();
        });
        var beaconSelect = document.getElementById('layout_type');
        // Payment details: required for Private, optional (no checks) for Public (user, 2026-11-19).
        function syncPayment() {
            var pub = beaconSelect && beaconSelect.value === 'Government';
            ['amount_paid', 'payment_date', 'payment_evidence'].forEach(function (id) {
                var el = document.getElementById(id);
                if (!el) return;
                el.required = !pub;
                if (id === 'amount_paid') { if (pub) { el.removeAttribute('min'); el.removeAttribute('max'); el.removeAttribute('step'); } else { el.min = '0.01'; el.max = '9999999999999.99'; el.step = '0.01'; } }
                if (id === 'payment_date') { if (pub) el.removeAttribute('max'); else el.max = @json(now()->toDateString()); }
            });
            document.querySelectorAll('.ks-pay-req').forEach(function (s) { s.style.display = pub ? 'none' : ''; });
        }
        if (beaconSelect) { beaconSelect.addEventListener('change', syncPayment); syncPayment(); }
        // The button reads both choices: "Single request · Private".
        function showChoice() {
            var rt = requestType.value, bt = beaconSelect ? beaconSelect.value : 'Private';
            requestTypeValue.textContent = rt
                ? (rt === 'single' ? 'Single request' : 'Bulk request') + ' · ' + (bt === 'Government' ? 'Public' : 'Private')
                : 'Choose Single or Bulk…';
        }
        function mark(attr, option) {
            requestTypeDialog.querySelectorAll('[' + attr + ']').forEach(function (choice) {
                var selected = choice === option;
                choice.classList.toggle('selected', selected);
                choice.setAttribute('aria-pressed', selected ? 'true' : 'false');
            });
        }
        requestTypeDialog.querySelectorAll('[data-request-type]').forEach(function (option) {
            option.addEventListener('click', function () {
                requestType.value = option.dataset.requestType;
                mark('data-request-type', option);
                syncRequestLocation();
                showChoice();
            });
        });
        requestTypeDialog.querySelectorAll('[data-beacon-type]').forEach(function (option) {
            option.addEventListener('click', function () {
                if (beaconSelect) beaconSelect.value = option.dataset.beaconType;
                mark('data-beacon-type', option);
                showChoice();
                syncPayment();
                if (window.ksTpForType) window.ksTpForType();
            });
        });
        // The form's Beacon Type dropdown and the pop-up stay in step.
        if (beaconSelect) beaconSelect.addEventListener('change', function () {
            mark('data-beacon-type', requestTypeDialog.querySelector('[data-beacon-type="' + beaconSelect.value + '"]'));
            showChoice();
        });
        document.getElementById('requestTypeDone').addEventListener('click', function () {
            if (!requestType.value) {
                var first = requestTypeDialog.querySelector('[data-request-type]');
                if (first) first.focus();
                return;
            }
            requestTypeDialog.close();
            requestTypeOpen.focus();
        });
        @if ($errors->has('request_type'))
            requestTypeDialog.showModal();
        @else
            if (new URLSearchParams(window.location.search).get('request_type_dialog') === '1') {
            requestTypeDialog.showModal();
            }
        @endif
    }
    if (district && window.jQuery && jQuery.fn.select2) {
        jQuery(district).select2({
            width: '100%',
            placeholder: 'Search or select district…',
            ajax: {
                url: district.dataset.url,
                dataType: 'json',
                delay: 250,
                data: function (params) { return { q: params.term || '', page: params.page || 1 }; },
                processResults: function (data) { return data; },
                cache: true
            }
        });
        jQuery(district).on('change', function () {
            var other = district.value === 'Other';
            districtOther.style.display = other ? '' : 'none';
            districtOther.disabled = !other;
            districtOther.required = other;
            if (!other) districtOther.value = '';
        });
    } else if (district) {
        district.disabled = true;
        districtOther.disabled = true;
        document.getElementById('districtSearchError').style.display = '';
    }

    var box = document.getElementById('brqMap');
    if (!box) return;
    var lat = document.getElementById('brqLat'), lng = document.getElementById('brqLng'), text = document.getElementById('brqPinText'),
        clear = document.getElementById('brqClear'), locate = document.getElementById('brqLocate'),
        pinLga = document.getElementById('brqPinLga');
    // The map is optional: without it (no connection to the map server) the form still sends.
    if (!window.L) { box.style.display = 'none'; locate.hidden = true; pinLga.hidden = true; text.textContent = 'The map could not load. You can still send the request.'; return; }

    var map = L.map(box, { center: [12.0022, 8.5920], zoom: 10, minZoom: 6, maxZoom: 19 });
    var lgaCenters = @json(\App\Services\Survey\KanoLgaMapCenters::CENTERS), lga = document.getElementById('lga');
    var street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' });
    var satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: 'Imagery &copy; Esri' }).addTo(map);
    L.control.layers({ 'Street': street, 'Satellite': satellite }, null, { collapsed: false }).addTo(map);

    var pin = null;
    function place(ll) {
        if (!pin) {
            pin = L.marker(ll, { draggable: true, keyboard: false }).addTo(map);
            pin.on('dragend', function () { place(pin.getLatLng()); });
        }
        pin.setLatLng(ll);
        lat.value = ll.lat.toFixed(7);
        lng.value = ll.lng.toFixed(7);
        text.textContent = 'Pin at ' + ll.lat.toFixed(6) + ', ' + ll.lng.toFixed(6);
        clear.hidden = false;
    }
    function placeAtLga(name) {
        var center = lgaCenters[name];
        if (!name) {
            text.textContent = 'Select an LGA to pin its approximate center.';
            return false;
        }
        if (!center) {
            text.textContent = 'Could not find the approximate center for ' + name + '. Click the map to place a pin.';
            return false;
        }
        var ll = L.latLng(center[0], center[1]);
        place(ll);
        map.invalidateSize();
        map.setView(ll, 12);
        text.textContent = 'Pin placed near the center of ' + name + '. Drag it to the exact survey location.';
        return true;
    }
    map.on('click', function (e) { place(e.latlng); });
    // Request type switched (see syncRequestLocation): Bulk drops the pin; showing again needs a resize.
    document.addEventListener('brq:map-hidden', function () { if (lat.value || lng.value || pin) clear.click(); });
    document.addEventListener('brq:map-shown', function () { map.invalidateSize(); });
    lga.addEventListener('change', function () { placeAtLga(lga.value); });
    pinLga.addEventListener('click', function () { placeAtLga(lga.value); });
    clear.addEventListener('click', function () {
        if (pin) { map.removeLayer(pin); pin = null; }
        lat.value = ''; lng.value = '';
        text.textContent = 'No pin yet.';
        clear.hidden = true;
    });
    locate.addEventListener('click', function () {
        if (!navigator.geolocation) { text.textContent = 'This browser cannot give your location. Click the map instead.'; return; }
        navigator.geolocation.getCurrentPosition(function (p) {
            var ll = L.latLng(p.coords.latitude, p.coords.longitude);
            place(ll);
            map.setView(ll, Math.max(map.getZoom(), 16));
        }, function () { text.textContent = 'Your location is not available. Click the map instead.'; });
    });
    // Back from a failed save: the pin stays.
    if (lat.value && lng.value) {
        var back = L.latLng(parseFloat(lat.value), parseFloat(lng.value));
        place(back);
        map.setView(back, 16);
    } else if (lga.value) {
        placeAtLga(lga.value);
    }
})();
// One send per click: the button locks while the request goes (a double tap sent BRQ-2026-0006/0007).
(function () {
    var sendBtn = document.getElementById('brqSend');
    if (!sendBtn || !sendBtn.form) return;
    sendBtn.form.addEventListener('submit', function () {
        setTimeout(function () { sendBtn.disabled = true; sendBtn.textContent = 'Sending…'; }, 0);
    });
})();
</script>
@endpush
