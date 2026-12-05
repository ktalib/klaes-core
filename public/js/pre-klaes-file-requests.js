/* Pre-KLAES File Requests (user, 2026-12-03): list actions, the capture / edit wizard and the view pop-up.
 | The file number is never typed: it comes from the global file number selector (GlobalFileNoModal), then the
 | file's title is filled from KLAES's records and locked; a file KLAES does not know leaves the title open. */
(function () {
  const C = window.PKFR || {};
  // One form for every paper sheet, no Signatures & Remarks step (user, 2026-12-03): File, Request, Requested By, Destination, Review.
  const STEPS = ['File', 'Request', 'Requested By', 'Destination', 'Review'];
  // Which step each field is on: a server error opens the first step that has one.
  const STEP_OF = {
    request_date: 0, file_number: 0, file_title: 0, other_file_numbers: 0,
    request_purpose_id: 1, request_purpose_other: 1, request_timeline: 1, priority: 1, origin_registry_id: 1,
    requested_by: 2, requester_rank: 2, requester_rank_other: 2, requester_department: 2, requester_department_other: 2,
    destination_department: 3, receiving_office_id: 3, receiving_officer: 3, receiving_officer_rank: 3, receiving_officer_rank_other: 3,
  };
  const blank = () => ({
    request_date: '', file_number: '', file_title: '', other_file_numbers: [],
    request_purpose_id: '', request_purpose_other: '', request_timeline: '', priority: '', origin_registry_id: '',
    requested_by: '', requester_rank: '', requester_rank_other: '', requester_department: '', requester_department_other: '',
    destination_department: '', receiving_office_id: '', receiving_officer: '', receiving_officer_rank: '', receiving_officer_rank_other: '',
  });
  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  const say = (icon, title, text) => (window.Swal ? Swal.fire({ icon, title, text }) : alert(title + (text ? '\n' + text : '')));
  const icons = () => { if (window.lucide) lucide.createIcons(); };
  const fmtDate = s => { if (!s) return ''; const d = new Date(s + 'T00:00:00'); return isNaN(d) ? s : d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }); };

  async function api(url, method = 'GET', body = null) {
    const r = await fetch(url, {
      method, credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : null,
    });
    let j = null; try { j = await r.json(); } catch (_) { /* not JSON */ }
    if (r.status === 401 || r.status === 419) throw Object.assign(new Error('Your login has ended. Sign in again, then retry.'), { status: r.status });
    if (!r.ok) throw Object.assign(new Error((j && j.message) || ('The server answered ' + r.status)), { status: r.status, errors: j && j.errors });
    return j;
  }

  window.preKlaesFr = function () {
    return {
      steps: STEPS, step: 0, saving: false,
      today: new Date().toISOString().slice(0, 10),
      form: { open: false, id: null, reference: '' },
      shown: { open: false, d: {} },
      menu: { open: false, x: 0, y: 0, id: null },
      file: { known: false, busy: false, seq: 0 },
      hist: { busy: false, loaded: false, banner: null, entries: [], trackers: 0, error: '', seq: 0 },
      fmtDate: s => fmtDate(s),
      f: blank(), err: {},

      init() { icons(); this.$watch('form.open', () => this.$nextTick(icons)); this.$watch('menu.open', () => this.$nextTick(icons)); this.$watch('step', () => this.$nextTick(icons)); },

      // ---- row menu: fixed position under the three dots, kept on screen
      menuFor(ev, id) {
        const b = ev.currentTarget.getBoundingClientRect(), w = 180, h = 130;
        this.menu = { open: true, id, x: Math.max(8, Math.min(window.innerWidth - w - 8, b.right - w)), y: b.bottom + h + 8 > window.innerHeight ? Math.max(8, b.top - h - 4) : b.bottom + 4 };
      },
      officesOf(dept) { return (C.offices || []).filter(o => o.department === dept); },
      pickerOpen() { const m = document.getElementById('global-fileno-modal'); return !!m && !m.classList.contains('hidden'); },

      // ---- open / close
      openNew() { this.clearHistory(); this.f = blank(); this.err = {}; this.step = 0; this.file = { known: false, busy: false, seq: this.file.seq + 1 }; this.form = { open: true, id: null, reference: '' }; },
      closeForm() { this.form.open = false; },
      async edit(id) {
        this.menu.open = false;
        let d; try { d = (await api(`${C.urls.base}/${id}`)).data; } catch (e) { return say('error', 'Not opened', e.message); }
        const f = blank();
        Object.keys(f).forEach(k => { if (d[k] !== undefined && d[k] !== null && !Array.isArray(f[k])) f[k] = typeof f[k] === 'boolean' ? !!d[k] : String(d[k]); });
        f.other_file_numbers = Array.isArray(d.other_file_numbers) ? d.other_file_numbers.slice() : [];
        f.request_purpose_id = d.request_purpose_id ? String(d.request_purpose_id) : (d.request_purpose_other ? 'other' : '');
        const pickOther = (val, list, key) => { if (val && !list.includes(val)) { f[key] = 'Other'; f[key + '_other'] = val; } };
        pickOther(d.requester_rank, C.ranks || [], 'requester_rank');
        pickOther(d.receiving_officer_rank, C.ranks || [], 'receiving_officer_rank');
        pickOther(d.requester_department, C.departments || [], 'requester_department');
        if (d.destination_department && !(C.departments || []).includes(d.destination_department)) f.destination_department = '';
        f.receiving_office_id = d.receiving_office_id ? String(d.receiving_office_id) : '';
        this.f = f; this.err = {}; this.step = 0;
        this.file = { known: !!d.file_in_klaes, busy: false, seq: this.file.seq + 1 };
        this.form = { open: true, id: d.id, reference: d.reference };
        this.loadHistory(f.file_number);
      },
      async view(id) {
        this.menu.open = false;
        try { this.shown = { open: true, d: (await api(`${C.urls.base}/${id}`)).data }; this.$nextTick(icons); }
        catch (e) { say('error', 'Not opened', e.message); }
      },
      async remove(id) {
        this.menu.open = false;
        const row = await api(`${C.urls.base}/${id}`).then(j => j.data).catch(() => ({ reference: '#' + id }));
        const ok = window.Swal
          ? (await Swal.fire({ icon: 'warning', title: 'Delete ' + row.reference + '?', text: 'The record leaves this list.', showCancelButton: true, confirmButtonText: 'Delete', confirmButtonColor: '#be123c' })).isConfirmed
          : confirm('Delete ' + row.reference + '?');
        if (!ok) return;
        try { const j = await api(`${C.urls.base}/${id}`, 'DELETE'); await say('success', 'Deleted', j.message); location.reload(); }
        catch (e) { say('error', 'Not deleted', e.message); }
      },

      // ---- the file: global selector, then KLAES's title (locked) or open for the slip's title
      pickFile() {
        if (!window.GlobalFileNoModal) return say('error', 'File number selector not loaded', 'Reload the page and try again.');
        GlobalFileNoModal.open({ callback: data => this.filePicked((data && (data.fileNumber || data.text || data.id)) || '') });
      },
      pickOther() {
        if (!this.f.file_number) return;
        if (!window.GlobalFileNoModal) return say('error', 'File number selector not loaded', 'Reload the page and try again.');
        GlobalFileNoModal.open({ callback: data => this.otherPicked((data && (data.fileNumber || data.text || data.id)) || '') });
      },
      otherPicked(no) {
        no = String(no || '').trim(); if (!no) return;
        const up = x => x.toUpperCase();
        if (up(no) === up(this.f.file_number)) return say('info', 'Already the File Number', no + ' is the main file number.');
        if (this.f.other_file_numbers.some(x => up(x) === up(no))) return say('info', 'Already added', no + ' is already in the list.');
        this.f.other_file_numbers.push(no);
        this.$nextTick(icons);
      },
      async filePicked(no) {
        no = String(no || '').trim(); if (!no) return;
        const seq = ++this.file.seq;
        this.f.file_number = no; this.f.file_title = ''; this.err.file_number = '';      // a new file clears the old title
        this.f.other_file_numbers = this.f.other_file_numbers.filter(x => x.toUpperCase() !== no.toUpperCase());
        this.file = { known: false, busy: true, seq };
        this.loadHistory(no);
        try {
          const r = await fetch(`${C.urls.lookup}?file_number=${encodeURIComponent(no)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
          const j = r.ok ? await r.json() : null;
          if (seq !== this.file.seq) return;                                               // a later pick won
          const t = j && j.success && j.data ? String(j.data.file_name || j.data.file_title || '').trim() : '';
          this.file.known = !!(j && j.success && j.data);
          this.f.file_title = t;
          if (this.file.known && !t) this.file.known = false;                              // KLAES has no title: let the clerk type it
        } catch (_) { if (seq === this.file.seq) this.file.known = false; }
        finally { if (seq === this.file.seq) this.file.busy = false; }
      },

      // ---- the picked file's File Tracker history: status banner + logs, oldest first
      clearHistory() { this.hist = { busy: false, loaded: false, banner: null, entries: [], trackers: 0, error: '', seq: this.hist.seq + 1 }; },
      async loadHistory(no) {
        no = String(no || '').trim();
        const seq = this.hist.seq + 1;
        this.hist = { busy: !!no, loaded: false, banner: null, entries: [], trackers: 0, error: '', seq };
        if (!no) return;
        try {
          const q = new URLSearchParams({ file_number: no }); if (this.form.id) q.set('record', this.form.id);
          const j = await api(`${C.urls.history}?${q}`);
          if (seq !== this.hist.seq) return;                                              // a later pick won
          this.hist = { busy: false, loaded: true, banner: j.data.banner, entries: j.data.entries || [], trackers: j.data.trackers || 0, error: '', seq };
          this.$nextTick(icons);
        } catch (e) { if (seq === this.hist.seq) this.hist = { ...this.hist, busy: false, loaded: false, error: 'Tracker history not loaded: ' + e.message }; }
      },

      // ---- steps
      check(n) {
        const f = this.f, e = {};
        if (n === 0) {
          if (!f.request_date) e.request_date = 'Enter the request date.';
          else if (f.request_date > this.today) e.request_date = 'The date cannot be in the future.';
          if (!f.file_number) e.file_number = 'Select the file number.';
          if (this.file.busy) e.file_number = 'Wait for the file lookup to finish.';
        }
        if (n === 1) {
          if (!f.request_purpose_id) e.request_purpose_id = 'Choose the purpose.';
          if (f.request_purpose_id === 'other' && !f.request_purpose_other.trim()) e.request_purpose_other = 'Type the purpose.';
        }
        if (n === 2) {
          if (!f.requested_by.trim()) e.requested_by = 'Enter who requested the file.';
          if (f.requester_rank === 'Other' && !f.requester_rank_other.trim()) e.requester_rank_other = 'Type the rank.';
          if (f.requester_department === 'Other' && !f.requester_department_other.trim()) e.requester_department_other = 'Type the department.';
        }
        if (n === 3 && f.receiving_officer_rank === 'Other' && !f.receiving_officer_rank_other.trim()) e.receiving_officer_rank_other = "Type the officer's rank.";
        this.err = { ...this.err, ...Object.fromEntries(Object.keys(STEP_OF).filter(k => STEP_OF[k] === n).map(k => [k, e[k] || ''])) };
        return !Object.keys(e).length;
      },
      next() { if (this.check(this.step)) this.step++; },
      goto(i) { if (i <= this.step) { this.step = i; return; } for (let s = this.step; s < i; s++) { if (!this.check(s)) { this.step = s; return; } } this.step = i; },

      // ---- review / view rows (property order kept where it applies)
      labelOf(list, id) { const x = (list || []).find(o => String(o.id) === String(id)); return x ? x.name : ''; },
      review() {
        const f = this.f, other = (v, o) => (v === 'Other' ? o : v);
        const office = (C.offices || []).find(o => String(o.id) === String(f.receiving_office_id));
        return [
          ['File Number', f.file_number], ['File Title / Name', f.file_title], ['Request Date', fmtDate(f.request_date)],
          ['Other file numbers', f.other_file_numbers.join(', ')], ['File in KLAES', this.file.known ? 'Yes' : 'No'],
          ['File Request Purpose', f.request_purpose_id === 'other' ? f.request_purpose_other : this.labelOf(C.purposes, f.request_purpose_id)],
          ['File Request Timeline', f.request_timeline], ['File Request Priority', (C.priorities || {})[f.priority] || ''],
          ['Registry (Origin)', this.labelOf(C.registries, f.origin_registry_id)],
          ['Requested By', f.requested_by], ['Rank / Designation', other(f.requester_rank, f.requester_rank_other)],
          ['Department', other(f.requester_department, f.requester_department_other)],
          ['Destination Department', f.destination_department], ['Receiving Office', office ? office.name : ''],
          ['Receiving Officer', f.receiving_officer], ["Officer's Rank", other(f.receiving_officer_rank, f.receiving_officer_rank_other)],
        ];
      },
      viewRows() {
        const d = this.shown.d || {};
        return [
          ['Reference', d.reference], ['File Tracker', d.tracking_id || ''], ['Request Date', fmtDate(d.request_date)],
          ['File Number', d.file_number], ['File Title / Name', d.file_title], ['Other file numbers', (d.other_file_numbers || []).join(', ')],
          ['File in KLAES', d.file_in_klaes ? 'Yes' : 'No (at capture)'],
          ['File Request Purpose', d.purpose_label], ['File Request Timeline', d.request_timeline],
          ['File Request Priority', (C.priorities || {})[d.priority] || ''], ['Registry (Origin)', d.origin_registry_name],
          ['Requested By', d.requested_by], ['Rank / Designation', d.requester_rank], ['Department', d.requester_department],
          ['Destination Department', d.destination_department], ['Receiving Office', d.receiving_office_name],
          ['Receiving Officer', d.receiving_officer], ["Officer's Rank", d.receiving_officer_rank],
          ['Captured by', [d.created_by_name, d.created_at ? new Date(d.created_at).toLocaleString('en-GB') : ''].filter(Boolean).join(', ')],
          ['Last edited by', d.updated_by ? [d.updated_by_name, d.updated_at ? new Date(d.updated_at).toLocaleString('en-GB') : ''].filter(Boolean).join(', ') : ''],
        ];
      },

      // ---- save
      async save() {
        for (let s = 0; s < STEPS.length - 1; s++) { if (!this.check(s)) { this.step = s; return; } }
        const f = this.f, body = { ...f };
        if (f.request_purpose_id === 'other') { body.request_purpose_id = null; } else { body.request_purpose_other = null; }
        ['origin_registry_id', 'receiving_office_id', 'request_purpose_id'].forEach(k => { if (body[k] === '') body[k] = null; });
        ['priority', 'requester_rank', 'requester_department', 'receiving_officer_rank', 'destination_department'].forEach(k => { if (body[k] === '') body[k] = null; });
        this.saving = true;
        try {
          const j = this.form.id ? await api(`${C.urls.base}/${this.form.id}`, 'PUT', body) : await api(C.urls.store, 'POST', body);
          this.form.open = false;
          await say('success', 'Saved', j.message);
          location.reload();
        } catch (e) {
          if (e.status === 422 && e.errors) {
            const errs = Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]]));
            this.err = errs;
            const first = Math.min(...Object.keys(errs).map(k => STEP_OF[k] ?? 0));
            this.step = isFinite(first) ? first : 0;
          } else say('error', 'Not saved', e.message);
        } finally { this.saving = false; }
      },
    };
  };
})();
