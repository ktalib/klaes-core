/**
 * File Movement (Department) — Alpine component for
 * resources/views/secretariat_file_log/index.blade.php.
 *
 * One scan station in two modes. Receive: scan any KLAES QR (resolved
 * server-side), see the file profile, receive. Send: scan a held file and
 * track it to the next office. A barcode/QR scanner is detected by its typing
 * speed, so a scan looks itself up with no button press — whether or not the
 * scan box has focus. The secretary's office is chosen once and remembered per
 * user in localStorage (there is no user -> office link in the database).
 */
window.secretariatFileLog = function (config) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const userKey = config.userId || 'anon';
    const officeKey = 'secretariatFileLog.office.' + userKey;
    const autoRefreshKey = 'secretariatFileLog.autoRefresh.' + userKey;
    const AUTO_REFRESH_SECONDS = 30;
    // Blank signature columns on the printed register (PDF only; empty in a CSV).
    const SIGN_SENDER = 'Sending Officer (Sign)';
    const SIGN_RECEIVER = 'Receiving Officer (Sign)';

    // A scanner "types" a whole code in a few milliseconds per character; a
    // person cannot. These thresholds separate the two.
    const SCAN_MAX_GAP_MS = 45;
    const SCAN_MIN_LENGTH = 4;
    const SCAN_IDLE_MS = 160;

    // Speed (user, 2026-11-24: "the search is taking too long", Per page slow). The register redrew by
    // filtering every row again for every row it drew: about 45,000 rebuilds of the rows' search text,
    // 8 s per key typed in the Filter box and 11 s for Per page while filtering. Now a row's search text
    // is built once (rows are replaced, never changed, when the lists load), and the rows a tab shows
    // are worked out once per change of what they depend on.
    const searchTextCache = new WeakMap();
    let topRowsMemo = { key: null, lists: null, rows: [] };
    const rawOf = (o) => (window.Alpine && Alpine.raw ? Alpine.raw(o) : o);

    // <i data-lucide="log-in" class="w-4 h-4"> -> inline SVG, for this root only.
    const renderLucide = (root) => {
        if (!window.lucide || !lucide.icons || !lucide.createElement) return;
        root.querySelectorAll('i[data-lucide]').forEach((el) => {
            const name = el.getAttribute('data-lucide');
            const key = String(name || '').replace(/(^|-)([a-z0-9])/g, (m, d, c) => c.toUpperCase());
            const node = lucide.icons[key];
            if (!node) return;
            const svg = lucide.createElement(node);
            svg.setAttribute('class', ['lucide', 'lucide-' + name, el.getAttribute('class') || ''].join(' ').trim());
            el.replaceWith(svg);
        });
    };

    // Many records are stored in capitals ("SAGIR SANI IBRAHIM", "PIECE OF LAND").
    // Title-case an all-caps value for display; leave codes alone (anything with a
    // digit, slash or hyphen — file numbers, TP numbers, tracking IDs).
    const SMALL_WORDS = ['of', 'and', 'the', 'in', 'on', 'at', 'to', 'for', 'by', 'a', 'an'];
    const nice = (value) => {
        if (value === null || value === undefined) return value;
        const text = String(value).trim();
        if (!/[A-Z]/.test(text) || text !== text.toUpperCase()) return text;
        return text.split(/(\s+)/).map((word, i) => {
            if (/^\s+$/.test(word) || /[\d\/\-]/.test(word)) return word;
            if (/^\(?[A-Z]{1,4}\)?$/.test(word) && ['LGA', 'GRA', 'FCT', 'TP', 'OSS', 'II', 'III', 'IV'].includes(word.replace(/[()]/g, ''))) return word;
            const lower = word.toLowerCase();
            if (i > 0 && SMALL_WORDS.includes(lower)) return lower;
            return lower.replace(/(^|[(.'])([a-z])/g, (m, p1, c) => p1 + c.toUpperCase());
        }).join('');
    };
    // A stored "nothing": 0, 0.00, '-', 'N/A'.
    const blank = (value) => value === null || value === undefined || /^\s*(0+(\.0+)?|-|n\/a|null)?\s*$/i.test(String(value));

    const store = {
        get(key) { try { return localStorage.getItem(key); } catch (e) { return null; } },
        set(key, value) { try { localStorage.setItem(key, value); } catch (e) { /* private mode */ } },
    };

    const blankManual = () => ({
        open: false, entry_type: 'file', file_number: '', file_title: '',
        sender: '', sender_type: '', sender_mda: '', sender_lga: '', sender_dept: '', document_kind: '', kind_other: '',
        sender_person: '', sender_name: '', sender_rank: '', sender_rank_other: '',
        from_department: '', send_to_office: '', reference: '', from_office: '', notes: '',
        // Received from: Internal (a Ministry department) or External (body, then department) (user, 2026-11-26).
        from_kind: 'internal', from_ext_body: '', from_ext_department: '',
        indexQ: '', indexOpen: false, related_file_number: '',
        // Related files that move with it (user, 2026-11-19).
        related: [], relatedLoading: false, relatedPicked: [],
        receiving_officer_id: '', request_purpose_id: '', officerFilter: '', officerOpen: false,
        officer_other: '', purpose_other: '', from_other: '', timeline_days: '',
        unit_id: '', unit_other: '', file_unit: '',
    });
    // The Department / In-Unit card on a row's Send or Receive button.
    const blankMovement = () => ({ in_unit: false, to_department: '', unit_id: '', unit_other: '' });
    const blankSend = () => ({ row: null, to_office: '', receiving_officer_id: '', request_purpose_id: '', officerFilter: '', officerOpen: false,
        officer_other: '', purpose_other: '', notes: '', unit_id: '', unit_other: '', in_unit: false, to_department: '',
        // Related files that can go along (user, 2026-11-19): loaded when the send form opens.
        related: [], relatedLoading: false, relatedPicked: [] });
    // A listed choice, or "Other" with its specify box filled in (as on Quick Search).
    const chosen = (value, other) => value === 'other' ? String(other || '').trim() !== '' : !!value;
    const listed = (value) => (value && value !== 'other') ? value : null;
    const typed = (value, other) => value === 'other' ? (String(other || '').trim() || null) : null;
    const blankScan = () => ({ q: '', loading: false, message: '', matches: [] });
    // Batch mode: files collected by scan (or picked from the register), then
    // received or sent together. Each file goes through the same single-file
    // endpoint, so it is checked and logged exactly as one scan would be.
    const blankBatchAll = () => ({ to_office: '', receiving_officer_id: '', officer_other: '', request_purpose_id: '', purpose_other: '' });
    const blankBatch = (on = false) => ({ on, items: [], running: false, notes: '', pick: '', all: blankBatchAll() });
    const blankEdit = () => ({ open: false, ref: null, office: '', status: '', statusLabel: '', initial: {},
        log_in_date: '', log_in_time: '', log_out_date: '', log_out_time: '',
        receiving_officer_id: '', officer_other: '', request_purpose_id: '', purpose_other: '',
        notes: '', completion_notes: '', reason: '', office_code: '', isNewest: false });

    return {
        offices: config.offices || [],
        urls: config.urls,
        canChooseOffice: !!config.canChooseOffice,
        canDeleteLogs: !!config.canDeleteLogs,
        canEditLogs: !!config.canEditLogs,
        requestPurposes: config.requestPurposes || [],
        // Units inside a department (Configurable Entities > Units); optional on a send.
        units: config.units || [],
        officers: config.officers || [],
        officerRanks: config.officerRanks || [],
        lgas: config.lgas || [],
        userId: config.userId || null,
        userName: config.userName || '',
        externalSenders: config.externalSenders || [],
        myOffice: config.myOffice || null,
        nice,
        office: '',
        officeLocked: false,
        // Change office pop-up: which kind of office first ('' = the four cards), and the office to go back to on close.
        officeBody: '',
        officeBefore: '',
        mode: 'in',
        // Always on: a scanned file is received straight away (no toggle on the page).
        autoReceive: true,
        busy: false,
        tab: 'held',
        // Both tabs split into Incoming (waiting for receipt + held here) and Outgoing.
        sub: 'incoming',
        days: 7,
        // Date range (Y-m-d). Filters every tab by the row's date; on Outgoing it
        // also replaces the "Last N days" window on the server.
        dateFrom: '',
        dateTo: '',
        exportOpen: false,
        filter: '',
        // The departments and units opened on the collapsing rows.
        openGroups: {},
        movementAsk: { ...blankMovement(), open: false, mode: 'in', step: 'choose', label: '', proceed: null, ext_body: '', ext_department: '', ext_office: '' },
        // The External office picked on the card, put on the Send form it opens.
        externalPick: null,
        // The External office a file came back from, picked on the Receive card.
        externalFrom: null,
        listsLoading: false,
        autoRefresh: false,
        autoRefreshSeconds: AUTO_REFRESH_SECONDS,
        lastRefreshed: null,
        _autoTimer: null,
        lists: { pending: [], held: [], sent: [] },
        // Mails tab (key 'memo'): '' all, or one document kind (mail, memo, file, other).
        memoFilter: '',
        // Incoming is split into two inner tabs (user, 2026-10-16): 'pending' = Yet to
        // Receive (awaiting receipt), 'held' = Received (held here). Rows carry the bucket.
        incomingView: 'pending',
        incomingViews: [
            { key: 'pending', label: 'Yet to Receive' },
            { key: 'held', label: 'Received' },
        ],
        // Register pagination, client-side over visibleRows(); Export still takes them all.
        page: 1,
        perPage: 25,
        perPageOptions: [10, 25, 50, 100],
        subTabs: [
            { key: 'incoming', label: 'Incoming' },
            { key: 'outgoing', label: 'Outgoing' },
        ],
        scan: blankScan(),
        scanFocused: false,
        send: blankSend(),
        edit: blankEdit(),
        batch: blankBatch(),
        manual: blankManual(),
        indexed: { items: [], loading: false, loaded: false },
        _indexTimer: null,
        _indexSeq: 0,
        // readOnly: opened from a searched file that is not at this office; no actions.
        profile: { open: false, loading: false, tab: 'history', data: null, match: null, readOnly: false },
        sheetBusy: false,
        lightbox: { open: false, items: [], index: 0 },
        keyTimes: [],
        autoTimer: null,
        globalBuffer: '',
        globalTimes: [],
        // Each entry type has its own colour (inline, so the Tailwind v2 CDN cannot drop it).
        entryTypes: [
            { value: 'file', icon: 'folder-check', label: 'Indexed file', hint: 'No tracking sheet or QR, but the file is indexed.',
              solid: '#16a34a', bg: '#f0fdf4', tint: '#dcfce7', text: '#166534', border: '#bbf7d0' },
            { value: 'unindexed', icon: 'folder-x', label: 'Not indexed', hint: 'A file number that has not been indexed yet.',
              solid: '#ea580c', bg: '#fff7ed', tint: '#ffedd5', text: '#9a3412', border: '#fed7aa' },
            { value: 'non_file', icon: 'mail', label: 'Not a regular Mail/Letter/Memo/File', hint: 'A letter, memo or other document — not a file folder.',
              solid: '#2563eb', bg: '#eff6ff', tint: '#dbeafe', text: '#1e40af', border: '#bfdbfe' },
        ],
        // Each kind has its own colour: solid when chosen, tinted otherwise and on badges.
        // Inline, so the Tailwind v2 CDN cannot drop them.
        documentKinds: [
            { value: 'mail', icon: 'mail', label: 'Mail', solid: '#2563eb', bg: '#dbeafe', text: '#1e40af', border: '#bfdbfe' },
            { value: 'letter', icon: 'mail-open', label: 'Letter', solid: '#db2777', bg: '#fce7f3', text: '#9d174d', border: '#fbcfe8' },
            { value: 'memo', icon: 'sticky-note', label: 'Memo', solid: '#d97706', bg: '#fef3c7', text: '#92400e', border: '#fde68a' },
            { value: 'file', icon: 'folder', label: 'File', solid: '#16a34a', bg: '#dcfce7', text: '#166534', border: '#bbf7d0' },
            { value: 'other', icon: 'file-question', label: 'Other', solid: '#7c3aed', bg: '#ede9fe', text: '#5b21b6', border: '#ddd6fe' },
        ],
        senderTypes: ['Internal', 'External', 'Other'],
        registerTabs: [
            { key: 'held', label: 'Files', badge: 'bg-green-100 text-green-800' },
            { key: 'memo', label: 'Mails', badge: 'bg-blue-100 text-blue-700' },
        ],

        init() {
            // Anything that changes which rows are listed goes back to page 1.
            ['tab', 'sub', 'incomingView', 'filter', 'memoFilter', 'dateFrom', 'dateTo', 'perPage']
                .forEach((key) => this.$watch(key, () => { this.page = 1; }));

            // The Filter box also searches server side: Outgoing beyond "Last N days" (with no
            // date range), and files that are not at this office, listed read only.
            this.$watch('filter', () => {
                clearTimeout(this._searchTimer);
                this._searchTimer = setTimeout(() => {
                    const q = this.outgoingSearch();
                    if (q !== this._lastSearch) this.loadLists(true);
                }, 400);
            });

            // Normal users work as the office their account maps to (server-side,
            // config/file_movement.php) and cannot change it. Only a super admin
            // picks an office, remembered per user in localStorage.
            let start = '';
            if (!this.canChooseOffice) {
                start = this.myOffice ? this.myOffice.code : '';
            } else {
                const saved = store.get(officeKey) || '';
                start = this.offices.some(o => o.office_code === saved) ? saved : (this.myOffice ? this.myOffice.code : '');
            }
            if (start) {
                this.office = start;
                this.officeLocked = true;
                this.loadLists();
                this.$nextTick(() => this.focusScan());
            }

            // Render icons Alpine adds later (lists, profile, tabs). Not via
            // lucide.createIcons(): this Lucide build keeps data-lucide on the SVGs
            // it makes, so every call rebuilds every icon on the page — and those
            // mutations would re-trigger this observer. Only this page's
            // unrendered <i> tags are touched here.
            let pending = false;
            const root = this.$el;
            const render = () => { pending = false; renderLucide(root); };
            new MutationObserver(() => {
                if (pending || !root.querySelector('i[data-lucide]')) return;
                pending = true;
                requestAnimationFrame(render);
            }).observe(root, { childList: true, subtree: true });
            renderLucide(root);

            document.addEventListener('keydown', (e) => this.onGlobalKeydown(e));

            // Auto refresh: per-viewer choice, remembered in this browser.
            this.autoRefresh = store.get(autoRefreshKey) === '1';
            this.startAutoRefresh();
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden && this.autoRefresh && this.canAutoRefresh()) this.loadLists(true);
            });
        },

        // ── Auto refresh ──────────────────────────────────────────────────
        toggleAutoRefresh() {
            this.autoRefresh = !this.autoRefresh;
            store.set(autoRefreshKey, this.autoRefresh ? '1' : '0');
            this.startAutoRefresh();
            if (this.autoRefresh) this.loadLists(true);
        },

        startAutoRefresh() {
            if (this._autoTimer) { clearInterval(this._autoTimer); this._autoTimer = null; }
            if (!this.autoRefresh) return;
            this._autoTimer = setInterval(() => {
                if (!document.hidden && this.canAutoRefresh()) this.loadLists(true);
            }, this.autoRefreshSeconds * 1000);
        },

        // Skip a tick while the page is busy or the user is mid-form, so nothing
        // they are typing or sending is disturbed.
        canAutoRefresh() {
            return !!this.office && !this.listsLoading && !this.manual.open && !this.edit.open
                && !this.send.row && !this.batch.running;
        },

        // ── Office ────────────────────────────────────────────────────────
        officeGroups() {
            const groups = [];
            const byDept = {};
            this.offices.forEach(o => {
                const d = o.department || 'Other';
                if (!byDept[d]) { byDept[d] = { department: d, items: [] }; groups.push(byDept[d]); }
                byDept[d].items.push(o);
            });
            return groups;
        },

        officeName(code) {
            const o = this.offices.find(i => i.office_code === code);
            return o ? this.officeLabel(o) : code;
        },
        // "Name (CODE)"; External offices show the name only (user, 2026-11-26: their EXT… codes are internal).
        officeLabel(o) {
            return o.is_external ? o.office_name.trim() : o.office_name.trim() + ' (' + o.office_code + ')';
        },

        // Change office (user, 2026-11-26): MLPP, KAMMA (KNUPDA), KADCA (KNUPDA) or Other MDAs first, then the office.
        officeBodyOf(o) {
            return o && o.is_external ? this.externalParts(o).body : 'MLPP';
        },
        officeBodyLabel(key) {
            return key === 'MLPP' ? 'Ministry of Land and Physical Planning (MLPP)' : key;
        },
        officeBodies() {
            const look = {
                'MLPP': { hint: 'Ministry departments', color: '#4338ca', border: '#a5b4fc' },
                'KAMMA (KNUPDA)': { hint: 'KAMMA departments and units', color: '#7e22ce', border: '#d8b4fe' },
                'KADCA (KNUPDA)': { hint: 'KADCA departments and units', color: '#0f766e', border: '#5eead4' },
                'Other MDAs': { hint: 'Other Kano State MDAs', color: '#b45309', border: '#fcd34d' },
            };
            // The External cards only; Internal (MLPP) is its own card.
            const keys = [...new Set(this.offices.map(o => this.officeBodyOf(o)))].filter(k => k !== 'MLPP');
            return keys.map(key => ({ key, label: this.officeBodyLabel(key), count: this.offices.filter(o => this.officeBodyOf(o) === key).length,
                ...(look[key] || { hint: 'Offices', color: '#374151', border: '#d1d5db' }) }));
        },
        officeInBody(code, body) {
            return this.officeBodyOf(this.offices.find(o => o.office_code === code)) === body;
        },
        // The groups of one kind; External groups are labelled by their department only.
        officeGroupsFor(body) {
            return this.officeGroups()
                .filter(g => g.items.length && this.officeBodyOf(g.items[0]) === body)
                .map(g => ({ ...g, label: g.items[0].is_external ? (this.externalParts(g.items[0]).department || body) : g.department }));
        },
        pickOfficeBody(key) {
            this.officeBody = key;
            if (!this.officeInBody(this.office, key)) this.office = '';
        },
        changeOffice() {
            this.officeBefore = this.office;
            this.officeBody = '';
            this.officeLocked = false;
            this.$nextTick(() => window.lucide && window.lucide.createIcons());
        },
        cancelOfficeChange() {
            if (!this.officeBefore) return;
            this.office = this.officeBefore;
            this.officeBody = '';
            this.officeLocked = true;
        },

        lockOffice() {
            if (!this.office || !this.canChooseOffice) return;
            store.set(officeKey, this.office);
            this.officeLocked = true;
            this.closeProfile();
            this.loadLists();
            this.$nextTick(() => this.focusScan());
        },

        setMode(mode) {
            if (this.batch.running) return;
            this.mode = mode;
            // A receive batch and a send batch hold different files.
            if (this.batch.on) this.batch = blankBatch(true);
            this.scan = blankScan();
            this.send = blankSend();
            this.focusScan();
        },

        focusScan() {
            if (this.$refs.scanBox && !this.manual.open && !this.send.row) this.$refs.scanBox.focus();
        },

        // ── HTTP ──────────────────────────────────────────────────────────
        async request(url, options = {}) {
            const res = await fetch(url, {
                credentials: 'same-origin',
                ...options,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(options.body ? { 'Content-Type': 'application/json' } : {}),
                },
            });
            let data = {};
            try { data = await res.json(); } catch (e) { data = {}; }
            if (res.status === 401 || res.status === 419) {
                // Logged out (session ended): say so instead of showing empty lists (user, 2026-11-02).
                const err = new Error('Your login has ended. Refresh the page (F5) and log in again.');
                err.sessionExpired = true;
                throw err;
            }
            if (!res.ok || data.success === false) {
                const errors = data.errors ? Object.values(data.errors).flat().join(' ') : '';
                const err = new Error(data.message || errors || ('Request failed (' + res.status + ')'));
                err.data = data;
                throw err;
            }
            return data;
        },

        notify(icon, text) {
            if (window.Swal) {
                Swal.fire({ icon, text, toast: true, position: 'top-end', timer: icon === 'error' ? 6000 : 3000, showConfirmButton: false });
            } else {
                alert(text);
            }
        },

        // ── Dashboard / register ──────────────────────────────────────────
        // `silent`: an automatic refresh, so a failure is not shown as a pop-up every tick.
        async loadLists(silent = false) {
            if (!this.office) return;
            // Only the newest request may fill the lists: while someone types, an older (slower)
            // search could otherwise answer last and show the wrong rows (user, 2026-11-24).
            const seq = this._listsSeq = (this._listsSeq || 0) + 1;
            this.listsLoading = true;
            try {
                const params = { office: this.office, days: this.days };
                if (this.dateFrom) params.from = this.dateFrom;
                if (this.dateTo) params.to = this.dateTo;
                // The server ignores the search for Outgoing when a date range is set.
                const q = this.outgoingSearch();
                if (q) params.q = q;
                this._lastSearch = q;
                const data = await this.request(this.urls.lists + '?' + new URLSearchParams(params));
                if (seq !== this._listsSeq) return;
                const pending = (data.pending || []).map(r => ({ ...r, bucket: 'pending' }));
                const held = (data.held || []).map(r => ({ ...r, bucket: 'held' }));
                // Memo: the letters, memos and other non-files at this office, waiting or held.
                const memo = [...pending, ...held].filter(r => r.file_type === 'NON_FILE');
                // Searched files that are not at this office: shown read only, never counted.
                const elsewhere = (data.elsewhere || []).map(r => ({ ...r, bucket: 'elsewhere', elsewhere: true }));
                this.lists = { pending, held, sent: data.sent || [], memo, elsewhere };
                this.lastRefreshed = new Date();
            } catch (e) {
                if (seq !== this._listsSeq) return;
                if (e.sessionExpired) {
                    // Once, even on an automatic refresh or a search.
                    if (!this._sessionWarned) this.notify('error', e.message);
                    this._sessionWarned = true;
                } else if (silent) console.warn('[File Movement] auto refresh failed:', e.message);
                else this.notify('error', e.message);
            } finally {
                if (seq === this._listsSeq) this.listsLoading = false;
            }
        },

        isToday(value) {
            if (!value) return false;
            const d = new Date(String(value).replace(' ', 'T'));
            return !isNaN(d.getTime()) && d.toDateString() === new Date().toDateString();
        },

        // Each card counts files and memos together, and says how many of each,
        // so it adds up with the Files and Mails tabs.
        cards() {
            const periods = { 1: 'today', 7: 'in the last 7 days', 30: 'in the last 30 days', 90: 'in the last 90 days' };
            if (this.dateFrom || this.dateTo) periods[this.days] = this.rangeLabel().toLowerCase();
            // Incoming cards open the matching inner tab (Yet to Receive / Received).
            const buckets = { pending: 'pending', held: 'held', today: 'held' };
            const card = (key, sub, label, rows, icon, text, bg, hint) => {
                const memo = rows.filter(r => r.file_type === 'NON_FILE').length;
                return { key, tab: 'held', sub, bucket: buckets[key] || null, label, value: rows.length, files: rows.length - memo, memo, icon, text, bg, hint };
            };
            return [
                card('pending', 'incoming', 'Pending Receipt', this.lists.pending, 'inbox', 'text-yellow-600', 'bg-yellow-100', 'Sent to this office, not yet received'),
                card('held', 'incoming', 'Held Here', this.lists.held, 'folder-open', 'text-green-600', 'bg-green-100', 'Received and not yet sent on'),
                card('today', 'incoming', 'Received Today', this.lists.held.filter(r => this.isToday(r.since)), 'calendar-check', 'text-blue-600', 'bg-blue-100', 'Still held, received today'),
                card('transit', 'outgoing', 'In Transit', this.lists.sent.filter(r => r.state === 'In transit'), 'truck', 'text-orange-600', 'bg-orange-100', 'Sent out, awaiting receipt'),
                card('sent', 'outgoing', 'Outgoing', this.lists.sent, 'send', 'text-indigo-600', 'bg-indigo-100', 'Sent out ' + (periods[this.days] || '')),
            ];
        },

        // Rows for a tab (held = regular files, memo = Not a regular File/Mail) and
        // sub-tab. Incoming mixes files waiting for receipt (Receive) with files held
        // here (Send); each row's bucket says which.
        tabRows(tab, sub) {
            const isMemo = (r) => r.file_type === 'NON_FILE';
            const want = tab === 'memo' ? isMemo : (r) => !isMemo(r);
            if (sub === 'outgoing') return (this.lists.sent || []).filter(want);
            return [...(this.lists.pending || []), ...(this.lists.held || [])].filter(want);
        },

        // 'incoming' or 'sent' (Outgoing).
        view() {
            return this.sub === 'outgoing' ? 'sent' : 'incoming';
        },

        tabCount(key) {
            // The tab's total: Incoming + Outgoing (each sub-tab shows its own count); follows the Filter box.
            return this.subCount(key, 'incoming') + this.subCount(key, 'outgoing');
        },
        subCount(tab, sub) {
            return this.searched(this.tabRows(tab, sub)).length;
        },

        // Incoming inner-tab count (Yet to Receive / Received); follows the Filter box like subCount().
        incomingCount(tab, bucket) {
            return this.searched(this.tabRows(tab, 'incoming')).filter(r => this.rowBucket(r) === bucket).length;
        },

        openCard(card) {
            if (!card.tab) return;
            this.tab = card.tab;
            this.sub = card.sub || 'incoming';
            if (card.bucket) this.incomingView = card.bucket;
        },
        cardActive(card) {
            return !!card.tab && this.tab === card.tab && this.sub === (card.sub || 'incoming')
                && (!card.bucket || this.sub !== 'incoming' || this.incomingView === card.bucket);
        },

        // This office's rows for the tab, sub-tab, Filter box, Memo type and date range (what Export takes).
        officeRows() {
            let rows = this.inDateRange(this.searched(this.tabRows(this.tab, this.sub)));
            if (this.view() === 'incoming') rows = rows.filter(r => this.rowBucket(r) === this.incomingView);
            return this.memoTyped(rows);
        },
        // Plus, while the Filter box searches, matching files that are not at this office
        // (user, 2026-11-02): under every sub-tab, read only, whatever the date range.
        // Shown on Files and Mails alike (user, 2026-11-02: a mail searched from the Files tab showed
        // "Nothing here"); the Type column says which it is.
        elsewhereRows() {
            if (!this.outgoingSearch()) return [];
            return this.memoTyped(this.searched(this.lists.elsewhere || []));
        },
        memoTyped(rows) {
            return this.tab === 'memo' && this.memoFilter ? rows.filter(r => this.memoMatches(r, this.memoFilter)) : rows;
        },
        visibleRows() {
            return [...this.officeRows(), ...this.elsewhereRows()];
        },

        // ── Pagination ────────────────────────────────────────────────────
        pageCount() {
            return Math.max(1, Math.ceil(this.topRows().length / this.perPage));
        },
        // Clamped, so a refresh that shrinks the list never leaves an empty page.
        currentPage() {
            return Math.min(Math.max(1, this.page), this.pageCount());
        },
        pageOffset() {
            return (this.currentPage() - 1) * this.perPage;
        },
        // Files sent to units of one department collapse into one row, where the first of
        // them was (user, 2026-11-04). A department with one file stays a plain row.
        topRows() {
            // Read every input here, so Alpine still knows what the rows depend on.
            const key = [this.tab, this.sub, this.incomingView, this.filter, this.memoFilter, this.dateFrom, this.dateTo].join('\u0001');
            const lists = rawOf(this.lists);
            if (topRowsMemo.key === key && topRowsMemo.lists === lists) return topRowsMemo.rows;
            const rows = this.buildTopRows();
            topRowsMemo = { key, lists, rows };
            return rows;
        },
        buildTopRows() {
            const rows = this.visibleRows();
            // Sent to a unit, or In-Unit between offices of one department with no unit (2026-11-26).
            const groupOf = (r) => ((r.to_unit || r.category === 'in_unit') && r.to_department && !r.elsewhere ? r.to_department : null);
            const groups = {};
            rows.forEach((r) => {
                const d = groupOf(r);
                if (d) (groups[d] = groups[d] || []).push(r);
            });
            const out = [];
            rows.forEach((r) => {
                const d = groupOf(r);
                if (!d || groups[d].length < 2) {
                    out.push(r);
                } else if (groups[d][0] === r) {
                    out.push({ group: true, department: d, rows: groups[d] });
                }
            });
            return out;
        },
        // A page of top rows, as the lines the table draws: a department row, and when it
        // is open a row per unit, then that unit's files. A unit with one file shows the
        // file itself. Pages count top rows only. A search opens everything.
        pagedItems() {
            const searching = String(this.filter || '').trim() !== '';
            const items = [];
            const offset = this.pageOffset();
            this.topRows().slice(offset, offset + this.perPage).forEach((r, i) => {
                const sn = String(offset + i + 1);
                if (!r.group) {
                    items.push({ key: r.row_key || r.id, sn, rows: [r] });
                    return;
                }
                const key = this.tab + '|' + r.department;
                const open = searching || !!this.openGroups[key];
                items.push({ dept: true, key, groupKey: key, sn, department: r.department, open, all: r.rows, rows: [] });
                if (!open) return;
                const units = new Map();
                r.rows.forEach((f) => units.set(f.to_unit || '', [...(units.get(f.to_unit || '') || []), f]));
                let u = 0;
                [...units.entries()].forEach(([name, files]) => {
                    // No unit (office to office inside the department): the files sit straight under the department.
                    if (!name) {
                        files.forEach((f) => items.push({ key: f.row_key || f.id, sn: sn + '.' + (++u), rows: [f] }));
                        return;
                    }
                    const unitSn = sn + '.' + (++u);
                    if (files.length < 2) {
                        items.push({ key: files[0].row_key || files[0].id, sn: unitSn, rows: files });
                        return;
                    }
                    const unitKey = key + '|' + name;
                    const unitOpen = searching || !!this.openGroups[unitKey];
                    items.push({ unit: true, key: unitKey, groupKey: unitKey, sn: unitSn, dot: true, name, open: unitOpen, all: files, rows: unitOpen ? files : [] });
                });
            });
            return items;
        },
        toggleGroup(item) {
            this.openGroups = { ...this.openGroups, [item.groupKey]: !this.openGroups[item.groupKey] };
        },
        groupUnits(item) {
            const units = [...new Set(item.all.map(r => r.to_unit).filter(Boolean))];
            const plain = item.all.filter(r => !r.to_unit).length;
            return [units.join(', '), plain ? plain + ' In-Unit (office to office)' : ''].filter(Boolean).join(' · ');
        },
        goToPage(n) {
            this.page = Math.min(Math.max(1, n), this.pageCount());
        },
        // First, last, and up to two either side of the current page; null marks a gap.
        pageNumbers() {
            const total = this.pageCount();
            const cur = this.currentPage();
            const out = [];
            for (let n = 1; n <= total; n++) {
                if (n === 1 || n === total || Math.abs(n - cur) <= 2) {
                    out.push(n);
                } else if (out[out.length - 1] !== null) {
                    out.push(null);
                }
            }
            return out;
        },

        // ── Date range ────────────────────────────────────────────────────
        // A row's date is `since` (received / sent / logged); compared as Y-m-d.
        rowDay(r) {
            const v = String(r.since || '').trim();
            if (!v) return '';
            const m = v.match(/^(\d{4})-(\d{2})-(\d{2})/);
            if (m) return m[0];
            const d = new Date(v);
            if (isNaN(d.getTime())) return '';
            const pad = (n) => String(n).padStart(2, '0');
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        },
        inDateRange(rows) {
            if (!this.dateFrom && !this.dateTo) return rows;
            return rows.filter(r => {
                const day = this.rowDay(r);
                if (!day) return false;
                return (!this.dateFrom || day >= this.dateFrom) && (!this.dateTo || day <= this.dateTo);
            });
        },
        onDateRangeChange() {
            if (this.dateFrom && this.dateTo && this.dateFrom > this.dateTo) {
                [this.dateFrom, this.dateTo] = [this.dateTo, this.dateFrom];
            }
            this.loadLists();
        },
        clearDateRange() {
            this.dateFrom = '';
            this.dateTo = '';
            this.loadLists();
        },
        rangeLabel() {
            const f = (v) => {
                const [y, m, d] = v.split('-');
                return d + '/' + m + '/' + y;
            };
            if (this.dateFrom && this.dateTo) return this.dateFrom === this.dateTo ? 'On ' + f(this.dateFrom) : 'From ' + f(this.dateFrom) + ' to ' + f(this.dateTo);
            if (this.dateFrom) return 'From ' + f(this.dateFrom);
            if (this.dateTo) return 'Up to ' + f(this.dateTo);
            return '';
        },

        // The Filter box text sent to the server for the all-time Outgoing search
        // (3+ characters, so a stray letter does not pull every old send).
        outgoingSearch() {
            const q = String(this.filter || '').trim();
            return q.length >= 3 ? q.slice(0, 100) : '';
        },

        // The Filter box: case-insensitive, over everything the row shows (and its ids), on every
        // tab and sub-tab. Several words must all match, in any column.
        searched(rows) {
            // A run of I / l / 1 matches any mix of them (TV.III typed TV.IIl), as the server search does.
            const roman = (t) => t.replace(/[il1]{2,}/g, (m) => 'i'.repeat(m.length));
            const words = this.filter.trim().toLowerCase().split(/\s+/).filter(Boolean).map(roman);
            if (!words.length) return rows;
            return rows.filter(r => {
                const text = roman(this.rowSearchText(r));
                return words.every(w => text.includes(w));
            });
        },
        // Export what the register shows now (tab, sub-tab, Filter box, Memo type, date range)
        // as a CSV that opens in Excel (UTF-8 with BOM), or as a PDF.
        exportData() {
            const rows = this.officeRows();   // the register only; read-only search rows are not exported
            const sent = this.view() === 'sent';
            // No Notes, Reference, Tracking ID or Log ID in the export (user, 2026-10-16).
            // To: office before officer, as the table shows it. Purpose follows Status, and the
            // sending / receiving officers sign after From / To (Office) on the PDF (user, 2026-10-22).
            const head = ['S/N', 'File Number', 'Title', 'Type', 'Status', 'Purpose', 'From', SIGN_SENDER, 'To (Office)', SIGN_RECEIVER,
                'To (Officer)', sent ? 'Sent' : 'Date', 'Sender', 'Sender Name'];
            const status = (r) => sent ? (r.state || '')
                : [r.bucket === 'pending' ? 'Awaiting receipt' : 'Held here', r.legacy ? 'Legacy log' : '', r.not_indexed ? 'Not indexed' : '',
                   r.request_type === 'SUBMITTED' ? 'Submitted Request' : ''].filter(Boolean).join('; ');
            const type = (r) => r.file_type === 'NON_FILE' ? (r.document_kind ? this.kindText(r.document_kind, r.mail_type) : 'Mail') : 'File';
            const body = rows.map((r, i) => [
                i + 1, r.file_number || r.related_file_number || '', String(r.file_title || '').trim().toUpperCase(), type(r), status(r),
                nice(r.purpose) || '', nice(r.from) || '', '', nice(r.to) || '', '', nice(r.to_officer) || '', r.since ? this.fmt(r.since) : '',
                [r.sender_type && r.sender_type !== 'Other' ? r.sender_type : '', r.sender || ''].filter(Boolean).join(' — '),
                [nice(r.sender_name) || '', r.sender_rank ? '(' + r.sender_rank + ')' : ''].filter(Boolean).join(' '),
            ]);
            const tabName = this.tab === 'memo' ? 'memo' : 'held';
            const stamp = new Date();
            const pad = (n) => String(n).padStart(2, '0');
            const fileBase = ['file-movement', this.office || 'office', tabName, this.sub,
                stamp.getFullYear() + '-' + pad(stamp.getMonth() + 1) + '-' + pad(stamp.getDate()) + '_' + pad(stamp.getHours()) + pad(stamp.getMinutes())].join('_');
            const officeRow = (this.offices || []).find(o => o.office_code === this.office) || {};
            const officeName = officeRow.office_name || this.office || '';
            const tabLabel = (this.tab === 'memo' ? 'Mails' : 'Files') + ' — '
                + (this.sub === 'outgoing' ? 'Outgoing' : 'Incoming — ' + (this.incomingView === 'held' ? 'Received' : 'Yet to Receive'));
            const period = this.rangeLabel() || (sent ? ({ 1: 'Today', 7: 'Last 7 days', 30: 'Last 30 days', 90: 'Last 90 days' }[this.days] || '') : '');
            return { rows, head, body, fileBase, officeName, tabLabel, period, stamp };
        },

        download(blob, name) {
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = name;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 0);
        },

        exportRows(format = 'csv') {
            this.exportOpen = false;
            if (!this.officeRows().length) { this.notify('info', 'Nothing to export.'); return; }
            return format === 'pdf' ? this.exportPdf() : this.exportCsv();
        },

        exportCsv() {
            const data = this.exportData();
            const { rows, fileBase } = data;
            // The signature columns are for the printed page only.
            const keep = data.head.map((h, i) => i).filter(i => ![SIGN_SENDER, SIGN_RECEIVER].includes(data.head[i]));
            const head = keep.map(i => data.head[i]);
            const body = data.body.map(line => keep.map(i => line[i]));
            // Quote every cell; a leading = + - @ is prefixed so Excel does not run it as a formula.
            const cell = (v) => {
                let t = String(v ?? '');
                if (/^[=+\-@]/.test(t)) t = "'" + t;
                return '"' + t.replace(/"/g, '""') + '"';
            };
            const csv = [head, ...body].map(line => line.map(cell).join(',')).join('\r\n');
            this.download(new Blob([String.fromCharCode(0xFEFF) + csv], { type: 'text/csv;charset=utf-8;' }), fileBase + '.csv');
            this.notify('success', 'Exported ' + rows.length + ' row' + (rows.length === 1 ? '' : 's') + '.');
        },

        // jsPDF + autotable, loaded on first use (the same CDN builds other KLAES pages use).
        loadPdfLibs() {
            const ready = () => window.jspdf && window.jspdf.jsPDF;
            if (ready() && window.jspdf.jsPDF.API.autoTable) return Promise.resolve();
            const load = (src) => new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = src;
                s.onload = resolve;
                s.onerror = () => reject(new Error('Could not load the PDF library. Check the connection and try again.'));
                document.head.appendChild(s);
            });
            const base = ready() ? Promise.resolve() : load('https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js');
            return base.then(() => window.jspdf.jsPDF.API.autoTable ? null
                : load('https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.7.1/jspdf.plugin.autotable.min.js'));
        },

        async exportPdf() {
            const { rows, head, body, fileBase, officeName, tabLabel, period, stamp } = this.exportData();
            try {
                await this.loadPdfLibs();
            } catch (e) {
                this.notify('error', e.message);
                return;
            }
            // The PDF leaves out the system ids so the table fits a landscape page; the CSV keeps them.
            const keep = head.map((h, i) => i).filter(i => !['Sender Name'].includes(head[i]));
            const doc = new window.jspdf.jsPDF({ orientation: 'landscape', unit: 'pt', format: 'a4' });
            const pageW = doc.internal.pageSize.getWidth();
            doc.setFontSize(13);
            doc.setFont(undefined, 'bold');
            doc.text('File Movement Register', 30, 32);
            doc.setFont(undefined, 'normal');
            doc.setFontSize(9);
            doc.text([officeName, tabLabel, period].filter(Boolean).join('   |   '), 30, 48);
            doc.text('Generated ' + stamp.toLocaleString() + '   |   ' + rows.length + ' record' + (rows.length === 1 ? '' : 's'), pageW - 30, 48, { align: 'right' });
            doc.autoTable({
                head: [keep.map(i => head[i])],
                body: body.map(line => keep.map(i => String(line[i] ?? ''))),
                startY: 60,
                margin: { left: 30, right: 30, bottom: 30 },
                styles: { fontSize: 7, cellPadding: 3, overflow: 'linebreak', valign: 'top' },
                headStyles: { fillColor: [79, 70, 229], textColor: 255, fontStyle: 'bold' },
                alternateRowStyles: { fillColor: [245, 247, 250] },
                // Signature columns: wide and tall enough to sign in.
                columnStyles: keep.reduce((styles, col, pos) => {
                    if ([SIGN_SENDER, SIGN_RECEIVER].includes(head[col])) styles[pos] = { cellWidth: 62, minCellHeight: 24 };
                    return styles;
                }, { 0: { cellWidth: 26, halign: 'right' } }),
                didDrawPage: () => {
                    const h = doc.internal.pageSize.getHeight();
                    doc.setFontSize(8);
                    doc.text('Page ' + doc.internal.getNumberOfPages(), pageW - 30, h - 14, { align: 'right' });
                },
            });
            doc.save(fileBase + '.pdf');
            this.notify('success', 'Exported ' + rows.length + ' row' + (rows.length === 1 ? '' : 's') + ' to PDF.');
        },

        rowSearchText(r) {
            const raw = rawOf(r);
            let text = searchTextCache.get(raw);
            if (text === undefined) {
                text = this.buildRowSearchText(r);
                searchTextCache.set(raw, text);
            }
            return text;
        },
        buildRowSearchText(r) {
            const bucket = r.bucket === 'pending' ? 'awaiting receipt' : (r.bucket === 'held' ? 'held here' : '');
            return [
                r.file_number, r.related_file_number, r.file_title, r.tracking_id, r.log_id,
                r.file_type === 'NON_FILE' ? 'not a regular mail letter memo file' : '',
                this.kindText(r.document_kind, r.mail_type), r.mail_type,
                r.not_indexed ? 'not indexed' : '', r.legacy ? 'legacy log' : '', r.request_type === 'SUBMITTED' ? 'submitted request' : '',
                r.from, r.to, r.to_unit, r.to_officer, r.now_at, r.state, bucket,
                r.since, r.since ? this.fmt(r.since) : '',
                r.purpose, r.notes, r.reference, r.sender, r.sender_name, r.sender_rank,
            ].filter(v => v !== null && v !== undefined && v !== '').map(v => nice(String(v))).join(' | ').toLowerCase();
        },

        memoMatches(r, want) {
            return r.document_kind === want;
        },
        memoCount(want) {
            return this.searched(this.tabRows('memo', this.sub)).filter(r => !want || this.memoMatches(r, want)).length;
        },

        // ── Correct a "Not a regular File/Mail" entry: Mail/File and mail type ──
        canEditDetails() {
            const d = this.profile.data;
            return !!(this.canEditLogs && !this.profile.readOnly && d && d.file.non_file && d.tracker);
        },
        async editDetails() {
            const d = this.profile.data;
            if (!this.canEditDetails() || !window.Swal) return;
            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const kind = d.file.document_kind || '';
            const current = kind === 'other' ? (d.file.mail_type || '') : '';
            const field = 'width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px 10px;font-size:14px;margin-top:4px;';
            const label = 'display:block;font-size:12px;font-weight:600;color:#4b5563;margin-top:12px;';
            const html = '<div style="text-align:left">'
                + '<label style="' + label + 'margin-top:0;">Title / subject *</label><input id="ed-title" maxlength="255" style="' + field + '" value="' + esc(d.file.file_title || '') + '">'
                + '<label style="' + label + '">What is it? *</label><select id="ed-kind" style="' + field + '"><option value="">— Select —</option>'
                + this.documentKinds.map(k => '<option value="' + k.value + '"' + (k.value === kind ? ' selected' : '') + '>' + k.label + (k.value === 'other' ? ' (specify)…' : '') + '</option>').join('') + '</select>'
                + '<input id="ed-type-other" maxlength="100" placeholder="Specify what it is *" style="' + field + '" value="' + esc(current) + '">'
                + '<label style="' + label + '">Reference no.</label><input id="ed-ref" maxlength="255" style="' + field + '" value="' + esc(d.file.reference || '') + '">'
                + '<label style="' + label + '">File number <span style="font-weight:400;color:#9ca3af">(optional — if the document relates to a file)</span></label>'
                + '<input id="ed-related" maxlength="255" style="' + field + '" value="' + esc(d.file.related_file_number || '') + '">'
                + '<label style="' + label + '">Reason for the change *</label><textarea id="ed-reason" rows="2" maxlength="500" style="' + field + '" placeholder="Why is this being corrected?"></textarea>'
                + '</div>';
            const ask = await Swal.fire({
                title: 'Edit details', html, showCancelButton: true, confirmButtonText: 'Save', cancelButtonText: 'Cancel',
                confirmButtonColor: '#2563eb', cancelButtonColor: '#6b7280', reverseButtons: true, focusConfirm: false,
                didOpen: (el) => {
                    const k = el.querySelector('#ed-kind'), o = el.querySelector('#ed-type-other');
                    const sync = () => { o.style.display = k.value === 'other' ? '' : 'none'; };
                    k.addEventListener('change', sync); sync();
                },
                preConfirm: () => {
                    const el = Swal.getPopup();
                    const v = (id) => String(el.querySelector('#' + id).value || '').trim();
                    const k = v('ed-kind');
                    if (!k) { Swal.showValidationMessage('Choose Mail, Letter, Memo, File or Other.'); return false; }
                    const type = k === 'other' ? v('ed-type-other') : null;
                    if (k === 'other' && !type) { Swal.showValidationMessage('Specify what it is.'); return false; }
                    if (!v('ed-title')) { Swal.showValidationMessage('Give the title / subject.'); return false; }
                    if (!v('ed-reason')) { Swal.showValidationMessage('Give a reason for the change.'); return false; }
                    return { document_kind: k, mail_type: type, file_title: v('ed-title'), reference: v('ed-ref') || null,
                        related_file_number: v('ed-related') || null, reason: v('ed-reason') };
                },
            });
            if (!ask.isConfirmed) return;
            this.busy = true;
            try {
                const data = await this.request(this.urls.editDetails, { method: 'POST', body: JSON.stringify({ tracker_id: d.tracker.id, ...ask.value }) });
                this.notify('success', data.message);
                await this.reloadProfile();
                await this.loadLists();
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
            }
        },

        fmt(value) {
            if (!value && value !== 0) return '—';
            const d = typeof value === 'number' ? new Date(value) : new Date(String(value).replace(' ', 'T'));
            if (isNaN(d.getTime())) return value;
            return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' +
                d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
        },

        fmtDate(value) {
            if (!value) return '';
            const d = new Date(String(value).replace(' ', 'T'));
            return isNaN(d.getTime()) ? value : d.toLocaleDateString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric' });
        },

        // ── Scanner detection ─────────────────────────────────────────────
        isScannerBurst(times) {
            if (times.length < SCAN_MIN_LENGTH - 1) return false;
            const avg = times.reduce((a, b) => a + b, 0) / times.length;
            return avg <= SCAN_MAX_GAP_MS;
        },

        onScanKeydown(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(this.autoTimer);
                this.keyTimes = [];
                this.resolve();
                return;
            }
            if (e.key.length !== 1) return;
            const now = performance.now();
            if (this.lastKeyAt && now - this.lastKeyAt <= 120) {
                this.keyTimes.push(now - this.lastKeyAt);
            } else {
                this.keyTimes = [];
            }
            this.lastKeyAt = now;
        },

        // Scanners that send no Enter suffix: look up once the burst goes quiet.
        onScanInput() {
            clearTimeout(this.autoTimer);
            this.autoTimer = setTimeout(() => {
                if (this.scan.q.trim().length >= SCAN_MIN_LENGTH && this.isScannerBurst(this.keyTimes)) {
                    this.keyTimes = [];
                    this.resolve();
                }
            }, SCAN_IDLE_MS);
        },

        onScanPaste() {
            clearTimeout(this.autoTimer);
            setTimeout(() => this.resolve(), 30);
        },

        // A scan while focus is elsewhere on the page still lands in the scan box.
        onGlobalKeydown(e) {
            if (!this.officeLocked || this.lightbox.open || this.manual.open) return;
            const t = e.target;
            const tag = (t && t.tagName) || '';
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) || (t && t.isContentEditable)) return;
            if (document.getElementById('global-fileno-modal')?.classList.contains('flex')) return;

            const now = performance.now();
            if (e.key === 'Enter') {
                const buffer = this.globalBuffer;
                const burst = this.isScannerBurst(this.globalTimes);
                this.globalBuffer = '';
                this.globalTimes = [];
                if (buffer.length >= SCAN_MIN_LENGTH && burst) {
                    e.preventDefault();
                    this.scan.q = buffer;
                    this.resolve();
                    this.focusScan();
                }
                return;
            }
            if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) return;
            if (this.globalLastAt && now - this.globalLastAt <= 120) {
                this.globalTimes.push(now - this.globalLastAt);
            } else {
                this.globalBuffer = '';
                this.globalTimes = [];
            }
            this.globalLastAt = now;
            this.globalBuffer += e.key;
        },

        // ── Scan → profile ────────────────────────────────────────────────
        async resolve() {
            const q = this.scan.q.trim();
            if (!q || this.scan.loading) return;
            this.scan.loading = true;
            this.scan.message = '';
            this.scan.matches = [];
            this.send = blankSend();
            try {
                const data = await this.request(this.urls.resolve + '?' + new URLSearchParams({ q }));
                this.scan.matches = data.matches || [];
                this.scan.message = data.message || '';
                if (this.batch.on) {
                    if (this.scan.matches.length === 1) {
                        this.addToBatch(this.scan.matches[0], 'scan');
                        this.scan = blankScan();
                    }
                    return;
                }
                if (this.scan.matches.length === 1) {
                    await this.selectMatch(this.scan.matches[0], true);
                } else if (!this.scan.matches.length) {
                    this.closeProfile();
                }
            } catch (e) {
                this.scan.message = e.message;
            } finally {
                this.scan.loading = false;
            }
        },

        async selectMatch(m, fromScan = false) {
            if (this.batch.on) {
                this.addToBatch(m, 'scan');
                this.scan = blankScan();
                this.focusScan();
                return;
            }
            this.profile.match = m;
            this.profile.readOnly = false;
            await this.loadProfile({ file_number: m.file_number, tracker_id: m.tracker ? m.tracker.id : '' });
            if (!fromScan || !this.profile.data) return;

            if (this.mode === 'in') {
                if (this.autoReceive && this.canReceive()) {
                    await this.receiveProfile();
                }
                this.scan.q = '';
                this.focusScan();
            } else {
                if (this.heldHere()) {
                    this.startSendFromProfile();
                    this.scan.q = '';
                } else {
                    this.scan.message = 'This file is not held at your office — receive it first.';
                }
            }
        },

        async loadProfile(params) {
            this.profile.open = true;
            this.profile.loading = true;
            this.profile.tab = 'history';
            try {
                const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== null && v !== undefined && v !== ''));
                this.profile.data = await this.request(this.urls.profile + '?' + new URLSearchParams(clean));
            } catch (e) {
                this.profile.data = null;
                this.notify('error', e.message);
            } finally {
                this.profile.loading = false;
            }
        },

        async reloadProfile() {
            if (!this.profile.open || !this.profile.data) return;
            const t = this.profile.data.tracker;
            await this.loadProfile({ file_number: this.profile.data.file.file_number || '', tracker_id: t ? t.id : '' });
        },

        openRow(row, startSend = false, unit = null) {
            this.profile.match = { file_number: row.file_number, related_file_number: row.related_file_number, tracking_id: row.tracking_id, file_title: row.file_title, tracker: row.id ? { id: row.id } : null };
            this.profile.readOnly = !!row.elsewhere;
            this.send = blankSend();
            this.loadProfile({ tracker_id: row.id || '', file_number: row.file_number || '' }).then(() => {
                if (this.profile.readOnly) return;
                if (startSend && this.heldHere()) this.startSendFromProfile(unit);
            });
            this.$nextTick(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
        },

        closeProfile() {
            this.profile = { open: false, loading: false, tab: 'history', data: null, match: null, readOnly: false };
            this.send = blankSend();
        },

        heldHere() {
            const t = this.profile.data && this.profile.data.tracker;
            // A legacy hand-over to this office (logged before File Movement) counts as held.
            return !!(t && ((t.current_code === this.office && t.last_status === 'active') || t.legacy_held_at === this.office));
        },

        // Which register a row belongs to; the Memo tab mixes waiting and held ones.
        rowBucket(row) {
            return row.bucket || this.view();
        },

        // "Mail · Letter", "File".
        // Entry-type card: its colour border and tint when picked, a light tint otherwise.
        entryCardStyle(opt, picked) {
            return picked
                ? 'border-color:' + opt.solid + ';background:' + opt.tint + ';box-shadow:0 0 0 3px ' + opt.border + ';'
                : 'border-color:' + opt.border + ';background:' + opt.bg + ';';
        },

        // Badge colours for a kind; unknown kinds stay grey.
        kindStyle(kind) {
            const k = this.documentKinds.find(i => i.value === kind);
            return k ? 'background:' + k.bg + ';color:' + k.text + ';border:1px solid ' + k.border + ';' : 'background:#f3f4f6;color:#374151;';
        },
        // The choice pill: solid when picked, tinted otherwise.
        kindPillStyle(k, picked) {
            return picked
                ? 'background:' + k.solid + ';color:#fff;border-color:' + k.solid + ';'
                : 'background:' + k.bg + ';color:' + k.text + ';border-color:' + k.border + ';';
        },

        // "Memo"; for Other, the text typed ("Circular").
        kindText(kind, other) {
            return kind === 'other' && other ? nice(other) : this.docKindLabel(kind);
        },

        docKindLabel(kind) {
            const k = this.documentKinds.find(i => i.value === kind);
            return k ? k.label : '';
        },

        // A new sender type starts with nothing chosen or typed.
        senderTypeChanged() {
            // Leaving Internal: the department it gave is no longer chosen, so ask again.
            if (this.manual.sender_type !== 'Internal' && this.manual.from_synced) {
                this.manual.from_department = '';
                this.fromDepartmentChanged();
            }
            this.manual.from_synced = this.manual.sender_type === 'Internal';
            this.manual.sender = '';
            this.manual.sender_mda = '';
            this.manual.sender_lga = '';
            this.manual.sender_dept = '';
            this.manual.sender_person = '';
            this.manual.sender_name = '';
            this.manual.sender_rank = '';
            this.manual.sender_rank_other = '';
            if (this.manual.sender_type === 'Internal') this.selfAsSender();
        },

        // Internal sender: the logged-in user by default, with their office's department
        // and their account's rank. Everything stays editable.
        selfAsSender() {
            const m = this.manual;
            const mine = this.offices.find(o => o.office_code === this.office);
            if (mine && mine.department) m.sender_dept = mine.department;
            const me = this.officers.find(o => String(o.id) === String(this.userId));
            if (me) {
                m.sender_person = String(me.id);
                this.pickSenderPerson();
            } else if (this.userName) {
                m.sender_person = 'other';
                m.sender_name = this.userName;
            }
            this.syncFromDepartment();
        },

        // Internal sender names: staff of the chosen department first, then everyone.
        senderPeople() {
            const dept = String(this.manual.sender_dept || '').toLowerCase().replace(/\s*department\s*$/, '').trim();
            if (!dept || dept === 'other') return this.officers;
            const inDept = this.officers.filter(o => {
                const d = String(o.department || '').toLowerCase();
                return d && (d === dept || d.includes(dept) || dept.includes(d));
            });
            const list = inDept.length ? inDept : this.officers;
            // The person already chosen (e.g. the logged-in user) always stays in the list.
            const picked = this.officers.find(o => String(o.id) === String(this.manual.sender_person));
            return picked && !list.includes(picked) ? [picked, ...list] : list;
        },
        // Picking a person fills their rank from their account when it is a listed rank.
        pickSenderPerson() {
            const m = this.manual;
            m.sender_name = '';
            m.sender_rank = '';
            m.sender_rank_other = '';
            const o = this.officers.find(i => String(i.id) === String(m.sender_person));
            if (!o || !o.rank) return;
            const r = this.officerRanks.find(x => x.toLowerCase() === String(o.rank).toLowerCase());
            if (r) m.sender_rank = r;
            else { m.sender_rank = 'other'; m.sender_rank_other = o.rank; }
        },
        senderNameValue() {
            const m = this.manual;
            if (m.sender_type === 'Internal') {
                if (m.sender_person === 'other') return m.sender_name.trim();
                const o = this.officers.find(i => String(i.id) === String(m.sender_person));
                return o ? nice(o.name) : '';
            }
            return m.sender_name.trim();
        },

        // ── Units (CR 30102026 item 34) ──────────────────────────────────
        // Units of a department by name.
        unitsInDept(department) {
            const dept = String(department || '').trim().toLowerCase();
            if (!dept || dept === 'other') return [];
            return this.units.filter(u => String(u.department || '').trim().toLowerCase() === dept);
        },
        myDepartment() {
            const o = this.offices.find(i => i.office_code === this.office);
            return o ? (o.department || 'Other') : '';
        },
        // The card on a row's or a file's Send / Receive button (user, 2026-11-04): Department,
        // or In-Unit with a unit of the user's own department. Then it goes on with that file.
        askMovement(mode, label, proceed) {
            this.externalPick = null;
            this.externalFrom = null;
            this.movementAsk = { ...blankMovement(), open: true, mode, step: 'choose', label, proceed, ext_body: '', ext_department: '', ext_office: '' };
        },
        // External (user, 2026-11-26): KAMMA (KNUPDA), KADCA (KNUPDA) by department and unit, then the other
        // MDAs. They are offices rows (is_external) grouped "External · <body> · <department>"; the pick
        // goes on to the usual Send form with that office as the next office. Send on one file only.
        isExternalOffice(code) {
            const o = code && this.offices.find(i => i.office_code === code);
            return !!(o && o.is_external);
        },
        externalParts(o) {
            const p = String(o.department || '').split(' · ');
            return { body: p[1] || 'Other', department: p[2] || '' };
        },
        externalBodies() {
            return [...new Set(this.offices.filter(o => o.is_external).map(o => this.externalParts(o).body))];
        },
        externalDepartments(body) {
            return [...new Set(this.offices.filter(o => o.is_external && this.externalParts(o).body === body)
                .map(o => this.externalParts(o).department).filter(Boolean))];
        },
        externalOffices(body, department) {
            return this.offices.filter(o => {
                if (!o.is_external) return false;
                const p = this.externalParts(o);
                return p.body === body && p.department === (department || '');
            });
        },
        // Send and Receive of one file (not Batch), once External offices exist (user, 2026-11-26).
        showExternalChoice() {
            const a = this.movementAsk;
            return !a.batch && this.offices.some(o => o.is_external);
        },
        movementPrompt() {
            const a = this.movementAsk;
            if (a.step === 'external') return a.mode === 'in' ? 'Where outside the Ministry did it come from?' : 'Choose where outside the Ministry it goes.';
            if (a.step === 'in_unit') return 'Choose the unit.';
            if (a.step === 'choose' && this.showExternalChoice()) return 'Internal or External?';
            return 'Department or In-Unit?';
        },
        chooseExternal() {
            Object.assign(this.movementAsk, { step: 'external', ext_body: '', ext_department: '', ext_office: '' });
        },
        externalValid() {
            const a = this.movementAsk;
            return !!a.ext_office && this.externalOffices(a.ext_body, a.ext_department).some(o => o.office_code === a.ext_office);
        },
        confirmExternal() {
            if (!this.externalValid()) return;
            // Send: the next office on the Send form. Receive: where it came back from (from_external).
            if (this.movementAsk.mode === 'in') this.externalFrom = this.movementAsk.ext_office;
            else this.externalPick = this.movementAsk.ext_office;
            this.movementAsk.open = false;
            this.movementAsk.proceed(null);
        },
        chooseDepartment() {
            this.movementAsk.open = false;
            this.movementAsk.proceed(null);
        },
        chooseInUnit() {
            const a = this.movementAsk;
            a.in_unit = true;
            a.to_department = this.myDepartment();
            a.step = 'in_unit';
        },
        movementValid() {
            return this.unitChosen(this.movementAsk);
        },
        confirmInUnit() {
            if (!this.movementValid()) return;
            const { to_department, unit_id, unit_other, proceed } = this.movementAsk;
            this.movementAsk.open = false;
            proceed({ to_department, unit_id, unit_other });
        },
        sendRow(row) {
            this.askMovement('out', row.file_number || row.file_title, (unit) => this.openRow(row, true, unit));
        },
        // A file already sent to a unit keeps it, so there is nothing to choose.
        receiveRow(row) {
            if (row.to_unit) return this.receivePending(row);
            this.askMovement('in', row.file_number || row.file_title, (unit) => this.receivePending(row, unit));
        },
        sendFromProfile() {
            const d = this.profile.data;
            this.askMovement('out', d && (d.file.file_number || d.file.file_title), (unit) => this.startSendFromProfile(unit));
        },
        receiveFromProfile() {
            const d = this.profile.data;
            const t = d && d.tracker;
            if (t && t.unit && t.last_status === 'pending_acceptance') return this.receiveProfile();
            this.askMovement('in', d && (d.file.file_number || d.file.file_title), (unit) => this.receiveProfile(unit));
        },
        // Once: the External office picked on the Receive card goes with this receipt only.
        takeExternalFrom() {
            const code = this.externalFrom;
            this.externalFrom = null;
            return code ? { from_external: code } : {};
        },
        // An In-Unit receipt carries the unit chosen on the card.
        receiveUnitFields(unit) {
            if (!unit) return {};
            const other = unit.unit_id === 'other';
            return {
                in_unit_receive: true,
                received_unit_id: other ? null : Number(unit.unit_id),
                received_unit_other: other ? String(unit.unit_other || '').trim() : null,
            };
        },
        // The unit a file picked on the manual log was sent to, for the note above its number.
        async loadManualUnit(fileNumber) {
            this.manual.file_unit = '';
            if (this.mode !== 'in' || !fileNumber) return;
            try {
                const d = await this.request(this.urls.profile + '?' + new URLSearchParams({ file_number: fileNumber }));
                const t = d.tracker;
                if (t && t.unit && this.manual.file_number === fileNumber) {
                    this.manual.file_unit = t.unit + (t.unit_department ? ', ' + t.unit_department : '');
                }
            } catch (e) {
                // Only a note; the server keeps the file's unit either way.
            }
        },
        // The officer is optional on an In-Unit send; "Other" must still be typed.
        officerOk(s) {
            // Optional on an In-Unit send and to an External office (no KLAES staff there); "Other" must still be typed.
            return (s.in_unit || this.isExternalOffice(s.to_office || s.send_to_office)) && s.receiving_officer_id !== 'other' ? true : chosen(s.receiving_officer_id, s.officer_other);
        },
        unitChosen(s) {
            return !!s.to_department && (s.unit_id === 'other' ? String(s.unit_other || '').trim() !== '' : !!s.unit_id);
        },
        fromUnitFields(department, id, other) {
            if (id === 'other') return { from_unit_id: null, from_unit_other: String(other || '').trim() || null };
            const u = this.unitsInDept(department).find(i => String(i.id) === String(id));
            return { from_unit_id: u ? u.id : null, from_unit_other: null };
        },
        unitOk(id, other) {
            return id !== 'other' || String(other || '').trim() !== '';
        },
        // The unit for the request, on an In-Unit send: a listed one of that department, or Other typed.
        unitFields(s) {
            if (!s.in_unit) return {};
            const other = s.unit_id === 'other';
            return {
                to_department: s.to_department,
                receiving_unit_id: other ? null : Number(s.unit_id),
                receiving_unit_other: other ? String(s.unit_other || '').trim() : null,
            };
        },

        // KLAES departments, as the offices table groups them.
        // Ministry departments only; External groups are picked through Internal / External (2026-11-26).
        departments() {
            return this.officeGroups().filter(g => !(g.items[0] && g.items[0].is_external)).map(g => g.department);
        },
        // Received from on the manual log: switching Internal / External clears what was picked.
        setFromKind(kind) {
            if (this.manual.from_kind === kind) return;
            Object.assign(this.manual, { from_kind: kind, from_ext_body: '', from_ext_department: '', from_department: '', from_office: '', from_other: '', unit_id: '', unit_other: '' });
        },
        // External: the body (and its department) give the offices group, as the offices table names it.
        fromExternalChanged() {
            const m = this.manual;
            const hasDepts = m.from_ext_body && this.externalDepartments(m.from_ext_body).length > 0;
            const any = this.offices.find(o => o.is_external && this.externalParts(o).body === m.from_ext_body
                && (!hasDepts || this.externalParts(o).department === m.from_ext_department));
            m.from_department = any && (!hasDepts || m.from_ext_department) ? any.department : '';
            m.from_office = '';
            m.from_other = '';
        },
        // Offices other than mine, narrowed to one department when one is chosen.
        officesIn(dept) {
            return this.offices.filter(o => o.office_code !== this.office && (!dept || (o.department || 'Other') === dept));
        },
        // An Internal sender's department is usually where it was received from too.
        pickSenderDept() {
            this.manual.sender = '';
            this.syncFromDepartment();
        },
        // An Internal sender's department is where it was received from: one dropdown,
        // not two. The office list follows it. Other (typed department) means an office typed too.
        // An External sender (MDA / LGA / other organisation) is itself where it came from.
        senderIsExternal() {
            return this.manual.entry_type === 'non_file' && this.manual.sender_type === 'External';
        },
        senderGivesDepartment() {
            return this.manual.entry_type === 'non_file' && this.manual.sender_type === 'Internal';
        },
        syncFromDepartment() {
            if (!this.senderGivesDepartment()) return;
            const d = this.manual.sender_dept;
            const from = d === 'other' ? 'other' : (d || '');
            if (this.manual.from_department !== from) {
                this.manual.from_department = from;
                this.fromDepartmentChanged();
            }
        },
        // A new department clears the office; outside KLAES there is no office to pick, so Other is typed.
        fromDepartmentChanged() {
            this.manual.from_other = '';
            this.manual.from_office = this.manual.from_department === 'other' ? 'other' : '';
        },

        senderLabel(type, name, person, rank) {
            const who = [nice(person) || '', rank ? '(' + rank + ')' : ''].filter(Boolean).join(' ');
            return [type && type !== 'Other' ? type : '', nice(name) || '', who].filter(Boolean).join(' — ');
        },

        // Date and time stamps for the file overview: first logged, and the latest movement.
        profileStamps() {
            const d = this.profile.data;
            if (!d || !d.tracker) return [];
            const out = [];
            if (d.tracker.created_at) out.push({ label: 'First logged', value: this.fmt(d.tracker.created_at) });
            const events = this.historyEvents().filter(e => e.ts !== null && e.ts !== undefined && isFinite(e.ts));
            const last = events.length ? events[events.length - 1] : null;
            if (last) out.push({ label: 'Last movement', value: this.fmt(last.ts), note: last.label });
            else if (d.tracker.last_at) out.push({ label: 'Last movement', value: this.fmt(d.tracker.last_at) });
            return out;
        },

        canReceive() {
            const d = this.profile.data;
            if (!d || this.profile.loading || this.profile.readOnly) return false;
            if (!d.tracker) return !!d.file.file_number;
            if (this.sentFromHere()) return false;
            // Logged back to Registry (Log a File / Quick Search): it is in the archive,
            // not on its way to anyone — nothing to receive here.
            if (String(d.tracker.status || '').toLowerCase() === 'completed') return false;
            return !this.heldHere();
        },

        // This office sent it on and it is on its way to another office: nothing to receive here.
        sentFromHere() {
            const t = this.profile.data && this.profile.data.tracker;
            if (!t || t.last_status !== 'pending_acceptance' || !t.pending_to || t.pending_to === this.office) return false;
            return t.sent_from ? t.sent_from === this.office : t.current_code === this.office;
        },

        canSend() {
            return !this.profile.readOnly && this.heldHere() && !this.send.row;
        },

        profileHeading() {
            const d = this.profile.data;
            if (d && d.file.file_number) return d.file.file_number;
            if (this.profile.match && this.profile.match.file_number) return this.profile.match.file_number;
            // A mail/letter/memo has no file_number of its own; the list shows the file it relates to.
            if (d && d.file.related_file_number) return d.file.related_file_number;
            if (this.profile.match && this.profile.match.related_file_number) return this.profile.match.related_file_number;
            return (d && d.file.file_title) || 'Document';
        },

        profileTitle() {
            const d = this.profile.data;
            return nice((d && d.file.file_title) || (this.profile.match && this.profile.match.file_title) || '');
        },

        profileLocation() {
            const f = this.profile.data && this.profile.data.file;
            if (!f) return '—';
            // "Plot 12" for a plot number; a descriptive value ("PIECE OF LAND") stands alone.
            const plot = blank(f.plot_number) ? null : (/\d/.test(f.plot_number) ? 'Plot ' + f.plot_number : nice(f.plot_number));
            return [plot, nice(f.district), nice(f.lga)].filter(Boolean).join(', ') || '—';
        },

        profileBadges() {
            const d = this.profile.data;
            if (!d) return [];
            const b = [];
            if (d.file.non_file) {
                b.push({ label: 'Not a regular Mail/Letter/Memo/File', cls: 'bg-gray-100 text-gray-700' });
                if (d.file.document_kind) b.push({ label: this.kindText(d.file.document_kind, d.file.mail_type), style: this.kindStyle(d.file.document_kind) });
            }
            else b.push(d.file.indexed ? { label: 'Indexed', cls: 'bg-green-100 text-green-700' } : { label: 'Not indexed', cls: 'bg-orange-100 text-orange-700' });
            if (d.tracker && d.tracker.request_type === 'SUBMITTED') b.push({ label: 'Submitted Request', cls: 'bg-purple-100 text-purple-700' });
            if (d.file.decommissioned) b.push({ label: 'Decommissioned' + (d.file.successor ? ' → ' + d.file.successor : ''), cls: 'bg-red-100 text-red-700' });
            if (this.heldHere()) b.push({ label: 'Held at your office', cls: 'bg-emerald-100 text-emerald-700' });
            if (d.tracker && d.tracker.legacy_held_at === this.office) b.push({ label: 'Legacy log', cls: 'bg-gray-100 text-gray-700' });
            else if (d.tracker && d.tracker.last_status === 'pending_acceptance') b.push({ label: 'In transit', cls: 'bg-yellow-100 text-yellow-800' });
            return b;
        },

        profileDetails() {
            const d = this.profile.data;
            if (!d) return [];
            const f = d.file;
            const t = d.tracker || {};
            const regs = { 1: 'Registry 1', 2: 'Registry 2', 3: 'Registry 3' };
            const rows = [
                { label: 'File number', value: f.file_number || f.related_file_number },
                { label: 'File title', value: nice(f.file_title) },
                { label: 'Plot no.', value: nice(f.plot_number) },
                { label: 'Plot size', value: f.plot_size },
                { label: 'TP no.', value: f.tp_no },
                { label: 'Land use', value: nice(f.land_use) },
                { label: 'District', value: nice(f.district) },
                { label: 'LGA', value: nice(f.lga) },
                { label: 'Registry', value: regs[f.registry] || nice(f.registry) },
                { label: 'Shelf location', value: f.shelf_location },
                { label: 'Batch no.', value: f.batch_no },
                { label: 'Title status', value: nice(f.title_status) },
                { label: 'Document type', value: this.kindText(f.document_kind, f.mail_type) },
                { label: 'Sender', value: this.senderLabel(f.sender_type, f.sender, f.sender_name, f.sender_rank) },
                { label: 'Reference', value: f.reference },
                { label: 'Logged by', value: nice(t.created_by) },
            ];
            return rows.filter(x => !blank(x.value) || ['File number', 'File title'].includes(x.label));
        },

        initials(name) {
            const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
            return (parts.slice(0, 2).map(p => p[0]).join('') || '?').toUpperCase();
        },

        // ── Movement timeline — same data and order as Quick Search ─────────
        // (create_file_tracker_page/quick_search.blade.php: compareMovementEntries,
        //  renderMovementRow). The status wording is deliberately the office's
        //  view, not the registry's — see qsStatus().
        historyEntries() {
            const h = this.profile.data && this.profile.data.history;
            return (h && Array.isArray(h.entries)) ? h.entries : [];
        },
        historyMeta() {
            return (this.profile.data && this.profile.data.history && this.profile.data.history.meta) || {};
        },
        movementTs(entry) {
            const parse = (date, time) => {
                const d = (date || '').toString().trim();
                if (!d) return null;
                const t = (time || '').toString().trim() || '00:00';
                const ts = Date.parse(d + ' ' + t);
                return Number.isNaN(ts) ? null : ts;
            };
            const inTs = parse(entry.log_in_date || entry.logInDate, entry.log_in_time || entry.logInTime);
            if (inTs !== null) return inTs;
            const outTs = parse(entry.log_out_date || entry.logOutDate, entry.log_out_time || entry.logOutTime);
            if (outTs !== null) return outTs;
            const created = Date.parse(entry.created_at || entry.createdAt || '');
            return Number.isNaN(created) ? Number.POSITIVE_INFINITY : created;
        },
        sortedEntries() {
            return [...this.historyEntries()].sort((a, b) => this.movementTs(a) - this.movementTs(b));
        },
        isApproval(entry) {
            return ['recommendation', 'approval'].includes(String(entry.purpose || '').toLowerCase());
        },
        movementRows() {
            return this.sortedEntries().filter(e => !this.isApproval(e));
        },
        approvalRows() {
            return this.sortedEntries().filter(e => this.isApproval(e));
        },
        showHomeRow() {
            const meta = this.historyMeta();
            return !meta.is_commissioned && !this.historyEntries().some(e => e && e._range_home);
        },
        // Status from the OFFICE's side, not the registry's. Quick Search reads
        // the log as the registry does: an office's entry says "Log-out" because
        // the file was logged out of the registry into that office. Here receiving
        // a file logs it IN to the office, and sending it on logs it OUT of the
        // office — so registry Log-in / Log-out are flipped on this page.
        qsStatus(entry) {
            const base = this.qsBaseStatus(entry);
            // A file is in one place at a time: only the latest movement can still
            // be "logged in" or "in transit". Anything followed by a later movement
            // has been logged out (or, for a hand-over, overtaken).
            if (base.key === 'in' || base.key === 'transit') {
                const rows = this.movementRows();
                if (rows.length && rows[rows.length - 1] !== entry) {
                    return base.key === 'in'
                        ? { label: 'Logged out', style: 'background:#ffedd5;color:#9a3412;border:1px solid #fed7aa;', key: 'out' }
                        : { label: 'Not received', style: 'background:#f3f4f6;color:#4b5563;border:1px solid #d1d5db;', key: 'other' };
                }
            }
            return base;
        },
        qsBaseStatus(entry) {
            const green = 'background:#d1fae5;color:#166534;border:1px solid #a7f3d0;';
            const orange = 'background:#ffedd5;color:#9a3412;border:1px solid #fed7aa;';
            const amber = 'background:#fef9c3;color:#78350f;border:1px solid #fde68a;';
            const red = 'background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;';
            const grey = 'background:#f3f4f6;color:#4b5563;border:1px solid #d1d5db;';
            const indigo = 'background:#e0e7ff;color:#3730a3;border:1px solid #c7d2fe;';
            const loggedIn = { label: 'Logged in', style: green, key: 'in' };
            const loggedOut = { label: 'Logged out', style: orange, key: 'out' };
            const override = (entry.status_label || entry.statusLabel || entry.new_status || entry.newStatus || '').toString().trim();
            const raw = (entry.status || '').toString().trim().toLowerCase();
            if (override) {
                switch (override.toLowerCase().replace(/_/g, ' ')) {
                    case 'log-out': case 'log out': return loggedIn;    // out of the registry = into this office
                    case 'log-in': case 'log in': return loggedOut;     // back into the registry = out of this office
                    case 'pending acceptance': case 'in-transit': case 'in transit': return { label: 'In transit', style: amber, key: 'transit' };
                    case 'rejected': return { label: 'Rejected', style: red, key: 'other' };
                    case 'cancelled': case 'canceled': return { label: 'Cancelled', style: grey, key: 'other' };
                    default: return { label: override, style: indigo, key: 'other' };
                }
            }
            switch (raw) {
                case 'pending_acceptance': return { label: 'In transit', style: amber, key: 'transit' };
                case 'active': case 'logged_out': case 'log_out': return loggedIn;   // logged_out = back into the registry
                case 'completed': return loggedOut;
                case 'rejected': return { label: 'Rejected', style: red, key: 'other' };
                default: return { label: nice(String(entry.status || 'Completed').replace(/_/g, ' ')), style: indigo, key: 'other' };
            }
        },
        ampm(time) {
            if (!time) return '';
            const parts = time.toString().trim().split(':');
            if (parts.length < 2) return time;
            let h = parseInt(parts[0], 10);
            if (isNaN(h)) return time;
            const period = h >= 12 ? 'PM' : 'AM';
            h = h % 12 || 12;
            return h + ':' + parts[1].padStart(2, '0') + ' ' + period;
        },
        movementDate(date, time) {
            const d = (date || '').toString().trim();
            if (!d) return '—';
            return time ? d + ' ' + this.ampm(time) : d;
        },
        // One row per event, never rewritten: receiving a file adds a "Logged in"
        // row; sending it on adds a separate "Logged out" row (and leaves the
        // "Logged in" row as it was); the next office's receipt adds its own
        // "Logged in". The tracker keeps one entry per office stay — shared with
        // Log a File and Quick Search, so its format is not changed — and each
        // stay is split into its in and out events here.
        historyEvents() {
            const rows = this.movementRows();
            const parse = (date, time) => {
                const d = (date || '').toString().trim();
                if (!d) return null;
                const ts = Date.parse(d + ' ' + ((time || '').toString().trim() || '00:00'));
                return Number.isNaN(ts) ? null : ts;
            };
            const stamp = (ts) => {
                if (ts === null || ts === undefined || !isFinite(ts)) return '';
                const d = new Date(ts);
                const pad = (n) => String(n).padStart(2, '0');
                return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + this.ampm(pad(d.getHours()) + ':' + pad(d.getMinutes()));
            };
            const created = (e) => { const t = Date.parse(e.timestamp || e.created_at || ''); return Number.isNaN(t) ? null : t; };
            const GREEN = { style: 'background:#d1fae5;color:#166534;border:1px solid #a7f3d0;', dot: '#10b981', border: '#a7f3d0' };
            const ORANGE = { style: 'background:#ffedd5;color:#9a3412;border:1px solid #fed7aa;', dot: '#f97316', border: '#fed7aa' };
            const AMBER = { style: 'background:#fef9c3;color:#78350f;border:1px solid #fde68a;', dot: '#eab308', border: '#fde68a' };
            const GREY = { style: 'background:#f3f4f6;color:#4b5563;border:1px solid #d1d5db;', dot: '#9ca3af', border: '#e5e7eb' };
            const INDIGO = { style: 'background:#e0e7ff;color:#3730a3;border:1px solid #c7d2fe;', dot: '#6366f1', border: '#e5e7eb' };
            // The entry's own purpose. A receipt logged on this page has none of its
            // own (the tracker's purpose is set later, when the file is sent on), so
            // it does not borrow one; registry entries fall back to the tracker's.
            const purposeOf = (e) => {
                const p = e.purpose && String(e.purpose).toLowerCase() !== 'received' ? e.purpose : '';
                if (p) return p;
                return e.acceptance_source === 'secretariat_receive' ? '' : (this.historyMeta().request_purpose_name || '');
            };

            const events = [];
            rows.forEach((e, i) => {
                const office = e.office_name || e.office || e.receiving_office_name || 'Unknown';
                const base = this.qsBaseStatus(e);
                const latest = i === rows.length - 1;
                const next = rows[i + 1] || null;
                const inTs = parse(e.log_in_date || e.logInDate, e.log_in_time || e.logInTime);
                const outTs = parse(e.log_out_date || e.logOutDate, e.log_out_time || e.logOutTime);
                const common = {
                    ref: e._ref || null,
                    entry: e,
                    office,
                    officer: this.qsOfficer(e) !== '-' ? this.qsOfficer(e) : '',
                    purpose: purposeOf(e),
                    delay: e.delay_reason || '',
                    logId: e.log_id || '',
                    notes: e.notes || '',
                };

                if (base.key === 'other') {
                    const ts = inTs ?? outTs ?? created(e);
                    events.push({ ...common, ...INDIGO, ...{ style: base.style }, label: base.label, timeLabel: 'Date', time: stamp(ts), ts, primary: true });
                    return;
                }
                if (base.key === 'transit') {
                    const ts = created(e) ?? outTs;
                    const t = this.profile.data && this.profile.data.tracker;
                    if (latest && t && t.legacy_held_at && t.legacy_held_at === (e.receiving_office_code || e.office_code)) {
                        events.push({ ...common, ...GREEN, label: 'Held (legacy log)', timeLabel: 'Sent', time: stamp(ts), ts, primary: true,
                            notes: 'Logged before File Movement and never received; counted as held at this office.' + (common.notes ? ' ' + common.notes : '') });
                        return;
                    }
                    events.push(latest
                        ? { ...common, ...AMBER, label: 'In transit', timeLabel: 'Sent', time: stamp(ts), ts, primary: true, notes: 'Awaiting receipt at this office.' + (common.notes ? ' ' + common.notes : '') }
                        : { ...common, ...GREY, label: 'Not received', timeLabel: 'Sent', time: stamp(ts), ts, primary: true });
                    return;
                }

                // Received here.
                const loginTs = inTs ?? created(e);
                events.push({ ...common, ...GREEN, label: 'Logged in', timeLabel: 'Logged in', time: stamp(loginTs), ts: loginTs, primary: true,
                    by: nice(e.accepted_by_name || '') || '' });

                // Left here, if it has: stored as completed, or followed by a later
                // movement. A log-out stamped before the log-in is Log a File's
                // pre-stamp, not a departure — use when the next movement began.
                const left = base.key === 'out' || !latest;
                if (left) {
                    let leftTs = (outTs !== null && (loginTs === null || outTs >= loginTs)) ? outTs : null;
                    if (leftTs === null && next) leftTs = created(next) ?? this.movementTs(next);
                    // Sorts no later than the next movement: its saved-at time carries
                    // seconds, its log-in only minutes, so the out-row could land after it.
                    let sortTs = leftTs ?? loginTs;
                    if (next && sortTs !== null && isFinite(this.movementTs(next))) sortTs = Math.min(sortTs, this.movementTs(next));
                    events.push({ ...common, ...ORANGE, label: 'Logged out', timeLabel: 'Logged out', time: stamp(leftTs), ts: sortTs,
                        to: next ? (next.office_name || next.office || next.receiving_office_name || '') : '',
                        purpose: next ? purposeOf(next) : common.purpose,
                        officer: '', notes: e.completion_notes || '' });
                }
            });

            // Chronological; a stay's in-row always precedes its out-row (stable sort).
            return events
                .map((ev, idx) => ({ ...ev, _i: idx }))
                .sort((a, b) => ((a.ts ?? Infinity) - (b.ts ?? Infinity)) || (a._i - b._i));
        },

        // Log In = when the file was received at this office.
        qsIn(entry) {
            const key = this.qsStatus(entry).key;
            if (key === 'transit') return 'Awaiting receipt';
            const date = entry.log_in_date || entry.logInDate;
            return date ? this.movementDate(date, entry.log_in_time || entry.logInTime) : '—';
        },
        // Log Out = when the file left this office. A file still held here has
        // not left, even if Log a File pre-stamped a log-out date at creation.
        qsOut(entry) {
            const key = this.qsStatus(entry).key;
            if (key === 'in') return 'Still here';
            if (key === 'transit') return '—';
            const date = entry.log_out_date || entry.logOutDate;
            return date ? this.movementDate(date, entry.log_out_time || entry.logOutTime) : '—';
        },
        // Colour for the Log In / Log Out rows: green for in, orange for out,
        // muted when there is no time to show.
        qsCellStyle(value, kind) {
            if (!value || value === '—' || value === '-') return 'color:#9ca3af;';
            if (value === 'Still here') return 'background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;';
            if (value === 'Awaiting receipt') return 'background:#fef9c3;color:#78350f;border:1px solid #fde68a;';
            return kind === 'in'
                ? 'background:#d1fae5;color:#166534;border:1px solid #a7f3d0;'
                : 'background:#ffedd5;color:#9a3412;border:1px solid #fed7aa;';
        },
        qsOfficer(entry) {
            return nice(entry.receiving_officer_name || entry.receivingOfficerName || entry.accepted_by_name || '-');
        },
        qsTimeline() {
            return this.timelineBadge(this.historyMeta());
        },
        // Green/Amber/Red timeline badge from {timeline_status, days_until_deadline}:
        // the profile's history meta, or a register row (the tab tables).
        timelineBadge(meta) {
            meta = meta || {};
            const styles = {
                green: 'background:#d1fae5;color:#166534;border:1px solid #a7f3d0;',
                amber: 'background:#fef9c3;color:#78350f;border:1px solid #fde68a;',
                red: 'background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;',
                pending: 'background:#e2e8f0;color:#475569;border:1px solid #cbd5e1;',
            };
            if (!meta.timeline_status || !styles[meta.timeline_status]) return null;
            if (meta.timeline_status === 'pending') return { label: 'Pending', style: styles.pending };
            const days = meta.days_until_deadline;
            let label;
            if (days === null || days === undefined) label = { green: 'On Track', amber: 'Due Soon', red: 'Overdue' }[meta.timeline_status];
            else if (days > 0) label = days + ' day' + (days === 1 ? '' : 's') + ' left';
            else if (days === 0) label = 'Due today';
            else label = Math.abs(days) + ' day' + (Math.abs(days) === 1 ? '' : 's') + ' overdue';
            return { label, style: styles[meta.timeline_status] };
        },
        // A row's Expected Return Date (Y-m-d) as DD/MM/YYYY.
        dueDate(value) {
            const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
            return m ? m[3] + '/' + m[2] + '/' + m[1] : '';
        },
        profileRegistry() {
            const f = (this.profile.data && this.profile.data.file) || {};
            const regs = { 1: 'Registry 1', 2: 'Registry 2', 3: 'Registry 3' };
            const name = regs[f.registry] || nice(f.registry) || 'Registry / Archive';
            return name + (f.shelf_location ? ' — Shelf/Rack ' + f.shelf_location : '');
        },
        qsExpectedReturn() {
            const value = this.historyMeta().deadline;
            if (!value) return '—';
            const d = new Date(value);
            if (Number.isNaN(d.getTime())) return String(value).slice(0, 10);
            return String(d.getDate()).padStart(2, '0') + '/' + String(d.getMonth() + 1).padStart(2, '0') + '/' + d.getFullYear();
        },

        // ── Receive ───────────────────────────────────────────────────────
        async receiveProfile(unit = null) {
            const d = this.profile.data;
            if (!d) return;
            const nonFile = !!d.file.non_file;
            const viaScan = this.scan.matches.length > 0;
            const rel = nonFile ? { related: [], shown: [] } : await this.askRelatedReceive(d.file.file_number);
            if (!rel) return;
            await this.receive({
                entry_type: nonFile ? 'non_file' : (d.file.indexed ? 'file' : 'unindexed'),
                tracker_id: d.tracker ? d.tracker.id : null,
                file_number: d.file.file_number,
                file_title: d.file.file_title,
                received_via: viaScan ? 'scan' : 'manual',
                ...this.receiveUnitFields(unit),
                ...this.takeExternalFrom(),
                ...(rel.related.length ? { related: rel.related } : {}),
            }, null, { purpose: this.historyMeta().request_purpose_name, label: d.file.file_number || d.file.file_title, shownRelated: rel.shown });
        },

        async receivePending(row, unit = null) {
            const nonFile = row.file_type === 'NON_FILE';
            const rel = nonFile ? { related: [], shown: [] } : await this.askRelatedReceive(row.file_number);
            if (!rel) return;
            await this.receive({
                entry_type: nonFile ? 'non_file' : 'file',
                tracker_id: row.id,
                file_number: row.file_number,
                file_title: row.file_title,
                received_via: 'manual',
                ...this.receiveUnitFields(unit),
                ...this.takeExternalFrom(),
                ...(rel.related.length ? { related: rel.related } : {}),
            }, null, { purpose: row.purpose, officer: row.to_officer, label: row.file_number || row.file_title, shownRelated: rel.shown });
        },

        // Receive button / profile / scan (user, 2026-11-21): a file sent alone may still arrive with its related
        // files, so before receiving, any related file not held here is offered to log in with it (as on Log a file
        // manually). Ones already on their way here start ticked. Resolves to { related, shown }, or null when
        // cancelled; no related files (or a failed lookup) means receive the file alone.
        // 2026-11-26 (user: "not seeing where to enter the related file" on the table's Receive): the pop-up now
        // opens for every file, with Add related file (as on Log a file manually), even when none is recorded.
        // `ticked` carries the ticks across an Add related file round trip.
        async askRelatedReceive(fileNumber, ticked = null) {
            const none = { related: [], shown: [] };
            if (!fileNumber || !window.Swal) return none;
            let files = [];
            try {
                const data = await this.request(this.urls.related + '?' + new URLSearchParams({ office: this.office, file_number: fileNumber }));
                files = (data.files || []).filter(f => !f.held_here);
            } catch (e) {
                return none;
            }
            const key = (n) => String(n || '').toUpperCase();
            const isTicked = (f) => (ticked ? ticked.includes(key(f.file_number)) : !!f.coming_here);

            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const rows = files.map((f, i) => '<label style="display:flex;gap:8px;align-items:flex-start;text-align:left;padding:6px 0;border-bottom:1px solid #f1f5f9;cursor:pointer;">'
                + '<input type="checkbox" class="rel-pick" data-i="' + i + '"' + (isTicked(f) ? ' checked' : '') + ' style="margin-top:3px;">'
                + '<span><strong>' + esc(f.file_number) + '</strong>' + (f.file_title ? ' — ' + esc(String(f.file_title).toUpperCase()) : '')
                + '<br><small style="color:' + (f.coming_here ? '#15803d' : '#64748b') + ';">'
                + esc(f.tracker_id ? 'Now: ' + f.note : 'No tracker yet: one is created here.') + '</small></span></label>').join('');
            const intro = files.length
                ? esc(fileNumber) + ' has ' + files.length + ' related file' + (files.length > 1 ? 's' : '')
                    + ' not at your office. Tick any that came in with it: they are received here in the same movement.'
                : 'No related files recorded for ' + esc(fileNumber) + '. If a related file came in with it, use Add related file.';
            const picked = () => Array.from(Swal.getPopup().querySelectorAll('.rel-pick:checked')).map(el => files[+el.dataset.i].file_number);
            let keep = [];
            const ask = await Swal.fire({
                title: 'Related files',
                html: '<p style="font-size:14px;margin-bottom:8px;text-align:left;">' + intro + '</p>'
                    + (files.length ? '<div style="max-height:320px;overflow-y:auto;">' + rows + '</div>' : ''),
                showCancelButton: true, showDenyButton: true,
                confirmButtonText: files.length ? 'Receive' : 'Receive this file only', denyButtonText: '+ Add related file', cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a', denyButtonColor: '#4f46e5', reverseButtons: true,
                preConfirm: picked,
                preDeny: () => { keep = picked().map(key); return true; },
            });
            if (ask.isDenied) {
                const added = await this.pickRelatedFile(fileNumber);
                if (added) keep.push(key(added));
                return this.askRelatedReceive(fileNumber, keep);
            }
            if (!ask.isConfirmed) return null;

            return { related: ask.value || [], shown: files.map(f => key(f.file_number)) };
        },

        // Add related file from the Receive pop-up: the global selector (Manual Entry only), then saved as on the
        // Send form. Resolves to the number added, or null when the selector was closed / the save failed.
        pickRelatedFile(main) {
            if (!window.GlobalFileNoModal) {
                this.notify('error', 'The file number selector failed to load. Refresh the page.');
                return Promise.resolve(null);
            }
            return new Promise((resolve) => {
                let done = false;
                GlobalFileNoModal.open({
                    manualOnly: true,
                    callback: async (data) => {
                        done = true;
                        const no = String(data.fileNumber || '').trim();
                        const saved = no ? await this.postRelatedFile(main, no, String(data.file_title || '').trim()) : null;
                        resolve(saved ? no : null);
                    },
                });
                // Closed without applying a number: back to the pop-up.
                $(document).one('fileno-modal:closed', () => { if (!done) resolve(null); });
            });
        },

        // Saves a related file (file_movement_related_files); a file that is not indexed is asked for its title.
        // Resolves to the server's answer, or null when cancelled / refused (the error is shown).
        async postRelatedFile(main, no, title) {
            const post = (t) => this.request(this.urls.relatedAdd, { method: 'POST',
                body: JSON.stringify({ office: this.office, file_number: main, related_file_number: no, file_title: t || null }) });
            try {
                try {
                    return await post(title);
                } catch (e) {
                    if (!/enter its file title/i.test(e.message || '')) throw e;
                    const ask = await Swal.fire({
                        title: 'File not indexed', input: 'text', inputValue: title || '',
                        html: '<p style="font-size:14px;"><strong>' + String(no).replace(/[&<>"']/g, '') + '</strong> has not been indexed. Enter its file title.</p>',
                        inputAttributes: { maxlength: 255 }, showCancelButton: true, confirmButtonText: 'Add related file',
                        inputValidator: (v) => (String(v || '').trim() ? undefined : 'Enter the file title.'),
                    });
                    if (!ask.isConfirmed) return null;
                    return await post(String(ask.value).trim());
                }
            } catch (e) {
                this.notify('error', e.message);
                return null;
            }
        },

        // Files logged before the request purpose / receiving officer existed have
        // neither, and the server asks for them (`needs`). A small card collects
        // them and the receipt is sent again. Resolves to the extra fields, or null
        // when cancelled. With `forBatch`, offers to reuse the answer for the rest.
        async askReceiptDetails(needs, hint = {}, forBatch = false) {
            if (!window.Swal) return null;
            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const lower = (v) => String(v || '').trim().toLowerCase();
            const wantPurpose = needs.includes('purpose');
            const wantOfficer = needs.includes('officer');
            const hintPurpose = lower(hint.purpose) === 'received' ? '' : String(hint.purpose || '').trim();
            const hintOfficer = String(hint.officer || '').trim();
            const pickedPurpose = this.requestPurposes.find(p => hintPurpose && lower(p.name) === lower(hintPurpose));
            // Receiving: the logged-in user is the receiving officer by default.
            const pickedOfficer = this.officers.find(o => String(o.id) === String(this.userId))
                || this.officers.find(o => hintOfficer && lower(o.name) === lower(hintOfficer));
            const field = 'width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px 10px;font-size:14px;margin-top:4px;';
            const label = 'display:block;font-size:12px;font-weight:600;color:#4b5563;margin-top:12px;';
            let html = '<div style="text-align:left">';
            if (hint.label) html += '<p style="font-size:13px;color:#6b7280">' + esc(hint.label) + '</p>';
            if (wantPurpose) {
                html += '<label style="' + label + '">Request purpose *</label><select id="rd-purpose" style="' + field + '"><option value="">— Select purpose —</option>'
                    + this.requestPurposes.map(p => '<option value="' + esc(p.id) + '"' + (pickedPurpose && pickedPurpose.id === p.id ? ' selected' : '') + '>' + esc(nice(p.name)) + '</option>').join('')
                    + '<option value="other"' + (hintPurpose && !pickedPurpose ? ' selected' : '') + '>Other</option></select>'
                    + '<input id="rd-purpose-other" placeholder="Specify the purpose" style="' + field + 'display:none" value="' + esc(pickedPurpose ? '' : hintPurpose) + '">';
            }
            if (wantOfficer) {
                html += '<label style="' + label + '">Receiving officer *</label><select id="rd-officer" style="' + field + '"><option value="">— Select officer —</option>'
                    + this.officers.map(o => '<option value="' + esc(o.id) + '"' + (pickedOfficer && pickedOfficer.id === o.id ? ' selected' : '') + '>' + esc(nice(o.name) + (o.username ? ' (' + o.username + ')' : '')) + '</option>').join('')
                    + '<option value="other"' + (hintOfficer && !pickedOfficer ? ' selected' : '') + '>Other (not listed)…</option></select>'
                    + '<input id="rd-officer-other" placeholder="Officer\'s name" style="' + field + 'display:none" value="' + esc(pickedOfficer ? '' : hintOfficer) + '">';
            }
            if (forBatch) {
                html += '<label style="display:flex;gap:8px;align-items:center;font-size:13px;color:#374151;margin-top:14px"><input type="checkbox" id="rd-rest" checked> Use for the other files in this batch that need it</label>';
            }
            html += '</div>';

            const ask = await Swal.fire({
                title: 'Details needed to receive',
                html,
                showCancelButton: true,
                confirmButtonText: 'Continue',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6b7280',
                reverseButtons: true,
                focusConfirm: false,
                didOpen: (el) => {
                    [['rd-purpose', 'rd-purpose-other'], ['rd-officer', 'rd-officer-other']].forEach(([sel, other]) => {
                        const s = el.querySelector('#' + sel);
                        const o = el.querySelector('#' + other);
                        if (!s || !o) return;
                        const sync = () => { o.style.display = s.value === 'other' ? '' : 'none'; };
                        s.addEventListener('change', sync);
                        sync();
                    });
                },
                preConfirm: () => {
                    const el = Swal.getPopup();
                    const val = (id) => { const n = el.querySelector('#' + id); return n ? String(n.value || '').trim() : ''; };
                    const out = {};
                    if (wantPurpose) {
                        const v = val('rd-purpose');
                        if (!v || (v === 'other' && !val('rd-purpose-other'))) { Swal.showValidationMessage('Choose a request purpose, or choose Other and specify it.'); return false; }
                        if (v === 'other') out.request_purpose_other = val('rd-purpose-other'); else out.request_purpose_id = Number(v);
                    }
                    if (wantOfficer) {
                        const v = val('rd-officer');
                        if (!v || (v === 'other' && !val('rd-officer-other'))) { Swal.showValidationMessage('Choose a receiving officer, or choose Other and specify the name.'); return false; }
                        if (v === 'other') out.receiving_officer_other = val('rd-officer-other'); else out.receiving_officer_id = Number(v);
                    }
                    const rest = el.querySelector('#rd-rest');
                    return { fields: out, forRest: !!(rest && rest.checked) };
                },
            });
            return ask.isConfirmed ? ask.value : null;
        },

        async receive(payload, onDone, hint = {}) {
            this.busy = true;
            try {
                let data;
                try {
                    data = await this.request(this.urls.receive, {
                        method: 'POST',
                        body: JSON.stringify({ office: this.office, ...payload }),
                    });
                } catch (e) {
                    const needs = e.data && e.data.needs;
                    if (!needs || !needs.length) throw e;
                    this.busy = false;
                    const extra = await this.askReceiptDetails(needs, hint);
                    if (!extra) return;
                    this.busy = true;
                    data = await this.request(this.urls.receive, {
                        method: 'POST',
                        body: JSON.stringify({ office: this.office, ...payload, ...extra.fields }),
                    });
                }
                this.notify(data.action === 'already_here' ? 'info' : 'success', data.message);
                if (onDone) onDone(data);
                // Files already offered in the Related files pop-up are not asked about twice.
                const shown = hint.shownRelated || [];
                const waiting = (data.group_waiting || []).filter(w => !shown.includes(String(w.file_number || '').toUpperCase()));
                if (waiting.length) await this.receiveGroup(waiting);
                await this.loadLists();
                if (this.profile.open) {
                    if (!this.profile.data || !this.profile.data.tracker) {
                        await this.loadProfile({ tracker_id: data.tracker.id, file_number: data.tracker.file_number || '' });
                    } else {
                        await this.reloadProfile();
                    }
                }
                this.focusScan();
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
            }
        },

        // ── Manual ────────────────────────────────────────────────────────
        openManual() {
            this.manual = { ...blankManual(), open: true };
            if (this.mode === 'in') this.selfAsOfficer(this.manual);
        },

        // On Receive the person logged in is the one receiving the file. Someone
        // outside the officer list (non-MLPP staff) goes in by name.
        selfAsOfficer(state) {
            const me = this.officers.find(o => String(o.id) === String(this.userId));
            if (me) {
                state.receiving_officer_id = me.id;
                state.officerFilter = nice(me.name);
            } else {
                state.receiving_officer_id = 'other';
                state.officer_other = this.userName;
                state.officerFilter = this.userName;
            }
        },

        // Indexed files: a searchable dropdown of file_indexings (no selector modal).
        openIndexed() {
            this.manual.indexOpen = true;
            if (!this.indexed.loaded) this.searchIndexed(true);
        },
        searchIndexed(now) {
            this.manual.indexOpen = true;
            clearTimeout(this._indexTimer);
            const run = async () => {
                const q = (this.manual.indexQ || '').trim();
                const seq = ++this._indexSeq;
                this.indexed.loading = true;
                try {
                    const res = await fetch(this.urls.indexed + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                    const data = await res.json();
                    if (seq !== this._indexSeq) return;   // a newer search is under way
                    this.indexed.items = data.success ? data.files : [];
                    this.indexed.loaded = true;
                } catch (e) {
                    if (seq === this._indexSeq) this.indexed.items = [];
                } finally {
                    if (seq === this._indexSeq) this.indexed.loading = false;
                }
            };
            if (now) run(); else this._indexTimer = setTimeout(run, 250);
        },
        pickIndexed(f) {
            this.manual.file_number = f.file_number;
            this.manual.file_title = f.file_title || '';
            this.manual.indexQ = f.file_number;
            this.manual.indexOpen = false;
            this.loadManualUnit(f.file_number);
            this.loadManualRelated(f.file_number);
        },

        // Log a file manually: the file's related files. Receiving logs the ticked ones in here too;
        // sending sends them along (held here or untracked only).
        async loadManualRelated(fileNumber) {
            const m = this.manual;
            m.related = []; m.relatedPicked = [];
            if (!fileNumber) return;
            m.relatedLoading = true;
            try {
                const data = await this.request(this.urls.related + '?' + new URLSearchParams({ office: this.office, file_number: fileNumber }));
                if (this.manual.file_number === fileNumber) this.manual.related = data.files || [];
            } catch (e) {
                this.manual.related = [];
            } finally {
                this.manual.relatedLoading = false;
            }
        },
        manualRelatedOk(f) {
            return this.mode === 'out' ? f.can_move : !f.held_here;
        },
        manualRelatedNote(f) {
            if (this.mode === 'out') return f.note;
            return f.held_here ? 'Already held at your office.' : (f.tracker_id ? 'Now: ' + f.note + ' Ticked: logged in here with this file.' : 'No tracker yet: one is created here.');
        },
        toggleAllManualRelated(on) {
            this.manual.relatedPicked = on ? this.manual.related.filter(f => this.manualRelatedOk(f)).map(f => f.file_number) : [];
        },

        manualTypeChanged() {
            this.manual.file_number = '';
            this.manual.file_unit = '';
            this.manual.related_file_number = '';
            this.manual.related = [];
            this.manual.relatedPicked = [];
            this.manual.indexQ = '';
            this.manual.indexOpen = false;
            // An indexed file's title comes from its record, never typed.
            if (this.manual.entry_type === 'file') this.manual.file_title = '';
            if (this.manual.entry_type !== 'non_file') {
                this.manual.sender = '';
                this.manual.sender_type = '';
                this.manual.sender_mda = '';
                this.manual.sender_lga = '';
                this.manual.document_kind = '';
                this.manual.kind_other = '';
                this.manual.sender_person = '';
                this.manual.sender_name = '';
                this.manual.sender_rank = '';
                this.manual.sender_rank_other = '';
                this.manual.reference = '';
            }
        },

        pickFileNumber() {
            if (!window.GlobalFileNoModal) {
                this.notify('error', 'The file number selector failed to load. Refresh the page.');
                return;
            }
            // Not-indexed files only: the selector opens on Manual Entry alone.
            GlobalFileNoModal.open({
                manualOnly: true,
                callback: (data) => {
                    this.manual.file_number = data.fileNumber || '';
                    if (!this.manual.file_title && data.file_title) this.manual.file_title = data.file_title;
                    this.loadManualRelated(this.manual.file_number);
                },
            });
        },

        manualValid() {
            const m = this.manual;
            // A request purpose is optional; "Other" must still be typed.
            const purposeOk = m.request_purpose_id !== 'other' || m.purpose_other.trim() !== '';
            if (!chosen(m.receiving_officer_id, m.officer_other) || !purposeOk) return false;
            // Timeline (Days) is optional; when given, a whole number 0–365 (as on Log a File).
            if (this.manualTimelineDays() === false) return false;
            // Send: where it goes.
            if (this.mode === 'out' && (!m.send_to_office || m.send_to_office === this.office)) return false;
            if (this.mode === 'in' && !this.unitOk(m.unit_id, m.unit_other)) return false;
            // Where it came from is required: a department, then an office (or Other, typed).
            if (!this.senderIsExternal() && (!m.from_department || !chosen(m.from_office, m.from_other))) return false;
            if (m.entry_type === 'non_file') {
                if (!m.document_kind) return false;
                if (m.document_kind === 'other' && !m.kind_other.trim()) return false;
                // A chosen sender needs a name; a rank is optional but Other must be typed.
                if (m.sender_type && !this.senderNameValue()) return false;
                if (m.sender_rank === 'other' && !m.sender_rank_other.trim()) return false;
                if (m.sender_type === 'Other' && !m.sender.trim()) return false;
                if (m.sender_type === 'External' && (m.sender_mda === 'lga' ? !m.sender_lga : !chosen(m.sender_mda, m.sender))) return false;
                if (m.sender_type === 'Internal' && !chosen(m.sender_dept, m.sender)) return false;
                return m.file_title.trim() !== '';
            }
            return m.file_number.trim() !== '';
        },

        // Timeline (Days): null when blank, false when not a whole number 0–365.
        manualTimelineDays() {
            const raw = String(this.manual.timeline_days ?? '').trim();
            if (raw === '') return null;
            const n = Number(raw);
            return /^\d+$/.test(raw) && n <= 365 ? n : false;
        },
        // Expected Return Date and the Green/Amber preview it would give, as Log a
        // File shows them (due by the end of the day; 1 day or less left = Due Soon).
        manualTimelinePreview() {
            const days = this.manualTimelineDays();
            if (days === null || days === false) return null;
            const due = new Date();
            due.setDate(due.getDate() + days);
            due.setHours(23, 59, 59, 0);
            const amber = (due.getTime() - Date.now()) / 86400000 <= 1;
            return {
                date: String(due.getDate()).padStart(2, '0') + '/' + String(due.getMonth() + 1).padStart(2, '0') + '/' + due.getFullYear(),
                days: days === 0 ? 'Due today' : days + ' day' + (days === 1 ? '' : 's') + ' from today',
                label: amber ? 'Due Soon' : 'On Track',
                style: amber ? 'background:#fef9c3;color:#78350f;border:1px solid #fde68a;' : 'background:#d1fae5;color:#166534;border:1px solid #a7f3d0;',
            };
        },

        async receiveManual() {
            const m = this.manual;
            await this.receive({
                entry_type: m.entry_type,
                file_number: m.entry_type === 'non_file' ? null : m.file_number,
                related_file_number: m.entry_type === 'non_file' ? (m.related_file_number || null) : null,
                receiving_officer_id: listed(m.receiving_officer_id),
                receiving_officer_other: typed(m.receiving_officer_id, m.officer_other),
                request_purpose_id: listed(m.request_purpose_id),
                request_purpose_other: typed(m.request_purpose_id, m.purpose_other),
                timeline_days: typeof this.manualTimelineDays() === 'number' ? this.manualTimelineDays() : null,
                from_office_other: this.senderIsExternal() ? null : typed(m.from_office, m.from_other),
                file_title: m.file_title,
                document_kind: m.entry_type === 'non_file' ? m.document_kind : null,
                // The mail_type column holds the text typed for an "Other" kind.
                mail_type: m.entry_type === 'non_file' && m.document_kind === 'other' ? m.kind_other.trim() : null,
                sender_name: m.entry_type === 'non_file' && m.sender_type ? this.senderNameValue() : null,
                sender_rank: m.entry_type === 'non_file' && m.sender_type ? (listed(m.sender_rank) || typed(m.sender_rank, m.sender_rank_other)) : null,
                sender_type: m.entry_type === 'non_file' ? (m.sender_type || null) : null,
                // External: the listed MDA, or the one typed under Other.
                // External: the listed MDA; Internal: the department; either may be typed under Other.
                sender: m.entry_type !== 'non_file' ? null
                    : (m.sender_type === 'External' ? (m.sender_mda === 'lga' ? (m.sender_lga ? m.sender_lga + ' Local Government' : null) : (listed(m.sender_mda) || typed(m.sender_mda, m.sender)))
                        : (m.sender_type === 'Internal' ? (listed(m.sender_dept) || typed(m.sender_dept, m.sender)) : m.sender)),
                sender_lga: m.entry_type === 'non_file' && m.sender_type === 'External' && m.sender_mda === 'lga' ? (m.sender_lga || null) : null,
                // Internal sender with a typed department: that department; otherwise Other is outside KLAES.
                send_to_office: this.mode === 'out' ? m.send_to_office : null,
                // Incoming: the unit it came from (optional).
                ...(this.mode === 'in' && !this.senderIsExternal() ? this.fromUnitFields(m.from_department, m.unit_id, m.unit_other) : {}),
                from_department: this.senderIsExternal() ? null : m.from_department === 'other'
                    ? (this.senderGivesDepartment() && m.sender_dept === 'other' && m.sender.trim() ? m.sender.trim() : 'Outside KLAES')
                    : (m.from_department || null),
                manual_form: true,
                reference: m.reference,
                from_office: this.senderIsExternal() ? null : listed(m.from_office),
                notes: m.notes,
                received_via: 'manual',
                related: m.entry_type === 'non_file' ? [] : m.relatedPicked.filter(n => m.related.some(f => f.file_number === n && this.manualRelatedOk(f))),
            }, (data) => {
                // In Send mode the file is logged at this office first, then the
                // send form opens so it can go straight on to the next office.
                // Send mode has already sent it on (one step); the profile just shows where it went.
                this.manual = blankManual();
                if (data.action === 'sent') this.sub = 'outgoing';
                this.profile.match = { file_number: data.tracker.file_number, file_title: data.tracker.file_title, tracker: { id: data.tracker.id } };
                this.profile.readOnly = false;
                this.loadProfile({ tracker_id: data.tracker.id, file_number: data.tracker.file_number || '' });
            });
        },

        // ── Send ──────────────────────────────────────────────────────────
        pickOfficer(o) {
            this.send.receiving_officer_id = o.id;
            this.send.officerFilter = nice(o.name);
            this.send.officerOpen = false;
        },

        // Officers in the destination office's department first, then everyone.
        // Once an officer is picked the box shows their name; list everyone again.
        officerGroups() {
            return this.groupOfficers(this.send, this.send.to_office);
        },
        // Manual log: the officer at my office who took the file; my department first.
        // Receive: the officer here. Send: the officer at the office it goes to, that office's people first.
        manualOfficerGroups() {
            return this.groupOfficers(this.manual, this.mode === 'out' ? (this.manual.send_to_office || this.office) : this.office);
        },
        pickManualOfficer(o) {
            // Send: pre-fill "Send to" with the office the officer's account maps to (editable).
            if (this.mode === 'out' && !this.manual.send_to_office && o.office_code && o.office_code !== this.office) {
                this.manual.send_to_office = o.office_code;
            }
            this.manual.receiving_officer_id = o.id;
            this.manual.officerFilter = nice(o.name);
            this.manual.officerOpen = false;
        },
        // Officers who can receive a file sent from here: everyone but the sender,
        // since a file cannot be sent to yourself.
        sendOfficers() {
            return this.officers.filter(o => String(o.id) !== String(this.userId));
        },
        groupOfficers(state, officeCode) {
            const f = state.receiving_officer_id ? '' : (state.officerFilter || '').trim().toLowerCase();
            const all = this.sendOfficers();
            const list = f ? all.filter(o => (String(o.name) + ' ' + String(o.username || '')).toLowerCase().includes(f)) : all;
            const to = this.offices.find(o => o.office_code === officeCode);
            const department = (state.in_unit && state.to_department) || (to && to.department) || '';
            const dept = String(department).toLowerCase().replace(/\s*department\s*$/, '').trim();
            const inDept = (o) => {
                const d = String(o.department || '').toLowerCase();
                return dept && d && (d === dept || d.includes(dept) || dept.includes(d));
            };
            const mine = dept && !(to && to.is_external) ? list.filter(inDept) : [];
            const rest = list.filter(o => !mine.includes(o));
            const groups = [];
            if (mine.length) groups.push({ label: nice(department) + ' department', items: mine });
            if (rest.length) groups.push({ label: mine.length ? 'All other officers' : 'Officers', items: rest });
            return groups;
        },

        startSendFromProfile(unit = null) {
            const d = this.profile.data;
            if (!d || !d.tracker) return;
            this.send = { ...blankSend(), row: { id: d.tracker.id, file_number: d.file.file_number, file_title: d.file.file_title }, ...(unit ? { in_unit: true, ...unit } : {}) };
            if (this.externalPick && !unit) this.send.to_office = this.externalPick;
            this.externalPick = null;
            this.loadRelated(d.file.file_number);
        },

        // Related files of the file being sent: held here or untracked ones can be ticked; the rest show where they are.
        async loadRelated(fileNumber) {
            if (!fileNumber) return;
            this.send.relatedLoading = true;
            try {
                const data = await this.request(this.urls.related + '?' + new URLSearchParams({ office: this.office, file_number: fileNumber }));
                if (this.send.row && this.send.row.file_number === fileNumber) this.send.related = data.files || [];
            } catch (e) {
                this.send.related = [];
            } finally {
                this.send.relatedLoading = false;
                this.$nextTick(() => window.lucide && window.lucide.createIcons());
            }
        },
        relatedMovable() {
            return this.send.related.filter(f => f.can_move);
        },

        // A related file going with it that was never recorded (user, 2026-11-20): picked with the global file
        // number selector, never typed; a file that is not indexed also needs its title. It is saved as related
        // (file_movement_related_files), the list reloads, and it is ticked when it can go along.
        addRelatedFile(where) {
            const main = where === 'send' ? (this.send.row && this.send.row.file_number) : this.manual.file_number;
            if (!main) return;
            if (!window.GlobalFileNoModal) {
                this.notify('error', 'The file number selector failed to load. Refresh the page.');
                return;
            }
            // Manual Entry only (user, 2026-11-20): the Smart Selector dropdown is hidden, so no indexed file can be
            // picked from the list as "related"; the number is entered in the selector's own format.
            GlobalFileNoModal.open({
                manualOnly: true,
                callback: (data) => {
                    const no = String(data.fileNumber || '').trim();
                    if (no) this.saveRelatedFile(where, main, no, String(data.file_title || '').trim());
                },
            });
        },
        async saveRelatedFile(where, main, no, title) {
            const post = (t) => this.request(this.urls.relatedAdd, { method: 'POST',
                body: JSON.stringify({ office: this.office, file_number: main, related_file_number: no, file_title: t || null }) });
            let data;
            this.busy = true;
            try {
                try {
                    data = await post(title);
                } catch (e) {
                    if (!/enter its file title/i.test(e.message || '')) throw e;
                    // Not indexed: ask for the title, then save.
                    this.busy = false;
                    const ask = await Swal.fire({
                        title: 'File not indexed', input: 'text', inputValue: title || '',
                        html: '<p style="font-size:14px;"><strong>' + String(no).replace(/[&<>"']/g, '') + '</strong> has not been indexed. Enter its file title.</p>',
                        inputAttributes: { maxlength: 255 }, showCancelButton: true, confirmButtonText: 'Add related file',
                        inputValidator: (v) => (String(v || '').trim() ? undefined : 'Enter the file title.'),
                    });
                    if (!ask.isConfirmed) return;
                    this.busy = true;
                    data = await post(String(ask.value).trim());
                }
                const state = where === 'send' ? this.send : this.manual;
                const current = where === 'send' ? (this.send.row && this.send.row.file_number) : this.manual.file_number;
                if (current !== main) return;
                state.related = data.files || [];
                const f = state.related.find(r => String(r.file_number).toUpperCase() === no.toUpperCase());
                const ok = f && (where === 'send' ? f.can_move : this.manualRelatedOk(f));
                if (ok && !state.relatedPicked.includes(f.file_number)) state.relatedPicked.push(f.file_number);
                this.notify('success', data.message + (f && !ok ? ' It cannot go along: ' + (where === 'send' ? f.note : this.manualRelatedNote(f)) : ''));
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
                this.$nextTick(() => window.lucide && window.lucide.createIcons());
            }
        },
        toggleAllRelated(on) {
            this.send.relatedPicked = on ? this.relatedMovable().map(f => f.file_number) : [];
        },

        // A file that came with related files in one movement: offer to receive the others still waiting here.
        async receiveGroup(waiting) {
            if (!waiting || !waiting.length) return;
            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const rows = waiting.map((w, i) => '<label style="display:flex;gap:8px;align-items:flex-start;text-align:left;padding:6px 0;border-bottom:1px solid #f1f5f9;">'
                + '<input type="checkbox" class="grp-pick" data-i="' + i + '" checked style="margin-top:3px;">'
                + '<span><strong>' + esc(w.file_number || '') + '</strong>' + (w.file_title ? ' — ' + esc(w.file_title) : '')
                + '<br><small style="color:#64748b;">' + esc(w.tracking_id || '') + '</small></span></label>').join('');
            const ask = await Swal.fire({
                title: 'Came in the same movement',
                html: '<p style="font-size:14px;margin-bottom:8px;">This file was sent together with ' + waiting.length + ' related file' + (waiting.length > 1 ? 's' : '')
                    + '. Receive ' + (waiting.length > 1 ? 'them' : 'it') + ' too? Untick any that did not arrive.</p>' + rows,
                showCancelButton: true, confirmButtonText: 'Receive ticked files', cancelButtonText: 'Not now',
                preConfirm: () => Array.from(Swal.getPopup().querySelectorAll('.grp-pick:checked')).map(el => waiting[+el.dataset.i]),
            });
            if (!ask.isConfirmed || !ask.value.length) return;
            let done = 0;
            for (const w of ask.value) {
                try {
                    await this.request(this.urls.receive, { method: 'POST', body: JSON.stringify({ office: this.office, entry_type: 'file', tracker_id: w.tracker_id, file_number: w.file_number }) });
                    done++;
                } catch (e) {
                    this.notify('error', (w.file_number || '') + ': ' + e.message);
                }
            }
            if (done) this.notify('success', done + ' related file' + (done > 1 ? 's' : '') + ' received.');
            await this.loadLists();
            await this.reloadProfile();
        },

        sendValid() {
            const s = this.send;
            // A request purpose is optional; "Other" must still be typed.
            const purposeOk = s.request_purpose_id !== 'other' || s.purpose_other.trim() !== '';
            return !!(s.row && purposeOk && this.officerOk(s) && (s.in_unit ? this.unitChosen(s) : s.to_office));
        },

        async forward() {
            if (!this.sendValid()) return;
            this.busy = true;
            try {
                const data = await this.request(this.urls.forward, {
                    method: 'POST',
                    body: JSON.stringify({
                        office: this.office,
                        tracker_id: this.send.row.id,
                        to_office: this.send.in_unit ? null : this.send.to_office,
                        request_purpose_id: listed(this.send.request_purpose_id),
                        request_purpose_other: typed(this.send.request_purpose_id, this.send.purpose_other),
                        receiving_officer_id: listed(this.send.receiving_officer_id),
                        receiving_officer_other: typed(this.send.receiving_officer_id, this.send.officer_other),
                        notes: this.send.notes,
                        ...this.unitFields(this.send),
                        related: this.send.relatedPicked,
                    }),
                });
                this.notify('success', data.message);
                this.send = blankSend();
                await this.loadLists();
                await this.reloadProfile();
                this.focusScan();
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
            }
        },

        // ── Batch mode ───────────────────────────────────────────────────
        async toggleBatch() {
            if (this.batch.running) return;
            const live = this.batch.items.filter(i => i.state !== 'done').length;
            if (this.batch.on && live) {
                const ask = await Swal.fire({
                    icon: 'warning',
                    title: 'Leave batch mode?',
                    text: live + ' file(s) not yet ' + (this.mode === 'in' ? 'received' : 'sent') + ' will be removed from the batch. Nothing is logged for them.',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, leave',
                    cancelButtonText: 'Stay in batch',
                    confirmButtonColor: '#4f46e5',
                    cancelButtonColor: '#6b7280',
                    reverseButtons: true,
                });
                if (!ask.isConfirmed) return;
            }
            this.batch = blankBatch(!this.batch.on);
            if (this.batch.on) {
                this.closeProfile();
                this.manual.open = false;
            }
            this.scan = blankScan();
            this.$nextTick(() => this.focusScan());
        },
        batchHas(trackerId, fileNumber) {
            const number = String(fileNumber || '').trim().toUpperCase();
            return this.batch.items.some(i => (trackerId && Number(i.tracker_id) === Number(trackerId))
                || (number && String(i.file_number || '').trim().toUpperCase() === number));
        },
        // A scanned match ({file_number, file_title, indexed, tracker:{id, office_code, office_name, status}})
        // or a register row ({id, file_number, file_title, file_type, from}).
        addToBatch(m, via) {
            if (!m || this.batch.running) return;
            const t = m.tracker || null;
            const trackerId = t ? t.id : (m.id || null);
            const label = m.file_number || nice(m.file_title) || 'This document';
            if (!trackerId && !m.file_number) {
                this.notify('error', 'This code does not name a file.');
                return;
            }
            if (this.batchHas(trackerId, m.file_number)) {
                this.notify('info', label + ' is already in the batch.');
                return;
            }
            const heldHere = via === 'held' || !!(t && t.office_code === this.office && String(t.status || '').toLowerCase() === 'active')
                || this.lists.held.some(r => String(r.id) === String(trackerId));   // includes legacy hand-overs
            if (this.mode === 'in' && heldHere) {
                this.notify('info', label + ' is already held at your office.');
                return;
            }
            if (this.mode === 'out' && !heldHere) {
                this.notify('error', label + ' is not held at your office — receive it first.');
                return;
            }
            this.batch.items.push({
                tracker_id: trackerId,
                file_number: m.file_number || null,
                file_title: m.file_title || null,
                non_file: m.file_type === 'NON_FILE',
                indexed: m.indexed !== false,
                where: (t && (t.office_name || t.office_code)) || m.from || '',
                purpose: m.purpose || '',
                to_officer: m.to_officer || '',
                to_unit: m.to_unit || (t && t.unit) || '',
                via,
                state: 'ready',
                message: '',
                ...blankBatchAll(),
            });
        },
        // Register rows that can be added: pending ones to receive, held ones to send.
        batchPickable() {
            const rows = this.mode === 'in' ? this.lists.pending : this.lists.held;
            return (rows || []).filter(r => !this.batchHas(r.id, r.file_number));
        },
        addPicked() {
            const row = this.batchPickable().find(r => String(r.id) === String(this.batch.pick));
            if (row) this.addToBatch(row, this.mode === 'in' ? 'pending' : 'held');
            this.batch.pick = '';
        },
        addAllPickable() {
            this.batchPickable().forEach(r => this.addToBatch(r, this.mode === 'in' ? 'pending' : 'held'));
        },
        removeFromBatch(item) {
            if (this.batch.running) return;
            this.batch.items = this.batch.items.filter(i => i !== item);
        },
        clearBatchDone() {
            this.batch.items = this.batch.items.filter(i => i.state !== 'done');
        },
        batchPending() {
            return this.batch.items.filter(i => i.state !== 'done');
        },
        batchCount(state) {
            return this.batch.items.filter(i => i.state === state).length;
        },
        applyToAll() {
            const a = this.batch.all;
            this.batchPending().forEach((i) => {
                i.to_office = a.to_office;
                i.receiving_officer_id = a.receiving_officer_id;
                i.officer_other = a.officer_other;
                i.request_purpose_id = a.request_purpose_id;
                i.purpose_other = a.purpose_other;
                if (i.state === 'error') { i.state = 'ready'; i.message = ''; }
            });
        },
        // A Department send needs an office and an officer on every file; an In-Unit
        // send needs neither (the unit comes from the card, the officer is automatic).
        batchItemValid(i, inUnit = false) {
            if (this.mode === 'in') return true;
            // A request purpose is optional; "Other" must still be typed.
            const purposeOk = i.request_purpose_id !== 'other' || String(i.purpose_other || '').trim() !== '';
            if (inUnit) return purposeOk && (i.receiving_officer_id !== 'other' || String(i.officer_other || '').trim() !== '');
            return !!(i.to_office && i.to_office !== this.office && chosen(i.receiving_officer_id, i.officer_other) && purposeOk);
        },
        batchReady(inUnit = false) {
            const todo = this.batchPending();
            return todo.length > 0 && !this.batch.running && todo.every(i => this.batchItemValid(i, inUnit));
        },
        // The button opens: files can still go In-Unit, which needs no office.
        batchCanStart() {
            return this.batchReady() || this.batchReady(true);
        },
        // Receive all / Send all ask Department or In-Unit first, like a row's buttons
        // (user, 2026-11-05). The choice covers every file in the batch. A receive batch
        // whose files were all sent to units skips the card: each keeps its own unit.
        startBatch() {
            if (!this.batchCanStart()) return;
            const todo = this.batchPending();
            const label = todo.length === 1 ? (todo[0].file_number || todo[0].file_title) : todo.length + ' files';
            if (this.mode === 'in' && todo.every(i => i.to_unit)) return this.runBatch(null);
            this.askMovement(this.mode, label, (unit) => {
                if (!unit && !this.batchReady()) {
                    this.notify('error', 'For Department, every file needs an office and a receiving officer. Use Apply to all if they are the same.');
                    return;
                }
                this.runBatch(unit);
            });
            this.movementAsk.many = todo.length > 1;
            this.movementAsk.batch = true;
        },
        // One file at a time, through the same endpoint a single scan uses; a
        // failure is shown on that file and the rest carry on. unit: the In-Unit
        // choice from the card, or null for Department.
        async runBatch(unit = null) {
            if (!this.batchReady(!!unit)) return;
            const sending = this.mode === 'out';
            this.batch.running = true;
            this.busy = true;
            let reuse = null; // purpose / officer chosen once "for the rest of this batch"
            for (const i of this.batchPending()) {
                i.state = 'working';
                i.message = '';
                try {
                    const body = sending
                        ? {
                            office: this.office,
                            tracker_id: i.tracker_id,
                            to_office: unit ? null : i.to_office,
                            request_purpose_id: listed(i.request_purpose_id),
                            request_purpose_other: typed(i.request_purpose_id, i.purpose_other),
                            receiving_officer_id: listed(i.receiving_officer_id),
                            receiving_officer_other: typed(i.receiving_officer_id, i.officer_other),
                            notes: this.batch.notes,
                            ...(unit ? this.unitFields({ in_unit: true, ...unit }) : {}),
                        }
                        : {
                            office: this.office,
                            entry_type: i.non_file ? 'non_file' : (i.indexed ? 'file' : 'unindexed'),
                            tracker_id: i.tracker_id,
                            file_number: i.file_number,
                            file_title: i.file_title,
                            notes: this.batch.notes,
                            received_via: i.via === 'scan' ? 'scan' : 'manual',
                            // A file already sent to a unit keeps it.
                            ...(i.to_unit ? {} : this.receiveUnitFields(unit)),
                        };
                    let data;
                    try {
                        data = await this.request(sending ? this.urls.forward : this.urls.receive, { method: 'POST', body: JSON.stringify(body) });
                    } catch (e) {
                        const needs = !sending && e.data && e.data.needs;
                        if (!needs || !needs.length) throw e;
                        let extra = reuse && needs.every(n => reuse.has.includes(n)) ? reuse : null;
                        if (!extra) {
                            const answer = await this.askReceiptDetails(needs, { purpose: i.purpose, officer: i.to_officer, label: i.file_number || i.file_title }, true);
                            if (!answer) throw new Error('Skipped — no request purpose / receiving officer given.');
                            extra = { fields: answer.fields, has: needs };
                            if (answer.forRest) reuse = extra;
                        }
                        data = await this.request(this.urls.receive, { method: 'POST', body: JSON.stringify({ ...body, ...extra.fields }) });
                    }
                    i.state = 'done';
                    i.message = data.message || '';
                } catch (e) {
                    i.state = 'error';
                    i.message = e.message;
                }
            }
            this.batch.running = false;
            this.busy = false;
            const done = this.batchCount('done');
            const failed = this.batchCount('error');
            this.notify(failed ? 'warning' : 'success',
                done + ' file(s) ' + (sending ? 'sent' : 'received') + (failed ? ', ' + failed + ' failed — see the batch list.' : '.'));
            await this.loadLists();
            this.focusScan();
        },

        // ── Edit one stored log ──────────────────────────────────────────
        // Admins edit any log; anyone else with the module's edit action only
        // logs at their own office (the server checks both again). The old
        // entry is kept in a hidden history on the server.
        canEditEvent(ev) {
            if (!this.canEditLogs || this.profile.readOnly || !ev || !ev.ref || !ev.entry) return false;
            if (this.canChooseOffice) return true;
            const code = ev.entry.receiving_office_code || ev.entry.office_code || '';
            return !!(this.myOffice && code === this.myOffice.code);
        },
        today() {
            const d = new Date();
            const pad = (n) => String(n).padStart(2, '0');
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        },
        openEdit(ev) {
            if (!this.canEditEvent(ev)) return;
            const e = ev.entry;
            const date = (v) => /^\d{4}-\d{2}-\d{2}$/.test(String(v || '').trim()) ? String(v).trim() : '';
            const time = (v) => {
                const m = String(v || '').trim().match(/^(\d{1,2}):(\d{2})/);
                return m ? m[1].padStart(2, '0') + ':' + m[2] : '';
            };
            const status = String(e.status || '').toLowerCase();
            // Pre-select the stored officer and purpose: a listed one by id (or by
            // name), otherwise "Other" with the stored text.
            const officerName = String(e.receiving_officer_name || '').trim();
            const listedOfficer = this.officers.find(o => e.receiving_officer_id && Number(o.id) === Number(e.receiving_officer_id))
                || (!e.receiving_officer_id && officerName ? this.officers.find(o => String(o.name || '').trim().toLowerCase() === officerName.toLowerCase()) : null);
            // The entry's own purpose; for a tracker's newest step it is often kept
            // only on the tracker row, as the register shows it.
            const ref = ev.ref || {};
            const ownPurpose = (e.purpose && String(e.purpose).toLowerCase() !== 'received') ? String(e.purpose).trim() : '';
            const purposeName = ownPurpose || String(ref.tracker_purpose || '').trim();
            const listedPurpose = (!ownPurpose && ref.tracker_purpose_id && this.requestPurposes.find(p => Number(p.id) === Number(ref.tracker_purpose_id)))
                || (purposeName ? this.requestPurposes.find(p => String(p.name || '').trim().toLowerCase() === purposeName.toLowerCase()) : null);
            const officeCode = e.receiving_office_code || e.office_code || '';
            const values = {
                office_code: this.offices.some(o => o.office_code === officeCode) ? officeCode : '',
                log_in_date: date(e.log_in_date || e.logInDate),
                log_in_time: time(e.log_in_time || e.logInTime),
                log_out_date: date(e.log_out_date || e.logOutDate),
                log_out_time: time(e.log_out_time || e.logOutTime),
                notes: e.notes || '',
                completion_notes: e.completion_notes || '',
                receiving_officer_id: listedOfficer ? String(listedOfficer.id) : (officerName ? 'other' : ''),
                officer_other: listedOfficer ? '' : officerName,
                request_purpose_id: listedPurpose ? String(listedPurpose.id) : (purposeName ? 'other' : ''),
                purpose_other: listedPurpose ? '' : purposeName,
            };
            this.edit = {
                ...blankEdit(),
                ...values,
                open: true,
                ref: ev.ref,
                office: ev.office,
                status,
                statusLabel: status === 'pending_acceptance' ? 'In transit' : (status === 'completed' ? 'Logged out' : 'Logged in'),
                initial: { ...values },
                isNewest: this.historyEntries().filter(x => x && x._ref && Number(x._ref.tracker_id) === Number(ref.tracker_id))
                    .every(x => x._ref.index <= ref.index),
            };
        },
        closeEdit() {
            if (this.busy) return;
            this.edit = blankEdit();
        },
        editChanges() {
            const ed = this.edit;
            const out = {};
            // Log-in date and time are shown but locked; they are never sent.
            ['office_code', 'log_out_date', 'log_out_time', 'notes', 'completion_notes'].forEach((k) => {
                if (String(ed[k] || '').trim() !== String(ed.initial[k] || '').trim()) out[k] = String(ed[k] || '').trim();
            });
            // The officer and purpose start as stored; only a changed one is sent.
            const same = (a, b) => String(ed[a] || '').trim() === String(ed.initial[a] || '').trim()
                && String(ed[b] || '').trim().toLowerCase() === String(ed.initial[b] || '').trim().toLowerCase();
            if (!same('receiving_officer_id', 'officer_other')) {
                if (ed.receiving_officer_id === 'other') {
                    if (String(ed.officer_other || '').trim()) out.receiving_officer_other = ed.officer_other.trim();
                } else if (ed.receiving_officer_id) {
                    out.receiving_officer_id = Number(ed.receiving_officer_id);
                }
            }
            if (!same('request_purpose_id', 'purpose_other')) {
                if (ed.request_purpose_id === 'other') {
                    if (String(ed.purpose_other || '').trim()) out.request_purpose_other = ed.purpose_other.trim();
                } else if (ed.request_purpose_id) {
                    out.request_purpose_id = Number(ed.request_purpose_id);
                }
            }
            return out;
        },
        editValid() {
            const ed = this.edit;
            if (!ed.open || !String(ed.reason || '').trim()) return false;
            if (!ed.office_code) return false;
            if (ed.receiving_officer_id === 'other' && !String(ed.officer_other || '').trim()) return false;
            if (ed.request_purpose_id === 'other' && !String(ed.purpose_other || '').trim()) return false;
            return Object.keys(this.editChanges()).length > 0;
        },
        async saveEdit() {
            if (!this.editValid()) return;
            const changes = this.editChanges();
            // A cleared date or time means "leave as stored"; only notes can be emptied.
            ['log_out_date', 'log_out_time'].forEach((k) => {
                if (k in changes && !changes[k]) delete changes[k];
            });
            this.busy = true;
            try {
                const data = await this.request(this.urls.editLog, {
                    method: 'POST',
                    body: JSON.stringify({
                        tracker_id: this.edit.ref.tracker_id,
                        index: this.edit.ref.index,
                        key: this.edit.ref.key,
                        reason: this.edit.reason.trim(),
                        ...changes,
                    }),
                });
                this.notify('success', data.message);
                this.busy = false;
                this.closeEdit();
                await this.loadLists();
                await this.reloadProfile();
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
            }
        },

        // ── Admin: delete one stored log ─────────────────────────────────
        async deleteLog(ev) {
            if (!this.canDeleteLogs || !ev.ref) return;
            const where = nice(ev.office) + (ev.time ? ' — ' + ev.time : '');
            const ask = await Swal.fire({
                icon: 'warning',
                title: 'Delete this log?',
                html: '<div style="text-align:left;font-size:14px">'
                    + '<p><strong>' + where.replace(/</g, '&lt;') + '</strong></p>'
                    + '<p style="margin-top:6px">This removes the whole step at this office (its Logged in and Logged out rows). '
                    + 'If it is the newest step, the step before it becomes the file\'s current location again.</p>'
                    + '<p style="margin-top:6px;color:#6b7280">A copy of the log is kept in the audit file.</p></div>',
                input: 'textarea',
                inputPlaceholder: 'Reason for deleting (required)',
                inputValidator: (v) => (!v || !v.trim()) ? 'Give a reason.' : undefined,
                showCancelButton: true,
                confirmButtonText: 'Delete log',
                confirmButtonColor: '#dc2626',
            });
            if (!ask.isConfirmed) return;
            this.busy = true;
            try {
                const data = await this.request(this.urls.deleteLog, {
                    method: 'POST',
                    body: JSON.stringify({ tracker_id: ev.ref.tracker_id, index: ev.ref.index, key: ev.ref.key, reason: ask.value.trim() }),
                });
                this.notify('success', data.message);
                await this.loadLists();
                await this.reloadProfile();
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
            }
        },

        // Admin: delete a whole tracker (every log), as on the main Log a File page.
        async deleteTracker(row) {
            if (!this.canDeleteLogs || !row || !row.id) return;
            const label = (row.file_number || row.related_file_number || '') + (row.file_title ? ' — ' + nice(row.file_title) : '');
            const ask = await Swal.fire({
                icon: 'warning',
                title: 'Delete entire tracker?',
                html: '<div style="text-align:left;font-size:14px">'
                    + '<p>This permanently deletes <strong>' + (label || 'this tracker').replace(/</g, '&lt;') + '</strong> and all of its log entries.</p>'
                    + '<p style="margin-top:6px">Earlier trackers for the same file are kept, so its history before this tracker still shows.</p>'
                    + '<p style="margin-top:6px;color:#6b7280">A full copy is kept in the audit file.</p></div>',
                input: 'textarea',
                inputPlaceholder: 'Reason for deleting (required)',
                inputValidator: (v) => (!v || !v.trim()) ? 'Give a reason.' : undefined,
                showCancelButton: true,
                confirmButtonText: 'Yes, delete tracker',
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                reverseButtons: true,
            });
            if (!ask.isConfirmed) return;
            this.busy = true;
            try {
                const data = await this.request(this.urls.deleteTracker, {
                    method: 'POST',
                    body: JSON.stringify({ tracker_id: row.id, reason: ask.value.trim() }),
                });
                this.notify('success', data.message);
                const shown = this.profile.data && this.profile.data.tracker;
                if (shown && Number(shown.id) === Number(row.id)) this.closeProfile();
                await this.loadLists();
            } catch (e) {
                this.notify('error', e.message);
            } finally {
                this.busy = false;
            }
        },

        // ── Tracking sheet ────────────────────────────────────────────────
        // The sheet is the main Log a File page's own (printFileTrackerDetails in
        // create_file_tracker_page/partials/js.blade.php), so both pages print the
        // same document. As on the MLS commissioning screen, that page is loaded in
        // a hidden same-origin frame where its script can initialise, and the
        // tracker comes from its search endpoint, decorated the way its sheet expects.
        sheetFrame() {
            if (!this._sheetFrame) {
                this._sheetFrame = new Promise((resolve) => {
                    const frame = document.createElement('iframe');
                    frame.setAttribute('aria-hidden', 'true');
                    frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:1160px;height:900px;border:0;visibility:hidden;';
                    frame.src = this.urls.trackingPage;
                    document.body.appendChild(frame);
                    const started = Date.now();
                    const poll = setInterval(() => {
                        let win = null;
                        try { win = frame.contentWindow; } catch (e) { win = null; }
                        if (win && typeof win.printFileTrackerDetails === 'function' && typeof win.transformApiTracker === 'function') {
                            clearInterval(poll);
                            resolve(win);
                        } else if (Date.now() - started > 30000) {
                            clearInterval(poll);
                            frame.remove();
                            resolve(null);
                        }
                    }, 150);
                });
                // A failed load is not cached, so the next click tries again.
                this._sheetFrame.then((win) => { if (!win) this._sheetFrame = null; });
            }
            return this._sheetFrame;
        },

        async printTrackingSheet() {
            const t = this.profile.data && this.profile.data.tracker;
            if (!t || !t.tracking_id || this.sheetBusy) return;
            // Open the window now, inside the click, or the browser blocks it.
            const out = window.open('', '_blank');
            if (!out) {
                this.notify('error', 'Allow pop-ups for this site to print the tracking sheet.');
                return;
            }
            out.document.write('<p style="font:14px Arial,sans-serif;padding:24px;color:#555">Preparing tracking sheet…</p>');
            this.sheetBusy = true;
            try {
                const [win, res] = await Promise.all([
                    this.sheetFrame(),
                    fetch(this.urls.trackerSearch + '?' + new URLSearchParams({ query: t.tracking_id }), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                    }).then((r) => r.json()),
                ]);
                if (!win) throw new Error('The tracking sheet could not be prepared. Try again.');
                const raw = res && res.success && res.data && res.data.tracker;
                if (!raw || Number(raw.id) !== Number(t.id)) throw new Error('Tracker not found for printing.');
                const tracker = win.transformApiTracker(raw);
                const html = tracker && win.printFileTrackerDetails(tracker, { returnHtml: true });
                if (!html) throw new Error('The tracking sheet could not be built.');

                out.document.open();
                out.document.write(html);
                out.document.close();
                try {
                    out.document.querySelectorAll('.print-container').forEach((root) => {
                        if (typeof win.paginateTrackingSheet === 'function') win.paginateTrackingSheet(out.document, root);
                    });
                } catch (e) { console.error('Tracking sheet pagination failed:', e); }
                const go = () => setTimeout(() => { try { out.focus(); out.print(); } catch (e) { /* closed */ } }, 150);
                const qr = out.document.querySelector('.qr-wrapper img');
                if (qr && !qr.complete) {
                    qr.addEventListener('load', go, { once: true });
                    qr.addEventListener('error', go, { once: true });
                } else {
                    go();
                }
            } catch (e) {
                try { out.close(); } catch (x) { /* already closed */ }
                this.notify('error', e.message || 'Could not print the tracking sheet.');
            } finally {
                this.sheetBusy = false;
            }
        },

        // ── Lightbox ──────────────────────────────────────────────────────
        openLightbox(items, index) {
            this.lightbox = { open: true, items, index };
        },
        lightboxItem() {
            return this.lightbox.items[this.lightbox.index] || null;
        },
        lightboxStep(step) {
            const n = this.lightbox.items.length;
            if (n) this.lightbox.index = (this.lightbox.index + step + n) % n;
        },
        lightboxCaption() {
            const p = this.lightboxItem();
            if (!p) return '';
            const label = [nice(p.type), nice(p.subtype)].filter(Boolean).join(' — ') || 'Page';
            return label + (p.code ? ' · ' + p.code : '') + (this.lightbox.items.length > 1 ? '  (' + (this.lightbox.index + 1) + ' / ' + this.lightbox.items.length + ')' : '');
        },
    };
};

/**
 * Type-to-search dropdown over a hidden native <select x-ref="sel">. The select
 * keeps its x-model, @change and x-for options, so it stays the source of truth:
 * a pick sets its value and fires `change`, exactly as choosing it natively would.
 * Use: <div x-data="fileLogPickList(() => model.value)"> <select x-ref="sel" class="hidden">…
 * "Other" options always stay at the foot of the list, whatever is typed.
 */
window.fileLogPickList = function (getValue) {
    return {
        psOpen: false,
        psQ: '',
        psHi: 0,
        psItems: [],
        psRead() {
            return Array.from(this.$refs.sel.options)
                .filter(o => o.value !== '')
                .map(o => ({
                    value: o.value,
                    text: o.text.trim(),
                    group: o.parentElement && o.parentElement.tagName === 'OPTGROUP' ? o.parentElement.label : '',
                    other: o.value === 'other',
                }));
        },
        // The chosen option's text; re-evaluated whenever the bound model changes.
        psLabel() {
            const v = getValue();
            if (v === '' || v === null || v === undefined) return '';
            const o = Array.from(this.$refs.sel.options).find(i => i.value === String(v));
            return o ? o.text.trim() : '';
        },
        psShow() {
            if (this.$refs.sel.disabled) return;
            if (!this.psOpen) { this.psItems = this.psRead(); this.psQ = ''; }
            this.psOpen = true;
            this.psHi = 0;
        },
        psClose() {
            this.psOpen = false;
            this.psQ = '';
        },
        psToggle() {
            if (this.psOpen) { this.psClose(); return; }
            this.$refs.psInput.focus();
            this.psShow();
        },
        psFiltered() {
            const words = this.psQ.toLowerCase().split(/\s+/).filter(Boolean);
            const hit = it => words.every(w => (it.text + ' ' + it.group).toLowerCase().includes(w));
            return this.psItems.filter(it => !it.other && hit(it)).concat(this.psItems.filter(it => it.other));
        },
        // Group headings only where the select uses optgroups.
        psRows() {
            const rows = [];
            let last = null;
            this.psFiltered().forEach((it, i) => {
                if (it.group && it.group !== last && !it.other) rows.push({ key: 'g-' + it.group, heading: it.group });
                if (!it.other) last = it.group;
                rows.push({ key: 'o-' + it.value, item: it, index: i });
            });
            return rows;
        },
        psMove(step) {
            const n = this.psFiltered().length;
            if (!this.psOpen) { this.psShow(); return; }
            if (n) this.psHi = (this.psHi + step + n) % n;
            this.$nextTick(() => {
                const el = this.$refs.psList && this.$refs.psList.querySelector('[data-ps-hi="1"]');
                if (el) el.scrollIntoView({ block: 'nearest' });
            });
        },
        psEnter() {
            const it = this.psFiltered()[this.psHi];
            if (this.psOpen && it) this.psPick(it);
        },
        psPick(it) {
            const sel = this.$refs.sel;
            sel.value = it.value;
            sel.dispatchEvent(new Event('change', { bubbles: true }));
            this.psClose();
            this.$refs.psInput.blur();
        },
    };
};
