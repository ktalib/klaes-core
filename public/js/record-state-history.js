(function () {
    'use strict';

    const escapeHtml = (value) => String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const labelFor = (key) => String(key)
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (letter) => letter.toUpperCase());

    function renderVersion(version) {
        const fields = Object.entries(version.state || {});
        const details = fields.map(([key, value]) => `
            <div class="rsv-history-field">
                <dt>${escapeHtml(labelFor(key))}</dt>
                <dd>${escapeHtml(value === 'N/A' ? '—' : value)}</dd>
            </div>`).join('');
        const editor = version.by ? escapeHtml(version.by) : 'Unknown';
        const date = version.at ? ` · ${escapeHtml(version.at)}` : '';

        return `
            <section class="rsv-history-version">
                <div class="rsv-history-heading">
                    <span class="rsv-tag rsv-tag-old">V${escapeHtml(version.version)}</span>
                    <span class="rsv-sub">Saved by ${editor}${date}${version.is_original ? ' · Original' : ''}</span>
                </div>
                <dl class="rsv-history-fields">${details}</dl>
            </section>`;
    }

    async function toggleHistory(button) {
        const row = button.closest('tr');
        if (!row) return;
        const key = `${button.dataset.rsvEntity}:${button.dataset.rsvId}`;
        const expanded = button.getAttribute('aria-expanded') === 'true';
        row.parentElement.querySelectorAll(`tr.rsv-history-row[data-rsv-of="${CSS.escape(key)}"]`).forEach((item) => item.remove());
        button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        row.classList.toggle('rsv-open', !expanded);
        const label = button.querySelector('.rsv-toggle-text');
        if (label) label.textContent = expanded ? 'Edited' : `V${button.dataset.rsvVersion} · Current`;
        if (expanded) return;

        const columnCount = row.children.length;
        try {
            const response = await fetch(button.dataset.rsvUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const json = await response.json();
            if (!response.ok || !json.success) throw new Error(json.message || 'History request failed');

            const versions = Array.isArray(json.versions) ? json.versions.slice(0, -1).reverse() : [];
            const body = versions.length
                ? versions.map(renderVersion).join('')
                : '<p class="text-sm text-slate-500">No earlier versions recorded.</p>';
            row.insertAdjacentHTML('afterend', `
                <tr class="rsv-history-row" data-rsv-of="${escapeHtml(key)}">
                    <td colspan="${columnCount}"><div class="rsv-history-panel">${body}</div></td>
                </tr>`);
        } catch (error) {
            row.insertAdjacentHTML('afterend', `
                <tr class="rsv-history-row" data-rsv-of="${escapeHtml(key)}">
                    <td colspan="${columnCount}" class="p-3 text-sm text-red-700">
                        Could not load the versions of this record. Close and try again.
                    </td>
                </tr>`);
        }
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('.rsv-history-toggle');
        if (!button) return;
        event.preventDefault();
        event.stopPropagation();
        toggleHistory(button);
    });
})();
