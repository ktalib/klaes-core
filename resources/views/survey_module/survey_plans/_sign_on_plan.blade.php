{{--
 | Sign on the plan (user, 2026-12-15): the surveyor's own plan with the signer's signature laid on it where KLAES
 | will write it, and for the SG the day and month on the date line (the year is printed on the plan already).
 | Drag to move, pull the corner to resize; each move is saved. Lives inside the spSign component (slots.*).
 | Needs: $spPlaceSlot, $spPlaceSrc (the plan), $spPlaceExt, $spPlaceUrl (save).
--}}
<style>
  .sp-place { border: 1px solid #e2e8f0; border-radius: 12px; background: #fff; padding: 12px; }
  .sp-place .bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 8px; font-size: 13px; color: #334155; }
  .sp-place .bar b { color: #0f172a; }
  .sp-place .bar .st { margin-left: auto; font-size: 12px; color: #64748b; }
  .sp-place .bar .st.ok { color: #047857; } .sp-place .bar .st.err { color: #b91c1c; }
  .sp-place .stage { max-height: 760px; overflow: auto; background: #e2e8f0; border-radius: 10px; padding: 14px; }
  .sp-place .sp-pg { position: relative; margin: 0 auto; background: #fff; box-shadow: 0 4px 14px rgba(15,23,42,.18); user-select: none; touch-action: none; }
  .sp-place .sp-pg canvas, .sp-place .sp-pg > img { display: block; width: 100%; height: auto; }
  .sp-place .it { position: absolute; cursor: move; outline: 1.5px dashed rgba(37,99,235,.85); outline-offset: 2px; border-radius: 3px; }
  .sp-place .it:hover, .sp-place .it.on { outline-color: #1d4ed8; background: rgba(219,234,254,.25); }
  .sp-place .it img { display: block; width: 100%; height: auto; pointer-events: none; }
  .sp-place .it .tx { display: block; white-space: nowrap; font-family: "Times New Roman", Times, serif; font-style: italic; color: #141e6e; line-height: 1; pointer-events: none; }
  .sp-place .it .rs { position: absolute; right: -7px; bottom: -7px; width: 13px; height: 13px; background: #1d4ed8; border: 2px solid #fff; border-radius: 3px; cursor: nwse-resize; }
  .sp-place .it.dt .lb { left: calc(100% + 12px); top: 50%; transform: translateY(-50%); }
  .sp-place .it .lb { position: absolute; left: 0; top: -19px; font: 600 10.5px/1 system-ui, sans-serif; color: #fff; background: #1d4ed8; padding: 3px 6px; border-radius: 4px; white-space: nowrap; pointer-events: none; }
</style>
@if ($spPlaceExt === 'pdf')
  <script>
    if (typeof window.pdfjsLib === 'undefined') { document.write('<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"><\/script>'); }
  </script>
@endif
<script>
window.spPlacer = window.spPlacer || function (o) {
  let doc = null; // kept out of Alpine's reactive proxy: pdf.js objects break inside one
  return {
    ready: false, failed: false, pages: 1, page: 1, pw: 0, ph: 0, status: '', bad: false, drag: null, timer: null,
    get pl() { return this.slots[o.slot].place; },
    init() {
      this.$watch('slots.' + o.slot + '.signed', (v) => { if (v && !this.ready) this.$nextTick(() => this.load()); });
      if (this.slots[o.slot].signed) this.$nextTick(() => this.load());
      window.addEventListener('resize', () => this.measure());
    },
    load() {
      const done = () => { this.ready = true; this.$nextTick(() => this.measure()); };
      if (o.pdf) {
        if (!window.pdfjsLib) { this.failed = true; return; }
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
        pdfjsLib.getDocument({ url: o.src, withCredentials: true }).promise.then((d) => {
          doc = d; this.pages = d.numPages; this.page = Math.min(this.pl.page || 1, d.numPages); this.render(done);
        }).catch(() => { this.failed = true; });
      } else {
        const img = this.$refs.img; img.onload = done; img.onerror = () => { this.failed = true; }; img.src = o.src;
      }
    },
    render(done) {
      doc.getPage(this.page).then((p) => {
        let v = p.getViewport({ scale: 1 }); v = p.getViewport({ scale: Math.min(3, 1800 / v.width) });
        const c = this.$refs.cv; c.width = Math.floor(v.width); c.height = Math.floor(v.height);
        p.render({ canvasContext: c.getContext('2d'), viewport: v }).promise.then(() => { done && done(); this.measure(); });
      });
    },
    goPage(d) { if (!doc) return; this.page = Math.max(1, Math.min(this.pages, this.page + d)); this.render(); },
    measure() { const r = this.$refs.page && this.$refs.page.getBoundingClientRect(); if (r && r.width) { this.pw = r.width; this.ph = r.height; } },
    onPage() { return (this.pl.page || 1) === this.page || (this.pl.page > this.pages && this.page === this.pages); },
    box(kx, ky) { return 'left:' + (this.pl[kx] * 100) + '%;top:' + (this.pl[ky] * 100) + '%;'; },
    // The date's font size makes its text as wide as date_w of the page (as KLAES writes it).
    dateFont() {
      const t = this.slots[o.slot].day || '15th December'; const c = this._mc || (this._mc = document.createElement('canvas').getContext('2d'));
      c.font = 'italic 100px "Times New Roman", Times, serif';
      return Math.max(6, 100 * (this.pl.date_w * this.pw) / Math.max(1, c.measureText(t).width));
    },
    start(e, kind) {
      if (!this.slots[o.slot].mine) return;
      e.preventDefault(); e.stopPropagation(); this.measure();
      this.drag = { kind: kind, x: e.clientX, y: e.clientY, p: Object.assign({}, this.pl) };
      const mv = (ev) => this.move(ev), up = () => { window.removeEventListener('pointermove', mv); window.removeEventListener('pointerup', up); this.drag = null; this.save(); };
      window.addEventListener('pointermove', mv); window.addEventListener('pointerup', up);
    },
    move(e) {
      const d = this.drag; if (!d || !this.pw) return;
      const dx = (e.clientX - d.x) / this.pw, dy = (e.clientY - d.y) / this.ph, cl = (v, a, b) => Math.max(a, Math.min(b, v));
      const p = Object.assign({}, this.pl, { page: this.page });
      if (d.kind === 'sig') { p.x = cl(d.p.x + dx, 0, 0.98); p.y = cl(d.p.y + dy, 0, 0.98); }
      if (d.kind === 'sigw') { p.w = cl(d.p.w + dx, 0.03, 0.9); }
      if (d.kind === 'date') { p.date_x = cl(d.p.date_x + dx, 0, 0.98); p.date_y = cl(d.p.date_y + dy, 0, 0.98); }
      if (d.kind === 'datew') { p.date_w = cl(d.p.date_w + dx, 0.03, 0.9); }
      this.slots[o.slot].place = p;
    },
    reset() { this.slots[o.slot].place = Object.assign({}, o.defaults, { page: this.page }); this.save(); },
    async save() {
      this.status = 'Saving…'; this.bad = false;
      try {
        const j = await this.call(o.url, 'POST', this.pl);
        this.slots[o.slot].place = Object.assign({}, j.place, { page: j.place.page }); this.status = 'Position saved'; this.bad = false;
      } catch (e) { this.status = e.message; this.bad = true; }
    },
  };
};
</script>
<div class="sp-place" x-show="slots.{{ $spPlaceSlot }}.signed" x-cloak
     x-data="spPlacer(@js(['slot' => $spPlaceSlot, 'src' => $spPlaceSrc, 'pdf' => $spPlaceExt === 'pdf', 'url' => $spPlaceUrl, 'defaults' => \App\Models\Survey\SurveyPlanSignature::DEFAULT_PLACE[$spPlaceSlot]]))">
  <div class="bar">
    <i class="fas fa-file-signature" style="color:#1d4ed8;"></i>
    <b>Your signature on the plan</b>
    <span>· drag to move it, pull the blue corner to resize it. KLAES writes it here when you finish.</span>
    <span x-show="pages > 1" style="display:inline-flex;align-items:center;gap:4px;">
      <button type="button" class="btn btn-secondary btn-sm" @click="goPage(-1)" :disabled="page <= 1"><i class="fas fa-chevron-left"></i></button>
      Page <span x-text="page"></span> of <span x-text="pages"></span>
      <button type="button" class="btn btn-secondary btn-sm" @click="goPage(1)" :disabled="page >= pages"><i class="fas fa-chevron-right"></i></button>
    </span>
    <button type="button" class="btn btn-secondary btn-sm" @click="reset()" x-show="slots.{{ $spPlaceSlot }}.mine"><i class="fas fa-rotate-left"></i> Back to the SURVEYOR GENERAL line</button>
    <span class="st" :class="bad ? 'err' : (status ? 'ok' : '')" x-text="status"></span>
  </div>
  <div class="stage">
    <p x-show="failed" x-cloak style="margin:20px;color:#b91c1c;">The plan could not be opened here. Finish anyway: KLAES writes the signature on the SURVEYOR GENERAL line.</p>
    <div class="sp-pg" x-ref="page" x-show="! failed" style="max-width:900px;">
      @if ($spPlaceExt === 'pdf')<canvas x-ref="cv"></canvas>@else<img x-ref="img" alt="The surveyor's plan">@endif
      <template x-if="ready && onPage()">
        <div>
          <div class="it" :class="drag && drag.kind.startsWith('sig') && 'on'" :style="box('x', 'y') + 'width:' + (pl.w * 100) + '%;'" @pointerdown="start($event, 'sig')" title="Drag to move">
            <span class="lb">Surveyor General's signature</span>
            <img :src="slots.{{ $spPlaceSlot }}.image" alt="">
            <span class="rs" @pointerdown="start($event, 'sigw')" title="Pull to resize"></span>
          </div>
          <div class="it dt" x-show="pl.date_x !== null" :class="drag && drag.kind.startsWith('date') && 'on'" :style="box('date_x', 'date_y')" @pointerdown="start($event, 'date')" title="Drag to move">
            <span class="lb">Date</span>
            <span class="tx" :style="'font-size:' + dateFont() + 'px'" x-text="slots.{{ $spPlaceSlot }}.day"></span>
            <span class="rs" @pointerdown="start($event, 'datew')" title="Pull to resize"></span>
          </div>
        </div>
      </template>
    </div>
  </div>
</div>
