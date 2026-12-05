{{-- Access road on the Plan pop-up (Kunle, 2026-11-22): every plot has one, on one, two or three sides. Each side of
     the plotted plot is a tick box; the ticked ones go as road_sides (a comma list) and are kept on the plan for all
     three prints (App\Services\Survey\PlanAccessRoad). A road drawn on the Digital Plotting map ticks its sides.
     The Plan button carries data-road = {sides: [{from, to, m}], on: [i]}; spRoadFill() / spRoadKeep() are called by
     the pop-up's open and submit. Included in the Application Plan and the Final Survey Plan forms. --}}
<div class="sv-group"><i class="fas fa-road"></i><span>Access road</span></div>
<div class="form-group" style="grid-column: 1 / -1;" data-road-box>
    <label>Sides on the access road <span class="text-red-500">*</span></label>
    <input type="hidden" name="road_sides" value="">
    <div data-road-list style="display:flex;flex-wrap:wrap;gap:6px 18px;"></div>
    <p class="helper-text" data-road-note style="margin:4px 0 0;"></p>
</div>
{{-- The road's label and width on the print (Kunle, 2026-11-23): the label between the two lines, or above / below
     the road an offset from it. Filled from the plan (Road properties on the Digital Plotting map, or saved here). --}}
<div class="form-group" data-road-style>
    <label>Road label</label>
    <input type="text" name="road_label" maxlength="60" placeholder="Blank = no label">
</div>
<div class="form-group" data-road-style>
    <label>Road width (metres on the ground)</label>
    <input type="number" name="road_width" min="2" max="100" step="0.5" placeholder="As drawn (6 mm on the sheet)">
</div>
<div class="form-group" data-road-style>
    <label>Label position</label>
    <select name="road_pos">
        @foreach (\App\Services\Survey\PlanAccessRoad::POSITIONS as $k => $t)
            <option value="{{ $k }}">{{ $t }}</option>
        @endforeach
    </select>
</div>
<div class="form-group" data-road-style>
    <label>Label offset from the road's edge (metres)</label>
    <input type="number" name="road_offset" min="0" max="200" step="0.5" value="0">
</div>
<div class="form-group" data-road-style>
    <label>Label size (pt; 11 = normal)</label>
    <input type="number" name="road_size" min="6" max="40" step="1" value="11">
</div>
@once
<script>
(function () {
    var ticked = function (box) {
        return Array.prototype.filter.call(box.querySelectorAll('[data-road-side]'), function (c) { return c.checked; })
            .map(function (c) { return Number(c.getAttribute('data-road-side')); });
    };
    // The hidden list follows the boxes; with sides to tick and none ticked, Save & Print is held (the browser says why).
    var sync = function (box) {
        var on = ticked(box), boxes = box.querySelectorAll('[data-road-side]');
        box.querySelector('[name="road_sides"]').value = on.join(',');
        if (boxes.length) boxes[0].setCustomValidity(on.length ? '' : 'Tick at least one side: every plot has an access road.');
    };
    document.addEventListener('change', function (e) {
        var c = e.target.closest && e.target.closest('[data-road-side]');
        if (c) sync(c.closest('[data-road-box]'));
    });
    var read = function (btn) {
        try { return JSON.parse((btn && btn.getAttribute('data-road')) || '{}') || {}; } catch (e) { return {}; }
    };
    // Fill the boxes from the row: the plot's sides, the saved ones ticked. Clears the last row's.
    window.spRoadFill = function (form, btn) {
        var box = form.querySelector('[data-road-box]');
        if (!box) return;
        var d = read(btn), sides = Array.isArray(d.sides) ? d.sides : [], on = (Array.isArray(d.on) ? d.on : []).map(Number);
        var list = box.querySelector('[data-road-list]');
        list.innerHTML = '';
        sides.forEach(function (s, i) {
            var lab = document.createElement('label');
            lab.style.cssText = 'display:inline-flex;width:auto;gap:6px;align-items:center;font-size:13px;font-weight:500;margin:0;white-space:nowrap;cursor:pointer;';
            var c = document.createElement('input');
            c.type = 'checkbox';
            c.style.cssText = 'width:16px;height:16px;min-width:16px;flex:none;margin:0;padding:0;';
            c.setAttribute('data-road-side', i);
            c.checked = on.indexOf(i) !== -1;
            lab.appendChild(c);
            lab.appendChild(document.createTextNode('Side ' + (i + 1) + ': ' + s.from + ' → ' + s.to + ' (' + Number(s.m).toFixed(2) + ' m)'));
            list.appendChild(lab);
        });
        box.querySelector('[data-road-note]').textContent = sides.length
            ? 'Tick every side the road runs along. The print draws it there as double lines with its label (below).'
            : 'No sides yet: the plan needs at least three beacons with X / Y before the road can be drawn.';
        // The road's label settings, from the plan.
        var st = d.style || {}, set = function (n, v) { var el = form.querySelector('[name="' + n + '"]'); if (el) el.value = v; };
        set('road_label', st.label !== undefined && st.label !== null ? st.label : 'ACCESS ROAD');
        set('road_width', st.width_m || '');
        set('road_pos', st.pos || 'centre');
        set('road_offset', st.offset_m || 0);
        set('road_size', st.size || 11);
        var off = form.querySelector('[name="road_offset"]');
        if (off) off.disabled = (st.pos || 'centre') === 'centre';
        sync(box);
    };
    document.addEventListener('change', function (e) {
        if (e.target && e.target.name === 'road_pos') {
            var off = e.target.form && e.target.form.querySelector('[name="road_offset"]');
            if (off) off.disabled = e.target.value === 'centre';
        }
    });
    // After Save & Print: keep the ticks on the row, so reopening shows them.
    window.spRoadKeep = function (form, btn) {
        var box = form.querySelector('[data-road-box]');
        if (!box || !btn) return;
        var d = read(btn), v = function (n) { var el = form.querySelector('[name="' + n + '"]'); return el ? el.value : ''; };
        d.on = ticked(box);
        d.style = { label: v('road_label').trim(), width_m: v('road_width') ? Number(v('road_width')) : null, pos: v('road_pos') || 'centre',
            offset_m: Number(v('road_offset')) || 0, size: Number(v('road_size')) || 11 };
        btn.setAttribute('data-road', JSON.stringify(d));
    };
})();
</script>
@endonce
