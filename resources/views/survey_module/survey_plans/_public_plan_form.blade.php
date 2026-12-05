{{-- Public Plan pop-up (user, 2026-11-21): plans sent to GKN are public; they print in the format of the Ministry's samples,
     GURJIYA (Final Survey Plan, a single plot) and BIGGIE 1 (Layout / Composite Plan). The Application Plan is the private one.
     Opened from a row's menu; what KLAES holds for the upload comes filled in, the rest is typed. Save & Print stores the
     entries (survey_public_plans) and opens the print in a new tab. Rows carry them in data-pp (SurveyPublicPlan::entriesFor).
     Since Kunle's three plan types (2026-11-21) the row menu has Final Survey Plan and Final Survey Plan (Composite), for
     every plan, private or public; the button's data-pp-kind-set picks the kind and names the pop-up. --}}
@php
    use App\Models\Survey\SurveyApplicationPlan as AP;
    use App\Models\Survey\SurveyPublicPlan as PP;
    $ppTpNos = AP::planNoChoices();
    $ppPeople = AP::peopleChoices();
    $ppPerson = function (string $name, string $label, string $kind = '') use ($ppPeople) {
        $k = $kind !== '' ? ' data-pp-kind="' . $kind . '"' : '';
        return '<div class="form-group"' . $k . '><label>' . e($label) . '</label><select name="' . $name . '" data-pp-other="pp_' . $name . '_box" data-placeholder="Search name…">'
            . '<option value="">— Select —</option>'
            . collect($ppPeople)->map(fn ($p) => '<option value="' . e($p) . '">' . e($p) . '</option>')->implode('')
            . '<option value="' . e(AP::OTHER) . '">Other</option></select></div>'
            . '<div class="form-group" id="pp_' . $name . '_box"' . $k . '><label>Specify ' . e($label) . ' <span class="text-red-500">*</span></label><input type="text" name="' . $name . '_other" maxlength="120"></div>';
    };
@endphp
<style>
    #ppPicker { grid-column: span 2 !important; }
    @media (max-width: 640px) { #ppPicker { grid-column: 1 / -1 !important; } }
</style>
<form method="POST" id="ppForm" action="" target="_blank" class="farmer-entry-form"
      data-sv-modal="Final Survey Plan" data-sv-modal-size="lg" data-sv-modal-static>
    @csrf
    <p class="helper-text" style="margin:0 0 12px;">
        <b id="ppRef"></b> · In the Ministry's format. What KLAES already has is filled in. Fill in the rest,
        then <b>Save &amp; Print</b>. Blank entries print as dotted lines to fill by hand.
    </p>
    <div class="form-grid cols-3">
        <div class="sv-group"><i class="fas fa-file-alt"></i><span>Plan</span></div>
        <div class="form-group">
            <label>Plan Type <span class="text-red-500">*</span></label>
            <select name="kind" id="ppKind" required data-no-search>
                {{-- Application Plan here too (Kunle, 2026-11-22): picking it opens the Application Plan card on the same plan. --}}
                @if (AP::installed())<option value="application">Application Plan</option>@endif
                @foreach (PP::KINDS as $k)<option value="{{ $k }}">{{ PP::KIND_LABELS[$k] ?? $k }}</option>@endforeach
            </select>
        </div>
        @include('survey_module.partials._file_picker', ['id' => 'pp', 'name' => 'file_number', 'value' => null, 'label' => 'File Number', 'fill' => ['title' => 'ppGranted', 'plot' => 'ppPlotNo']])
        <div class="form-group"><label>Computation No.</label><input type="text" name="computation_no" maxlength="120" placeholder="e.g. LKN/CON/AG/2008/62"></div>
        <div class="form-group"><label>Plan No.</label><input type="text" name="plan_no" maxlength="120" placeholder="Blank = same as Computation No."></div>

        <div class="sv-group"><i class="fas fa-heading"></i><span>Title</span></div>
        <div class="form-group" data-pp-kind="single" style="grid-column: span 2;"><label>Land granted to</label><input type="text" name="granted_to" id="ppGranted" maxlength="300"></div>
        <div class="form-group" data-pp-kind="layout" style="grid-column: span 2;"><label>Layout description</label><input type="text" name="description" maxlength="300" placeholder="e.g. Medium Density Residential Layout Plots (2008 - 2021)"></div>
        <div class="form-group" data-pp-kind="layout">
            <label>Based on approved TP No.</label>
            <select name="tp_no" class="sv-searchable" data-pp-other="ppTpOther">
                <option value="">— Select —</option>
                @foreach ($ppTpNos as $tp)<option value="{{ $tp }}">{{ $tp }}</option>@endforeach
                <option value="{{ AP::OTHER }}">Other</option>
            </select>
        </div>
        <div class="form-group" id="ppTpOther" data-pp-kind="layout"><label>Specify TP No. <span class="text-red-500">*</span></label><input type="text" name="tp_no_other" maxlength="120"></div>
        <div class="form-group"><label>At (place)</label><input type="text" name="place" maxlength="120"></div>
        <div class="form-group"><label>District</label><input type="text" name="district" maxlength="120"></div>
        <div class="form-group"><label>LGA</label><input type="text" name="lga" maxlength="120"></div>
        <div class="form-group"><label>Plot No.</label><input type="text" name="plot_no" id="ppPlotNo" maxlength="120" placeholder="From the file, or type it"></div>

        <div class="sv-group"><i class="fas fa-drafting-compass"></i><span>Drawing</span></div>
        <div class="form-group">
            <label>Scale</label>
            <select name="scale" data-no-search>
                <option value="">Auto (largest that fits)</option>
                @foreach (AP::SCALES as $sc)<option value="{{ $sc }}">1:{{ number_format($sc) }}</option>@endforeach
            </select>
        </div>
        <div class="form-group"><label>Origin</label><input type="text" name="origin" maxlength="120" placeholder="e.g. Minna L - 40"></div>
        <div class="form-group">
            <label>UTM co-ordinates of</label>
            <select name="coord_beacon" id="ppCoordBeacon" data-no-search><option value="">— None —</option></select>
        </div>
        <div class="form-group" data-pp-kind="layout"><label>Total No. of Plots</label><input type="number" name="total_plots" min="1" step="1"></div>
        <div class="form-group" style="grid-column: span 2;"><label>Note</label><input type="text" name="note" maxlength="300" placeholder="e.g. D3496A-D3497A is 8.50m @162° 49'"></div>

        @include('survey_module.survey_plans._plan_road_sides')

        <div class="sv-group"><i class="fas fa-user-tie"></i><span>Surveyor</span></div>
        {!! $ppPerson('surveyor', 'Surveyor') !!}
        <div class="form-group"><label>Registration No.</label><input type="text" name="reg_no" maxlength="120"></div>
        <div class="form-group"><label>Date</label><input type="date" name="survey_date"></div>

        <div class="sv-group"><i class="fas fa-user-check"></i><span>Office</span></div>
        {!! $ppPerson('surveyed_by', 'Surveyed by', 'layout') !!}
        {!! $ppPerson('drawn_by', 'Drawn (Charted) by') !!}
        {!! $ppPerson('checked_by', 'Checked by') !!}
        {!! $ppPerson('passed_by', 'Passed by') !!}

        <div class="sv-group"><i class="fas fa-th"></i><span>This survey lies on</span></div>
        <div class="form-group"><label>Metric sheet No.</label>
            <select name="metric_sheet" class="sv-searchable" data-placeholder="Search sheet…">
                <option value="">— Select sheet —</option>
                @foreach (\App\Services\Survey\MapSheets::METRIC as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
            </select></div>
        <div class="form-group"><label>Metric sheet scale</label><input type="text" name="metric_scale" maxlength="120" placeholder="e.g. 1:2,000"></div>
        <div class="form-group"><label>Imperial sheet</label>
            <select name="imperial_sheet" class="sv-searchable" data-placeholder="Search sheet…">
                <option value="">— Select sheet —</option>
                @foreach (\App\Services\Survey\MapSheets::IMPERIAL as $c => $n)<option value="{{ $c }}">{{ $c }} · {{ $n }}</option>@endforeach
            </select></div>
        <div class="form-group"><label>Imperial sheet scale</label><input type="text" name="imperial_scale" maxlength="120"></div>
        <div class="form-group" style="grid-column: span 2;"><label>Plan prepared by</label><input type="text" name="prepared_by" maxlength="300"></div>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('ppForm').classList.remove('open')"><i class="fas fa-times"></i> Close</button></div>
        <div class="right"><button class="btn btn-success" type="submit"><i class="fas fa-print"></i> Save &amp; Print</button></div>
    </div>
</form>
<script>
(function () {
    var form = document.getElementById('ppForm');
    if (!form) return;
    var OTHER = @json(AP::OTHER), current = null, kind = document.getElementById('ppKind');
    var jq = function (sel) { if (window.jQuery) jQuery(sel).trigger('change.select2'); };
    // Other reveals its required specify box (development standard 6); hidden kinds' entries are not sent.
    var others = function () {
        form.querySelectorAll('[data-pp-other]').forEach(function (sel) {
            var box = document.getElementById(sel.getAttribute('data-pp-other')), inp = box.querySelector('input');
            var on = sel.value === OTHER && !sel.disabled;
            box.style.display = on ? '' : 'none';
            inp.disabled = !on; inp.required = on;
        });
    };
    // Single plot (GURJIYA) or layout (BIGGIE 1): each shows only its own entries.
    var kinds = function () {
        var layout = kind.value === @json(PP::KIND_LAYOUT);
        form.querySelectorAll('[data-pp-kind]').forEach(function (g) {
            var on = (g.getAttribute('data-pp-kind') === 'layout') === layout;
            g.style.display = on ? '' : 'none';
            g.querySelectorAll('input, select').forEach(function (el) { el.disabled = !on; });
        });
        others();
    };
    // Application Plan closes this card and opens that one; the other two kinds stay here and rename the card.
    var kindSwitch = function () {
        if (kind.value === 'application') {
            if (!current || !window.spOpenApplicationPlan || !form.classList.contains('open')) return;
            kind.value = @json(PP::KIND_SINGLE);
            form.classList.remove('open');
            if (window.spRoadKeep) window.spRoadKeep(form, current);
            current.removeAttribute('data-pp-kind-set');
            window.spOpenApplicationPlan(current);
            return;
        }
        var head = form.closest('.sv-modal') && form.closest('.sv-modal').querySelector('.sv-modal-head h4');
        if (head && kind.options[kind.selectedIndex]) head.textContent = kind.options[kind.selectedIndex].text;
        kinds();
    };
    kind.addEventListener('change', kindSwitch);
    if (window.jQuery) jQuery(form).on('change', '#ppKind', kindSwitch);
    form.querySelectorAll('[data-pp-other]').forEach(function (sel) { sel.addEventListener('change', others); });
    if (window.jQuery) jQuery(form).on('change', '[data-pp-other]', others);

    window.spOpenPublicPlan = function (btn) {
        current = btn;
        var d = {}, beacons = [];
        try { d = JSON.parse(btn.getAttribute('data-pp') || '{}'); } catch (e) {}
        try { beacons = JSON.parse(btn.getAttribute('data-pp-beacons') || '[]'); } catch (e) {}
        form.action = btn.getAttribute('data-pp-save');
        document.getElementById('ppRef').textContent = btn.getAttribute('data-pp-ref') || '';
        // The beacon list for the UTM co-ordinates line: this plan's own beacons.
        var cb = document.getElementById('ppCoordBeacon');
        cb.length = 1;
        beacons.forEach(function (b) { cb.add(new Option(b, b)); });
        if (window.svFilePicker) window.svFilePicker.reset('pp');
        form.querySelectorAll('input[name], select[name]').forEach(function (el) {
            if (el.name === '_token' || /_other$/.test(el.name)) return;
            var val = d[el.name] !== undefined && d[el.name] !== null ? String(d[el.name]) : '';
            if (el.hasAttribute('data-pp-other')) {
                // A saved value that is not on the list shows as Other, with it in the specify box (any case).
                var hit = val === '' ? null : Array.prototype.find.call(el.options, function (o) { return o.value !== OTHER && o.value.toLowerCase() === val.toLowerCase(); });
                el.value = hit ? hit.value : (val === '' ? '' : OTHER);
                form.querySelector('[name="' + el.name + '_other"]').value = hit || val === '' ? '' : val;
            } else if (el.tagName === 'SELECT') {
                el.value = Array.prototype.some.call(el.options, function (o) { return o.value === val && o.value !== 'application'; }) ? val : (el.name === 'kind' ? @json(PP::KIND_SINGLE) : '');
            } else {
                el.value = val;
            }
        });
        // Final Survey Plan or Final Survey Plan (Composite), as picked on the row menu.
        var want = btn.getAttribute('data-pp-kind-set');
        if (want) kind.value = want;
        var head = form.closest('.sv-modal') && form.closest('.sv-modal').querySelector('.sv-modal-head h4');
        if (head) head.textContent = kind.options[kind.selectedIndex] ? kind.options[kind.selectedIndex].text : 'Final Survey Plan';
        jq(form.querySelectorAll('select'));
        kinds();
        // Granted to / Plot No. follow the plan's file: filled from the records when blank, a saved value stays.
        var no = (d.file_number || '').trim();
        if (window.svFilePicker && no !== '' && ((d.granted_to || '').trim() === '' || (d.plot_no || '').trim() === '')) window.svFilePicker.apply('pp', no, true);
        if (window.spRoadFill) window.spRoadFill(form, btn);
        window.svModal ? window.svModal.open('ppForm') : form.classList.add('open');
    };
    // The print opens in a new tab; keep what was typed on the row, so reopening shows it, and close the pop-up.
    form.addEventListener('submit', function () {
        if (!current) return;
        var d = {};
        form.querySelectorAll('input[name], select[name]').forEach(function (el) {
            if (el.name === '_token' || /_other$/.test(el.name)) return;
            d[el.name] = el.disabled ? '' : el.value;
            if (el.hasAttribute('data-pp-other') && el.value === OTHER) d[el.name] = form.querySelector('[name="' + el.name + '_other"]').value.trim();
        });
        current.setAttribute('data-pp', JSON.stringify(d));
        if (window.spRoadKeep) window.spRoadKeep(form, current);
        setTimeout(function () { form.classList.remove('open'); }, 50);
    });
})();
</script>
