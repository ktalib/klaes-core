{{-- Map Graphics on the plan prints (Kunle, 2026-11-21): "the features the user can add as graphics + delete feature
     and/or graphics". Used by the Application Plan, Final Survey Plan and Final Survey Plan (Composite) prints.
     Text, Arrow, Box and North arrow are drawn on the plan's drawing; Select picks one to move or delete, and picks
     one of the plan's own labels (data-pf: distances, bearings, beacon numbers, plot no., area) to take it off the
     print. For looks only: the beacons, the area and the checks never change. Saved per plan per print.
     $printGraphics: SurveyPlanUploadController::printGraphicsFor() (null before the migration: nothing shows).
     $pgSvg: the id of the drawing's <svg> (1 unit = 1 mm). $pgGeo: ['ce', 'cn', 'scale', 'fw', 'fh'] when the plan
     has beacons, so the graphics are kept on the ground and stay put when the scale changes; null = frame mm. --}}
@if (! empty($printGraphics))
<style>
  .pg-bar { display: flex; justify-content: center; align-items: center; gap: 6px; padding: 6px 8px; background: #1e293b; flex-wrap: wrap; }
  .pg-bar span { color: #cbd5e1; font: 13px system-ui, sans-serif; }
  .pg-bar button { font: 600 12.5px system-ui, sans-serif; padding: 6px 11px; border-radius: 7px; border: 0; cursor: pointer; background: #334155; color: #fff; display: inline-flex; align-items: center; gap: 5px; }
  .pg-bar button.on { background: #2563eb; }
  .pg-bar button:disabled { opacity: .45; cursor: default; }
  .pg-bar button.save { background: #059669; }
  .pg-bar .pg-msg { color: #fde68a; font-size: 12px; min-width: 150px; }
  svg#{{ $pgSvg }} { user-select: none; -webkit-user-select: none; }
  .pg-tool svg#{{ $pgSvg }} { cursor: crosshair; }
  .pg-sel svg#{{ $pgSvg }} [data-pf], .pg-sel svg#{{ $pgSvg }} .pg-g { cursor: pointer; }
  .pg-sel svg#{{ $pgSvg }} [data-pf]:hover { opacity: .55; }
  [data-pf].pg-hidden { display: none; }
  .pg-box { display: none; }
  .pg-g.sel .pg-box { display: inline; }
  @media print { .pg-g.sel .pg-box { display: none; } }
</style>
<div class="pg-bar noprint" id="pgBar" data-save="{{ $printGraphics['save'] }}" data-csrf="{{ csrf_token() }}"
     data-items='@json($printGraphics['items'])' data-hidden='@json($printGraphics['hidden'])' data-geo='@json($pgGeo)'>
  <span>Graphics (for looks only):</span>
  <button type="button" data-pg-tool="text" title="Text: click where it goes, then type it">A&nbsp;Text</button>
  <button type="button" data-pg-tool="arrow" title="Arrow: click the start, then the end">&rarr;&nbsp;Arrow</button>
  <button type="button" data-pg-tool="box" title="Box: click one corner, then the opposite one">&#9633;&nbsp;Box</button>
  <button type="button" data-pg-tool="north" title="North arrow: click where it goes">&#8593;&nbsp;North arrow</button>
  <button type="button" data-pg-tool="select" title="Select: click a graphic to move or delete it (double-click text to change it), or click a label on the plan to take it off the print">&#8598;&nbsp;Select</button>
  <button type="button" id="pgDel" disabled title="Delete what is selected (or press Delete)">&#128465;&nbsp;Delete</button>
  <button type="button" id="pgRestore" disabled title="Put back the plan labels taken off this print">Restore labels</button>
  {{-- Step back / Reset (Kunle, 2026-11-22): undo the last change, or put the plan back as first drawn. Nothing is stored until Save. --}}
  <button type="button" id="pgUndo" disabled title="Step back: undo the last change (Ctrl+Z)">&#8630;&nbsp;Step back</button>
  <button type="button" id="pgReset" title="Reset: take off every graphic and put back every label, as the plan was first drawn">&#10227;&nbsp;Reset</button>
  <button type="button" class="save" id="pgSave" disabled>Save graphics</button>
  <span class="pg-msg" id="pgMsg"></span>
</div>
<script>
// The bar sits above the sheet, so wait for the drawing before wiring it up.
document.addEventListener('DOMContentLoaded', function () {
  var bar = document.getElementById('pgBar'), svg = document.getElementById(@json($pgSvg));
  if (!bar || !svg) return;
  var NS = 'http://www.w3.org/2000/svg';
  var geo = JSON.parse(bar.getAttribute('data-geo') || 'null');
  var hidden = JSON.parse(bar.getAttribute('data-hidden') || '[]');
  var msg = document.getElementById('pgMsg'), delBtn = document.getElementById('pgDel'), saveBtn = document.getElementById('pgSave'), restoreBtn = document.getElementById('pgRestore');
  // Ground (E, N) <-> drawing mm, as the print places the beacons.
  var toMm = function (p) { return geo ? [geo.fw / 2 + (p[0] - geo.ce) * 1000 / geo.scale, geo.fh / 2 - (p[1] - geo.cn) * 1000 / geo.scale] : p.slice(); };
  var toSaved = function (p) { return geo ? [geo.ce + (p[0] - geo.fw / 2) * geo.scale / 1000, geo.cn - (p[1] - geo.fh / 2) * geo.scale / 1000] : p.slice(); };
  var items = JSON.parse(bar.getAttribute('data-items') || '[]').map(function (g) {
    var inGround = g.u === 'g' && geo;
    return { t: g.t, s: g.s, p: g.p.map(function (p) { return inGround ? toMm(p) : p.slice(); }) };
  });
  var tool = null, pending = null, selected = null, dirty = false, drag = null;
  svg.style.pointerEvents = 'auto';
  var layer = document.createElementNS(NS, 'g'); layer.setAttribute('id', 'pgLayer'); svg.appendChild(layer);

  var el = function (name, attrs, parent) { var e = document.createElementNS(NS, name); for (var k in attrs) e.setAttribute(k, attrs[k]); (parent || layer).appendChild(e); return e; };
  var say = function (t) { msg.textContent = t || ''; };
  // Every change pushes the state before it, so Step back can walk back one change at a time.
  var undoBtn = document.getElementById('pgUndo'), resetBtn = document.getElementById('pgReset');
  var snap = function () { return JSON.stringify({ items: items, hidden: hidden }); };
  var history = [], last = null;
  var setDirty = function () {
    if (last !== null) { var now = snap(); if (now !== last) { history.push(last); if (history.length > 200) history.shift(); last = now; } }
    undoBtn.disabled = history.length === 0;
    dirty = true; saveBtn.disabled = false; say('Not saved yet.');
  };
  var pt = function (ev) { var m = svg.getScreenCTM().inverse(); var q = new DOMPoint(ev.clientX, ev.clientY).matrixTransform(m); return [Math.round(q.x * 100) / 100, Math.round(q.y * 100) / 100]; };

  var draw = function () {
    layer.innerHTML = '';
    items.forEach(function (g, i) {
      var grp = el('g', { 'class': 'pg-g' + (selected === i ? ' sel' : ''), 'data-pg-i': i });
      var a = g.p[0], b = g.p[1] || g.p[0];
      if (g.t === 'text') {
        el('text', { x: a[0], y: a[1], 'font-size': 3.2, 'font-weight': 700, 'text-anchor': 'middle', 'dominant-baseline': 'middle', 'class': 'halo', 'font-family': 'Arial, sans-serif' }, grp).textContent = g.s;
      } else if (g.t === 'arrow') {
        var dx = b[0] - a[0], dy = b[1] - a[1], len = Math.hypot(dx, dy) || 1, ux = dx / len, uy = dy / len, h = 2.4;
        el('line', { x1: a[0], y1: a[1], x2: b[0], y2: b[1], stroke: 'transparent', 'stroke-width': 3 }, grp);
        el('line', { x1: a[0], y1: a[1], x2: b[0] - ux * h * .8, y2: b[1] - uy * h * .8, stroke: '#000', 'stroke-width': .35 }, grp);
        el('polygon', { points: [b, [b[0] - ux * h - uy * h * .45, b[1] - uy * h + ux * h * .45], [b[0] - ux * h + uy * h * .45, b[1] - uy * h - ux * h * .45]].map(function (p) { return p.join(','); }).join(' '), fill: '#000' }, grp);
      } else if (g.t === 'box') {
        var r = { x: Math.min(a[0], b[0]), y: Math.min(a[1], b[1]), width: Math.abs(b[0] - a[0]), height: Math.abs(b[1] - a[1]) };
        el('rect', Object.assign({ fill: 'none', stroke: 'transparent', 'stroke-width': 3 }, r), grp);
        el('rect', Object.assign({ fill: 'none', stroke: '#000', 'stroke-width': .35 }, r), grp);
      } else if (g.t === 'north') {
        var n = el('g', { transform: 'translate(' + a[0] + ' ' + a[1] + ')' }, grp);
        el('rect', { x: -3, y: -4, width: 6, height: 17, fill: 'transparent' }, n);
        el('text', { x: 0, y: 0, 'font-size': 3.8, 'font-weight': 700, 'text-anchor': 'middle', 'font-family': 'Arial, sans-serif' }, n).textContent = 'N';
        el('polygon', { points: '0,1.2 -1.7,5.2 1.7,5.2', fill: '#000' }, n);
        el('line', { x1: 0, y1: 4.5, x2: 0, y2: 12, stroke: '#000', 'stroke-width': .7 }, n);
      }
      if (selected === i) {
        var bb = grp.getBBox();
        el('rect', { 'class': 'pg-box', x: bb.x - 1, y: bb.y - 1, width: bb.width + 2, height: bb.height + 2, fill: 'none', stroke: '#2563eb', 'stroke-width': .3, 'stroke-dasharray': '1 .8' }, grp);
      }
    });
    if (pending && pending.hover) {
      var a2 = pending.p, b2 = pending.hover;
      if (pending.t === 'box') el('rect', { x: Math.min(a2[0], b2[0]), y: Math.min(a2[1], b2[1]), width: Math.abs(b2[0] - a2[0]), height: Math.abs(b2[1] - a2[1]), fill: 'none', stroke: '#2563eb', 'stroke-width': .3, 'stroke-dasharray': '1 .8' });
      else el('line', { x1: a2[0], y1: a2[1], x2: b2[0], y2: b2[1], stroke: '#2563eb', 'stroke-width': .3, 'stroke-dasharray': '1 .8' });
    }
    delBtn.disabled = selected === null;
  };
  var applyHidden = function () {
    svg.querySelectorAll('[data-pf]').forEach(function (e) { e.classList.toggle('pg-hidden', hidden.indexOf(e.getAttribute('data-pf')) !== -1); });
    restoreBtn.disabled = hidden.length === 0;
    restoreBtn.textContent = hidden.length ? 'Restore labels (' + hidden.length + ')' : 'Restore labels';
  };
  var setTool = function (t) {
    tool = tool === t ? null : t; pending = null;
    if (tool !== 'select') selected = null;
    bar.querySelectorAll('[data-pg-tool]').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-pg-tool') === tool); });
    document.body.classList.toggle('pg-tool', !!tool && tool !== 'select');
    document.body.classList.toggle('pg-sel', tool === 'select');
    say({ text: 'Click where the text goes.', arrow: 'Click where the arrow starts.', box: 'Click one corner of the box.', north: 'Click where the north arrow goes.', select: 'Click a graphic to move or delete it, or a label on the plan to take it off.' }[tool] || (dirty ? 'Not saved yet.' : ''));
    draw();
  };
  bar.querySelectorAll('[data-pg-tool]').forEach(function (b) { b.addEventListener('click', function () { setTool(b.getAttribute('data-pg-tool')); }); });

  var removeSelected = function () {
    if (selected === null) return;
    items.splice(selected, 1); selected = null; setDirty(); draw();
  };
  delBtn.addEventListener('click', removeSelected);
  restoreBtn.addEventListener('click', function () { hidden = []; applyHidden(); setDirty(); });

  svg.addEventListener('mousedown', function (ev) {
    if (tool !== 'select') return;
    var g = ev.target.closest('.pg-g');
    if (g) {
      selected = +g.getAttribute('data-pg-i'); drag = { at: pt(ev), moved: false }; draw(); ev.preventDefault(); return;
    }
    var f = ev.target.closest('[data-pf]');
    selected = null; draw();
    if (f && window.confirm('Take this label off the print? (Restore labels puts it back.)')) {
      hidden.push(f.getAttribute('data-pf')); applyHidden(); setDirty();
    }
  });
  window.addEventListener('mousemove', function (ev) {
    if (drag && selected !== null) {
      var q = pt(ev), dx = q[0] - drag.at[0], dy = q[1] - drag.at[1];
      if (!dx && !dy) return;
      items[selected].p = items[selected].p.map(function (p) { return [p[0] + dx, p[1] + dy]; });
      drag.at = q; drag.moved = true; draw();
    } else if (pending) { pending.hover = pt(ev); draw(); }
  });
  window.addEventListener('mouseup', function () { if (drag && drag.moved) setDirty(); drag = null; });
  svg.addEventListener('dblclick', function (ev) {
    var g = tool === 'select' && ev.target.closest('.pg-g');
    if (!g) return;
    var it = items[+g.getAttribute('data-pg-i')];
    if (it.t !== 'text') return;
    var s = window.prompt('Text', it.s);
    if (s !== null && s.trim() !== '') { it.s = s.trim().slice(0, 120); setDirty(); draw(); }
  });
  svg.addEventListener('click', function (ev) {
    if (!tool || tool === 'select') return;
    var q = pt(ev);
    if (tool === 'text') {
      var s = window.prompt('Text (e.g. FARMLAND, ROAD)', '');
      if (s !== null && s.trim() !== '') { items.push({ t: 'text', s: s.trim().slice(0, 120), p: [q] }); setDirty(); }
      draw(); return;
    }
    if (tool === 'north') { items.push({ t: 'north', p: [q] }); setDirty(); draw(); return; }
    if (!pending) { pending = { t: tool, p: q }; say(tool === 'arrow' ? 'Click where the arrow ends.' : 'Click the opposite corner.'); return; }
    items.push({ t: tool, p: [pending.p, q] }); pending = null; setDirty(); say('Not saved yet.'); draw();
  });
  var restoreState = function (s) {
    var o = JSON.parse(s); items = o.items; hidden = o.hidden; last = s;
    selected = null; pending = null; drag = null;
    applyHidden(); draw();
    undoBtn.disabled = history.length === 0;
    dirty = true; saveBtn.disabled = false;
  };
  var stepBack = function () {
    if (!history.length) return;
    restoreState(history.pop());
    say(history.length ? 'Stepped back. Not saved yet.' : 'Stepped back to the start. Not saved yet.');
  };
  undoBtn.addEventListener('click', stepBack);
  resetBtn.addEventListener('click', function () {
    if (!items.length && !hidden.length) { say('Nothing to reset.'); return; }
    if (!confirm('Reset: take off every graphic and put back every label on this print? Step back undoes it; nothing is stored until you save.')) return;
    history.push(snap());
    restoreState(JSON.stringify({ items: [], hidden: [] }));
    say('Reset. Not saved yet.');
  });

  document.addEventListener('keydown', function (ev) {
    if (/INPUT|SELECT|TEXTAREA/.test((ev.target || {}).tagName || '')) return;
    if ((ev.ctrlKey || ev.metaKey) && !ev.shiftKey && (ev.key === 'z' || ev.key === 'Z')) { ev.preventDefault(); stepBack(); return; }
    if ((ev.key === 'Delete' || ev.key === 'Backspace') && selected !== null) { ev.preventDefault(); removeSelected(); }
    if (ev.key === 'Escape') { if (pending) { pending = null; draw(); } else if (tool) setTool(tool); }
  });

  saveBtn.addEventListener('click', function () {
    saveBtn.disabled = true; say('Saving…');
    var body = { items: items.map(function (g) { var o = { t: g.t, u: geo ? 'g' : 'mm', p: g.p.map(toSaved) }; if (g.t === 'text') o.s = g.s; return o; }), hidden: hidden };
    fetch(bar.getAttribute('data-save'), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': bar.getAttribute('data-csrf') }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (res) {
        if (!res.ok) throw new Error((res.j && res.j.message) || 'Not saved.');
        dirty = false; say('Saved.');
      })
      .catch(function (e) { saveBtn.disabled = false; say(e.message || 'Not saved. Try again.'); });
  });
  // Changing the scale reloads the page: keep unsaved graphics from being lost without a word.
  window.addEventListener('beforeunload', function (ev) { if (dirty) { ev.preventDefault(); ev.returnValue = ''; } });
  applyHidden(); draw(); last = snap();
});
</script>
@endif
