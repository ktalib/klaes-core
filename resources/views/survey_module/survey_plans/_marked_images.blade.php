{{-- The checking unit's marked plan (CR 201102026 items 1d, 1e): each marked page as a picture that opens large on
     the page, not only as a download. Used on Stage 1 and Stage 3 (KLAES and the KN-MLPP-SG portal) and by the Files tab.
     $miFiles: the correction files (SurveyPlanFile). $fileUrl: fn ($file) => its address. $miTitle: optional heading. --}}
@php
  $miFiles = collect($miFiles ?? []);
  $miIsImg = fn ($f) => str_starts_with((string) $f->file_mime, 'image/') || preg_match('/\.(jpe?g|png|gif|webp)$/i', (string) $f->file_name);
@endphp
@once
<style>
  .mi-grid { display: flex; flex-wrap: wrap; gap: 8px; }
  .mi-thumb { position: relative; display: block; width: 116px; height: 84px; border: 1.5px solid #d1d5db; border-radius: 8px; overflow: hidden; background: #f8fafc; cursor: zoom-in; padding: 0; }
  .mi-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .mi-thumb span { position: absolute; left: 0; right: 0; bottom: 0; padding: 2px 6px; font-size: 11px; font-weight: 600; color: #fff; background: rgba(15, 23, 42, .72); text-align: left; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .mi-thumb:hover, .mi-thumb:focus-visible { border-color: #0f766e; box-shadow: 0 0 0 2px rgba(15, 118, 110, .25); outline: none; }
  .mi-file { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border: 1.5px solid #d1d5db; border-radius: 8px; font-size: 13px; font-weight: 600; color: #0f766e; text-decoration: none; background: #fff; }
  .mi-box { position: fixed; inset: 0; z-index: 100000; display: flex; flex-direction: column; background: rgba(15, 23, 42, .92); }
  .mi-box[hidden] { display: none; }
  .mi-bar { display: flex; align-items: center; gap: 8px; padding: 10px 14px; color: #fff; font-size: 14px; }
  .mi-bar b { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .mi-bar button, .mi-bar a { border: 1px solid rgba(255, 255, 255, .35); background: rgba(255, 255, 255, .08); color: #fff; border-radius: 6px; padding: 6px 10px; font-size: 13px; cursor: pointer; text-decoration: none; }
  .mi-stage { flex: 1; overflow: auto; display: flex; align-items: flex-start; justify-content: center; padding: 0 14px 14px; }
  .mi-stage img { max-width: 100%; height: auto; background: #fff; box-shadow: 0 8px 30px rgba(0, 0, 0, .5); }
  .mi-stage.zoom img { max-width: none; }
</style>
<div class="mi-box" id="miBox" hidden role="dialog" aria-modal="true" aria-label="Marked plan">
  <div class="mi-bar"><b id="miName"></b>
    <button type="button" id="miPrev" aria-label="Previous page">&#8249; Prev</button>
    <span id="miPos"></span>
    <button type="button" id="miNext" aria-label="Next page">Next &#8250;</button>
    <button type="button" id="miZoom">Actual size</button>
    <a id="miDl" href="#" target="_blank" rel="noopener">Download</a>
    <button type="button" id="miClose" aria-label="Close">&#10005; Close</button></div>
  <div class="mi-stage" id="miStage"><img id="miImg" alt="Marked plan"></div>
</div>
<script>
  (function () {
    var box = document.getElementById('miBox'), list = [], at = 0;
    if (box.parentElement !== document.body) document.body.appendChild(box);
    function show(i) {
      at = (i + list.length) % list.length;
      var it = list[at];
      document.getElementById('miImg').src = it.src;
      document.getElementById('miName').textContent = it.name;
      document.getElementById('miDl').href = it.src;
      document.getElementById('miPos').textContent = list.length > 1 ? (at + 1) + ' of ' + list.length : '';
      ['miPrev', 'miNext'].forEach(function (id) { document.getElementById(id).hidden = list.length < 2; });
    }
    function close() { box.hidden = true; document.getElementById('miStage').classList.remove('zoom'); document.getElementById('miImg').removeAttribute('src'); }
    document.addEventListener('click', function (e) {
      var t = e.target.closest('[data-mi-open]');
      if (!t) return;
      e.preventDefault();
      var group = t.getAttribute('data-mi-open');
      list = Array.prototype.map.call(document.querySelectorAll('[data-mi-src][data-mi-group="' + group + '"]'), function (el) { return { src: el.getAttribute('data-mi-src'), name: el.getAttribute('data-mi-name') }; })
        .filter(function (it, i, all) { return all.findIndex(function (o) { return o.src === it.src; }) === i; });
      if (!list.length) return;
      var want = t.getAttribute('data-mi-src');
      show(Math.max(0, list.findIndex(function (it) { return it.src === want; })));
      box.hidden = false;
    });
    document.getElementById('miClose').onclick = close;
    document.getElementById('miPrev').onclick = function () { show(at - 1); };
    document.getElementById('miNext').onclick = function () { show(at + 1); };
    document.getElementById('miZoom').onclick = function () { var s = document.getElementById('miStage'); s.classList.toggle('zoom'); this.textContent = s.classList.contains('zoom') ? 'Fit to screen' : 'Actual size'; };
    box.addEventListener('click', function (e) { if (e.target === box || e.target.id === 'miStage') close(); });
    document.addEventListener('keydown', function (e) {
      if (box.hidden) return;
      if (e.key === 'Escape') close();
      if (e.key === 'ArrowLeft') show(at - 1);
      if (e.key === 'ArrowRight') show(at + 1);
    });
  })();
</script>
@endonce
@if ($miFiles->isNotEmpty())
  @if (! empty($miTitle))<div style="font-size:13px;font-weight:700;color:#374151;">{{ $miTitle }}</div>@endif
  <div class="mi-grid">
    @foreach ($miFiles as $f)
      @if ($miIsImg($f))
        <button type="button" class="mi-thumb" data-mi-open="marked" data-mi-group="marked" data-mi-src="{{ $fileUrl($f) }}" data-mi-name="{{ $f->file_name ?: 'Marked page ' . $loop->iteration }}" title="Open the marked page: {{ $f->file_name }}">
          <img src="{{ $fileUrl($f) }}" alt="Marked page {{ $loop->iteration }}" loading="lazy"><span>&#128269; Page {{ $loop->iteration }}</span></button>
      @else
        <a class="mi-file" href="{{ $fileUrl($f) }}" target="_blank" rel="noopener" title="Open the marked copy">&#128196; {{ $f->file_name ?: 'Marked copy' }}</a>
      @endif
    @endforeach
  </div>
@endif
