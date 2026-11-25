{{-- Batch Approve for Company / Surveyor Registrations (user, 2026-11-24), the sticky
     footer bar copied from deeds/parcel_update/partials/batch_decisions with Approve only.

     Each selected row goes to the row menu's EXISTING approve route, one at a time, so
     every rule (still pending, SG/DSG only) and every message (login SMS + email) is the
     same as approving it from its own menu. Rows tick in with:
       <input type="checkbox" class="sv-batch-check" value="{id}" data-name="…" data-can-approve="1|0">
     Expects $batchRoute (the approve route with __ID__ for the id) and $batchLabel
     (plural, e.g. "companies"). --}}
<div id="sv-batch-bar" class="hidden fixed bottom-5 left-1/2 transform -translate-x-1/2 z-50 bg-white border border-emerald-200 shadow-2xl rounded-2xl px-4 py-3 flex flex-wrap items-center gap-3">
    <span class="text-sm font-bold text-emerald-800"><span id="sv-batch-count">0</span> selected</span>
    <button type="button" id="sv-batch-approve" class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-700">
        <i data-lucide="check-check" class="w-3.5 h-3.5"></i> Batch Approve
    </button>
    <button type="button" id="sv-batch-clear" class="text-xs font-semibold text-slate-500 hover:text-slate-700">Clear</button>
</div>

<script>
(function () {
    const ROUTE = @json($batchRoute);
    const LABEL = @json($batchLabel);
    const CSRF = '{{ csrf_token() }}';
    const bar = document.getElementById('sv-batch-bar');
    const countEl = document.getElementById('sv-batch-count');
    const approveBtn = document.getElementById('sv-batch-approve');
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));

    const checks = () => Array.from(document.querySelectorAll('.sv-batch-check'));
    const selected = () => checks().filter((c) => c.checked);

    // Already decided rows cannot be picked, so a selection only holds ones still waiting.
    checks().forEach((c) => {
        if (c.dataset.canApprove !== '1') {
            c.disabled = true;
            c.checked = false;
            c.title = 'Already decided — nothing to approve';
            c.classList.add('opacity-40', 'cursor-not-allowed');
        }
    });
    const pickable = () => checks().filter((c) => !c.disabled);

    function refresh() {
        const picked = selected();
        const n = picked.length;
        countEl.textContent = n;
        bar.classList.toggle('hidden', n === 0);
        const ok = n > 0 && picked.every((c) => c.dataset.canApprove === '1');
        approveBtn.disabled = !ok;
        approveBtn.title = ok ? '' : 'Every selected row must be waiting for approval';
        approveBtn.classList.toggle('opacity-50', !ok);
        approveBtn.classList.toggle('cursor-not-allowed', !ok);
        document.querySelectorAll('.sv-batch-all').forEach((all) => {
            const total = pickable().length;
            all.checked = total > 0 && n === total;
            all.indeterminate = n > 0 && n < total;
            all.disabled = total === 0;
        });
    }

    document.addEventListener('change', (e) => {
        if (e.target.classList.contains('sv-batch-all')) {
            pickable().forEach((c) => { c.checked = e.target.checked; });
        }
        if (e.target.classList.contains('sv-batch-check') || e.target.classList.contains('sv-batch-all')) refresh();
    });
    document.getElementById('sv-batch-clear').addEventListener('click', () => {
        checks().forEach((c) => { c.checked = false; });
        refresh();
    });

    // The approve routes answer with a redirect back to this page: not followed, that
    // redirect is the success. A refusal ("already approved", no access) comes back as JSON.
    async function approve(id) {
        const res = await fetch(ROUTE.replace('__ID__', encodeURIComponent(id)), {
            method: 'POST',
            redirect: 'manual',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF, 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (res.type === 'opaqueredirect' || (res.status >= 200 && res.status < 400)) return;
        let data = {};
        try { data = await res.json(); } catch (e) {}
        const first = data.errors ? Object.values(data.errors).flat()[0] : null;
        throw new Error(first || data.message || ('HTTP ' + res.status));
    }

    approveBtn.addEventListener('click', async () => {
        const eligible = selected().filter((c) => c.dataset.canApprove === '1');
        if (!eligible.length) return;
        const ok = await Swal.fire({
            title: 'Approve ' + eligible.length + ' ' + esc(LABEL) + '?',
            html: '<p class="text-sm">Each is approved as from its own menu: it can sign in, and its login details go out by SMS and email.</p>'
                + '<ul class="text-left text-xs mt-2 max-h-40 overflow-y-auto">' + eligible.map((c) => '<li>' + esc(c.dataset.name) + '</li>').join('') + '</ul>',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Approve ' + eligible.length,
        });
        if (!ok.isConfirmed) return;

        const done = [], failed = [];
        Swal.fire({ title: 'Batch Approve', html: 'Working… <b id="sv-batch-progress">0</b> of ' + eligible.length, allowOutsideClick: false, didOpen: () => Swal.showLoading() });
        for (const check of eligible) {
            try {
                await approve(check.value);
                done.push(check.dataset.name);
            } catch (err) {
                failed.push(check.dataset.name + ' — ' + err.message);
            }
            const p = document.getElementById('sv-batch-progress');
            if (p) p.textContent = done.length + failed.length;
        }
        const list = (items) => '<ul class="text-left text-xs mt-1 max-h-40 overflow-y-auto">' + items.map((i) => '<li>' + esc(i) + '</li>').join('') + '</ul>';
        let html = '<p class="text-sm"><b>' + done.length + '</b> of ' + eligible.length + ' approved.</p>';
        if (failed.length) html += '<p class="text-xs font-bold text-red-600 mt-3">Not approved:</p>' + list(failed);
        await Swal.fire({ title: 'Batch Approve', html: html, icon: failed.length ? 'warning' : 'success' });
        window.location.reload();
    });

    refresh();
})();
</script>
