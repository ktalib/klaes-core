(function () {
    'use strict';

    /*
     * Record State Versions on Land Recommendations, Land RofOs and OSS FC / FEFR: an
     * edited record's earlier versions are drawn as copies of the row itself, as on Land
     * FC and the Indexed Files table (user, 2026-11-21) — red-tinted, the values the next
     * edit replaced crossed out, the V-label under the file number.
     *
     * A row marks the cells a version can change with data-rsv-col="<state key>"
     * (data-rsv-format="money" for ₦ amounts), its file number with data-rsv-file-no and
     * its action menu with data-rsv-actions. Versions come oldest first, the last = live:
     *  - .rsv-history-toggle fetches them from data-rsv-url (Land Recommendations / RofOs);
     *  - .rsv-row-toggle carries them in data-rsv-versions (OSS FC / FEFR).
     */
    const escapeHtml = (value) => String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const isBlank = (value) => value == null || value === '' || value === 'N/A' || value === '—';

    /** A stored value as the cell prints it. */
    function cellText(el, value) {
        if (el.dataset.rsvFormat === 'money') {
            if (isBlank(value)) return '₦0.00';
            const amount = Number(String(value).replace(/[₦,\s]/g, ''));
            return Number.isFinite(amount)
                ? '₦' + amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                : String(value);
        }
        return isBlank(value) ? '—' : String(value);
    }

    /** Compared as the table shows it: most of these cells print in capitals. */
    const sameText = (a, b) => a.replace(/\s+/g, ' ').trim().toUpperCase() === b.replace(/\s+/g, ' ').trim().toUpperCase();

    let rowSeq = 0;

    function rowKey(row) {
        if (!row.dataset.rsvRowKey) row.dataset.rsvRowKey = `rsv-row-${++rowSeq}`;
        return row.dataset.rsvRowKey;
    }

    /** Remove the row's version copies and flip the button; true when they were open. */
    function closeVersions(button, row, key) {
        const wasOpen = button.getAttribute('aria-expanded') === 'true';
        row.parentElement.querySelectorAll(`tr.rsv-row[data-rsv-of="${key}"]`).forEach((item) => item.remove());
        button.setAttribute('aria-expanded', wasOpen ? 'false' : 'true');
        row.classList.toggle('rsv-open', !wasOpen);
        const label = button.querySelector('.rsv-toggle-text');
        if (label) label.textContent = wasOpen ? 'Edited' : `V${button.dataset.rsvVersion} · Current`;
        return wasOpen;
    }

    /** One read-only copy of the row per earlier version, newest first. */
    function rowCopies(row, versions, key) {
        return versions.slice(0, -1).map((version, idx) => {
            const next = versions[idx + 1];
            const copy = row.cloneNode(true);
            Array.from(copy.attributes).forEach((attr) => copy.removeAttribute(attr.name));
            copy.className = 'rsv-row';
            copy.dataset.rsvOf = key;
            copy.querySelectorAll('[id]').forEach((el) => el.removeAttribute('id'));
            // Nothing in a past version selects, edits in place or opens anything.
            copy.querySelectorAll('input[type="checkbox"]').forEach((el) => el.remove());
            copy.querySelectorAll('[data-inline-edit]').forEach((el) => {
                ['data-inline-edit', 'data-rec-id', 'data-field', 'data-kind', 'data-value'].forEach((name) => el.removeAttribute(name));
            });
            copy.querySelectorAll('[x-data]').forEach((el) => el.removeAttribute('x-data'));
            copy.querySelectorAll('input, button, select, textarea').forEach((el) => { el.disabled = true; });
            copy.querySelectorAll('.rsv-label').forEach((el) => el.remove());
            copy.querySelectorAll('[data-rsv-actions]').forEach((el) => { el.innerHTML = ''; });

            copy.querySelectorAll('[data-rsv-col]').forEach((el) => {
                const state = version.state || {};
                const col = el.dataset.rsvCol;
                if (!(col in state)) return;
                const text = cellText(el, state[col]);
                el.textContent = text;
                if (next && !sameText(text, cellText(el, (next.state || {})[col]))) {
                    el.classList.add('rsv-old');
                    const cell = el.closest('td');
                    if (cell) cell.classList.add('rsv-was');
                }
            });

            // Updated By / Date Updated read as they did at this version.
            const by = copy.querySelector('[data-record-updated-by]');
            const at = copy.querySelector('[data-record-updated-at]');
            if (by) by.textContent = version.is_original ? '—' : (version.by || '—');
            if (at) at.textContent = version.is_original ? '—' : (version.at || '—');

            // OSS versions say which screen made them; their V1 is the commissioning.
            const what = version.is_original ? (version.via !== undefined ? 'Commissioned by' : 'Created by') : 'Edited by';
            const via = version.via ? ` · ${escapeHtml(version.via)}` : '';
            const label = `<div class="rsv-label"><span class="rsv-tag rsv-tag-old">V${escapeHtml(version.version)}</span>
                <span class="rsv-sub">${version.by ? `${what} ${escapeHtml(version.by)}` : what.replace(/ by$/, '')}${version.at ? ` · ${escapeHtml(version.at)}` : ''}${via}</span></div>`;
            const fileNo = copy.querySelector('[data-rsv-file-no]');
            const stateCell = copy.querySelector('[data-record-state-cell]');
            if (fileNo) fileNo.insertAdjacentHTML('afterend', label);
            else if (stateCell) stateCell.insertAdjacentHTML('beforeend', label);

            return copy.outerHTML;
        }).reverse().join('');
    }

    function messageRow(row, key, text, tone) {
        return `<tr class="rsv-row" data-rsv-of="${key}"><td colspan="${row.children.length}" class="px-4 py-3 text-sm ${tone}">${escapeHtml(text)}</td></tr>`;
    }

    function showVersions(row, key, versions) {
        row.parentElement.querySelectorAll(`tr.rsv-row[data-rsv-of="${key}"]`).forEach((item) => item.remove());
        const html = rowCopies(row, versions, key);
        row.insertAdjacentHTML('afterend', html || messageRow(row, key, 'No earlier versions recorded.', 'text-gray-500'));
    }

    // Land Recommendations / RofOs: the versions are fetched when opened.
    async function toggleHistory(button) {
        const row = button.closest('tr');
        if (!row) return;
        const key = rowKey(row);
        if (closeVersions(button, row, key)) return;

        try {
            const response = await fetch(button.dataset.rsvUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const json = await response.json();
            if (!response.ok || !json.success) throw new Error(json.message || 'History request failed');
            if (button.getAttribute('aria-expanded') !== 'true') return; // closed while loading
            showVersions(row, key, Array.isArray(json.versions) ? json.versions : []);
        } catch (error) {
            if (button.getAttribute('aria-expanded') !== 'true') return;
            row.insertAdjacentHTML('afterend', messageRow(row, key, 'Could not load the versions of this record. Close and try again.', 'text-red-700'));
        }
    }

    // OSS FC / FEFR: the versions come with the row.
    function toggleRowVersions(button) {
        const row = button.closest('tr');
        if (!row) return;
        const key = rowKey(row);
        if (closeVersions(button, row, key)) return;

        let versions = [];
        try { versions = JSON.parse(button.dataset.rsvVersions || '[]'); } catch (e) { versions = []; }
        showVersions(row, key, versions);
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('.rsv-history-toggle, .rsv-row-toggle');
        if (!button) return;
        event.preventDefault();
        event.stopPropagation();
        if (button.classList.contains('rsv-row-toggle')) toggleRowVersions(button);
        else toggleHistory(button);
    });
})();
