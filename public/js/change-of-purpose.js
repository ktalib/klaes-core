/**
 * Change of Purpose - full client-side logic
 * Covers: tab switching, 3-step application wizard, approve/reject,
 *         view application, acknowledgement sheet, commission confirmation.
 */
(function () {
    'use strict';

    var csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    var COP_TOTAL_STEPS = 3;
    var copStep = 1;
    var selectedFileRecord = null;
    var commissionRecordId = null; // ID of the record currently being commissioned
    var copCurrentPurpose = '';    // the selected file's purpose, from applicant-details

    function copSamePurpose(a, b) {
        var norm = function (v) { return String(v || '').trim().replace(/\s+/g, ' ').toUpperCase(); };
        return norm(a) !== '' && norm(a) === norm(b);
    }

    function copSetCurrentPurpose(value) {
        copCurrentPurpose = value || '';
        var el = document.getElementById('cop-current-purpose');
        if (el) el.value = copCurrentPurpose;
    }

    /* ----------------------------------------
       Land-use helpers
       ---------------------------------------- */
    var LAND_USE_MAP = {
        'RES': 'Residential',   'RESIDENTIAL': 'Residential',
        'COM': 'Commercial',    'COMMERCIAL': 'Commercial',
        'IND': 'Industrial',    'INDUSTRIAL': 'Industrial',
        'AGR': 'Agricultural',  'AG': 'Agricultural',  'AGRIC': 'Agricultural', 'AGRICULTURAL': 'Agricultural',
        'MIX': 'Mixed Use',     'MIXED': 'Mixed Use'
    };

    var KNOWN_PREFIXES = ['RES','COM','IND','AGR','AGRIC','AG','MIX','MIXED',
                          'RESIDENTIAL','COMMERCIAL','INDUSTRIAL','AGRICULTURAL'];

    function detectLandUseLabel(fileNo) {
        if (!fileNo) return '';
        var u = fileNo.toUpperCase().trim();
        var m = u.match(new RegExp('^(?:ST|CON)-(' + KNOWN_PREFIXES.join('|') + ')-', 'i'));
        if (m && LAND_USE_MAP[m[1]]) return LAND_USE_MAP[m[1]];
        m = u.match(new RegExp('^(' + KNOWN_PREFIXES.join('|') + ')-', 'i'));
        if (m && LAND_USE_MAP[m[1]]) return LAND_USE_MAP[m[1]];
        return '';
    }

    function detectLandUseCode(fileNo) {
        if (!fileNo) return '';
        var u = fileNo.toUpperCase().trim();
        var m = u.match(new RegExp('^(?:ST|CON)-(' + KNOWN_PREFIXES.join('|') + ')-', 'i'));
        if (m && LAND_USE_MAP[m[1]]) return m[1];
        m = u.match(new RegExp('^(' + KNOWN_PREFIXES.join('|') + ')-', 'i'));
        if (m && LAND_USE_MAP[m[1]]) return m[1];
        return '';
    }

    function computeNewFileNo(oldFileNo, newPurpose) {
        if (!oldFileNo || !newPurpose) return null;
        var old = oldFileNo.toUpperCase().trim();
        var np  = newPurpose.toUpperCase().trim();
        var pat = '(' + KNOWN_PREFIXES.join('|') + ')';
        var m;
        m = old.match(new RegExp('^(ST)-' + pat + '-(.+)$', 'i'));
        if (m) return m[1] + '-' + np + '-' + m[3];
        m = old.match(new RegExp('^(CON)-' + pat + '-(.+)$', 'i'));
        if (m) return m[1] + '-' + np + '-' + m[3];
        m = old.match(new RegExp('^' + pat + '-(.+)$', 'i'));
        if (m) return np + '-' + m[2];
        return null;
    }

    /* ----------------------------------------
       Land Use / Purpose dynamic dropdowns
       ---------------------------------------- */
    var copLandUsesCache = null; // [{id, name, prefixes:[]}]

    function copFetchLandUses(cb) {
        if (copLandUsesCache) { cb(copLandUsesCache); return; }
        fetch('/api/reference/land-uses', { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                copLandUsesCache = res.success ? res.data : [];
                cb(copLandUsesCache);
            })
            .catch(function () { cb([]); });
    }

    function copPopulateLandUseSelect(landUses) {
        var sel = document.getElementById('cop-land-use-id');
        if (!sel) return;
        var current = sel.value;
        sel.innerHTML = '<option value="">- Select New Land Use -</option>';
        (landUses || []).forEach(function (lu) {
            var opt = document.createElement('option');
            opt.value = lu.id;
            opt.textContent = lu.name;
            if (String(lu.id) === String(current)) opt.selected = true;
            sel.appendChild(opt);
        });
    }

    function copOnLandUseChange(landUseId) {
        var purposeSel = document.getElementById('cop-new-purpose');
        var purposeCode = document.getElementById('cop-purpose');
        if (!purposeSel) return;

        // Reset purpose code
        if (purposeCode) purposeCode.value = '';

        if (!landUseId) {
            purposeSel.innerHTML = '<option value="">- Select Land Use First -</option>';
            purposeSel.disabled = true;
            return;
        }

        // Set prefix code from cached land use data
        if (copLandUsesCache) {
            var lu = copLandUsesCache.find(function (l) { return String(l.id) === String(landUseId); });
            if (lu && lu.prefixes && lu.prefixes.length > 0 && purposeCode) {
                purposeCode.value = lu.prefixes[0].toUpperCase();
            }
        }

        purposeSel.innerHTML = '<option value="">Loading...</option>';
        purposeSel.disabled = true;

        fetch('/api/reference/purposes?landuseid=' + landUseId, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                purposeSel.innerHTML = '<option value="">- Select New Purpose -</option>';
                (res.data || []).forEach(function (p) {
                    var opt = document.createElement('option');
                    opt.value = p.name;
                    opt.textContent = p.name;
                    purposeSel.appendChild(opt);
                });
                purposeSel.disabled = false;
            })
            .catch(function () {
                purposeSel.innerHTML = '<option value="">- Failed to load -</option>';
                purposeSel.disabled = false;
            });
    }

    /* ----------------------------------------
       Tab switching
       ---------------------------------------- */
    window.copSwitchTab = function (tab, btn) {
        document.querySelectorAll('.cop-tab-panel').forEach(function (p) { p.classList.remove('active'); });
        document.querySelectorAll('.cop-tab-btn').forEach(function (b) { b.classList.remove('active'); });
        var panel = document.getElementById('cop-tab-' + tab);
        if (panel) panel.classList.add('active');
        if (btn) btn.classList.add('active');
    };

    /* ----------------------------------------
       Pre-filled field greying
       ---------------------------------------- */
    var PREFILL_READONLY = 'w-full px-4 py-3 rounded-xl border border-slate-200 bg-gray-100 text-sm text-slate-400 cursor-not-allowed cop-prefill';
    var PREFILL_DEFAULT  = 'w-full px-4 py-3 rounded-xl border border-slate-200 bg-slate-50 focus:border-blue-500 focus:ring-2 focus:ring-blue-100 transition text-sm cop-prefill';

    function greyOutPrefilled() {
        document.querySelectorAll('.cop-prefill').forEach(function (el) {
            if (el.value && el.value.trim()) { el.readOnly = true; el.className = PREFILL_READONLY; }
        });
    }

    function resetPrefilled() {
        document.querySelectorAll('.cop-prefill').forEach(function (el) {
            el.readOnly = false; el.className = PREFILL_DEFAULT;
        });
    }

    /* ----------------------------------------
       Property location preview + select helpers
       ---------------------------------------- */
    // Select an <option> whose value (or visible text) matches the given value,
    // case-insensitively. Returns true when a match was applied.
    function copSetSelectByValue(selectEl, value) {
        if (!selectEl || value == null) return false;
        var target = String(value).trim().toLowerCase();
        if (!target) return false;
        for (var i = 0; i < selectEl.options.length; i++) {
            var opt = selectEl.options[i];
            if (opt.value.trim().toLowerCase() === target ||
                opt.textContent.trim().toLowerCase() === target) {
                selectEl.selectedIndex = i;
                // Keep the Select2 widget (searchable dropdowns) in sync with
                // the programmatic selection without firing change handlers.
                if (window.jQuery && window.jQuery(selectEl).hasClass('select2-hidden-accessible')) {
                    window.jQuery(selectEl).trigger('change.select2');
                }
                return true;
            }
        }
        return false;
    }

    // Property-location dropdowns that offer an "Other" choice, paired with the
    // free-text box used to spell the value out.
    var COP_LOC_OTHER_FIELDS = [
        { select: 'cop-street',   other: 'cop-street-other'   },
        { select: 'cop-district', other: 'cop-district-other' },
        { select: 'cop-lga',      other: 'cop-lga-other'      }
    ];

    // Resolve one of those fields: either the dropdown value, or the free-text
    // "Other" input when "Other" is selected.
    function copResolveLocField(selectId, otherId) {
        var sel   = document.getElementById(selectId);
        var other = document.getElementById(otherId);
        if (!sel) return '';
        if ((sel.value || '').trim().toLowerCase() === 'other') {
            return (other?.value || '').trim();
        }
        return (sel.value || '').trim();
    }

    function copResolveStreet() {
        return copResolveLocField('cop-street', 'cop-street-other');
    }

    // Set a property-location field to `value`. When the value is not one of the
    // dropdown's options, fall back to "Other" + the free-text box so nothing is
    // silently dropped.
    function copSetLocValue(selectId, otherId, value) {
        var sel   = document.getElementById(selectId);
        var other = document.getElementById(otherId);
        if (!sel) return;
        if (copSetSelectByValue(sel, value)) {
            copToggleLocOther(selectId, otherId);
            return;
        }
        if (!other || !copSetSelectByValue(sel, 'Other')) return;
        other.value = String(value).trim();
        other.classList.remove('hidden');
    }

    // Writes the Full Property Location into the hidden `location` field and the
    // on-screen preview (they always mirror each other).
    //
    // Every location reaches the card through here, composed or backfilled, so
    // this is where the plot number comes out. A location backfilled from a file
    // record routinely opens with the plot ("1540, W/B PASS, KUMBOTSO, KANO
    // STATE"), which is the Plot No field repeated; the card's own Plot No is
    // handed to the stripper so the match is exact rather than shape-based.
    function copApplyLocation(fullLocation) {
        var value = (fullLocation || '').trim();
        if (value && window.PropertyLocation) {
            value = window.PropertyLocation.stripPlot(
                value,
                document.getElementById('cop-plot-no')?.value || ''
            );
        }
        var locEl = document.getElementById('cop-location');
        if (locEl) locEl.value = value;

        var preview = document.getElementById('cop-location-preview');
        if (!preview) return;
        if (value) {
            preview.textContent = value;
            preview.classList.remove('italic', 'text-slate-700');
            preview.classList.add('text-slate-800');
        } else {
            preview.textContent = 'No location details entered yet.';
            preview.classList.remove('text-slate-800');
            preview.classList.add('italic');
        }
    }

    // Builds the Full Property Location from the individual fields (street,
    // district, LGA, state). Used while the user fills the form manually.
    //
    // The plot number is deliberately NOT part of it. It has its own field on
    // this card, and repeating it inside the location only produced a leading
    // number that read as part of the address.
    function copUpdateLocationPreview() {
        var street   = copResolveStreet();
        var district = copResolveLocField('cop-district', 'cop-district-other');
        var lga      = copResolveLocField('cop-lga', 'cop-lga-other');
        var state    = (document.getElementById('cop-state')?.value || '').trim();
        copApplyLocation([street, district, lga, state].filter(Boolean).join(', '));
    }

    // Show/hide the "Other" text box of a property-location field.
    function copToggleLocOther(selectId, otherId) {
        var sel   = document.getElementById(selectId);
        var other = document.getElementById(otherId);
        if (!sel || !other) return;
        var isOther = (sel.value || '').trim().toLowerCase() === 'other';
        other.classList.toggle('hidden', !isOther);
        if (!isOther) other.value = '';
    }

    /* ----------------------------------------
       Wizard
       ---------------------------------------- */
    function setStep(step) {
        copStep = step;
        document.querySelectorAll('.cop-step').forEach(function (el) {
            el.classList.toggle('hidden', parseInt(el.dataset.step, 10) !== step);
        });
        for (var i = 1; i <= COP_TOTAL_STEPS; i++) {
            var circle = document.getElementById('cop-wizard-circle-' + i);
            var label  = document.getElementById('cop-wizard-label-' + i);
            if (circle) circle.className = 'w-9 h-9 rounded-full flex items-center justify-center border-2 transition-all duration-300 ' +
                (i <= step ? 'border-blue-500 bg-blue-500 text-white' : 'border-slate-300 bg-white text-slate-400');
            if (label) label.className = 'text-[11px] font-semibold mt-1.5 transition-colors duration-300 ' +
                (i <= step ? 'text-blue-600' : 'text-slate-400');
        }
        document.querySelectorAll('.cop-wizard-connector').forEach(function (conn) {
            var before = parseInt(conn.dataset.beforeStep, 10);
            var bar = conn.querySelector('.connector-bar');
            if (bar) bar.style.backgroundColor = before <= step ? 'rgb(59 130 246)' : 'rgb(226 232 240)';
        });
        document.getElementById('cop-prev-btn').disabled = step === 1;
        document.getElementById('cop-next-btn').classList.toggle('hidden', step === COP_TOTAL_STEPS);
        document.getElementById('cop-save-btn').classList.toggle('hidden', step !== COP_TOTAL_STEPS);
        if (step === COP_TOTAL_STEPS) populateReview();
    }

    window.copNextStep = function () {
        if (copStep === 1) {
            var fileNo      = (document.getElementById('cop-file-no')?.value || '').trim();
            var landUseId   = (document.getElementById('cop-land-use-id')?.value || '').trim();
            var newPurpose  = (document.getElementById('cop-new-purpose')?.value || '').trim();
            var purposeCode = (document.getElementById('cop-purpose')?.value || '').trim();
            if (!fileNo)     { Swal.fire({ icon: 'warning', title: 'Select a file number' }); return; }
            // A batch is two or more plots; one is the ordinary application.
            if (copBatchOn && copPlotCount() < 2) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Enter at least 2 plots',
                    text: 'Untick the box to raise an ordinary single-plot application.'
                });
                return;
            }
            if (!landUseId)  { Swal.fire({ icon: 'warning', title: 'Select a new land use' }); return; }
            if (!newPurpose) { Swal.fire({ icon: 'warning', title: 'Select a new purpose' }); return; }
            // A change may stay within the land use (RESIDENTIAL HIGH DENSITY -> LOW DENSITY);
            // only the same land use AND the same purpose is refused.
            var curCode = detectLandUseCode(fileNo);
            var sameUse = purposeCode && curCode && LAND_USE_MAP[curCode] === LAND_USE_MAP[purposeCode.toUpperCase()];
            if (sameUse && copSamePurpose(copCurrentPurpose, newPurpose)) {
                Swal.fire({ icon: 'warning', title: 'Same Land Use and Purpose', text: 'The new land use and purpose are the same as the current ones.' });
                return;
            }
            if (purposeCode && !computeNewFileNo(fileNo, purposeCode)) {
                Swal.fire({ icon: 'warning', title: 'Unsupported Format', text: 'Cannot compute new file number from this file number format.' });
                return;
            }
        }
        if (copStep === 2) {
            var name = (document.getElementById('cop-applicant-name')?.value || '').trim();
            if (!name) { Swal.fire({ icon: 'warning', title: 'Applicant name is required' }); return; }
        }
        if (copStep < COP_TOTAL_STEPS) setStep(copStep + 1);
    };

    window.copPrevStep = function () {
        if (copStep > 1) setStep(copStep - 1);
    };

    function copGetSelectedLandUseName() {
        var sel = document.getElementById('cop-land-use-id');
        if (!sel || !sel.value) return '';
        var opt = sel.options[sel.selectedIndex];
        return opt ? opt.textContent : '';
    }

    function populateReview() {
        var fileNo  = (document.getElementById('cop-file-no')?.value || '').trim();
        var knupdaStatus = document.querySelector('input[name="knupda_status"]:checked')?.value || 'Pending';
        var plotCount = copPlotCount();
        var rows = [
            ['Applicant',     document.getElementById('cop-applicant-name')?.value],
            ['Phone',         document.getElementById('cop-phone')?.value],
            ['File No',       fileNo],
            // The count is what makes this a batch, so the review states it plainly
            // along with what it will produce.
            ['Plots',         plotCount > 1 ? plotCount + ' plots — ' + plotCount + ' file numbers to be issued' : null],
            ['Current Use',   document.getElementById('cop-land-use')?.value],
            ['New Land Use',  copGetSelectedLandUseName()],
            ['New Purpose',   document.getElementById('cop-new-purpose')?.value],
            ['Plot No',       document.getElementById('cop-plot-no')?.value],
            ['Plan No',       document.getElementById('cop-plan-no')?.value],
            ['Location',      document.getElementById('cop-location')?.value],
            ['Land Size',     document.getElementById('cop-land-size')?.value ? document.getElementById('cop-land-size').value + ' Ha' : null],
            ['Address',       document.getElementById('cop-residential-address')?.value],
            ['Comment',       document.getElementById('cop-comment')?.value],
        ];
        var container = document.getElementById('cop-review-summary');
        if (container) container.innerHTML = rows.filter(function (r) { return r[1]; }).map(function (r) {
            return '<div class="flex gap-2"><strong class="shrink-0 w-32">' + safe(r[0]) + ':</strong><span>' + safe(r[1]) + '</span></div>';
        }).join('');
    }

    /* ----------------------------------------
       Modal open / close
       ---------------------------------------- */
    window.copOpenCreate = function () {
        resetForm();
        document.getElementById('cop-create-modal').classList.remove('hidden');
        setStep(1);
    };

    window.copCloseCreateModal = function () {
        document.getElementById('cop-create-modal').classList.add('hidden');
    };

    function resetForm() {
        var f = document.getElementById('cop-form');
        if (f) f.reset();
        // form.reset() clears the native selects; re-render their Select2 widgets.
        if (window.syncSearchableSelects) window.syncSearchableSelects(f);
        document.getElementById('cop-file-indicator')?.classList.add('hidden');
        document.getElementById('cop-file-details')?.classList.add('hidden');
        document.getElementById('cop-land-use').value = '';
        copSetCurrentPurpose('');
        document.getElementById('cop-purpose').value = '';
        document.getElementById('cop-res-addr-street-other-wrapper')?.classList.add('hidden');
        document.getElementById('cop-res-addr-district-other-wrapper')?.classList.add('hidden');
        COP_LOC_OTHER_FIELDS.forEach(function (f) {
            var other = document.getElementById(f.other);
            if (!other) return;
            other.value = '';
            other.classList.add('hidden');
        });
        document.getElementById('cop-residential-address').value = '';
        // Reset land use select
        var luSel = document.getElementById('cop-land-use-id');
        if (luSel) luSel.value = '';
        // Reset and disable purpose select
        var purSel = document.getElementById('cop-new-purpose');
        if (purSel) { purSel.innerHTML = '<option value="">- Select Land Use First -</option>'; purSel.disabled = true; }
        selectedFileRecord = null;
        copResetPlots();
        resetPrefilled();
        copUpdateLocationPreview();
        setStep(1);
    }


    /* ----------------------------------------
       Multi-plot Change of Purpose

       One file, several plots. The officer ticks the box and gives a count;
       there is nothing else to name, because the file and its details are
       already on this form.

       That count is the batch size the whole way through: commissioning fans
       the file out into that many new numbers and retires the source once.
       ---------------------------------------- */
    var copBatchOn = false;

    function copPlotEls() {
        return {
            toggle: document.getElementById('cop-batch-toggle'),
            qty:    document.getElementById('cop-plot-qty'),
            count:  document.getElementById('cop-plot-count'),
            badge:  document.getElementById('cop-batch-badge'),
            hint:   document.getElementById('cop-plots-hint'),
            fanout: document.getElementById('cop-plots-fanout')
        };
    }

    /** How many plots this application covers; 1 when the box is unticked. */
    function copPlotCount() {
        var els = copPlotEls();
        if (!copBatchOn || !els.qty) return 1;
        return Math.max(1, Math.min(200, parseInt(els.qty.value, 10) || 1));
    }

    function copRenderPlotCount() {
        var els = copPlotEls();
        var n = copPlotCount();

        if (els.count) els.count.textContent = String(n);
        if (els.badge) els.badge.classList.toggle('hidden', n < 2);

        // Say plainly what commissioning will do, so the count is never mistaken
        // for a fee multiplier or a note.
        if (els.fanout) {
            var file = (document.getElementById('cop-file-no')?.value || '').trim();
            if (n > 1 && file) {
                els.fanout.textContent = file + ' will be retired and ' + n
                    + ' new file numbers issued — one per plot.';
                els.fanout.classList.remove('hidden');
            } else {
                els.fanout.classList.add('hidden');
            }
        }
    }

    function copSetBatchMode(on) {
        copBatchOn = !!on;
        var els = copPlotEls();

        if (els.qty) {
            els.qty.disabled = !copBatchOn;
            els.qty.className = copBatchOn
                ? 'w-full px-3 py-2.5 rounded-lg border border-slate-300 bg-white text-sm font-bold text-slate-700 focus:border-blue-500 focus:ring-2 focus:ring-blue-100 transition'
                : 'w-full px-3 py-2.5 rounded-lg border border-slate-200 bg-slate-50 text-sm font-bold text-slate-400 cursor-not-allowed transition';
            // A batch is two or more; unticking returns the field to the single plot
            // it posts, so an untouched form still saves as an ordinary application.
            if (copBatchOn && (parseInt(els.qty.value, 10) || 1) < 2) els.qty.value = 2;
            if (!copBatchOn) els.qty.value = 1;
        }

        copRenderPlotCount();
    }

    function copResetPlots() {
        var els = copPlotEls();
        if (els.toggle) els.toggle.checked = false;
        copSetBatchMode(false);
    }

    /* ----------------------------------------
       Submit application
       ---------------------------------------- */
    window.copSubmitForm = async function () {
        var form = document.getElementById('cop-form');
        var formData = new FormData(form);
        // District / LGA post the free-text value when "Other" is selected.
        formData.set('district', copResolveLocField('cop-district', 'cop-district-other'));
        formData.set('lga', copResolveLocField('cop-lga', 'cop-lga-other'));

        try {
            var response = await fetch('/change-of-purpose' + (new URLSearchParams(window.location.search).get('mode') === 'land' ? '?mode=land' : ''), {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: formData
            });
            var payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || (payload.errors ? Object.values(payload.errors)[0][0] : 'Submission failed.'));
            copCloseCreateModal();
            await Swal.fire({
                icon: 'success',
                title: (payload.plot_count > 1) ? 'Batch Submitted' : 'Application Submitted',
                text: payload.message,
                timer: 2200,
                showConfirmButton: false
            });
            location.reload();
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Submission Failed', text: err.message });
        }
    };

    /* ----------------------------------------
       KAMMA Handshake Modal
       ---------------------------------------- */
    window.copOpenKnupdaModal = async function(id) {
        try {
            var response = await fetch('/change-of-purpose/' + id);
            var result = await response.json();
            if (result.success) {
                var data = result.data;
                Swal.fire({
                    title: 'KAMMA/Physical Planning Handshake',
                    html: `
                        <div class="text-left text-sm space-y-4 p-2">
                            <div class="bg-blue-50/50 rounded-2xl p-4 border border-blue-100 space-y-4">
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-[10px] font-bold text-blue-600 uppercase mb-1">Land Size (Ha)</label>
                                        <input type="number" id="knupda_land_size" oninput="copCalcCopFee(this)" class="w-full px-3 py-2 rounded-lg border border-blue-200 text-sm bg-white" value="${data.land_size || '0'}">
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold text-blue-600 uppercase mb-1">Application Fee (NGN)</label>
                                        <input type="text" id="knupda_fee_input" class="w-full px-3 py-2 rounded-lg border border-blue-200 text-sm font-bold bg-slate-100" value="${data.knupda_fee || '0'}" readonly>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-blue-600 uppercase mb-1">KAMMA/Physical Planning Approval</label>
                                    <div class="flex items-center gap-4 mt-2">
                                        <label class="flex items-center gap-2 cursor-pointer">
                                            <input type="radio" name="knupda_status" value="Approved" ${data.knupda_status === 'Approved' ? 'checked' : ''} class="w-4 h-4 text-emerald-600">
                                            <span class="text-xs font-medium text-slate-700">Approve</span>
                                        </label>
                                        <label class="flex items-center gap-2 cursor-pointer">
                                            <input type="radio" name="knupda_status" value="Declined" ${data.knupda_status === 'Declined' ? 'checked' : ''} class="w-4 h-4 text-red-600">
                                            <span class="text-xs font-medium text-slate-700">Decline</span>
                                        </label>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-blue-600 uppercase mb-1">Remarks</label>
                                    <textarea id="knupda_remarks_input" class="w-full px-3 py-2 rounded-lg border border-blue-200 text-sm bg-white" rows="2" placeholder="KAMMA/Physical Planning feedback...">${data.knupda_remarks || ''}</textarea>
                                </div>
                                <button onclick="copSaveKnupda(${data.id})" class="w-full py-2.5 bg-blue-600 text-white rounded-xl text-[10px] font-black uppercase hover:bg-blue-700 transition shadow-lg shadow-blue-500/20">
                                    Update KAMMA/Physical Planning Status
                                </button>
                            </div>
                        </div>
                    `,
                    width: 500,
                    showConfirmButton: false,
                    showCloseButton: true
                });
            }
        } catch (error) {
            Swal.fire('Error!', 'Failed to fetch details.', 'error');
        }
    };

    window.copSaveKnupda = async function(id) {
        var size = document.getElementById('knupda_land_size').value;
        var fee = document.getElementById('knupda_fee_input').value;
        var status = document.querySelector('input[name="knupda_status"]:checked')?.value || 'Pending';
        var remarks = document.getElementById('knupda_remarks_input').value;

        try {
            var response = await fetch('/change-of-purpose/' + id + '/knupda', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ land_size: size, knupda_fee: fee, knupda_status: status, knupda_remarks: remarks })
            });

            var result = await response.json();
            if (result.success) {
                await Swal.fire({ icon: 'success', title: 'Updated', text: 'KAMMA/Physical Planning status updated successfully.', timer: 1500, showConfirmButton: false });
                location.reload();
            } else {
                Swal.fire('Error', result.message || 'Failed to update KAMMA/Physical Planning status', 'error');
            }
        } catch (error) {
            Swal.fire('Error', 'An error occurred', 'error');
        }
    };

    /* ----------------------------------------
       Approve / Reject
       ---------------------------------------- */
    window.copOpenApprovalDecision = async function (btn) {
        var result = await Swal.fire({
            title: 'Approval decision',
            text: 'Choose whether to approve or reject this application.',
            input: 'radio',
            inputOptions: { approve: 'Approve', reject: 'Reject' },
            inputValidator: function (value) { return !value && 'Select an action to continue.'; },
            showCancelButton: true,
            confirmButtonText: 'Continue'
        });
        if (!result.isConfirmed) return;
        return result.value === 'approve' ? window.copApproveRecord(btn) : window.copRejectRecord(btn);
    };

    window.copApproveRecord = async function (btn) {
        var data = rowData(btn);
        if (!data || !data.id) return;
        var res = await Swal.fire({
            title: 'Approve Application?',
            text: 'This will move the application to the Initiate queue.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Approve',
            confirmButtonColor: '#16a34a'
        });
        if (!res.isConfirmed) return;
        try {
            var response = await fetch('/change-of-purpose/' + data.id + '/approve', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
            });
            var payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || 'Approval failed.');
            await Swal.fire({ icon: 'success', title: 'Approved', timer: 1200, showConfirmButton: false });
            location.reload();
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Failed', text: err.message });
        }
    };

    window.copRejectRecord = async function (btn) {
        var data = rowData(btn);
        if (!data || !data.id) return;
        var res = await Swal.fire({
            title: 'Reject Application',
            input: 'textarea',
            inputLabel: 'Reason for rejection (optional)',
            inputPlaceholder: 'Enter reason...',
            showCancelButton: true,
            confirmButtonText: 'Reject',
            confirmButtonColor: '#dc2626',
        });
        if (!res.isConfirmed) return;
        try {
            var response = await fetch('/change-of-purpose/' + data.id + '/reject', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify({ reason: res.value || '' })
            });
            var payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || 'Rejection failed.');
            await Swal.fire({ icon: 'info', title: 'Rejected', timer: 1200, showConfirmButton: false });
            location.reload();
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Failed', text: err.message });
        }
    };

    /* ----------------------------------------
       View Application
       ---------------------------------------- */
    window.copViewApplication = function (btn) {
        var data = rowData(btn);
        if (!data) return;

        var currentPurpose = safe(data.land_use || '-');
        var newLandUse = safe(LAND_USE_MAP[(data.purpose || '').toUpperCase()] || data.purpose || '-');
        var newPurpose = safe(data.new_purpose || '-');
        var statusRaw = (data.status || 'pending').toLowerCase();
        var statusColors = { pending: 'bg-amber-100 text-amber-700', approved: 'bg-green-100 text-green-700', rejected: 'bg-red-100 text-red-700', processing: 'bg-blue-100 text-blue-700', commissioned: 'bg-emerald-100 text-emerald-700' };
        var statusClass = statusColors[statusRaw] || 'bg-slate-100 text-slate-600';
        var dateStr = data.created_at ? data.created_at.substring(0, 10) : '-';

        var html = '';
        // Purpose change card
        html += '<div class="rounded-xl bg-gradient-to-r from-indigo-50 to-blue-50 border border-indigo-100 p-4">';
        html += '<p class="text-[10px] font-bold uppercase tracking-widest text-indigo-400 mb-3">Purpose Change</p>';
        html += '<div class="flex items-center gap-3">';
        html += '<div class="flex-1 text-center"><p class="text-[10px] text-slate-400 mb-1">Current Land Use</p><p class="text-sm font-bold text-slate-700">' + currentPurpose + '</p></div>';
        html += '<div class="w-8 h-8 rounded-full bg-indigo-100 flex items-center justify-center shrink-0"><i data-lucide="arrow-right" class="w-4 h-4 text-indigo-500"></i></div>';
        html += '<div class="flex-1 text-center"><p class="text-[10px] text-slate-400 mb-1">New Land Use</p><p class="text-sm font-bold text-indigo-600">' + newLandUse + '</p></div>';
        html += '</div>';
        html += '<div class="mt-3 pt-3 border-t border-indigo-100">';
        html += '<p class="text-[10px] text-slate-400 mb-1">New Purpose</p><p class="text-sm font-semibold text-slate-700">' + newPurpose + '</p>';
        html += '</div>';
        html += '</div>';

        // File & property details grid
        html += '<div class="grid grid-cols-2 gap-3">';
        html += '<div class="rounded-xl border border-slate-100 bg-slate-50/50 p-4">';
        html += '<p class="text-[10px] font-bold uppercase tracking-widest text-slate-400 mb-2">File Details</p>';
        html += '<div class="space-y-2">';
        html += '<div><p class="text-[10px] text-slate-400">File No</p><p class="text-sm font-semibold text-slate-800">' + safe(data.file_no || '-') + '</p></div>';
        html += '<div><p class="text-[10px] text-slate-400">Applicant</p><p class="text-sm font-semibold text-slate-800">' + safe(data.applicant_name || '-') + '</p></div>';
        html += '</div></div>';
        html += '<div class="rounded-xl border border-slate-100 bg-slate-50/50 p-4">';
        html += '<p class="text-[10px] font-bold uppercase tracking-widest text-slate-400 mb-2">Property Details</p>';
        html += '<div class="space-y-2">';
        html += '<div><p class="text-[10px] text-slate-400">Plot No</p><p class="text-sm font-semibold text-slate-800">' + safe(data.plot_no || '-') + '</p></div>';
        html += '<div><p class="text-[10px] text-slate-400">Plan No</p><p class="text-sm font-semibold text-slate-800">' + safe(data.plan_no || '-') + '</p></div>';
        html += '<div><p class="text-[10px] text-slate-400">Comment</p><p class="text-xs text-slate-600">' + safe(data.comment || '-') + '</p></div>';
        html += '<div class="bg-blue-50 p-2 rounded-lg border border-blue-100 mt-2">';
        html += '<p class="text-[10px] font-black text-blue-600 uppercase">Application Fee (NGN)</p>';
        html += '<p class="font-bold text-blue-700">₦' + (data.knupda_fee || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</p>';
        html += '</div>';
        html += '</div></div></div>';

        // Location Section
        html += '<div class="mt-4 pt-4 border-t border-slate-100">';
        html += '<p class="text-[10px] font-black text-slate-400 uppercase mb-1">Property Location</p>';
        // No plot number here: it has its own row in Property Details above, and
        // a full property location does not carry it. A stored location that
        // still leads with one is stripped on the way out.
        var viewLocation = (data.location || '') + (data.district ? ', ' + data.district : '') + (data.lga ? ', ' + data.lga : '') + (data.state ? ', ' + data.state : '');
        if (window.PropertyLocation) viewLocation = window.PropertyLocation.stripPlot(viewLocation, data.plot_no || '');
        html += '<p class="text-sm font-bold text-slate-700">' + viewLocation + '</p>';
        html += '</div>';

        var subtitle = document.getElementById('cop-view-subtitle');
        if (subtitle) subtitle.textContent = data.file_no ? 'File No: ' + data.file_no : '';
        var body = document.getElementById('cop-view-body');
        if (body) body.innerHTML = html || '<p class="text-slate-400 text-sm">No details available.</p>';
        document.getElementById('cop-view-modal').classList.remove('hidden');
        if (typeof lucide !== 'undefined') lucide.createIcons();
    };


    window.copGenerateApplication = async function(id) {
        try {
            const response = await fetch(`/change-of-purpose/${id}/generate-application`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
            });
            const res = await response.json();
            if (res.success) Swal.fire('Success', 'Application generated.', 'success');
        } catch (error) { Swal.fire('Error', 'Failed to generate', 'error'); }
    };

    /* copGenerateRecommendation lives further down — it opens the memo-details
       card before posting. */

    /* ----------------------------------------
       Acknowledgement
       ---------------------------------------- */
    window.copViewAcknowledgement = function (btn) {
        var data = rowData(btn);
        if (!data || !data.id) return;
        window.open('/change-of-purpose/' + data.id + '/acknowledgement/print', '_blank', 'width=900,height=700');
    };

    window.copPrintAcknowledgement = function () {
        window.print();
    };

    /* ----------------------------------------
       Commission  (uses shared commission-fileno modal)
       ---------------------------------------- */
    window.copOpenCommission = async function (btn) {
        var data = rowData(btn);
        if (!data || !data.id) return;
        try {
            var detailsResponse = await fetch('/change-of-purpose/' + data.id, { headers: { 'Accept': 'application/json' } });
            var detailsPayload = await detailsResponse.json();
            if (!detailsResponse.ok || !detailsPayload.success) throw new Error(detailsPayload.message || 'Could not load commissioning details.');
            data = detailsPayload.data;
        } catch (error) {
            Swal.fire('Error', error.message, 'error');
            return;
        }
        commissionRecordId = data.id;

        // Helper to set hidden fields in the shared modal form
        var setHidden = function (name, value) {
            var els = document.querySelectorAll('form#generateForm input[name="' + name + '"]');
            els.forEach(function (el) { el.value = value || ''; });
        };

        // Prefill source context
        setHidden('source', 'change_of_purpose');
        setHidden('sub_source', 'cop_' + data.id);
        setHidden('source_original_owner', data.applicant_name || '');

        // Force the Alpine component into Change of Purpose mode. Setting the
        // hidden "source" input's value above does not trigger Alpine's
        // reactivity, so applicationType must be set directly on the
        // component instance (same pattern used in instruments-capture.js).
        // changeOfPurposeAppId and originalFileNo must ALSO be set directly on
        // the component (x-model inputs reflect Alpine state, not the other
        // way around) — without this the backend never receives the link back
        // to this application, so it can't flip its status to "commissioned"
        // once the file number is generated.
        var modalContainer = document.querySelector('#generateModal [x-data="fileNumberGenerator()"]');
        var component = modalContainer && modalContainer._x_dataStack ? modalContainer._x_dataStack[0] : null;
        if (component) {
            // The id first: the applicationType watcher keeps Change of Purpose only once it is linked.
            component.changeOfPurposeAppId = data.id;
            component.applicationType = 'change_of_purpose';
            // The pop-up's Selected Application card (2026-12-03: it showed dashes).
            component.copApplicantName = data.applicant_name || '';
            component.copCurrentLandUse = data.land_use || '';
            component.copNewPurpose = data.purpose || '';
            component.originalFileNo = data.file_no || '';
            component.newPurpose = data.purpose || '';
            component.relatedFileNo = data.file_no || '';
            component.fileName = data.applicant_name || '';
            component.address = data.residential_address || data.address || '';
            component.phone_no = data.phone || data.phone_no || '';
            component.plotNo = data.plot_no || '';
            component.tpNo = data.tp_no || data.plan_no || '';
            component.tpSearchQuery = component.tpNo;
            component.tpIsOther = false;
            component.tpOtherValue = '';
            component.houseNo = data.house_no || '';
            component.streetName = data.street_name || '';
            component.district = data.district || '';
            component.lga = data.lga || '';
            component.location = data.location || '';
            component.latitude = data.latitude || '';
            component.longitude = data.longitude || '';
            component.$nextTick(function () {
                component.syncLocationSelects();
                var tpHidden = document.getElementById('generator_tp_no_val');
                if (tpHidden) tpHidden.value = component.tpNo;
            });

        }

        // Pre-select land use for the new purpose
        var purposeSelect = document.getElementById('landUse');
        if (purposeSelect && data.purpose) {
            var purposeLabel = LAND_USE_MAP[(data.purpose || '').toUpperCase()] || data.purpose;
            for (var i = 0; i < purposeSelect.options.length; i++) {
                if (purposeSelect.options[i].text.toLowerCase() === purposeLabel.toLowerCase() ||
                    purposeSelect.options[i].value.toLowerCase() === purposeLabel.toLowerCase()) {
                    purposeSelect.selectedIndex = i;
                    purposeSelect.dispatchEvent(new Event('change'));
                    break;
                }
            }
        }

        // Pre-fill the file name from the applicant
        var fileNameInput = document.getElementById('fileName');
        if (fileNameInput && data.applicant_name) {
            fileNameInput.value = data.applicant_name;
            fileNameInput.dispatchEvent(new Event('input'));
        }

        // Pre-fill location fields
        var locInput = document.getElementById('location');
        if (locInput && data.location) { locInput.value = data.location; }
        var plotInput = document.getElementById('plotNo');
        if (plotInput && data.plot_no) { plotInput.value = data.plot_no; }

        // Backfill the card's Purpose with the one picked on the CoP card. It is
        // selected once the land use's purposes have loaded (see setPrefillPurpose).
        if (component && typeof component.setPrefillPurpose === 'function') {
            component.setPrefillPurpose(data.new_purpose || '');
        }

        // Hide allocation source section (not relevant for COP)
        var allocSrc = document.getElementById('allocation-source-section');
        if (allocSrc) allocSrc.style.display = 'none';

        // Restore allocation source section when modal closes
        var origClose = window.closeGenerateModal;
        window.closeGenerateModal = function () {
            if (allocSrc) allocSrc.style.display = '';
            window.closeGenerateModal = origClose;
            return origClose.apply(this, arguments);
        };

        // Open the shared modal
        if (typeof window.openCommissionFileNoModal === 'function') {
            window.openCommissionFileNoModal();
        }
    };

    // Success callback — when the shared modal generates a file number,
    // update the COP record status to commissioned
    window.commissionFileNoSuccessCallback = function (response) {
        if (!commissionRecordId) return;
        var newFileNo = response?.fileNumber || response?.generated_file_number || '';

        fetch('/change-of-purpose/' + commissionRecordId + '/commission', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ new_file_no: newFileNo })
        })
        .then(function (r) { return r.json(); })
        .then(function (payload) {
            if (payload.success) {
                Swal.fire({ icon: 'success', title: 'Commissioned', text: payload.message || 'Change of purpose commissioned successfully.', timer: 2000, showConfirmButton: false });
                setTimeout(function () { location.reload(); }, 2200);
            }
        })
        .catch(function () {});
        commissionRecordId = null;
    };

    /* ----------------------------------------
       Delete
       ---------------------------------------- */
    window.copDelete = async function (btn) {
        var data = rowData(btn);
        if (!data || !data.id) return;
        var res = await Swal.fire({
            title: 'Delete Record?',
            text: 'This removes the application record only. No file number changes will be reversed.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, Delete',
            confirmButtonColor: '#dc2626'
        });
        if (!res.isConfirmed) return;
        try {
            var response = await fetch('/change-of-purpose/' + data.id, {
                method: 'DELETE',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
            });
            var payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || 'Delete failed.');
            await Swal.fire({ icon: 'success', title: 'Deleted', timer: 1200, showConfirmButton: false });
            location.reload();
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Failed', text: err.message });
        }
    };

    window.copGenerateApplication = async function (id) {
        var confirm = await Swal.fire({
            title: 'Generate Application?',
            text: "Are you sure you want to generate the application document?",
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Generate',
            confirmButtonColor: '#f97316'
        });

        if (!confirm.isConfirmed) return;

        try {
            var response = await fetch('/change-of-purpose/' + id + '/generate-application', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
            });
            var res = await response.json();
            if (res.success) {
                await Swal.fire('Success', 'Application generated. You can now print it.', 'success');
                location.reload();
            } else {
                Swal.fire('Error', res.message || 'Failed to generate application', 'error');
            }
        } catch (error) {
            Swal.fire('Error', 'Failed to generate application', 'error');
        }
    };

    /* ----------------------------------------
       Recommendation memo details card

       The printed memo needs folio page references, the site-plan measurements
       and the term of the existing grant — none of which the application form
       captures. The card collects them, saves them on the record and stamps
       recommendation_generated_at in the same request.
       ---------------------------------------- */
    window.copGenerateRecommendation = async function (id) {
        var data = {};
        try {
            var lookup = await fetch('/change-of-purpose/' + id, { headers: { 'Accept': 'application/json' } });
            var payload = await lookup.json();
            if (payload.success) data = payload.data || {};
        } catch (e) { /* card still opens empty — the fields are all optional */ }

        var result = await Swal.fire({
            title: 'Recommendation Details',
            width: 640,
            showCancelButton: true,
            confirmButtonText: 'Generate',
            confirmButtonColor: '#10b981',
            cancelButtonText: 'Cancel',
            focusConfirm: false,
            html: `
                <div class="text-left text-sm space-y-4 p-1">
                    <p class="text-xs text-slate-500">
                        These values print on the memo. Leave any of them blank to print a ruled space and fill it in by hand.
                    </p>

                    <div class="bg-slate-50 rounded-2xl p-4 border border-slate-200 space-y-4">
                        <div class="grid grid-cols-3 gap-3">
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Page (Application)</label>
                                <input type="text" id="rec_page_application" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="69" value="${escAttr(data.rec_page_application)}">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Page (Planning Letter)</label>
                                <input type="text" id="rec_page_planning" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="75" value="${escAttr(data.rec_page_planning)}">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Page (Site Plan)</label>
                                <input type="text" id="rec_page_site_plan" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="75" value="${escAttr(data.rec_page_site_plan)}">
                            </div>
                        </div>

                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">KANGIS / Alias No. <span class="normal-case font-normal text-slate-400">(printed in brackets after the title number)</span></label>
                            <input type="text" id="rec_title_alias" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="MNKL 02930" value="${escAttr(data.rec_title_alias || data.plan_no)}">
                        </div>
                    </div>

                    <div class="bg-slate-50 rounded-2xl p-4 border border-slate-200 space-y-3">
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Part A Measurements</label>
                            <textarea id="rec_measurement_a" rows="2" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="135.01m x 40.01m x 103.11m ... (6.443Ha)">${escAttr(data.rec_measurement_a)}</textarea>
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Part B Measurements <span class="normal-case font-normal text-slate-400">(optional)</span></label>
                            <textarea id="rec_measurement_b" rows="2" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="13.92m x 85.44m x 25.88m ... (0.1551Ha)">${escAttr(data.rec_measurement_b)}</textarea>
                        </div>
                    </div>

                    <div class="bg-slate-50 rounded-2xl p-4 border border-slate-200">
                        <div class="grid grid-cols-3 gap-3">
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Term (Years)</label>
                                <input type="number" id="rec_term_years" min="0" max="999" oninput="copCalcResidualTerm()" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="40" value="${escAttr(data.rec_term_years)}">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Commencing From</label>
                                <input type="date" id="rec_commencement_date" onchange="copCalcResidualTerm()" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" value="${escAttr(String(data.rec_commencement_date || '').slice(0, 10))}">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 uppercase mb-1">Residual Term (Years)</label>
                                <input type="number" id="rec_residual_years" min="0" max="999" class="w-full px-3 py-2 rounded-lg border border-slate-200 text-sm bg-white" placeholder="4" value="${escAttr(data.rec_residual_years)}">
                            </div>
                        </div>
                        <p class="text-[10px] text-slate-400 mt-2">Residual term is worked out from the term and commencement date; overwrite it if the file says otherwise.</p>
                    </div>
                </div>
            `,
            didOpen: function () {
                // Only auto-fill an empty residual term, never clobber a saved one.
                if (!document.getElementById('rec_residual_years').value) window.copCalcResidualTerm();
            },
            preConfirm: function () {
                var val = function (elId) { return (document.getElementById(elId).value || '').trim(); };
                return {
                    rec_page_application: val('rec_page_application'),
                    rec_page_planning: val('rec_page_planning'),
                    rec_page_site_plan: val('rec_page_site_plan'),
                    rec_title_alias: val('rec_title_alias'),
                    rec_measurement_a: val('rec_measurement_a'),
                    rec_measurement_b: val('rec_measurement_b'),
                    rec_term_years: val('rec_term_years'),
                    rec_commencement_date: val('rec_commencement_date'),
                    rec_residual_years: val('rec_residual_years')
                };
            }
        });

        if (!result.isConfirmed) return;

        // Blank inputs post as null so they clear a previously saved value
        // instead of failing the integer/date rules with an empty string.
        var body = {};
        Object.keys(result.value).forEach(function (k) {
            body[k] = result.value[k] === '' ? null : result.value[k];
        });

        try {
            var response = await fetch('/change-of-purpose/' + id + '/generate-recommendation', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json'
                },
                body: JSON.stringify(body)
            });
            var res = await response.json();
            if (res.success) {
                await Swal.fire('Success', 'Recommendation generated. You can now print it.', 'success');
                location.reload();
            } else {
                Swal.fire('Error', res.message || 'Recommendation could not be generated.', 'error');
            }
        } catch (error) {
            Swal.fire('Error', 'Failed to generate recommendation', 'error');
        }
    };

    /* Residual term = whole years left between today and (commencement + term). */
    window.copCalcResidualTerm = function () {
        var termEl = document.getElementById('rec_term_years');
        var startEl = document.getElementById('rec_commencement_date');
        var residualEl = document.getElementById('rec_residual_years');
        if (!termEl || !startEl || !residualEl) return;

        var term = parseInt(termEl.value, 10);
        var start = startEl.value ? new Date(startEl.value) : null;
        if (!term || !start || isNaN(start.getTime())) return;

        var expiry = new Date(start.getTime());
        expiry.setFullYear(expiry.getFullYear() + term);
        var years = Math.floor((expiry - new Date()) / (365.25 * 24 * 60 * 60 * 1000));
        residualEl.value = years > 0 ? years : 0;
    };

    /* ----------------------------------------
       Helpers
       ---------------------------------------- */
    function rowData(btn) {
        var tr = btn.closest('tr');
        if (!tr) return null;
        try { return JSON.parse(tr.getAttribute('data-record')); } catch (e) { return null; }
    }

    /* Escapes a value for use inside an HTML attribute. Unlike safe(), a missing
       value yields an empty string — these feed form inputs, not display text. */
    function escAttr(value) {
        if (value == null) return '';
        return String(value).replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
        });
    }

    function safe(value) {
        return (value == null ? '-' : String(value)).replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
        });
    }

    function showFileDetails(record) {
        var box = document.getElementById('cop-file-details');
        if (!box) return;
        box.classList.remove('hidden');
        document.getElementById('cop-det-filename').textContent = record.FileName || record.file_name || '-';
        // The file record's stored location routinely leads with the plot
        // number. It is not part of a full property location, so it comes out
        // here too — this box is the first place the user sees it.
        var detLocation = record.location || '';
        if (detLocation && window.PropertyLocation) {
            detLocation = window.PropertyLocation.stripPlot(detLocation, record.plot_no || '');
        }
        document.getElementById('cop-det-location').textContent = detLocation || '-';
        document.getElementById('cop-det-lga').textContent      = record.lga || '-';
        document.getElementById('cop-det-source').textContent   = record.SOURCE || record.source || '-';
    }

    /* ----------------------------------------
       Address builder
       ---------------------------------------- */
    function copIsOther(val) { return (val || '').trim().toLowerCase() === 'other'; }

    function copToggleOther(selectEl, wrapperId, otherEl) {
        var wrapper = document.getElementById(wrapperId);
        if (!wrapper || !selectEl) return;
        var show = copIsOther(selectEl.value);
        wrapper.classList.toggle('hidden', !show);
        if (!show && otherEl) otherEl.value = '';
    }

    function copSelectedOrOther(selectEl, otherEl) {
        if (!selectEl) return '';
        if (copIsOther(selectEl.value)) return (otherEl?.value || '').trim();
        return (selectEl.value || '').trim();
    }

    function copBuildAddress() {
        var prefix = 'cop_res_addr';
        var house   = (document.getElementById(prefix + '_house')?.value || '').trim();
        var plot    = (document.getElementById(prefix + '_plot')?.value || '').trim();
        var street  = document.getElementById(prefix + '_street');
        var streetO = document.getElementById(prefix + '_street_other');
        var dist    = document.getElementById(prefix + '_district');
        var distO   = document.getElementById(prefix + '_district_other');
        var lga     = (document.getElementById(prefix + '_lga')?.value || '').trim();
        var state   = (document.getElementById(prefix + '_state')?.value || '').trim();
        var streetVal = copSelectedOrOther(street, streetO);
        var distVal   = copSelectedOrOther(dist, distO);
        // House No and Plot No are separate entries. A house number belongs
        // in front of the street it is on ("12A ZOO ROAD"), while a plot number
        // is a cadastral reference that stands on its own, so the two cannot
        // simply be concatenated. The plot is labelled in the output because
        // "12A ZOO ROAD, 45, NASSARAWA" reads as a second house number.
        var streetLine = [house, streetVal].filter(Boolean).join(' ');
        var plotLine = plot ? (/^plot\b/i.test(plot) ? plot : 'PLOT ' + plot) : '';
        var built = [streetLine, plotLine, distVal, lga, state].filter(Boolean).join(', ').toUpperCase();
        var output = document.getElementById('cop-residential-address');
        if (!output) return;

        // The builder runs on every keystroke in its own fields, and the State box
        // defaults to KANO — so an address prefilled from the file record would be
        // rebuilt down to "KANO" the moment anything else on the form was touched.
        // It only overwrites once the officer has actually entered something of their
        // own; until then whatever was backfilled stands.
        var typed = [house, plot, streetVal, distVal, lga].filter(Boolean).length > 0;

        if (typed || !output.value) output.value = built;
    }

    /**
     * Fill Phone and Residential Address from whatever the system already knows about
     * the selected file. Never overwrites something the officer has typed, and says in
     * the field's title where the value came from.
     */
    function copFillApplicantDetails(fileNo) {
        if (!fileNo) return;

        var propertyFields = { 'cop-applicant-name': 'applicant_name', 'cop-plot-no': 'plot_no', 'cop-plan-no': 'tp_no', 'cop-land-size': 'land_size' };
        var baseline = {};
        Object.keys(propertyFields).concat(['cop-street', 'cop-district', 'cop-lga', 'cop-location']).forEach(function (id) {
            baseline[id] = document.getElementById(id)?.value || '';
        });
        fetch('/change-of-purpose/applicant-details?file_no=' + encodeURIComponent(fileNo), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success || !res.data) return;

                if (document.getElementById('cop-file-no')?.value.trim().toUpperCase() !== fileNo.toUpperCase()) return;
                copSetCurrentPurpose(res.data.current_purpose);
                var property = res.data.property || {};
                Object.keys(propertyFields).forEach(function (id) {
                    var el = document.getElementById(id), value = property[propertyFields[id]];
                    if (el && el.value === baseline[id] && value != null && String(value).trim() !== '') {
                        if (id !== 'cop-land-size' || Number.isFinite(Number(value))) el.value = value;
                    }
                });
                [['cop-street', 'street_name'], ['cop-district', 'district'], ['cop-lga', 'lga']].forEach(function (pair) {
                    var el = document.getElementById(pair[0]);
                    if (el && el.value === baseline[pair[0]] && property[pair[1]]) copSetLocValue(pair[0], pair[0] + '-other', property[pair[1]]);
                });
                if (property.location && document.getElementById('cop-location')?.value === baseline['cop-location']) copApplyLocation(property.location);
                var phoneEl = document.getElementById('cop-phone');
                var addrEl  = document.getElementById('cop-residential-address');
                var src     = res.data.source || {};

                if (phoneEl && !phoneEl.value.trim() && res.data.phone) {
                    phoneEl.value = res.data.phone;
                    phoneEl.title = 'From ' + (src.phone || 'the file record') + ' — edit if it is out of date.';
                }

                if (addrEl && (!addrEl.value.trim() || addrEl.value.trim().toUpperCase() === 'KANO') && res.data.address) {
                    addrEl.value = res.data.address;
                    addrEl.title = 'From ' + (src.address || 'the file record') + ' — enter an address below to replace it.';
                }
            })
            .catch(function () { /* the fields simply stay empty, as before */ });
    }

    function copInitAddressBuilder() {
        var prefix = 'cop_res_addr';
        var dashP  = 'cop-res-addr';
        var houseEl   = document.getElementById(prefix + '_house');
        var plotEl    = document.getElementById(prefix + '_plot');
        var streetEl  = document.getElementById(prefix + '_street');
        var streetOEl = document.getElementById(prefix + '_street_other');
        var distEl    = document.getElementById(prefix + '_district');
        var distOEl   = document.getElementById(prefix + '_district_other');
        var lgaEl     = document.getElementById(prefix + '_lga');
        var stateEl   = document.getElementById(prefix + '_state');

        [houseEl, plotEl, streetEl, streetOEl, distEl, distOEl, lgaEl, stateEl].forEach(function (el) {
            if (!el) return;
            el.addEventListener('input', copBuildAddress);
            el.addEventListener('change', copBuildAddress);
        });

        if (streetEl) streetEl.addEventListener('change', function () {
            copToggleOther(streetEl, dashP + '-street-other-wrapper', streetOEl);
        });
        if (distEl) distEl.addEventListener('change', function () {
            copToggleOther(distEl, dashP + '-district-other-wrapper', distOEl);
        });
    }

    /* ----------------------------------------
       Dropdown menu toggle
       ---------------------------------------- */
    window.copToggleActionMenu = function (id) {
        const button = document.querySelector(`#cop-dropdown-${id} button`);
        const menu = document.getElementById(`cop-menu-${id}`);
        const allMenus = document.querySelectorAll('[id^="cop-menu-"]');
        
        allMenus.forEach(m => { if(m.id !== `cop-menu-${id}`) m.classList.add('hidden'); });
        
        const isHidden = menu.classList.contains('hidden');
        if (isHidden) {
            menu.classList.remove('hidden');
            const rect = button.getBoundingClientRect();
            
            menu.style.position = 'fixed';
            menu.style.top = (rect.bottom + 5) + 'px';
            menu.style.left = (rect.right - menu.offsetWidth) + 'px';
            
            if (rect.bottom + menu.offsetHeight > window.innerHeight) {
                menu.style.top = (rect.top - menu.offsetHeight - 5) + 'px';
            }
        } else {
            menu.classList.add('hidden');
        }
        
        const closeDropdown = (e) => {
            if (!document.getElementById(`cop-dropdown-${id}`).contains(e.target) && !menu.contains(e.target)) {
                menu.classList.add('hidden');
                document.removeEventListener('click', closeDropdown);
            }
        };
        if (!menu.classList.contains('hidden')) {
            setTimeout(() => document.addEventListener('click', closeDropdown), 0);
        }
    };


    window.copToggleDropdown = function (button, event) {
        event.stopPropagation();
        var menu = button.closest('.dropdown-container').querySelector('.cop-action-menu');
        var isHidden = menu.classList.contains('hidden');

        // Close all open menus first
        document.querySelectorAll('.cop-action-menu').forEach(function (m) { m.classList.add('hidden'); });

        if (isHidden) {
            menu.classList.remove('hidden');
            var rect = button.getBoundingClientRect();
            menu.style.left = (rect.left - menu.offsetWidth + rect.width) + 'px';
            // Show above if there's room, otherwise below
            if (rect.top - menu.offsetHeight > 0) {
                menu.style.top = (rect.top - menu.offsetHeight - 5) + 'px';
            } else {
                menu.style.top = (rect.bottom + 5) + 'px';
            }
        }
    };

    // Close dropdown when clicking outside
    document.addEventListener('click', function () {
        document.querySelectorAll('.cop-action-menu').forEach(function (m) { m.classList.add('hidden'); });
    });

    // Close dropdown when a menu item is clicked
    document.addEventListener('click', function (e) {
        if (e.target.closest('.cop-action-menu li')) {
            document.querySelectorAll('.cop-action-menu').forEach(function (m) { m.classList.add('hidden'); });
        }
    });

    /* ----------------------------------------
       Init
       ---------------------------------------- */
    document.addEventListener('DOMContentLoaded', function () {

        // DataTables
        var dtOptions = {
            dom: '<"overflow-x-auto"t><"px-4 py-3 flex items-center justify-between border-t border-slate-100"ip>',
            pageLength: parseInt(document.getElementById('cop-length')?.value || '50', 10),
            lengthChange: false,
            language: {
                info: 'Showing _START_ to _END_ of _TOTAL_ records',
                emptyTable: 'No records found.',
                paginate: { previous: 'Prev', next: 'Next' }
            },
            // Column 0 is a running serial number, not the record id: renumber it on
            // every draw so it stays 1..N in the order actually shown (sort/search/page).
            drawCallback: function () {
                var start = this.api().page.info().start;
                this.api().column(0, { search: 'applied', order: 'applied' })
                    .nodes().each(function (cell, i) { cell.innerHTML = start + i + 1; });
            }
        };

        // Columns: 0 #, 1 Applicant, 2 File No, 3 Land Use, 4 New Purpose,
        //          5 Location, 6 Status, 7 Source, 8 Created By, 9 Date, 10 Actions.
        var dtColumnDefs = [{ orderable: false, targets: [0, 10] }];

        var pendingTable  = $('#cop-pending-table').DataTable(Object.assign({}, dtOptions, {
            order: [[9, 'desc']],
            columnDefs: dtColumnDefs
        }));

        // The approved table has one more column, 3 New FileNo(s), so Date is 10 and Actions 11.
        var approvedTable = $('#cop-approved-table').DataTable(Object.assign({}, dtOptions, {
            order: [[10, 'desc']],
            columnDefs: [{ orderable: false, targets: [0, 3, 11] }]
        }));

        document.getElementById('cop-search')?.addEventListener('input', function () {
            pendingTable.search(this.value).draw();
            approvedTable.search(this.value).draw();
        });
        document.getElementById('cop-length')?.addEventListener('change', function () {
            var len = parseInt(this.value, 10);
            pendingTable.page.len(len).draw();
            approvedTable.page.len(len).draw();
        });

        // Pre-fetch land uses and populate NEW LAND USE dropdown
        copFetchLandUses(function (landUses) {
            copPopulateLandUseSelect(landUses);
        });

        // Wire NEW LAND USE change → populate NEW PURPOSE + set hidden purpose code
        var landUseSel = document.getElementById('cop-land-use-id');
        if (landUseSel) {
            landUseSel.addEventListener('change', function () {
                copOnLandUseChange(this.value);
            });
        }

        // Init the global file-number modal once (binds its events, loads recent selections)
        if (window.GlobalFileNoModal) GlobalFileNoModal.init();

        // Address builder
        copInitAddressBuilder();

        // Live "Full Property Location Preview" + hidden location updates
        ['cop-plot-no', 'cop-street', 'cop-street-other', 'cop-district', 'cop-district-other',
         'cop-lga', 'cop-lga-other', 'cop-state'].forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            el.addEventListener('input', copUpdateLocationPreview);
            el.addEventListener('change', copUpdateLocationPreview);
        });
        // Toggle the free-text "Other" boxes (street / district / LGA)
        COP_LOC_OTHER_FIELDS.forEach(function (f) {
            document.getElementById(f.select)?.addEventListener('change', function () {
                copToggleLocOther(f.select, f.other);
            });
        });

        // Batch: the box enables the count, and the count is the whole of it.
        document.getElementById('cop-batch-toggle')?.addEventListener('change', function () {
            copSetBatchMode(this.checked);
        });
        document.getElementById('cop-plot-qty')?.addEventListener('input', copRenderPlotCount);

        // File Number Selector button
        document.getElementById('cop-select-file-btn')?.addEventListener('click', function () {
            if (!window.GlobalFileNoModal) return;
            GlobalFileNoModal.open({
                callback: function (data) {
                    if (!data.fileNumber) return;
                    var fn = data.fileNumber.toUpperCase();
                    document.getElementById('cop-file-no').value = fn;
                    document.getElementById('cop-file-indicator')?.classList.remove('hidden');
                    // Auto-fill land use
                    document.getElementById('cop-land-use').value = detectLandUseLabel(fn);
                    copSetCurrentPurpose(''); // the previous file's; refilled by copFillApplicantDetails
                    // Auto-fill applicant name from record
                    if (data.record) {
                        showFileDetails(data.record);
                        var rec = data.record;
                        var nameEl   = document.getElementById('cop-applicant-name');
                        var plotEl   = document.getElementById('cop-plot-no');
                        var distEl   = document.getElementById('cop-district');
                        var lgaEl    = document.getElementById('cop-lga');
                        var applicantName = rec.FileName || rec.file_name || '';
                        if (nameEl && applicantName) { nameEl.value = applicantName; }
                        if (plotEl && !plotEl.value && rec.plot_no)   { plotEl.value = rec.plot_no;  }
                        // Backfill the District / LGA dropdowns from the file record.
                        // The Street dropdown is left untouched — it is for the street only.
                        if (distEl && !distEl.value && rec.district) { copSetLocValue('cop-district', 'cop-district-other', rec.district); }
                        if (lgaEl  && !lgaEl.value  && rec.lga)      { copSetLocValue('cop-lga', 'cop-lga-other', rec.lga); }
                        greyOutPrefilled();
                        // The record's full property location backfills the hidden location field.
                        if (rec.location) { copApplyLocation(rec.location); }
                    }

                    // Phone and address were typed by hand on every application, so they
                    // were blank on almost all of them even where the registry already
                    // held the holder's details. Fetch whatever is on record for this
                    // file — file indexing, then the last parcel update, then
                    // commissioning — and only fill fields the officer has left empty.
                    copFillApplicantDetails(fn);

                    // The fan-out line names the file, so it is refreshed when the
                    // file changes.
                    copRenderPlotCount();
                }
            });
        });

        // Lucide icons re-init for dynamically rendered content
        if (window.lucide) lucide.createIcons();
    });

})();
