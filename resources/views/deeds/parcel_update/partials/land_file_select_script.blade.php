{{-- Land-file dropdown for Parcel Update forms (user, 2026-11-25): a searchable Select2 over
     land files only (api.file-numbers.indexing-search with land_only=1), in place of the global
     file number selector, which also offered KANGIS / SLTR / ST files. On a pick the file's
     details come from the same lookup the global selector used, so each form's existing
     backfill receives the same { fileNumber, record } it always did.
     Needs jQuery + Select2 (components.searchable-select2). --}}
<style>
    .lfs-num { font-weight: 700; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
    .lfs-sub { font-size: 11px; color: #64748b; }
    .select2-results__option--highlighted .lfs-sub { color: #dbeafe; }
</style>
<script>
    window.initLandFileSelect = function (el, onPick, onClear) {
        if (!el || !(window.jQuery && $.fn.select2)) return null;
        const $select = $(el);
        if ($select.data('select2')) return $select;

        const $modal = $select.closest('.fixed, [id$="modal"], [id$="Modal"]');
        $select.select2({
            placeholder: 'Search land file by file no., title or plot',
            allowClear: true,
            width: '100%',
            dropdownParent: $modal.length ? $modal.first() : $(document.body),
            minimumInputLength: 0,
            ajax: {
                url: @json(route('api.file-numbers.indexing-search')),
                dataType: 'json',
                delay: 300,
                data: (params) => ({ q: params.term || '', page: params.page || 1, land_only: 1 }),
                processResults: (res) => ({
                    results: (res && res.results) || [],
                    pagination: { more: !!(res && res.pagination && res.pagination.more) },
                }),
            },
            templateResult: (item) => {
                if (item.loading || !item.subtitle) return item.text;
                const $row = $('<div><div class="lfs-num"></div><div class="lfs-sub"></div></div>');
                $row.children().eq(0).text(item.text);
                $row.children().eq(1).text(item.subtitle);
                return $row;
            },
            language: {
                noResults: () => 'No land file matches',
                searching: () => 'Searching land files…',
            },
        });

        $select.on('select2:select', async (e) => {
            const item = e.params.data || {};
            const fileNumber = String(item.id || '').trim();
            if (!fileNumber) return;
            let record = null;
            try {
                const res = await $.ajax({
                    url: @json(route('api.file-numbers.lookup')),
                    data: { file_number: fileNumber, mlsf_no: fileNumber },
                    dataType: 'json',
                    headers: { Accept: 'application/json' },
                    timeout: 8000,
                });
                if (res && res.success && res.data) record = res.data;
            } catch (err) { /* fall back to what the search row carries */ }
            record = Object.assign({}, item.record || {}, record || {});
            if (!record.file_name) record.file_name = item.file_title || '';
            if (String($select.val() || '') !== fileNumber) return;   // picked again meanwhile
            onPick && onPick({ fileNumber, record, file_title: record.file_name, file_name: record.file_name });
        });
        $select.on('select2:clear', () => { onClear && onClear(); });

        return $select;
    };

    // Show a saved file number (edit mode) or empty the dropdown, without firing a pick.
    window.setLandFileSelect = function (el, fileNumber) {
        if (!el || !window.jQuery) return;
        const $select = $(el);
        const value = String(fileNumber || '').trim();
        $select.find('option').remove();
        if (value) $select.append(new Option(value, value, true, true));
        $select.val(value || null).trigger('change.select2');
    };
</script>
