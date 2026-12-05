@extends('surveyor_portal.layouts.portal')

@section('title', 'Generate Plan · ' . $plan->upload_ref . ' — KN-MLPP-SG Portal')
@section('heading', 'Generate Plan · ' . $plan->upload_ref)

{{-- Digital Upload, Stage 1 step 3 on the portal (Kunle, 2026-12-02; user, same day: "we have to update the portal too"):
     the Application Plan's details, copied from KLAES's Application Plan pop-up (_application_plan_form). Here the
     surveyor fills in the application; the office-use entries (Checked by, Passed by, Rank, Date, Amount Paid,
     Receipt No.) are left to the office. The file is looked up by its number only: the records' plot comes back, never
     the owner (user's pick, 2026-12-02), so Name of Applicant is typed. Save keeps the details; the printout is then on
     the plan's page, to print and upload at step 4. --}}
@php
    use App\Models\Survey\SurveyApplicationPlan as AP;
    $apPlanNos = AP::planNoChoices();
    $v = fn ($k) => old($k, $ap[$k] ?? '');
    // A saved value not on a list shows as Other with it in the specify box (development standard 6).
    $pick = function ($k, array $list) use ($v) {
        $val = (string) $v($k);
        if (old($k) !== null) return [$val, (string) old($k . '_other', '')];
        if ($val === '') return ['', ''];
        foreach ($list as $o) if (mb_strtolower($o) === mb_strtolower($val)) return [$o, ''];

        return [AP::OTHER, $val];
    };
    [$purpose, $purposeOther] = $pick('purpose', AP::PURPOSES);
    [$planNo, $planNoOther] = $pick('plan_no', $apPlanNos);
    $sheets = array_map('trim', explode('/', (string) ($ap['map_sheet'] ?? '')));
    $metric = old('ap_sheet_metric', collect($sheets)->first(fn ($c) => in_array(strtoupper($c), \App\Services\Survey\MapSheets::METRIC, true)));
    $imperial = old('ap_sheet_imperial', collect($sheets)->first(fn ($c) => array_key_exists(strtoupper($c), \App\Services\Survey\MapSheets::IMPERIAL)));
    $ground = $v('ground_open');
    $drawnSame = old('drawn_by') === null ? (trim((string) $v('drawn_by')) === '' || mb_strtolower(trim((string) $v('drawn_by'))) === mb_strtolower(trim((string) $v('surveyed_by')))) : false;
@endphp

@section('main')
<style>
    /* The access road partial is KLAES's; its classes, on the portal. */
    #apPortal .sv-group { grid-column: 1 / -1; display: flex; gap: 8px; align-items: center; font-weight: 800; font-size: 14px; color: #0f172a; border-bottom: 1px solid #e5e7eb; padding-bottom: 6px; margin-top: 6px; }
    #apPortal .form-group label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 4px; }
    #apPortal .form-group input[type=text], #apPortal .form-group input[type=number], #apPortal .form-group select { width: 100%; border: 1.5px solid #d1d5db; border-radius: 8px; padding: 8px 10px; font-size: 14px; }
    #apPortal .helper-text { font-size: 12.5px; color: #6b7280; }
    #apPortal .ap-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
    #apPortal .ap-wide { grid-column: span 2; }
    @media (max-width: 760px) { #apPortal .ap-grid { grid-template-columns: 1fr; } #apPortal .ap-wide { grid-column: auto; } }
</style>
<div style="display:grid;gap:14px;">
    <div><a class="ks-btn" href="{{ route('surveyor-portal.survey-plans.show', $plan->id) }}"><i data-lucide="arrow-left" class="w-4 h-4"></i> Back to {{ $plan->upload_ref }}</a></div>

    @if ($errors->any())
        <div class="ks-card p-4" style="border-color:#fecaca;background:#fef2f2;color:#991b1b;">
            @foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach
        </div>
    @endif

    <form method="POST" id="apPortal" action="{{ route('surveyor-portal.survey-plans.application-plan.save', $plan->id) }}" class="ks-card p-6" style="display:grid;gap:14px;"
          data-road="{{ json_encode($road) }}">
        @csrf
        <p class="ks-help" style="margin:0;">Stage 1 · Step 3 of 4. What KLAES already has is filled in. Fill in the rest, then <b>Save</b>: the details are kept for this plan, and the printed Application Plan is on the plan's page to print and upload (step 4). Blank entries print as lines to fill by hand.</p>
        <div class="ap-grid">
            <div class="sv-group"><span>Plan</span></div>
            <div>
                <label class="ks-label">Plan Type</label>
                <input class="ks-input" value="Application Plan" readonly style="background:#f8fafc;">
            </div>

            <div class="sv-group"><span>Application</span></div>
            {{-- The land file by its number only (user, 2026-12-02): Find checks it is in the records and fills the plot. --}}
            <div class="ap-wide">
                <label class="ks-label" for="apFileNo">File Number</label>
                <div style="display:flex;gap:6px;">
                    <input class="ks-input" id="apFileNo" name="file_number" value="{{ $v('file_number') }}" maxlength="120" placeholder="e.g. CON-RES-2026-111" autocomplete="off" style="flex:1;min-width:0;">
                    <button type="button" class="ks-btn" id="apFind" data-url="{{ route('surveyor-portal.survey-plans.lookup-file') }}"><i data-lucide="search" class="w-4 h-4"></i> Find</button>
                </div>
                <p class="ks-help" id="apFileNote" style="margin-top:4px;">Type the full file number and press Find. Only the plot number comes back from the records.</p>
                @error('file_number')<p class="ks-error">{{ $message }}</p>@enderror
            </div>
            <div><label class="ks-label">Serial No. (Code sur C of B)</label><input class="ks-input" name="serial_no" value="{{ $v('serial_no') }}" maxlength="120"></div>
            <div>
                <label class="ks-label" for="apPurpose">Purpose (For …)</label>
                <select class="ks-input" id="apPurpose" name="purpose" data-ap-other="apPurposeOther">
                    <option value="">— Select —</option>
                    @foreach (AP::PURPOSES as $pu)<option value="{{ $pu }}" @selected($purpose === $pu)>{{ $pu }}</option>@endforeach
                    <option value="{{ AP::OTHER }}" @selected($purpose === AP::OTHER)>Other</option>
                </select>
            </div>
            <div id="apPurposeOther"><label class="ks-label">Specify purpose <span class="ks-req">*</span></label><input class="ks-input" name="purpose_other" value="{{ $purposeOther }}" maxlength="300">@error('purpose_other')<p class="ks-error">{{ $message }}</p>@enderror</div>
            <div><label class="ks-label">Name of Applicant</label><input class="ks-input" name="applicant" value="{{ $v('applicant') }}" maxlength="120"></div>
            <div class="ap-wide"><label class="ks-label">Address</label><input class="ks-input" name="address" value="{{ $v('address') }}" maxlength="300"></div>

            <div class="sv-group"><span>Plot and plan</span></div>
            <div><label class="ks-label" for="apPlotNo">Plot No.</label><input class="ks-input" id="apPlotNo" name="plot_no" value="{{ $v('plot_no') }}" maxlength="120" placeholder="From the file, or type it"></div>
            <div class="ap-wide"><label class="ks-label">Location</label><input class="ks-input" name="location" value="{{ $v('location') }}" maxlength="300"></div>
            <div><label class="ks-label">Map Sheet (Metric)</label>
                <select class="ks-input ap-search" name="ap_sheet_metric" data-placeholder="Search sheet…">
                    <option value="">— Select sheet —</option>
                    @foreach (\App\Services\Survey\MapSheets::METRIC as $c)<option value="{{ $c }}" @selected(strtoupper((string) $metric) === $c)>{{ $c }}</option>@endforeach
                </select></div>
            <div><label class="ks-label">Map Sheet (Imperial)</label>
                <select class="ks-input ap-search" name="ap_sheet_imperial" data-placeholder="Search sheet…">
                    <option value="">— Select sheet —</option>
                    @foreach (\App\Services\Survey\MapSheets::IMPERIAL as $c => $n)<option value="{{ $c }}" @selected(strtoupper((string) $imperial) === $c)>{{ $c }} · {{ $n }}</option>@endforeach
                </select></div>
            <div><label class="ks-label">Scale</label>
                <select class="ks-input" name="scale">
                    <option value="">Auto (largest that fits the frame)</option>
                    @foreach (AP::SCALES as $sc)<option value="{{ $sc }}" @selected((string) $v('scale') === (string) $sc)>1:{{ number_format($sc) }}</option>@endforeach
                </select></div>
            <div><label class="ks-label">Plan No.</label>
                <select class="ks-input ap-search" name="plan_no" data-ap-other="apPlanNoOther" data-placeholder="Search Plan No.…">
                    <option value="">— Select —</option>
                    @foreach ($apPlanNos as $pn)<option value="{{ $pn }}" @selected($planNo === $pn)>{{ $pn }}</option>@endforeach
                    <option value="{{ AP::OTHER }}" @selected($planNo === AP::OTHER)>Other</option>
                </select></div>
            <div id="apPlanNoOther"><label class="ks-label">Specify Plan No. <span class="ks-req">*</span></label><input class="ks-input" name="plan_no_other" value="{{ $planNoOther }}" maxlength="120">@error('plan_no_other')<p class="ks-error">{{ $message }}</p>@enderror</div>
            <div><label class="ks-label">MS No.</label><input class="ks-input" name="ms_no" value="{{ $v('ms_no') }}" maxlength="120"></div>
            <div class="ap-wide"><label class="ks-label">Reference</label><input class="ks-input" name="reference" value="{{ $v('reference') }}" maxlength="120"></div>

            @include('survey_module.survey_plans._plan_road_sides')

            <div class="sv-group"><span>Ground</span></div>
            <div><label class="ks-label">The ground is open</label>
                <select class="ks-input" name="ground_open" id="apGround">
                    <option value="">— Select —</option>
                    <option value="Yes" @selected($ground === 'Yes')>Yes</option>
                    <option value="No" @selected($ground === 'No')>No</option>
                </select></div>
            <div class="ap-lies"><label class="ks-label">(i) Layout Plan No.</label><input class="ks-input" name="layout_plan_no" value="{{ $v('layout_plan_no') }}" maxlength="120"></div>
            <div class="ap-lies"><label class="ks-label">(ii) Government Item No.</label><input class="ks-input" name="government_item_no" value="{{ $v('government_item_no') }}" maxlength="120"></div>
            <div class="ap-lies"><label class="ks-label">(iii) Certificate of Occupancy No.</label><input class="ks-input" name="cofo_no" value="{{ $v('cofo_no') }}" maxlength="120"></div>
            <div class="ap-lies"><label class="ks-label">(iv) Application Plan No.</label><input class="ks-input" name="application_plan_no" value="{{ $v('application_plan_no') }}" maxlength="120"></div>

            <div class="sv-group"><span>Survey</span></div>
            <div><label class="ks-label">Surveyed by</label><input class="ks-input" name="surveyed_by" id="apSurveyed" value="{{ $v('surveyed_by') }}" maxlength="120"></div>
            <div><label class="ks-label">Drawn by</label><input class="ks-input" name="drawn_by" id="apDrawn" value="{{ $v('drawn_by') }}" maxlength="120">
                <label class="ks-help" style="display:flex;gap:6px;align-items:center;margin-top:4px;"><input type="checkbox" id="apDrawnSame" @checked($drawnSame)> Same as Surveyed by</label></div>
            <p class="ks-help" style="grid-column:1 / -1;margin:0;">Checked by, Passed by, Rank, Date, Amount Paid and Receipt No. are filled in by the office.</p>
        </div>
        <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
            <a class="ks-btn" href="{{ route('surveyor-portal.survey-plans.show', $plan->id) }}"><i data-lucide="x" class="w-4 h-4"></i> Cancel</a>
            <button class="ks-btn ks-btn-primary" type="submit"><i data-lucide="save" class="w-4 h-4"></i> Save</button>
        </div>
    </form>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
@endpush

@push('scripts')
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
window.addEventListener('load', function () {
    var form = document.getElementById('apPortal'), OTHER = @json(AP::OTHER);
    if (!form) return;
    // The long lists are searchable.
    if (window.jQuery && jQuery.fn.select2) jQuery(form).find('.ap-search').each(function () { jQuery(this).select2({ width: '100%', placeholder: this.dataset.placeholder || '' }); });
    // "Other" reveals its required specify box; any other choice hides and disables it (development standard 6).
    var others = function () {
        form.querySelectorAll('[data-ap-other]').forEach(function (sel) {
            var box = document.getElementById(sel.getAttribute('data-ap-other')), inp = box.querySelector('input'), on = sel.value === OTHER;
            box.style.display = on ? '' : 'none';
            inp.disabled = !on; inp.required = on;
        });
    };
    form.querySelectorAll('[data-ap-other]').forEach(function (s) { s.addEventListener('change', others); });
    if (window.jQuery) jQuery(form).on('change', '[data-ap-other]', others);
    others();
    // The four "if No it lies on" entries show only when the ground is not open.
    var ground = document.getElementById('apGround');
    var lies = function () {
        var no = ground.value === 'No';
        form.querySelectorAll('.ap-lies').forEach(function (g) { g.style.display = no ? '' : 'none'; g.querySelector('input').disabled = !no; });
    };
    ground.addEventListener('change', lies);
    lies();
    // Drawn by follows Surveyed by while "Same as Surveyed by" is ticked.
    var surveyed = document.getElementById('apSurveyed'), drawn = document.getElementById('apDrawn'), same = document.getElementById('apDrawnSame');
    var drawnSync = function () {
        drawn.readOnly = same.checked;
        drawn.style.background = same.checked ? '#f8fafc' : '';
        if (same.checked) drawn.value = surveyed.value.trim();
    };
    same.addEventListener('change', drawnSync);
    surveyed.addEventListener('input', drawnSync);
    drawnSync();
    // The access road sides, from the plan.
    if (window.spRoadFill) window.spRoadFill(form, form);
    // Find: the file number in the records? Its plot fills a blank Plot No. Never the owner.
    var fileNo = document.getElementById('apFileNo'), note = document.getElementById('apFileNote'), plot = document.getElementById('apPlotNo'), find = document.getElementById('apFind');
    var tell = function (text, colour) { note.textContent = text; note.style.color = colour || ''; };
    var look = function () {
        var no = fileNo.value.trim();
        if (no === '') { tell('Type the full file number and press Find. Only the plot number comes back from the records.'); return; }
        tell('Looking up ' + no + '…');
        fetch(find.dataset.url + '?file_number=' + encodeURIComponent(no), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
            .then(function (d) {
                if (!d.found) { tell(no + ' is not in the records. Check the number, or leave it blank.', '#b91c1c'); return; }
                if (d.plot && plot.value.trim() === '') plot.value = d.plot;
                tell(no + ' is in the records' + (d.plot ? ': plot ' + d.plot + '.' : ' (no plot number recorded).'), '#047857');
            })
            .catch(function () { tell('The file number could not be checked just now. It is checked again on Save.', '#b45309'); });
    };
    find.addEventListener('click', look);
    fileNo.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); look(); } });
    // A changed number clears the last file's note (development standard 5).
    fileNo.addEventListener('input', function () { tell('Press Find to check the number.'); });
});
</script>
@endpush
