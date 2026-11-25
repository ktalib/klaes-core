/*
 | Survey Plan Check card (CR 11112026-2 item 8; user, 2026-11-12). From the approved prototype
 | /maps/survey-plan-check.html. Markup: resources/views/survey_module/survey_plans/_plan_check(.blade.php|_export).
 | 1 coordinate system · 2 one reference coordinate (drives the map) · 3 map · 4 other beacons in order of the traverse,
 | by X / Y or by bearing and distance from X1 (2026-11-13)
 | (joined, polygon) · export. Upload mode submits coord_system and beacons[0][...]; check mode saves nothing.
 | Digital mode (Digital Plotting, Recording 5 2026-11-16): no reference section; every plotted beacon is submitted.
 | Starts on window load: jQuery and select2 load at the foot of both layouts.
 */
window.addEventListener('load', function () {
  'use strict';
  const root = document.getElementById('spc');
  if (!root || root.dataset.ready) return;
  root.dataset.ready = '1';
  const $ = id => document.getElementById('spc-' + id);
  const jq = window.jQuery;
  const MODE = root.dataset.mode || 'upload', SEARCH = root.dataset.search || '';
  let PREFILL = null;
  try { PREFILL = JSON.parse(root.dataset.prefill || 'null'); } catch (e) { PREFILL = null; }

  /* ---------- coordinate systems ---------- */
  // NTM belts (EPSG 26391-26393) and UTM 32N on WGS 84. Minna / UTM 32N (26332) is how the Beacon Register is
  // stored; it is converted, never offered.
  const MINNA = '+a=6378249.145 +rf=293.465 +towgs84=-92,-93,122,0,0,0,0 +units=m +no_defs';   // Clarke 1880 (RGS), as ArcMap
  proj4.defs('EPSG:26391', '+proj=tmerc +lat_0=4 +lon_0=4.5 +k=0.99975 +x_0=230738.26 +y_0=0 ' + MINNA);
  proj4.defs('EPSG:26392', '+proj=tmerc +lat_0=4 +lon_0=8.5 +k=0.99975 +x_0=670553.98 +y_0=0 ' + MINNA);
  proj4.defs('EPSG:26393', '+proj=tmerc +lat_0=4 +lon_0=12.5 +k=0.99975 +x_0=1110369.7 +y_0=0 ' + MINNA);
  // Minna / UTM Zone 32N, as the surveyor's ArcMap gives it: Clarke 1880 (RGS), a 6378249.145, 1/f 293.465.
  proj4.defs('EPSG:26332', '+proj=utm +zone=32 +a=6378249.145 +rf=293.465 +towgs84=-92,-93,122,0,0,0,0 +units=m +no_defs');
  proj4.defs('EPSG:32632', '+proj=utm +zone=32 +datum=WGS84 +units=m +no_defs');
  const GRID_NAME = { 26332: 'Minna / UTM Zone 32N (EPSG:26332)', 26391: 'NTM West Belt, Minna (EPSG:26391)', 26392: 'NTM Mid Belt, Minna (EPSG:26392)', 26393: 'NTM East Belt, Minna (EPSG:26393)', 32632: 'UTM 32N, WGS 84 (EPSG:32632)' };
  // Minna / UTM 32N is option 1 and the default (user's surveyor, 2026-11-13).
  const gridCode = () => $('sysMinna').checked ? '26332' : $('sysUtm').checked ? '32632' : (root.querySelector('input[name=spc_belt]:checked') || {}).value || '26392';
  const KANO = { s: 10.3, n: 12.9, w: 7.6, e: 9.5 };
  const inKano = ([lon, lat]) => lat >= KANO.s && lat <= KANO.n && lon >= KANO.w && lon <= KANO.e;
  const toLL = (code, x, y) => proj4('EPSG:' + code, 'EPSG:4326', [x, y]);
  const toXY = (code, lon, lat) => proj4('EPSG:4326', 'EPSG:' + code, [lon, lat]);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const key = s => String(s ?? '').toUpperCase().replace(/\s+/g, '');
  const fmt = (n, d = 3) => Number(n).toLocaleString('en-GB', { minimumFractionDigits: d, maximumFractionDigits: d });
  function metres(a, b) {
    const r = Math.PI / 180, lat = (a[1] + b[1]) / 2 * r;
    return Math.hypot((b[0] - a[0]) * r * Math.cos(lat) * 6378137, (b[1] - a[1]) * r * 6378137);
  }
  function areaOf(ring, code = gridCode()) {
    const p = ring.map(c => toXY(code, c[0], c[1]));
    return Math.abs(p.reduce((s, a, i) => { const b = p[(i + 1) % p.length]; return s + a[0] * b[1] - b[0] * a[1]; }, 0) / 2);
  }
  const lengthOf = coords => coords.slice(1).reduce((s, c, i) => s + metres(coords[i], c), 0);
  function bearing(a, b) {   // grid bearing, D° M' S"
    let d = Math.atan2(b.x - a.x, b.y - a.y) * 180 / Math.PI; if (d < 0) d += 360;
    let deg = Math.floor(d), m = Math.floor((d - deg) * 60), s = Math.round(((d - deg) * 60 - m) * 60);
    if (s === 60) { s = 0; m++; } if (m === 60) { m = 0; deg++; }
    return `${deg}° ${String(m).padStart(2, '0')}' ${String(s).padStart(2, '0')}"`;
  }
  const median = a => { const s = [...a].sort((p, q) => p - q), m = s.length >> 1; return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2; };

  /* ---------- map ---------- */
  const protocol = new pmtiles.Protocol();
  maplibregl.addProtocol('pmtiles', protocol.tile);
  const empty = { type: 'FeatureCollection', features: [] };
  // Metres on the ground as pixels on the screen at a zoom (Kano's latitude, 512-pixel tiles): the access road keeps its
  // real width as the map zooms.
  const PX_PER_M = z => 512 * Math.pow(2, z) / (40075016.686 * Math.cos(12 * Math.PI / 180));
  const ROAD_Z = [8, 10, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24];
  // An access road's own settings (Road properties): its label, width on the ground, where the label goes and how far.
  const ROAD_DEF = { label: 'ACCESS ROAD', width: 10, pos: 'centre', offset: 0, size: 11, color: '#111827' };
  const OUR = ['register', 'register-label', 'links', 'poly-fill', 'sv-line', 'sides', 'sv', 'sv-label', 'ref', 'ref-label',
    'drawn-fill', 'drawn-line', 'drawn-point', 'drawn-label', 'drawn-road-bed', 'drawn-road', 'drawn-road-label', 'draft-line', 'draft-point', 'snap', 'plain', 'grid-halo', 'grid-line',
    'dims', 'gfx-fill', 'gfx-outline', 'gfx-line', 'gfx-pt', 'gfx-text', 'gtext', 'sel-line', 'sel-pt'];
  let map = null, mapReady = false;
  // Kano imagery held on our own server (F:\GIS Data), cut into tiles by resources/gis/make_tiles.py (Kunle, 2026-11-15).
  // Each is its own layer in the Layers panel, above the online basemap and under everything else; off at first.
  const IMAGERY = [
    { key: 'kano05', name: 'Kano imagery 0.5 m', note: 'Central Kano, about 15 x 13 km', dir: '/tiles/kano-imagery' },
    { key: 'ortho7', name: 'Kano Metro orthophoto 7 cm', note: 'Sharada and around, about 6 x 6.5 km', dir: '/tiles/kano-metro-ortho' },
  ];
  const IMG_ON = {}, IMG_INFO = {};
  // Each set's tiles.json gives its area and zooms; a set not made yet is listed as not available.
  const imageryReady = Promise.all(IMAGERY.map(i => fetch(i.dir + '/tiles.json', { cache: 'no-cache' })
    .then(r => (r.ok ? r.json() : null)).catch(() => null).then(j => { IMG_INFO[i.key] = j; })));

  async function initMap() {
    const style = await fetch('/maps/style-light.json').then(r => r.json());
    if (style.sprite?.startsWith('/')) style.sprite = location.origin + style.sprite;
    if (style.glyphs?.startsWith('/')) style.glyphs = location.origin + style.glyphs;
    Object.values(style.sources).forEach(s => { if (s.attribution) s.attribution = s.attribution.replace(/Â©/g, '©'); });
    map = new maplibregl.Map({ container: 'spc-map', style, center: [8.52, 12.0], zoom: 10, maxBounds: [[6.9, 9.6], [10.2, 13.6]], attributionControl: false });
    map.addControl(new maplibregl.NavigationControl(), 'top-right');
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-right');
    map.once('idle', () => root.querySelectorAll('.maplibregl-ctrl-attrib.maplibregl-compact-show').forEach(el => { el.classList.remove('maplibregl-compact-show'); el.removeAttribute('open'); }));
    map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }));
    // The card can open hidden (a pop-up); keep the map sized to its box.
    if (window.ResizeObserver) new ResizeObserver(() => map && map.resize()).observe($('map'));
    map.on('load', () => {
      map.addSource('satellite', { type: 'raster', tiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'], tileSize: 256, maxzoom: 19, attribution: 'Imagery &copy; Esri, Maxar, Earthstar Geographics' });
      const firstLabel = map.getStyle().layers.find(l => l.type === 'symbol')?.id;
      map.addLayer({ id: 'satellite', type: 'raster', source: 'satellite' }, firstLabel);
      ['register', 'ref', 'sv', 'svline', 'poly', 'sides', 'links', 'drawn', 'roadtext', 'draft', 'snap', 'grid', 'dims', 'gfx', 'sel'].forEach(id => map.addSource(id, { type: 'geojson', data: empty }));
      // Plain backdrop + coordinate grid for plotting without a basemap (Kunle, 2026-11-14).
      map.addLayer({ id: 'plain', type: 'background', layout: { visibility: 'none' }, paint: { 'background-color': '#f8fafc' } }, map.getStyle().layers[0]?.id);
      map.addLayer({ id: 'grid-halo', type: 'line', source: 'grid', paint: { 'line-color': '#fff', 'line-width': 3.4, 'line-opacity': 0.85 } });
      map.addLayer({ id: 'grid-line', type: 'line', source: 'grid', paint: { 'line-color': '#1e293b', 'line-width': 1.2 } });
      map.addLayer({ id: 'register', type: 'circle', source: 'register', paint: {
        'circle-color': ['match', ['get', 'kind'], 'C', '#7c3aed', '#2563eb'],
        'circle-radius': ['interpolate', ['linear'], ['zoom'], 10, 2.5, 16, 6], 'circle-stroke-color': '#fff', 'circle-stroke-width': 1 } });
      map.addLayer({ id: 'register-label', type: 'symbol', source: 'register', minzoom: 16, layout: {
        'text-field': ['get', 'beacon'], 'text-font': ['Noto Sans Regular'], 'text-size': 11, 'text-offset': [0, 1.1], 'text-anchor': 'top' },
        paint: { 'text-color': '#fff', 'text-halo-color': '#1e3a8a', 'text-halo-width': 1.5 } });
      map.addLayer({ id: 'links', type: 'line', source: 'links', paint: { 'line-color': '#dc2626', 'line-width': 2, 'line-dasharray': [2, 1] } });
      map.addLayer({ id: 'poly-fill', type: 'fill', source: 'poly', paint: { 'fill-color': '#06b6d4', 'fill-opacity': 0.18 } });
      map.addLayer({ id: 'sv-line', type: 'line', source: 'svline', paint: { 'line-color': '#22d3ee', 'line-width': 3 } });
      map.addLayer({ id: 'sides', type: 'symbol', source: 'sides', layout: { 'text-field': ['get', 'label'], 'text-font': ['Noto Sans Medium'], 'text-size': 11 },
        paint: { 'text-color': '#fff', 'text-halo-color': '#0e7490', 'text-halo-width': 1.6 } });
      map.addLayer({ id: 'sv', type: 'circle', source: 'sv', paint: { 'circle-color': '#0891b2', 'circle-radius': 6, 'circle-stroke-color': '#fff', 'circle-stroke-width': 2 } });
      map.addLayer({ id: 'sv-label', type: 'symbol', source: 'sv', layout: { 'text-field': ['get', 'label'], 'text-font': ['Noto Sans Medium'], 'text-size': 12, 'text-offset': [0, -1.2], 'text-anchor': 'bottom', 'text-allow-overlap': true },
        paint: { 'text-color': '#fff', 'text-halo-color': '#155e75', 'text-halo-width': 1.6 } });
      map.addLayer({ id: 'ref', type: 'circle', source: 'ref', paint: { 'circle-color': '#ea580c', 'circle-radius': 8, 'circle-stroke-color': '#fff', 'circle-stroke-width': 2.5 } });
      map.addLayer({ id: 'ref-label', type: 'symbol', source: 'ref', layout: { 'text-field': ['get', 'beacon'], 'text-font': ['Noto Sans Medium'], 'text-size': 12, 'text-offset': [0, 1.3], 'text-anchor': 'top', 'text-allow-overlap': true },
        paint: { 'text-color': '#fff', 'text-halo-color': '#9a3412', 'text-halo-width': 1.6 } });
      map.addLayer({ id: 'drawn-fill', type: 'fill', source: 'drawn', filter: ['==', ['geometry-type'], 'Polygon'], paint: { 'fill-color': '#16a34a', 'fill-opacity': 0.18 } });
      map.addLayer({ id: 'drawn-line', type: 'line', source: 'drawn', filter: ['all', ['!=', ['geometry-type'], 'Point'], ['!=', ['get', 'road'], true]], paint: { 'line-color': '#4ade80', 'line-width': 2.5 } });
      // Access road (Kunle, 2026-11-22): drawn along its middle, shown as double lines (its width on the ground, 10 m
      // unless changed) with ACCESS ROAD written between them, as on the Ministry's plans. Kunle, 2026-11-23: the
      // label sat ON the lines when zoomed out, so the gap never gets narrower than the label; the label can also go
      // above or below the road, a set distance from it (Road properties: click the road with Select).
      const roadW = ['coalesce', ['get', 'rw'], 10], roadSize = ['coalesce', ['get', 'rs'], 11];
      const roadGap = ['interpolate', ['exponential', 2], ['zoom'], ...ROAD_Z.flatMap(z => [z,
        ['max', ['*', roadW, PX_PER_M(z)], ['case', ['==', ['get', 'rp'], 'centre'], ['+', ['*', roadSize, 1.3], 4], 4]]])];
      map.addLayer({ id: 'drawn-road-bed', type: 'line', source: 'drawn', filter: ['==', ['get', 'road'], true], layout: { 'line-join': 'round' },
        paint: { 'line-color': '#fef3c7', 'line-opacity': 0.55, 'line-width': roadGap } });
      map.addLayer({ id: 'drawn-road', type: 'line', source: 'drawn', filter: ['==', ['get', 'road'], true], layout: { 'line-join': 'miter' },
        paint: { 'line-color': ['coalesce', ['get', 'rc'], '#111827'], 'line-width': 1.6, 'line-gap-width': roadGap } });
      // The label runs along its own line (roadtext): the road's middle, or beside it for above / below.
      map.addLayer({ id: 'drawn-road-label', type: 'symbol', source: 'roadtext',
        layout: { 'text-field': ['get', 'text'], 'text-font': ['Noto Sans Medium'], 'text-letter-spacing': 0.12, 'symbol-placement': 'line', 'symbol-spacing': 260,
          'text-max-angle': 35, 'text-keep-upright': true,
          // Between the lines it grows with the road as you zoom in (never past twice the size chosen).
          'text-size': ['interpolate', ['exponential', 2], ['zoom'], ...ROAD_Z.flatMap(z => [z,
            ['case', ['==', ['get', 'rp'], 'centre'], ['min', ['*', roadSize, 2], ['max', roadSize, ['*', roadW, PX_PER_M(z) * 0.42]]], roadSize]])],
          'text-offset': ['case', ['==', ['get', 'rp'], 'above'], ['literal', [0, -0.8]], ['==', ['get', 'rp'], 'below'], ['literal', [0, 0.8]], ['literal', [0, 0]]] },
        paint: { 'text-color': ['coalesce', ['get', 'tc'], '#111827'], 'text-halo-color': '#fff', 'text-halo-width': 1.4 } });
      map.addLayer({ id: 'drawn-point', type: 'circle', source: 'drawn', filter: ['==', ['geometry-type'], 'Point'], paint: { 'circle-color': '#16a34a', 'circle-radius': 6, 'circle-stroke-color': '#fff', 'circle-stroke-width': 2 } });
      map.addLayer({ id: 'drawn-label', type: 'symbol', source: 'drawn', filter: ['!=', ['get', 'road'], true], layout: { 'text-field': ['get', 'label'], 'text-font': ['Noto Sans Medium'], 'text-size': 12, 'text-offset': [0, -1.2], 'text-anchor': 'bottom', 'text-allow-overlap': true },
        paint: { 'text-color': '#fff', 'text-halo-color': '#166534', 'text-halo-width': 1.5 } });
      // Sizes (CR 201102026 item 1c): side lengths along each side and the area inside, growing with the scale.
      map.addLayer({ id: 'dims', type: 'symbol', source: 'dims', minzoom: 13, layout: { 'text-field': ['get', 'label'], 'text-font': ['Noto Sans Medium'],
        'text-size': ['interpolate', ['linear'], ['zoom'], 13, 8, 16, 11, 19, 15, 21, 18], 'text-rotate': ['get', 'rot'], 'text-rotation-alignment': 'map',
        'text-offset': ['case', ['==', ['get', 't'], 'side'], ['literal', [0, -0.75]], ['literal', [0, 0]]], 'text-allow-overlap': true },
        paint: { 'text-color': ['case', ['==', ['get', 't'], 'area'], '#b91c1c', '#7f1d1d'], 'text-halo-color': '#fff', 'text-halo-width': 1.6 } });
      // Map Graphics (CR 201102026 item 1g): cosmetic text, arrows, boxes and north arrows, sized to the map scale.
      // Each graphic's own colours and widths (its Properties, 2026-11-23): fc fill, lc line, lw width, ms marker size.
      map.addLayer({ id: 'gfx-fill', type: 'fill', source: 'gfx', filter: ['==', ['geometry-type'], 'Polygon'], paint: { 'fill-color': ['coalesce', ['get', 'fc'], ['get', 'fill'], 'rgba(0,0,0,0)'] } });
      // A polygon graphic's outline and a line graphic are separate layers (Graphic polygons / Graphic lines in the ToC).
      map.addLayer({ id: 'gfx-outline', type: 'line', source: 'gfx', filter: ['==', ['geometry-type'], 'Polygon'], layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': ['coalesce', ['get', 'lc'], '#111827'], 'line-width': ['coalesce', ['get', 'lw'], 2] } });
      map.addLayer({ id: 'gfx-line', type: 'line', source: 'gfx', filter: ['==', ['geometry-type'], 'LineString'], layout: { 'line-join': 'round', 'line-cap': 'round' },
        paint: { 'line-color': ['coalesce', ['get', 'lc'], '#111827'], 'line-width': ['coalesce', ['get', 'lw'], 2] } });
      map.addLayer({ id: 'gfx-pt', type: 'circle', source: 'gfx', filter: ['==', ['get', 'gt'], 'marker'],
        paint: { 'circle-color': ['coalesce', ['get', 'lc'], '#111827'], 'circle-radius': ['coalesce', ['get', 'ms'], 6], 'circle-stroke-color': '#fff', 'circle-stroke-width': 1.5 } });
      // Size doubles with each zoom level from the size it was placed at; MapLibre refuses 255 px and over, so each stop is capped.
      const scaled = base => ['interpolate', ['exponential', 2], ['zoom'], ...[...Array(13).keys()].flatMap(i => [i * 2, ['min', 240, ['*', base, ['^', 2, ['-', i * 2, ['get', 'z0']]]]]])];
      // gfx-text: the N of a north arrow; gtext: the Text graphics (their own layer, Map Annotations: Kunle 2026-11-23/24).
      map.addLayer({ id: 'gfx-text', type: 'symbol', source: 'gfx', filter: ['all', ['==', ['geometry-type'], 'Point'], ['!=', ['get', 'gt'], 'text'], ['!=', ['get', 'gt'], 'marker']], layout: { 'text-field': ['get', 'text'], 'text-font': ['Noto Sans Medium'],
        'text-size': scaled(['get', 'size']), 'text-allow-overlap': true, 'text-ignore-placement': true },
        paint: { 'text-color': '#111827', 'text-halo-color': '#fff', 'text-halo-width': 1.5 } });
      map.addLayer({ id: 'gtext', type: 'symbol', source: 'gfx', filter: ['==', ['get', 'gt'], 'text'], layout: { 'text-field': ['get', 'text'],
        'text-font': ['case', ['==', ['get', 'fs'], 'italic'], ['literal', ['Noto Sans Italic']], ['==', ['get', 'fs'], 'regular'], ['literal', ['Noto Sans Regular']], ['literal', ['Noto Sans Medium']]],
        'text-size': scaled(['get', 'size']), 'text-rotate': ['coalesce', ['get', 'rot'], 0], 'text-rotation-alignment': 'map', 'text-justify': ['coalesce', ['get', 'al'], 'center'],
        'text-letter-spacing': ['coalesce', ['get', 'ls'], 0], 'text-allow-overlap': true, 'text-ignore-placement': true },
        paint: { 'text-color': ['coalesce', ['get', 'tc'], '#111827'], 'text-halo-color': '#fff', 'text-halo-width': ['coalesce', ['get', 'hw'], 1.5] } });
      map.addLayer({ id: 'sel-line', type: 'line', source: 'sel', filter: ['!=', ['geometry-type'], 'Point'], paint: { 'line-color': '#00e5ff', 'line-width': 4, 'line-dasharray': [1.5, 1] } });
      map.addLayer({ id: 'sel-pt', type: 'circle', source: 'sel', filter: ['==', ['geometry-type'], 'Point'], paint: { 'circle-radius': 11, 'circle-color': 'rgba(0,0,0,0)', 'circle-stroke-color': '#00e5ff', 'circle-stroke-width': 3 } });
      map.addLayer({ id: 'draft-line', type: 'line', source: 'draft', filter: ['!=', ['geometry-type'], 'Point'], paint: { 'line-color': '#facc15', 'line-width': 2, 'line-dasharray': [2, 1.5] } });
      map.addLayer({ id: 'draft-point', type: 'circle', source: 'draft', filter: ['==', ['geometry-type'], 'Point'], paint: { 'circle-color': '#facc15', 'circle-radius': 4, 'circle-stroke-color': '#111', 'circle-stroke-width': 1 } });
      map.addLayer({ id: 'snap', type: 'circle', source: 'snap', paint: { 'circle-radius': 9, 'circle-color': 'rgba(0,0,0,0)', 'circle-stroke-width': 2.5,
        'circle-stroke-color': ['match', ['get', 'kind'], 'edge', '#facc15', '#22c55e'] } });
      setMode('satellite');
      ['register', 'ref', 'sv', 'drawn-point'].forEach(layer => {
        map.on('click', layer, e => { if (!tool) popup(e.features[0], e.lngLat); });
        map.on('mouseenter', layer, () => { if (!tool) map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', layer, () => { if (!tool) map.getCanvas().style.cursor = ''; });
      });
      mapReady = true;
      imageryReady.then(() => { addImagery(); renderToc(); });
      addGis();
      tocApply();
      flInit();
      map.on('moveend', drawGrid); map.on('resize', drawGrid);
      // The cursor's X / Y in the chosen system, as ArcMap shows them (Recording 5, 2026-11-16).
      const xy = document.createElement('div'); xy.className = 'spc-xy'; xy.setAttribute('aria-live', 'off');
      xy.innerHTML = '<i class="fas fa-crosshairs"></i> <span>Move over the map for X / Y</span>';
      $('map').appendChild(xy);
      map.on('mousemove', e => { const [x, y] = toXY(gridCode(), e.lngLat.lng, e.lngLat.lat);
        xy.querySelector('span').innerHTML = `X <b>${fmt(x, 2)}</b> mE · Y <b>${fmt(y, 2)}</b> mN <em>${esc(GRID_NAME[gridCode()].replace(/ \(EPSG:\d+\)/, ''))}</em> · ${fmt(e.lngLat.lat, 6)}, ${fmt(e.lngLat.lng, 6)}`; });
      map.getCanvas().addEventListener('mouseleave', () => { xy.querySelector('span').textContent = 'Move over the map for X / Y'; });
      wireDrawing();
      loadRegister();
      refresh();
      const r0 = rowsOf(refBody)[0];
      if (r0) goTo(r0);
    });
  }
  let BASE = 'satellite';
  function setMode(m) {
    BASE = m;
    const sat = m === 'satellite', base = $('baseOn').checked;
    map.getStyle().layers.forEach(l => {
      if (OUR.includes(l.id) || l.id.startsWith('lyr') || l.id.startsWith('img-') || l.id.startsWith('gis-')) return;   // basemap layers only
      const vis = base && (l.id === 'satellite' ? sat : !(sat && l.type !== 'symbol'));
      map.setLayoutProperty(l.id, 'visibility', vis ? 'visible' : 'none');
    });
    map.setLayoutProperty('plain', 'visibility', base ? 'none' : 'visible');
    $('btn-street').classList.toggle('active', base && !sat);
    $('btn-satellite').classList.toggle('active', base && sat);
  }
  const pickBase = m => { if (!map) return; $('baseOn').checked = true; setMode(m); };
  $('btn-street').onclick = () => pickBase('street');
  $('btn-satellite').onclick = () => pickBase('satellite');
  // Basemap off = plain backdrop; the grid comes on with it so the plot stays georeferenced.
  $('baseOn').onchange = () => { if (!map || !mapReady) return; if (!$('baseOn').checked) $('gridOn').checked = true; setMode(BASE); drawGrid(); };
  $('gridOn').onchange = () => drawGrid();
  // Plan-sheet grid (user, 2026-11-14): crosses (+) at every 1/2/5 x 10^n metre intersection in the chosen system,
  // the mE / mN values in a border round the map, a north arrow and the on-screen scale as 1 : N.
  const gridEdge = document.createElement('div'), north = document.createElement('div');
  gridEdge.className = 'spc-gridedge'; north.className = 'spc-north';
  north.innerHTML = '<svg viewBox="0 0 24 34" width="20" height="28" aria-hidden="true"><path d="M12 1 20 27 12 22 4 27Z" fill="#0f172a"/><path d="M12 1 12 22 4 27Z" fill="#fff" stroke="#0f172a" stroke-width="1.2"/></svg><b>N</b><span></span>';
  document.getElementById('spc-map').append(gridEdge, north);
  function drawGrid() {
    if (!map || !mapReady) return;
    const src = map.getSource('grid'), on = $('gridOn').checked;
    gridEdge.hidden = north.hidden = !on; map.getContainer().classList.toggle('spc-sheet', on);
    if (!on) return src.setData(empty);
    const code = gridCode(), b = map.getBounds(), W = map.getContainer().clientWidth, H = map.getContainer().clientHeight;
    const cs = [[b.getWest(), b.getSouth()], [b.getEast(), b.getSouth()], [b.getEast(), b.getNorth()], [b.getWest(), b.getNorth()]].map(c => toXY(code, c[0], c[1]));
    const x0 = Math.min(...cs.map(c => c[0])), x1 = Math.max(...cs.map(c => c[0])), y0 = Math.min(...cs.map(c => c[1])), y1 = Math.max(...cs.map(c => c[1]));
    const raw = Math.max(x1 - x0, y1 - y0) / 8, p = Math.pow(10, Math.floor(Math.log10(raw)));
    const step = Math.max(1, [1, 2, 5, 10].map(k => k * p).find(k => k >= raw)), arm = step * 0.07;
    const xs = [], ys = [], f = [], seg = (a, c) => f.push({ type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: [toLL(code, a[0], a[1]), toLL(code, c[0], c[1])] } });
    for (let i = Math.ceil(x0 / step); i * step <= x1; i++) xs.push(i * step);
    for (let i = Math.ceil(y0 / step); i * step <= y1; i++) ys.push(i * step);
    xs.forEach(x => ys.forEach(y => { seg([x - arm, y], [x + arm, y]); seg([x, y - arm], [x, y + arm]); }));
    src.setData({ type: 'FeatureCollection', features: f });
    // Border labels where each grid value meets the map edge.
    const ym = (y0 + y1) / 2, xm = (x0 + x1) / 2, lab = [];
    xs.forEach(x => { const q = map.project(toLL(code, x, ym)); if (q.x > 40 && q.x < W - 40) lab.push(`<span class="t" style="left:${q.x}px">${x} mE</span><span class="b" style="left:${q.x}px">${x} mE</span>`); });
    ys.forEach(y => { const q = map.project(toLL(code, xm, y)); if (q.y > 40 && q.y < H - 40) lab.push(`<span class="l" style="top:${q.y}px">${y} mN</span><span class="r" style="top:${q.y}px">${y} mN</span>`); });
    gridEdge.innerHTML = lab.join('');
    // Scale on this screen (96 dpi), rounded to 2 figures.
    const c = map.getCenter(), mpp = 40075016.686 * Math.cos(c.lat * Math.PI / 180) / (512 * Math.pow(2, map.getZoom()));
    const n = mpp / 0.00026458, r = Math.pow(10, Math.floor(Math.log10(n)) - 1);
    north.querySelector('span').textContent = '1 : ' + (Math.round(n / r) * r).toLocaleString('en');
  }
  function popup(f, at) {
    const p = f.properties;
    const what = { R: ' <span style="color:#ea580c">(reference)</span>', S: ' <span style="color:#0891b2">(other beacon)</span>', C: ' (control point)', D: ' <span style="color:#16a34a">(drawn)</span>' }[p.kind] || '';
    const html = `<b>${esc(p.beacon || p.name)}</b>${what}<br>`
      + (p.x !== undefined ? `X ${fmt(p.x)} · Y ${fmt(p.y)}${p.grid ? `<br><span style="color:#6b7280">${esc(p.grid)}</span>` : ''}<br>` : '')
      + `${fmt(p.lat, 7)}, ${fmt(p.lon, 7)}` + (p.plan_no ? `<br>Plan ${esc(p.plan_no)}` : '') + (p.district ? `<br>${esc(p.district)}` : '');
    new maplibregl.Popup({ maxWidth: '260px' }).setLngLat(at || f.geometry.coordinates).setHTML(html).addTo(map);
  }

  /* ---------- Beacon Register (map dots and X / Y) ---------- */
  let REG = [];
  const REG_BY = new Map();
  async function loadRegister() {
    const note = $('data-note');
    try {
      const data = await fetch('/maps/data/beacons.json', { cache: 'no-cache' }).then(r => r.json());
      REG = data.rows.map(([beacon, x, y, kind, plan_no, district, z]) => { const [lon, lat] = toLL('26332', x, y); return { beacon, kind, plan_no, district, z: z == null ? null : +z, lon, lat }; });
      REG.forEach(b => { if (!REG_BY.has(key(b.beacon))) REG_BY.set(key(b.beacon), b); });
      map.getSource('register').setData({ type: 'FeatureCollection', features: REG.map(b => ({ type: 'Feature', geometry: { type: 'Point', coordinates: [b.lon, b.lat] }, properties: b })) });
      note.textContent = `${REG.length.toLocaleString()} beacons in the Beacon Register on the map.`;
      allRows().forEach(tr => lookup(tr));
      refresh();
      const r0 = rowsOf(refBody)[0];
      if (r0) goTo(r0);
    } catch (e) { note.textContent = 'The Beacon Register could not be loaded on the map. Typed X / Y still work.'; }
  }
  const regXY = b => toXY(gridCode(), b.lon, b.lat);

  /* ---------- rows: one reference coordinate, then the other beacons ---------- */
  const refBody = $('refRows'), svBody = $('svRows');
  const rowsOf = body => [...body.children].filter(tr => tr._hint);
  const allRows = () => [...rowsOf(refBody), ...rowsOf(svBody)];
  function addRow(body, b = '', x = '', y = '', source = '', z = '') {
    const isRef = body === refBody, named = isRef && MODE === 'upload';
    const tr = document.createElement('tr');
    tr.innerHTML = `<td class="n"></td><td class="b"><select class="spc-b" aria-label="Beacon No." data-no-search></select>`
      + `<input type="text" class="spc-other" maxlength="60" placeholder="Specify the beacon number" aria-label="Specify the beacon number" hidden>`
      + (named ? '<input type="hidden" class="spc-bno" name="beacons[0][beacon_no]"><input type="hidden" class="spc-src" name="beacons[0][source]">' : '') + `</td>`
      + `<td><input type="text" class="spc-x" inputmode="decimal" maxlength="40" aria-label="X (Easting)"${named ? ' name="beacons[0][x]"' : ''}></td>`
      + `<td><input type="text" class="spc-y" inputmode="decimal" maxlength="40" aria-label="Y (Northing)"${named ? ' name="beacons[0][y]"' : ''}></td>`
      // Z (height) straight after Y, optional (user, 2026-11-22/23); a Beacon Register height fills it when blank.
      + `<td><input type="text" class="spc-z" inputmode="decimal" maxlength="40" placeholder="optional" aria-label="Z (Height), optional"${named ? ' name="beacons[0][z]"' : ''}></td>`
      + `<td class="act"><button type="button" class="spc-go" title="Go to point"><i class="fas fa-location-crosshairs"></i> Go to point</button>`
      + (isRef ? `<button type="button" class="spc-ib spc-del" aria-label="Clear" title="Clear"><i class="fas fa-xmark"></i></button></td>`
        : `<button type="button" class="spc-ib spc-up" aria-label="Move up" title="Move up"><i class="fas fa-arrow-up"></i></button><button type="button" class="spc-ib spc-down" aria-label="Move down" title="Move down"><i class="fas fa-arrow-down"></i></button>`
        + `<button type="button" class="spc-ib spc-del" aria-label="Remove" title="Remove"><i class="fas fa-xmark"></i></button></td>`);
    const hint = document.createElement('tr'); hint.className = 'hint';
    hint.innerHTML = `<td></td><td colspan="5"></td>`;
    tr._hint = hint;
    const bIn = tr.querySelector('.spc-b'), xIn = tr.querySelector('.spc-x'), yIn = tr.querySelector('.spc-y');
    if (b) bIn.appendChild(new Option(b, b, true, true));
    tr._lastB = b; tr._src = source || '';
    // Other (specify): the typed beacon number (rule 6: one "Other" with a required specify box).
    const oIn = tr.querySelector('.spc-other');
    oIn.addEventListener('change', () => { oIn.value = oIn.value.trim().toUpperCase(); lookup(tr); syncSource(tr); refresh(); goTo(tr); });
    oIn.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); oIn.dispatchEvent(new Event('change')); } });
    xIn.value = x; yIn.value = y;
    const zIn = tr.querySelector('.spc-z'); zIn.value = z ?? '';
    zIn.addEventListener('input', () => { tr.dataset.zauto = ''; });
    zIn.addEventListener('change', refresh);
    [xIn, yIn].forEach(i => {
      i.addEventListener('input', () => { tr.dataset.auto = ''; });
      i.addEventListener('change', refresh);
      i.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); refresh(); goTo(tr); } });
    });
    tr.querySelector('.spc-del').onclick = () => { if (isRef) { setRef(); return; } jq(bIn).select2('destroy'); tr.remove(); hint.remove(); number(); refresh(); };
    tr.querySelector('.spc-go').onclick = () => { lookup(tr); refresh(); goTo(tr); };
    if (!isRef) {
      tr.querySelector('.spc-up').onclick = () => { const p = tr.previousElementSibling?.previousElementSibling; if (p) { body.insertBefore(tr, p); body.insertBefore(hint, p); number(); refresh(); } };
      tr.querySelector('.spc-down').onclick = () => { const n = hint.nextElementSibling; if (n) { const after = n._hint; body.insertBefore(n, tr); body.insertBefore(after, tr); number(); refresh(); } };
    }
    body.appendChild(tr); body.appendChild(hint); number();
    beaconPicker(tr, bIn);
    if (b) lookup(tr);
    syncSource(tr);
    return tr;
  }
  function number() {
    rowsOf(refBody).forEach(tr => tr.querySelector('.n').textContent = 'R');
    // Digital Plotting: point 1 (X1) is the reference, labelled so (user, 2026-11-16).
    rowsOf(svBody).forEach((tr, i) => tr.querySelector('.n').innerHTML = (i + 1) + (MODE === 'digital' && i === 0 ? '<div class="spc-reftag">Reference</div>' : ''));
  }
  function syncSource(tr) {
    const s = tr.querySelector('.spc-src'), n = tr.querySelector('.spc-bno');
    if (n) n.value = beaconOf(tr);
    if (s) s.value = isOther(tr) ? 'typed' : (tr._reg || tr._src === 'captured' ? 'captured' : (tr._src === 'extant' ? 'extant' : 'typed'));
  }
  const OTHER = '__other';
  const isOther = tr => tr.querySelector('.spc-b').value === OTHER;
  // The row's beacon number: the listed one, or what was typed under Other (specify).
  const beaconOf = tr => isOther(tr) ? tr.querySelector('.spc-other').value.trim().toUpperCase() : tr.querySelector('.spc-b').value.trim();
  function showOther(tr, on) {
    const o = tr.querySelector('.spc-other');
    o.hidden = !on; o.required = on && MODE === 'upload' && tr.parentElement === refBody;
    if (!on) o.value = ''; else setTimeout(() => o.focus(), 0);
  }
  // Beacon No.: KLAES's beacon search (Beacon Register, then the Extant Beacons list), and one "Other (specify)"
  // at the foot of every list (user, 2026-11-12) that opens a box for a number that is not listed.
  function beaconPicker(tr, sel) {
    jq(sel).select2({
      width: '100%', placeholder: 'Search beacon, e.g. A0876A', allowClear: true,
      dropdownParent: jq(root.closest('.sv-modal, .sv-modal-dialog') || document.body),
      templateResult: d => d.loading ? d.text : d.id === OTHER ? jq('<span class="spc-new">').text('Other (specify)')
        : jq('<span>').append(jq('<b>').text(d.text), d.note ? jq('<span class="spc-dist">').text(' \u00b7 ' + d.note) : ''),
      templateSelection: d => d.id === OTHER ? 'Other (specify)' : d.text,
      minimumInputLength: 0,
      ajax: { url: SEARCH, dataType: 'json', delay: 200, data: p => ({ q: p.term || '' }),
        processResults: res => ({ results: (res.data || []).map(b => ({ id: b.beacon_no, text: b.beacon_no, x: b.x, y: b.y, source: b.source,
          note: b.source === 'extant' ? 'Extant Beacons list' : b.source === 'plan' ? 'Survey plan' : (b.x ? 'Beacon Register' : 'captured') })).concat([{ id: OTHER, text: 'Other (specify)' }]) }) },
    // select2 4.1 does not always put the cursor in its search box (inside a pop-up): put it there.
    }).on('select2:open', () => setTimeout(() => { const f = document.querySelector('.select2-container--open .select2-search__field'); if (f) f.focus(); }, 0))
      .on('select2:select', e => { const d = e.params.data || {}; tr._pick = d; tr._src = d.id === OTHER ? 'typed' : (d.source || ''); })
      .on('change select2:select select2:clear', () => setTimeout(() => {
        const v = sel.value; if (v === tr._lastB) return; tr._lastB = v;
        if (!v) { tr._pick = null; tr._src = ''; }
        showOther(tr, v === OTHER);
        lookup(tr); syncSource(tr); refresh(); goTo(tr);
      }, 0));
  }
  // A register beacon fills its X / Y in the chosen system (only when blank, or filled by us before).
  function lookup(tr) {
    const no = beaconOf(tr);
    const b = no ? REG_BY.get(key(no)) : null;
    const xIn = tr.querySelector('.spc-x'), yIn = tr.querySelector('.spc-y');
    tr._reg = b || null;
    const zIn = tr.querySelector('.spc-z'), regZ = b && b.z != null ? String(b.z) : '';
    if (tr.dataset.zauto === '1' || !zIn.value.trim()) { zIn.value = regZ; tr.dataset.zauto = regZ ? '1' : ''; }
    if (!no && tr.dataset.auto === '1') { xIn.value = ''; yIn.value = ''; tr.dataset.auto = ''; }
    const blank = tr.dataset.auto === '1' || (!xIn.value.trim() && !yIn.value.trim());
    if (!blank) return;
    let ll = null;
    if (b) ll = [b.lon, b.lat];
    else if (tr._pick && tr._pick.x && tr._pick.y && key(tr._pick.id) === key(no)) ll = toLL('26332', +tr._pick.x, +tr._pick.y);   // register X / Y from the search
    if (ll) {
      const [x, y] = toXY(gridCode(), ll[0], ll[1]); xIn.value = x.toFixed(3); yIn.value = y.toFixed(3); tr.dataset.auto = '1'; tr._fromReg = ll;
    }
    else if (tr.dataset.auto === '1') { xIn.value = ''; yIn.value = ''; tr.dataset.auto = ''; }
  }

  /* ---------- evaluate rows ---------- */
  function evalRow(tr, code, tol, autofix) {
    const rawZ = tr.querySelector('.spc-z').value.replace(/[,\s]/g, '');
    const o = { tr, beacon: beaconOf(tr), z: rawZ !== '' ? rawZ : null, chips: [], bad: false, reg: tr._reg };
    if (rawZ !== '' && !isFinite(Number(rawZ))) { o.chips.push(['bad', 'Z (height) must be a number, or left blank']); o.bad = true; }
    const rawX = tr.querySelector('.spc-x').value.replace(/[,\s]/g, ''), rawY = tr.querySelector('.spc-y').value.replace(/[,\s]/g, '');
    o.empty = !o.beacon && !rawX && !rawY && !isOther(tr);
    if (o.empty) return o;
    if (isOther(tr) && !o.beacon) { o.chips.push(['warn', 'Other: type the beacon number, then its X and Y']); o.missing = true; return o; }
    const x = Number(rawX), y = Number(rawY);
    if (rawX === '' || rawY === '' || !isFinite(x) || !isFinite(y)) {
      o.chips.push(o.beacon && !o.reg ? ['warn', 'Not in the Beacon Register: type its X and Y'] : ['bad', 'X and Y must be numbers']);
      o.bad = !(o.beacon && !o.reg); o.missing = true; return o;
    }
    let ll = toLL(code, x, y), ux = x, uy = y;
    if (!inKano(ll)) {
      const sw = toLL(code, y, x);
      if (inKano(sw) && autofix) { ll = sw; ux = y; uy = x; o.chips.push(['warn', 'X and Y switched back']); }
      else if (inKano(sw)) { o.chips.push(['bad', 'X and Y look reversed']); o.bad = true; }
      else { o.chips.push(['bad', 'Outside Kano: check the coordinate system or the digits']); o.bad = true; }
    }
    Object.assign(o, { x: ux, y: uy, lon: ll[0], lat: ll[1] });
    if (o.reg && tr.dataset.auto !== '1') {
      o.dist = metres(ll, [o.reg.lon, o.reg.lat]);
      if (o.dist <= tol) o.chips.push(['ok', `Matches the Beacon Register (${fmt(o.dist, 2)} m)`]);
      else { o.chips.push(['bad', `${fmt(o.dist, 2)} m from its Beacon Register position`]); o.bad = true; }
    } else if (tr.dataset.auto === '1') o.chips.push(['ok', 'X / Y from the Beacon Register']);
    else if (o.beacon) o.chips.push(['info', tr._src === 'extant' ? 'From the Extant Beacons list' : 'Not in the Beacon Register']);
    return o;
  }

  let REFS = [], SV = [], POLY = false;
  function refresh() {
    const code = gridCode(), tol = Math.max(0.01, parseFloat($('tol').value) || 1), autofix = $('autofix').checked;
    $('coord').value = code;
    REFS = rowsOf(refBody).map(tr => evalRow(tr, code, tol, autofix));
    SV = rowsOf(svBody).map(tr => evalRow(tr, code, tol, autofix));
    const placed = list => list.filter(o => o.lon !== undefined && !o.bad);
    const ref = placed(REFS)[0] || null;
    const sv = placed(SV), all = ref ? [ref, ...sv] : sv;
    if (all.length >= 3) {   // a beacon far from the rest is a typing error, wherever it lands
      const mid = [median(all.map(o => o.lon)), median(all.map(o => o.lat))];
      sv.forEach(o => { if (metres([o.lon, o.lat], mid) > 2000) { o.chips.push(['bad', 'More than 2 km from the other beacons']); o.bad = true; } });
    }
    const svOk = placed(SV);
    if (POLY && svOk.length < 3) POLY = false;

    const side = (a, o, name) => `<span class="chip info">From ${esc(name)}: ${fmt(Math.hypot(o.x - a.x, o.y - a.y), 2)} m · ${bearing(a, o)}</span>`;
    [...REFS, ...SV].forEach(o => {
      const cell = o.tr._hint.lastElementChild;
      if (o.empty) { cell.innerHTML = ''; return; }
      const i = svOk.indexOf(o);
      const s = i > 0 ? side(svOk[i - 1], o, svOk[i - 1].beacon || 'point ' + i) : (i === 0 && ref ? side(ref, o, 'the reference ' + (ref.beacon || '')) : '');
      cell.innerHTML = o.chips.map(c => `<span class="chip ${c[0]}">${esc(c[1])}</span>`).join('') + s;
    });

    const r0 = REFS.find(o => !o.empty), v = $('refVerdict');
    if (!r0) v.hidden = true;
    else if (r0.bad) { v.hidden = false; v.className = 'spc-verdict bad'; v.innerHTML = `<b>Check the reference coordinate</b><span>${esc(r0.beacon || 'Reference')}: ${esc(r0.chips.filter(c => c[0] === 'bad').map(c => c[1]).join('; '))}</span>`; }
    else if (r0.dist !== undefined) { v.hidden = false; v.className = 'spc-verdict ok'; v.innerHTML = `<b>OK</b><span>The reference coordinate matches the Beacon Register within ${fmt(tol, 2)} m (${fmt(r0.dist, 2)} m).</span>`; }
    else if (r0.lon !== undefined) { v.hidden = false; v.className = 'spc-verdict warn'; v.innerHTML = `<b>Plotted</b><span>The reference coordinate is on the map. ${r0.tr.dataset.auto === '1' ? 'Its X / Y came from the Beacon Register.' : 'It is not in the Beacon Register on the map, so there is nothing to compare.'}</span>`; }
    else v.hidden = true;

    const st = $('svStats');
    if (svOk.length >= 2) {
      const sides = svOk.slice(1).map((o, i) => Math.hypot(o.x - svOk[i].x, o.y - svOk[i].y));
      if (POLY) sides.push(Math.hypot(svOk[0].x - svOk[svOk.length - 1].x, svOk[0].y - svOk[svOk.length - 1].y));
      const area = POLY ? Math.abs(svOk.reduce((s, o, i) => { const n = svOk[(i + 1) % svOk.length]; return s + o.x * n.y - n.x * o.y; }, 0) / 2) : 0;
      st.hidden = false;
      st.innerHTML = `<div class="spc-stat"><span>Points</span><b>${svOk.length}</b></div>`
        + `<div class="spc-stat"><span>${POLY ? 'Perimeter' : 'Length'}</span><b>${fmt(sides.reduce((a, b) => a + b, 0), 2)} m</b></div>`
        + (POLY ? `<div class="spc-stat"><span>Area</span><b>${fmt(area, 2)} m²</b></div><div class="spc-stat"><span>Hectares</span><b>${fmt(area / 10000, 4)} ha</b></div>`
                + `<div class="spc-stat"><span>Closing side</span><b>${fmt(sides[sides.length - 1], 2)} m</b></div>`
                : `<div class="spc-stat"><span>Polygon</span><b style="font-size:13px">Not closed yet</b></div>`);
      if (brgMode() && TRAV) st.innerHTML += `<div class="spc-stat"><span>Closing error</span><b>${fmt(TRAV.err, 3)} m</b></div>`
        + (TRAV.err >= 0.0005 ? `<div class="spc-stat"><span>Precision</span><b>1 : ${Math.round(TRAV.ratio).toLocaleString()}</b></div>` : '');
    } else st.hidden = true;
    $('svPoly').innerHTML = `<i class="fas fa-draw-polygon"></i> ${POLY ? 'Open polygon' : 'Create polygon'}`;
    $('svPoly').disabled = svOk.length < 3;
    $('gridtag').textContent = GRID_NAME[code];
    drawGrid();
    const ex = $('ex-grid'); if (ex) ex.textContent = 'X / Y in ' + GRID_NAME[code];
    const fs = $('fullStats');
    fs.innerHTML = !svOk.length && !ref ? '' : `<b>${MODE === 'digital' ? `${svOk.length} beacon(s)${svOk[0] ? ' from ' + esc(svOk[0].beacon || 'X1') : ''}` : `${ref ? 'Reference ' + esc(ref.beacon || '') : 'No reference'} · ${svOk.length} other beacon(s)`}</b>`
      + (st.hidden ? '' : [...st.querySelectorAll('.spc-stat')].map(s => `<span>${s.querySelector('span').textContent}: ${s.querySelector('b').textContent}</span>`).join(''));

    if (!mapReady) return;
    const pt = (o, kind, label) => ({ type: 'Feature', geometry: { type: 'Point', coordinates: [o.lon, o.lat] },
      properties: { beacon: o.beacon || '?', label, x: o.x, y: o.y, lon: o.lon, lat: o.lat, kind, grid: GRID_NAME[code] } });
    // Digital Plotting has no reference section: X1 (the first beacon) is the reference, drawn on its own layer (2026-11-16).
    const svLbl = (o, i) => `${i + 1}${o.beacon ? ' · ' + o.beacon : ''}`;
    const x1 = MODE === 'digital' ? svOk[0] : null;
    map.getSource('ref').setData({ type: 'FeatureCollection', features: x1 ? [pt(x1, 'R', svLbl(x1, 0))] : ref ? [pt(ref, 'R', ref.beacon)] : [] });
    map.getSource('sv').setData({ type: 'FeatureCollection', features: svOk.map((o, i) => pt(o, 'S', svLbl(o, i))).slice(x1 ? 1 : 0) });
    const ring = svOk.map(o => [o.lon, o.lat]);
    map.getSource('svline').setData(ring.length >= 2 ? { type: 'Feature', geometry: { type: 'LineString', coordinates: POLY ? [...ring, ring[0]] : ring }, properties: {} } : empty);
    map.getSource('poly').setData(POLY ? { type: 'Feature', geometry: { type: 'Polygon', coordinates: [[...ring, ring[0]]] }, properties: {} } : empty);
    const pairs = svOk.slice(1).map((o, i) => [svOk[i], o]); if (POLY) pairs.push([svOk[svOk.length - 1], svOk[0]]);
    map.getSource('sides').setData({ type: 'FeatureCollection', features: pairs.map(([a, b]) => ({ type: 'Feature',
      geometry: { type: 'Point', coordinates: [(a.lon + b.lon) / 2, (a.lat + b.lat) / 2] }, properties: { label: (brgMode() ? wcb((Math.atan2(b.x - a.x, b.y - a.y) * 180 / Math.PI + 360) % 360) + ' · ' : '') + `${fmt(Math.hypot(b.x - a.x, b.y - a.y), 2)} m` } })) });
    map.getSource('links').setData({ type: 'FeatureCollection', features: [...REFS, ...SV].filter(o => o.reg && o.dist !== undefined && o.lon !== undefined && o.chips.some(c => c[0] === 'bad'))
      .map(o => ({ type: 'Feature', geometry: { type: 'LineString', coordinates: [[o.lon, o.lat], [o.reg.lon, o.reg.lat]] },
        properties: { beacon: o.beacon || '', register_beacon: o.reg.beacon || '', distance_m: +(+o.dist).toFixed(3) } })) });
  }
  function goTo(tr) {
    const o = [...REFS, ...SV].find(r => r.tr === tr);
    if (!mapReady || !o) return;
    if (o.lon === undefined) { if (o.reg) map.flyTo({ center: [o.reg.lon, o.reg.lat], zoom: 17 }); return; }
    map.flyTo({ center: [o.lon, o.lat], zoom: 17 });
  }
  function fitAll() {
    const pts = [...REFS, ...SV].filter(o => o.lon !== undefined && !o.bad);
    if (!pts.length || !mapReady) return;
    const b = new maplibregl.LngLatBounds(); pts.forEach(o => b.extend([o.lon, o.lat]));
    map.fitBounds(b, { padding: 90, maxZoom: 19.75, duration: 600 });
  }

  // Changing the system: X / Y filled from the register are refilled in the new system; typed ones stay as typed.
  function systemChanged() {
    allRows().forEach(tr => { if (tr.dataset.auto === '1') { tr.querySelector('.spc-x').value = ''; tr.querySelector('.spc-y').value = ''; lookup(tr); } });
    refresh(); renderDrawn(); if (typeof syncSysSel === 'function') syncSysSel();
  }
  root.querySelectorAll('input[data-sys], input[name=spc_belt]').forEach(r => r.addEventListener('change', () => {
    if (r.name === 'spc_belt') $('sysNtm').checked = true;
    systemChanged();
  }));
  root.querySelectorAll('input[name=spc_belt]').forEach(r => r.addEventListener('click', () => { if (!$('sysNtm').checked) { $('sysNtm').checked = true; systemChanged(); } }));
  root.querySelectorAll('.spc-opt').forEach(c => c.addEventListener('click', e => { const r = c.querySelector('input[data-sys]'); if (e.target.closest('.spc-belt') || r.checked) return; r.checked = true; systemChanged(); }));
  // Set Map Coordinate System card (user, 2026-11-24): the systems are folded under it, showing the one in use; a click
  // opens them, and choosing Minna / UTM or an NTM belt folds them again (NTM itself stays open for its belt).
  const sysCard = $('sysCard'), sysRow = $('sysRow');
  const SYS_NAME = { 26332: 'Minna / UTM Zone 32N (EPSG:26332)', 32632: 'UTM · WGS 84, zone 32N (EPSG:32632)', 26391: 'NTM · West Belt, CM 4.5° E (EPSG:26391)',
    26392: 'NTM · Mid Belt, CM 8.5° E (EPSG:26392)', 26393: 'NTM · East Belt, CM 12.5° E (EPSG:26393)' };
  const sysFold = open => { if (!sysCard || !sysRow) return; sysCard.setAttribute('aria-expanded', String(open)); sysRow.classList.toggle('folded', !open); };
  function sysCardSync() { const n = $('sysCardNow'); if (n) n.textContent = SYS_NAME[gridCode()] || gridCode(); }
  if (sysCard && sysRow) {
    sysCard.onclick = () => sysFold(sysRow.classList.contains('folded'));
    // A click on a system's card or radio, or on a belt (the card click ticks its radio without a change event).
    sysRow.querySelector('.spc-sys').addEventListener('click', e => setTimeout(() => {
      sysCardSync();
      const opt = e.target.closest('.spc-opt'); if (!opt) return;
      if (e.target.closest('.spc-belt') ? e.target.matches('input') : opt.querySelector('input[data-sys]').value !== 'ntm') sysFold(false);
    }, 250));
    root.querySelectorAll('input[data-sys], input[name=spc_belt]').forEach(r => r.addEventListener('change', sysCardSync));
    sysCardSync();
  }
  // The dropdown in the Entry card beside the map (user, 2026-11-22) just ticks the matching radio.
  const sysSel = $('sysSel');
  function syncSysSel() { const r = root.querySelector('input[data-sys]:checked'); if (sysSel && r) sysSel.value = r.value; }
  if (sysSel) {
    sysSel.addEventListener('change', () => { const r = root.querySelector('input[data-sys][value="' + sysSel.value + '"]'); if (r && !r.checked) { r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); } });
    root.querySelectorAll('input[data-sys]').forEach(r => r.addEventListener('change', syncSysSel));
    root.querySelectorAll('input[name=spc_belt]').forEach(r => r.addEventListener('click', () => setTimeout(syncSysSel)));
    syncSysSel();
  }
  ['tol', 'autofix'].forEach(id => $(id).addEventListener('change', refresh));
  function clearBody(body) { jq(body).find('select.spc-b').each((i, s) => { if (jq(s).data('select2')) jq(s).select2('destroy'); }); body.innerHTML = ''; }
  function setRef(b = '', x = '', y = '', source = '') { clearBody(refBody); addRow(refBody, b, x, y, source); refresh(); }
  function setSystem(code) {
    if (code === '26332') $('sysMinna').checked = true;
    else if (code === '32632') $('sysUtm').checked = true;
    else { $('sysNtm').checked = true; const r = root.querySelector(`input[name=spc_belt][value="${code || '26392'}"]`); if (r) r.checked = true; }
    sysCardSync();
  }
  $('svAdd').onclick = () => jq(addRow(svBody).querySelector('.spc-b')).select2('open');
  $('svPlot').onclick = () => { refresh(); fitAll(); };
  $('svPoly').onclick = () => { POLY = !POLY; refresh(); if (POLY) fitAll(); };
  $('svClear').onclick = () => { if (brgMode()) { resetLines(); return; } clearBody(svBody); POLY = false; addRow(svBody); refresh(); };
  $('usepaste').onclick = () => {
    const lines = $('paste').value.split(/\r?\n/).map(l => l.trim()).filter(Boolean);
    if (!lines.length) return;
    clearBody(svBody); POLY = false;
    // (?:…): a capturing group here put undefined into the split and broke every pasted row (fixed 2026-11-16).
    lines.forEach(l => { const p = l.split(/[\t,;]+|\s{2,}|\s(?=[\d.-]+(?:\s|$))/).map(s => s.trim()).filter(Boolean); addRow(svBody, String(p[0] || '').toUpperCase(), (p[1] || '').replace(/,/g, ''), (p[2] || '').replace(/,/g, ''), '', (p[3] || '').replace(/,/g, '')); });
    refresh(); fitAll();
  };

  /* ---------- traverse: bearing and distance from a start point (user, 2026-11-13, from the prototype) ---------- */
  // Lines X1→X2, X2→X3 … each a whole-circle bearing (deg min sec, 0-360) and a distance; the points are worked out on
  // the grid of the chosen system and become the other beacons. With "closes", the last line should land on X1:
  // the gap is the closing error, and the points make the polygon.
  let TRAV = null, swappedNote = false;
  const travBody = $('travRows');
  function brgMode() { const r = root.querySelector('input[name=spc_svmode]:checked'); return !!r && r.value === 'brg'; }
  // Whole-circle bearing (user, 2026-11-13): degrees 0-359 clockwise from grid north, as on the plans.
  const azimuth = (d, m, s) => d + m / 60 + s / 3600;
  // Azimuth to D° MM′ SS″.
  function wcb(az) {
    az = ((az % 360) + 360) % 360;
    let d = Math.floor(az), m = Math.floor((az - d) * 60), s = Math.round(((az - d) * 60 - m) * 60);
    if (s === 60) { s = 0; m++; } if (m === 60) { m = 0; d++; } if (d === 360) d = 0;
    return `${d}° ${String(m).padStart(2, '0')}′ ${String(s).padStart(2, '0')}″`;
  }
  // The same bearing the N/S … E/W way (user, 2026-11-13): entry stays whole circle, this label is for checking
  // against ArcMap or the paper plan. 0 / 90 / 180 / 270 read Due North / East / South / West.
  function quadrantOf(az) {
    az = ((az % 360) + 360) % 360;
    const due = { 0: 'Due North', 90: 'Due East', 180: 'Due South', 270: 'Due West' }[Math.round(az * 3600) / 3600];
    if (due) return due;
    const [ns, ew, t] = az < 90 ? ['N', 'E', az] : az < 180 ? ['S', 'E', 180 - az] : az < 270 ? ['S', 'W', az - 180] : ['N', 'W', 360 - az];
    let d = Math.floor(t + 1e-9), m = Math.floor((t - d) * 60 + 1e-9), s = Math.round(((t - d) * 60 - m) * 60);
    if (s === 60) { s = 0; m++; } if (m === 60) { m = 0; d++; }
    return `${ns} ${d}° ${String(m).padStart(2, '0')}′ ${String(s).padStart(2, '0')}″ ${ew}`;
  }
  // A line's bearing as an azimuth (0-360 from grid north), or null. Up to 90°: a quadrant bearing read with the
  // N/S and E/W dropdowns, as on the plan and in ArcMap (N … E is the same as whole circle). Over 90° (to 359°): a
  // whole-circle bearing; the dropdowns are not used then (user, 2026-11-13).
  function lineAzimuth(tr) {
    const v = c => tr.querySelector(c).value.replace(/[,\s]/g, '');
    const d = v('.d'), m = v('.m') || '0', s = v('.s') || '0', dn = Number(d), mn = Number(m), sn = Number(s);
    if (d === '') return { empty: true };
    if (![dn, mn, sn].every(isFinite) || dn < 0 || mn < 0 || mn >= 60 || sn < 0 || sn >= 60) return { bad: true };
    const t = dn + mn / 60 + sn / 3600;
    if (t >= 360) return { bad: true };
    if (t > 90) return { az: t, whole: true };
    const ns = tr.querySelector('.ns').value, ew = tr.querySelector('.ew').value;
    return { az: ns === 'N' ? (ew === 'E' ? t : 360 - t) % 360 : (ew === 'E' ? 180 - t : 180 + t), whole: false };
  }
  function showQuadrant(tr) {
    const q = tr.querySelector('.qd'), b = lineAzimuth(tr);
    q.className = 'qd';
    tr.querySelectorAll('.ns, .ew').forEach(x => { x.disabled = !!b.whole; x.title = b.whole ? 'Over 90°: read as a whole-circle bearing' : ''; });
    if (b.empty) { q.textContent = 'N/S … E/W, or 0–360°'; q.classList.add('empty'); return; }
    if (b.bad) { q.textContent = 'Not a bearing: degrees 0–359, min / sec under 60'; q.classList.add('bad'); return; }
    q.textContent = b.whole ? `${wcb(b.az)} = ${quadrantOf(b.az)}` : `${quadrantOf(b.az)} = ${wcb(b.az)}`;
  }
  // A picked beacon's Beacon Register X / Y in the chosen system (the map's register, or the search result).
  function regGridOf(sel, name) {
    if (!name) return null;
    const b = REG_BY.get(key(name)), p = sel && sel._pick;
    const ll = b ? [b.lon, b.lat] : (p && p.x && p.y && key(p.id) === key(name) ? toLL('26332', +p.x, +p.y) : null);
    return ll ? toXY(gridCode(), ll[0], ll[1]) : null;
  }
  // The beacon number picked in a traverse dropdown, or typed under Other (specify).
  const pickedName = (sel, other) => sel.value === OTHER ? other.value.trim().toUpperCase() : sel.value.trim();
  function setPicked(sel, other, v) {
    jq(sel).empty();
    if (v) sel.appendChild(new Option(v, v, true, true));
    other.hidden = true; other.value = ''; sel._pick = null;
    jq(sel).trigger('change.select2');
  }
  // The same beacon search as the reference coordinate, with one Other (specify) at the foot.
  // exclude(): the beacon this picker may not take (a line's From beacon, for its To picker; user, 2026-11-13).
  function namePicker(sel, other, placeholder, onChange, exclude) {
    jq(sel).select2({
      width: '100%', placeholder, allowClear: true,
      dropdownParent: jq(root.closest('.sv-modal, .sv-modal-dialog') || document.body),
      templateResult: d => d.loading ? d.text : d.id === OTHER ? jq('<span class="spc-new">').text('Other (specify)')
        : jq('<span>').append(jq('<b>').text(d.text), d.note ? jq('<span class="spc-dist">').text(' · ' + d.note) : ''),
      templateSelection: d => d.id === OTHER ? 'Other (specify)' : d.text,
      minimumInputLength: 0,
      ajax: { url: SEARCH, dataType: 'json', delay: 200, data: p => ({ q: p.term || '' }),
        processResults: res => ({ results: (res.data || []).filter(b => { const ex = exclude && exclude(); return !ex || key(b.beacon_no) !== key(ex); }).map(b => ({ id: b.beacon_no, text: b.beacon_no, x: b.x, y: b.y,
          note: b.source === 'extant' ? 'Extant Beacons list' : b.source === 'plan' ? 'Survey plan' : (b.x ? 'Beacon Register' : 'captured') })).concat([{ id: OTHER, text: 'Other (specify)' }]) }) },
    }).on('select2:open', () => setTimeout(() => { const f = document.querySelector('.select2-container--open .select2-search__field'); if (f) f.focus(); }, 0))
      .on('select2:select', e => { sel._pick = e.params.data || null; })
      .on('select2:select select2:clear', () => setTimeout(() => {
        const isO = sel.value === OTHER;
        if (!sel.value) sel._pick = null;
        other.hidden = !isO; if (!isO) other.value = ''; else setTimeout(() => other.focus(), 0);
        onChange();
      }, 0));
    other.addEventListener('change', () => { other.value = other.value.trim().toUpperCase(); onChange(); });
    other.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); other.dispatchEvent(new Event('change')); } });
  }
  // Enter in a traverse field works the lines out; it never submits the upload form.
  const enterComputes = el => el.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); computeTraverse(); } });
  function addLine(l = {}) {
    const tr = document.createElement('tr');
    const n = (cls, ph, label, w) => `<input type="text" inputmode="decimal" class="${cls}" maxlength="${w}" placeholder="${ph}" aria-label="${label}">`;
    // One row per line, From beacon then To beacon (user's sketch, 2026-11-13). Line 1's From cells hold the X1
    // picker and X / Y (moved in by computeTraverse); later lines show the line before's To beacon.
    tr.innerHTML = `<td class="ln" data-label="Line"></td>`
      + `<td class="fb mono" data-label="From beacon"><span class="ptag fptag"></span><span class="fbn"></span></td><td class="fx mono" data-label="From X"></td><td class="fy mono" data-label="From Y"></td><td class="fz mono" data-label="From Z"></td>`
      + `<td data-label="Bearing"><div class="brg"><select class="ns" aria-label="N or S"><option>N</option><option>S</option></select>`
      + n('d', 'deg', 'Degrees', 3) + '<span>°</span>' + n('m', 'min', 'Minutes', 2) + '<span>′</span>' + n('s', 'sec', 'Seconds', 6) + '<span>″</span>'
      + `<select class="ew" aria-label="E or W"><option>E</option><option>W</option></select></div>`
      + '<div class="qd" aria-live="polite"></div></td>'
      + `<td data-label="Distance (m)">${n('dist', 'm', 'Distance in metres', 12)}</td>`
      + `<td class="tbcell" data-label="To beacon"><span class="ptag tptag"></span><div class="spc-trav-pick tbwrap"><select class="tb" aria-label="To beacon" data-no-search></select>`
      + `<input type="text" class="tbo spc-tother" maxlength="60" placeholder="Specify the beacon number" aria-label="Specify the to beacon" hidden></div><span class="tbfix mono" hidden></span></td>`
      + `<td class="cx mono" data-label="To X">—</td><td class="cy mono" data-label="To Y">—</td>`
      + `<td class="cz" data-label="To Z"><input type="text" inputmode="decimal" class="tz" maxlength="40" placeholder="Z (optional)" aria-label="To Z (Height), optional"><span class="tzfix mono" hidden></span></td>`
      + `<td class="act"><button type="button" class="spc-ib up" aria-label="Move up" title="Move up"><i class="fas fa-arrow-up"></i></button><button type="button" class="spc-ib down" aria-label="Move down" title="Move down"><i class="fas fa-arrow-down"></i></button><button type="button" class="spc-ib del" aria-label="Remove" title="Remove"><i class="fas fa-xmark"></i></button></td>`;
    const set = (c, v) => { if (v !== undefined && v !== '') tr.querySelector(c).value = v; };
    if (l.to) tr.querySelector('.tb').appendChild(new Option(l.to, l.to, true, true));
    set('.ns', l.ns); set('.d', l.d); set('.m', l.m); set('.s', l.s); set('.ew', l.ew); set('.dist', l.dist); set('.tz', l.z);
    tr.querySelectorAll('input:not(.tbo), select:not(.tb)').forEach(i => { i.addEventListener('change', computeTraverse); if (i.tagName === 'INPUT') enterComputes(i); });
    namePicker(tr.querySelector('.tb'), tr.querySelector('.tbo'), 'Beacon (optional)', computeTraverse, () => fromNameOf(tr));
    ['.d', '.m', '.s', '.ns', '.ew'].forEach(c => tr.querySelector(c).addEventListener(c[1] === 'n' || c[1] === 'e' ? 'change' : 'input', () => showQuadrant(tr)));
    showQuadrant(tr);
    tr.querySelector('.del').onclick = () => { parkStart(); jq(tr.querySelector('.tb')).select2('destroy'); tr.remove(); computeTraverse(); };
    tr.querySelector('.up').onclick = () => { const p = tr.previousElementSibling; if (p) { travBody.insertBefore(tr, p); computeTraverse(); } };
    tr.querySelector('.down').onclick = () => { const nx = tr.nextElementSibling; if (nx) { travBody.insertBefore(nx, tr); computeTraverse(); } };
    travBody.appendChild(tr);
    return tr;
  }
  // A line's From beacon: line 1's is the X1 picker, every later line's is the line before's To beacon.
  function fromNameOf(tr) {
    const prev = tr.previousElementSibling;
    return prev ? pickedName(prev.querySelector('.tb'), prev.querySelector('.tbo')) : pickedName($('trStartB'), $('trStartOther'));
  }
  // Four lines by default: most plots are four-sided (user, 2026-11-13).
  // The X1 picker and X / Y live in line 1; park them before a row is removed or the lines are reset.
  function parkStart() { ['trStartWrap', 'trStartX', 'trStartY', 'trStartZ'].forEach(id => $('trHold').appendChild($(id))); }
  function resetLines() {
    parkStart();
    jq(travBody).find('select.tb').each((i, s) => { if (jq(s).data('select2')) jq(s).select2('destroy'); });
    travBody.innerHTML = '';
    for (let i = 0; i < 4; i++) addLine();
    computeTraverse();
  }
  function startFromRef(force) {
    const r = REFS.find(o => o.lon !== undefined && !o.bad);
    if (!r) return false;
    if (force || (!$('trStartX').value.trim() && !$('trStartY').value.trim())) {
      setPicked($('trStartB'), $('trStartOther'), r.beacon || ''); $('trStartX').value = r.x.toFixed(3); $('trStartY').value = r.y.toFixed(3); $('trStartZ').value = r.z ?? '';
    }
    return true;
  }
  function computeTraverse() {
    const num = v => { const t = String(v).replace(/[,\s]/g, ''), x = Number(t); return t === '' || !isFinite(x) ? null : x; };
    {
      const ax = num($('trStartX').value), ay = num($('trStartY').value);
      if (ax !== null && ay !== null && Math.abs(ax) >= 1000000 && Math.abs(ay) < 1000000) {
        $('trStartX').value = $('trStartY').value; $('trStartY').value = String(ax);
        swappedNote = true;
      }
    }
    const sx = num($('trStartX').value), sy = num($('trStartY').value), close = $('trClose').checked;
    const rows = [...travBody.children], lines = rows.length;
    const pts = [], bad = [];
    let cur = sx !== null && sy !== null ? { x: sx, y: sy } : null, closeAt = null;
    const startName = pickedName($('trStartB'), $('trStartOther')) || 'X1';
    const zOf = v => String(v ?? '').replace(/[,\s]/g, '');
    const startZ = zOf($('trStartZ').value);
    if (cur) pts.push({ b: startName, x: cur.x, y: cur.y, z: startZ });
    // Line 1 holds the X1 picker and X / Y; with no lines they wait in the hidden holder.
    const home = rows[0], hold = $('trHold');
    const put = (el, cell) => { if (el.parentElement !== cell) cell.appendChild(el); };
    if (home) { put($('trStartWrap'), home.querySelector('.fb')); put($('trStartX'), home.querySelector('.fx')); put($('trStartY'), home.querySelector('.fy')); put($('trStartZ'), home.querySelector('.fz')); }
    else { put($('trStartWrap'), hold); put($('trStartX'), hold); put($('trStartY'), hold); put($('trStartZ'), hold); }
    // From / To show the point (X1, X2 …) and its beacon. A To beacon in the Beacon Register gives its X / Y
    // (backfill): the line's own bearing and distance are checked against it, and a line not entered yet carries
    // on from it (user, 2026-11-13).
    let prevName = startName, prevPicked = pickedName($('trStartB'), $('trStartOther')), prevZ = startZ;
    const same = [];
    rows.forEach((tr, i) => {
      const last = close && i === lines - 1 && lines >= 3;
      const fromTag = 'X' + (i + 1), toTag = last ? 'X1' : 'X' + (i + 2);
      tr.querySelector('.ln').innerHTML = `<b>${i + 1}</b>${MODE === 'digital' && i === 0 ? '<div class="spc-reftag">Reference</div>' : ''}${last ? '<div class="spc-note">closes</div>' : ''}`;
      tr.querySelector('.fptag').textContent = fromTag; tr.querySelector('.tptag').textContent = toTag;
      // From: line 1 is the picker (above); later lines start at the line before's To beacon.
      if (i > 0) {
        tr.querySelector('.fbn').textContent = prevPicked;
        tr.querySelector('.fx').textContent = cur ? fmt(cur.x) : '—'; tr.querySelector('.fy').textContent = cur ? fmt(cur.y) : '—';
        tr.querySelector('.fz').textContent = prevZ !== '' ? prevZ : '—';
      } else tr.querySelector('.fbn').textContent = '';
      // To: the closing line ends on X1, so its To beacon is X1's, not picked.
      const toSel = tr.querySelector('.tb'), toPicked = last ? '' : pickedName(toSel, tr.querySelector('.tbo'));
      tr.querySelector('.tbwrap').hidden = last; const fix = tr.querySelector('.tbfix'); fix.hidden = !last; fix.textContent = last ? pickedName($('trStartB'), $('trStartOther')) : '';
      const sameBeacon = !!toPicked && !!prevPicked && key(toPicked) === key(prevPicked);
      if (sameBeacon) same.push(i + 1);
      const reg = last || sameBeacon ? null : regGridOf(toSel, toPicked);
      // To Z: typed (optional), or the To beacon's Beacon Register height; the closing line ends on X1's Z.
      const tz = tr.querySelector('.tz'), tzfix = tr.querySelector('.tzfix'), regB = toPicked ? REG_BY.get(key(toPicked)) : null;
      tz.hidden = last; tzfix.hidden = !last; tzfix.textContent = last ? (startZ !== '' ? startZ : '—') : '';
      if (!last && regB && regB.z != null && (tz.dataset.auto === '1' || !tz.value.trim())) { tz.value = String(regB.z); tz.dataset.auto = '1'; }
      else if (!last && tz.dataset.auto === '1' && !(regB && regB.z != null)) { tz.value = ''; tz.dataset.auto = ''; }
      const toZ = last ? startZ : zOf(tz.value);
      prevZ = toZ;
      prevName = last ? startName : (toPicked || toTag); prevPicked = last ? pickedName($('trStartB'), $('trStartOther')) : toPicked;
      const g = c => tr.querySelector(c).value;
      const d = num(g('.d')), m = num(g('.m')) ?? 0, s = num(g('.s')) ?? 0, dist = num(g('.dist'));
      const typed = g('.d').trim() !== '' || g('.dist').trim() !== '';
      const brg = lineAzimuth(tr);
      const ok = !sameBeacon && cur && d !== null && dist !== null && brg.az !== undefined && dist > 0;
      tr.classList.toggle('bad', sameBeacon || (!ok && typed && !!cur));
      const cx = tr.querySelector('.cx'), cy = tr.querySelector('.cy');
      cx.classList.remove('reg'); cy.classList.remove('reg'); cx.title = ''; cy.title = '';
      if (!ok) {
        if (typed && cur && !sameBeacon) bad.push(i + 1);
        if (reg) {   // not worked out yet: the register's X / Y, and the next line carries on from it
          cur = { x: reg[0], y: reg[1] };
          cx.textContent = fmt(cur.x); cy.textContent = fmt(cur.y); cx.classList.add('reg'); cy.classList.add('reg');
          cx.title = cy.title = 'From the Beacon Register';
          pts.push({ b: toPicked, x: cur.x, y: cur.y, z: toZ });
        } else { cx.textContent = '—'; cy.textContent = '—'; cur = null; }
        return;
      }
      showQuadrant(tr);
      const az = brg.az * Math.PI / 180;
      cur = { x: cur.x + dist * Math.sin(az), y: cur.y + dist * Math.cos(az) };
      cx.textContent = fmt(cur.x); cy.textContent = fmt(cur.y);
      if (reg) {   // worked out and in the register: say how close they are
        const off = Math.hypot(cur.x - reg[0], cur.y - reg[1]);
        cx.title = cy.title = `Beacon Register: X ${fmt(reg[0])}, Y ${fmt(reg[1])} (${fmt(off, 2)} m off)`;
        if (off > 1) { cx.classList.add('reg'); cy.classList.add('reg'); }
      }
      if (!last) pts.push({ b: toPicked || toTag, x: cur.x, y: cur.y, z: toZ });
      else closeAt = cur;
    });
    // Closing error: where the last line lands against X1.
    TRAV = null;
    const v = $('trVerdict');
    if (closeAt && pts.length >= 3) {
      const dx = closeAt.x - pts[0].x, dy = closeAt.y - pts[0].y, err = Math.hypot(dx, dy);
      const per = rows.reduce((t, tr) => t + (num(tr.querySelector('.dist').value) || 0), 0);
      TRAV = { err, dx, dy, per, ratio: err > 0 ? per / err : Infinity };
      v.hidden = false;
      v.className = 'spc-verdict ' + (err <= 0.05 || TRAV.ratio >= 5000 ? 'ok' : err <= 0.5 ? 'warn' : 'bad');
      v.innerHTML = `<b>${err < 0.0005 ? 'Closes exactly on X1' : 'Closing error ' + fmt(err, 3) + ' m'}</b><span>Misclosure ΔX ${fmt(dx, 3)} m, ΔY ${fmt(dy, 3)} m · perimeter ${fmt(per, 2)} m${err >= 0.0005 ? ` · precision 1 : ${Math.round(TRAV.ratio).toLocaleString()}` : ''}.</span>`;
      const turn = pts.reduce((t, a, k) => { const b = pts[(k + 1) % pts.length]; return t + a.x * b.y - b.x * a.y; }, 0);
      if (turn > 0) {
        if (v.className.endsWith('ok')) v.className = 'spc-verdict warn';
        v.innerHTML += '<span><b>Anticlockwise:</b> a traverse goes round clockwise. Check the order of the lines (X1 → X2 → … should turn right).</span>';
      }
    } else if (same.length) { v.hidden = false; v.className = 'spc-verdict bad'; v.innerHTML = `<b>Check line${same.length > 1 ? 's' : ''} ${same.join(', ')}</b><span>The To beacon is the same as the From beacon. A line joins two different beacons.</span>`; }
    else if (bad.length) { v.hidden = false; v.className = 'spc-verdict bad'; v.innerHTML = `<b>Check line${bad.length > 1 ? 's' : ''} ${bad.join(', ')}</b><span>Bearing: degrees 0–359, minutes and seconds under 60 (whole circle, from grid north); and a distance in metres.</span>`; }
    else if (rows.length && (sx === null || sy === null)) { v.hidden = false; v.className = 'spc-verdict warn'; v.innerHTML = '<b>Start point needed</b><span>Pick the start beacon, enter X1, or use the reference coordinate.</span>'; }
    else v.hidden = true;
    if (swappedNote) { if (v.hidden) v.innerHTML = ''; v.hidden = false; if (!/bad/.test(v.className)) v.className = 'spc-verdict warn'; v.innerHTML += '<span><b>X and Y switched back:</b> line 1\'s X had the Northing (7 digits). X is the Easting, Y the Northing.</span>'; swappedNote = false; }
    // The worked-out points become the other beacons (hidden X / Y table), so the map, polygon and export follow.
    clearBody(svBody);
    pts.forEach(p => addRow(svBody, p.b, p.x.toFixed(3), p.y.toFixed(3), '', p.z || ''));
    if (!pts.length) addRow(svBody);
    POLY = !!closeAt && pts.length >= 3;
    refresh();
  }
  function setSvMode() {
    const brg = brgMode();
    $('svBrg').hidden = !brg; $('svXY').hidden = brg; $('svAdd').hidden = brg; $('pasteBox').hidden = brg;
    if (brg) { startFromRef(false); if (!travBody.children.length) resetLines(); else computeTraverse(); }
    else refresh();
  }
  root.querySelectorAll('input[name=spc_svmode]').forEach(r => r.addEventListener('change', setSvMode));
  ['trStartX', 'trStartY', 'trStartZ', 'trClose'].forEach(id => $(id).addEventListener('change', computeTraverse));
  ['trStartX', 'trStartY', 'trStartZ'].forEach(id => enterComputes($(id)));
  // Start beacon: picking a register beacon fills X1's X / Y in the chosen system.
  namePicker($('trStartB'), $('trStartOther'), 'Beacon', () => {
    const no = pickedName($('trStartB'), $('trStartOther')), b = no ? REG_BY.get(key(no)) : null, p = $('trStartB')._pick;
    let ll = b ? [b.lon, b.lat] : (p && p.x && p.y && key(p.id) === key(no) ? toLL('26332', +p.x, +p.y) : null);
    if (ll) { const [x, y] = toXY(gridCode(), ll[0], ll[1]); $('trStartX').value = x.toFixed(3); $('trStartY').value = y.toFixed(3); }
    if (b && b.z != null && !$('trStartZ').value.trim()) $('trStartZ').value = String(b.z);
    computeTraverse();
  }, () => { const r = travBody.firstElementChild; return r ? pickedName(r.querySelector('.tb'), r.querySelector('.tbo')) : ''; });
  $('trUseRef').onclick = () => {
    if (!startFromRef(true)) { const v = $('trVerdict'); v.hidden = false; v.className = 'spc-verdict warn'; v.innerHTML = '<b>No reference coordinate yet</b><span>Enter the reference coordinate first (section 2).</span>'; return; }
    computeTraverse(); goTo(rowsOf(refBody)[0]);
  };
  $('trAdd').onclick = () => { const tr = addLine(); computeTraverse(); tr.querySelector('.d').focus(); };
  // Traverse lines for the export, with their bearing and distance as attributes.
  function traverseFeatures() {
    if (!brgMode()) return [];
    const pts = SV.filter(o => o.lon !== undefined && !o.bad), out = [], n = pts.length;
    for (let i = 0; i < n - (POLY ? 0 : 1); i++) {
      const a = pts[i], b = pts[(i + 1) % n], az = (Math.atan2(b.x - a.x, b.y - a.y) * 180 / Math.PI + 360) % 360;
      out.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: [[a.lon, a.lat], [b.lon, b.lat]] },
        properties: { name: `${a.beacon || 'X' + (i + 1)} → ${b.beacon || 'X' + ((i + 1) % n + 1)}`, kind: 'traverse line', from: a.beacon, to: b.beacon,
          bearing: wcb(az), azimuth_deg: +az.toFixed(6), distance_m: +Math.hypot(b.x - a.x, b.y - a.y).toFixed(3) } });
    }
    return out;
  }

  /* ---------- map drawing tools: points, lines and parcels, with snapping ---------- */
  let tool = null, draft = [], hover = null;
  const DRAWN = [];
  let seq = { point: 0, line: 0, polygon: 0, road: 0 }, nextId = 1;
  const NAMES = { point: 'Point', line: 'Line', polygon: 'Parcel', road: 'Access road' };
  const SNAP_PX = 12;
  function setTool(t) {
    if (!map) return;
    if (draft.length) cancelDraft();
    tool = tool === t ? null : t;
    if (tool !== 'select') selectShape(null);
    root.querySelectorAll('#spc-tools [data-tool], #spc-gfx [data-tool]').forEach(b => b.classList.toggle('active', b.dataset.tool === tool));
    map.getCanvas().style.cursor = tool === 'select' ? 'default' : tool ? 'crosshair' : '';
    if (tool && tool !== 'select') map.doubleClickZoom.disable(); else map.doubleClickZoom.enable();
    info();
    if (typeof flTargetUi === 'function') flTargetUi();
    if (['point', 'line', 'polygon'].includes(tool) && typeof flAskTarget === 'function') flAskTarget(tool);
  }
  root.querySelectorAll('#spc-tools [data-tool], #spc-gfx [data-tool]').forEach(b => b.onclick = () => setTool(b.dataset.tool));
  function snapCandidates() {
    const pts = [], segs = [], bb = map.getBounds().toArray(), inView = c => c[0] >= bb[0][0] && c[0] <= bb[1][0] && c[1] >= bb[0][1] && c[1] <= bb[1][1];
    REG.forEach(r => { const c = [r.lon, r.lat]; if (inView(c)) pts.push(c); });
    [...REFS, ...SV].filter(o => o.lon !== undefined && !o.bad).forEach(o => pts.push([o.lon, o.lat]));
    const lines = [], ring = SV.filter(o => o.lon !== undefined && !o.bad).map(o => [o.lon, o.lat]);
    if (ring.length >= 2) lines.push(POLY ? [...ring, ring[0]] : ring);
    DRAWN.forEach(f => { if (f.type === 'point') pts.push(f.coords[0]); else { f.coords.forEach(c => pts.push(c)); lines.push(f.type === 'polygon' ? [...f.coords, f.coords[0]] : f.coords); } });
    LYR.filter(l => l.on).forEach(l => l.fc.features.forEach(f => lyrParts(f.geometry, c => { if (inView(c)) pts.push(c); }, l2 => lines.push(l2))));
    // Kano GIS beacons and control pillars on the screen (user: show and snap).
    const gisPts = ['gis-beacons', 'gis-ctl'].filter(id => map.getLayer(id) && map.getLayoutProperty(id, 'visibility') === 'visible');
    if (gisPts.length) map.queryRenderedFeatures({ layers: gisPts }).forEach(f => { const c = f.geometry.type === 'Point' ? f.geometry.coordinates : f.geometry.coordinates[0]; if (c) pts.push(c); });
    draft.forEach(c => pts.push(c));
    if (draft.length >= 2) lines.push(draft);
    lines.forEach(l => { for (let i = 1; i < l.length; i++) segs.push([l[i - 1], l[i]]); });
    return { pts, segs };
  }
  function snapAt(point) {
    if (!$('snap').checked) return null;
    const { pts, segs } = snapCandidates();
    let best = null, bestD = SNAP_PX;
    pts.forEach(c => { const p = map.project(c), d = Math.hypot(p.x - point.x, p.y - point.y); if (d < bestD) { bestD = d; best = { c, kind: 'vertex' }; } });
    if (best) return best;
    bestD = SNAP_PX - 2;
    segs.forEach(([a, b]) => {
      const pa = map.project(a), pb = map.project(b), dx = pb.x - pa.x, dy = pb.y - pa.y, len = dx * dx + dy * dy;
      if (!len) return;
      const t = Math.max(0, Math.min(1, ((point.x - pa.x) * dx + (point.y - pa.y) * dy) / len));
      const qx = pa.x + t * dx, qy = pa.y + t * dy, d = Math.hypot(qx - point.x, qy - point.y);
      if (d < bestD) { bestD = d; const ll = map.unproject([qx, qy]); best = { c: [ll.lng, ll.lat], kind: 'edge' }; }
    });
    return best;
  }
  function renderDraft() {
    const feats = [];
    let path = hover ? [...draft, hover.c] : draft;
    if (tool === 'g-box' && path.length === 2) path = [...boxOf(path[0], path[1]), path[0]];
    if (tool === 'g-circle' && path.length === 2) path = circleOf(path[0], path[1]);
    if (tool === 'g-ellipse' && path.length === 2) path = ellipseOf(path[0], path[1]);
    if (tool === 'g-curve' && path.length >= 3) path = curveOf(path);
    if (path.length >= 2) feats.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: (tool === 'polygon' || tool === 'g-poly') && path.length >= 3 ? [...path, path[0]] : path }, properties: {} });
    draft.forEach(c => feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: c }, properties: {} }));
    map.getSource('draft').setData({ type: 'FeatureCollection', features: feats });
    map.getSource('snap').setData(hover && hover.kind ? { type: 'Feature', geometry: { type: 'Point', coordinates: hover.c }, properties: { kind: hover.kind } } : empty);
  }
  function info() {
    const el = $('drawinfo');
    if (!tool) { el.hidden = true; return; }
    const path = hover ? [...draft, hover.c] : draft;
    let t = { point: 'Click to add a point.', line: 'Click to add points; double-click or Enter to finish.', road: 'Access road: click along the middle of the road; double-click or Enter to finish.', polygon: 'Click the corners; double-click, Enter or click the first corner to close.',
      select: selected ? `Selected: ${selected.name}. Press Delete or the bin to remove it; Esc to let go.` : 'Click a drawn shape, a graphic or a shape in a feature layer to select it.',
      'g-text': 'Map Graphics: click where the text goes, then type it.', 'g-arrow': 'Map Graphics: click where the arrow starts, then where it points.',
      'g-box': 'Graphic rectangle: click one corner, then the opposite corner.', 'g-north': 'Map Graphics: click where the north arrow goes.',
      'g-poly': 'Graphic polygon: click the corners; double-click or Enter to finish.', 'g-circle': 'Graphic circle: click the centre, then a point on the edge.',
      'g-ellipse': 'Graphic ellipse: click one corner of its box, then the opposite corner.', 'g-line': 'Graphic line: click the points; double-click or Enter to finish.',
      'g-curve': 'Graphic curve: click the points it bends through; double-click or Enter to finish.', 'g-free': 'Graphic FreeHand: press the mouse button and drag; let go to finish.',
      'g-marker': 'Graphic marker: click where it goes.' }[tool];
    if (['line', 'polygon', 'road', 'g-poly', 'g-line', 'g-curve'].includes(tool) && path.length >= 2) {
      t = `Length ${fmt(lengthOf(path), 2)} m · last side ${fmt(metres(path[path.length - 2], path[path.length - 1]), 2)} m`;
      if ((tool === 'polygon' || tool === 'g-poly') && path.length >= 3) t += ` · area ${fmt(areaOf(path), 2)} m² (${fmt(areaOf(path) / 10000, 4)} ha)`;
    }
    if (hover?.kind) t += hover.kind === 'vertex' ? ' · snapped to a point' : ' · snapped to a line';
    el.textContent = t; el.hidden = false;
  }
  function finishDraft() {
    if ((tool === 'line' || tool === 'road') && draft.length >= 2) addDrawn(tool, draft);
    else if (tool === 'polygon' && draft.length >= 3) addDrawn('polygon', draft);
    else if (tool === 'g-arrow' && draft.length >= 2) addGfx({ type: 'arrow', coords: draft.slice(0, 2) });
    else if (tool === 'g-box' && draft.length >= 2) addGfx({ type: 'box', coords: boxOf(draft[0], draft[1]) });
    else if ((tool === 'g-circle' || tool === 'g-ellipse') && draft.length >= 2) addGfx({ type: tool.slice(2), coords: draft.slice(0, 2) });
    else if (tool === 'g-poly' && draft.length >= 3) addGfx({ type: 'poly', coords: draft.slice() });
    else if ((tool === 'g-line' || tool === 'g-curve') && draft.length >= 2) addGfx({ type: tool.slice(2), coords: draft.slice() });
    draft = []; hover = null; renderDraft(); info();
  }
  function cancelDraft() { draft = []; hover = null; renderDraft(); info(); }
  function addDrawn(type, coords) { if (flTake(type, coords)) return; seq[type]++; DRAWN.push(Object.assign({ id: nextId++, type, name: `${NAMES[type]} ${seq[type]}`, coords: coords.map(c => [...c]) }, type === 'road' ? { ...ROAD_DEF, ...ROAD_LAST } : {})); renderDrawn(); }
  // The settings of the last road changed are used for the next road drawn.
  const ROAD_LAST = {};
  // A line moved sideways by d metres (+ = to its left, as drawn), corners mitred; for a road label beside the road.
  function offsetLine(coords, d) {
    const pts = coords.filter((c, i) => !i || c[0] !== coords[i - 1][0] || c[1] !== coords[i - 1][1]);
    if (!d || pts.length < 2) return pts;
    const lon0 = pts[0][0], lat0 = pts[0][1], kx = 111320 * Math.cos(lat0 * Math.PI / 180), ky = 110574;
    const P = pts.map(c => [(c[0] - lon0) * kx, (c[1] - lat0) * ky]);
    const N = P.slice(1).map((q, i) => { const dx = q[0] - P[i][0], dy = q[1] - P[i][1], L = Math.hypot(dx, dy) || 1; return [-dy / L, dx / L]; });
    return P.map((p, i) => {
      const a = N[Math.max(0, i - 1)], b = N[Math.min(N.length - 1, i)];
      let nx = a[0] + b[0], ny = a[1] + b[1]; const l = Math.hypot(nx, ny) || 1; nx /= l; ny /= l;
      const k = d / Math.max(nx * b[0] + ny * b[1], 0.35);
      return [lon0 + (p[0] + nx * k) / kx, lat0 + (p[1] + ny * k) / ky];
    });
  }
  // Does a line read the way it was drawn? The map turns text to read left to right, and measures a label's offset
  // from the line's own direction, so "above" needs to know.
  const readsForward = c => { const kx = Math.cos(c[0][1] * Math.PI / 180), east = (c[c.length - 1][0] - c[0][0]) * kx, north = c[c.length - 1][1] - c[0][1];
    return Math.abs(east) > 1e-12 ? east > 0 : north > 0; };
  // Where a road's label runs: along the middle (between the lines), or beside the road, above or below it as the
  // label reads, the chosen distance from the road's edge. The label's line always runs the way the text reads.
  function roadTextFeature(f) {
    const r = { ...ROAD_DEF, ...f }, c = readsForward(f.coords) ? f.coords : [...f.coords].reverse();
    const d = r.pos === 'centre' ? 0 : (+r.width / 2 + Math.max(0, +r.offset || 0)) * (r.pos === 'above' ? 1 : -1);
    return { type: 'Feature', geometry: { type: 'LineString', coordinates: offsetLine(c, d) },
      properties: { text: String(r.label || '').trim(), rw: +r.width || 10, rp: r.pos, rs: +r.size || 11, tc: r.color, fid: f.id } };
  }
  function renderDrawn() {
    if (!mapReady) return;
    const code = gridCode();
    map.getSource('drawn').setData({ type: 'FeatureCollection', features: DRAWN.map(f => {
      const c0 = f.type === 'point' ? f.coords[0] : null, props = { name: f.name, label: f.name, kind: 'D', set: 'd', fid: f.id, road: f.type === 'road' };
      if (f.type === 'road') Object.assign(props, { rw: +f.width || ROAD_DEF.width, rp: f.pos || 'centre', rs: +f.size || ROAD_DEF.size, rc: f.color || ROAD_DEF.color });
      if (c0) { const [x, y] = toXY(code, c0[0], c0[1]); Object.assign(props, { lon: c0[0], lat: c0[1], x, y, grid: GRID_NAME[code] }); }
      return { type: 'Feature', geometry: f.type === 'point' ? { type: 'Point', coordinates: c0 } : f.type === 'line' || f.type === 'road' ? { type: 'LineString', coordinates: f.coords }
        : { type: 'Polygon', coordinates: [[...f.coords, f.coords[0]]] }, properties: props };
    }) });
    map.getSource('roadtext')?.setData({ type: 'FeatureCollection', features: DRAWN.filter(f => f.type === 'road' && f.coords.length >= 2).map(roadTextFeature).filter(f => f.properties.text) });
    renderDims(); renderSel(); markEmpty();
    const box = $('feats');
    if (!box) return;
    if (!DRAWN.length && !GFX.length) { box.className = 'spc-note'; box.style.display = ''; box.textContent = 'Shapes drawn with the map tools appear here.'; return; }
    box.className = ''; box.style.display = 'grid'; box.style.gap = '6px';
    box.innerHTML = DRAWN.map(f => {
      const meta = f.type === 'point' ? (() => { const [x, y] = toXY(code, f.coords[0][0], f.coords[0][1]); return `X ${fmt(x)} · Y ${fmt(y)}`; })()
        : f.type === 'line' || f.type === 'road' ? `${f.coords.length} points · ${fmt(lengthOf(f.coords), 2)} m`
        : `${f.coords.length} corners · ${fmt(areaOf(f.coords), 2)} m² (${fmt(areaOf(f.coords) / 10000, 4)} ha) · perimeter ${fmt(lengthOf([...f.coords, f.coords[0]]), 2)} m`;
      return `<div class="spc-feat"><input type="text" value="${esc(f.name)}" data-name="${f.id}" aria-label="Name">`
        + `<span>${f.type === 'road' ? `<button type="button" class="spc-ib" data-road="${f.id}" title="Road properties: label, width, label above / below" aria-label="Road properties"><i class="fas fa-sliders"></i></button> ` : ''}<button type="button" class="spc-ib" data-zoom="${f.id}" title="Zoom to it"><i class="fas fa-location-crosshairs"></i></button> <button type="button" class="spc-ib" data-del="${f.id}" title="Delete" aria-label="Delete"><i class="fas fa-xmark"></i></button></span>`
        + `<span class="meta">${esc(NAMES[f.type])}: ${meta}</span></div>`;
    }).join('');
    box.querySelectorAll('[data-name]').forEach(i => i.onchange = () => { const f = DRAWN.find(d => d.id == i.dataset.name); f.name = i.value.trim() || f.name; renderDrawn(); });
    // As the bin: the layer must be being edited, and the shape's properties show first.
    box.querySelectorAll('[data-del]').forEach(b => b.onclick = () => { selectShape({ set: 'd', id: +b.dataset.del }); deleteSelected(); });
    if (GFX.length) box.insertAdjacentHTML('beforeend', GFX.map(g => `<div class="spc-feat"><span><b>${esc(g.name)}</b></span><span><button type="button" class="spc-ib" data-gdel="${g.id}" title="Delete" aria-label="Delete"><i class="fas fa-xmark"></i></button></span><span class="meta">Map Graphics · for looks only, not sent with the plan</span></div>`).join(''));
    box.querySelectorAll('[data-gdel]').forEach(b => b.onclick = () => { selectShape({ set: 'g', id: +b.dataset.gdel }); deleteSelected(); });
    box.querySelectorAll('[data-road]').forEach(b => b.onclick = () => { const f = DRAWN.find(d => d.id == b.dataset.road); if (f) roadProps([f]); });
    box.querySelectorAll('[data-zoom]').forEach(b => b.onclick = () => { const f = DRAWN.find(d => d.id == b.dataset.zoom), bb = new maplibregl.LngLatBounds(); f.coords.forEach(c => bb.extend(c)); map.fitBounds(bb, { padding: 80, maxZoom: 19.75, duration: 500 }); });
  }
  function wireDrawing() {
    map.on('mousemove', e => { if (!tool || tool === 'select' || tool === 'g-free') return; hover = snapAt(e.point) || { c: [e.lngLat.lng, e.lngLat.lat], kind: null }; renderDraft(); info(); });
    map.on('click', e => {
      if (!tool) return;
      if (tool === 'select') { pickAt(e.point); return; }
      const s = snapAt(e.point), c = s ? s.c : [e.lngLat.lng, e.lngLat.lat];
      if (tool === 'point') { addDrawn('point', [c]); return; }
      // Text, as ArcMap: placed as "Text", its Properties open at once to type it (Kunle, 2026-11-23).
      if (tool === 'g-text') { const g = addGfx({ type: 'text', coords: [c], text: 'Text' }); gfxProps(g, true); return; }
      if (tool === 'g-north') { addGfx({ type: 'north', coords: [c] }); return; }
      if (tool === 'g-marker') { addGfx({ type: 'marker', coords: [c] }); return; }
      if (tool === 'g-free') return;   // drawn by dragging
      if (['g-arrow', 'g-box', 'g-circle', 'g-ellipse'].includes(tool) && draft.length === 1) { draft.push(c); finishDraft(); return; }
      if (tool === 'polygon' && draft.length >= 3) { const p0 = map.project(draft[0]); if (Math.hypot(p0.x - e.point.x, p0.y - e.point.y) <= SNAP_PX) { finishDraft(); return; } }
      const last = draft[draft.length - 1];
      if (!last || last[0] !== c[0] || last[1] !== c[1]) draft.push(c);
      renderDraft(); info();
    });
    map.on('dblclick', e => {
      if (tool && ['line', 'polygon', 'road', 'g-poly', 'g-line', 'g-curve'].includes(tool)) { e.preventDefault(); finishDraft(); return; }
      // A graphic double-clicked (no drawing tool, or Select): its Properties, as in ArcMap.
      if (!tool || tool === 'select') { const g = gfxAt(e.point); if (g) { e.preventDefault(); selectShape({ set: 'g', id: g.id }); gfxProps(g); } }
    });
    // A graphic right-clicked: its menu (ArcMap sample 04).
    map.on('contextmenu', e => {
      if (tool && tool !== 'select') return;
      const g = gfxAt(e.point);
      if (g) { e.preventDefault(); selectShape({ set: 'g', id: g.id }); gfxMenu(g, e.originalEvent); return; }
      const ft = featAt(e.point);
      if (ft) { e.preventDefault(); selectShape({ set: 'f', layer: ft.l.id, id: ft.f.id }); featMenu(ft.l, ft.f, e.originalEvent); return; }
      const pl = planPlotAt(e.point);
      if (pl) { e.preventDefault(); showMenu([{ head: pl.name }, { label: 'Add access road', icon: 'fa-road', hint: pl.line ? 'along this line' : 'on the sides you choose', run: () => addRoadAlong(pl.name, pl.ring, pl.line) }], null, e.originalEvent); }
    });
    // FreeHand: press and drag; the map does not pan meanwhile.
    let freeOn = false;
    map.on('mousedown', e => { if (tool !== 'g-free') return; e.preventDefault(); freeOn = true; map.dragPan.disable(); draft = [[e.lngLat.lng, e.lngLat.lat]]; });
    map.on('mousemove', e => { if (!freeOn) return; const c = [e.lngLat.lng, e.lngLat.lat], l = draft[draft.length - 1], p = map.project(l);
      if (Math.hypot(p.x - e.point.x, p.y - e.point.y) >= 3) { draft.push(c); renderDraft(); } });
    const freeEnd = () => { if (!freeOn) return; freeOn = false; map.dragPan.enable(); if (draft.length >= 2) addGfx({ type: 'free', coords: draft.slice() }); draft = []; hover = null; renderDraft(); info(); };
    map.on('mouseup', freeEnd); window.addEventListener('mouseup', freeEnd);
    map.on('move', scaleTag); scaleTag();
  }

  /* ---------- select and delete, sizes, Map Graphics (CR 201102026 items 1b, 1c, 1g) ---------- */
  const GFX = [];   // cosmetic only: never sent with the plan, never exported
  const GNAMES = { text: 'Text', arrow: 'Arrow', box: 'Rectangle', north: 'North arrow', poly: 'Polygon', circle: 'Circle', ellipse: 'Ellipse', line: 'Line', curve: 'Curve', free: 'FreeHand', marker: 'Marker' };
  let gseq = 0, selected = null;   // selected: { set: 'd' | 'g', id, name }
  const mPerDeg = 111320;
  const offset = (c, dx, dy) => [c[0] + dx / (mPerDeg * Math.cos(c[1] * Math.PI / 180)), c[1] + dy / mPerDeg];
  const toM = (o, c) => [(c[0] - o[0]) * mPerDeg * Math.cos(o[1] * Math.PI / 180), (c[1] - o[1]) * mPerDeg];
  const mPerPx = (lat, z) => 40075016.686 * Math.cos(lat * Math.PI / 180) / (512 * Math.pow(2, z));
  function boxOf(a, b) { return [a, [b[0], a[1]], b, [a[0], b[1]]]; }
  function addGfx(g) {
    gseq++;
    const it = Object.assign({ id: gseq, z0: map.getZoom(), name: `${GNAMES[g.type]} ${gseq}` }, g, g.text ? { name: `Text: ${g.text}` } : {});
    GFX.push(it);
    renderGfx(); renderDrawn();
    return it;
  }
  // A circle / ellipse as a ring of points (metres on the ground round its centre).
  const ringAround = (c, rx, ry, n = 72) => { const r = []; for (let i = 0; i <= n; i++) { const a = i / n * 2 * Math.PI; r.push(offset(c, rx * Math.cos(a), ry * Math.sin(a))); } return r; };
  const circleOf = (c, e) => { const v = toM(c, e), r = Math.hypot(v[0], v[1]); return ringAround(c, r, r); };
  const ellipseOf = (a, b) => { const c = [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2], v = toM(a, b); return ringAround(c, Math.abs(v[0]) / 2, Math.abs(v[1]) / 2); };
  // A curve through the clicked points (Catmull-Rom).
  function curveOf(pts) {
    if (pts.length < 3) return pts;
    const out = [], P = [pts[0], ...pts, pts[pts.length - 1]];
    for (let i = 1; i < P.length - 2; i++) {
      for (let k = 0; k < 12; k++) {
        const t = k / 12, t2 = t * t, t3 = t2 * t, f = j => 0.5 * ((2 * P[i][j]) + (-P[i - 1][j] + P[i + 1][j]) * t + (2 * P[i - 1][j] - 5 * P[i][j] + 4 * P[i + 1][j] - P[i + 2][j]) * t2 + (-P[i - 1][j] + 3 * P[i][j] - 3 * P[i + 1][j] + P[i + 2][j]) * t3);
        out.push([f(0), f(1)]);
      }
    }
    out.push(pts[pts.length - 1]);
    return out;
  }
  const GFX_CLOSED = ['box', 'poly', 'circle', 'ellipse'];
  function gfxFeatures() {
    const out = [];
    GFX.forEach(g => {
      const p = { set: 'g', fid: g.id, name: g.name, z0: g.z0, gt: g.type, ...(g.lc ? { lc: g.lc } : {}), ...(g.lw ? { lw: +g.lw } : {}), ...(g.fc && !g.noFill ? { fc: g.fc } : {}), ...(g.ms ? { ms: +g.ms } : {}) };
      if (g.type === 'text') out.push({ type: 'Feature', geometry: { type: 'Point', coordinates: g.coords[0] },
        properties: { ...p, text: g.text, size: +g.size || 14, tc: g.tc || '#111827', rot: -(+g.angle || 0), fs: g.style || 'medium', al: g.align || 'center', ls: +g.spacing || 0, hw: g.halo === false ? 0 : 1.5 } });
      else if (g.type === 'marker') out.push({ type: 'Feature', geometry: { type: 'Point', coordinates: g.coords[0] }, properties: p });
      else if (GFX_CLOSED.includes(g.type)) {
        const ring = g.type === 'circle' ? circleOf(g.coords[0], g.coords[1]) : g.type === 'ellipse' ? ellipseOf(g.coords[0], g.coords[1]) : [...g.coords, g.coords[0]];
        out.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: [ring] }, properties: p });
      } else if (g.type === 'line' || g.type === 'free') out.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: g.coords }, properties: p });
      else if (g.type === 'curve') out.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: curveOf(g.coords) }, properties: p });
      else if (g.type === 'arrow') {
        const [a, b] = g.coords, v = toM(a, b), len = Math.hypot(v[0], v[1]) || 1, head = Math.min(len * 0.3, 18 * mPerPx(b[1], g.z0));
        const ux = v[0] / len, uy = v[1] / len, side = (ang) => { const cs = Math.cos(ang), sn = Math.sin(ang); return offset(b, -head * (ux * cs - uy * sn), -head * (ux * sn + uy * cs)); };
        out.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: [a, b] }, properties: p });
        out.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: [side(0.45), b, side(-0.45)] }, properties: p });
      } else if (g.type === 'north') {
        // As on a printed plan: a tall arrow, one half filled, with N above it.
        const c = g.coords[0], h = 56 * mPerPx(c[1], g.z0), w = h * 0.22, tip = offset(c, 0, h), l = offset(c, -w, 0), r = offset(c, w, 0);
        out.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: [[tip, l, c, tip]] }, properties: { ...p, fill: '#111827', fc: undefined } });
        out.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: [[tip, c, r, tip]] }, properties: { ...p, fill: '#ffffff', fc: undefined } });
        out.push({ type: 'Feature', geometry: { type: 'Point', coordinates: offset(c, 0, h * 1.22) }, properties: { ...p, text: 'N', size: 16 } });
      }
    });
    return out;
  }
  function renderGfx() { if (mapReady) map.getSource('gfx').setData({ type: 'FeatureCollection', features: gfxFeatures() }); renderSel(); markEmpty(); }
  // Sizes: each side's length at its middle, turned along the side, and the area inside a parcel.
  function renderDims() {
    if (!mapReady) return;
    const feats = [];
    if ($('dimsOn')?.checked !== false) DRAWN.filter(f => f.type !== 'point').forEach(f => {
      const ring = f.type === 'polygon' ? [...f.coords, f.coords[0]] : f.coords;
      for (let i = 1; i < ring.length; i++) {
        const a = ring[i - 1], b = ring[i], d = metres(a, b);
        if (d < 0.01) continue;
        const v = toM(a, b);
        let rot = 90 - Math.atan2(v[1], v[0]) * 180 / Math.PI - 90;
        if (rot > 90) rot -= 180; if (rot < -90) rot += 180;
        feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2] }, properties: { t: 'side', rot, label: fmt(d, 2) + 'm' } });
      }
      if (f.type === 'polygon' && f.coords.length >= 3) {
        const n = f.coords.length, cx = f.coords.reduce((s, c) => s + c[0], 0) / n, cy = f.coords.reduce((s, c) => s + c[1], 0) / n, a = areaOf(f.coords);
        feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [cx, cy] }, properties: { t: 'area', rot: 0, label: `${fmt(a / 10000, 4)}ha\n${fmt(a, 2)} m²` } });
      }
    });
    map.getSource('dims').setData({ type: 'FeatureCollection', features: feats });
  }
  if ($('dimsOn')) $('dimsOn').onchange = renderDims;
  // The map scale at the centre, as on a printed plan (1 : 1,000).
  // Data View: on a 96 dpi screen. Layout View: on the page (paper), as ArcMap shows it (user, 2026-11-25).
  const SCREEN_M_PER_PX = 0.0002645833;
  const paperMPerPx = () => LO.view === 'layout' ? 0.001 / LO.ppm : SCREEN_M_PER_PX;
  const mapScale = () => mPerPx(map.getCenter().lat, map.getZoom()) / paperMPerPx();
  function scaleTag() {
    LO.dirty();
    const el = $('scaleTag'); if (!el || !map || document.activeElement === el) return;
    el.value = '1:' + Math.round(mapScale()).toLocaleString('en-GB');
  }
  // A typed scale: "1:2500", "2500", "1 : 2,500".
  function setMapScale(text) {
    const m = String(text || '').replace(/[\s,]/g, '').match(/^(?:1:)?(\d+(?:\.\d+)?)$/), n = m ? parseFloat(m[1]) : 0;
    if (!map || !(n >= 1)) { scaleTag(); if (n === 0 && String(text || '').trim()) topMsg('Type a scale such as 1:2500.'); return; }
    map.jumpTo({ zoom: Math.log2(40075016.686 * Math.cos(map.getCenter().lat * Math.PI / 180) / (512 * n * paperMPerPx())) });
    scaleTag();
  }
  if ($('scaleTag')) {
    const el = $('scaleTag');
    el.addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); setMapScale(el.value); el.blur(); } else if (ev.key === 'Escape') { el.blur(); scaleTag(); } });
    el.addEventListener('focus', () => el.select());
    el.addEventListener('blur', () => setTimeout(scaleTag, 0));
    $('scaleList').onclick = ev => { ev.stopPropagation();
      showMenu([500, 1000, 2500, 5000, 10000, 24000, 50000, 100000, 250000, 500000, 1000000].map(n => ({ label: '1:' + n.toLocaleString('en-GB'), run: () => { setMapScale(n); } })), $('scaleBox')); };
  }
  /* Graphic Properties and menu (Kunle, 2026-11-23, Recording 88; ArcMap samples 03, 04): double-click a graphic for
   | its Properties (Text and Size and Position for text; Symbol and Size and Position for shapes), right-click it for
   | its menu. Shown as it is changed; Cancel (or closing) puts it back. */
  function gfxAt(pt) {
    const box = [[pt.x - 5, pt.y - 5], [pt.x + 5, pt.y + 5]];
    const ids = ['gtext', 'gfx-pt', 'gfx-text', 'gfx-line', 'gfx-outline', 'gfx-fill'].filter(id => map.getLayer(id));
    const hit = map.queryRenderedFeatures(box, { layers: ids }).find(f => f.properties && f.properties.set === 'g');
    return hit ? GFX.find(g => g.id === +hit.properties.fid) || null : null;
  }
  // The middle of a graphic (for Size and Position, and to move it).
  const gfxCentre = g => { const cs = g.coords; return [cs.reduce((t, c) => t + c[0], 0) / cs.length, cs.reduce((t, c) => t + c[1], 0) / cs.length]; };
  function gfxProps(g, isNew, forDelete) {
    if (!g) return;
    const before = JSON.parse(JSON.stringify(g)), isText = g.type === 'text', closed = GFX_CLOSED.includes(g.type), isMarker = g.type === 'marker';
    const code = gridCode(), [cx, cy] = toXY(code, ...gfxCentre(g));
    const pane = isText ? `
        <label>Text<textarea data-g="text" rows="3" maxlength="400" style="width:100%;border:1px solid #cbd5e1;border-radius:6px;padding:6px 8px;font:inherit;margin-top:4px">${esc(g.text || '')}</textarea></label>
        <div class="spc-fl-g">
          <label>Font<select data-g="style"><option value="medium">Noto Sans</option><option value="regular">Noto Sans Light</option><option value="italic">Noto Sans Italic</option></select></label>
          <label>Size (pt)<input type="number" data-g="size" min="6" max="120" step="1" value="${esc(g.size || 14)}"></label>
          <label>Colour<input type="color" data-g="tc" value="${esc(g.tc || '#111827')}" style="height:38px;padding:2px"></label>
          <label>Alignment<select data-g="align"><option value="left">Left</option><option value="center">Centre</option><option value="right">Right</option></select></label>
          <label>Angle (degrees)<input type="number" data-g="angle" min="-360" max="360" step="0.5" value="${esc(g.angle || 0)}"></label>
          <label>Character spacing<input type="number" data-g="spacing" min="0" max="2" step="0.05" value="${esc(g.spacing || 0)}"></label>
          <label>Halo (white outline)<select data-g="halo"><option value="1">On</option><option value="0">Off</option></select></label></div>`
      : `<div class="spc-fl-g">
          <label>${isMarker ? 'Colour' : 'Line colour'}<input type="color" data-g="lc" value="${esc(g.lc || '#111827')}" style="height:38px;padding:2px"></label>
          ${isMarker ? `<label>Size<input type="number" data-g="ms" min="2" max="30" step="1" value="${esc(g.ms || 6)}"></label>`
            : `<label>Line width<input type="number" data-g="lw" min="0.5" max="20" step="0.5" value="${esc(g.lw || 2)}"></label>`}
          ${closed ? `<label>Fill colour<input type="color" data-g="fc" value="${esc(g.fc || '#fde68a')}" style="height:38px;padding:2px"></label>
            <label>Fill<select data-g="fill"><option value="0">No fill</option><option value="1">Filled</option></select></label>` : ''}</div>`;
    const pos = `<div class="spc-fl-g">
        <label>X (Easting), centre<input type="number" data-g="x" step="0.001" value="${cx.toFixed(3)}"></label>
        <label>Y (Northing), centre<input type="number" data-g="y" step="0.001" value="${cy.toFixed(3)}"></label>
        <label>Name<input type="text" data-g="name" maxlength="80" value="${esc(g.name)}"></label></div>
        <div class="spc-fl-note">X / Y in ${esc(GRID_NAME[code] || code)}; changing them moves the graphic.</div>`;
    const d = flDialog(`<i class="fas fa-${isText ? 'font' : 'shapes'}" style="color:#1d4ed8"></i> Properties · ${esc(g.name)}`,
      `<div class="spc-fl-tabs" role="tablist"><button type="button" role="tab" data-gtab="a">${isText ? 'Text' : 'Symbol'}</button><button type="button" role="tab" data-gtab="b">Size and Position</button></div>
       <div data-gpane="a" style="display:grid;gap:10px">${pane}</div><div data-gpane="b" style="display:grid;gap:10px" hidden>${pos}</div>`,
      `${forDelete ? '<span><button type="button" class="del" data-gdel style="color:#b91c1c"><i class="fas fa-trash-can"></i> Delete this graphic</button></span>' : ''}<button type="button" data-cancel>Cancel</button><button type="button" data-apply>Apply</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> OK</button>`, true);
    const q = k => d.querySelector(`[data-g="${k}"]`);
    if (forDelete) d.querySelector('[data-gdel]').onclick = () => { d.close(); selectShape({ set: 'g', id: g.id }); removeSelectedNow(); topMsg(`${g.name}: deleted.`); };
    const tab = t => { d.querySelectorAll('[data-gtab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.gtab === t))); d.querySelectorAll('[data-gpane]').forEach(x => { x.hidden = x.dataset.gpane !== t; }); };
    d.querySelectorAll('[data-gtab]').forEach(b => b.onclick = () => tab(b.dataset.gtab)); tab('a');
    if (isText) { q('style').value = g.style || 'medium'; q('align').value = g.align || 'center'; q('halo').value = g.halo === false ? '0' : '1'; }
    if (closed) q('fill').value = g.fc && !g.noFill ? '1' : '0';
    const num = (k, lo, hi, dflt) => { const v = parseFloat(q(k).value); return Number.isFinite(v) ? Math.min(hi, Math.max(lo, v)) : dflt; };
    const apply = () => {
      if (isText) Object.assign(g, { text: q('text').value.slice(0, 400) || ' ', style: q('style').value, size: num('size', 6, 120, 14), tc: q('tc').value,
        align: q('align').value, angle: num('angle', -360, 360, 0), spacing: num('spacing', 0, 2, 0), halo: q('halo').value === '1' });
      else {
        g.lc = q('lc').value;
        if (isMarker) g.ms = num('ms', 2, 30, 6); else g.lw = num('lw', 0.5, 20, 2);
        if (closed) { g.fc = q('fc').value; g.noFill = q('fill').value !== '1'; }
      }
      g.name = q('name').value.trim() || g.name;
      if (isText && g.name.startsWith('Text: ')) g.name = 'Text: ' + g.text.split('\n')[0].slice(0, 40);
      // Moved when its X / Y changed.
      const nx = parseFloat(q('x').value), ny = parseFloat(q('y').value);
      if (Number.isFinite(nx) && Number.isFinite(ny) && (Math.abs(nx - cx) > 0.0005 || Math.abs(ny - cy) > 0.0005)) {
        const [lon, lat] = toLL(code, nx, ny), [ox, oy] = gfxCentre(g);
        g.coords = g.coords.map(c => [c[0] + lon - ox, c[1] + lat - oy]);
      }
      renderGfx(); renderDrawn();
    };
    d.querySelectorAll('[data-g]').forEach(i => { if (i.dataset.g !== 'x' && i.dataset.g !== 'y') { i.oninput = apply; i.onchange = apply; } });
    let kept = false;
    d._onClose = () => { if (!kept) { Object.keys(g).forEach(k => delete g[k]); Object.assign(g, before); renderGfx(); renderDrawn(); } };
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-apply]').onclick = () => { apply(); Object.assign(before, JSON.parse(JSON.stringify(g))); };
    d.querySelector('[data-save]').onclick = () => { apply(); kept = true; d.close(); };
    if (isText && isNew) { const t = q('text'); t.focus(); t.select(); }
  }
  function gfxMenu(g, ev) {
    const order = top => { const i = GFX.indexOf(g); if (i < 0) return; GFX.splice(i, 1); if (top) GFX.push(g); else GFX.unshift(g); renderGfx(); };
    const nudge = (dx, dy) => { g.coords = g.coords.map(c => offset(c, dx, dy)); renderGfx(); };
    const step = () => 5 * mPerPx(gfxCentre(g)[1], map.getZoom());   // 5 screen pixels, on the ground
    showMenu([
      { head: g.name },
      { label: 'Zoom To Selected Elements', icon: 'fa-magnifying-glass-location', run: () => zoomFeats(gfxFeatures().filter(f => f.properties.fid === g.id)) },
      { label: 'Copy', icon: 'fa-copy', hint: 'a copy beside it', run: () => { const c = JSON.parse(JSON.stringify(g)); delete c.id; delete c.name; const s0 = step() * 4; c.coords = c.coords.map(x => offset(x, s0, -s0)); const n = addGfx(c); selectShape({ set: 'g', id: n.id }); } },
      { label: 'Delete', icon: 'fa-trash-can', danger: true, run: () => { selectShape({ set: 'g', id: g.id }); deleteSelected(); } },
      '-',
      { label: 'Order', icon: 'fa-layer-group', run: b => showMenu([{ head: 'Order' }, { label: 'Bring to Front', icon: 'fa-arrow-up', run: () => order(true) }, { label: 'Send to Back', icon: 'fa-arrow-down', run: () => order(false) }], b) },
      { label: 'Nudge', icon: 'fa-up-down-left-right', run: b => showMenu([{ head: 'Nudge' }, { label: 'Up', icon: 'fa-arrow-up', keep: true, run: () => nudge(0, step()) }, { label: 'Down', icon: 'fa-arrow-down', keep: true, run: () => nudge(0, -step()) },
        { label: 'Left', icon: 'fa-arrow-left', keep: true, run: () => nudge(-step(), 0) }, { label: 'Right', icon: 'fa-arrow-right', keep: true, run: () => nudge(step(), 0) }], b) },
      ...(g.type === 'text' ? [{ label: 'Rotate', icon: 'fa-rotate-right', run: b => showMenu([{ head: 'Rotate' }, { label: 'Rotate Right 90°', icon: 'fa-rotate-right', run: () => { g.angle = ((+g.angle || 0) - 90) % 360; renderGfx(); } },
        { label: 'Rotate Left 90°', icon: 'fa-rotate-left', run: () => { g.angle = ((+g.angle || 0) + 90) % 360; renderGfx(); } }], b) }] : []),
      '-',
      { label: 'Convert To Features…', icon: 'fa-shapes', run: () => { selectShape({ set: 'g', id: g.id }); convertGraphics(); } },
      { label: 'Properties…', icon: 'fa-sliders', run: () => gfxProps(g) },
    ], null, ev);
  }
  // Headless checks only (window.__SPC_DEBUG set before the page loads): a look inside, never used by the page.
  if (window.__SPC_DEBUG) window.__spc = { map: () => map, FL: () => FL, selected: () => selected };
  function pickAt(pt) {
    const box = [[pt.x - 5, pt.y - 5], [pt.x + 5, pt.y + 5]];
    const layers = ['gtext', 'gfx-pt', 'gfx-text', 'gfx-line', 'gfx-outline', 'gfx-fill', 'drawn-point', 'drawn-line', 'drawn-road', 'drawn-road-bed', 'drawn-fill'].filter(id => map.getLayer(id));
    const hit = map.queryRenderedFeatures(box, { layers }).find(f => f.properties && f.properties.set);
    if (hit) {
      selectShape({ set: hit.properties.set, id: +hit.properties.fid });
      const rd = hit.properties.set === 'd' && DRAWN.find(x => x.id === +hit.properties.fid && x.type === 'road');
      if (rd) roadProps([rd]);   // an access road: its label, width and where the label goes
      return;
    }
    // A shape saved in a feature layer (Kunle, 2026-11-23: "if I select the selection tool it is not working"): it is
    // selected and its details open (Edit / Delete); the bin on the toolbar deletes it too.
    const fl = typeof FL !== 'undefined' ? FL.flatMap(l => ['-point', '-line', '-fill'].map(x => flKey(l) + x)).filter(id => map.getLayer(id)) : [];
    const fh = fl.length ? map.queryRenderedFeatures(box, { layers: fl })[0] : null;
    selectShape(fh ? { set: 'f', layer: fh.properties._layer, id: fh.properties._fid } : null);
    if (fh) flPopup(fh, map.unproject(pt));
  }
  function selectShape(s) {
    let item = null;
    if (s && s.set === 'f') {
      const l = FL.find(x => String(x.id) === String(s.layer)), f = l && l.features.features.find(x => x.id === s.id);
      item = f ? { id: f.id, name: flName(l), layer: l.id } : null;
    } else if (s) item = (s.set === 'g' ? GFX : DRAWN).find(x => x.id === s.id);
    selected = item ? { set: s.set, id: item.id, name: item.name, layer: item.layer } : null;
    delSync();
    renderSel(); if (map) info();
  }
  function renderSel() {
    if (!mapReady) return;
    let feats = [];
    if (selected && selected.set === 'd') feats = (srcData('drawn')?.features || []).filter(f => f.properties.fid === selected.id);
    if (selected && selected.set === 'g') feats = gfxFeatures().filter(f => f.properties.fid === selected.id).map(f => f.geometry.type === 'Polygon' ? { ...f, geometry: { type: 'LineString', coordinates: f.geometry.coordinates[0] } } : f);
    if (selected && selected.set === 'f') {
      const l = FL.find(x => String(x.id) === String(selected.layer)), f = l && l.features.features.find(x => x.id === selected.id);
      if (f) feats = [f.geometry.type === 'Polygon' ? { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: f.geometry.coordinates[0] } } : { type: 'Feature', properties: {}, geometry: f.geometry }];
    }
    map.getSource('sel').setData({ type: 'FeatureCollection', features: feats });
  }
  /* Edit session (Kunle, 2026-11-23, Recording 88: "that delete should always be greyed out until you are in edit mode").
   | Start Editing picks the layers to edit (feature layers you may change, and this plan's digitized plot and access
   | roads); a shape can be deleted only from a layer being edited. Graphics are not features: they need no edit session.
   | Every delete shows the shape's or graphic's properties first, and is confirmed there. */
  const EDITING = new Set();   // ToC keys of the layers being edited ('plot', 'roads', 'fl-<id>')
  const editKeyOfSel = () => !selected ? null : selected.set === 'f' ? 'fl-' + selected.layer
    : selected.set === 'd' ? ((DRAWN.find(x => x.id === selected.id) || {}).type === 'road' ? 'roads' : 'plot') : null;
  // Why the selected shape cannot be deleted now ('' = it can).
  function delBlock() {
    if (!selected) return 'Select a shape or graphic first.';
    if (selected.set === 'g') return '';
    const k = editKeyOfSel(), e = ENTRY[k];
    if (selected.set === 'f') {
      const l = FL.find(x => String(x.id) === String(selected.layer)), f = l && l.features.features.find(x => x.id === selected.id);
      if (l && !(l.local || f?.properties?._mine)) return 'Only the person who drew this shape (or a Super Admin) can delete it.';
    }
    return EDITING.has(k) ? '' : `Start editing ${e ? e.name : 'its layer'} first (Editor on the toolbar, or the layer's menu).`;
  }
  function delSync() {
    const b = $('delSel'); if (!b) return;
    const why = delBlock(); b.disabled = !!why;
    b.title = why || `Delete ${selected ? selected.name : ''}: its properties show first (Delete key)`;
  }
  const editables = () => [
    ...['plot', 'roads'].filter(k => ENTRY[k]).map(k => ({ key: k, name: 'This plan: ' + ENTRY[k].name })),
    ...(typeof FL !== 'undefined' ? FL : []).filter(l => l.can_manage || l.local || l.features.features.some(f => f.properties._mine)).map(l => ({ key: flKey(l), name: flName(l) })),
  ];
  function setEditing(keys, on) {
    keys.forEach(k => { if (on) EDITING.add(k); else EDITING.delete(k); });
    const b = $('editBtn');
    if (b) { b.classList.toggle('active', EDITING.size > 0); b.title = EDITING.size ? `Editor: editing ${EDITING.size} layer(s). Click to stop or change.` : 'Editor: Start Editing (needed to delete features)'; }
    delSync(); renderToc();
  }
  function startEditing() {
    const list = editables();
    if (!list.length) { topMsg('No layer you can edit yet: draw into a layer you made first.'); return; }
    const d = flDialog('<i class="fas fa-pen-to-square" style="color:#1d4ed8"></i> Start Editing',
      `<p class="spc-fl-note" style="margin:0">Tick the layers to edit. While a layer is being edited its shapes can be deleted (their properties show first). Graphics need no edit session.</p>
       <div style="display:grid;gap:6px;max-height:320px;overflow:auto">${list.map(x => `<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-ek="${esc(x.key)}" ${EDITING.has(x.key) || !EDITING.size ? 'checked' : ''}> ${esc(x.name)}</label>`).join('')}</div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-pen-to-square"></i> Start Editing</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => {
      const on = [...d.querySelectorAll('[data-ek]')].filter(c => c.checked).map(c => c.dataset.ek);
      if (!on.length) { d.err('Tick at least one layer.'); return; }
      EDITING.clear(); setEditing(on, true); d.close(); topMsg(`Editing ${on.length} layer(s). Select a shape, then Delete.`);
    };
  }
  function editorMenu(btn) {
    if (!EDITING.size) { startEditing(); return; }
    showMenu([{ head: 'Editor' }, ...[...EDITING].map(k => ({ label: (ENTRY[k] || {}).name || k, icon: 'fa-pen', hint: 'being edited' })), '-',
      { label: 'Change the layers…', icon: 'fa-list-check', run: startEditing },
      { label: 'Stop Editing', icon: 'fa-circle-stop', danger: true, run: () => { setEditing([...EDITING], false); topMsg('Editing stopped.'); } }], btn);
  }
  // A drawn shape's (this plan's) properties, with Delete.
  function drawnProps(f) {
    const len = f.type !== 'point' ? lengthOf(f.type === 'polygon' ? [...f.coords, f.coords[0]] : f.coords) : null, area = f.type === 'polygon' ? areaOf(f.coords) : null;
    const rows = [['Name', f.name], ['Kind', NAMES[f.type]], ['Points', f.coords.length], ...(len !== null ? [[f.type === 'polygon' ? 'Perimeter' : 'Length', fmt(len, 2) + ' m']] : []),
      ...(area !== null ? [['Area', `${fmt(area, 2)} m² (${fmt(area / 10000, 4)} ha)`]] : []), ...(f.type === 'road' ? [['Label', f.label ?? ROAD_DEF.label], ['Width', (f.width || ROAD_DEF.width) + ' m']] : [])];
    return `<table class="spc-fl-t"><tbody>${rows.map(([k, v]) => `<tr><td><b>${esc(k)}</b></td><td>${esc(v)}</td></tr>`).join('')}</tbody></table>`;
  }
  function deleteSelected() {
    if (!selected) return;
    const why = delBlock(); if (why) { topMsg(why); return; }
    if (selected.set === 'f') { const l = FL.find(x => String(x.id) === String(selected.layer)); if (l) flDeleteFeature(l, selected.id); return; }
    if (selected.set === 'g') { gfxProps(GFX.find(x => x.id === selected.id), false, true); return; }
    const f = DRAWN.find(x => x.id === selected.id); if (!f) return;
    const d = flDialog(`<i class="fas fa-trash-can" style="color:#dc2626"></i> Delete ${esc(f.name)}?`, drawnProps(f),
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go><i class="fas fa-trash-can"></i> Delete</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-go]').onclick = () => { d.close(); removeSelectedNow(); };
  }
  // After the properties were seen and Delete confirmed.
  function removeSelectedNow() {
    if (!selected) return;
    const list = selected.set === 'g' ? GFX : DRAWN, i = list.findIndex(x => x.id === selected.id);
    if (i >= 0) list.splice(i, 1);
    selected = null; delSync();
    renderGfx(); renderDrawn(); info();
  }
  if ($('delSel')) {
    $('delSel').onclick = deleteSelected;
    const eb = document.createElement('button');
    eb.type = 'button'; eb.className = 'mb'; eb.id = 'spc-editBtn'; eb.setAttribute('aria-label', 'Editor'); eb.title = 'Editor: Start Editing (needed to delete features)';
    eb.innerHTML = '<i class="fas fa-pen-to-square"></i>';
    $('delSel').before(eb);
    eb.onclick = () => editorMenu(eb);
    delSync();
  }

  // Full screen, as on the correction board: the same map over the whole window; Esc closes it.
  function setFull(on) {
    $('mapbox').classList.toggle('full', on);
    document.body.classList.toggle('spc-noscroll', on);
    $('mapFull').querySelector('span').textContent = on ? 'Exit full screen' : 'Full screen';
    $('mapFull').querySelector('i').className = on ? 'fas fa-down-left-and-up-right-to-center' : 'fas fa-up-right-and-down-left-from-center';
    setTimeout(() => map && map.resize(), 30);
  }
  $('mapFull').onclick = () => setFull(!$('mapbox').classList.contains('full'));
  $('mapFit').onclick = () => { refresh(); fitAll(); };
  document.addEventListener('keydown', e => {
    const inField = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName);
    if (selected && !inField && (e.key === 'Delete' || e.key === 'Backspace')) { e.preventDefault(); deleteSelected(); return; }
    if (tool === 'select' && !inField && e.key === 'Escape') { if (selected) selectShape(null); else setTool(tool); return; }
    if (tool && !inField) {
      if (e.key === 'Enter') { e.preventDefault(); finishDraft(); return; }
      if (e.key === 'Escape') { if (draft.length) cancelDraft(); else setTool(tool); return; }
      if (e.key === 'Backspace') { e.preventDefault(); draft.pop(); renderDraft(); info(); return; }
    }
    if (e.key === 'Escape' && $('mapbox').classList.contains('full')) { e.stopPropagation(); setFull(false); }
  }, true);

  /* ---------- existing layers (user, 2026-11-15) ---------- */
  // Parcels, beacons and lines kept elsewhere (a shapefile, GeoJSON or KML, e.g. one exported here) shown over the
  // plot and snapped to. The file is read in this browser; nothing is uploaded or saved. Projected files are
  // converted with this card's own Minna definitions (an ESRI .prj leaves out the Minna datum shift, ~100 m), and
  // a file with no .prj / CRS whose numbers are X / Y is taken to be in the chosen system.
  const LYR = [], LYR_COLOURS = ['#e11d48', '#f59e0b', '#a855f7', '#0ea5e9', '#84cc16', '#f97316'];
  let lyrSeq = 0;
  function lyrParts(g, pt, line) {   // every vertex (pt) and every line / ring (line) of a geometry
    if (!g) return;
    const t = g.type, c = g.coordinates;
    if (t === 'Point') pt(c);
    else if (t === 'MultiPoint') c.forEach(pt);
    else if (t === 'LineString') { line(c); c.forEach(pt); }
    else if (t === 'MultiLineString' || t === 'Polygon') c.forEach(l => { line(l); l.forEach(pt); });
    else if (t === 'MultiPolygon') c.forEach(p => p.forEach(l => { line(l); l.forEach(pt); }));
    else if (t === 'GeometryCollection') g.geometries.forEach(x => lyrParts(x, pt, line));
  }
  function mapCoords(g, fn) {
    const deep = c => typeof c[0] === 'number' ? fn(c) : c.map(deep);
    if (!g) return g;
    if (g.type === 'GeometryCollection') return { type: g.type, geometries: g.geometries.map(x => mapCoords(x, fn)) };
    return { type: g.type, coordinates: deep(g.coordinates) };
  }
  // The coordinate system of a .prj (ESRI WKT) or a GeoJSON crs name: one of the card's systems, 'll' for
  // latitude / longitude, or null when it says nothing we know.
  function systemOf(text) {
    const t = String(text || '').toUpperCase().replace(/[\s_]+/g, ' ');
    if (!t.trim()) return null;
    const m = t.match(/EPSG\D*(\d{4,5})/);
    if (m && (GRID_NAME[m[1]] || m[1] === '4326')) return m[1] === '4326' ? 'll' : m[1];
    if (!/PROJCS|PROJCRS/.test(t)) return /GEOGCS|GEOGCRS|CRS84|WGS 84/.test(t) ? 'll' : null;
    if (/MID BELT/.test(t)) return '26392';
    if (/WEST BELT/.test(t)) return '26391';
    if (/EAST BELT/.test(t)) return '26393';
    if (/UTM ZONE 32N|UTM 32N/.test(t)) return /MINNA/.test(t) ? '26332' : '32632';
    return null;
  }
  function toLatLon(fc, sys, prj) {   // sys: a card system, 'll', or null (look at the numbers)
    let first = null;
    fc.features.forEach(f => lyrParts(f.geometry, c => { first = first || c; }, () => {}));
    if (!first) return fc;
    const looksXY = Math.abs(first[0]) > 180 || Math.abs(first[1]) > 90;
    if (sys === 'll' || (!sys && !looksXY)) return fc;
    let conv = null, used = sys;
    if (sys) conv = c => toLL(sys, c[0], c[1]);
    else if (prj) { try { const p = proj4(prj, 'EPSG:4326'); conv = c => p.forward([c[0], c[1]]); used = 'its .prj'; } catch (e) { conv = null; } }
    if (!conv) { used = gridCode(); conv = c => toLL(used, c[0], c[1]); }
    fc.features = fc.features.map(f => ({ ...f, geometry: mapCoords(f.geometry, conv) }));
    fc._from = GRID_NAME[used] || used;
    return fc;
  }
  // A .zip read with the browser's own inflate (stored or deflated entries).
  async function unzip(buf) {
    const v = new DataView(buf), out = {};
    let e = buf.byteLength - 22;
    while (e >= 0 && v.getUint32(e, true) !== 0x06054b50) e--;
    if (e < 0) throw new Error('not a zip file');
    let p = v.getUint32(e + 16, true);
    const n = v.getUint16(e + 10, true), dec = new TextDecoder();
    for (let i = 0; i < n; i++) {
      const method = v.getUint16(p + 10, true), size = v.getUint32(p + 20, true), nl = v.getUint16(p + 28, true), xl = v.getUint16(p + 30, true), cl = v.getUint16(p + 32, true), off = v.getUint32(p + 42, true);
      const name = dec.decode(new Uint8Array(buf, p + 46, nl));
      p += 46 + nl + xl + cl;
      if (name.endsWith('/')) continue;
      const start = off + 30 + v.getUint16(off + 26, true) + v.getUint16(off + 28, true), raw = new Uint8Array(buf, start, size);
      out[name] = method === 0 ? raw.slice().buffer
        : await new Response(new Blob([raw]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).arrayBuffer();
    }
    return out;
  }
  // A .zip of the given files, stored (no compression); used to rewrite the shapefile export's .prj.
  const CRC = (() => { const t = new Uint32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
  const crc32 = u => { let c = 0xFFFFFFFF; for (let i = 0; i < u.length; i++) c = CRC[(c ^ u[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; };
  function zipStore(files) {
    const enc = new TextEncoder(), parts = [], dir = [];
    let off = 0;
    Object.entries(files).forEach(([name, data]) => {
      const u = data instanceof Uint8Array ? data : new Uint8Array(data), nm = enc.encode(name), c = crc32(u);
      const h = new DataView(new ArrayBuffer(30));
      h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint32(14, c, true); h.setUint32(18, u.length, true); h.setUint32(22, u.length, true); h.setUint16(26, nm.length, true);
      const d = new DataView(new ArrayBuffer(46));
      d.setUint32(0, 0x02014b50, true); d.setUint16(4, 20, true); d.setUint16(6, 20, true); d.setUint32(16, c, true); d.setUint32(20, u.length, true); d.setUint32(24, u.length, true); d.setUint16(28, nm.length, true); d.setUint32(42, off, true);
      parts.push(h, nm, u); dir.push(d, nm); off += 30 + nm.length + u.length;
    });
    const size = dir.reduce((s, x) => s + x.byteLength, 0), e = new DataView(new ArrayBuffer(22)), n = Object.keys(files).length;
    e.setUint32(0, 0x06054b50, true); e.setUint16(8, n, true); e.setUint16(10, n, true); e.setUint32(12, size, true); e.setUint32(16, off, true);
    return new Blob([...parts, ...dir, e]);
  }
  // The .prj ArcGIS writes for each of the card's systems (taken from GDAL, ESRI WKT).
  const PRJ = {
    26332: "PROJCS[\"Minna_UTM_Zone_32N\",GEOGCS[\"GCS_Minna\",DATUM[\"D_Minna\",SPHEROID[\"Clarke_1880_RGS\",6378249.145,293.465]],PRIMEM[\"Greenwich\",0.0],UNIT[\"Degree\",0.0174532925199433]],PROJECTION[\"Transverse_Mercator\"],PARAMETER[\"False_Easting\",500000.0],PARAMETER[\"False_Northing\",0.0],PARAMETER[\"Central_Meridian\",9.0],PARAMETER[\"Scale_Factor\",0.9996],PARAMETER[\"Latitude_Of_Origin\",0.0],UNIT[\"Meter\",1.0]]",
    26391: "PROJCS[\"Nigeria_West_Belt\",GEOGCS[\"GCS_Minna\",DATUM[\"D_Minna\",SPHEROID[\"Clarke_1880_RGS\",6378249.145,293.465]],PRIMEM[\"Greenwich\",0.0],UNIT[\"Degree\",0.0174532925199433]],PROJECTION[\"Transverse_Mercator\"],PARAMETER[\"False_Easting\",230738.26],PARAMETER[\"False_Northing\",0.0],PARAMETER[\"Central_Meridian\",4.5],PARAMETER[\"Scale_Factor\",0.99975],PARAMETER[\"Latitude_Of_Origin\",4.0],UNIT[\"Meter\",1.0]]",
    26392: "PROJCS[\"Nigeria_Mid_Belt\",GEOGCS[\"GCS_Minna\",DATUM[\"D_Minna\",SPHEROID[\"Clarke_1880_RGS\",6378249.145,293.465]],PRIMEM[\"Greenwich\",0.0],UNIT[\"Degree\",0.0174532925199433]],PROJECTION[\"Transverse_Mercator\"],PARAMETER[\"False_Easting\",670553.98],PARAMETER[\"False_Northing\",0.0],PARAMETER[\"Central_Meridian\",8.5],PARAMETER[\"Scale_Factor\",0.99975],PARAMETER[\"Latitude_Of_Origin\",4.0],UNIT[\"Meter\",1.0]]",
    26393: "PROJCS[\"Nigeria_East_Belt\",GEOGCS[\"GCS_Minna\",DATUM[\"D_Minna\",SPHEROID[\"Clarke_1880_RGS\",6378249.145,293.465]],PRIMEM[\"Greenwich\",0.0],UNIT[\"Degree\",0.0174532925199433]],PROJECTION[\"Transverse_Mercator\"],PARAMETER[\"False_Easting\",1110369.7],PARAMETER[\"False_Northing\",0.0],PARAMETER[\"Central_Meridian\",12.5],PARAMETER[\"Scale_Factor\",0.99975],PARAMETER[\"Latitude_Of_Origin\",4.0],UNIT[\"Meter\",1.0]]",
    32632: "PROJCS[\"WGS_1984_UTM_Zone_32N\",GEOGCS[\"GCS_WGS_1984\",DATUM[\"D_WGS_1984\",SPHEROID[\"WGS_1984\",6378137.0,298.257223563]],PRIMEM[\"Greenwich\",0.0],UNIT[\"Degree\",0.0174532925199433]],PROJECTION[\"Transverse_Mercator\"],PARAMETER[\"False_Easting\",500000.0],PARAMETER[\"False_Northing\",0.0],PARAMETER[\"Central_Meridian\",9.0],PARAMETER[\"Scale_Factor\",0.9996],PARAMETER[\"Latitude_Of_Origin\",0.0],UNIT[\"Meter\",1.0]]",
  };

  // Shapefile parts by name (each .shp with its .dbf / .prj / .cpg) -> FeatureCollections.
  function fromShapefiles(files) {
    const base = n => n.replace(/\.[^./\\]+$/, '').toLowerCase(), ext = n => ((n.match(/\.([^.]+)$/) || [])[1] || '').toLowerCase();
    const by = {}, dec = new TextDecoder();
    Object.entries(files).forEach(([n, b]) => { if (/(^|\/)__MACOSX\//.test(n)) return; (by[base(n)] = by[base(n)] || {})[ext(n)] = b; });
    return Object.entries(by).filter(([, p]) => p.shp).map(([n, p]) => {
      const prj = p.prj ? dec.decode(p.prj) : '', geoms = shp.parseShp(p.shp);
      const fc = p.dbf ? shp.combine([geoms, shp.parseDbf(p.dbf, p.cpg ? dec.decode(p.cpg) : undefined)])
        : { type: 'FeatureCollection', features: geoms.map(g => ({ type: 'Feature', geometry: g, properties: {} })) };
      fc.fileName = n.split('/').pop() + '.shp';
      return toLatLon(fc, systemOf(prj), prj);
    });
  }
  function fromKml(text) {
    const doc = new DOMParser().parseFromString(text, 'application/xml');
    const pts = s => s.trim().split(/\s+/).map(t => t.split(',').slice(0, 2).map(Number)).filter(c => c.length === 2 && !c.some(isNaN));
    const feats = [];
    doc.querySelectorAll('Placemark').forEach(pm => {
      const props = { name: (pm.querySelector('name')?.textContent || '').trim() };
      pm.querySelectorAll('ExtendedData Data').forEach(d => { props[d.getAttribute('name')] = d.querySelector('value')?.textContent ?? ''; });
      pm.querySelectorAll('ExtendedData SimpleData').forEach(d => { props[d.getAttribute('name')] = d.textContent; });
      pm.querySelectorAll('Point').forEach(g => { const c = pts(g.querySelector('coordinates')?.textContent || ''); if (c.length) feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: c[0] }, properties: props }); });
      pm.querySelectorAll('LineString').forEach(g => { const c = pts(g.querySelector('coordinates')?.textContent || ''); if (c.length > 1) feats.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: c }, properties: props }); });
      pm.querySelectorAll('Polygon').forEach(g => { const rings = [...g.querySelectorAll('LinearRing coordinates')].map(r => pts(r.textContent)).filter(r => r.length > 2); if (rings.length) feats.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: rings }, properties: props }); });
    });
    return { type: 'FeatureCollection', features: feats };
  }
  function fromGeoJson(text) {
    const j = JSON.parse(text);
    const fc = j.type === 'FeatureCollection' ? j : j.type === 'Feature' ? { type: 'FeatureCollection', features: [j] } : { type: 'FeatureCollection', features: [{ type: 'Feature', geometry: j, properties: {} }] };
    return toLatLon(fc, systemOf(j.crs?.properties?.name), '');
  }
  async function readLayerFiles(list) {
    const parts = {}, out = [], dec = new TextDecoder();
    for (const f of list) {
      const n = f.name, lo = n.toLowerCase();
      if (lo.endsWith('.zip')) {
        const z = await unzip(await f.arrayBuffer()), inner = Object.keys(z);
        fromShapefiles(z).forEach(fc => { fc.fileName = `${n} › ${fc.fileName}`; out.push(fc); });
        inner.filter(k => /\.(geo)?json$/i.test(k)).forEach(k => { const fc = fromGeoJson(dec.decode(z[k])); fc.fileName = `${n} › ${k.split('/').pop()}`; out.push(fc); });
        inner.filter(k => /\.kml$/i.test(k)).forEach(k => { const fc = fromKml(dec.decode(z[k])); fc.fileName = `${n} › ${k.split('/').pop()}`; out.push(fc); });
      } else if (/\.(shp|dbf|prj|cpg)$/.test(lo)) parts[n] = await f.arrayBuffer();
      else if (/\.(geo)?json$/.test(lo)) { const fc = fromGeoJson(await f.text()); fc.fileName = n; out.push(fc); }
      else if (lo.endsWith('.kml')) { const fc = fromKml(await f.text()); fc.fileName = n; out.push(fc); }
      else throw new Error(`${n}: use a shapefile (.zip, or .shp with its .dbf and .prj), GeoJSON, KML or a zipped Geodatabase.`);
    }
    if (Object.keys(parts).length) {
      if (!Object.keys(parts).some(n => /\.shp$/i.test(n))) throw new Error('Pick the .shp too (with its .dbf and .prj).');
      fromShapefiles(parts).forEach(fc => out.push(fc));
    }
    return out;
  }
  const lyrLabel = p => { const k = Object.keys(p || {}).find(k => /^(name|beacon|beacon_no|plot|plot_no|parcel|label|id)$/i.test(k)); return k ? String(p[k] ?? '') : ''; };
  function addLayer(fc) {
    const id = 'lyr' + (++lyrSeq), colour = LYR_COLOURS[(lyrSeq - 1) % LYR_COLOURS.length];
    fc.features = fc.features.filter(f => f && f.geometry).map(f => ({ ...f, properties: { ...(f.properties || {}), _label: lyrLabel(f.properties) } }));
    const l = { id, name: fc.fileName || 'Layer', fc, colour, on: true };
    LYR.push(l);
    map.addSource(id, { type: 'geojson', data: fc });
    const before = map.getLayer('links') ? 'links' : undefined, poly = ['in', ['geometry-type'], ['literal', ['Polygon', 'MultiPolygon']]];
    map.addLayer({ id: id + '-fill', type: 'fill', source: id, filter: poly, paint: { 'fill-color': colour, 'fill-opacity': 0.12 } }, before);
    map.addLayer({ id: id + '-line', type: 'line', source: id, filter: ['!=', ['geometry-type'], 'Point'], paint: { 'line-color': colour, 'line-width': 2 } }, before);
    map.addLayer({ id: id + '-point', type: 'circle', source: id, filter: ['==', ['geometry-type'], 'Point'], paint: { 'circle-color': colour, 'circle-radius': 4.5, 'circle-stroke-color': '#fff', 'circle-stroke-width': 1.5 } }, before);
    map.addLayer({ id: id + '-label', type: 'symbol', source: id, minzoom: 15, layout: { 'text-field': ['get', '_label'], 'text-font': ['Noto Sans Medium'], 'text-size': 11, 'text-offset': [0, 1.1], 'text-anchor': 'top' },
      paint: { 'text-color': colour, 'text-halo-color': '#fff', 'text-halo-width': 1.6 } }, before);
    renderLayers(); zoomLayer(l);
  }
  function zoomLayer(l) {
    const bb = new maplibregl.LngLatBounds();
    let any = false;
    l.fc.features.forEach(f => lyrParts(f.geometry, c => { bb.extend(c); any = true; }, () => {}));
    if (any) map.fitBounds(bb, { padding: 60, maxZoom: 18, duration: 500 });
  }
  function pickLayerFile() { if (!mapReady) return; $('lyrFile').value = ''; $('lyrFile').click(); }
  $('lyrFile').onchange = async () => {
    let list = [...$('lyrFile').files];
    if (!list.length) return;
    // A zipped geodatabase opens its Catalog (read on the server); the rest are read here.
    const gdbs = [];
    for (const f of list) if (await isGdbZip(f).catch(() => false)) gdbs.push(f);
    list = list.filter(f => !gdbs.includes(f));
    gdbs.forEach(f => openCatalog(f, f.name));
    if (!list.length) return;
    try {
      const fcs = await readLayerFiles(list);
      if (!fcs.some(fc => fc.features.length)) throw new Error('no shapes were found in it.');
      fcs.filter(fc => fc.features.length).forEach(addLayer);
    } catch (e) { topMsg('That layer could not be loaded: ' + e.message); }
  };

  /* ---------- Imagery (our own tiles) ---------- */
  function addImagery() {
    const firstLabel = map.getStyle().layers.find(l => l.type === 'symbol' && !OUR.includes(l.id))?.id;
    IMAGERY.forEach(i => {
      const t = IMG_INFO[i.key];
      if (!t || map.getSource('img-' + i.key)) return;
      map.addSource('img-' + i.key, { type: 'raster', tiles: [location.origin + i.dir + '/{z}/{x}/{y}.webp'], tileSize: 256,
        minzoom: t.minzoom, maxzoom: t.maxzoom, bounds: t.bounds, attribution: 'Imagery: Kano State (KLAES)' });
      // Above the online satellite, under the basemap's labels and every layer of ours.
      map.addLayer({ id: 'img-' + i.key, type: 'raster', source: 'img-' + i.key, layout: { visibility: IMG_ON[i.key] ? 'visible' : 'none' } }, firstLabel);
    });
  }
  function showImagery(key, on) {
    IMG_ON[key] = on;
    if (mapReady && map.getLayer('img-' + key)) map.setLayoutProperty('img-' + key, 'visibility', on ? 'visible' : 'none');
  }
  function zoomImagery(key) {
    const b = IMG_INFO[key]?.bounds;
    if (b && mapReady) map.fitBounds([[b[0], b[1]], [b[2], b[3]]], { padding: 20, duration: 600 });
  }
  const imageryRows = () => IMAGERY.map(i => {
    const t = IMG_INFO[i.key];
    if (!t) return `<div class="toc-row toc-off"><input type="checkbox" disabled><span>${esc(i.name)}<small class="toc-meta">Not available yet</small></span></div>`;
    const op = IMG_FX[i.key]?.op ?? 100;
    return `<div class="toc-row" data-imgrow="${i.key}"><label class="toc-lbl"><input type="checkbox" data-img="${i.key}" ${IMG_ON[i.key] ? 'checked' : ''}><span class="sw sw-img"></span><span>${esc(i.name)}<small class="toc-meta">${esc(i.note)}${op < 100 ? ` · shown ${op}%` : ''}</small></span></label>
      <button type="button" class="tl-menu" data-img-menu="${i.key}" aria-label="Layer actions: ${esc(i.name)}" title="Layer actions"><i class="fas fa-ellipsis-vertical"></i></button></div>`;
  }).join('');
  // Action menu for our imagery (user, 2026-11-16): on/off, zoom, transparency, draw order, properties. For this map
  // only; nothing is saved.
  const IMG_FX = {};
  const fxOf = key => (IMG_FX[key] = IMG_FX[key] || { op: 100, br: 0, ct: 0 });
  function applyImgFx(key) {
    const f = fxOf(key), id = 'img-' + key;
    if (!mapReady || !map.getLayer(id)) return;
    map.setPaintProperty(id, 'raster-opacity', f.op / 100);
    // Brightness -50..50 moves the dark and light ends together; contrast -50..50 maps to -0.5..0.5.
    map.setPaintProperty(id, 'raster-brightness-min', Math.max(0, f.br / 100));
    map.setPaintProperty(id, 'raster-brightness-max', Math.min(1, 1 + f.br / 100));
    map.setPaintProperty(id, 'raster-contrast', f.ct / 100);
  }
  function imgToTop(key) {
    if (!mapReady || !map.getLayer('img-' + key)) return;
    const firstLabel = map.getStyle().layers.find(l => l.type === 'symbol' && !OUR.includes(l.id))?.id;
    // Back under the basemap's labels (or under our grid and layers when there are none), above the other imagery.
    const under = IMAGERY.map(x => 'img-' + x.key);
    const next = firstLabel || map.getStyle().layers.find(l => !under.includes(l.id) && l.type !== 'raster' && l.type !== 'background')?.id;
    map.moveLayer('img-' + key, next);
  }
  function imageryMenu(key, btn, ev) {
    const i = IMAGERY.find(x => x.key === key), t = IMG_INFO[key];
    if (!i || !t) return;
    const f = fxOf(key), other = IMAGERY.filter(x => x.key !== key && IMG_INFO[x.key]);
    showMenu([
      { head: i.name },
      { label: IMG_ON[key] ? 'Turn off' : 'Turn on', icon: IMG_ON[key] ? 'fa-eye-slash' : 'fa-eye', run: () => { showImagery(key, !IMG_ON[key]); if (IMG_ON[key]) zoomIfAway(key); renderToc(); } },
      { label: 'Zoom To Layer', icon: 'fa-magnifying-glass-location', run: () => zoomImagery(key) },
      { label: 'Zoom to full resolution', icon: 'fa-magnifying-glass-plus', hint: 'zoom ' + t.maxzoom, run: () => { const b = t.bounds; if (!IMG_ON[key]) { showImagery(key, true); renderToc(); }
        const c = map.getCenter(), inside = c.lng >= b[0] && c.lng <= b[2] && c.lat >= b[1] && c.lat <= b[3];
        map.easeTo({ center: inside ? c : [(b[0] + b[2]) / 2, (b[1] + b[3]) / 2], zoom: t.maxzoom, duration: 600 }); } },
      '-',
      { label: 'Transparency', icon: 'fa-circle-half-stroke', hint: (100 - f.op) + '%', run: b => showMenu([{ head: 'See-through: ' + i.name },
        ...[0, 25, 50, 75].map(p => ({ label: p ? p + '% see-through' : 'Solid (0%)', checked: 100 - f.op === p, run: () => { f.op = 100 - p; applyImgFx(key); renderToc(); } }))], b) },
      { label: 'Draw above the other imagery', icon: 'fa-layer-group', disabled: !other.length, run: () => imgToTop(key) },
      { label: 'Properties…', icon: 'fa-sliders', run: () => imgProps(key) },
      '-',
      { label: 'Remove', icon: 'fa-trash-can', danger: true, disabled: true, hint: 'part of the card' },
    ], btn, ev);
  }
  function imgProps(key) {
    const i = IMAGERY.find(x => x.key === key), t = IMG_INFO[key] || {}, f = fxOf(key);
    const b = t.bounds || [];
    const deg = v => (typeof v === 'number' ? v.toFixed(5) : '—');
    propsEl.innerHTML = `<div class="ph"><b><i class="fas fa-image"></i> ${esc(i.name)}</b><button type="button" class="x" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
      <div class="spc-imginfo">
        <div><span>Source</span><b>${esc(t.source || '—')}</b></div>
        <div><span>Covers</span><b>${esc(i.note)}</b></div>
        <div><span>Extent</span><b>${deg(b[0])}, ${deg(b[1])} to ${deg(b[2])}, ${deg(b[3])}</b></div>
        <div><span>Zoom levels</span><b>${t.minzoom ?? '—'} to ${t.maxzoom ?? '—'}</b></div>
        <div><span>Tiles</span><b>${(t.tiles ?? 0).toLocaleString('en')} (${esc(t.format || '')}), made ${esc(t.made || '—')}</b></div>
      </div>
      <label>Shown <input type="range" data-p="op" min="10" max="100" step="5" value="${f.op}"><span class="v">${f.op}%</span></label>
      <label>Brightness <input type="range" data-p="br" min="-50" max="50" step="5" value="${f.br}"><span class="v">${f.br}</span></label>
      <label>Contrast <input type="range" data-p="ct" min="-50" max="50" step="5" value="${f.ct}"><span class="v">${f.ct}</span></label>
      <p class="spc-note">For this map only; not saved.</p>`;
    propsEl.hidden = false;
    $('mapbody').appendChild(propsEl);
    propsEl.querySelectorAll('input[type=range]').forEach(r => r.oninput = () => {
      f[r.dataset.p] = +r.value; r.nextElementSibling.textContent = r.value + (r.dataset.p === 'op' ? '%' : ''); applyImgFx(key);
    });
    propsEl.querySelector('.x').onclick = () => { propsEl.hidden = true; renderToc(); };
  }


  /* ---------- Kano GIS layers (F:\GIS Data), 2026-11-15 ---------- */
  // PMTiles cut by resources/gis/make_vector_tiles.py, served to signed-in users only (GisTilesController).
  // The portal's parcels carry the shape, plot, block, TP plan, layout, district and LGA only (user); KLAES
  // staff also get file numbers and the deeds details. All off until ticked.
  const GIS_URL = root.dataset.gis || '', GIS_FULL = root.dataset.gisFull === '1', GIS_TABLE_URL = root.dataset.gisTable || '';
  // LGA boundaries were out "for now" (Kunle, 2026-11-23: a boundary is not a line layer). Back on 2026-11-24 from the
  // user's new files, as polygon layers: the 44 LGAs and the Kano State outline (bounds = the whole state).
  const KANO_BOUNDS = [[7.6859, 10.549], [9.3652, 12.6]];
  const GIS = [
    { key: 'parcels', name: 'Parcels', note: '41,180 plots · from zoom 12', minzoom: 12, sw: ['#f97316', 'poly'], ids: ['gis-parcels-fill', 'gis-parcels-line', 'gis-parcels-label'] },
    { key: 'beacons', name: 'Beacons', note: '87,064 named beacons · from zoom 13', minzoom: 13, sw: ['#e11d48', 'pt'], ids: ['gis-beacons', 'gis-beacons-label'] },
    { key: 'roads', name: 'Roads and streets', note: '11,867 lines · from zoom 10', minzoom: 10, sw: ['#fbbf24', 'line'], ids: ['gis-roads', 'gis-roads-label'] },
    { key: 'control-beacons', name: 'Control beacons', note: 'Kano Metro, 100 pillars', minzoom: 8, sw: ['#facc15', 'pt'], ids: ['gis-ctl', 'gis-ctl-label'] },
    { key: 'lga', name: 'LGAs', note: '44 LGAs of Kano State', minzoom: 5, bounds: KANO_BOUNDS, sw: ['#a855f7', 'poly'], ids: ['gis-lga-fill', 'gis-lga-line', 'gis-lga-label'] },
    { key: 'state', name: 'Kano State boundary', note: 'The state outline', minzoom: 4, bounds: KANO_BOUNDS, sw: ['#0f766e', 'poly'], ids: ['gis-state-fill', 'gis-state-line'] },   // no label: a tile each would repeat it
  ];
  const GIS_ON = {};
  const gisSrc = key => 'pmtiles://' + GIS_URL.replace('__LAYER__', key);
  function addGis() {
    if (!GIS_URL || map.getSource('gis-parcels')) return;
    const before = map.getLayer('grid-halo') ? 'grid-halo' : undefined;   // over the imagery, under everything of ours
    const vis = key => ({ visibility: GIS_ON[key] ? 'visible' : 'none' });
    GIS.forEach(g => map.addSource('gis-' + g.key, { type: 'vector', url: gisSrc(g.key), attribution: 'GIS: Kano State (KLAES)' }));
    const parcelLayer = GIS_FULL ? 'kano_parcels' : 'kano_parcels_public';
    map.addLayer({ id: 'gis-state-fill', type: 'fill', source: 'gis-state', 'source-layer': 'kano_state', layout: vis('state'), paint: { 'fill-color': '#0f766e', 'fill-opacity': 0.04 } }, before);
    map.addLayer({ id: 'gis-state-line', type: 'line', source: 'gis-state', 'source-layer': 'kano_state', layout: vis('state'), paint: { 'line-color': '#0f766e', 'line-width': ['interpolate', ['linear'], ['zoom'], 5, 1.5, 12, 3.5] } }, before);
    map.addLayer({ id: 'gis-lga-fill', type: 'fill', source: 'gis-lga', 'source-layer': 'kano_lga', layout: vis('lga'), paint: { 'fill-color': '#a855f7', 'fill-opacity': 0.05 } }, before);
    map.addLayer({ id: 'gis-lga-line', type: 'line', source: 'gis-lga', 'source-layer': 'kano_lga', layout: vis('lga'), paint: { 'line-color': '#a855f7', 'line-width': ['interpolate', ['linear'], ['zoom'], 6, 1, 14, 2.5] } }, before);
    map.addLayer({ id: 'gis-roads', type: 'line', source: 'gis-roads', 'source-layer': 'kano_roads', layout: vis('roads'), paint: { 'line-color': '#fbbf24', 'line-opacity': 0.85, 'line-width': ['interpolate', ['linear'], ['zoom'], 10, 0.6, 16, 3] } }, before);
    map.addLayer({ id: 'gis-parcels-fill', type: 'fill', source: 'gis-parcels', 'source-layer': parcelLayer, layout: vis('parcels'), paint: { 'fill-color': '#f97316', 'fill-opacity': 0.07 } }, before);
    map.addLayer({ id: 'gis-parcels-line', type: 'line', source: 'gis-parcels', 'source-layer': parcelLayer, layout: vis('parcels'), paint: { 'line-color': '#f97316', 'line-width': ['interpolate', ['linear'], ['zoom'], 12, 0.4, 17, 1.8] } }, before);
    map.addLayer({ id: 'gis-beacons', type: 'circle', source: 'gis-beacons', 'source-layer': 'kano_beacons', minzoom: 13, layout: vis('beacons'), paint: { 'circle-color': '#e11d48', 'circle-radius': ['interpolate', ['linear'], ['zoom'], 13, 1.6, 18, 5], 'circle-stroke-color': '#fff', 'circle-stroke-width': 0.8 } }, before);
    map.addLayer({ id: 'gis-ctl', type: 'circle', source: 'gis-control-beacons', 'source-layer': 'kano_control_beacons', layout: vis('control-beacons'), paint: { 'circle-color': '#facc15', 'circle-radius': 6, 'circle-stroke-color': '#111827', 'circle-stroke-width': 2 } }, before);
    const lbl = (id, src, layer, field, minzoom, color, extra = {}) => map.addLayer({ id, type: 'symbol', source: src, 'source-layer': layer, minzoom,
      layout: { visibility: 'none', 'text-field': ['get', field], 'text-font': ['Noto Sans Regular'], 'text-size': 11, ...extra },
      paint: { 'text-color': '#fff', 'text-halo-color': color, 'text-halo-width': 1.5 } }, before);
    lbl('gis-parcels-label', 'gis-parcels', parcelLayer, 'plotNo', 16, '#9a3412');
    lbl('gis-beacons-label', 'gis-beacons', 'kano_beacons', 'beaconName', 17, '#9f1239', { 'text-offset': [0, 1], 'text-anchor': 'top' });
    lbl('gis-roads-label', 'gis-roads', 'kano_roads', 'NAME', 15, '#92400e', { 'symbol-placement': 'line' });
    lbl('gis-ctl-label', 'gis-control-beacons', 'kano_control_beacons', 'PILLAR_NO', 13, '#713f12', { 'text-offset': [0, 1.2], 'text-anchor': 'top' });
    lbl('gis-lga-label', 'gis-lga', 'kano_lga', 'NAME_1', 8, '#6b21a8');
    GIS.forEach(g => { if (GIS_ON[g.key]) showGis(g.key, true); });

    // Click a parcel, a beacon, a control pillar, an LGA or the state (no drawing tool on): what the layer holds.
    // One card per click: the smallest thing under the pointer wins (beacon, pillar, parcel, LGA, state). The LGA and
    // state areas cover the whole map, so they give way to anything else drawn there.
    const ours = ['register', 'ref', 'sv', 'drawn-point'];
    const PICK = ['gis-beacons', 'gis-ctl', 'gis-parcels-fill', 'gis-lga-fill', 'gis-state-fill'];
    const AREA = ['gis-lga-fill', 'gis-state-fill'];
    const shown = l => map.getLayer(l) && map.getLayoutProperty(l, 'visibility') === 'visible';
    PICK.forEach(id => {
      map.on('click', id, e => {
        if (tool || map.queryRenderedFeatures(e.point, { layers: ours.filter(l => map.getLayer(l)) }).length) return;
        const above = PICK.slice(0, PICK.indexOf(id)).filter(shown);
        if (above.length && map.queryRenderedFeatures(e.point, { layers: above }).length) return;
        if (AREA.includes(id) && map.queryRenderedFeatures(e.point).some(f => { const l = f.layer.id;
          return (OUR.includes(l) && !l.startsWith('grid-')) || l.startsWith('fl-') || l.startsWith('lyr'); })) return;
        gisPopup(id, e.features[0], e.lngLat);
      });
      map.on('mouseenter', id, () => { if (!tool) map.getCanvas().style.cursor = 'pointer'; });
      map.on('mouseleave', id, () => { if (!tool) map.getCanvas().style.cursor = ''; });
    });
  }
  // The pop-up card for a Kano GIS feature (user, 2026-11-15: icons and colours). Sections in the property
  // order the app uses everywhere: Plot No., District, LGA, then the layout and plans.
  const GIS_CARD = {
    'gis-parcels-fill': {
      title: 'Parcel', icon: 'fa-draw-polygon', tone: 'parcel',
      chips: [['mlsfNo', 'MLS'], ['kangisFileNo', 'KANGIS']],
      sections: [
        ['Property', 'fa-map-location-dot', [['plotNo', 'Plot No.'], ['blockNo', 'Block'], ['districtName', 'District'], ['lgaName', 'LGA'], ['layoutName', 'Layout']]],
        ['Plans', 'fa-file-lines', [['tpPlanNo', 'TP Plan'], ['approvedPlanNo', 'Approved Plan'], ['metricSheetNo', 'Metric sheet'], ['imperialSheetNo', 'Imperial sheet']]],
        ['Survey', 'fa-user-pen', [['plotYearCreated', 'Year'], ['surveyedBy', 'Surveyed by'], ['drawnBy', 'Drawn by'], ['checkedBy', 'Checked by'], ['passedBy', 'Passed by']]],
        ['Old title / Deeds', 'fa-book', [['oldTitleSerialNo', 'Serial'], ['oldTitlePageNo', 'Page'], ['oldTitleVolumeNo', 'Volume'], ['deedsDate', 'Deeds date']]],
      ],
    },
    'gis-beacons': {
      title: 'Beacon', icon: 'fa-location-dot', tone: 'beacon', chips: [['beaconName', 'Beacon']], sections: [],
    },
    'gis-lga-fill': {
      title: 'LGA', icon: 'fa-map', tone: 'lga', chips: [['NAME_1', 'LGA']],
      sections: [
        ['Area', 'fa-map-location-dot', [['Headquarte', 'Headquarters'], ['STATENAME', 'State'], ['Area_km2', 'Area (km²)']]],
        ['Population (2006 census)', 'fa-users', [['Population', 'Total'], ['MALE_POP', 'Male'], ['FEML_POP', 'Female']]],
      ],
    },
    'gis-state-fill': {
      title: 'State', icon: 'fa-flag', tone: 'state', chips: [['STATENAME', 'State']],
      sections: [
        ['Details', 'fa-circle-info', [['State_Capi', 'Capital'], ['Zone_Name', 'Zone'], ['Population', 'Population'], ['Source_of', 'Source']]],
      ],
    },
    'gis-ctl': {
      title: 'Control beacon', icon: 'fa-crosshairs', tone: 'control', chips: [['PILLAR_NO', 'Pillar']],
      sections: [
        ['Location', 'fa-map-location-dot', [['LOCATION', 'Location'], ['LGA', 'LGA']]],
        ['Coordinates', 'fa-ruler-combined', [['E', 'Easting'], ['N', 'Northing'], ['H', 'Height']]],
      ],
    },
  };
  function gisPopup(id, f, at) {
    const p = f.properties || {}, card = GIS_CARD[id];
    const val = k => { const v = p[k]; if (v === undefined || v === null) return ''; const t = String(v).replace(/T00:00:00$/, '').trim(); return t === 'NaT' || t === 'nan' ? '' : t; };
    const chips = card.chips.filter(([k]) => val(k)).map(([k, label]) =>
      `<span class="spc-gp-chip"><small>${esc(label)}</small><b>${esc(val(k))}</b><button type="button" class="spc-gp-copy" data-copy="${esc(val(k))}" title="Copy" aria-label="Copy ${esc(val(k))}"><i class="fas fa-copy"></i></button></span>`).join('');
    const sections = card.sections.map(([name, icon, fields]) => {
      const rows = fields.filter(([k]) => val(k)).map(([k, label]) => `<div class="spc-gp-row"><span>${esc(label)}</span><b>${esc(val(k))}</b></div>`).join('');
      return rows ? `<div class="spc-gp-sec"><div class="spc-gp-sname"><i class="fas ${icon}"></i>${esc(name)}</div>${rows}</div>` : '';
    }).join('');
    const [lon, lat] = [at.lng, at.lat];
    const html = `<div class="spc-gp spc-gp-${card.tone}">
        <div class="spc-gp-head"><span class="spc-gp-ic"><i class="fas ${card.icon}"></i></span><div><b>${card.title}</b><small>Kano GIS</small></div></div>
        ${chips ? `<div class="spc-gp-chips">${chips}</div>` : ''}
        <div class="spc-gp-body">${sections || (chips ? '' : '<p class="spc-gp-none">No details on this feature.</p>')}</div>
        <div class="spc-gp-foot"><i class="fas fa-crosshairs"></i> ${fmt(lat, 6)}, ${fmt(lon, 6)}</div>
      </div>`;
    const pop = new maplibregl.Popup({ maxWidth: '320px', className: 'spc-gp-wrap' }).setLngLat(at).setHTML(html).addTo(map);
    pop.getElement().querySelectorAll('[data-copy]').forEach(b => b.onclick = () => {
      try { navigator.clipboard.writeText(b.dataset.copy); b.innerHTML = '<i class="fas fa-check"></i>'; setTimeout(() => { b.innerHTML = '<i class="fas fa-copy"></i>'; }, 1200); } catch (e) { /* clipboard blocked */ }
    });
  }
  function showGis(key, on) {
    GIS_ON[key] = on;
    const g = GIS.find(x => x.key === key);
    if (!g || !mapReady) return;
    g.ids.forEach(id => { if (map.getLayer(id)) map.setLayoutProperty(id, 'visibility', on ? 'visible' : 'none'); });
    if (on && map.getZoom() < g.minzoom) map.easeTo({ zoom: g.minzoom + 0.5, duration: 500 });
  }

  /* ---------- Table of Contents (CR 141102026 item 4; Recording 5, 2026-11-16: ArcMap style) ---------- */
  // Layers in groups that turn on / off and fold. Drag a layer (or a group) to change the order: the map draws the
  // list from the bottom up, so the top of the list is on top. New layers come in on, points above lines above
  // polygons. Each layer has a menu (the ⋮ button or a right-click): Zoom to Layer, Open Attribute Table, Label
  // Features, Visible Scale Range, Properties, Export, Move to group, Remove. Scanned plans, imagery and the basemap
  // stay at the bottom, as in ArcMap.
  // text: annotations are text, not point features (Kunle, 2026-11-24), shown with an A, not a dot.
  const KIND_RANK = { text: 0, pt: 0, line: 1, poly: 2 };
  const ENTRY = {};
  const ent = o => (ENTRY[o.key] = Object.assign({ on: true, labelsOn: true, minScale: 0, labels: [] }, o));
  const ptFeat = (o, extra = {}) => ({ type: 'Feature', geometry: { type: 'Point', coordinates: [o.lon, o.lat] },
    properties: { beacon: o.beacon || '', x: +(+o.x).toFixed(3), y: +(+o.y).toFixed(3), lat: +o.lat.toFixed(7), lon: +o.lon.toFixed(7), ...extra } });
  const placedOf = list => list.filter(o => o.lon !== undefined && !o.bad);
  // The plan as three layers (Kunle, 2026-11-23): Beacons (X1, the reference, is one of them: beacon_type says which),
  // Lines (each side: from, to, bearing, distance) and Polygon (the plot). X1 keeps its orange mark on the map.
  const beaconFeat = (o, type, n) => { const f = ptFeat(o); f.properties = { point: n, beacon: f.properties.beacon, beacon_type: type,
    x: f.properties.x, y: f.properties.y, z: o.z ?? '', lat: f.properties.lat, lon: f.properties.lon }; return f; };
  ent({ key: 'sv', name: 'Beacons', kind: 'pt', sw: ['#0891b2', 'pt'], ids: ['ref', 'sv'], labels: ['ref-label', 'sv-label'], group: 'plan-feat',
    cols: ['point', 'beacon', 'beacon_type', 'x', 'y', 'z', 'lat', 'lon'],
    feats: () => MODE === 'digital'
      ? placedOf(SV).map((o, i) => beaconFeat(o, i ? 'Beacon' : 'Reference (X1)', i + 1))
      : [...placedOf(REFS).slice(0, 1).map(o => beaconFeat(o, 'Reference', 0)), ...placedOf(SV).map((o, i) => beaconFeat(o, 'Beacon', i + 1))] });
  ent({ key: 'links', name: 'Distance to Register beacons', kind: 'line', sw: ['#dc2626', 'line'], ids: ['links'], group: 'plan-feat',
    cols: ['beacon', 'register_beacon', 'distance_m'], feats: () => (srcData('links')?.features || []) });
  // Each side of the plotting as its own line: side no., from, to, bearing (whole-circle), distance.
  const sideFeats = () => {
    const pts = placedOf(SV), pairs = pts.slice(1).map((o, i) => [pts[i], o]);
    if (POLY && pts.length >= 3) pairs.push([pts[pts.length - 1], pts[0]]);
    return pairs.map(([a, b], i) => ({ type: 'Feature', geometry: { type: 'LineString', coordinates: [[a.lon, a.lat], [b.lon, b.lat]] },
      properties: { side: i + 1, from: a.beacon || `X${pts.indexOf(a) + 1}`, to: b.beacon || `X${pts.indexOf(b) + 1}`,
        bearing: wcb((Math.atan2(b.x - a.x, b.y - a.y) * 180 / Math.PI + 360) % 360), distance: +Math.hypot(b.x - a.x, b.y - a.y).toFixed(3) } }));
  };
  ent({ key: 'lines', name: 'Lines (sides)', kind: 'line', sw: ['#22d3ee', 'line'], ids: ['sv-line'], labels: ['sides'], group: 'plan-feat', cols: ['side', 'from', 'to', 'bearing', 'distance'], feats: sideFeats });
  ent({ key: 'bnd', name: 'Plotting (polygon)', kind: 'poly', sw: ['#22d3ee', 'poly'], ids: ['poly-fill'], group: 'plan-feat', cols: ['beacons', 'area_sqm', 'area_ha', 'perimeter_m'],
    feats: () => { const s = srcData('poly'), pts = placedOf(SV); if (!POLY || !s || !s.geometry) return [];
      const a = Math.abs(pts.reduce((t, q, i) => { const r = pts[(i + 1) % pts.length]; return t + q.x * r.y - r.x * q.y; }, 0)) / 2;
      const per = pts.reduce((t, q, i) => { const r = pts[(i + 1) % pts.length]; return t + Math.hypot(r.x - q.x, r.y - q.y); }, 0);
      return [{ ...s, properties: { beacons: pts.length, area_sqm: +a.toFixed(2), area_ha: +(a / 10000).toFixed(4), perimeter_m: +per.toFixed(3) } }]; } });
  // Kunle, 2026-11-23 (Recording 88): never a line and a polygon in one layer. The plan's own sketches are split by
  // kind (the plot digitized by hand; the access roads), and the graphics by shape, with the text as Map Annotations.
  // Kunle, 2026-11-24: "This plan" in three subgroups, Annotations, Graphics and Features; and every layer's Fields
  // (Layer Properties) listed even before anything is drawn (cols), not only from what is on the map.
  const metresOf = f => f.geometry.type === 'LineString' ? +lengthOf(f.geometry.coordinates).toFixed(3)
    : f.geometry.type === 'Polygon' ? +lengthOf(f.geometry.coordinates[0]).toFixed(3) : '';
  const GFX_TYPE = { box: 'Rectangle', poly: 'Polygon', circle: 'Circle', ellipse: 'Ellipse', north: 'North arrow', line: 'Line', free: 'Freehand',
    curve: 'Curve', arrow: 'Arrow', marker: 'Marker', text: 'Text' };
  ent({ key: 'plot', name: 'Digitized plot', kind: 'poly', sw: ['#16a34a', 'poly'], ids: ['drawn-fill', 'drawn-line', 'drawn-point'], labels: ['drawn-label'], group: 'plan-feat',
    cols: ['name', 'shape', 'area_sqm', 'length_m'],
    feats: () => (srcData('drawn')?.features || []).filter(f => !f.properties.road).map(f => ({ ...f, properties: { ...f.properties,
      shape: { Point: 'Point', LineString: 'Line', Polygon: 'Polygon' }[f.geometry.type] || f.geometry.type,
      area_sqm: f.geometry.type === 'Polygon' ? +areaOf(f.geometry.coordinates[0].slice(0, -1)).toFixed(2) : '', length_m: metresOf(f) } })) });
  ent({ key: 'roads', name: 'Access roads', kind: 'line', sw: ['#111827', 'line'], ids: ['drawn-road-bed', 'drawn-road'], labels: ['drawn-road-label'], group: 'plan-feat',
    cols: ['name', 'label', 'width_m', 'length_m'],
    feats: () => (srcData('drawn')?.features || []).filter(f => f.properties.road).map(f => { const d = DRAWN.find(x => x.id === f.properties.fid) || {};
      return { ...f, properties: { ...f.properties, label: d.label ?? ROAD_DEF.label, width_m: +f.properties.rw || ROAD_DEF.width, length_m: metresOf(f) } }; }) });
  // One row per graphic (an arrow's head and a north arrow's halves are parts of the same one); widths and sizes as drawn.
  const gfxOf = test => { const seen = new Set(); return (srcData('gfx')?.features || []).filter(f => test(f) && !seen.has(f.properties.fid) && seen.add(f.properties.fid)).map(f => { const p = f.properties;
    return { ...f, properties: { ...p, type: GFX_TYPE[p.gt] || p.gt, colour: p.lc || '#111827', width: p.lw || 2, fill: p.fc || '', size: p.ms || 6 } }; }); };
  ent({ key: 'gpt', name: 'Graphic points', kind: 'pt', sw: ['#111827', 'pt'], ids: ['gfx-pt'], group: 'plan-gfx',
    cols: ['name', 'type', 'colour', 'size'], feats: () => gfxOf(f => f.properties.gt === 'marker') });
  ent({ key: 'gline', name: 'Graphic lines', kind: 'line', sw: ['#111827', 'line'], ids: ['gfx-line'], group: 'plan-gfx',
    cols: ['name', 'type', 'colour', 'width'], feats: () => gfxOf(f => f.geometry.type === 'LineString') });
  // The key stays gfx (it was "Map graphics") so its saved layer settings carry over; the north arrow's N is its label.
  ent({ key: 'gfx', name: 'Graphic polygons', kind: 'poly', sw: ['#111827', 'poly'], ids: ['gfx-fill', 'gfx-outline'], labels: ['gfx-text'], group: 'plan-gfx',
    cols: ['name', 'type', 'colour', 'width', 'fill'], feats: () => gfxOf(f => f.geometry.type === 'Polygon') });
  // Named "Map Annotations" (Kunle, 2026-11-24); the key stays gtext so saved layer settings carry over.
  ent({ key: 'gtext', name: 'Map Annotations', kind: 'text', sw: ['#c026d3', 'txt'], ids: ['gtext'], group: 'plan-text',
    cols: ['text', 'size', 'colour', 'angle'],
    feats: () => (srcData('gfx')?.features || []).filter(f => f.properties.gt === 'text').map(f => ({ ...f, properties: { ...f.properties,
      colour: f.properties.tc || '#111827', angle: -(+f.properties.rot || 0) } })) });
  ent({ key: 'reg', name: 'Beacon Register', kind: 'pt', sw: ['#2563eb', 'pt'], ids: ['register'], labels: ['register-label'], group: 'ref',
    feats: () => REG.map(b => { const [x, y] = toXY(gridCode(), b.lon, b.lat); return ptFeat({ ...b, x, y }, { kind: b.kind === 'C' ? 'control point' : 'beacon', plan_no: b.plan_no || '', district: b.district || '' }); }) });
  if (GIS_URL) GIS.forEach(g => ent({ key: 'gis-' + g.key, gis: g.key, name: g.name, note: g.note, kind: g.sw[1], sw: g.sw, group: 'ref', on: false,
    ids: g.ids.filter(id => !id.endsWith('-label')), labels: g.ids.filter(id => id.endsWith('-label')),
    feats: () => {
      const id = g.ids[0], lyr = map.getLayer(id); if (!lyr) return [];
      const seen = new Set();
      return map.querySourceFeatures('gis-' + g.key, { sourceLayer: lyr.sourceLayer }).filter(f => { const k = JSON.stringify(f.properties); if (seen.has(k)) return false; seen.add(k); return true; })
        .slice(0, 5000).map(f => ({ type: 'Feature', geometry: f.geometry, properties: { ...f.properties } }));
    } }));
  // The coordinate grid is not a layer (user, 2026-11-17): only the map bar's Grid toggle switches it.
  const byKind = keys => keys.sort((a, b) => KIND_RANK[ENTRY[a].kind] - KIND_RANK[ENTRY[b].kind]);
  let groupSeq = 0;
  const GROUPS = [
    // Kunle, 2026-11-23 (the arrow on his Layers screenshot): the graphics sit above the plot's polygon, so they draw
    // over its fill, not under it; text above the other graphics.
    // Kunle, 2026-11-24: This plan in subgroups. Top of the list draws on top: the text over the graphics over the plan.
    { id: 'plan', name: 'This plan', on: true, open: true, keys: [], kids: true },
    { id: 'plan-text', parent: 'plan', name: 'Annotations', on: true, open: true, keys: ['gtext'], empty: 'No text yet. Use Text on the Draw toolbar.' },
    { id: 'plan-gfx', parent: 'plan', name: 'Graphics', on: true, open: true, keys: ['gpt', 'gline', 'gfx'], empty: 'Empty. Drag graphic layers here.' },
    { id: 'plan-feat', parent: 'plan', name: 'Features', on: true, open: true, keys: [...byKind(['sv', 'lines', 'links', 'roads']), ...byKind(['bnd', 'plot'])] },
    { id: 'added', name: 'Added layers', on: true, open: true, keys: [], empty: 'None. Use Add layer: shapefile, GeoJSON, KML or a Geodatabase.' },
    { id: 'ref', name: 'Reference layers', on: true, open: true, keys: byKind(Object.keys(ENTRY).filter(k => ENTRY[k].group === 'ref')) },
  ];
  const groupOf = k => GROUPS.find(g => g.keys.includes(k));
  const TOC_DEF = Object.fromEntries(GROUPS.map(g => [g.id, [...g.keys]]));   // for Restore the default order
  // A subgroup (parent set) is under its parent: the parent's switch turns it off too.
  const parentOf = g => g && g.parent ? GROUPS.find(x => x.id === g.parent) : null;
  const kidsOf = g => GROUPS.filter(x => x.parent === g.id);
  const gKeys = g => [...g.keys, ...kidsOf(g).flatMap(gKeys)];
  const flatGroups = () => { const out = [], add = g => { out.push(g); kidsOf(g).forEach(add); }; GROUPS.filter(g => !g.parent).forEach(add); return out; };
  const gName = g => (parentOf(g) ? parentOf(g).name + ' › ' : '') + g.name;
  const effOn = e => { const g = groupOf(e.key); return e.on && g?.on !== false && parentOf(g)?.on !== false; };
  const fold = { scan: true, base: true };   // the fixed groups at the bottom

  // Loaded files are layers of their own in "Added layers" (on top of it, switched on).
  function syncAdded() {
    LYR.forEach(l => {
      if (ENTRY[l.id]) { ENTRY[l.id].on = l.on; return; }
      const kinds = {};
      l.fc.features.forEach(f => { const t = f.geometry.type.replace('Multi', ''); kinds[t] = (kinds[t] || 0) + 1; });
      const top = Object.entries(kinds).sort((a, b) => b[1] - a[1])[0]?.[0] || 'Polygon';
      const kind = { Point: 'pt', LineString: 'line' }[top] || 'poly';
      ent({ key: l.id, name: l.name, kind, sw: [l.colour, kind], ids: [l.id + '-fill', l.id + '-line', l.id + '-point'], labels: [l.id + '-label'], group: 'added', lyr: l, removable: true,
        meta: () => Object.entries(kinds).map(([t, c]) => `${c} ${({ Point: 'point', LineString: 'line', Polygon: 'parcel' }[t] || t.toLowerCase())}${c === 1 ? '' : 's'}`).join(', ')
          + (l.fc._from ? ' · from ' + l.fc._from : '')
          + (l.fc.features.some(f => { let o = false; lyrParts(f.geometry, c => { o = o || !inKano(c); }, () => {}); return o; }) ? ' · some shapes are outside Kano: check the coordinate system' : ''),
        feats: () => l.fc.features });
      const g = GROUPS.find(x => x.id === 'added') || GROUPS[0];
      g.keys.unshift(l.id); g.on = true;
    });
    Object.keys(ENTRY).filter(k => ENTRY[k].lyr && !LYR.includes(ENTRY[k].lyr)).forEach(k => { const g = groupOf(k); if (g) g.keys.splice(g.keys.indexOf(k), 1); delete ENTRY[k]; });
  }

  // Visibility: a layer shows when it and its group are on; its labels when "Label Features" is ticked too.
  function applyVis(e, user) {
    const on = effOn(e);
    if (e.grid) { if ($('gridOn').checked !== on) { $('gridOn').checked = on; drawGrid(); } return; }
    if (e.lyr) e.lyr.on = on;
    if (e.gis) { GIS_ON[e.gis] = on; const g = GIS.find(x => x.key === e.gis); if (user && on && mapReady && g && map.getZoom() < g.minzoom) map.easeTo({ zoom: g.minzoom + 0.5, duration: 500 }); }
    if (!mapReady) return;
    e.ids.forEach(id => { if (map.getLayer(id)) map.setLayoutProperty(id, 'visibility', on ? 'visible' : 'none'); });
    e.labels.forEach(id => { if (map.getLayer(id)) map.setLayoutProperty(id, 'visibility', on && e.labelsOn ? 'visible' : 'none'); });
    if (!e._lbl) { const v = lblAll()[e.key] || (lpDefault(e) || {}).lbl; if (v && lblIds(e).length) { e._lbl = true; lblApply(e, v); } }
    if (!e._lp && e.ids.some(id => map.getLayer(id))) { e._lp = true; lpRestore(e); }
  }
  // Draw order = the list, bottom up; every label above every shape. The drawing aids (draft, snap) stay on top.
  function applyOrder() {
    if (!mapReady) return;
    const anchor = map.getLayer('draft-line') ? 'draft-line' : undefined, geo = [], lab = [];
    flatGroups().reverse().forEach(g => [...g.keys].reverse().forEach(k => { const e = ENTRY[k]; if (!e) return; geo.push(...e.ids); lab.push(...e.labels); }));
    [...geo, ...lab].forEach(id => { if (map.getLayer(id)) map.moveLayer(id, anchor); });
  }

  const tocSwatch = ([c, k]) => `<span class="sw sw-${k}" style="--c:${c}"></span>`;
  const tocRow = e => `<div class="tl${effOn(e) ? '' : ' dim'}" draggable="true" data-k="${esc(e.key)}">
      <span class="grip" title="Drag to change the order" aria-hidden="true"><i class="fas fa-grip-vertical"></i></span>
      <label class="tl-lbl"><input type="checkbox" data-on="${esc(e.key)}" ${e.on ? 'checked' : ''}>${tocSwatch(e.sw)}<span class="nm">${esc(e.name)}${e.note || e.meta ? `<small class="toc-meta">${esc(e.meta ? e.meta() : e.note)}</small>` : ''}${e.minScale || e.maxScale ? `<small class="toc-meta">Hidden ${esc(lpRangeText(e))}</small>` : ''}${e.group === 'plan' ? '<small class="toc-meta toc-empty" hidden>Nothing on the map yet</small>' : ''}</span></label>
      <button type="button" class="tl-menu" data-menu="${esc(e.key)}" aria-label="Layer actions: ${esc(e.name)}" title="Layer actions"><i class="fas fa-ellipsis-vertical"></i></button></div>`;
  function renderToc() {
    const box = $('tocTree') || $('toc');
    if (!box) return;
    syncAdded();
    const base = $('baseOn').checked ? BASE : 'none';
    const grp = g => `<div class="tg${g.on ? '' : ' off'}${g.parent ? ' tg-sub' : ''}" data-g="${g.id}">
        <div class="tg-h" draggable="true" data-gh="${g.id}">
          <button type="button" class="tg-fold" data-fold="${g.id}" aria-expanded="${g.open}" aria-label="${g.open ? 'Fold' : 'Open'} ${esc(g.name)}"><i class="fas fa-caret-${g.open ? 'down' : 'right'}"></i></button>
          <label class="tg-lbl"><input type="checkbox" data-gon="${g.id}" ${g.on ? 'checked' : ''}><span>${esc(g.name)}</span><span class="tg-c">${gKeys(g).length}</span></label>
          <button type="button" class="tl-menu" data-gmenu="${g.id}" aria-label="Group actions: ${esc(g.name)}" title="Group actions"><i class="fas fa-ellipsis-vertical"></i></button>
        </div>
        <div class="tg-b" data-gb="${g.id}" ${g.open ? '' : 'hidden'}>${g.keys.map(k => tocRow(ENTRY[k])).join('')}${kidsOf(g).map(grp).join('')}${g.keys.length || kidsOf(g).length ? '' : `<p class="toc-none">${esc(g.empty || 'Empty. Drag layers here.')}</p>`}</div></div>`;
    const fixed = (id, name, body) => `<div class="tg tg-fixed" data-fixed="${id}"><div class="tg-h"><button type="button" class="tg-fold" data-ffold="${id}" aria-expanded="${!fold[id] ? 'false' : 'true'}"><i class="fas fa-caret-${fold[id] ? 'down' : 'right'}"></i></button><span class="tg-name">${name}</span></div><div class="tg-b" ${fold[id] ? '' : 'hidden'}>${body}</div></div>`;
    box.innerHTML = `
      <div class="toc-head"><b><i class="fas fa-layer-group"></i> Layers</b>
        <span class="toc-hbtns"><button type="button" class="toc-add" id="spc-tocGroup" title="A new group: drag layers into it"><i class="fas fa-folder-plus"></i></button>
        <button type="button" class="toc-add" id="spc-tocAdd" title="Add existing parcels, beacons or lines: a shapefile (.zip, or .shp + .dbf + .prj), GeoJSON, KML or a Geodatabase (.gdb zipped)"><i class="fas fa-plus"></i> Add layer</button></span></div>
      <p class="toc-tip">Drag <i class="fas fa-grip-vertical"></i> to reorder · right-click a layer for its menu</p>
      ${GROUPS.filter(g => !g.parent).map(grp).join('')}
      ${fixed('scan', 'Scanned plans (GeoTIFF)', '<div id="spc-tocScan"><p class="toc-none">None on this map yet.</p></div>')}
      ${fixed('base', 'Base layers', imageryRows() + [['satellite', 'Online satellite'], ['street', 'Online street map'], ['none', 'None (blank)']].map(([v, t]) => `<label class="toc-row"><input type="radio" name="spc_tocbase" value="${v}" ${base === v ? 'checked' : ''}><span>${t}</span></label>`).join(''))}`;
    box.querySelectorAll('[data-on]').forEach(i => i.onchange = () => { const e = ENTRY[i.dataset.on]; e.on = i.checked; applyVis(e, true); i.closest('.tl').classList.toggle('dim', !effOn(e)); });
    box.querySelectorAll('[data-gon]').forEach(i => i.onchange = () => { const g = GROUPS.find(x => x.id === i.dataset.gon); g.on = i.checked; gKeys(g).forEach(k => applyVis(ENTRY[k], true)); renderToc(); });
    box.querySelectorAll('[data-fold]').forEach(b => b.onclick = () => { const g = GROUPS.find(x => x.id === b.dataset.fold); g.open = !g.open; renderToc(); });
    box.querySelectorAll('[data-ffold]').forEach(b => b.onclick = () => { fold[b.dataset.ffold] = !fold[b.dataset.ffold]; renderToc(); });
    box.querySelectorAll('[data-img]').forEach(i => i.onchange = () => { showImagery(i.dataset.img, i.checked); if (i.checked) zoomIfAway(i.dataset.img); });
    box.querySelectorAll('[data-img-menu]').forEach(b => b.onclick = ev => { ev.stopPropagation(); imageryMenu(b.dataset.imgMenu, b); });
    box.querySelectorAll('[data-imgrow]').forEach(r => r.addEventListener('contextmenu', ev => { ev.preventDefault(); imageryMenu(r.dataset.imgrow, null, ev); }));
    box.querySelectorAll('[name=spc_tocbase]').forEach(r => r.onchange = () => {
      if (!map || !mapReady) return;
      if (r.value === 'none') { $('baseOn').checked = false; $('baseOn').dispatchEvent(new Event('change')); }
      else pickBase(r.value);
      renderToc();
    });
    box.querySelectorAll('[data-menu]').forEach(b => b.onclick = ev => { ev.stopPropagation(); layerMenu(ENTRY[b.dataset.menu], b); });
    box.querySelectorAll('[data-gmenu]').forEach(b => b.onclick = ev => { ev.stopPropagation(); groupMenu(GROUPS.find(x => x.id === b.dataset.gmenu), b); });
    box.querySelectorAll('.tl').forEach(r => r.addEventListener('contextmenu', ev => { ev.preventDefault(); layerMenu(ENTRY[r.dataset.k], null, ev); }));
    box.querySelectorAll('.tg-h[data-gh]').forEach(h => h.addEventListener('contextmenu', ev => { ev.preventDefault(); groupMenu(GROUPS.find(x => x.id === h.dataset.gh), null, ev); }));
    $('tocAdd').onclick = e => { e.stopPropagation(); addLayerMenu(e.currentTarget); };
    $('tocGroup').onclick = () => newGroup();
    wireDrag(box);
    if (window.SpcScanToc) window.SpcScanToc();   // survey-plan-scan.js fills its group
    markEmpty();
  }
  // A ticked box on an empty layer changes nothing on the map: say so under the name (2026-11-16).
  function markEmpty() {
    const box = $('toc'); if (!box) return;
    box.querySelectorAll('.tl').forEach(r => { const e = ENTRY[r.dataset.k], n = r.querySelector('.toc-empty'); if (!e || !n) return;
      let has = true; try { has = e.feats().length > 0; } catch (x) { /* not drawn yet */ } n.hidden = has; });
  }
  // Loaded files: kept for the old callers (addLayer); the list is the ToC now.
  function renderLayers() { renderToc(); applyOrder(); }

  /* drag and drop: layers within or between groups, groups among themselves */
  let DRAG = null;
  function wireDrag(box) {
    const clear = () => box.querySelectorAll('.drop-above, .drop-below, .drop-in').forEach(x => x.classList.remove('drop-above', 'drop-below', 'drop-in'));
    box.querySelectorAll('.tl').forEach(r => {
      r.addEventListener('dragstart', ev => { DRAG = { k: r.dataset.k }; r.classList.add('dragging'); ev.dataTransfer.effectAllowed = 'move'; ev.dataTransfer.setData('text/plain', r.dataset.k); ev.stopPropagation(); });
      r.addEventListener('dragend', () => { r.classList.remove('dragging'); clear(); DRAG = null; });
    });
    box.querySelectorAll('.tg-h[data-gh]').forEach(h => {
      h.addEventListener('dragstart', ev => { DRAG = { g: h.dataset.gh }; ev.dataTransfer.effectAllowed = 'move'; ev.dataTransfer.setData('text/plain', h.dataset.gh); });
      h.addEventListener('dragend', () => { clear(); DRAG = null; });
    });
    // Where a dragged group lands: a top-level group over a subgroup goes beside that subgroup's parent.
    const dropGroup = (gEl, ev) => {
      if (ev.target.closest('.tg[data-g]') !== gEl) return null;
      let to = GROUPS.find(x => x.id === gEl.dataset.g); if (!to) return null;
      if (DRAG.k) return to.kids ? null : { to, el: gEl };
      const dg = GROUPS.find(x => x.id === DRAG.g); if (!dg) return null;
      if (!dg.parent && to.parent) { to = parentOf(to); gEl = box.querySelector(`.tg[data-g="${to.id}"]`); }
      return (dg.parent || null) === (to.parent || null) && dg !== to ? { to, el: gEl } : null;
    };
    box.querySelectorAll('.tg[data-g]').forEach(gEl0 => {
      gEl0.addEventListener('dragover', ev => {
        if (!DRAG) return;
        const at = dropGroup(gEl0, ev); if (!at) return;
        const gEl = at.el;
        ev.preventDefault(); clear();
        const row = ev.target.closest('.tl');
        if (DRAG.k && row && row.dataset.k !== DRAG.k) { const r = row.getBoundingClientRect(); row.classList.add(ev.clientY < r.top + r.height / 2 ? 'drop-above' : 'drop-below'); }
        else if (DRAG.k) gEl.querySelector('.tg-b').classList.add('drop-in');
        else if (DRAG.g) { const r = gEl.getBoundingClientRect(); gEl.classList.add(ev.clientY < r.top + r.height / 2 ? 'drop-above' : 'drop-below'); }
      });
      gEl0.addEventListener('drop', ev => {
        if (!DRAG) return;
        const at = dropGroup(gEl0, ev); if (!at) return;
        const { to, el: gEl } = at;
        ev.preventDefault();
        if (DRAG.k) {
          const from = groupOf(DRAG.k), row = ev.target.closest('.tl');
          from.keys.splice(from.keys.indexOf(DRAG.k), 1);
          let at = to.keys.length;
          if (row && row.dataset.k !== DRAG.k) { const r = row.getBoundingClientRect(); at = to.keys.indexOf(row.dataset.k) + (ev.clientY < r.top + r.height / 2 ? 0 : 1); }
          to.keys.splice(Math.max(0, at), 0, DRAG.k); to.open = true;
          applyVis(ENTRY[DRAG.k]);
        } else if (DRAG.g && DRAG.g !== to.id) {
          const i = GROUPS.findIndex(x => x.id === DRAG.g), g = GROUPS.splice(i, 1)[0], r = gEl.getBoundingClientRect();
          GROUPS.splice(GROUPS.indexOf(to) + (ev.clientY < r.top + r.height / 2 ? 0 : 1), 0, g);
        }
        DRAG = null; renderToc(); applyOrder(); tocSave();
      });
    });
  }

  /* the menu: one floating list, by the ⋮ button or at the right-click */
  const menuEl = document.createElement('div');
  menuEl.className = 'spc-ctx'; menuEl.hidden = true; menuEl.setAttribute('role', 'menu');
  root.appendChild(menuEl);
  const closeMenu = () => { menuEl.hidden = true; menuEl.innerHTML = ''; };
  document.addEventListener('click', ev => { if (!menuEl.hidden && !menuEl.contains(ev.target)) closeMenu(); });
  document.addEventListener('keydown', ev => { if (ev.key === 'Escape' && !menuEl.hidden) closeMenu(); });
  // The page scrolling away closes it (not the panel's own scroll, nor the scroll that brought the row into view).
  let menuAt = 0;
  window.addEventListener('scroll', () => { if (!menuEl.hidden && Date.now() - menuAt > 400) closeMenu(); });
  function showMenu(items, btn, ev) {
    menuEl.innerHTML = items.map((it, i) => it === '-' ? '<div class="sep"></div>' : it.head ? `<div class="hd">${esc(it.head)}</div>`
      : `<button type="button" role="menuitem" data-i="${i}" ${it.disabled ? 'disabled' : ''} class="${it.danger ? 'danger' : ''}${it.checked ? ' on' : ''}"><i class="fas ${it.icon || (it.checked ? 'fa-check' : '')}"></i>${esc(it.label)}${it.hint ? `<small>${esc(it.hint)}</small>` : ''}</button>`).join('');
    menuEl.hidden = false; menuAt = Date.now();
    const r = btn ? btn.getBoundingClientRect() : { left: ev.clientX, right: ev.clientX, bottom: ev.clientY, top: ev.clientY };
    const w = menuEl.offsetWidth, h = menuEl.offsetHeight;
    menuEl.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, btn ? r.right - w : r.left)) + 'px';
    menuEl.style.top = Math.max(8, Math.min(window.innerHeight - h - 8, r.bottom + 4)) + 'px';
    menuEl.querySelectorAll('[data-i]').forEach(b => b.onclick = e2 => { e2.stopPropagation(); const it = items[+b.dataset.i]; if (!it.keep) closeMenu(); it.run(b); });
    menuEl.querySelector('button')?.focus();
  }
  // Scale ↔ zoom at Kano's latitude, on a 96 dpi screen.
  const zoomFor = scale => Math.log2(40075016.686 * Math.cos(12 * Math.PI / 180) / (512 * scale * 0.00026458));
  const SCALES = [0, 50000, 10000, 5000, 2500, 1000];
  const lpRangeText = e => [e.minScale ? 'out beyond 1:' + e.minScale.toLocaleString('en') : '', e.maxScale ? 'in beyond 1:' + e.maxScale.toLocaleString('en') : ''].filter(Boolean).join(', ');
  function setScaleRange(e, s) {
    e.minScale = s;
    if (!mapReady) return;
    [...e.ids, ...e.labels].forEach(id => {
      const l = map.getLayer(id); if (!l) return;
      if (l._spcMin === undefined) l._spcMin = l.minzoom || 0;
      map.setLayerZoomRange(id, s ? Math.max(l._spcMin, zoomFor(s)) : l._spcMin, 24);
    });
    renderToc();
  }
  function layerMenu(e, btn, ev) {
    if (!e) return;
    const g = groupOf(e.key);
    const items = [
      { head: e.name },
      { label: 'Zoom To Layer', icon: 'fa-magnifying-glass-location', run: () => zoomEntry(e), disabled: e.grid },
      { label: 'Open Attribute Table', icon: 'fa-table', run: () => openAttr(e), disabled: e.grid },
      '-',
      { label: 'Label Features', checked: e.labelsOn && !!e.labels.length, disabled: !e.labels.length, run: () => { e.labelsOn = !e.labelsOn; applyVis(e); } },
      { label: 'Labeling…', icon: 'fa-font', hint: 'position, offset, size, colour', disabled: !lblIds(e).length && !(e.fl && map.getLayer(flKey(e.fl) + '-label')), run: () => layerProps(e, 'labels') },
      ...({ gfx: 1, gline: 1, gpt: 1, gtext: 1 }[e.key] ? [{ label: 'Convert Graphics To Features…', icon: 'fa-shapes', disabled: !GFX.length, run: () => convertGraphics({ gfx: 'polygon', gline: 'line', gpt: 'point', gtext: 'text' }[e.key]) }] : []),
      ...(e.key === 'roads' ? [{ label: 'Road properties…', icon: 'fa-road', hint: 'every access road: label, width, label above / below', disabled: !DRAWN.some(f => f.type === 'road'), run: () => roadProps(DRAWN.filter(f => f.type === 'road')) }] : []),
      { label: 'Visible Scale Range', icon: 'fa-ruler', hint: e.minScale || e.maxScale ? lpRangeText(e) : 'always', disabled: e.grid, run: () => layerProps(e, 'general') },
      // A feature layer's Properties… is its General and Fields (add, remove, alias, domain), as in ArcGIS; the
      // colour / size / transparency panel stays as Display….
      ...(e.fl && e.fl.local ? [{ label: 'Save to this computer', icon: 'fa-download', hint: e.fl.local === 'gdb' ? 'layer inside ' + (e.fl.gdb || e.fl.name) + '.gdb' : 'Shapefile (.zip)', run: () => flLocalSave(e.fl).catch(x => topMsg('Not saved: ' + x.message)) }] : []),
      // Layer Properties… = how the layer shows on this map (ArcMap's tabs); a feature layer's fields, domains and
      // subtypes are its Feature Class Properties… (as in ArcCatalog).
      { label: 'Layer Properties…', icon: 'fa-sliders', hint: 'scale range, symbology, fields, labels', disabled: e.grid, run: () => layerProps(e) },
      ...(e.fl ? [{ label: 'Representation…', icon: 'fa-paintbrush', hint: e.fl.representation ? e.fl.representation.rules.length + ' rule(s)' : 'rules kept with the layer', disabled: !(e.fl.can_manage || e.fl.local), run: () => repEditor(e.fl) }] : []),
      ...(e.fl ? [{ label: 'Feature Class Properties…', icon: 'fa-table-list', disabled: !e.fl.can_manage, hint: e.fl.can_manage ? 'fields, domains, subtypes' : 'made by ' + (e.fl.created_by_name || 'someone else'), run: () => flEditor(e.fl, { tab: 'fields' }) }] : []),
      { label: 'Export data (GeoJSON)', icon: 'fa-file-export', run: () => exportEntry(e), disabled: e.grid },
      '-',
      { label: 'Move to group', icon: 'fa-folder-tree', run: b => showMenu([{ head: 'Move ' + e.name + ' to' }, ...flatGroups().filter(x => x !== g && !x.kids).map(x => ({ label: gName(x), icon: 'fa-folder', run: () => moveTo(e.key, x) })), '-', { label: 'New group…', icon: 'fa-folder-plus', run: () => newGroup([e.key]) }], b) },
      // Start Editing on every layer, disabled "for now" with no sub-label (user, 2026-11-24 and 2026-11-25: "add the
      // start editing back … grayed out"); Stop Editing still ends an edit session already open.
      editables().some(x => x.key === e.key) && EDITING.has(e.key)
        ? { label: 'Stop Editing', icon: 'fa-circle-stop', run: () => setEditing([e.key], false) }
        : { label: 'Start Editing', icon: 'fa-pen-to-square', disabled: true },
      ...(e.group === 'ref' ? [{ label: 'Remove from the Layers panel', icon: 'fa-eye-slash', hint: 'reference data is never deleted', run: () => refRemove(e) }] : []),
      e.fl ? (e.fl.plotting_role
        ? { label: 'Delete layer', icon: 'fa-trash-can', danger: true, disabled: true, hint: 'part of a plotting layer: delete the whole group (its menu)' }
        : { label: 'Delete layer', icon: 'fa-trash-can', danger: true, disabled: !e.fl.can_manage, hint: e.fl.can_manage ? (e.fl.local ? 'from this map' : 'from every map') : 'made by ' + (e.fl.created_by_name || 'someone else'), run: () => flDeleteLayer(e.fl) })
        : e.group === 'ref' ? null
        : { label: 'Remove', icon: 'fa-trash-can', danger: true, disabled: !e.removable, hint: e.removable ? '' : 'part of the card', run: () => removeEntry(e) },
    ].filter(Boolean);
    showMenu(items, btn, ev);
  }
  // Reference layers (Kunle, 2026-11-23): never deleted from the map, only taken out of the Layers panel (and put back).
  const REF_OUT = [];
  function refRemove(e) {
    const g = groupOf(e.key); if (!g) return;
    e.on = false; applyVis(e); g.keys.splice(g.keys.indexOf(e.key), 1); REF_OUT.push({ key: e.key, g: g.id });
    renderToc(); topMsg(`${e.name}: removed from the Layers panel (the data is untouched). Put it back from the Reference layers group menu.`);
  }
  function refPutBack(k) {
    const i = REF_OUT.findIndex(x => x.key === k); if (i < 0) return;
    const { g } = REF_OUT.splice(i, 1)[0], grp = GROUPS.find(x => x.id === g) || GROUPS.find(x => x.id === 'ref');
    grp.keys.push(k); ENTRY[k].on = true; applyVis(ENTRY[k], true); renderToc(); applyOrder();
  }
  function groupMenu(g, btn, ev) {
    if (!g) return;
    const fixed = ['plan', 'plan-feat', 'plan-gfx', 'plan-text', 'added', 'ref', 'feat'].includes(g.id) || !!g.plt;
    showMenu([
      { head: g.name },
      { label: g.on ? 'Turn the group off' : 'Turn the group on', icon: g.on ? 'fa-eye-slash' : 'fa-eye', run: () => { g.on = !g.on; gKeys(g).forEach(k => applyVis(ENTRY[k], true)); renderToc(); } },
      { label: 'Zoom To Group', icon: 'fa-magnifying-glass-location', run: () => zoomFeats(gKeys(g).flatMap(k => ENTRY[k].grid ? [] : ENTRY[k].feats())), disabled: !gKeys(g).length },
      { label: g.open ? 'Fold' : 'Open', icon: g.open ? 'fa-caret-up' : 'fa-caret-down', run: () => { g.open = !g.open; renderToc(); } },
      ...(['plan', 'plan-gfx', 'plan-text'].includes(g.id) ? [{ label: 'Convert Graphics To Features…', icon: 'fa-shapes', disabled: !GFX.length, run: () => convertGraphics() }] : []),
      ...(g.id === 'ref' ? [{ label: 'Put back a removed layer', icon: 'fa-rotate-left', disabled: !REF_OUT.length, hint: REF_OUT.length ? REF_OUT.length + ' removed' : 'none removed',
        run: b => showMenu([{ head: 'Put back' }, ...REF_OUT.map(x => ({ label: ENTRY[x.key].name, icon: 'fa-plus', run: () => refPutBack(x.key) }))], b) }] : []),
      { label: 'Restore the default order', icon: 'fa-arrow-down-short-wide', hint: 'all groups', run: tocDefault },
      '-',
      ...(g.plt && g.plt.local ? [{ label: 'Save to this computer', icon: 'fa-download', hint: g.plt.local === 'gdb' ? 'inside ' + (g.plt.gdb || g.plt.name) + '.gdb' : 'three Shapefiles (.zip)', run: () => flLocalSave(g.plt).catch(x => topMsg('Not saved: ' + x.message)) }] : []),
      ...(g.plt ? [{ label: 'Properties…', icon: 'fa-layer-group', hint: g.plt.can_manage ? 'fields, name, colour, delete' : 'made by ' + (g.plt.created_by_name || 'someone else'), disabled: !g.plt.can_manage, run: () => flEditor(g.plt, { tab: 'fields' }) }]
        : [{ label: 'Rename…', icon: 'fa-pen', run: () => renameGroup(g) }]),
      ...(g.plt ? [{ label: 'Delete plotting layer', icon: 'fa-trash-can', danger: true, disabled: !g.plt.can_manage, hint: g.plt.can_manage ? 'Points, Lines and Polygon together' : 'made by ' + (g.plt.created_by_name || 'someone else'), run: () => flDeleteLayer(g.plt) }]
        : [{ label: 'Ungroup', icon: 'fa-folder-minus', danger: true, disabled: fixed, hint: fixed ? 'a group of the card' : 'layers go back', run: () => ungroup(g) }]),
    ], btn, ev);
  }
  function moveTo(k, g) { const f = groupOf(k); f.keys.splice(f.keys.indexOf(k), 1); g.keys.unshift(k); g.open = true; applyVis(ENTRY[k]); renderToc(); applyOrder(); tocSave(); }
  /* The Layers panel's order (user, 2026-11-24): what each person drags is kept in KLAES with their layer settings
   | (key _toc), and put back when the map opens. Loaded files and groups made by hand last only while the page is open. */
  function tocSave() {
    if (!MS_URL) return;
    const keep = GROUPS.filter(g => !g.user);
    msSet('_toc', 'toc', { groups: keep.map(g => g.id), keys: Object.fromEntries(keep.map(g => [g.id, g.keys.filter(k => ENTRY[k] && !ENTRY[k].lyr)])) });
  }
  function tocRestore() {
    const t = (MS._toc || {}).toc; if (!t) return;
    Object.entries(t.keys || {}).forEach(([gid, keys]) => {
      const g = GROUPS.find(x => x.id === gid); if (!g || g.kids || !Array.isArray(keys)) return;
      const want = keys.filter(k => ENTRY[k] && groupOf(k));
      want.forEach(k => { const f = groupOf(k); if (f !== g) { f.keys.splice(f.keys.indexOf(k), 1); g.keys.push(k); } });
      g.keys = [...want, ...g.keys.filter(k => !want.includes(k))];
    });
    // Groups not in the saved order (a plotting layer made since) keep their place at the top.
    const at = g => { const i = (t.groups || []).indexOf(g.id); return i < 0 ? -1 : i; };
    const sorted = GROUPS.map((g, i) => [g, i]).sort((a, b) => (at(a[0]) - at(b[0])) || (a[1] - b[1])).map(x => x[0]);
    GROUPS.splice(0, GROUPS.length, ...sorted);
  }
  function tocDefault() {
    Object.values(ENTRY).forEach(e => { const f = groupOf(e.key), home = GROUPS.find(x => x.id === e.group); if (f && home && f !== home) { f.keys.splice(f.keys.indexOf(e.key), 1); home.keys.push(e.key); } });
    GROUPS.forEach(g => { const d = TOC_DEF[g.id]; if (d) g.keys = [...d.filter(k => g.keys.includes(k)), ...g.keys.filter(k => !d.includes(k))]; });
    const rank = g => g.plt ? 0 : g.id === 'feat' ? 1 : g.user ? 2 : g.id === 'plan' || g.parent === 'plan' ? 3 : g.id === 'added' ? 4 : 5;
    const sorted = GROUPS.map((g, i) => [g, i]).sort((a, b) => (rank(a[0]) - rank(b[0])) || (a[1] - b[1])).map(x => x[0]);
    GROUPS.splice(0, GROUPS.length, ...sorted);
    if (MS_URL) msSet('_toc', 'toc', null);
    renderToc(); applyOrder(); topMsg('The Layers panel is back in its first order.');
  }
  // A group's name typed in place in the panel (no browser prompt).
  function nameInPlace(g, done) {
    renderToc();
    const lbl = $('toc').querySelector(`[data-gh="${g.id}"] .tg-lbl span`); if (!lbl) return;
    const inp = document.createElement('input');
    inp.type = 'text'; inp.className = 'tg-name-in'; inp.value = g.name; inp.maxLength = 60; inp.setAttribute('aria-label', 'Group name');
    lbl.replaceWith(inp); inp.focus(); inp.select();
    const finish = ok => { if (ok && inp.value.trim()) g.name = inp.value.trim(); done && done(); renderToc(); };
    inp.addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); finish(true); } if (ev.key === 'Escape') finish(false); });
    inp.addEventListener('blur', () => finish(true));
    inp.addEventListener('click', ev => ev.preventDefault());
  }
  function newGroup(keys = []) {
    const g = { id: 'grp' + (++groupSeq), name: 'New group ' + groupSeq, on: true, open: true, keys: [], user: true };
    const at = keys.length ? GROUPS.indexOf(groupOf(keys[0])) : 0;
    GROUPS.splice(Math.max(0, at), 0, g);
    keys.forEach(k => { const f = groupOf(k); f.keys.splice(f.keys.indexOf(k), 1); g.keys.push(k); });
    applyOrder(); nameInPlace(g);
  }
  const renameGroup = g => nameInPlace(g);
  function ungroup(g) {
    g.keys.forEach(k => { const home = GROUPS.find(x => x.id === ENTRY[k].group) || GROUPS[0]; home.keys.push(k); });
    GROUPS.splice(GROUPS.indexOf(g), 1);
    // Each layer goes back to its home group at its first place there; the rest of the order stays as it was.
    g.keys.forEach(k => { const home = GROUPS.find(x => x.id === ENTRY[k].group), d = home && TOC_DEF[home.id]; if (!d || !d.includes(k)) return;
      home.keys.splice(home.keys.indexOf(k), 1); const after = d.slice(0, d.indexOf(k)).filter(x => home.keys.includes(x)).pop();
      home.keys.splice(after ? home.keys.indexOf(after) + 1 : 0, 0, k); });
    GROUPS.forEach(x => x.keys.forEach(k => applyVis(ENTRY[k])));
    renderToc(); applyOrder(); tocSave();
  }
  function removeEntry(e) {
    if (!e.removable || !e.lyr) return;
    const i = LYR.indexOf(e.lyr);
    [...e.ids, ...e.labels].forEach(id => { if (map.getLayer(id)) map.removeLayer(id); });
    if (map.getSource(e.lyr.id)) map.removeSource(e.lyr.id);
    if (i >= 0) LYR.splice(i, 1);
    if (ATTR && ATTR.e === e) closeAttr();
    renderToc();
  }

  /* zoom, export */
  function zoomFeats(fs) {
    const bb = new maplibregl.LngLatBounds(); let any = false;
    fs.forEach(f => lyrParts(f.geometry, c => { bb.extend(c); any = true; }, () => {}));
    if (any && mapReady) map.fitBounds(bb, { padding: 60, maxZoom: 18, duration: 500 });
    return any;
  }
  function zoomEntry(e) {
    if (e.lyr) return zoomLayer(e.lyr);
    const gb = e.gis && GIS.find(x => x.key === e.gis)?.bounds;
    if (gb) { map.fitBounds(gb, { padding: 40, duration: 500 }); return; }   // the LGAs / state: the whole state, not the tiles in view
    if (zoomFeats(e.feats())) return;
    if (e.gis) { const g = GIS.find(x => x.key === e.gis); map.easeTo({ zoom: Math.max(map.getZoom(), g.minzoom + 0.5), duration: 500 }); topMsg(e.name + ': zoomed in to where the layer shows.'); return; }
    topMsg(e.name + ': nothing on the map yet.');
  }
  function exportEntry(e) {
    const fs = e.feats();
    if (!fs.length) { topMsg(e.name + ': nothing to export.'); return; }
    save(new Blob([JSON.stringify({ type: 'FeatureCollection', name: e.name, features: fs.map(f => ({ type: 'Feature', geometry: f.geometry, properties: Object.fromEntries(Object.entries(f.properties || {}).filter(([k]) => !k.startsWith('_'))) })) })], { type: 'application/geo+json' }),
      e.name.replace(/[^\w.-]+/g, '_') + '.geojson');
  }

  /* Properties: colour, size / width and how see-through, on the map at once */
  const propsEl = document.createElement('div');
  propsEl.className = 'spc-props'; propsEl.hidden = true; propsEl.setAttribute('role', 'dialog');
  function openProps(e) {
    const kinds = e.ids.map(id => map.getLayer(id)?.type).filter(Boolean);
    const paint = (id, p) => { try { return map.getPaintProperty(id, p); } catch (x) { return undefined; } };
    const first = (t, p) => { const id = e.ids.find(i => map.getLayer(i)?.type === t); return id ? paint(id, p) : undefined; };
    const colour = [first('circle', 'circle-color'), first('line', 'line-color'), first('fill', 'fill-color')].find(c => typeof c === 'string' && /^#/.test(c)) || e.sw[0];
    const size = kinds.includes('circle') ? (typeof first('circle', 'circle-radius') === 'number' ? first('circle', 'circle-radius') : 5) : (typeof first('line', 'line-width') === 'number' ? first('line', 'line-width') : 2);
    e._op = e._op ?? 100;
    propsEl.innerHTML = `<div class="ph"><b><i class="fas fa-sliders"></i> ${esc(e.name)}</b><button type="button" class="x" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
      <label>Colour <input type="color" data-p="c" value="${esc(colour)}"></label>
      <label>${kinds.includes('circle') ? 'Point size' : 'Line width'} <input type="range" data-p="s" min="1" max="${kinds.includes('circle') ? 14 : 8}" step="0.5" value="${size}"><span class="v">${size}</span></label>
      <label>Shown <input type="range" data-p="o" min="10" max="100" step="5" value="${e._op}"><span class="v">${e._op}%</span></label>
      <p class="spc-note">For this map only; not saved.</p>`;
    propsEl.hidden = false;
    $('mapbody').appendChild(propsEl);
    const set = (t, p, v) => e.ids.forEach(id => { if (map.getLayer(id)?.type === t) map.setPaintProperty(id, p, v); });
    const base = {}; e.ids.forEach(id => { const t = map.getLayer(id)?.type; if (t) base[id] = paint(id, t + '-opacity') ?? 1; });
    e._base = e._base || base;
    propsEl.querySelector('[data-p=c]').oninput = ev => { const c = ev.target.value; set('circle', 'circle-color', c); set('line', 'line-color', c); set('fill', 'fill-color', c); e.sw = [c, e.sw[1]]; };
    propsEl.querySelector('[data-p=s]').oninput = ev => { const v = +ev.target.value; ev.target.nextElementSibling.textContent = v; set('circle', 'circle-radius', v); set('line', 'line-width', v); };
    propsEl.querySelector('[data-p=o]').oninput = ev => { const v = +ev.target.value; e._op = v; ev.target.nextElementSibling.textContent = v + '%';
      e.ids.forEach(id => { const t = map.getLayer(id)?.type, b = e._base[id]; if (t && typeof b === 'number') map.setPaintProperty(id, t + '-opacity', b * v / 100); }); };
    propsEl.querySelector('.x').onclick = () => { propsEl.hidden = true; renderToc(); };
  }

  /* Road properties (Kunle, 2026-11-23: "the label is supposed to come between the 2 lines ... I want to move that
   | label maybe to the top of the line or the bottom of the line ... an offset"): an access road's label text, its
   | width on the ground, the label between the two lines or above / below the road a set distance from its edge, the
   | text size and colour. Shown as it is changed; Cancel (or closing) puts it back. The next road drawn takes them too. */
  function roadProps(roads) {
    if (!roads.length) { topMsg('Draw an access road first (the Access road tool).'); return; }
    const r = { ...ROAD_DEF, ...roads[0] }, before = roads.map(f => ({ ...f }));
    const d = flDialog(`<i class="fas fa-road" style="color:#1d4ed8"></i> Road properties · ${esc(roads.length === 1 ? roads[0].name : 'all ' + roads.length + ' access roads')}`,
      `<div class="spc-fl-g">
        <label>Label text<input type="text" data-r="label" maxlength="60" value="${esc(r.label)}" placeholder="Blank = no label"></label>
        <label>Road width (metres on the ground)<input type="number" data-r="width" min="2" max="100" step="0.5" value="${esc(r.width)}"></label>
        <label>Label position<select data-r="pos"><option value="centre">Between the two lines</option><option value="above">Above the road</option><option value="below">Below the road</option></select></label>
        <label>Offset from the road's edge (metres)<input type="number" data-r="offset" min="0" max="200" step="0.5" value="${esc(r.offset)}"></label>
        <label>Text size (pt)<input type="number" data-r="size" min="6" max="40" step="1" value="${esc(r.size)}"></label>
        <label>Colour (lines and label)<input type="color" data-r="color" value="${esc(r.color)}" style="height:38px;padding:2px"></label></div>
       <div class="spc-fl-note">Between the two lines the label stays inside the road at every zoom (the lines never get closer than the text) and grows as you zoom in. Above or below, it sits the offset away from the road's edge, on the side that reads as above or below.</div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Apply</button>', true);
    d.querySelector('[data-r=pos]').value = r.pos;
    const num = (k, lo, hi, dflt) => { const v = parseFloat(d.querySelector(`[data-r=${k}]`).value); return Number.isFinite(v) ? Math.min(hi, Math.max(lo, v)) : dflt; };
    const read = () => ({ label: d.querySelector('[data-r=label]').value.trim().slice(0, 60), width: num('width', 2, 100, ROAD_DEF.width), pos: d.querySelector('[data-r=pos]').value,
      offset: num('offset', 0, 200, 0), size: num('size', 6, 40, ROAD_DEF.size), color: d.querySelector('[data-r=color]').value });
    const apply = () => { const v = read(); roads.forEach(f => Object.assign(f, v)); renderDrawn(); d.querySelector('[data-r=offset]').disabled = v.pos === 'centre'; };
    d.querySelectorAll('[data-r]').forEach(i => { i.oninput = apply; i.onchange = apply; });
    apply();
    let kept = false;
    d._onClose = () => { if (!kept) { roads.forEach((f, i) => Object.assign(f, before[i])); renderDrawn(); } };
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => { apply(); kept = true; Object.assign(ROAD_LAST, read()); d.close(); topMsg(roads.length === 1 ? `${roads[0].name}: changed.` : 'Access roads: changed.'); };
  }

  /* Labeling (Kunle, 2026-11-23: "how can they tweak labels? ... move that label from on top of the line ... to the top
   | of the line or the bottom of the line ... an offset ... under properties, labeling properties"): a layer's labels:
   | where they sit (on / above / below a line; around a point), how far (mm on the map), their size and colours.
   | Kept in this browser for the next visit, like Display; Reset puts the layer's own back. */
  const LBL_KEY = 'spc-label-props';
  const lblLocal = () => { try { return JSON.parse(localStorage.getItem(LBL_KEY) || '{}') || {}; } catch (_) { return {}; } };
  const lblAll = () => MS_URL ? msPart('lbl') : lblLocal();
  const lblKeep = (k, v) => { if (MS_URL) { msSet(k, 'lbl', v); return; } try { const a = lblLocal(); if (v) a[k] = v; else delete a[k]; localStorage.setItem(LBL_KEY, JSON.stringify(a)); } catch (_) { /* private window */ } };
  /* Layer settings kept in KLAES (user, 2026-11-24): each person's Layer Properties and labels per layer, loaded when
   | the map opens and saved as they change, so they follow the person to any computer; a feature layer can also carry
   | its maker's default for everyone (l.display). Settings kept in this browser before are carried up once. */
  const MS_URL = (root.dataset.fl || '').replace(/\/feature-layers$/, '/map-settings');
  const MS = {};   // {layer key: {lp, lbl}}
  const msTimers = {};
  const msPart = part => Object.fromEntries(Object.entries(MS).filter(([, v]) => v && v[part]).map(([k, v]) => [k, v[part]]));
  function msSet(k, part, v) {
    const cur = { ...(MS[k] || {}) }; if (v) cur[part] = v; else delete cur[part];
    if (Object.keys(cur).length) MS[k] = cur; else delete MS[k];
    clearTimeout(msTimers[k]);
    msTimers[k] = setTimeout(() => fetch(`${MS_URL}/${encodeURIComponent(k)}`, { method: 'PUT', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf || '' }, body: JSON.stringify({ settings: MS[k] || null }) })
      .then(r => { if (!r.ok) topMsg('The layer settings were not saved in KLAES (the server said ' + r.status + ').'); }).catch(() => topMsg('The layer settings were not saved in KLAES: no connection.')), 400);
  }
  async function msInit() {
    if (!MS_URL) return;
    try {
      const r = await fetch(MS_URL, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      if (!r.ok) return;
      Object.assign(MS, (await r.json()).settings || {});
      tocRestore(); applyOrder();
      // Settings this browser kept before: up into KLAES once, where KLAES has none for that layer.
      const oldLp = (() => { try { return JSON.parse(localStorage.getItem('spc-layer-props') || '{}') || {}; } catch (_) { return {}; } })(), oldLbl = lblLocal();
      Object.entries(oldLp).forEach(([k, v]) => { if (!MS[k] || !MS[k].lp) msSet(k, 'lp', v); });
      Object.entries(oldLbl).forEach(([k, v]) => { if (!MS[k] || !MS[k].lbl) msSet(k, 'lbl', v); });
      try { localStorage.removeItem('spc-layer-props'); localStorage.removeItem(LBL_KEY); } catch (_) { /* private window */ }
      // Shown again with them.
      Object.values(ENTRY).forEach(e => { e._lp = false; e._lbl = false; applyVis(e); });
      renderToc();
    } catch (_) { /* the map works without them */ }
  }
  // The road label has its own settings (Road properties); Map Graphics text is the graphic itself.
  const lblIds = e => (e.labels || []).filter(id => id !== 'drawn-road-label' && id !== 'gfx-text' && id !== 'gtext' && map && map.getLayer(id));
  const lblIsLine = e => lblIds(e).some(id => map.getLayoutProperty(id, 'symbol-placement') === 'line');
  function lblApply(e, v) {
    lblIds(e).forEach(id => {
      const L = map.getLayer(id);
      if (!L._spcLbl) L._spcLbl = { size: map.getLayoutProperty(id, 'text-size'), offset: map.getLayoutProperty(id, 'text-offset'), anchor: map.getLayoutProperty(id, 'text-anchor'),
        color: map.getPaintProperty(id, 'text-color'), halo: map.getPaintProperty(id, 'text-halo-color'), haloW: map.getPaintProperty(id, 'text-halo-width') };
      const o = L._spcLbl, set = (k, val) => map.setLayoutProperty(id, k, val), paint = (k, val) => map.setPaintProperty(id, k, val);
      set('text-size', v && v.size ? v.size : o.size);
      paint('text-color', v && v.color ? v.color : o.color);
      paint('text-halo-color', v && v.halo && v.halo !== 'none' ? v.halo : o.halo);
      paint('text-halo-width', v && v.halo === 'none' ? 0 : o.haloW);
      const pos = v && v.pos && v.pos !== 'default' ? v.pos : null;
      if (!pos) { set('text-offset', o.offset); set('text-anchor', o.anchor); return; }
      const size = v.size || (typeof o.size === 'number' ? o.size : 12), g = 0.7 + (+v.mm || 0) * 3.78 / size;   // mm on the screen as ems of the text
      if (map.getLayoutProperty(id, 'symbol-placement') === 'line') {
        // Offsets go by the line's own direction: a line drawn right to left (_up -1) takes the other side.
        const y = pos === 'above' ? -g : pos === 'below' ? g : 0;
        set('text-anchor', 'center'); set('text-offset', y ? ['case', ['==', ['get', '_up'], -1], ['literal', [0, -y]], ['literal', [0, y]]] : [0, 0]); return;
      }
      const at = { above: ['bottom', [0, -g]], below: ['top', [0, g]], left: ['right', [-g, 0]], right: ['left', [g, 0]], centre: ['center', [0, 0]] }[pos] || ['center', [0, 0]];
      set('text-anchor', at[0]); set('text-offset', at[1]);
    });
  }
  function labelProps(e) {
    const ids = lblIds(e); if (!ids.length) { topMsg(e.name + ': no labels to set.'); return; }
    const line = lblIsLine(e), v0 = lblAll()[e.key] || {};
    const hex = (c, dflt) => (typeof c === 'string' && /^#[0-9a-f]{6}$/i.test(c) ? c : dflt);
    const L0 = map.getLayer(ids[0])._spcLbl || { size: map.getLayoutProperty(ids[0], 'text-size'), color: map.getPaintProperty(ids[0], 'text-color'), halo: map.getPaintProperty(ids[0], 'text-halo-color') };
    const curSize = v0.size || (typeof L0.size === 'number' ? L0.size : 12);
    const curCol = v0.color || hex(L0.color, '#111827'), curHalo = v0.halo && v0.halo !== 'none' ? v0.halo : hex(L0.halo, '#ffffff');
    const opts = line ? [['default', 'As the layer sets it'], ['on', 'On the line'], ['above', 'Above the line'], ['below', 'Below the line']]
      : [['default', 'As the layer sets it'], ['above', 'Above'], ['below', 'Below'], ['left', 'Left'], ['right', 'Right'], ['centre', 'Centred']];
    const d = flDialog(`<i class="fas fa-font" style="color:#1d4ed8"></i> Labeling · ${esc(e.name)}`,
      `<div class="spc-fl-g">
        <label>Label position<select data-l="pos">${opts.map(([k, t]) => `<option value="${k}">${t}</option>`).join('')}</select></label>
        <label>Offset (mm on the map)<input type="number" data-l="mm" min="0" max="50" step="0.5" value="${esc(v0.mm ?? 0)}"></label>
        <label>Text size (pt)<input type="number" data-l="size" min="6" max="40" step="1" value="${esc(curSize)}"></label>
        <label>Text colour<input type="color" data-l="color" value="${esc(curCol)}" style="height:38px;padding:2px"></label>
        <label>Halo (outline round the text)<select data-l="halo-on"><option value="1">On</option><option value="0">Off</option></select></label>
        <label>Halo colour<input type="color" data-l="halo" value="${esc(curHalo)}" style="height:38px;padding:2px"></label></div>
       <div class="spc-fl-note">${line ? 'Above / below: the label sits beside the line, the offset away from it, as the label reads (the map keeps text the right way up).' : 'The label sits on that side of each shape, the offset away from it.'}${e.key === 'roads' ? ' Access road labels have their own settings: Road properties (click the road with Select, or its button in the shapes list).' : ''} Kept in this browser.</div>`,
      '<button type="button" data-reset style="margin-right:auto">Reset</button><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Apply</button>', true);
    d.querySelector('[data-l=pos]').value = v0.pos || 'default';
    d.querySelector('[data-l=halo-on]').value = v0.halo === 'none' ? '0' : '1';
    const touched = new Set(Object.keys(v0));
    const read = () => {
      const q = k => d.querySelector(`[data-l=${k}]`);
      const v = { pos: q('pos').value, mm: Math.max(0, Math.min(50, +q('mm').value || 0)) };
      if (touched.has('size')) v.size = Math.max(6, Math.min(40, +q('size').value || curSize));
      if (touched.has('color')) v.color = q('color').value;
      if (q('halo-on').value === '0') v.halo = 'none'; else if (touched.has('halo')) v.halo = q('halo').value;
      return v;
    };
    const live = () => {
      const v = read(); lblApply(e, v);
      d.querySelector('[data-l=mm]').disabled = ['default', 'on', 'centre'].includes(v.pos);
      d.querySelector('[data-l=halo]').disabled = v.halo === 'none';
    };
    d.querySelectorAll('[data-l]').forEach(i => { const go = () => { touched.add(i.dataset.l); live(); }; i.oninput = go; i.onchange = go; });
    live();
    let kept = false;
    d._onClose = () => { if (!kept) lblApply(e, lblAll()[e.key] || null); };
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-reset]').onclick = () => { lblKeep(e.key, null); kept = true; lblApply(e, null); d.close(); topMsg(e.name + ': labels back as the layer sets them.'); };
    d.querySelector('[data-save]').onclick = () => { const v = read(); lblKeep(e.key, v); lblApply(e, v); kept = true; d.close(); if (!e.labelsOn) { e.labelsOn = true; applyVis(e); } };
  }

  /* Layer Properties, as ArcMap's (Kunle, 2026-11-23, Recording 88; samples 13–19): General (name, visible,
   | description, credits, Scale Range: out beyond / in beyond), Source (extent and data source), Display
   | (transparency), Symbology (single symbol or categories by a field), Fields (which show in the attribute table, their
   | order, aliases) and Labels (on / off, label field, position, offset, size, colours). For this map: kept in this
   | browser for the next visit (the layer's data and fields are changed in Feature Class Properties). */
  const LP_KEY = 'spc-layer-props';
  const lpLocal = () => { try { return JSON.parse(localStorage.getItem(LP_KEY) || '{}') || {}; } catch (_) { return {}; } };
  const lpAll = () => MS_URL ? msPart('lp') : lpLocal();
  const lpKeep = (k, v) => { if (MS_URL) { msSet(k, 'lp', v); return; } try { const a = lpLocal(); if (v) a[k] = v; else delete a[k]; localStorage.setItem(LP_KEY, JSON.stringify(a)); } catch (_) { /* private window */ } };
  // A feature layer's default for everyone (its maker's), under the person's own.
  const lpDefault = e => (e && e.fl && e.fl.display) || null;
  const LP_SCALES = [500, 1000, 2500, 5000, 10000, 25000, 50000, 100000, 250000];
  const curScale = () => { const sc = mPerPx(map.getCenter().lat, map.getZoom()) / 0.0002645833; return Math.round(sc / 10) * 10; };
  const LP_PALETTE = ['#2563eb', '#16a34a', '#dc2626', '#d97706', '#7c3aed', '#0891b2', '#db2777', '#65a30d', '#ea580c', '#0f766e', '#9333ea', '#ca8a04', '#be123c', '#4f46e5', '#059669'];
  // The values a layer's records hold for a field.
  // A layer's fields are its own list (cols), shown even while it is empty (Kunle, 2026-11-24: "I'm supposed to see the
  // field"); only a layer without one falls back to what its features hold.
  const lpFields = e => e.fl ? (e.fl.fields || []).map(f => f.name) : e.cols ? [...e.cols]
    : [...new Set(e.feats().slice(0, 500).flatMap(f => Object.keys(f.properties || {})))].filter(k => !k.startsWith('_'));
  // Paint the layer's own map layers: single symbol or categories.
  function lpSymApply(e, sym) {
    e.ids.forEach(id => {
      const L = map.getLayer(id); if (!L) return;
      const t = L.type, props = t === 'fill' ? ['fill-color', 'fill-opacity'] : t === 'line' ? ['line-color', 'line-width'] : t === 'circle' ? ['circle-color', 'circle-radius'] : [];
      if (!L._spcPaint) L._spcPaint = Object.fromEntries(props.map(p => [p, map.getPaintProperty(id, p)]));
      const o = L._spcPaint, set = (p, v) => { if (props.includes(p)) map.setPaintProperty(id, p, v === undefined ? o[p] : v); };
      props.forEach(p => set(p, undefined));
      if (!sym) return;
      const outline = t === 'line' && e.kind === 'poly';
      if (sym.mode === 'cat' && sym.field && sym.items && sym.items.length) {
        const m = ['match', ['to-string', ['coalesce', ['get', sym.field], '']], ...sym.items.flatMap(([v, c]) => [String(v), c]), sym.other || '#9ca3af'];
        if (t === 'fill') { set('fill-color', m); set('fill-opacity', (sym.fillOp ?? 35) / 100); }
        else if (t === 'line' && !outline) set('line-color', m);
        else if (t === 'circle') set('circle-color', m);
        if (outline) { set('line-color', sym.outline || '#111827'); set('line-width', +sym.ow || 1.5); }
        return;
      }
      if (t === 'fill') { set('fill-color', sym.fill); set('fill-opacity', (sym.fillOp ?? 18) / 100); }
      else if (t === 'line') { set('line-color', outline ? sym.outline : sym.line); set('line-width', +(outline ? sym.ow : sym.lw) || 2); }
      else if (t === 'circle') { set('circle-color', sym.pt); set('circle-radius', +sym.ps || 6); }
    });
  }
  // Scale range: hidden when zoomed out beyond 1 : out, or in beyond 1 : in (0 = no limit).
  function lpScaleApply(e, out, inn) {
    e.minScale = out || 0; e.maxScale = inn || 0;
    if (!mapReady) return;
    [...e.ids, ...e.labels].forEach(id => {
      const L = map.getLayer(id); if (!L) return;
      if (L._spcMin === undefined) { L._spcMin = L.minzoom || 0; L._spcMax = L.maxzoom ?? 24; }
      map.setLayerZoomRange(id, out ? Math.max(L._spcMin, zoomFor(out)) : L._spcMin, inn ? Math.min(L._spcMax, zoomFor(inn)) : L._spcMax);
    });
  }
  // A layer's stored properties, back when it is first shown.
  function lpRestore(e) {
    const v = lpAll()[e.key] || (lpDefault(e) || {}).lp; if (!v || !mapReady) return;
    if (v.name) e.name = v.name;
    if (v.out || v.inn) lpScaleApply(e, v.out, v.inn);
    if (v.sym) lpSymApply(e, v.sym);
    if (v.op !== undefined) lpOpacity(e, v.op);
    if (v.labelField && e.fl) lpLabelField(e, v.labelField);
    ['desc', 'credits', 'attrOff', 'attrOrder', 'attrAlias'].forEach(k => { if (v[k] !== undefined) e[k] = v[k]; });
  }
  function lpOpacity(e, op) {
    e._op = op;
    e.ids.forEach(id => { const L = map.getLayer(id); if (!L) return; const t = L.type, p = t + '-opacity';
      if (!['fill', 'line', 'circle', 'raster', 'symbol'].includes(t)) return;
      if (L._spcOpBase === undefined) { const b = map.getPaintProperty(id, t === 'symbol' ? 'text-opacity' : p); L._spcOpBase = typeof b === 'number' ? b : 1; }
      map.setPaintProperty(id, t === 'symbol' ? 'text-opacity' : p, L._spcOpBase * op / 100); });
  }
  function lpLabelField(e, field) {
    const id = flKey(e.fl) + '-label'; if (!map.getLayer(id)) return;
    map.setLayoutProperty(id, 'text-field', ['to-string', ['coalesce', ['get', field], '']]);
  }
  function layerProps(e, tab) {
    if (!e || !mapReady) return;
    // A Kano GIS layer's fields are its table's columns on the server (the tiles in view may hold none).
    if (e.gis && GIS_TABLE_URL && !e.cols && !e._colsAsked) {
      e._colsAsked = true;
      fetch(GIS_TABLE_URL.replace('__LAYER__', e.gis) + '?page=1', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(r => (r.ok ? r.json() : null)).then(j => { if (j && Array.isArray(j.columns)) e.cols = j.columns; })
        .catch(() => {}).finally(() => layerProps(e, tab));
      return;
    }
    const v0 = lpAll()[e.key] || (lpDefault(e) || {}).lp || {}, feats = e.grid ? [] : e.feats(), code = gridCode();
    const kinds = new Set(e.ids.map(id => map.getLayer(id)?.type).filter(Boolean));
    // Source: the extent in the card's system, and where the data comes from.
    let ext = null;
    feats.slice(0, 5000).forEach(f => lyrParts(f.geometry, c => { const [x, y] = toXY(code, c[0], c[1]); ext = ext ? [Math.min(ext[0], x), Math.min(ext[1], y), Math.max(ext[2], x), Math.max(ext[3], y)] : [x, y, x, y]; }, () => {}));
    const l = e.fl, src = l ? [['Data Type', l.local ? (l.local === 'gdb' ? 'File Geodatabase Feature Class (this computer)' : 'Shapefile Feature Class (this computer)') : l.portal ? 'KLAES server feature layer (KN-MLPP-SG)' : 'KLAES server feature layer'],
        ['Database', l.local ? (l.local === 'gdb' ? `${l.gdb || l.name}.gdb${l.loc ? ' in …\\' + l.loc.name : ''}` : (l.loc ? '…\\' + l.loc.name : 'Downloads')) : 'KLAES (SQL Server)'], ['Feature Class', l.name],
        ['Geometry Type', { point: 'Point', line: 'Polyline', polygon: 'Polygon' }[l.geometry_type]], ['Fields', (l.fields || []).length], ['Made by', l.created_by_name || '—']]
      : e.gis ? [['Data Type', 'Kano GIS reference layer (vector tiles)'], ['Database', 'KLAES GIS store (kano_gis_tables)'], ['Note', 'Reference data: never deleted from the map']]
      : e.lyr ? [['Data Type', 'Added file'], ['From', e.lyr.fc._from || e.lyr.name]]
      : [['Data Type', 'This plan (on the card)'], ['Note', e.group === 'plan-feat' ? 'Goes with the plan when it is submitted' : e.group === 'plan-gfx' || e.group === 'plan-text' ? 'Graphics stay on this map: they are not submitted with the plan' : '']];
    src.push(['Projected Coordinate System', GRID_NAME[code] || code], ['Records', feats.length]);
    const scaleSel = (k, val) => `<select data-lp="${k}"><option value="0">&lt;None&gt;</option>${[...new Set([...LP_SCALES, val || 0].filter(Boolean))].sort((a, b) => a - b).map(s => `<option value="${s}" ${s === val ? 'selected' : ''}>1:${s.toLocaleString('en')}</option>`).join('')}</select>`;
    const fieldsList = lpFields(e), colsAll = l ? ['_oid', '_shape', ...fieldsList, ...(l.geometry_type !== 'point' ? ['_len'] : []), ...(l.geometry_type === 'polygon' ? ['_area'] : [])] : fieldsList;
    const colName = k => ({ _oid: 'OID', _shape: 'Shape', _len: 'Shape_Length', _area: 'Shape_Area' })[k] || k;
    const ordered = (e.attrOrder || v0.attrOrder || []).filter(k => colsAll.includes(k)); colsAll.forEach(k => { if (!ordered.includes(k)) ordered.push(k); });
    const off = new Set(e.attrOff || v0.attrOff || []);
    const sym = v0.sym || { mode: 'single' }, sw = e.sw[0] || '#2563eb';
    const lbl = lblAll()[e.key] || (lpDefault(e) || {}).lbl || {};
    const labelFields = l ? (l.fields || []).filter(f => ['text', 'integer', 'decimal', 'date'].includes(f.type)).map(f => f.name) : [];
    const T = {
      general: `<div class="spc-fl-g"><label>Layer Name<input type="text" data-lp="name" maxlength="80" value="${esc(e.name)}"></label>
          <label style="flex-direction:row;align-items:center;gap:8px;display:flex"><input type="checkbox" data-lp="vis" ${e.on ? 'checked' : ''}> Visible</label></div>
        <label>Description<textarea data-lp="desc" rows="3" maxlength="1000" style="width:100%;border:1px solid #cbd5e1;border-radius:6px;padding:6px 8px;font:inherit">${esc(e.desc || v0.desc || '')}</textarea></label>
        <label>Credits<input type="text" data-lp="credits" maxlength="200" value="${esc(e.credits || v0.credits || '')}"></label>
        <fieldset style="border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px"><legend style="font-weight:600;font-size:13px;padding:0 4px">Scale Range</legend>
          <div class="spc-fl-note" style="margin:0 0 6px">You can set the range of scales at which this layer is shown.</div>
          <label style="display:flex;gap:8px;align-items:center"><input type="radio" name="spc_lp_sr" value="all" ${e.minScale || e.maxScale ? '' : 'checked'}> Show layer at all scales</label>
          <label style="display:flex;gap:8px;align-items:center"><input type="radio" name="spc_lp_sr" value="range" ${e.minScale || e.maxScale ? 'checked' : ''}> Don't show layer when zoomed:</label>
          <div class="spc-fl-g" style="margin-left:24px"><label>Out beyond (minimum scale)${scaleSel('out', e.minScale)}</label><label>In beyond (maximum scale)${scaleSel('inn', e.maxScale)}</label></div>
          <button type="button" class="spc-lp-btn" data-lp-cur style="margin-left:24px">Use the current scale (1:${curScale().toLocaleString('en')}) as Out beyond</button></fieldset>`,
      source: `<fieldset style="border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px"><legend style="font-weight:600;font-size:13px;padding:0 4px">Extent</legend>
          ${ext ? `<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:4px;text-align:center;font-family:Consolas,monospace;font-size:12.5px"><span></span><span>Top: ${ext[3].toFixed(3)} m</span><span></span>
            <span>Left: ${ext[0].toFixed(3)} m</span><span></span><span>Right: ${ext[2].toFixed(3)} m</span><span></span><span>Bottom: ${ext[1].toFixed(3)} m</span><span></span></div>` : '<div class="spc-fl-note">Nothing on the map yet.</div>'}</fieldset>
        <fieldset style="border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px"><legend style="font-weight:600;font-size:13px;padding:0 4px">Data Source</legend>
          <table class="spc-fl-t"><tbody>${src.map(([k, v]) => `<tr><td>${esc(k)}:</td><td>${esc(v)}</td></tr>`).join('')}</tbody></table></fieldset>`,
      display: `<label>Transparency (%)<input type="number" data-lp="transp" min="0" max="90" step="5" value="${100 - (e._op ?? v0.op ?? 100)}"></label>
        <div class="spc-fl-note">0 = solid; the higher, the more the map shows through.</div>`,
      symbology: `<div class="spc-fl-g"><label>Show<select data-lp="symmode"><option value="single">Features: Single symbol</option><option value="cat">Categories: Unique values</option></select></label></div>
        <div data-lp-single style="display:grid;gap:8px"><div class="spc-fl-g">
          ${kinds.has('fill') ? `<label>Fill colour<input type="color" data-lp="fill" value="${esc(sym.fill || sw)}" style="height:38px;padding:2px"></label><label>Fill shown (%)<input type="number" data-lp="fillOp" min="0" max="100" step="5" value="${sym.fillOp ?? 18}"></label>` : ''}
          ${kinds.has('line') && e.kind === 'poly' ? `<label>Outline colour<input type="color" data-lp="outline" value="${esc(sym.outline || sw)}" style="height:38px;padding:2px"></label><label>Outline width<input type="number" data-lp="ow" min="0.5" max="10" step="0.5" value="${sym.ow || 2}"></label>` : ''}
          ${kinds.has('line') && e.kind !== 'poly' ? `<label>Line colour<input type="color" data-lp="line" value="${esc(sym.line || sw)}" style="height:38px;padding:2px"></label><label>Line width<input type="number" data-lp="lw" min="0.5" max="12" step="0.5" value="${sym.lw || 2.5}"></label>` : ''}
          ${kinds.has('circle') ? `<label>Point colour<input type="color" data-lp="pt" value="${esc(sym.pt || sw)}" style="height:38px;padding:2px"></label><label>Point size<input type="number" data-lp="ps" min="2" max="20" step="0.5" value="${sym.ps || 6}"></label>` : ''}
          ${!kinds.has('fill') && !kinds.has('line') && !kinds.has('circle') ? '<div class="spc-fl-note">This layer has no symbol to change here.</div>' : ''}</div></div>
        <div data-lp-cat style="display:grid;gap:8px" hidden><div class="spc-fl-g"><label>Value Field<select data-lp="catfield">${fieldsList.map(f => `<option ${sym.field === f ? 'selected' : ''}>${esc(f)}</option>`).join('')}</select></label>
          <label>All other values<input type="color" data-lp="other" value="${esc(sym.other || '#9ca3af')}" style="height:38px;padding:2px"></label></div>
          <div><button type="button" class="spc-lp-btn" data-lp-addall><i class="fas fa-list"></i> Add All Values</button></div>
          <div style="max-height:220px;overflow:auto"><table class="spc-fl-t"><thead><tr><th>Symbol</th><th>Value</th><th>Count</th></tr></thead><tbody data-lp-cats></tbody></table></div></div>`,
      fields: `<div class="spc-fl-note" style="margin:0">Choose which fields will be visible in the attribute table, and their order.</div>
        <div style="display:flex;gap:10px"><div style="flex:1;border:1px solid #e2e8f0;border-radius:8px;max-height:280px;overflow:auto" data-lp-fl>${ordered.map(k => `<div data-k="${esc(k)}" style="display:flex;gap:8px;align-items:center;padding:4px 8px;cursor:pointer"><input type="checkbox" aria-label="Visible: ${esc(colName(k))}" ${off.has(k) ? "" : "checked"}><span>${esc(colName(k))}</span></div>`).join('') || '<div class="spc-fl-note" style="padding:8px">No fields.</div>'}</div>
          <div style="display:grid;gap:6px;align-content:start"><button type="button" class="spc-lp-btn" data-lp-up title="Move up"><i class="fas fa-arrow-up"></i></button><button type="button" class="spc-lp-btn" data-lp-down title="Move down"><i class="fas fa-arrow-down"></i></button></div></div>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-lp="alias" ${e.attrAlias ?? v0.attrAlias ? 'checked' : ''}> Show field aliases in the attribute table</label>
        <div class="spc-fl-props" data-lp-fd></div>`,
      labels: lblIds(e).length || (l && map.getLayer(flKey(l) + '-label')) ? `<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-lp="lblon" ${e.labelsOn ? 'checked' : ''}> Label features in this layer</label>
        ${labelFields.length ? `<label>Label Field<select data-lp="lblfield">${labelFields.map(f => `<option ${(v0.labelField || '') === f ? 'selected' : ''}>${esc(f)}</option>`).join('')}</select></label>` : ''}
        <div class="spc-fl-g"><label>Position<select data-lp="lpos">${(lblIsLine(e) ? [['default', 'As the layer sets it'], ['on', 'On the line'], ['above', 'Above the line'], ['below', 'Below the line']] : [['default', 'As the layer sets it'], ['above', 'Above'], ['below', 'Below'], ['left', 'Left'], ['right', 'Right'], ['centre', 'Centred']]).map(([k, t]) => `<option value="${k}" ${(lbl.pos || 'default') === k ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
          <label>Offset (mm on the map)<input type="number" data-lp="lmm" min="0" max="50" step="0.5" value="${lbl.mm ?? 0}"></label>
          <label>Text size (pt)<input type="number" data-lp="lsize" min="6" max="40" step="1" value="${lbl.size || 12}"></label>
          <label>Text colour<input type="color" data-lp="lcol" value="${esc(lbl.color || '#111827')}" style="height:38px;padding:2px"></label>
          <label>Halo<select data-lp="lhalo"><option value="1">On</option><option value="0" ${lbl.halo === 'none' ? 'selected' : ''}>Off</option></select></label></div>
        ${e.key === 'roads' ? '<div class="spc-fl-note">Access road labels: Road properties (click a road with Select).</div>' : ''}`
        : '<div class="spc-fl-note">This layer has no labels.</div>',
    };
    const TABS = [['general', 'General'], ['source', 'Source'], ['display', 'Display'], ['symbology', 'Symbology'], ['fields', 'Fields'], ['labels', 'Labels']];
    const d = flDialog(`<i class="fas fa-sliders" style="color:#1d4ed8"></i> Layer Properties · ${esc(e.name)}`,
      `<div class="spc-fl-tabs" role="tablist">${TABS.map(([k, t]) => `<button type="button" role="tab" data-lptab="${k}">${t}</button>`).join('')}</div>
       ${TABS.map(([k]) => `<div data-lppane="${k}" style="display:grid;gap:10px" hidden>${T[k]}</div>`).join('')}`,
      `<span style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">${e.fl && e.fl.can_manage && !e.fl.local ? '<label style="display:flex;gap:6px;align-items:center;font-size:12.5px"><input type="checkbox" data-lp-def> Also make these the layer\'s default for everyone</label>' : ''}
        ${lpAll()[e.key] && lpDefault(e) ? '<button type="button" data-lp-usedef>Use the layer\'s default</button>' : ''}<span class="spc-fl-note" style="margin:0">${MS_URL ? 'Kept in KLAES for you.' : 'Kept in this browser.'}</span></span>
       <span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" data-apply>Apply</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> OK</button></span>`);
    const q = k => d.querySelector(`[data-lp="${k}"]`);
    const show = t => { d.querySelectorAll('[data-lptab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.lptab === t))); d.querySelectorAll('[data-lppane]').forEach(x => { x.hidden = x.dataset.lppane !== t; }); };
    d.querySelectorAll('[data-lptab]').forEach(b => b.onclick = () => show(b.dataset.lptab)); show(tab || 'general');
    d.querySelector('[data-lp-cur]').onclick = () => { const s = curScale(); const sel = q('out'); if (![...sel.options].some(o => +o.value === s)) sel.insertAdjacentHTML('beforeend', `<option value="${s}">1:${s.toLocaleString('en')}</option>`); sel.value = String(s); d.querySelector('[name=spc_lp_sr][value=range]').checked = true; };
    // Symbology: single / categories.
    const symSync = () => { const c = q('symmode').value === 'cat'; d.querySelector('[data-lp-single]').hidden = c; d.querySelector('[data-lp-cat]').hidden = !c; };
    q('symmode').value = sym.mode === 'cat' ? 'cat' : 'single'; q('symmode').onchange = symSync; symSync();
    const catRows = items => { d.querySelector('[data-lp-cats]').innerHTML = items.map(([v, c, n], i) => `<tr><td><input type="color" data-cat="${i}" value="${esc(c)}" style="width:44px;height:26px;padding:1px"></td><td data-catv="${i}">${esc(v === '' ? '<blank>' : v)}</td><td>${n ?? ''}</td></tr>`).join(''); };
    let cats = (sym.items || []).map(([v, c]) => [v, c, '']);
    catRows(cats);
    d.querySelector('[data-lp-addall]').onclick = () => {
      const f = q('catfield').value, counts = new Map();
      feats.forEach(x => { const v = String(x.properties?.[f] ?? ''); counts.set(v, (counts.get(v) || 0) + 1); });
      cats = [...counts.entries()].sort((a, b) => b[1] - a[1]).slice(0, 40).map(([v, n], i) => [v, LP_PALETTE[i % LP_PALETTE.length], n]);
      catRows(cats); if (counts.size > 40) d.err(`${counts.size} values: the first 40 are listed; the rest take "All other values".`);
    };
    // Fields: visible ticks and order; a clicked field's details.
    let curF = null;
    const flBox = d.querySelector('[data-lp-fl]');
    flBox.querySelectorAll('[data-k]').forEach(r => r.onclick = ev => { if (ev.target.tagName === 'INPUT') return; curF = r; flBox.querySelectorAll('[data-k]').forEach(x => x.style.background = x === r ? '#dbeafe' : '');
      const k = r.dataset.k, fd = l && (l.fields || []).find(x => x.name === k);
      d.querySelector('[data-lp-fd]').innerHTML = `<div class="spc-fl-ph">Field Details</div><table class="spc-fl-t"><tbody><tr><td>Name</td><td>${esc(colName(k))}</td></tr><tr><td>Alias</td><td>${esc(fd ? fd.alias || fd.name : colName(k))}</td></tr>
        <tr><td>Data Type</td><td>${esc(fd ? (FL_TYPES[fd.type] || [fd.type])[0] : k === '_oid' ? 'Object ID' : k === '_shape' ? 'Geometry' : k.startsWith('_') ? 'Double' : 'Text')}</td></tr>${fd && fd.length ? `<tr><td>Length</td><td>${esc(fd.length)}</td></tr>` : ''}</tbody></table>`; });
    const move = dir => { if (!curF) return; const sib = dir < 0 ? curF.previousElementSibling : curF.nextElementSibling; if (!sib) return; if (dir < 0) sib.before(curF); else sib.after(curF); };
    d.querySelector('[data-lp-up]').onclick = () => move(-1); d.querySelector('[data-lp-down]').onclick = () => move(1);
    const apply = () => {
      const v = { ...(lpAll()[e.key] || {}) };
      // General
      const nm = q('name').value.trim(); if (nm && nm !== e.name) { e.name = nm; v.name = nm; }
      e.desc = v.desc = q('desc').value.trim(); e.credits = v.credits = q('credits').value.trim();
      if (q('vis').checked !== e.on) { e.on = q('vis').checked; applyVis(e, true); }
      const range = d.querySelector('[name=spc_lp_sr]:checked').value === 'range';
      v.out = range ? +q('out').value : 0; v.inn = range ? +q('inn').value : 0;
      if (v.out && v.inn && v.inn >= v.out) { d.err('In beyond must be a larger-scale (smaller number) than Out beyond, e.g. Out beyond 1:50,000 and In beyond 1:1,000.'); return false; }
      lpScaleApply(e, v.out, v.inn);
      // Display
      const op = 100 - Math.max(0, Math.min(90, +q('transp').value || 0)); v.op = op; lpOpacity(e, op);
      // Symbology
      if (q('symmode').value === 'cat') {
        d.querySelectorAll('[data-cat]').forEach(i => { cats[+i.dataset.cat][1] = i.value; });
        v.sym = { mode: 'cat', field: q('catfield').value, items: cats.map(([a, c]) => [a, c]), other: q('other').value, outline: sym.outline, ow: sym.ow };
      } else {
        const g = k => q(k) ? q(k).value : undefined;
        v.sym = { mode: 'single', fill: g('fill'), fillOp: q('fillOp') ? +q('fillOp').value : undefined, outline: g('outline'), ow: g('ow'), line: g('line'), lw: g('lw'), pt: g('pt'), ps: g('ps') };
      }
      lpSymApply(e, v.sym);
      const swc = v.sym.mode === 'single' ? (v.sym.fill || v.sym.line || v.sym.pt || v.sym.outline) : null; if (swc) e.sw = [swc, e.sw[1]];
      // Fields
      v.attrOrder = e.attrOrder = [...flBox.querySelectorAll('[data-k]')].map(r => r.dataset.k);
      v.attrOff = e.attrOff = [...flBox.querySelectorAll('[data-k]')].filter(r => !r.querySelector('input').checked).map(r => r.dataset.k);
      v.attrAlias = e.attrAlias = q('alias').checked;
      // Labels
      if (q('lblon')) {
        e.labelsOn = q('lblon').checked;
        if (q('lblfield')) { v.labelField = q('lblfield').value; lpLabelField(e, v.labelField); }
        const lv = { pos: q('lpos').value, mm: +q('lmm').value || 0, size: +q('lsize').value || 12, color: q('lcol').value, ...(q('lhalo').value === '0' ? { halo: 'none' } : {}) };
        lblKeep(e.key, lv); lblApply(e, lv);
      }
      lpKeep(e.key, v); applyVis(e); renderToc();
      if (ATTR && ATTR.e === e && !attrEl.hidden) openAttr(e);
      // The layer's default for everyone (its maker / a Super Admin).
      const def = d.querySelector('[data-lp-def]');
      if (def && def.checked) {
        const display = { lp: v, lbl: lblAll()[e.key] || null };
        flFetch(`${FL_URL}/${e.fl.id}/display`, { method: 'PUT', json: { display } }).then(j => { e.fl.display = j.display; topMsg(`${e.name}: these settings are now the layer's default for everyone.`); })
          .catch(x => topMsg('The default was not saved: ' + x.message));
      }
      return true;
    };
    d.querySelector('[data-cancel]').onclick = d.close;
    const ud = d.querySelector('[data-lp-usedef]');
    if (ud) ud.onclick = () => { lpKeep(e.key, null); lblKeep(e.key, null); d.close(); lpScaleApply(e, 0, 0); lpSymApply(e, null); lpOpacity(e, 100); lblApply(e, null); e._lp = false; e._lbl = false; e.attrOff = e.attrOrder = undefined; applyVis(e); renderToc(); topMsg(`${e.name}: back to the layer's default.`); };
    d.querySelector('[data-apply]').onclick = () => { d.err(''); apply(); };
    d.querySelector('[data-save]').onclick = () => { d.err(''); if (apply()) d.close(); };
  }

  /* Convert Graphics To Features (Kunle, 2026-11-23, Recording 88; samples 05, 06): graphics of one kind (polygons,
   | lines, markers or text), all or the selected one, become features of a layer: an existing layer of that type or a
   | new one (made with Create Feature: KLAES server, a Shapefile or a geodatabase, in a feature dataset if wanted).
   | Text becomes points with the text, size, angle and colour, labelled with the text (GDAL cannot write ArcGIS
   | annotation classes), at the reference scale given. The graphics can be deleted after. */
  const GFX_KIND = { polygon: ['box', 'poly', 'circle', 'ellipse'], line: ['line', 'curve', 'free', 'arrow'], point: ['marker'], text: ['text'] };
  const GFX_KIND_NAME = { polygon: 'Polygon graphics', line: 'Line graphics', point: 'Point graphics (markers)', text: 'Text graphics' };
  const TEXT_FIELDS = [{ name: 'text', alias: 'Text', type: 'text', length: 400 }, { name: 'font_size', alias: 'Font size (pt)', type: 'decimal', length: 18 },
    { name: 'angle', alias: 'Angle', type: 'decimal', length: 18 }, { name: 'colour', alias: 'Colour', type: 'text', length: 20 }, { name: 'ref_scale', alias: 'Reference scale', type: 'integer', length: 10 }];
  function convertGraphics(pre) {
    if (!FL_URL) { topMsg('Feature layers are not available on this map.'); return; }
    if (!GFX.length) { topMsg('There are no graphics to convert: draw some with the Draw toolbar first.'); return; }
    const sel = selected && selected.set === 'g' ? GFX.find(g => g.id === selected.id) : null;
    const kinds = Object.keys(GFX_KIND).filter(k => GFX.some(g => GFX_KIND[k].includes(g.type)));
    const k0 = pre && kinds.includes(pre) ? pre : sel ? kinds.find(k => GFX_KIND[k].includes(sel.type)) : kinds[0];
    const geoOf = k => k === 'text' || k === 'point' ? 'point' : k;
    const d = flDialog('<i class="fas fa-shapes" style="color:#1d4ed8"></i> Convert Graphics To Features',
      `<div class="spc-fl-g"><label>Convert<select data-cv="kind">${kinds.map(k => `<option value="${k}" ${k === k0 ? 'selected' : ''}>${GFX_KIND_NAME[k]}</option>`).join('')}</select></label>
         <label>Reference Scale<input type="text" data-cv="ref" value="1:${curScale().toLocaleString('en')}"></label></div>
       <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-cv="selonly"> <span data-cv-sel></span></label>
       <div class="spc-fl-note" style="margin:0">Use the same coordinate system as the data frame: <b>${esc(GRID_NAME[gridCode()] || gridCode())}</b> (the system chosen on the card).</div>
       <label>Output feature class<select data-cv="out"></select></label>
       <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-cv="del"> Automatically delete graphics after conversion</label>
       <div class="spc-fl-note" data-cv-note></div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> OK</button>', true);
    const q = k => d.querySelector(`[data-cv="${k}"]`);
    const list = () => GFX.filter(g => GFX_KIND[q('kind').value].includes(g.type) && (!q('selonly').checked || (sel && g.id === sel.id)));
    const sync = () => {
      const k = q('kind').value, ok = sel && GFX_KIND[k].includes(sel.type);
      q('selonly').disabled = !ok; if (!ok) q('selonly').checked = false;
      d.querySelector('[data-cv-sel]').textContent = `Selected graphics only (${ok ? 1 : 0} selected)`;
      const ls = FL.filter(l => l.geometry_type === geoOf(k) && (l.can_manage || l.local));
      const cur = q('out').value;
      q('out').innerHTML = ls.map(l => `<option value="${l.id}" ${String(l.id) === cur ? 'selected' : ''}>${esc(flName(l))}${l.local ? ' (this computer)' : ''}</option>`).join('')
        + `<option value="+new" ${!ls.length || cur === '+new' ? 'selected' : ''}>New layer: Converted_Graphics… (choose where it is saved)</option>`;
      d.querySelector('[data-cv-note]').textContent = `${list().length} graphic(s) will be converted${k === 'text' ? '; each becomes a point with its text, size, angle and colour, labelled with the text' : ''}.`;
    };
    q('kind').onchange = sync; q('selonly').onchange = sync; sync(); if (sel && GFX_KIND[k0].includes(sel.type)) { q('selonly').checked = true; sync(); }
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => {
      const k = q('kind').value, items = list(), ref = parseInt(q('ref').value.replace(/^\s*1\s*:/, '').replace(/[^\d]/g, ''), 10) || curScale(), delAfter = q('del').checked;
      if (!items.length) { d.err('No graphics of that kind to convert.'); return; }
      const go = l => convertInto(l, k, items, ref, delAfter);
      if (q('out').value === '+new') { d.close(); flEditor(null, { type: geoOf(k), name: 'Converted_Graphics', fields: k === 'text' ? TEXT_FIELDS : [{ name: 'name', alias: 'Name', type: 'text', length: 120 }], after: go }); return; }
      const l = FL.find(x => String(x.id) === q('out').value); if (!l) { d.err('Choose the output feature class.'); return; }
      d.close(); go(l);
    };
  }
  async function convertInto(l, k, items, ref, delAfter) {
    const geomOf = g => { const fs = gfxFeatures().filter(f => f.properties.fid === g.id); const f = k === 'line' ? fs.find(x => x.geometry.type === 'LineString') : k === 'polygon' ? fs.find(x => x.geometry.type === 'Polygon') : fs.find(x => x.geometry.type === 'Point'); return f && f.geometry; };
    const has = n => (l.fields || []).some(f => f.name === n);
    const valuesOf = g => {
      const v = {};
      if (k === 'text') { if (has('text')) v.text = g.text; if (has('font_size')) v.font_size = +g.size || 14; if (has('angle')) v.angle = +g.angle || 0; if (has('colour')) v.colour = g.tc || '#111827'; if (has('ref_scale')) v.ref_scale = ref; }
      else if (has('name')) v.name = g.name;
      (l.fields || []).forEach(f => { if (v[f.name] === undefined && f.default !== undefined && f.default !== null && f.default !== '') v[f.name] = f.default; });
      return v;
    };
    let n = 0;
    try {
      for (const g of items) {
        const geometry = geomOf(g); if (!geometry) continue;
        const values = valuesOf(g);
        if (l.local) { const fid = Date.now() + n; l.features.features.push({ type: 'Feature', id: fid, geometry, properties: { ...values, _fid: fid, _layer: l.id, _mine: true, _by: 'this computer', _at: new Date().toLocaleString('en-GB') } }); }
        else { const j = await flFetch(`${FL_URL}/${l.id}/features`, { method: 'POST', json: Object.assign({ values, geometry }, FL_PLAN ? { plan: FL_PLAN } : {}) }); l.features.features.push(j.feature); }
        n++;
      }
    } catch (e) { topMsg(`${n} converted, then: ${e.message}`); }
    if (k === 'text' && map.getLayer(flKey(l) + '-label') && has('text')) { lpLabelField(ENTRY[flKey(l)], 'text'); const v = lpAll()[flKey(l)] || {}; v.labelField = 'text'; lpKeep(flKey(l), v); }
    flRefreshLayer(l);
    if (l.local) { l.unsaved = true; flLocalKeep(); flLocalSave(l, true).catch(() => {}); }
    if (delAfter && n) { const gone = new Set(items.map(g => g.id)); for (let i = GFX.length - 1; i >= 0; i--) if (gone.has(GFX[i].id)) GFX.splice(i, 1); selectShape(null); renderGfx(); renderDrawn(); }
    topMsg(`${n} graphic(s) converted into ${flName(l)}${delAfter ? '; the graphics were deleted' : ''}.`);
  }

  /* ---------- Representations (Kunle, 2026-11-23, Recording 88 + "What are representations"): a feature layer's
   | drawing rules kept with the layer. Each rule has symbol layers (fill; line, with a gap for double lines and an
   | offset; marker; text: a fixed text or a field, between the lines or above / below them). Each feature names its
   | rule in RuleID; its own changes (colour, width, gap, text, size, hidden) are its Override. The access road (double
   | lines with ACCESS ROAD between them) is one rule. While a representation is on, the layer's plain symbols stay
   | underneath, invisible, for picking. ---------- */
  const REP_TEMPLATES = {
    road: { name: 'Access road', layers: [{ type: 'line', color: '#111827', width: 1.6, gap: 10, offset: 0, dash: 'solid' }, { type: 'text', text: 'ACCESS ROAD', color: '#111827', size: 11, pos: 'centre', offset: 0 }] },
    major: { name: 'Major road (name above)', layers: [{ type: 'line', color: '#b91c1c', width: 2, gap: 20, offset: 0, dash: 'solid' }, { type: 'text', field: '', color: '#b91c1c', size: 12, pos: 'above', offset: 3 }] },
    boundary: { name: 'Boundary', layers: [{ type: 'line', color: '#7c3aed', width: 2.5, gap: 0, offset: 0, dash: 'dash' }] },
    parcel: { name: 'Parcel', layers: [{ type: 'fill', color: '#fde68a', opacity: 35 }, { type: 'line', color: '#92400e', width: 1.5, gap: 0, offset: 0, dash: 'solid' }, { type: 'text', field: '', color: '#111827', size: 12, pos: 'centre', offset: 0 }] },
    beacon: { name: 'Beacon', layers: [{ type: 'marker', color: '#0891b2', size: 6 }, { type: 'text', field: '', color: '#155e75', size: 11, pos: 'above', offset: 0 }] },
  };
  const repRuleOf = (l, f) => { const r = l.representation; if (!r) return null; const id = +f.properties.RuleID; return r.rules.find(x => x.id === id) || r.rules.find(x => x.id === r.default) || r.rules[0]; };
  const repOvr = f => { try { const o = f.properties.Override; return o ? (typeof o === 'string' ? JSON.parse(o) : o) : {}; } catch (_) { return {}; } };
  // The map source of a layer with a representation: each feature with its rule and overrides flattened, plus a
  // label line beside the line for text set above / below (its rule's gap / 2 + offset, in metres on the ground).
  function repData(l, feats) {
    const out = [];
    feats.forEach(f => {
      const rule = repRuleOf(l, f); if (!rule) { out.push(f); return; }
      const o = repOvr(f), p = { ...f.properties, _rule: rule.id };
      ['color', 'width', 'gap', 'text', 'size'].forEach(k => { if (o[k] !== undefined && o[k] !== '' && o[k] !== null) p['_o_' + k] = o[k]; });
      if (o.hide) p._o_hide = true;
      out.push({ ...f, properties: p });
      if (f.geometry && f.geometry.type === 'LineString') rule.layers.forEach((sl, i) => {
        if (sl.type !== 'text' || sl.pos === 'centre') return;
        const gap = +(o.gap ?? rule.layers.find(x => x.type === 'line')?.gap ?? 0) || 0, c = readsForward(f.geometry.coordinates) ? f.geometry.coordinates : [...f.geometry.coordinates].reverse();
        const d = (gap / 2 + (+sl.offset || 0) + 0.5) * (sl.pos === 'above' ? 1 : -1);
        out.push({ type: 'Feature', id: f.id, geometry: { type: 'LineString', coordinates: offsetLine(c, d) }, properties: { ...p, _rt: `${rule.id}-${i}` } });
      });
    });
    return out;
  }
  const repIds = l => { const k = flKey(l), r = l.representation; return r ? r.rules.flatMap(rule => rule.layers.map((sl, i) => `${k}-rep-${rule.id}-${i}`)) : []; };
  function repRemove(l) { const k = flKey(l); (map.getStyle()?.layers || []).filter(x => x.id.startsWith(k + '-rep-')).forEach(x => map.removeLayer(x.id)); }
  // Draw the rules; the plain symbols go invisible (kept for picking) or come back when there is no representation.
  function repApply(l) {
    if (!mapReady) return;
    const k = flKey(l), r = l.representation, before = map.getLayer('draft-line') ? 'draft-line' : undefined;
    repRemove(l);
    const base = { [k + '-fill']: ['fill-opacity', 0.18], [k + '-line']: ['line-opacity', 1], [k + '-point']: ['circle-opacity', 1] };
    Object.entries(base).forEach(([id, [p, v]]) => { if (!map.getLayer(id)) return; map.setPaintProperty(id, p, r ? 0 : v); if (id.endsWith('-point')) map.setPaintProperty(id, 'circle-stroke-opacity', r ? 0 : 1); });
    // The plain label gives way (a filter, so turning labels on and off in the Layers panel does not bring it back).
    if (map.getLayer(k + '-label')) map.setFilter(k + '-label', r ? ['has', '__none__'] : null);
    if (!r) return;
    const notHid = ['!=', ['get', '_o_hide'], true], noRt = ['!', ['has', '_rt']];
    const ppm = (base, ovr) => ['interpolate', ['exponential', 2], ['zoom'], ...ROAD_Z.flatMap(z => [z, ['*', ['coalesce', ['get', ovr], base], PX_PER_M(z)]])];
    r.rules.forEach(rule => rule.layers.forEach((sl, i) => {
      const id = `${k}-rep-${rule.id}-${i}`, f = ['all', ['==', ['get', '_rule'], rule.id], notHid];
      const centreText = rule.layers.find(x => x.type === 'text' && x.pos === 'centre');
      if (sl.type === 'fill') map.addLayer({ id, type: 'fill', source: k, filter: ['all', f, noRt, ['==', ['geometry-type'], 'Polygon']], paint: { 'fill-color': ['coalesce', ['get', '_o_color'], sl.color], 'fill-opacity': (+sl.opacity || 0) / 100 } }, before);
      else if (sl.type === 'line') {
        const gapPx = +sl.gap ? ['interpolate', ['exponential', 2], ['zoom'], ...ROAD_Z.flatMap(z => [z, ['max', ['*', ['coalesce', ['get', '_o_gap'], +sl.gap], PX_PER_M(z)], centreText ? (+centreText.size || 11) * 1.3 + 4 : 2]])] : 0;
        map.addLayer({ id, type: 'line', source: k, filter: ['all', f, noRt, ['!=', ['geometry-type'], 'Point']], layout: { 'line-join': 'miter' },
          paint: Object.assign({ 'line-color': ['coalesce', ['get', '_o_color'], sl.color], 'line-width': ['coalesce', ['get', '_o_width'], +sl.width || 1.5] },
            gapPx ? { 'line-gap-width': gapPx } : {}, +sl.offset ? { 'line-offset': ppm(+sl.offset, '_o_offset_none') } : {}, sl.dash === 'dash' ? { 'line-dasharray': [4, 2] } : sl.dash === 'dot' ? { 'line-dasharray': [1, 1.5] } : {}) }, before);
      } else if (sl.type === 'marker') map.addLayer({ id, type: 'circle', source: k, filter: ['all', f, noRt, ['==', ['geometry-type'], 'Point']],
        paint: { 'circle-color': ['coalesce', ['get', '_o_color'], sl.color], 'circle-radius': ['coalesce', ['get', '_o_size'], +sl.size || 6], 'circle-stroke-color': '#fff', 'circle-stroke-width': 1.2 } }, before);
      else if (sl.type === 'text') {
        const txt = ['to-string', ['coalesce', ['get', '_o_text'], sl.field ? ['get', sl.field] : sl.text || '', '']];
        const lineGeom = l.geometry_type === 'line';
        map.addLayer({ id, type: 'symbol', source: k,
          filter: ['all', f, lineGeom && sl.pos !== 'centre' ? ['==', ['get', '_rt'], `${rule.id}-${i}`] : noRt],
          layout: { 'text-field': txt, 'text-font': ['Noto Sans Medium'], 'text-size': ['coalesce', ['get', '_o_size'], +sl.size || 11], 'text-letter-spacing': 0.08,
            'symbol-placement': lineGeom ? 'line' : 'point', 'text-keep-upright': true, 'text-max-angle': 35, 'symbol-spacing': 260,
            'text-offset': !lineGeom && sl.pos === 'above' ? [0, -1.1] : !lineGeom && sl.pos === 'below' ? [0, 1.1] : [0, 0] },
          paint: { 'text-color': ['coalesce', ['get', '_o_color'], sl.color], 'text-halo-color': '#fff', 'text-halo-width': 1.4 } }, before);
      }
    }));
    const e = ENTRY[k]; if (e) { e.ids = [...new Set([...e.ids.filter(x => !x.includes('-rep-')), ...repIds(l)])]; applyVis(e); }
    applyOrder();
  }
  // Save the representation (KLAES: the server adds RuleID / Override; on this computer: here).
  async function repSave(l, rep) {
    if (l.local) {
      l.representation = rep;
      if (rep) {
        const names = (l.fields || []).map(f => f.name.toLowerCase());
        if (!names.includes('ruleid')) l.fields.push({ name: 'RuleID', alias: 'Representation rule', type: 'integer', length: 10 });
        if (!names.includes('override')) l.fields.push({ name: 'Override', alias: 'Representation override', type: 'text', length: 4000 });
        l.features.features.forEach(f => { if (!rep.rules.some(x => x.id === +f.properties.RuleID)) f.properties.RuleID = rep.default; });
      }
      l.unsaved = true; flLocalKeep();
    } else {
      const j = await flFetch(`${FL_URL}/${l.id}/representation`, { method: 'PUT', json: { representation: rep } });
      Object.assign(l, { representation: j.layer.representation, fields: j.layer.fields, features: j.layer.features });
    }
    flRefreshLayer(l); repApply(l); flEntry(l); renderToc();
  }
  async function repAssign(l, rule, opts) {
    if (l.local) {
      let n = 0; l.features.features.forEach(f => { if (opts.ids && !opts.ids.includes(f.properties._fid ?? f.id)) return;
        if (opts.field && String(f.properties[opts.field] ?? '').trim().toLowerCase() !== String(opts.value ?? '').trim().toLowerCase()) return; f.properties.RuleID = rule; n++; });
      l.unsaved = true; flLocalKeep(); flRefreshLayer(l); return n;
    }
    const j = await flFetch(`${FL_URL}/${l.id}/representation/assign`, { method: 'POST', json: Object.assign({ rule }, opts) });
    l.features = j.layer.features; flRefreshLayer(l); return j.changed;
  }
  // The Representation editor: rules on the left, the chosen rule's symbol layers on the right.
  function repEditor(l) {
    const rep = l.representation ? JSON.parse(JSON.stringify(l.representation)) : { name: (l.alias || l.name) + ' representation', rules: [], default: 1 };
    let cur = rep.rules[0] ? rep.rules[0].id : null;
    const textFields = (l.fields || []).filter(f => !['RuleID', 'Override'].includes(f.name) && f.type !== 'image').map(f => f.name);
    const d = flDialog(`<i class="fas fa-paintbrush" style="color:#1d4ed8"></i> Representation · ${esc(flName(l))}`,
      `<div class="spc-fl-g"><label>Representation name<input type="text" data-rp-name maxlength="80" value="${esc(rep.name)}"></label>
         <label>Add a rule from<select data-rp-tpl><option value="">Choose…</option><option value="road">Access road (double lines, ACCESS ROAD between)</option><option value="major">Major road (double lines, name above)</option><option value="boundary">Boundary (dashed line)</option><option value="parcel">Parcel (fill, outline, label)</option><option value="beacon">Beacon (marker, number above)</option><option value="blank">An empty rule</option><option value="symb">The layer's symbology (one rule per category)</option></select></label></div>
       <div style="display:grid;grid-template-columns:220px 1fr;gap:10px">
         <div style="border:1px solid #e2e8f0;border-radius:8px;overflow:auto;max-height:320px" data-rp-rules></div>
         <div style="display:grid;gap:8px;align-content:start" data-rp-rule></div></div>
       <fieldset style="border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px"><legend style="font-weight:600;font-size:13px;padding:0 4px">Give features the chosen rule</legend>
         <div class="spc-fl-g"><label>Which features<select data-rp-which><option value="all">All features</option><option value="sel">The ones selected in the attribute table</option><option value="field">Where a field equals a value</option></select></label>
           <label data-rp-fv hidden>Field<select data-rp-field>${textFields.map(f => `<option>${esc(f)}</option>`).join('')}</select></label><label data-rp-fv hidden>Value<input type="text" data-rp-value></label></div>
         <button type="button" class="spc-lp-btn" data-rp-assign><i class="fas fa-check-double"></i> Give them this rule</button> <span class="spc-fl-note" data-rp-assigned></span></fieldset>
       <div class="spc-fl-note">Saved with the layer${l.local ? ' (on this computer, written with the file)' : ' in KLAES: everyone sees it'}. Each feature's rule is its RuleID field; a feature's own changes (right-click it › Representation overrides…) are its Override field.</div>`,
      `<span><button type="button" class="del" data-rp-off style="color:#b91c1c" ${l.representation ? '' : 'hidden'}><i class="fas fa-ban"></i> Remove representation</button></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Save</button></span>`);
    d.querySelector('.spc-fl-dlg').classList.add('wide');
    const nextId = () => (rep.rules.reduce((m, r) => Math.max(m, r.id), 0) + 1);
    const ruleOf = () => rep.rules.find(r => r.id === cur);
    const drawRules = () => {
      d.querySelector('[data-rp-rules]').innerHTML = rep.rules.length ? rep.rules.map(r => `<div data-rp-r="${r.id}" style="padding:6px 10px;cursor:pointer;display:flex;justify-content:space-between;gap:6px;${r.id === cur ? 'background:#dbeafe' : ''}"><span>${r.id}. ${esc(r.name)}${r.id === rep.default ? ' <small style="color:#1d4ed8">(default)</small>' : ''}</span><span>${rep.rules.length > 1 ? `<i class="fas fa-xmark" data-rp-del="${r.id}" title="Delete this rule" style="color:#b91c1c"></i>` : ''}</span></div>`).join('')
        : '<p class="spc-fl-note" style="padding:8px">No rules yet: add one from a template above.</p>';
      d.querySelectorAll('[data-rp-r]').forEach(x => x.onclick = ev => { if (ev.target.closest('[data-rp-del]')) return; keep(); cur = +x.dataset.rpR; drawRules(); drawRule(); });
      d.querySelectorAll('[data-rp-del]').forEach(x => x.onclick = () => { const id = +x.dataset.rpDel; rep.rules = rep.rules.filter(r => r.id !== id); if (rep.default === id) rep.default = rep.rules[0]?.id; if (cur === id) cur = rep.rules[0]?.id ?? null; drawRules(); drawRule(); });
    };
    const field = (t, k, v, extra = '') => {
      if (k === 'color') return `<label>Colour<input type="color" data-sk="color" value="${esc(v || '#111827')}" style="height:34px;padding:2px"></label>`;
      if (k === 'dash') return `<label>Line<select data-sk="dash">${['solid', 'dash', 'dot'].map(x => `<option ${v === x ? 'selected' : ''}>${x}</option>`).join('')}</select></label>`;
      if (k === 'pos') return `<label>Text placed<select data-sk="pos">${[['centre', l.geometry_type === 'line' ? 'Between the lines' : 'Centred'], ['above', 'Above'], ['below', 'Below']].map(([x, n]) => `<option value="${x}" ${v === x ? 'selected' : ''}>${n}</option>`).join('')}</select></label>`;
      if (k === 'field') return `<label>Text from field<select data-sk="field"><option value="">(the fixed text)</option>${textFields.map(x => `<option ${v === x ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select></label>`;
      if (k === 'text') return `<label>Fixed text<input type="text" data-sk="text" maxlength="120" value="${esc(v || '')}"></label>`;
      const lab = { width: 'Width (px)', gap: 'Gap between double lines (m on the ground; 0 = one line)', offset: t === 'text' ? 'Offset from the lines (m)' : 'Offset (m on the ground)', opacity: 'Fill shown (%)', size: t === 'text' ? 'Text size (pt)' : 'Size' }[k] || k;
      return `<label>${lab}<input type="number" data-sk="${k}" step="0.5" value="${esc(v ?? 0)}" ${extra}></label>`;
    };
    const KEYS = { fill: ['color', 'opacity'], line: ['color', 'width', 'gap', 'offset', 'dash'], marker: ['color', 'size'], text: ['field', 'text', 'pos', 'offset', 'size', 'color'] };
    const drawRule = () => {
      const r = ruleOf(), box = d.querySelector('[data-rp-rule]');
      if (!r) { box.innerHTML = ''; return; }
      box.innerHTML = `<div class="spc-fl-g"><label>Rule name<input type="text" data-rn maxlength="80" value="${esc(r.name)}"></label><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-rdef ${rep.default === r.id ? 'checked' : ''}> Default rule (new features)</label></div>
        ${r.layers.map((sl, i) => `<fieldset data-sl="${i}" style="border:1px solid #e2e8f0;border-radius:8px;padding:6px 10px"><legend style="font-size:12.5px;font-weight:600;padding:0 4px">${i + 1}. ${({ fill: 'Fill', line: 'Line', marker: 'Marker', text: 'Text' })[sl.type]} symbol layer <i class="fas fa-xmark" data-sldel="${i}" title="Remove" style="color:#b91c1c;cursor:pointer;margin-left:6px"></i></legend>
          <div class="spc-fl-g">${KEYS[sl.type].map(k => field(sl.type, k, sl[k])).join('')}</div></fieldset>`).join('')}
        <div style="display:flex;gap:6px;flex-wrap:wrap">${['fill', 'line', 'marker', 'text'].map(t => `<button type="button" class="spc-lp-btn" data-sladd="${t}"><i class="fas fa-plus"></i> ${t}</button>`).join('')}</div>`;
      box.querySelectorAll('[data-sldel]').forEach(x => x.onclick = () => { keep(); r.layers.splice(+x.dataset.sldel, 1); drawRule(); });
      box.querySelectorAll('[data-sladd]').forEach(x => x.onclick = () => { keep(); const t = x.dataset.sladd; r.layers.push(t === 'fill' ? { type: t, color: '#fde68a', opacity: 35 } : t === 'line' ? { type: t, color: '#111827', width: 1.5, gap: 0, offset: 0, dash: 'solid' } : t === 'marker' ? { type: t, color: '#111827', size: 6 } : { type: t, text: '', field: textFields[0] || '', pos: 'centre', offset: 0, size: 11, color: '#111827' }); drawRule(); });
    };
    // The editor's values into the rule (before switching rule or saving).
    const keep = () => {
      const r = ruleOf(), box = d.querySelector('[data-rp-rule]'); if (!r || !box.querySelector('[data-rn]')) return;
      r.name = box.querySelector('[data-rn]').value.trim() || r.name;
      if (box.querySelector('[data-rdef]').checked) rep.default = r.id;
      box.querySelectorAll('[data-sl]').forEach(fs => { const sl = r.layers[+fs.dataset.sl]; fs.querySelectorAll('[data-sk]').forEach(i => { sl[i.dataset.sk] = i.type === 'number' ? +i.value : i.value; }); });
    };
    d.querySelector('[data-rp-tpl]').onchange = ev => {
      const v = ev.target.value; ev.target.value = ''; if (!v) return; keep();
      if (v === 'symb') {
        const sym = (lpAll()[flKey(l)] || {}).sym, colour = l.color || '#7c3aed', shape = l.geometry_type === 'polygon' ? c => [{ type: 'fill', color: c, opacity: 35 }, { type: 'line', color: '#111827', width: 1.5, gap: 0, offset: 0, dash: 'solid' }] : l.geometry_type === 'line' ? c => [{ type: 'line', color: c, width: 2.5, gap: 0, offset: 0, dash: 'solid' }] : c => [{ type: 'marker', color: c, size: 6 }];
        if (sym && sym.mode === 'cat' && sym.items?.length) { sym.items.forEach(([val, c]) => { const id = nextId(); rep.rules.push({ id, name: String(val) || '<blank>', layers: shape(c), _from: { field: sym.field, value: val } }); cur = id; }); topMsg('One rule per category: use "Where a field equals a value" to give each its features, or Save (they are given automatically).'); }
        else { const id = nextId(); rep.rules.push({ id, name: 'Single symbol', layers: shape(sym?.fill || sym?.line || sym?.pt || colour) }); cur = id; }
      } else { const id = nextId(), t = v === 'blank' ? { name: 'Rule ' + id, layers: [] } : JSON.parse(JSON.stringify(REP_TEMPLATES[v]));
        t.layers.forEach(sl => { if (sl.type === 'text' && sl.field === '') sl.field = textFields[0] || ''; }); rep.rules.push({ id, ...t }); cur = id; }
      if (!rep.rules.some(r => r.id === rep.default)) rep.default = rep.rules[0].id;
      drawRules(); drawRule();
    };
    const which = d.querySelector('[data-rp-which]');
    which.onchange = () => d.querySelectorAll('[data-rp-fv]').forEach(x => { x.hidden = which.value !== 'field'; });
    d.querySelector('[data-rp-assign]').onclick = async () => {
      if (!l.representation) { d.err('Save the representation first, then give features its rules.'); return; }
      const r = ruleOf(); if (!r) return; d.err('');
      const opts = which.value === 'sel' ? { ids: ATTR && ATTR.e.fl === l ? [...ATTR.sel].map(i => ATTR.fs[i]).map(f => f.properties._fid ?? f.id) : [] } : which.value === 'field' ? { field: d.querySelector('[data-rp-field]').value, value: d.querySelector('[data-rp-value]').value } : {};
      if (opts.ids && !opts.ids.length) { d.err('Select the features in the attribute table first.'); return; }
      try { const n = await repAssign(l, r.id, opts); d.querySelector('[data-rp-assigned]').textContent = `${n} feature(s) now use "${r.name}".`; } catch (e) { d.err(e.message); }
    };
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-rp-off]').onclick = async () => { try { await repSave(l, null); d.close(); topMsg(`${flName(l)}: representation removed (RuleID and Override stay as fields).`); } catch (e) { d.err(e.message); } };
    d.querySelector('[data-save]').onclick = async ev => {
      keep(); rep.name = d.querySelector('[data-rp-name]').value.trim() || rep.name;
      const good = rep.rules.filter(r => r.layers.length);
      if (!good.length) { d.err('Add at least one rule with a symbol layer.'); return; }
      const from = good.filter(r => r._from); good.forEach(r => delete r._from);
      ev.currentTarget.disabled = true;
      try {
        await repSave(l, { name: rep.name, rules: good, default: good.some(r => r.id === rep.default) ? rep.default : good[0].id });
        for (const r of from) await repAssign(l, r.id, { field: (lpAll()[flKey(l)] || {}).sym.field, value: String(r.name === '<blank>' ? '' : r.name) });
        d.close(); topMsg(`${flName(l)}: representation saved (${good.length} rule(s)).`);
      } catch (e) { d.err(e.message); ev.currentTarget.disabled = false; }
    };
    drawRules(); drawRule();
  }
  // One feature's own changes (Override) and its rule.
  function repOverride(l, f) {
    const r = l.representation, o = repOvr(f), rule = repRuleOf(l, f);
    const d = flDialog(`<i class="fas fa-paintbrush" style="color:#1d4ed8"></i> Representation overrides · OID ${esc(f.properties._fid ?? f.id)}`,
      `<div class="spc-fl-g"><label>Rule<select data-o="rule">${r.rules.map(x => `<option value="${x.id}" ${rule && rule.id === x.id ? 'selected' : ''}>${x.id}. ${esc(x.name)}</option>`).join('')}</select></label>
        <label>Colour<input type="color" data-o="color" value="${esc(o.color || (rule?.layers[0]?.color) || '#111827')}" style="height:34px;padding:2px"></label>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-o="usecolor" ${o.color ? 'checked' : ''}> Use this colour</label>
        <label>Width (px)<input type="number" data-o="width" step="0.5" min="0.25" max="20" value="${esc(o.width ?? '')}" placeholder="as the rule"></label>
        <label>Gap (m)<input type="number" data-o="gap" step="0.5" min="0" max="200" value="${esc(o.gap ?? '')}" placeholder="as the rule"></label>
        <label>Text<input type="text" data-o="text" maxlength="120" value="${esc(o.text ?? '')}" placeholder="as the rule"></label>
        <label>Text / marker size<input type="number" data-o="size" step="1" min="1" max="40" value="${esc(o.size ?? '')}" placeholder="as the rule"></label>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-o="hide" ${o.hide ? 'checked' : ''}> Hide this feature's representation</label></div>
       <div class="spc-fl-note">Blank = as the rule. Kept in the feature's Override field.</div>`,
      '<span><button type="button" data-o-clear>Remove overrides</button></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Save</button></span>', true);
    const q = k => d.querySelector(`[data-o="${k}"]`);
    const put = async (ovr, ruleId) => {
      const values = Object.fromEntries((l.fields || []).filter(x => x.type !== 'image').map(x => [x.name, f.properties[x.name] ?? null]));
      values.RuleID = ruleId; values.Override = Object.keys(ovr).length ? JSON.stringify(ovr) : null;
      if (l.local) { Object.assign(f.properties, values); l.unsaved = true; flLocalKeep(); }
      else { const j = await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${f.properties._fid}`, { method: 'POST', json: { values } }); const arr = l.features.features, i = arr.findIndex(x => x.id === j.feature.id); if (i >= 0) arr[i] = j.feature; }
      flRefreshLayer(l);
    };
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-o-clear]').onclick = async () => { try { await put({}, +q('rule').value); d.close(); } catch (e) { d.err(e.message); } };
    d.querySelector('[data-save]').onclick = async () => {
      const ovr = {}; if (q('usecolor').checked) ovr.color = q('color').value;
      ['width', 'gap', 'size'].forEach(k => { if (q(k).value !== '') ovr[k] = +q(k).value; }); if (q('text').value.trim()) ovr.text = q('text').value.trim(); if (q('hide').checked) ovr.hide = true;
      try { await put(ovr, +q('rule').value); d.close(); topMsg('Representation override saved.'); } catch (e) { d.err(e.message); }
    };
  }

  /* Attribute table: docked under the map, as in ArcMap. Click a row to go to it.
   | Kunle, 2026-11-23: the column headings show even when a layer has no records yet (a feature layer's are ArcMap's:
   | OID, Shape, its fields, Shape_Length, Shape_Area); a feature layer's record can be picked in the table and deleted,
   | or opened with a double-click; the Kano GIS reference layers list every row (41,180 parcels, 87,064 beacons) from
   | the server, a page at a time as the table scrolls, not only the part of the map loaded. */
  let ATTR = null;
  const attrEl = document.createElement('div');
  attrEl.className = 'spc-attr'; attrEl.hidden = true;
  function closeAttr() { attrEl.hidden = true; ATTR = null; $('mapbody').classList.remove('withattr'); if (map) { map.getSource('attr-hl')?.setData(empty); setTimeout(() => map.resize(), 0); } }
  const attrCell = v => v === null || v === undefined ? '' : esc(typeof v === 'object' ? JSON.stringify(v) : String(v).replace(/T00:00:00$/, ''));
  // A row's shape: outlined in cyan and zoomed to.
  function attrGoTo(geometry, onlyMake) {
    if ((!geometry && !onlyMake) || !mapReady) return;
    if (!map.getSource('attr-hl')) {
      map.addSource('attr-hl', { type: 'geojson', data: empty });
      map.addLayer({ id: 'attr-hl-line', type: 'line', source: 'attr-hl', filter: ['!=', ['geometry-type'], 'Point'], paint: { 'line-color': '#00e5ff', 'line-width': 4 } });
      map.addLayer({ id: 'attr-hl-pt', type: 'circle', source: 'attr-hl', filter: ['==', ['geometry-type'], 'Point'], paint: { 'circle-radius': 11, 'circle-color': 'rgba(0,0,0,0)', 'circle-stroke-color': '#00e5ff', 'circle-stroke-width': 3 } });
      OUR.push('attr-hl-line', 'attr-hl-pt');
    }
    if (onlyMake) return;
    map.getSource('attr-hl').setData({ type: 'FeatureCollection', features: [{ type: 'Feature', geometry, properties: {} }] });
    if (geometry.type === 'Point') map.flyTo({ center: geometry.coordinates, zoom: Math.max(map.getZoom(), 18), duration: 500 }); else zoomFeats([{ geometry }]);
  }
  // A shape's length (a line; a polygon's perimeter) and area, in metres in the system chosen on the card.
  function flMeasure(g) {
    if (!g || g.type === 'Point' || g.type === 'MultiPoint') return { len: null, area: null };
    const code = gridCode(), xy = r => r.map(c => toXY(code, c[0], c[1]));
    const lenOf = ring => ring.slice(1).reduce((t, q, i) => t + Math.hypot(q[0] - ring[i][0], q[1] - ring[i][1]), 0);
    const areaOf = ring => Math.abs(ring.reduce((t, q, i) => t + (i ? ring[i - 1][0] * q[1] - q[0] * ring[i - 1][1] : 0), 0)) / 2;
    // Multi-part shapes (the GIS parcels are MultiPolygons, 2026-11-24): the parts' outer rings added up.
    if (g.type === 'MultiPolygon') { const rs = g.coordinates.map(p => xy(p[0])); return { len: rs.reduce((t, r) => t + lenOf(r), 0), area: rs.reduce((t, r) => t + areaOf(r), 0) }; }
    if (g.type === 'MultiLineString') return { len: g.coordinates.reduce((t, l) => t + lenOf(xy(l)), 0), area: null };
    const ring = xy(g.type === 'Polygon' ? g.coordinates[0] : g.coordinates);
    return { len: lenOf(ring), area: g.type === 'Polygon' ? areaOf(ring) : null };
  }
  function attrShow(head, body) {
    attrEl.innerHTML = `<div class="ah">${head}<input type="search" class="af" placeholder="Filter…" aria-label="Filter the rows"><button type="button" class="x" aria-label="Close the attribute table"><i class="fas fa-xmark"></i></button></div><div class="ab">${body}</div>`;
    attrEl.hidden = false;
    $('mapbody').appendChild(attrEl); $('mapbody').classList.add('withattr');
    setTimeout(() => map && map.resize(), 0);
    attrEl.querySelector('.x').onclick = closeAttr;
  }
  /* The attribute table, as ArcMap's (Kunle, 2026-11-23, Recording 88; samples 08, 09): rows picked by click (Ctrl adds
   | one, Shift a run), right-click a row for its menu (Flash, Zoom To, Pan To, Identify, Select / Unselect and the
   | selection's Zoom To / Clear / Copy / Delete), the Table Options menu (Find and Replace, Select By Attributes,
   | Clear / Switch Selection, Select All, Add Field, Turn All Fields On, Show Field Aliases, Export, Print, Reload),
   | and right-click a heading to sort or turn the field off. */
  function openAttr(e) {
    if (e.gis && GIS_TABLE_URL) return openGisTable(e);
    const l = e.fl, MAX = 2000;
    let fs, cols;
    if (l) {
      fs = l.features.features;
      const fields = l.fields || [], gt = l.geometry_type, shape = { point: 'Point', line: 'Polyline', polygon: 'Polygon' }[gt];
      cols = [{ k: '_oid', h: 'OID *', a: 'Object ID', v: f => f.properties._fid ?? f.id }, { k: '_shape', h: 'Shape *', a: 'Geometry', v: () => shape },
        ...fields.map(d => ({ k: d.name, h: d.name, a: d.alias && d.alias !== d.name ? d.alias : '', v: f => f.properties[d.name], field: d })),
        ...(gt !== 'point' ? [{ k: '_len', h: 'Shape_Length', a: 'Metres', v: f => { const m = flMeasure(f.geometry); return m.len === null ? '' : m.len.toFixed(6); } }] : []),
        ...(gt === 'polygon' ? [{ k: '_area', h: 'Shape_Area', a: 'Square metres', v: f => { const m = flMeasure(f.geometry); return m.area === null ? '' : m.area.toFixed(6); } }] : [])];
    } else {
      fs = e.feats();
      cols = (e.cols || [...new Set(fs.slice(0, 500).flatMap(f => Object.keys(f.properties || {})))].filter(k => !k.startsWith('_')).slice(0, 30))
        .map(c => ({ k: c, h: c, a: '', v: f => f.properties?.[c] }));
    }
    const prev = ATTR && ATTR.e === e ? ATTR : null;
    if (e.attrOrder) { const pos = k => { const i = e.attrOrder.indexOf(k); return i < 0 ? 999 : i; }; cols.sort((a, b) => pos(a.k) - pos(b.k)); }
    ATTR = { e, fs, cols, sel: new Set(), off: prev ? prev.off : new Set(e.attrOff || []), alias: prev ? prev.alias : !!e.attrAlias, sort: prev ? prev.sort : null, anchor: null };
    const A = ATTR, shown = () => A.cols.filter(c => !A.off.has(c.k));
    const order = () => { const idx = fs.map((f, i) => i).slice(0, MAX); if (A.sort) { const c = A.cols.find(x => x.k === A.sort.k);
      if (c) idx.sort((a, b) => { const x = c.v(fs[a]), y = c.v(fs[b]), nx = parseFloat(x), ny = parseFloat(y);
        const r = Number.isFinite(nx) && Number.isFinite(ny) ? nx - ny : String(x ?? '').localeCompare(String(y ?? ''), 'en', { numeric: true }); return A.sort.dir * r; }); } return idx; };
    const canDel = f => l && (l.local || f?.properties?._mine) && EDITING.has(flKey(l));
    const tools = `<span class="at-tools"><button type="button" data-at-opt title="Table Options"><i class="fas fa-table-list"></i> Table Options <i class="fas fa-caret-down"></i></button>`
      + (l ? `<button type="button" data-at-edit disabled title="Open the selected record's attributes (or double-click a row)"><i class="fas fa-pen-to-square"></i> Attributes</button><button type="button" data-at-del disabled title="Delete the selected records"><i class="fas fa-trash-can"></i> Delete</button>` : '') + '</span>';
    attrShow(`<b><i class="fas fa-table"></i> ${esc(e.name)}</b><span class="spc-note" data-at-count></span>${tools}`, '<table><thead></thead><tbody></tbody></table>');
    const thead = attrEl.querySelector('thead'), tbody = attrEl.querySelector('tbody'), count = attrEl.querySelector('[data-at-count]');
    const draw = () => {
      const cs = shown();
      thead.innerHTML = `<tr><th>S/N</th>${cs.map(c => `<th data-col="${esc(c.k)}" title="${esc(c.a || c.h)} · right-click: sort, turn off">${esc(A.alias && c.a ? c.a : c.h)}${A.sort && A.sort.k === c.k ? (A.sort.dir > 0 ? ' ▲' : ' ▼') : ''}</th>`).join('')}</tr>`;
      const idx = order();
      tbody.innerHTML = idx.length ? idx.map((i, n) => `<tr data-r="${i}" class="${A.sel.has(i) ? 'sel' : ''}"><td>${n + 1}</td>${cs.map(c => `<td>${attrCell(c.v(fs[i]))}</td>`).join('')}</tr>`).join('')
        : `<tr class="none"><td colspan="${cs.length + 1}">No records yet${l ? ': draw a shape into this layer and it is listed here.' : '.'}</td></tr>`;
      syncSel();
    };
    // The selection: highlighted in the table and on the map; the buttons follow it.
    const syncSel = () => {
      tbody.querySelectorAll('tr[data-r]').forEach(tr => tr.classList.toggle('sel', A.sel.has(+tr.dataset.r)));
      count.textContent = `${fs.length.toLocaleString()} record${fs.length === 1 ? '' : 's'}${fs.length > MAX ? ` · first ${MAX.toLocaleString()} shown` : ''} · ${A.sel.size} selected`;
      if (mapReady) { attrHl([...A.sel].map(i => fs[i]).filter(Boolean)); }
      if (l) {
        const one = A.sel.size === 1 ? fs[[...A.sel][0]] : null, del = attrEl.querySelector('[data-at-del]'), any = [...A.sel].map(i => fs[i]);
        attrEl.querySelector('[data-at-edit]').disabled = !one;
        del.disabled = !any.length || !any.every(canDel);
        del.title = !any.length ? 'Select records first' : !EDITING.has(flKey(l)) ? 'Start editing this layer first (Editor on the toolbar)' : !any.every(canDel) ? 'Only the person who drew a shape can delete it' : `Delete the ${any.length} selected record(s): their properties show first`;
      }
    };
    const pickRow = (i, ev) => {
      if (ev && ev.shiftKey && A.anchor !== null) { const idx = order(), a = idx.indexOf(A.anchor), b = idx.indexOf(i); idx.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(x => A.sel.add(x)); }
      else if (ev && (ev.ctrlKey || ev.metaKey)) { if (A.sel.has(i)) A.sel.delete(i); else A.sel.add(i); A.anchor = i; }
      else { A.sel = new Set([i]); A.anchor = i; }
      syncSel();
    };
    const selFeats = () => order().filter(i => A.sel.has(i)).map(i => fs[i]);
    tbody.onclick = ev => { const tr = ev.target.closest('tr[data-r]'); if (!tr) return; pickRow(+tr.dataset.r, ev); };
    tbody.ondblclick = ev => { const tr = ev.target.closest('tr[data-r]'); if (!tr) return; const f = fs[+tr.dataset.r]; if (l) flAttrForm(l, f, null); else attrIdentify(e, f); };
    // Right-click a row: its menu (ArcMap sample 08).
    tbody.oncontextmenu = ev => {
      const tr = ev.target.closest('tr[data-r]'); if (!tr) return; ev.preventDefault();
      const i = +tr.dataset.r, f = fs[i]; if (!A.sel.has(i)) pickRow(i);
      const many = selFeats();
      showMenu([
        { head: 'Record ' + (tr.firstElementChild.textContent) },
        { label: 'Flash', icon: 'fa-bolt', run: () => attrFlash([f]) },
        { label: 'Zoom To', icon: 'fa-magnifying-glass-plus', run: () => attrGoTo(f.geometry) },
        { label: 'Pan To', icon: 'fa-hand', run: () => attrPan([f]) },
        { label: 'Identify…', icon: 'fa-circle-info', run: () => attrIdentify(e, f) },
        { label: A.sel.has(i) && A.sel.size > 1 ? 'Unselect' : 'Select/Unselect', icon: 'fa-square-check', run: () => { if (A.sel.has(i)) A.sel.delete(i); else A.sel.add(i); syncSel(); } },
        ...(l ? [{ label: 'Attributes…', icon: 'fa-pen-to-square', run: () => flAttrForm(l, f, null) }] : []),
        '-',
        { label: 'Zoom To Selected', icon: 'fa-magnifying-glass-location', disabled: !many.length, run: () => zoomFeats(many) },
        { label: 'Clear Selected', icon: 'fa-eraser', disabled: !many.length, run: () => { A.sel.clear(); syncSel(); } },
        { label: 'Copy Selected', icon: 'fa-copy', disabled: !many.length, run: () => attrCopy(many) },
        ...(l ? [{ label: 'Delete Selected', icon: 'fa-trash-can', danger: true, disabled: !many.length || !many.every(canDel),
          hint: !EDITING.has(flKey(l)) ? 'start editing first' : '', run: () => flDeleteMany(l, many) }] : []),
      ], null, ev);
    };
    // Right-click a heading: sort it or turn it off.
    thead.oncontextmenu = ev => {
      const th = ev.target.closest('th[data-col]'); if (!th) return; ev.preventDefault();
      const k = th.dataset.col, c = A.cols.find(x => x.k === k);
      showMenu([{ head: c.a || c.h },
        { label: 'Sort Ascending', icon: 'fa-arrow-up-a-z', run: () => { A.sort = { k, dir: 1 }; draw(); } },
        { label: 'Sort Descending', icon: 'fa-arrow-down-z-a', run: () => { A.sort = { k, dir: -1 }; draw(); } },
        { label: 'Turn Field Off', icon: 'fa-eye-slash', disabled: shown().length <= 1, run: () => { A.off.add(k); draw(); } },
        ...(c.field && l && l.can_manage ? [{ label: 'Properties…', icon: 'fa-sliders', run: () => flEditor(l, { tab: 'fields' }) }] : [])], null, ev);
    };
    thead.onclick = ev => { const th = ev.target.closest('th[data-col]'); if (!th) return; const k = th.dataset.col; A.sort = A.sort && A.sort.k === k ? { k, dir: -A.sort.dir } : { k, dir: 1 }; draw(); };
    attrEl.querySelector('.af').oninput = ev => { const q = ev.target.value.trim().toLowerCase(); let n = 0; tbody.querySelectorAll('tr[data-r]').forEach(tr => { const show = !q || tr.textContent.toLowerCase().includes(q); tr.hidden = !show; if (show) tr.firstElementChild.textContent = ++n; }); };
    // Table Options (ArcMap sample 09).
    attrEl.querySelector('[data-at-opt]').onclick = ev => {
      ev.stopPropagation();   // else the page's click closes the menu at once
      const many = selFeats();
      showMenu([
        { head: 'Table Options' },
        { label: 'Find and Replace…', icon: 'fa-magnifying-glass', run: () => attrFind(e, A, draw, syncSel) },
        { label: 'Select By Attributes…', icon: 'fa-filter', run: () => attrSelectBy(A, syncSel) },
        { label: 'Clear Selection', icon: 'fa-eraser', disabled: !A.sel.size, run: () => { A.sel.clear(); syncSel(); } },
        { label: 'Switch Selection', icon: 'fa-right-left', run: () => { A.sel = new Set(order().filter(i => !A.sel.has(i))); syncSel(); } },
        { label: 'Select All', icon: 'fa-square-check', run: () => { A.sel = new Set(order()); syncSel(); } },
        '-',
        ...(l ? [{ label: 'Add Field…', icon: 'fa-plus', disabled: !l.can_manage, hint: l.can_manage ? '' : 'made by someone else', run: () => flEditor(l, { tab: 'fields' }) }] : []),
        { label: 'Turn All Fields On', icon: 'fa-eye', disabled: !A.off.size, run: () => { A.off.clear(); draw(); } },
        { label: 'Show Field Aliases', icon: 'fa-tag', checked: A.alias, run: () => { A.alias = !A.alias; draw(); } },
        '-',
        { label: 'Export…', icon: 'fa-file-csv', hint: many.length ? `the ${many.length} selected (CSV)` : 'all records (CSV)', run: () => attrExport(e, A, many.length ? many : order().map(i => fs[i])) },
        { label: 'Print…', icon: 'fa-print', run: () => attrPrint(e, A, many.length ? many : order().map(i => fs[i])) },
        { label: 'Reload Cache', icon: 'fa-rotate', run: () => openAttr(e) },
      ], ev.currentTarget);
    };
    if (l) {
      attrEl.querySelector('[data-at-edit]').onclick = () => { const f = selFeats()[0]; if (f) flAttrForm(l, f, null); };
      attrEl.querySelector('[data-at-del]').onclick = () => { const many = selFeats(); if (many.length === 1) flDeleteFeature(l, many[0].properties._fid ?? many[0].id); else if (many.length) flDeleteMany(l, many); };
    }
    draw();
  }
  // The selected rows' shapes outlined on the map.
  function attrHl(feats) {
    if (!mapReady) return;
    if (!map.getSource('attr-hl')) attrGoTo(null, true);
    map.getSource('attr-hl')?.setData({ type: 'FeatureCollection', features: feats.filter(f => f && f.geometry).map(f => ({ type: 'Feature', geometry: f.geometry, properties: {} })) });
  }
  // Flash: the shapes blink three times.
  function attrFlash(feats) {
    if (!mapReady) return;
    if (!map.getSource('attr-flash')) {
      map.addSource('attr-flash', { type: 'geojson', data: empty });
      map.addLayer({ id: 'attr-flash-fill', type: 'fill', source: 'attr-flash', filter: ['==', ['geometry-type'], 'Polygon'], paint: { 'fill-color': '#facc15', 'fill-opacity': 0.6 } });
      map.addLayer({ id: 'attr-flash-line', type: 'line', source: 'attr-flash', filter: ['!=', ['geometry-type'], 'Point'], paint: { 'line-color': '#facc15', 'line-width': 6 } });
      map.addLayer({ id: 'attr-flash-pt', type: 'circle', source: 'attr-flash', filter: ['==', ['geometry-type'], 'Point'], paint: { 'circle-radius': 14, 'circle-color': '#facc15' } });
      OUR.push('attr-flash-fill', 'attr-flash-line', 'attr-flash-pt');
    }
    const fc = { type: 'FeatureCollection', features: feats.map(f => ({ type: 'Feature', geometry: f.geometry, properties: {} })) };
    let n = 0; const tick = () => { map.getSource('attr-flash').setData(n % 2 ? empty : fc); if (++n < 6) setTimeout(tick, 220); else map.getSource('attr-flash').setData(empty); }; tick();
  }
  function attrPan(feats) { const bb = new maplibregl.LngLatBounds(); feats.forEach(f => lyrParts(f.geometry, c => bb.extend(c), () => {})); if (!bb.isEmpty()) map.easeTo({ center: bb.getCenter(), duration: 500 }); }
  // Identify: every value of one record, read only.
  function attrIdentify(e, f) {
    const l = e.fl, m = flMeasure(f.geometry), p = f.properties || {};
    const rows = l ? [['OID', p._fid ?? f.id], ...(l.fields || []).map(d => [d.alias || d.name, p[d.name]])] : Object.entries(p).filter(([k]) => !k.startsWith('_'));
    if (m.len !== null) rows.push(['Shape_Length', fmt(m.len, 2) + ' m']); if (m.area !== null) rows.push(['Shape_Area', fmt(m.area, 2) + ' m²']);
    if (l && p._by) rows.push(['Drawn by', `${p._by}${p._at ? ' · ' + p._at : ''}`]);
    const d = flDialog(`<i class="fas fa-circle-info" style="color:#1d4ed8"></i> Identify · ${esc(e.name)}`,
      `<table class="spc-fl-t"><tbody>${rows.map(([k, v]) => `<tr><td><b>${esc(k)}</b></td><td>${attrCell(v)}</td></tr>`).join('')}</tbody></table>`,
      '<button type="button" data-flash><i class="fas fa-bolt"></i> Flash</button><button type="button" class="ok" data-cancel>Close</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close; d.querySelector('[data-flash]').onclick = () => attrFlash([f]);
  }
  const attrRowText = (A, feats) => { const cs = A.cols.filter(c => !A.off.has(c.k)); return [cs.map(c => A.alias && c.a ? c.a : c.h), ...feats.map(f => cs.map(c => c.v(f) ?? ''))]; };
  function attrCopy(feats) {
    const t = attrRowText(ATTR, feats).map(r => r.map(v => String(v).replace(/[\t\n]/g, ' ')).join('\t')).join('\n');
    (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(() => topMsg(`${feats.length} record(s) copied: paste into Excel.`), () => topMsg('The browser did not allow copying here.'));
  }
  function attrExport(e, A, feats) {
    const csv = attrRowText(A, feats).map(r => r.map(v => { const s = String(v); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; }).join(',')).join('\r\n');
    save(new Blob(['﻿' + csv], { type: 'text/csv' }), e.name.replace(/[^\w.-]+/g, '_') + '.csv');
  }
  function attrPrint(e, A, feats) {
    const rows = attrRowText(A, feats), w = window.open('', '_blank');
    if (!w) { topMsg('The browser blocked the print window: allow pop-ups for KLAES.'); return; }
    w.document.write(`<!doctype html><title>${esc(e.name)}</title><style>body{font:12px Arial,sans-serif;margin:16px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:3px 6px;text-align:left}th{background:#eee}</style>
      <h3>${esc(e.name)} · ${feats.length} record(s)</h3><table><thead><tr><th>S/N</th>${rows[0].map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.slice(1).map((r, i) => `<tr><td>${i + 1}</td>${r.map(v => `<td>${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody></table>`);
    w.document.close(); w.focus(); setTimeout(() => w.print(), 300);
  }
  // Select By Attributes: a field, a test and a value; a new selection, or added to / taken from / within the current one.
  function attrSelectBy(A, syncSel) {
    const cs = A.cols.filter(c => !c.k.startsWith('_') || c.k === '_oid');
    const d = flDialog('<i class="fas fa-filter" style="color:#1d4ed8"></i> Select By Attributes',
      `<div class="spc-fl-g"><label>Method<select data-m><option value="new">Create a new selection</option><option value="add">Add to the current selection</option><option value="rem">Remove from the current selection</option><option value="in">Select from the current selection</option></select></label>
        <label>Field<select data-f>${cs.map(c => `<option value="${esc(c.k)}">${esc(c.a ? `${c.h} (${c.a})` : c.h)}</option>`).join('')}</select></label>
        <label>Test<select data-o><option value="=">is equal to (=)</option><option value="<>">is not equal to (&lt;&gt;)</option><option value=">">greater than (&gt;)</option><option value=">=">greater than or equal (&gt;=)</option><option value="<">less than (&lt;)</option><option value="<=">less than or equal (&lt;=)</option><option value="like">contains</option><option value="starts">starts with</option><option value="null">is empty</option><option value="notnull">is not empty</option></select></label>
        <label>Value<input type="text" data-v list="spc-sba-vals"><datalist id="spc-sba-vals"></datalist></label></div>
       <div class="spc-fl-note">Not case-sensitive. Numbers compare as numbers.</div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Apply</button>', true);
    const fillVals = () => { const c = A.cols.find(x => x.k === d.querySelector('[data-f]').value); d.querySelector('#spc-sba-vals').innerHTML = [...new Set(A.fs.slice(0, 2000).map(f => c.v(f)).filter(v => v !== null && v !== undefined && v !== ''))].slice(0, 200).map(v => `<option value="${esc(v)}">`).join(''); };
    d.querySelector('[data-f]').onchange = fillVals; fillVals();
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => {
      const c = A.cols.find(x => x.k === d.querySelector('[data-f]').value), op = d.querySelector('[data-o]').value, raw = d.querySelector('[data-v]').value.trim(), m = d.querySelector('[data-m]').value;
      const test = v => { const s = v === null || v === undefined ? '' : String(v), a = parseFloat(s), b = parseFloat(raw), num = Number.isFinite(a) && Number.isFinite(b) && /^-?[\d.]+$/.test(raw);
        const cmp = num ? a - b : s.toLowerCase().localeCompare(raw.toLowerCase(), 'en', { numeric: true });
        return op === '=' ? cmp === 0 : op === '<>' ? cmp !== 0 : op === '>' ? cmp > 0 : op === '>=' ? cmp >= 0 : op === '<' ? cmp < 0 : op === '<=' ? cmp <= 0
          : op === 'like' ? s.toLowerCase().includes(raw.toLowerCase()) : op === 'starts' ? s.toLowerCase().startsWith(raw.toLowerCase()) : op === 'null' ? s === '' : s !== ''; };
      const hit = new Set(A.fs.map((f, i) => i).filter(i => test(c.v(A.fs[i]))));
      A.sel = m === 'new' ? hit : m === 'add' ? new Set([...A.sel, ...hit]) : m === 'rem' ? new Set([...A.sel].filter(i => !hit.has(i))) : new Set([...A.sel].filter(i => hit.has(i)));
      syncSel(); d.close(); topMsg(`${A.sel.size} record(s) selected.`);
    };
  }
  // Find and Replace: find selects the matching records; Replace All changes the text in a field of a layer being edited.
  function attrFind(e, A, draw, syncSel) {
    const l = e.fl, edit = l && EDITING.has(flKey(l));
    const fieldCols = A.cols.filter(c => c.field && !['image', 'boolean'].includes(c.field.type));
    const d = flDialog('<i class="fas fa-magnifying-glass" style="color:#1d4ed8"></i> Find and Replace',
      `<div class="spc-fl-g"><label>Find what<input type="text" data-q></label>
        <label>Replace with<input type="text" data-r ${edit ? '' : 'disabled placeholder="Start editing the layer to replace"'}></label>
        <label>In field<select data-f><option value="">All fields</option>${A.cols.map(c => `<option value="${esc(c.k)}">${esc(c.a ? `${c.h} (${c.a})` : c.h)}</option>`).join('')}</select></label>
        <label>Match<select data-c><option value="any">Any part of the value</option><option value="whole">The whole value</option></select></label></div>
       <div class="spc-fl-note" data-n></div>`,
      `<button type="button" data-cancel>Close</button><button type="button" data-find><i class="fas fa-magnifying-glass"></i> Find All</button><button type="button" class="ok" data-rep ${edit && fieldCols.length ? '' : 'disabled'}><i class="fas fa-right-left"></i> Replace All</button>`, true);
    const q = k => d.querySelector(`[data-${k}]`);
    const cols = () => { const k = q('f').value; return k ? A.cols.filter(c => c.k === k) : A.cols; };
    const match = v => { const s = String(v ?? '').toLowerCase(), t = q('q').value.trim().toLowerCase(); return t !== '' && (q('c').value === 'whole' ? s === t : s.includes(t)); };
    d.querySelector('[data-cancel]').onclick = d.close;
    q('find').onclick = () => { A.sel = new Set(A.fs.map((f, i) => i).filter(i => cols().some(c => match(c.v(A.fs[i]))))); syncSel(); q('n').textContent = `${A.sel.size} record(s) found and selected.`; };
    q('rep').onclick = async () => {
      const t = q('q').value.trim(); if (!t) { d.err('Type what to find.'); return; }
      const cs = cols().filter(c => c.field && !['image', 'boolean'].includes(c.field.type)); if (!cs.length) { d.err('Choose a text or number field (OID, Shape and the measures cannot change).'); return; }
      const re = new RegExp(t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi'), by = q('r').value;
      const jobs = A.fs.filter(f => (l.local || f.properties._mine) && cs.some(c => match(c.v(f))));
      if (!jobs.length) { q('n').textContent = 'Nothing to replace (only your own shapes can change).'; return; }
      q('rep').disabled = true; let n = 0;
      try {
        for (const f of jobs) {
          const values = Object.fromEntries((l.fields || []).filter(x => x.type !== 'image').map(x => [x.name, f.properties[x.name] ?? null]));
          cs.forEach(c => { const v = values[c.k]; if (v === null || v === undefined || !match(v)) return; values[c.k] = q('c').value === 'whole' ? by : String(v).replace(re, by); });
          if (l.local) Object.assign(f.properties, values);
          else { const base = FL_URL.replace(/\/feature-layers$/, ''), j = await flFetch(`${base}/layer-features/${f.properties._fid}`, { method: 'POST', json: { values } });
            const arr = l.features.features, i = arr.findIndex(x => x.id === j.feature.id); if (i >= 0) arr[i] = j.feature; }
          n++;
        }
        if (l.local) { l.unsaved = true; flLocalKeep(); }
        q('n').textContent = `${n} record(s) changed.`;
      } catch (x) { d.err(`${n} changed, then: ${x.message}`); }
      flRefreshLayer(l); q('rep').disabled = false;
    };
  }
  /* Right-click a feature on the map (Kunle, 2026-11-23, Recording 88): its menu, as for graphics: Identify, Flash, Zoom
   | To, Pan To, Select, Attributes, Add access road (a polygon's sides, or along a line), Open Attribute Table, Delete
   | (while editing; its properties first) and the layer's Properties. The plan's own plot has Add access road too. */
  function featAt(pt) {
    const box = [[pt.x - 4, pt.y - 4], [pt.x + 4, pt.y + 4]];
    const ids = typeof FL !== 'undefined' ? FL.flatMap(l => ['-point', '-line', '-fill'].map(x => flKey(l) + x)).filter(id => map.getLayer(id)) : [];
    const h = ids.length ? map.queryRenderedFeatures(box, { layers: ids })[0] : null; if (!h) return null;
    const l = FL.find(x => String(x.id) === String(h.properties._layer)), f = l && l.features.features.find(x => x.id === h.properties._fid || x.properties._fid === h.properties._fid);
    return l && f ? { l, f } : null;
  }
  // The plan's plot under the mouse: the beacons' polygon, or a plot digitized by hand.
  function planPlotAt(pt) {
    const box = [[pt.x - 4, pt.y - 4], [pt.x + 4, pt.y + 4]];
    const ids = ['poly-fill', 'drawn-fill', 'drawn-line'].filter(id => map.getLayer(id) && map.getLayoutProperty(id, 'visibility') !== 'none');
    const h = ids.length ? map.queryRenderedFeatures(box, { layers: ids }).find(x => !x.properties.road) : null; if (!h) return null;
    if (h.layer.id === 'poly-fill') { const ring = SV.filter(o => o.lon !== undefined && !o.bad).map(o => [o.lon, o.lat]); return ring.length >= 3 ? { name: 'This plan: the plot', ring } : null; }
    const d = DRAWN.find(x => x.id === +h.properties.fid); return d && d.type !== 'point' ? { name: d.name, ring: d.type === 'polygon' ? d.coords : null, line: d.type === 'line' ? d.coords : null } : null;
  }
  function featMenu(l, f, ev) {
    const gt = l.geometry_type, own = l.local || f.properties._mine, ed = EDITING.has(flKey(l));
    const ring = gt === 'polygon' ? f.geometry.coordinates[0].slice(0, -1) : null, line = gt === 'line' ? f.geometry.coordinates : null;
    showMenu([
      { head: `${flName(l)} · OID ${f.properties._fid ?? f.id}` },
      { label: 'Identify…', icon: 'fa-circle-info', run: () => attrIdentify(ENTRY[flKey(l)] || { name: flName(l), fl: l }, f) },
      { label: 'Flash', icon: 'fa-bolt', run: () => attrFlash([f]) },
      { label: 'Zoom To', icon: 'fa-magnifying-glass-plus', run: () => attrGoTo(f.geometry) },
      { label: 'Pan To', icon: 'fa-hand', run: () => attrPan([f]) },
      { label: 'Select', icon: 'fa-arrow-pointer', run: () => selectShape({ set: 'f', layer: l.id, id: f.id }) },
      { label: 'Attributes…', icon: 'fa-pen-to-square', run: () => flAttrForm(l, f, null) },
      ...(l.representation ? [{ label: 'Representation overrides…', icon: 'fa-paintbrush', disabled: !(own || l.can_manage), hint: 'its rule, colour, width, gap, text', run: () => repOverride(l, f) }] : []),
      { label: 'Add access road', icon: 'fa-road', disabled: gt === 'point', hint: gt === 'point' ? 'a line or a polygon' : gt === 'polygon' ? 'on the sides you choose' : 'along this line', run: () => addRoadAlong(flName(l), ring, line) },
      '-',
      { label: 'Open Attribute Table', icon: 'fa-table', run: () => { const e = ENTRY[flKey(l)]; if (e) openAttr(e); } },
      { label: 'Delete', icon: 'fa-trash-can', danger: true, disabled: !own || !ed, hint: !own ? 'drawn by someone else' : !ed ? 'start editing the layer first' : 'its properties show first',
        run: () => { selectShape({ set: 'f', layer: l.id, id: f.id }); deleteSelected(); } },
      { label: 'Layer Properties…', icon: 'fa-sliders', disabled: !l.can_manage, run: () => flEditor(l, { tab: 'fields' }) },
    ], null, ev);
  }
  // Add access road: on the sides of a plot that are ticked (outside it, the road's width apart), or along a line.
  function addRoadAlong(name, ring, line) {
    const base = { ...ROAD_DEF, ...ROAD_LAST };
    const mk = coords => { seq.road++; DRAWN.push({ id: nextId++, type: 'road', name: `${NAMES.road} ${seq.road}`, coords: coords.map(c => [...c]), ...base }); };
    if (line) { mk(line); renderDrawn(); topMsg(`Access road added along ${name}. Click it with Select for its label and width.`); return; }
    if (!ring || ring.length < 3) return;
    const n = ring.length, o = ring[0], M = ring.map(c => toM(o, c));
    const ccw = M.reduce((t, p, i) => { const q = M[(i + 1) % n]; return t + p[0] * q[1] - q[0] * p[1]; }, 0) > 0;
    const side = i => Math.hypot(M[(i + 1) % n][0] - M[i][0], M[(i + 1) % n][1] - M[i][1]);
    const d = flDialog(`<i class="fas fa-road" style="color:#1d4ed8"></i> Add access road · ${esc(name)}`,
      `<p class="spc-fl-note" style="margin:0">Tick the side(s) the road runs along. It is drawn outside the plot, as double lines with its label between them.</p>
       <div style="display:grid;gap:4px;max-height:240px;overflow:auto">${ring.map((c, i) => `<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-side="${i}"> Side ${i + 1}: corner ${i + 1} → ${(i + 1) % n + 1} (${fmt(side(i), 2)} m)</label>`).join('')}</div>
       <div class="spc-fl-g"><label>Road width (metres)<input type="number" data-w min="2" max="100" step="0.5" value="${esc(base.width)}"></label>
         <label>Label<input type="text" data-lbl maxlength="60" value="${esc(base.label)}"></label></div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-road"></i> Add road</button>', true);
    // The side nearest the mouse starts ticked.
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => {
      const on = [...d.querySelectorAll('[data-side]')].filter(x => x.checked).map(x => +x.dataset.side);
      if (!on.length) { d.err('Tick at least one side.'); return; }
      const w = Math.min(100, Math.max(2, parseFloat(d.querySelector('[data-w]').value) || base.width));
      Object.assign(base, { width: w, label: d.querySelector('[data-lbl]').value.trim() });
      // Consecutive sides make one road (corners mitred); the whole way round is one closed road.
      const set = new Set(on), runs = [];
      if (on.length === n) runs.push([...Array(n).keys(), 0].map(i => i));
      else on.forEach(i => { if (set.has((i - 1 + n) % n)) return; const r = [i]; for (let k = (i + 1) % n; set.has(k); k = (k + 1) % n) r.push(k); runs.push(r); });
      runs.forEach(r => {
        const pts = on.length === n ? r.map(i => ring[i % n]) : [...r.map(i => ring[i]), ring[(r[r.length - 1] + 1) % n]];
        mk(offsetLine(pts, (ccw ? -1 : 1) * w / 2));
      });
      renderDrawn(); d.close();
      topMsg(`${runs.length} access road(s) added on side(s) ${on.map(i => i + 1).join(', ')}. Click one with Select for its label and width.`);
    };
  }
  // Delete several records (attribute table): their properties show first, then all go.
  function flDeleteMany(l, feats) {
    if (!EDITING.has(flKey(l))) { topMsg(`Start editing ${flName(l)} first (Editor on the toolbar, or the layer's menu).`); return; }
    const fields = (l.fields || []).slice(0, 4);
    const d = flDialog(`<i class="fas fa-trash-can" style="color:#dc2626"></i> Delete ${feats.length} record(s)?`,
      `<div style="max-height:300px;overflow:auto"><table class="spc-fl-t"><thead><tr><th>OID</th>${fields.map(x => `<th>${esc(x.alias || x.name)}</th>`).join('')}</tr></thead>
        <tbody>${feats.map(f => `<tr><td>${esc(f.properties._fid ?? f.id)}</td>${fields.map(x => `<td>${attrCell(f.properties[x.name])}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
       <p style="margin:8px 0 0">They leave <b>${esc(flName(l))}</b>.${l.local ? '' : ' They are kept in the records (not erased).'}</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go><i class="fas fa-trash-can"></i> Delete all</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-go]').onclick = async ev => {
      ev.currentTarget.disabled = true; let n = 0;
      try {
        for (const f of feats) {
          const fid = f.properties._fid ?? f.id;
          if (!l.local) await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${fid}`, { method: 'DELETE' });
          l.features.features = l.features.features.filter(x => x !== f); n++;
        }
      } catch (x) { d.err(`${n} deleted, then: ${x.message}`); }
      if (l.local) { l.unsaved = true; flLocalKeep(); }
      selectShape(null); flRefreshLayer(l); if (n === feats.length) { d.close(); topMsg(`${n} record(s) deleted.`); }
    };
  }
  // A Kano GIS layer's table from the server: every row, 200 at a time as it scrolls; the filter and the sort
  // (click a heading) run on the server, over the whole layer.
  /* The Kano GIS reference layers' tables (Parcels 41,180 rows ...), read from the server a page at a time. Same menus as
   | the other attribute tables (user, 2026-11-24: "they should also have those options"): click a row to select it and
   | go to it (Ctrl adds one, Shift a run), right-click a row for Flash / Zoom To / Pan To / Identify / Select and the
   | selection's Zoom To / Clear / Copy, right-click a heading to sort or turn it off, and Table Options. Reference data
   | is read only, so there is no Replace, Add Field or Delete. The selection is by record id over every record, not
   | only the rows listed so far. */
  function openGisTable(e) {
    const url = GIS_TABLE_URL.replace('__LAYER__', e.gis);
    const st = { page: 0, q: '', sort: '', dir: 'asc', n: 0, done: false, busy: false, seq: 0, cols: null, rows: [], sel: new Set(), off: new Set(), anchor: null, total: 0 };
    ATTR = { e, fs: [], gis: st };
    const tools = `<span class="at-tools"><button type="button" data-at-opt title="Table Options"><i class="fas fa-table-list"></i> Table Options <i class="fas fa-caret-down"></i></button></span>`;
    attrShow(`<b><i class="fas fa-table"></i> ${esc(e.name)}</b><span class="spc-note" data-at-count>Loading…</span>${tools}`, '<table><thead></thead><tbody></tbody></table>');
    const ab = attrEl.querySelector('.ab'), thead = ab.querySelector('thead'), tbody = ab.querySelector('tbody'), count = attrEl.querySelector('[data-at-count]');
    const get = async (path, params) => {
      const r = await fetch(url + path + '?' + new URLSearchParams(params), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!r.ok) throw new Error(r.status === 404 ? "This layer's table is not on the server yet." : 'The table could not be loaded (' + r.status + ').');
      return r.json();
    };
    const shownIdx = () => (st.cols || []).map((c, i) => i).filter(i => !st.off.has(st.cols[i]));
    // Records by id, with values and (unless geom is false) shapes, 300 at a time; shaped as the features the shared helpers read.
    const fetchFeats = async (fids, geom = true, cap = 2000) => {
      const out = [], ids = [...fids].slice(0, cap);
      for (let i = 0; i < ids.length; i += 300) {
        const j = await get('/rows', { fids: ids.slice(i, i + 300).join(','), geom: geom ? 1 : 0 });
        j.rows.forEach(r => out.push({ id: r.fid, geometry: r.geometry || null, properties: Object.fromEntries(j.columns.map((c, k) => [c, r.values[k]])) }));
      }
      return out;
    };
    const rowFeat = r => ({ id: r[0], geometry: null, properties: Object.fromEntries(st.cols.map((c, k) => [c, r[k + 1]])) });
    const withGeom = async fids => (await fetchFeats(fids, true)).filter(f => f.geometry);
    const counted = () => {
      count.textContent = (st.q ? `${st.total.toLocaleString()} of ${(st.all || st.total).toLocaleString()} records match` : `${st.total.toLocaleString()} records`)
        + (st.n < st.total ? ` · ${st.n.toLocaleString()} listed, scroll for more` : '') + ` · ${st.sel.size.toLocaleString()} selected`;
    };
    let hlSeq = 0;
    const syncSel = () => {
      tbody.querySelectorAll('tr[data-fid]').forEach(tr => tr.classList.toggle('sel', st.sel.has(+tr.dataset.fid)));
      counted();
      // The selection outlined on the map (the first 300; a bigger one is still selected in the table).
      const seq = ++hlSeq;
      if (!st.sel.size) { attrHl([]); return; }
      withGeom([...st.sel].slice(0, 300)).then(fs => { if (seq === hlSeq && ATTR?.gis === st) attrHl(fs); }).catch(() => {});
    };
    const head = () => {
      thead.innerHTML = `<tr><th>S/N</th>${shownIdx().map(i => { const c = st.cols[i];
        return `<th class="srt" data-sort="${esc(c)}" title="Sort by ${esc(c)} · right-click: sort, turn off">${esc(c)} <i class="fas ${st.sort === c ? 'fa-sort-' + (st.dir === 'asc' ? 'up' : 'down') : 'fa-sort'}"></i></th>`; }).join('')}</tr>`;
    };
    const rowHtml = (r, n) => `<tr data-fid="${r[0]}" class="${st.sel.has(r[0]) ? 'sel' : ''}"><td>${n}</td>${shownIdx().map(i => `<td>${attrCell(r[i + 1])}</td>`).join('')}</tr>`;
    const redraw = () => { head(); tbody.innerHTML = st.rows.map((r, i) => rowHtml(r, i + 1)).join(''); syncSel(); };
    const load = async reset => {
      if (reset) { st.page = 0; st.n = 0; st.rows = []; st.done = false; st.busy = false; st.seq++; tbody.innerHTML = ''; ab.scrollTop = 0; }
      if (st.busy || st.done) return;
      const seq = st.seq; st.busy = true;
      try {
        const j = await get('', { page: st.page + 1, q: st.q, sort: st.sort, dir: st.dir });
        if (seq !== st.seq || ATTR?.gis !== st) return;
        if (!st.cols) { st.cols = j.columns; head(); }
        st.page = j.page; st.done = j.rows.length < j.per_page; st.total = j.total; st.all = j.all;
        j.rows.forEach(r => { r[0] = +r[0]; });
        const from = st.rows.length; st.rows.push(...j.rows); st.n = st.rows.length;
        tbody.insertAdjacentHTML('beforeend', j.rows.map((r, i) => rowHtml(r, from + i + 1)).join('')
          || (st.n ? '' : `<tr class="none"><td colspan="${shownIdx().length + 1}">${st.q ? 'No record matches the filter.' : 'No records.'}</td></tr>`));
        counted();
      } catch (x) { if (seq === st.seq) count.textContent = x.message; }
      finally { if (seq === st.seq) st.busy = false; }
      if (seq === st.seq && !st.done && ab.scrollHeight <= ab.clientHeight + 40) load(false);
    };
    ab.onscroll = () => { if (ab.scrollTop + ab.clientHeight > ab.scrollHeight - 200) load(false); };
    let qt = null;
    attrEl.querySelector('.af').placeholder = 'Filter all records…';
    attrEl.querySelector('.af').oninput = ev => { clearTimeout(qt); qt = setTimeout(() => { st.q = ev.target.value.trim(); load(true); }, 350); };
    const sortBy = (c, dir) => { st.sort = c; st.dir = dir; head(); load(true); };
    thead.onclick = ev => { const th = ev.target.closest('[data-sort]'); if (!th) return; const c = th.dataset.sort; sortBy(c, st.sort === c && st.dir === 'asc' ? 'desc' : 'asc'); };
    // Right-click a heading: sort it or turn it off.
    thead.oncontextmenu = ev => {
      const th = ev.target.closest('[data-sort]'); if (!th) return; ev.preventDefault();
      const c = th.dataset.sort;
      showMenu([{ head: c },
        { label: 'Sort Ascending', icon: 'fa-arrow-up-a-z', run: () => sortBy(c, 'asc') },
        { label: 'Sort Descending', icon: 'fa-arrow-down-z-a', run: () => sortBy(c, 'desc') },
        { label: 'Turn Field Off', icon: 'fa-eye-slash', disabled: shownIdx().length <= 1, run: () => { st.off.add(c); redraw(); } }], null, ev);
    };
    // The layer comes on, so a row's shape is seen in its place.
    const layerOn = () => { if (!effOn(e)) { e.on = true; const g = groupOf(e.key); if (g) g.on = true; applyVis(e); renderToc(); } };
    const goTo = async fid => { layerOn(); try { const j = await get('/' + fid, {}); attrGoTo(j.geometry); } catch (x) { /* offline */ } };
    const pick = (fid, ev) => {
      if (ev && ev.shiftKey && st.anchor !== null) { const ids = st.rows.map(r => r[0]), a = ids.indexOf(st.anchor), b = ids.indexOf(fid); ids.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(x => st.sel.add(x)); }
      else if (ev && (ev.ctrlKey || ev.metaKey)) { if (st.sel.has(fid)) st.sel.delete(fid); else st.sel.add(fid); st.anchor = fid; }
      else { st.sel = new Set([fid]); st.anchor = fid; }
      syncSel();
    };
    // Click a row: select it and go to it on the map (as before); Ctrl / Shift add to the selection without moving.
    tbody.onclick = ev => {
      const tr = ev.target.closest('tr[data-fid]'); if (!tr) return;
      const fid = +tr.dataset.fid; pick(fid, ev);
      if (!ev.ctrlKey && !ev.metaKey && !ev.shiftKey) goTo(fid);
    };
    tbody.ondblclick = async ev => { const tr = ev.target.closest('tr[data-fid]'); if (!tr) return; const [f] = await fetchFeats([+tr.dataset.fid]); if (f) attrIdentify(e, f); };
    const capMsg = n => { if (n > 2000) topMsg(`The first 2,000 of ${n.toLocaleString()} selected records are used.`); };
    // The rows as text (heading row first), in the fields turned on: Copy, Export and Print of a selection.
    const rowText = feats => { const cs = st.cols.filter(c => !st.off.has(c)); return [cs, ...feats.map(f => cs.map(c => f.properties[c] ?? ''))]; };
    const gisCopy = feats => {
      const t = rowText(feats).map(r => r.map(v => String(v).replace(/[\t\n]/g, ' ')).join('\t')).join('\n');
      (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(() => topMsg(`${feats.length} record(s) copied: paste into Excel.`), () => topMsg('The browser did not allow copying here.'));
    };
    // Right-click a row: its menu.
    tbody.oncontextmenu = ev => {
      const tr = ev.target.closest('tr[data-fid]'); if (!tr) return; ev.preventDefault();
      const fid = +tr.dataset.fid; if (!st.sel.has(fid)) pick(fid);
      const one = async () => (await fetchFeats([fid]))[0];
      const n = st.sel.size;
      showMenu([
        { head: 'Record ' + tr.firstElementChild.textContent },
        { label: 'Flash', icon: 'fa-bolt', run: async () => { layerOn(); const f = await one(); if (f?.geometry) attrFlash([f]); } },
        { label: 'Zoom To', icon: 'fa-magnifying-glass-plus', run: () => goTo(fid) },
        { label: 'Pan To', icon: 'fa-hand', run: async () => { layerOn(); const f = await one(); if (f?.geometry) attrPan([f]); } },
        { label: 'Identify…', icon: 'fa-circle-info', run: async () => { const f = await one(); if (f) attrIdentify(e, f); } },
        { label: st.sel.has(fid) && n > 1 ? 'Unselect' : 'Select/Unselect', icon: 'fa-square-check', run: () => { if (st.sel.has(fid)) st.sel.delete(fid); else st.sel.add(fid); syncSel(); } },
        '-',
        { label: 'Zoom To Selected', icon: 'fa-magnifying-glass-location', disabled: !n, run: async () => { capMsg(n); layerOn(); zoomFeats(await withGeom(st.sel)); } },
        { label: 'Clear Selected', icon: 'fa-eraser', disabled: !n, run: () => { st.sel.clear(); syncSel(); } },
        { label: 'Copy Selected', icon: 'fa-copy', disabled: !n, run: async () => { capMsg(n); gisCopy(await fetchFeats(st.sel, false)); } },
      ], null, ev);
    };
    const selectWhere = async (params, method = 'new') => {
      const { fids } = await get('/select', { q: st.q, ...params }), hit = new Set(fids);
      st.sel = method === 'new' ? hit : method === 'add' ? new Set([...st.sel, ...hit]) : method === 'rem' ? new Set([...st.sel].filter(i => !hit.has(i))) : new Set([...st.sel].filter(i => hit.has(i)));
      syncSel(); return hit.size;
    };
    const selectBy = () => {
      const d = flDialog('<i class="fas fa-filter" style="color:#1d4ed8"></i> Select By Attributes',
        `<div class="spc-fl-g"><label>Method<select data-m><option value="new">Create a new selection</option><option value="add">Add to the current selection</option><option value="rem">Remove from the current selection</option><option value="sub">Select from the current selection</option></select></label>
          <label>Field<select data-f>${st.cols.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('')}</select></label>
          <label>Test<select data-o><option value="=">is equal to (=)</option><option value="<>">is not equal to (&lt;&gt;)</option><option value=">">greater than (&gt;)</option><option value=">=">greater than or equal (&gt;=)</option><option value="<">less than (&lt;)</option><option value="<=">less than or equal (&lt;=)</option><option value="like">contains</option><option value="starts">starts with</option><option value="null">is empty</option><option value="notnull">is not empty</option></select></label>
          <label>Value<input type="text" data-v list="spc-gsba-vals"><datalist id="spc-gsba-vals"></datalist></label></div>
         <div class="spc-fl-note">Searches every record${st.q ? ' matching the filter' : ''}, not only the rows listed. Not case-sensitive; numbers compare as numbers.</div>`,
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Apply</button>', true);
      const fillVals = () => { const k = st.cols.indexOf(d.querySelector('[data-f]').value); d.querySelector('#spc-gsba-vals').innerHTML = [...new Set(st.rows.map(r => r[k + 1]).filter(v => v !== null && v !== ''))].slice(0, 200).map(v => `<option value="${esc(String(v))}">`).join(''); };
      d.querySelector('[data-f]').onchange = fillVals; fillVals();
      d.querySelector('[data-cancel]').onclick = d.close;
      d.querySelector('[data-save]').onclick = async () => {
        const params = { field: d.querySelector('[data-f]').value, op: d.querySelector('[data-o]').value, value: d.querySelector('[data-v]').value.trim() };
        try { await selectWhere(params, d.querySelector('[data-m]').value); d.close(); topMsg(`${st.sel.size.toLocaleString()} record(s) selected.`); } catch (x) { d.err(x.message); }
      };
    };
    const find = () => {
      const d = flDialog('<i class="fas fa-magnifying-glass" style="color:#1d4ed8"></i> Find',
        `<div class="spc-fl-g"><label>Find what<input type="text" data-q></label>
          <label>In field<select data-f><option value="*">All fields</option>${st.cols.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('')}</select></label>
          <label>Match<select data-c><option value="any">Any part of the value</option><option value="whole">The whole value</option></select></label></div>
         <div class="spc-fl-note" data-n>Reference data is read only, so there is no Replace here.</div>`,
        '<button type="button" data-cancel>Close</button><button type="button" class="ok" data-find><i class="fas fa-magnifying-glass"></i> Find All</button>', true);
      d.querySelector('[data-cancel]').onclick = d.close;
      d.querySelector('[data-find]').onclick = async () => {
        const t = d.querySelector('[data-q]').value.trim(), f = d.querySelector('[data-f]').value, whole = d.querySelector('[data-c]').value === 'whole';
        if (!t) { d.err('Type what to find.'); return; }
        if (f === '*' && whole) { d.err('The whole value can be matched in one field only: choose the field.'); return; }
        try { const n = await selectWhere(f === '*' ? { field: '*', value: t } : { field: f, op: whole ? '=' : 'like', value: t }); d.querySelector('[data-n]').textContent = `${n.toLocaleString()} record(s) found and selected.`; } catch (x) { d.err(x.message); }
      };
    };
    const printRows = fs => {
      const rows = rowText(fs), w = window.open('', '_blank');
      if (!w) { topMsg('The browser blocked the print window: allow pop-ups for KLAES.'); return; }
      w.document.write(`<!doctype html><title>${esc(e.name)}</title><style>body{font:12px Arial,sans-serif;margin:16px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:3px 6px;text-align:left}th{background:#eee}</style>
        <h3>${esc(e.name)} · ${fs.length} record(s)</h3><table><thead><tr><th>S/N</th>${rows[0].map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.slice(1).map((r, i) => `<tr><td>${i + 1}</td>${r.map(v => `<td>${esc(String(v))}</td>`).join('')}</tr>`).join('')}</tbody></table>`);
      w.document.close(); w.focus(); setTimeout(() => w.print(), 300);
    };
    // Table Options.
    attrEl.querySelector('[data-at-opt]').onclick = ev => {
      ev.stopPropagation();   // else the page's click closes the menu at once
      const n = st.sel.size;
      showMenu([
        { head: 'Table Options' },
        { label: 'Find…', icon: 'fa-magnifying-glass', hint: 'read only: no Replace', run: find },
        { label: 'Select By Attributes…', icon: 'fa-filter', run: selectBy },
        { label: 'Clear Selection', icon: 'fa-eraser', disabled: !n, run: () => { st.sel.clear(); syncSel(); } },
        { label: 'Switch Selection', icon: 'fa-right-left', run: async () => { const { fids } = await get('/select', { q: st.q }); st.sel = new Set(fids.filter(i => !st.sel.has(i))); syncSel(); } },
        { label: 'Select All', icon: 'fa-square-check', hint: st.q ? 'every record matching the filter' : 'every record', run: () => selectWhere({}) },
        '-',
        { label: 'Turn All Fields On', icon: 'fa-eye', disabled: !st.off.size, run: () => { st.off.clear(); redraw(); } },
        '-',
        { label: 'Export…', icon: 'fa-file-csv', hint: n ? `the ${n.toLocaleString()} selected (CSV)` : (st.q ? 'all records matching the filter (CSV)' : 'all records (CSV)'),
          run: async () => {
            if (!n) { window.location.href = url + '/export?' + new URLSearchParams({ q: st.q }); return; }
            capMsg(n);
            const csv = rowText(await fetchFeats(st.sel, false)).map(r => r.map(v => { const s = String(v); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; }).join(',')).join('\r\n');
            save(new Blob(['﻿' + csv], { type: 'text/csv' }), e.name.replace(/[^\w.-]+/g, '_') + '_selected.csv');
          } },
        { label: 'Print…', icon: 'fa-print', hint: n ? `the ${Math.min(n, 2000).toLocaleString()} selected` : `the ${st.n.toLocaleString()} rows listed`,
          run: async () => { if (n) capMsg(n); printRows(n ? await fetchFeats(st.sel, false) : st.rows.map(rowFeat)); } },
        { label: 'Reload Cache', icon: 'fa-rotate', run: () => openGisTable(e) },
      ], ev.currentTarget);
    };
    load(true);
  }

  // Ticking an imagery layer while looking somewhere it does not cover takes the map to it.
  function zoomIfAway(key) {
    const b = IMG_INFO[key]?.bounds;
    if (!b || !mapReady) return;
    const c = map.getBounds();
    if (c.getEast() < b[0] || c.getWest() > b[2] || c.getNorth() < b[1] || c.getSouth() > b[3]) zoomImagery(key);
  }
  function setToc(on) {
    $('mapbody').classList.toggle('notoc', !on);
    $('tocBtn').classList.toggle('active', on);
    if (map) setTimeout(() => map.resize(), 0);
  }
  $('tocBtn').onclick = () => setToc($('mapbody').classList.contains('notoc'));
  if ($('addLayerBtn')) $('addLayerBtn').onclick = e => { e.stopPropagation(); addLayerMenu(e.currentTarget); };
  // Entry beside the map (Recording 5, 2026-11-16): the system and beacon sections move into a card on the map's right,
  // so the map keeps its room while the beacons are typed; "Back under the map" puts them back.
  function setSide(on) {
    const entry = $('entry'); if (!entry) return;
    (on ? $('side') : $('entryHome')).appendChild(entry);
    $('mapbody').classList.toggle('withside', on);
    $('sideBtn').classList.toggle('active', on);
    syncSysSel();
    if (map) setTimeout(() => { map.resize(); drawGrid(); }, 0);
  }
  if ($('sideBtn')) { $('sideBtn').onclick = () => setSide(!$('mapbody').classList.contains('withside')); $('sideClose').onclick = () => setSide(false); }
  // The bar's own controls keep the panel in step.
  ['btn-street', 'btn-satellite'].forEach(id => $(id).addEventListener('click', () => setTimeout(renderToc, 0)));
  $('baseOn').addEventListener('change', () => setTimeout(renderToc, 0));
  if (window.matchMedia('(max-width: 700px)').matches) setToc(false);
  renderToc();
  // Applied once the map is ready: what was turned off before, and the order.
  // Our GeoJSON sources keep a copy of what they were last given (attribute table, export, zoom).
  let markT = 0;
  const srcData = id => map && map.getSource(id) ? map.getSource(id)._spcData : null;
  function tocApply() {
    ['links', 'poly', 'svline', 'drawn', 'ref', 'sv', 'gfx'].forEach(id => { const s = map.getSource(id); if (!s || s._spcWrapped) return; const set = s.setData.bind(s); s.setData = d => { s._spcData = d; clearTimeout(markT); markT = setTimeout(markEmpty, 50); return set(d); }; s._spcWrapped = true; });
    Object.values(ENTRY).forEach(e => applyVis(e)); applyOrder(); renderToc();
  }

  /* ---------- Feature layers: Create Feature (Kunle via the user, 2026-11-22) ----------
   | A layer is defined first: Point, Line (polyline) or Polygon, and its attribute table (field name, alias, type,
   | length). Saved for everyone (FeatureLayerController) and listed in the Layers panel under "Feature layers".
   | Point / Line / Polygon tools ask which layer to draw into ("Drawn shapes" = the old sketch, not saved); the
   | plotting can be saved into a layer too. As soon as a shape is finished its attribute form opens; Save stores the
   | shape and its values. Click a saved shape for its attributes, Edit or Delete. KLAES only (data-fl on the card).
   | A plotting layer (Daniel via the user, 2026-11-22) is one named layer made of three: Points (each beacon, its number
   | as the name, X, Y, Z), Lines (each leg: from, to, bearing, distance) and Polygon (the plot: plot no., area). "Plot
   | into" a plotting layer fills all three from the plotting, by Save or with the plan's Submit; many parcels can go in. */
  const FL_URL = root.dataset.fl || '', FL_PLAN = root.dataset.flPlan || '';
  // KN-MLPP-SG portal (user, 2026-11-23: "own layers on their PC"): layers kept on the surveyor's computer only (Shapefile
  // / File Geodatabase), no KLAES shared layers, no plotting layers; domains read-only from the safe KLAES lists.
  const FL_PORTAL = root.dataset.flPortal === '1';
  const FL = [];                                   // layers from the server, each with .features (FeatureCollection)
  const FLP = [];                                  // plotting layers: each has three layers in FL (parent_id, plotting_role)
  const FL_ROLE = { points: 'Points', lines: 'Lines', polygon: 'Polygon' };
  const FL_ROLE_TOC = { points: 'Points (beacons)', lines: 'Lines (bearing, distance)', polygon: 'Polygon (plots)' };
  // The fields the plotting fills in (PlottingLayers / SurveyFeatureLayer::PLOTTING_ROLES): they stay; more can be added.
  const FL_PLT_DEF = {
    points: [['beacon_no', 'Beacon No.', 'text', 40], ['x', 'X (Easting)', 'decimal', 18], ['y', 'Y (Northing)', 'decimal', 18], ['z', 'Z (Height)', 'decimal', 18]],
    lines: [
      ['from_beacon', 'From', 'text', 40], ['to_beacon', 'To', 'text', 40],
      ['bearing', 'Bearing', 'text', 20], ['distance', 'Distance (m)', 'decimal', 18],
      ['from_x', 'From X (Easting)', 'decimal', 18], ['from_y', 'From Y (Northing)', 'decimal', 18], ['from_z', 'From Z (Height)', 'decimal', 18],
      ['to_x', 'To X (Easting)', 'decimal', 18], ['to_y', 'To Y (Northing)', 'decimal', 18], ['to_z', 'To Z (Height)', 'decimal', 18]
    ],
    polygon: [['plot_no', 'Plot No.', 'text', 100], ['area_sqm', 'Area (m²)', 'decimal', 18], ['area_ha', 'Area (ha)', 'decimal', 18]],
  };
  Object.keys(FL_PLT_DEF).forEach(r => { FL_PLT_DEF[r] = FL_PLT_DEF[r].map(([name, alias, type, length]) => ({ name, alias, type, length })); });
  const FL_PLT_FIELDS = Object.fromEntries(Object.entries(FL_PLT_DEF).map(([r, fs]) => [r, fs.map(f => f.name)]));
  // Fields a new plotting layer starts with that are not locked (Kunle, 2026-11-23): Points' beacon type, Default Value
  // "Reference Beacon" (Kunle, 2026-11-23; was Beacon) (the plotting fills X1 in as Reference (X1)). Kept in step with SurveyFeatureLayer::PLOTTING_EXTRA.
  const FL_PLT_EXTRA = { points: [{ name: 'beacon_type', alias: 'Beacon type', type: 'text', length: 40, default: 'Reference Beacon' }] };
  const flParent = l => l && l.parent_id ? FLP.find(x => String(x.id) === String(l.parent_id)) : null;
  const flName = l => { const p = flParent(l); return p ? `${p.alias || p.name} · ${FL_ROLE[l.plotting_role]}` : (l.alias || l.name); };
  // The layer each feature tool draws into (Kunle, 2026-11-23, Recording 88: "once I select that polygon feature, it
  // should prompt me ... I have to put it in a layer"): a layer's id, 'plan' (Polygon only: this plan's plot, digitized
  // by hand) or '' = not chosen yet, asked when the tool is picked.
  const FL_TARGET = { point: '', line: '', polygon: '' };
  const FL_GEOM = { point: 'Point', line: 'LineString', polygon: 'Polygon' };
  const FL_TYPES = { integer: ['Integer', 10], decimal: ['Decimal', 18], text: ['Text (string)', 255], date: ['Date', 0], boolean: ['Yes / No', 0], image: ['Image (attachment)', 0] };
  const FL_KIND = { point: 'pt', line: 'line', polygon: 'poly' };
  const flCsrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  async function flFetch(url, opts = {}) {
    const r = await fetch(url, Object.assign({ credentials: 'same-origin', headers: Object.assign({ Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() }, opts.json ? { 'Content-Type': 'application/json' } : {}) }, opts, opts.json ? { body: JSON.stringify(opts.json) } : {}));
    let j = null; try { j = await r.json(); } catch (e) { j = null; }
    if (!r.ok) { const errs = j && j.errors ? Object.values(j.errors).flat() : []; throw new Error(errs.join(' ') || (j && j.message) || 'Not saved (' + r.status + ').'); }
    return j;
  }
  (function flStyle() {
    if (!FL_URL || document.getElementById('spc-fl-style')) return;
    const s = document.createElement('style'); s.id = 'spc-fl-style';
    s.textContent = `.spc-fl-ovl{position:fixed;inset:0;z-index:4000;background:rgba(15,23,42,.45);display:flex;align-items:flex-start;justify-content:center;padding:40px 16px;overflow:auto}
.spc-fl-ovl[hidden],.spc-fl-ovl [hidden]{display:none!important}.spc-fl-dlg{background:#fff;border-radius:12px;width:100%;max-width:760px;box-shadow:0 20px 50px rgba(0,0,0,.25);font-size:14px;color:#111827}
.spc-fl-dlg.sm{max-width:460px}.spc-fl-h{display:flex;align-items:center;gap:8px;padding:14px 18px;border-bottom:1px solid #e5e7eb;font-weight:800;font-size:16px}
.spc-fl-h button{margin-left:auto;border:0;background:none;font-size:20px;color:#6b7280;cursor:pointer}.spc-fl-b{padding:14px 18px;display:grid;gap:12px}
.spc-fl-b label{font-weight:600;font-size:13px;display:grid;gap:4px}.spc-fl-b input[type=text],.spc-fl-b input[type=number],.spc-fl-b input[type=date],.spc-fl-b select{border:1.5px solid #d1d5db;border-radius:7px;padding:7px 9px;font:inherit;font-size:14px;width:100%}
.spc-fl-g{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}.spc-fl-types{display:flex;flex-wrap:wrap;gap:8px}
.spc-fl-types label{display:flex;align-items:center;gap:6px;border:1.5px solid #d1d5db;border-radius:8px;padding:8px 12px;font-weight:600;cursor:pointer}.spc-fl-types label.off{opacity:.5;cursor:not-allowed}
.spc-fl-types input:checked+span{color:#1d4ed8}.spc-fl-t{width:100%;border-collapse:collapse}.spc-fl-t th{font-size:11px;text-transform:uppercase;color:#6b7280;text-align:left;padding:4px}
@media (max-width:600px){.spc-fl-t thead{display:none}.spc-fl-t tr{display:grid;grid-template-columns:1fr 1fr 30px;gap:4px;padding:6px 0;border-bottom:1px solid #e5e7eb}.spc-fl-t td{padding:0!important;width:auto!important}.spc-fl-t td.x{grid-row:1/span 2;grid-column:3;align-self:center;text-align:center}}
.spc-fl-sec{border:1.5px solid #e5e7eb;border-radius:10px;padding:10px 12px}.spc-fl-sec h4{margin:0 0 6px;font-size:14px;font-weight:800;display:flex;align-items:center;gap:6px}.spc-fl-sec h4 small{font-weight:500;color:#6b7280;font-size:12px}
.spc-fl-t td{padding:3px 4px}.spc-fl-t input,.spc-fl-t select{border:1.5px solid #d1d5db;border-radius:6px;padding:6px 7px;font:inherit;font-size:13px;width:100%}.spc-fl-t td.x{width:34px}
.spc-fl-t button{border:0;background:none;color:#dc2626;cursor:pointer;font-size:15px}.spc-fl-f{display:flex;justify-content:space-between;gap:8px;padding:12px 18px;border-top:1px solid #e5e7eb}
.spc-fl-t button.spc-fl-domain{border:1px solid #d1d5db!important;border-radius:6px!important;background:#fff!important;color:#1d4ed8!important;padding:6px!important;font-size:12px!important;white-space:nowrap!important;width:100%}
.spc-fl-f button,.spc-fl-add{padding:8px 14px;border-radius:8px;border:1px solid #d1d5db;background:#fff;font-weight:700;cursor:pointer;font-size:13px}
.spc-fl-f .ok{background:#1d4ed8;border-color:#1d4ed8;color:#fff}.spc-fl-f .del{color:#b91c1c;border-color:#fecaca}.spc-fl-err{color:#b91c1c;font-size:13px}
.spc-fl-note{font-size:12px;color:#6b7280}.spc-fl-target{position:absolute;top:8px;left:50%;transform:translateX(-50%);z-index:5;background:#fff;border:1.5px solid #1d4ed8;border-radius:8px;padding:4px 8px;display:flex;gap:6px;align-items:center;font-size:13px;font-weight:600;box-shadow:0 4px 14px rgba(0,0,0,.15)}
.spc-fl-target[hidden]{display:none}.spc-fl-target select{border:1px solid #d1d5db;border-radius:6px;padding:3px 6px;font:inherit}
.spc-fl-plot{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:6px 0 10px;font-size:13px;font-weight:600}.spc-fl-plot select{border:1.5px solid #d1d5db;border-radius:7px;padding:5px 8px;font:inherit}
.spc-fl-pop table{border-collapse:collapse}.spc-fl-pop td{padding:2px 8px 2px 0!important;border:0!important;vertical-align:top;font-size:12.5px;line-height:1.35}.spc-fl-pop td:first-child{color:#6b7280}.spc-fl-pop img{max-width:200px;max-height:140px;border-radius:6px;display:block}
.spc-fl-tabs{display:flex;gap:2px;border-bottom:1.5px solid #d1d5db}.spc-fl-tabs button{border:1.5px solid transparent;border-bottom:0;background:none;padding:7px 16px;font-weight:700;font-size:13px;color:#6b7280;cursor:pointer;border-radius:8px 8px 0 0;margin-bottom:-1.5px}
.spc-fl-tabs button[aria-selected=true]{border-color:#d1d5db;background:#fff;color:#1d4ed8;border-bottom:1.5px solid #fff}
.spc-fl-grid{border:1.5px solid #d1d5db;border-radius:8px;max-height:300px;overflow:auto}.spc-fl-grid .spc-fl-t th{position:sticky;top:0;background:#f3f4f6;border-bottom:1px solid #d1d5db;z-index:1;padding:6px}
.spc-fl-grid .spc-fl-t td{border-bottom:1px solid #f1f5f9}.spc-fl-t tr.sys td{color:#6b7280;font-size:13px;padding:6px 8px}.spc-fl-t tr.on td{background:#eff6ff}
.spc-fl-t tr[data-blank] [data-rm],.spc-fl-t tr[data-blank] [data-domain]{visibility:hidden}.spc-fl-t tr[data-blank] input[data-fn]{border-style:dashed}
.spc-fl-props{border:1.5px solid #e5e7eb;border-radius:8px;margin-top:8px;background:#fafafa}.spc-fl-ph{font-weight:700;font-size:12px;color:#374151;padding:6px 8px;border-bottom:1px solid #e5e7eb}
.spc-fl-pt{width:100%;border-collapse:collapse}.spc-fl-pt th{width:110px;text-align:left;font-size:13px;font-weight:600;color:#374151;padding:4px 8px;background:#f3f4f6;border-bottom:1px solid #e5e7eb}.spc-fl-pt td{padding:4px 6px;border-bottom:1px solid #e5e7eb}
.spc-fl-pt input{border:1.5px solid #d1d5db;border-radius:6px;padding:6px 7px;font:inherit;font-size:13px;width:100%}.spc-fl-pt button.spc-fl-domain{width:auto;min-width:160px;text-align:left}
.spc-fl-rows{border:1.5px solid #e5e7eb;border-radius:8px}.spc-fl-rows>label{display:grid!important;grid-template-columns:minmax(130px,38%) minmax(0,1fr);align-items:center;gap:4px 10px;padding:8px 10px;border-bottom:1px solid #e5e7eb;margin:0}
.spc-fl-rows>label:last-child{border-bottom:0}.spc-fl-rows>label>:nth-child(n+3){grid-column:2}.spc-fl-lab{font-weight:600}.spc-fl-lab .spc-fl-note{display:block;font-weight:500}
.spc-fl-rows>label.spc-fl-bool{display:flex!important;gap:8px}@media (max-width:520px){.spc-fl-rows>label{grid-template-columns:1fr}.spc-fl-rows>label>:nth-child(n+3){grid-column:1}}
.spc-fl-at-h{font-size:13px;display:flex;gap:6px;align-items:center}.spc-fl-at{border:1.5px solid #cbd5e1;border-radius:4px;max-height:52vh;overflow:auto}
.spc-fl-pg{width:100%;border-collapse:collapse;font-size:13px}.spc-fl-pg th,.spc-fl-pg td{border:1px solid #e2e8f0;padding:3px 6px;vertical-align:middle;text-align:left}
.spc-fl-pg th{width:38%;font-weight:500;color:#111827;background:#f8fafc}.spc-fl-pg th label{font-weight:500!important;display:block!important;cursor:pointer}
.spc-fl-pg tr.ro th,.spc-fl-pg tr.ro td{color:#6b7280;background:#f1f5f9}.spc-fl-pg tr.on th{background:#1d4ed8;color:#fff}.spc-fl-pg tr.on th label{color:#fff}
.spc-fl-b .spc-fl-pg input[type=text],.spc-fl-b .spc-fl-pg input[type=number],.spc-fl-b .spc-fl-pg input[type=date],.spc-fl-b .spc-fl-pg select{border:1px solid transparent;border-radius:3px;padding:3px 5px;font-size:13px;background:transparent}
.spc-fl-b .spc-fl-pg input:focus,.spc-fl-b .spc-fl-pg select:focus{border-color:#1d4ed8;background:#fff;outline:0}
.spc-fl-pg-info{border:1.5px solid #cbd5e1;border-radius:4px;background:#f8fafc;padding:6px 8px;font-size:12.5px;line-height:1.45;min-height:58px}
.spc-fl-pop .acts{display:flex;gap:6px;margin-top:8px}.spc-fl-pop .acts button{padding:4px 10px;border-radius:6px;border:1px solid #d1d5db;background:#fff;font-weight:700;font-size:12px;cursor:pointer}`;
    document.head.appendChild(s);
  })();

  // A dialog shell (in the page, not the browser's boxes).
  function flDialog(title, bodyHtml, foot, small) {
    const o = document.createElement('div'); o.className = 'spc-fl-ovl'; o.setAttribute('data-column-picker', 'off'); o.setAttribute('role', 'dialog'); o.setAttribute('aria-modal', 'true');
    o.innerHTML = `<div class="spc-fl-dlg${small ? ' sm' : ''}"><div class="spc-fl-h">${title}<button type="button" data-x aria-label="Close">&times;</button></div><div class="spc-fl-b">${bodyHtml}<div class="spc-fl-err" data-err hidden></div></div><div class="spc-fl-f">${foot}</div></div>`;
    document.body.appendChild(o);
    const close = () => { o.remove(); document.removeEventListener('keydown', onKey, true); if (o._onClose) o._onClose(); };
    const onKey = ev => { if (ev.key === 'Escape') { ev.stopPropagation(); close(); } };
    document.addEventListener('keydown', onKey, true);
    o.querySelector('[data-x]').onclick = close;
    // Buttons stay as written: Cancel on the left, Save on the right (user, 2026-11-23: "move the save button back").
    o.close = close; o.err = t => { const e = o.querySelector('[data-err]'); e.textContent = t || ''; e.hidden = !t; };
    return o;
  }

  /* --- layers kept on this computer (Kunle, 2026-11-23: "you save directly on the server, or on your local machine as
   | a shapefile, or as a layer inside a geodatabase"). Not stored in KLAES: kept in this browser (so a reload does not
   | lose them) and written to a zipped Shapefile / File Geodatabase by GDAL on the server each time they are saved. --- */
  const FL_LOCAL_KEY = 'spc-local-layers';
  // A domain as a link (which list or saved domain), without the values the map holds for its drop-down.
  const flDomLink = dm => !dm || !dm.kind ? null : dm.kind === 'table' ? { kind: 'table', source: dm.source, name: dm.name }
    : dm.kind === 'saved' ? { kind: 'saved', id: dm.id, name: dm.name } : { kind: dm.kind, name: dm.name, values: dm.values || [] };
  const FL_STORE = { server: 'KLAES server', shp: 'Shapefile on this computer', gdb: 'File Geodatabase on this computer' };
  function flLocalKeep() {
    try { localStorage.setItem(FL_LOCAL_KEY, JSON.stringify([...FLP, ...FL].filter(l => l.local).map(l => ({ ...l, can_manage: true })))); } catch (_) { /* private window: kept until the page closes */ }
  }
  function flLocalLoad() {
    try { return (JSON.parse(localStorage.getItem(FL_LOCAL_KEY) || '[]') || []).filter(l => l && l.local && l.features); } catch (_) { return []; }
  }
  // A plotting layer kept on this computer: its three layers (made, or renamed / re-fielded), on the map and in its group.
  const FL_ROLE_GEO = { points: 'point', lines: 'line', polygon: 'polygon' };
  function flLocalParts(p, partsFields) {
    Object.keys(FL_ROLE).forEach(r => {
      let part = FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === r);
      if (part) flRemoveMapLayer(part);
      else { part = { id: p.id + '-' + r, parent_id: p.id, plotting_role: r, created_by_name: 'this computer', can_manage: true, features: { type: 'FeatureCollection', features: [] } }; FL.push(part); }
      Object.assign(part, { local: p.local, gdb: p.gdb, name: `${p.name} ${FL_ROLE[r]}`, alias: null, color: p.color, geometry_type: FL_ROLE_GEO[r], fields: partsFields[r] });
      flAddMapLayer(part); flEntry(part);
      const e = ENTRY[flKey(part)]; e.sw = [part.color, FL_KIND[part.geometry_type]]; applyVis(e);
    });
    flLocalKeep();
  }
  /* Where a layer kept on this computer is written (the folder or .gdb chosen in Save to). The browser keeps the
   | folder's handle (IndexedDB, per layer), and asks once a visit to write there again. Without it: Downloads. */
  const flCanPick = () => typeof window.showDirectoryPicker === 'function' && window.isSecureContext;
  const flIdb = () => new Promise((ok, no) => { const r = indexedDB.open('spc-fl-locations', 1); r.onupgradeneeded = () => r.result.createObjectStore('h'); r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error); });
  async function flHandle(id, h) {
    try {
      const db = await flIdb();
      return await new Promise((ok, no) => { const t = db.transaction('h', h === undefined ? 'readonly' : 'readwrite'), st = t.objectStore('h');
        const q = h === undefined ? st.get(String(id)) : h === null ? st.delete(String(id)) : st.put(h, String(id)); q.onsuccess = () => ok(q.result); q.onerror = () => no(q.error); });
    } catch (_) { return undefined; }
  }
  async function flLocSet(l, loc) { l.loc = { kind: loc.kind, name: loc.handle.name }; await flHandle(l.id, loc.handle); }
  const flLocText = l => { const p = flParent(l) || l, fd = p.fd ? `\\${p.fd}` : ''; return p.loc ? (p.loc.kind === 'gdb' ? ` (…\\${p.loc.name}${fd})` : ` (folder …\\${p.loc.name}${fd ? '\\' + (p.gdb || p.name) + '.gdb' + fd : ''})`) : fd ? ` (dataset ${p.fd})` : ''; };
  // Every file in a .gdb folder (flat), for the server to add the layer to.
  async function flReadGdb(h) {
    const out = [];
    for await (const [name, e] of h.entries()) {
      if (e.kind !== 'file') continue;
      const buf = new Uint8Array(await (await e.getFile()).arrayBuffer());
      let bin = ''; for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
      out.push({ path: name, b64: btoa(bin) });
    }
    return out;
  }
  async function flWriteFiles(dir, files, intoGdb) {
    for (const f of files) {
      let parts = f.path.split('/'), at = dir;
      if (intoGdb) { if (parts.length < 2 || !/\.gdb$/i.test(parts[0])) continue; parts = parts.slice(1); }   // the .gdb chosen is the folder itself
      for (const p of parts.slice(0, -1)) at = await at.getDirectoryHandle(p, { create: true });
      const bin = atob(f.b64), bytes = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      const w = await (await at.getFileHandle(parts[parts.length - 1], { create: true })).createWritable();
      await w.write(bytes); await w.close();
    }
  }
  // The layer as a zip: X / Y in the system chosen on the card; the fields as defined (names, types), shapes or not.
  // Geodatabases on the KLAES server (Save to › KLAES server: layer inside a Geodatabase, user 2026-11-24): the names
  // the server layers carry, and the feature datasets in one.
  const flSrvAll = () => [...FL, ...FLP].filter(x => !x.local && x.geodatabase);
  const flSrvGdbs = () => [...new Set(flSrvAll().map(x => x.geodatabase))].sort((a, b) => a.localeCompare(b, 'en', { numeric: true }));
  const flSrvDatasets = g => [...new Set(flSrvAll().filter(x => x.geodatabase === g && x.feature_dataset).map(x => x.feature_dataset))].sort();
  // A server geodatabase downloaded whole: every layer in it (a plotting layer's three), each in its feature dataset,
  // in the card's coordinate system, as one zipped File Geodatabase.
  async function flSrvGdbDownload(g) {
    const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
    const ls = FL.filter(l => !l.local && l.geodatabase === g && l.geometry_type !== 'plotting');
    if (!ls.length) throw new Error(`${g} has no layers yet.`);
    const r = await fetch(FL_URL + '/export', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() },
      body: JSON.stringify({ kind: 'geodatabase', epsg: code, gdb: g, layers: ls.map(l => ({ ...flOneSpec(l, xy), feature_dataset: l.feature_dataset || null })) }) });
    if (!r.ok) { let m = 'the server said ' + r.status; try { const j = await r.json(); m = (j.errors ? Object.values(j.errors).flat().join(' ') : '') || j.message || m; } catch (_) { /* not JSON */ } throw new Error(m); }
    const name = (r.headers.get('Content-Disposition') || '').match(/filename="?([^";]+)/), blob = await r.blob();
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name ? name[1] : `${g}-geodatabase.zip`;
    document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    topMsg(`${g}.gdb downloaded: ${ls.length} layer(s) (${a.download}, ${GRID_NAME[code] || code}).`);
  }
  // One layer as the file writer takes it: fields with their aliases and drop-downs, subtypes, shapes in X / Y.
  const flOneSpec = (x, xy) => ({ name: x.name, geometry_type: x.geometry_type,
    fields: (x.fields || []).map(f => ({ name: f.name, type: f.type, alias: f.alias || null, domain: flDomLink(f.domain), default: f.default ?? null })),
    subtypes: x.subtypes && x.subtypes.field ? { field: x.subtypes.field, default: x.subtypes.default, items: x.subtypes.items.map(it => ({ code: it.code, description: it.description,
      defaults: it.defaults || {}, domains: Object.fromEntries(Object.entries(it.domains || {}).map(([n, dm]) => [n, flDomLink(dm)])) })) } : null,
    features: x.features.features.map(f => ({ geometry: mapCoords(f.geometry, xy), properties: Object.fromEntries(Object.entries(f.properties).filter(([k]) => !k.startsWith('_'))) })) });
  async function flLocalSave(l, quiet) {
    if (l.plotting_role) l = flParent(l) || l;   // a part of a plotting layer: the three are written together
    const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
    const one = x => flOneSpec(x, xy);
    const isPlt = l.geometry_type === 'plotting', parts = isPlt ? Object.keys(FL_ROLE).map(r => FL.find(x => String(x.parent_id) === String(l.id) && x.plotting_role === r)).filter(Boolean) : [l];
    const body = Object.assign({ format: l.local, epsg: code, gdb: l.local === 'gdb' ? (l.gdb || l.name) : null, feature_dataset: l.local === 'gdb' && l.fd ? l.fd : null }, isPlt
      ? { name: l.name, geometry_type: 'plotting', fields: [], layers: parts.map(one) } : one(l));
    // Into the folder / .gdb chosen in Save to, when the browser still has it and may write there.
    const h = l.loc && flCanPick() ? await flHandle(l.id) : null;
    if (h) {
      let ok = (await h.queryPermission({ mode: 'readwrite' })) === 'granted';
      if (!ok) ok = (await h.requestPermission({ mode: 'readwrite' }).catch(() => 'denied')) === 'granted';
      if (ok) {
        body.as = 'files';
        if (l.loc.kind === 'gdb') { body.into = await flReadGdb(h); body.gdb = h.name.replace(/\.gdb$/i, ''); }
        const r = await fetch(FL_URL + '/export', { method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() }, body: JSON.stringify(body) });
        if (!r.ok) { let m = 'the server said ' + r.status; try { const j = await r.json(); m = (j.errors ? Object.values(j.errors).flat().join(' ') : '') || j.message || m; } catch (_) { /* not JSON */ } throw new Error(m); }
        await flWriteFiles(h, (await r.json()).files || [], l.loc.kind === 'gdb');
        l.unsaved = false; parts.forEach(x => { x.unsaved = false; }); flLocalKeep(); renderToc();
        const where = l.loc.kind === 'gdb' ? `…\\${h.name}` : `…\\${h.name}\\${l.local === 'gdb' ? (l.gdb || l.name) + '.gdb' : ''}`;
        if (!quiet) topMsg(`${isPlt ? l.alias || l.name : flName(l)}: saved in ${where} (${GRID_NAME[code] || code}).`);
        return;
      }
      topMsg('Writing to the chosen folder was not allowed: the file is downloaded instead.');
    }
    const r = await fetch(FL_URL + '/export', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() }, body: JSON.stringify(body) });
    if (!r.ok) { let m = 'the server said ' + r.status; try { const j = await r.json(); m = (j.errors ? Object.values(j.errors).flat().join(' ') : '') || j.message || m; } catch (_) { /* not JSON */ } throw new Error(m); }
    const name = (r.headers.get('Content-Disposition') || '').match(/filename="?([^";]+)/), blob = await r.blob();
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name ? name[1] : `${l.name}.zip`;
    document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    l.unsaved = false; parts.forEach(x => { x.unsaved = false; }); flLocalKeep(); renderToc();
    if (!quiet) topMsg(`${isPlt ? l.alias || l.name : flName(l)}: saved to this computer as ${isPlt ? (l.local === 'gdb' ? 'Points, Lines and Polygon inside ' + (l.gdb || l.name) + '.gdb' : 'three Shapefiles (Points, Lines, Polygon)')
      : l.local === 'gdb' ? 'a layer inside ' + (l.gdb || l.name) + '.gdb' : 'a Shapefile'} (${a.download}, ${GRID_NAME[code] || code}).`);
  }

  /* --- layers on the map and in the Layers panel --- */
  const flKey = l => 'fl-' + l.id;
  // A fresh copy each time: the map skips setData when handed the object it already holds, so a shape added to
  // l.features would show but could not be clicked or selected until the page was reloaded.
  const flData = l => { const fs = l.geometry_type !== 'line' ? l.features.features.slice()
    : l.features.features.map(f => f.geometry && f.geometry.type === 'LineString' && f.geometry.coordinates.length > 1 && !readsForward(f.geometry.coordinates)
      ? { ...f, properties: { ...f.properties, _up: -1 } } : f);
    return { type: 'FeatureCollection', features: l.representation ? repData(l, fs) : fs }; };
  function flAddMapLayer(l) {
    if (!mapReady) return;
    const id = flKey(l), c = l.color || '#7c3aed';
    if (!map.getSource(id)) map.addSource(id, { type: 'geojson', data: flData(l) });
    else map.getSource(id).setData(flData(l));
    const before = map.getLayer('draft-line') ? 'draft-line' : undefined;
    if (l.geometry_type === 'polygon') {
      if (!map.getLayer(id + '-fill')) map.addLayer({ id: id + '-fill', type: 'fill', source: id, paint: { 'fill-color': c, 'fill-opacity': 0.18 } }, before);
      if (!map.getLayer(id + '-line')) map.addLayer({ id: id + '-line', type: 'line', source: id, paint: { 'line-color': c, 'line-width': 2 } }, before);
    } else if (l.geometry_type === 'line') {
      if (!map.getLayer(id + '-line')) map.addLayer({ id: id + '-line', type: 'line', source: id, paint: { 'line-color': c, 'line-width': 3 } }, before);
    } else if (!map.getLayer(id + '-point')) {
      map.addLayer({ id: id + '-point', type: 'circle', source: id, paint: { 'circle-color': c, 'circle-radius': 6, 'circle-stroke-color': '#fff', 'circle-stroke-width': 1.5 } }, before);
    }
    const first = (l.fields || []).find(f => f.type === 'text' || f.type === 'integer' || f.type === 'decimal');
    const dist = ['to-string', ['coalesce', ['get', 'distance'], '']];
    const text = l.plotting_role === 'lines' ? ['concat', ['to-string', ['coalesce', ['get', 'bearing'], '']], ['case', ['==', dist, ''], '', ['concat', '  ', dist, ' m']]]
      : first ? ['to-string', ['coalesce', ['get', first.name], '']] : null;
    if (text && !map.getLayer(id + '-label')) map.addLayer({ id: id + '-label', type: 'symbol', source: id,
      layout: { 'text-field': text, 'text-font': ['Noto Sans Medium'], 'text-size': 12, 'symbol-placement': l.geometry_type === 'line' ? 'line' : 'point', 'text-offset': l.geometry_type === 'point' ? [0, 1.2] : [0, 0] },
      paint: { 'text-color': '#111827', 'text-halo-color': '#fff', 'text-halo-width': 1.5 } });
    [id + '-fill', id + '-line', id + '-point'].forEach(lid => {
      if (!map.getLayer(lid) || map._flWired?.[lid]) return;
      map._flWired = map._flWired || {}; map._flWired[lid] = true;
      map.on('click', lid, ev => { if (!tool && ev.features[0]) flPopup(ev.features[0], ev.lngLat); });
      map.on('mouseenter', lid, () => { if (!tool) map.getCanvas().style.cursor = 'pointer'; });
      map.on('mouseleave', lid, () => { if (!tool) map.getCanvas().style.cursor = ''; });
    });
    if (l.representation) repApply(l);
  }
  function flRemoveMapLayer(l) {
    const id = flKey(l);
    if (mapReady) repRemove(l);
    ['-label', '-point', '-line', '-fill'].forEach(s => { if (map.getLayer(id + s)) map.removeLayer(id + s); });
    if (map.getSource(id)) map.removeSource(id);
  }
  function flPltGroup(p) {
    let g = GROUPS.find(x => x.id === 'plt-' + p.id);
    if (!g) { g = { id: 'plt-' + p.id, name: p.alias || p.name, on: true, open: true, keys: [], plt: p, empty: 'Its layers could not be loaded.' }; GROUPS.unshift(g); }
    g.name = p.alias || p.name; g.plt = p;
    return g;
  }
  function flEntry(l) {
    const k = flKey(l), kind = FL_KIND[l.geometry_type], par = flParent(l);
    ent({ key: k, name: par ? FL_ROLE_TOC[l.plotting_role] : l.alias || l.name, kind, sw: [l.color || '#7c3aed', kind], group: par ? 'plt-' + par.id : 'feat', fl: l,
      ids: [k + '-fill', k + '-line', k + '-point', ...repIds(l)], labels: [k + '-label'],
      meta: () => `${({ point: 'Point', line: 'Line', polygon: 'Polygon' })[l.geometry_type]} layer${l.representation ? ' · representation: ' + l.representation.name : ''} · ${l.features.features.length} shape${l.features.features.length === 1 ? '' : 's'} · ${l.fields.length} field${l.fields.length === 1 ? '' : 's'}`
        + (l.local ? ` · ${l.local === 'gdb' ? 'in ' + (l.gdb || l.name) + '.gdb' : 'Shapefile'} on this computer${flLocText(l)}${l.unsaved ? ' · NOT SAVED to the file yet' : ''}` : '')
        + (l.geodatabase && !par ? ` · in ${l.geodatabase}${l.feature_dataset ? ' › ' + l.feature_dataset : ''} (KLAES server)` : '')
        + (l.portal && !FL_PORTAL ? ` · from KN-MLPP-SG: ${l.created_by_name || ''}` : ''),
      feats: () => l.features.features.map(f => ({ ...f, properties: Object.fromEntries(Object.entries(f.properties).filter(([p]) => !p.startsWith('_'))) })) });
    if (groupOf(k)) return;
    let g = par ? flPltGroup(par) : GROUPS.find(x => x.id === 'feat');
    if (!g) { g = { id: 'feat', name: 'Feature layers', on: true, open: true, keys: [], empty: 'None yet. Use Create Feature on the map tools.' }; GROUPS.unshift(g); }
    if (!g.keys.includes(k)) g.keys.push(k);
  }
  // A plotting layer's three layers from the server (new, renamed, recoloured or with new shapes).
  function flApplyParts(parts) {
    (parts || []).forEach(np => {
      const l = FL.find(x => x.id === np.id);
      if (l) { const recolour = l.color !== np.color; if (recolour) flRemoveMapLayer(l); Object.assign(l, np); flAddMapLayer(l); if (ENTRY[flKey(l)]) { ENTRY[flKey(l)].sw = [l.color, FL_KIND[l.geometry_type]]; applyVis(ENTRY[flKey(l)]); } }
      else { FL.push(np); flAddMapLayer(np); flEntry(np); applyVis(ENTRY[flKey(np)]); }
    });
    applyOrder(); renderToc(); flTargetUi(); flPlotUi();
  }
  function flRefreshLayer(l) {
    if (mapReady && map.getSource(flKey(l))) map.getSource(flKey(l)).setData(flData(l));
    renderToc(); flTargetUi();
    if (ATTR && ATTR.e.fl === l && !attrEl.hidden) openAttr(ATTR.e);   // an open table shows the change
  }
  async function flInit() {
    if (!FL_URL) return;
    flToolbar();
    try {
      const j = await flFetch(FL_URL);
      (j.layers || []).forEach(l => { if (l.geometry_type === 'plotting') { FLP.push(l); flPltGroup(l); } });
      (j.layers || []).forEach(l => { if (l.geometry_type === 'plotting') return; FL.push(l); flAddMapLayer(l); flEntry(l); applyVis(ENTRY[flKey(l)]); });
      const local = flLocalLoad();
      local.forEach(l => { if (l.geometry_type === 'plotting') { FLP.push(l); flPltGroup(l); } });
      local.forEach(l => { if (l.geometry_type === 'plotting') return; FL.push(l); flAddMapLayer(l); flEntry(l); applyVis(ENTRY[flKey(l)]); });
      if (!GROUPS.find(x => x.id === 'feat')) GROUPS.unshift({ id: 'feat', name: 'Feature layers', on: true, open: true, keys: [], empty: 'None yet. Use Create Feature on the map tools.' });
      applyOrder(); renderToc(); flTargetUi(); flPlotUi();
    } catch (e) { topMsg('Feature layers could not be loaded: ' + e.message); }
    msInit();
  }

  /* --- Create Feature button, and the "Draw into" choice for the Point / Line / Polygon tools --- */
  function flToolbar() {
    const tb = $('tools');
    if (tb && !$('flCreate')) {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'mb'; b.id = 'spc-flCreate'; b.title = 'Create Feature: a new point, line or polygon layer with its own attribute fields';
      b.setAttribute('aria-label', 'Create Feature'); b.innerHTML = '<i class="fas fa-shapes"></i>';
      const sel = tb.querySelector('[data-tool="select"]');
      tb.insertBefore(b, sel ? sel : tb.firstChild.nextSibling);
      b.onclick = () => flEditor(null);
      // Domains on the toolbar (Kunle, 2026-11-23: "the Domain and Subtype tool is not showing here"), beside Create
      // Feature; each field also has its own Domain in front of it (Properties… → Fields).
      const dbn = document.createElement('button');
      dbn.type = 'button'; dbn.className = 'mb'; dbn.id = 'spc-flDomains'; dbn.title = 'Domains: drop-down lists for fields (create, import, view, edit)';
      dbn.setAttribute('aria-label', 'Domains'); dbn.innerHTML = '<i class="fas fa-list-ul"></i>';
      b.after(dbn);
      dbn.onclick = () => flDomainManager();
    }
    if (!$('flTarget')) {
      const t = document.createElement('div'); t.className = 'spc-fl-target'; t.id = 'spc-flTarget'; t.hidden = true;
      t.innerHTML = '<i class="fas fa-layer-group"></i> Draw into <select id="spc-flTargetSel" aria-label="Layer to draw into"></select>';
      $('map').appendChild(t);
      $('flTargetSel').onchange = () => { const type = $('flTarget').dataset.type; if (!type) return;
        if ($('flTargetSel').value === '+new') { flTargetUi(); flEditor(null, { type }); return; }
        FL_TARGET[type] = $('flTargetSel').value; };
    }
  }
  function flTargetUi() {
    const box = $('flTarget'); if (!box) return;
    const type = tool === 'polygon' ? 'polygon' : tool === 'line' ? 'line' : tool === 'point' ? 'point' : null;
    if (!type) { box.hidden = true; return; }
    const ls = FL.filter(l => l.geometry_type === type), plan = type === 'polygon' && !!root.closest('form');
    if (FL_TARGET[type] && FL_TARGET[type] !== 'plan' && !ls.some(l => String(l.id) === String(FL_TARGET[type]))) FL_TARGET[type] = '';
    if (FL_TARGET[type] === 'plan' && !plan) FL_TARGET[type] = '';
    $('flTargetSel').innerHTML = (FL_TARGET[type] ? '' : '<option value="" selected disabled>Choose the layer…</option>')
      + (plan ? `<option value="plan" ${FL_TARGET[type] === 'plan' ? 'selected' : ''}>This plan: the plot, digitized</option>` : '')
      + ls.map(l => `<option value="${l.id}" ${String(l.id) === String(FL_TARGET[type]) ? 'selected' : ''}>${esc(flName(l))}</option>`).join('')
      + '<option value="+new">+ New layer…</option>';
    box.dataset.type = type; box.hidden = false;
  }
  // Which layer a new point / line / polygon goes into: asked when the tool is picked and nothing is chosen yet.
  function flAskTarget(type, after) {
    if (!FL_URL) return;
    const ls = FL.filter(l => l.geometry_type === type), plan = type === 'polygon' && !!root.closest('form');
    const cur = FL_TARGET[type];
    if (!after && (cur === 'plan' ? plan : ls.some(l => String(l.id) === String(cur)))) return;
    const T = { point: 'point', line: 'line', polygon: 'polygon' }[type];
    const opt = (v, t, sub, on) => `<label style="display:flex;gap:10px;align-items:flex-start;padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;cursor:pointer">
        <input type="radio" name="spc_fl_tgt" value="${esc(v)}" ${on ? 'checked' : ''} style="margin-top:3px"><span><b>${esc(t)}</b>${sub ? `<br><small style="color:#64748b">${esc(sub)}</small>` : ''}</span></label>`;
    const where = l => l.local ? (l.local === 'gdb' ? 'in ' + (l.gdb || l.name) + '.gdb on this computer' : 'Shapefile on this computer') : l.portal && !FL_PORTAL ? 'KN-MLPP-SG' : 'KLAES server';
    const d = flDialog(`<i class="fas fa-layer-group" style="color:#1d4ed8"></i> Which ${T} layer?`,
      `<p class="spc-fl-note" style="margin:0">A ${T} feature goes into a ${T} layer (feature class). Choose one, or make a new one: it is added to the Layers panel under Feature layers.</p>
       <div style="display:grid;gap:6px;max-height:320px;overflow:auto">
         ${plan ? opt('plan', 'This plan: the plot, digitized', 'The plot drawn by hand (when the beacons are not typed in); goes in with the plan.', cur === 'plan') : ''}
         ${ls.map((l, i) => opt(String(l.id), flName(l), `${where(l)} · ${l.features.features.length} shape(s)`, String(l.id) === String(cur) || (!cur && !plan && i === 0))).join('')}
         ${!ls.length && !plan ? `<p class="spc-fl-note" style="margin:0">There is no ${T} layer yet: create one.</p>` : ''}
       </div>`,
      `<span><button type="button" data-new><i class="fas fa-plus"></i> Create a new ${T} layer…</button></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save ${ls.length || plan ? '' : 'disabled'}><i class="fas fa-check"></i> Draw into it</button></span>`, true);
    let chosen = false;
    d._onClose = () => { if (!chosen && !FL_TARGET[type] && tool === type) setTool(type); };   // closed without a layer: the tool is put down
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-new]').onclick = () => { chosen = true; d.close(); flEditor(null, { type }); };
    d.querySelector('[data-save]').onclick = () => {
      const v = (d.querySelector('[name=spc_fl_tgt]:checked') || {}).value; if (!v) { d.err('Choose a layer.'); return; }
      FL_TARGET[type] = v; chosen = true; d.close(); flTargetUi(); if (after) after();
    };
  }

  /* --- a finished shape goes into the chosen layer: its attribute form opens first --- */
  function flTake(type, coords) {
    if (!FL_URL) return false;
    const t = type === 'road' ? null : type, lid = t ? FL_TARGET[t] : '';
    if (!t || lid === 'plan') return false;   // the access road and the plan's digitized plot stay with the plan
    const l = lid && FL.find(x => String(x.id) === String(lid));
    if (!l) { flAskTarget(t, () => flTake(type, coords)); return true; }
    const geometry = t === 'point' ? { type: 'Point', coordinates: coords[0] } : t === 'line' ? { type: 'LineString', coordinates: coords } : { type: 'Polygon', coordinates: [[...coords, coords[0]]] };
    flAttrForm(l, null, geometry);
    return true;
  }
  const flImgVal = (l, f) => (l.fields || []).filter(d => d.type === 'image');
  function flAttrForm(l, feature, geometry) {
    const fields = l.fields || [];
    // Subtypes (2026-11-23): the subtype field is a drop-down of the subtype descriptions; each other field takes the
    // chosen subtype's domain (else its own); a new shape starts with the default subtype and its default values.
    const STY = l.subtypes && l.subtypes.field ? l.subtypes : null;
    const subOf = c => STY ? STY.items.find(it => String(it.code) === String(c)) : null;
    const cur = { ...(feature ? feature.properties : {}) };
    let stCode = STY ? (cur[STY.field] ?? STY.default) : null;
    const applyDefaults = () => { const st = subOf(stCode); if (!st) return; Object.entries(st.defaults || {}).forEach(([n, v]) => { if (cur[n] === undefined || cur[n] === null || cur[n] === '') cur[n] = v; }); };
    if (STY && !feature) { cur[STY.field] = stCode; applyDefaults(); }
    // Then each field's own Default Value (Kunle, 2026-11-23).
    if (!feature) fields.forEach(f => { if (f.default !== undefined && f.default !== null && f.default !== '' && (cur[f.name] === undefined || cur[f.name] === null || cur[f.name] === '')) cur[f.name] = f.default; });
    const eff = () => fields.map(f => {
      if (!STY) return f;
      if (f.name === STY.field) return { ...f, domain: { name: 'Subtypes', kind: 'coded', values: STY.items.map(it => String(it.code)), descriptions: STY.items.map(it => it.description) } };
      const sd = (subOf(stCode) || {}).domains; return sd && sd[f.name] ? { ...f, domain: sd[f.name] } : f;
    });
    // Laid out as ArcMap's Attributes window (Kunle's sample, 2026-11-23): a grid of field name | value, one field per
    // line, OID and the shape's length / area read-only, and the clicked field's type and length in a box underneath.
    const ctl = (d, id) => {
      const v = cur[d.name], nm = esc(d.name);
      if (d.type === 'boolean') return `<input type="checkbox" id="${id}" data-v="${nm}" ${v === true || v === 1 || v === '1' ? 'checked' : ''}>`;
      if (d.type === 'image') return `<input type="file" id="${id}" accept="image/jpeg,image/png,image/webp" data-file="${nm}">${v ? `<span class="spc-fl-note"><a href="${esc(v)}" target="_blank" rel="noopener">Current picture</a> · <label style="display:inline-flex;gap:4px;font-weight:500"><input type="checkbox" data-clear="${nm}"> remove it</label></span>` : ''}`;
      // A list whose values did not come with the layer (too long to send, or a layer kept on this computer): the
      // drop-down asks KLAES for them, searching as you type.
      const dm = d.domain, noVals = dm && ['table', 'saved'].includes(dm.kind) && (dm.remote || !(dm.values || []).length);
      if (noVals) {
        const key = dm.kind === 'saved' ? 'domain:' + dm.id : 'list:' + dm.source;
        return `<select id="${id}" data-v="${nm}" data-fl-dom="${esc(key)}" data-remote="${dm.remote ? 1 : 0}"><option value="">Choose…</option>${v ? `<option value="${esc(v)}" selected>${esc(v)}</option>` : ''}</select>`;
      }
      if (dm && Array.isArray(dm.values) && dm.values.length) {
        const ds = dm.descriptions || [];
        const opts = dm.values.map((x, k) => `<option value="${esc(x)}" ${String(v ?? '') === String(x) ? 'selected' : ''}>${esc(ds[k] && ds[k] !== x ? `${ds[k]} (${x})` : x)}</option>`).join('');
        return `<select id="${id}" data-v="${nm}" ${dm.values.length > 30 ? 'data-fl-search' : ''}><option value="">Choose…</option>${opts}</select>`;
      }
      const type = d.type === 'date' ? 'date' : d.type === 'integer' || d.type === 'decimal' ? 'number' : 'text';
      const extra = d.type === 'integer' ? 'step="1"' : d.type === 'decimal' ? 'step="any"' : `maxlength="${d.length || 255}"`;
      return `<input type="${type}" id="${id}" ${extra} data-v="${nm}" value="${esc(v ?? '')}">`;
    };
    // The shape's length (a line; a polygon's perimeter) and area, in metres in the system chosen on the card.
    const g = geometry || (feature && (l.features.features.find(x => x.id === feature.properties._fid) || feature).geometry);
    const code = gridCode(), ring = g && g.type !== 'Point' ? (g.type === 'Polygon' ? g.coordinates[0] : g.coordinates).map(c => toXY(code, c[0], c[1])) : [];
    const len = ring.slice(1).reduce((t, q, i) => t + Math.hypot(q[0] - ring[i][0], q[1] - ring[i][1]), 0);
    const area = g && g.type === 'Polygon' ? Math.abs(ring.reduce((t, q, i) => t + (i ? ring[i - 1][0] * q[1] - q[0] * ring[i - 1][1] : 0), 0)) / 2 : null;
    const oid = feature ? feature.properties._fid : '(new)';
    const info = d => `<b>${esc(d.alias || d.name)}</b>${d.alias && d.alias !== d.name ? ` <span class="spc-fl-note">(${esc(d.name)})</span>` : ''}<br>${esc(FL_TYPES[d.type][0])}${d.length ? ` (Length = ${d.length})` : ''}<br>Null values allowed${d.default !== undefined && d.default !== null && d.default !== '' ? `<br>Default value: ${esc(d.type === 'boolean' ? (d.default ? 'Yes' : 'No') : String(d.default))}` : ''}${STY && d.name === STY.field ? '<br>Subtype field' : d.domain ? `<br>Domain: ${esc(d.domain.name || flDomLabel(d.domain))}` : ''}`;
    const rowsHtml = () => eff().map((d, i) => `<tr data-fi="${i}"><th><label for="spc-at-${i}">${esc(d.alias || d.name)}</label></th><td>${ctl(d, 'spc-at-' + i)}</td></tr>`).join('');
    const body = `<div class="spc-fl-at-h"><i class="fas fa-layer-group" style="color:${esc(l.color)}"></i> <b>${esc(flName(l))}</b> <span class="spc-fl-note">› ${esc(String(oid))}</span></div>
      <div class="spc-fl-at"><table class="spc-fl-pg"><tbody>
        <tr class="ro"><th>OID</th><td>${esc(String(oid))}</td></tr></tbody><tbody data-at-rows>${rowsHtml()}</tbody><tbody>
        ${g && g.type !== 'Point' ? `<tr class="ro"><th>Shape_Length</th><td>${len.toFixed(6)}</td></tr>` : ''}
        ${area !== null ? `<tr class="ro"><th>Shape_Area</th><td>${area.toFixed(6)}</td></tr>` : ''}
      </tbody></table></div>
      <div class="spc-fl-pg-info" data-at-info>${fields.length ? info(eff()[0]) : 'This layer has no fields: Save keeps the shape only.'}</div>`;
    const d = flDialog(`<i class="fas fa-table-list" style="color:${esc(l.color)}"></i> Attributes`, body,
      `<button type="button" data-cancel>${feature ? 'Cancel' : 'Cancel (discard the shape)'}</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Save</button>`, true);
    d.querySelector('[data-cancel]').onclick = d.close;
    const readInputs = () => d.querySelectorAll('[data-v]').forEach(i => { cur[i.dataset.v] = i.type === 'checkbox' ? i.checked : i.value; });
    // The rows' wiring: the clicked field's description underneath (as in ArcMap), searchable lists, and the subtype.
    const wireRows = () => {
      d.querySelectorAll('tr[data-fi]').forEach(tr => {
        const show = () => { d.querySelectorAll('tr.on').forEach(x => x.classList.remove('on')); tr.classList.add('on'); d.querySelector('[data-at-info]').innerHTML = info(eff()[+tr.dataset.fi]); };
        tr.addEventListener('focusin', show); tr.addEventListener('click', show);
      });
      // A long list (streets, TP numbers ...) can be searched by typing.
      d.querySelectorAll('select[data-fl-search]').forEach(sel => { try { jq(sel).select2({ width: '100%', placeholder: 'Choose…', allowClear: true, dropdownParent: jq(d.querySelector('.spc-fl-dlg')) }); } catch (_) {} });
      // A list not sent with the layer: KLAES is asked (a long one searched on the server, a short one filtered here).
      d.querySelectorAll('select[data-fl-dom]').forEach(sel => { try {
        const key = sel.dataset.flDom, remote = sel.dataset.remote === '1';
        jq(sel).select2({ width: '100%', placeholder: remote ? 'Type part of the number…' : 'Choose…', allowClear: true, minimumInputLength: 0,
          dropdownParent: jq(d.querySelector('.spc-fl-dlg')),
          ajax: { url: FL_DOM_URL + '/values', dataType: 'json', delay: 250, cache: true,
            data: q => key.startsWith('domain:') ? { domain: key.slice(7) } : { list: key.slice(5), q: q.term || '', limit: 50 },
            processResults: (r, q) => { const t = (q.term || '').toLowerCase(), ds = r.descriptions || [];
              let out = (r.values || []).map((x, k) => ({ id: x, text: ds[k] && ds[k] !== x ? `${ds[k]} (${x})` : x }));
              if (!r.remote && t) out = out.filter(o => o.text.toLowerCase().includes(t));
              return { results: out.slice(0, 200) }; } } })
          .on('select2:open', () => setTimeout(() => { const f = document.querySelector('.select2-container--open .select2-search__field'); if (f) f.focus(); }, 0));
      } catch (_) {} });
      // Choosing another subtype: its domains apply, and its default values fill the blank fields.
      const ss = STY && d.querySelector(`[data-v="${CSS.escape(STY.field)}"]`);
      if (ss) jq(ss).off('change.st').on('change.st', () => { readInputs(); stCode = ss.value === '' ? STY.default : ss.value; cur[STY.field] = stCode; applyDefaults();
        d.querySelectorAll('select[data-fl-search], select[data-fl-dom]').forEach(x => { try { jq(x).select2('destroy'); } catch (_) {} });
        d.querySelector('[data-at-rows]').innerHTML = rowsHtml(); wireRows(); });
    };
    wireRows();
    const first = d.querySelector('input'); if (first) first.focus();
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; btn.disabled = true; d.err('');
      const values = {};
      d.querySelectorAll('[data-v]').forEach(i => { values[i.dataset.v] = i.type === 'checkbox' ? i.checked : i.value; });
      d.querySelectorAll('[data-clear]').forEach(i => { if (i.checked) values[i.dataset.clear + '__clear'] = 1; });
      const files = [...d.querySelectorAll('[data-file]')].filter(i => i.files && i.files[0]);
      if (l.local) {
        // A layer on this computer: the shape is kept here, and in the file at the next Save to this computer.
        const arr = l.features.features, fid = feature ? feature.properties._fid : Date.now();   // a number: the map drops text ids
        const f = { type: 'Feature', id: fid, geometry: feature ? (arr.find(x => x.id === fid) || feature).geometry : geometry, properties: { ...values, _fid: fid, _layer: l.id, _mine: true, _by: 'this computer', _at: new Date().toLocaleString('en-GB') } };
        const i = arr.findIndex(x => x.id === fid); if (i >= 0) arr[i] = f; else arr.push(f);
        l.unsaved = true; flLocalKeep(); flRefreshLayer(l); d.close();
        topMsg(`${flName(l)}: ${feature ? 'details saved' : 'shape added'} on this computer. Use Save to this computer (layer menu) to write the file.`);
        return;
      }
      const base = FL_URL.replace(/\/feature-layers$/, '');
      const url = feature ? `${base}/layer-features/${feature.properties._fid}` : `${FL_URL}/${l.id}/features`;
      try {
        let j;
        if (files.length) {
          const fd = new FormData();
          fd.append('values', JSON.stringify(values));
          if (geometry) fd.append('geometry', JSON.stringify(geometry));
          if (FL_PLAN) fd.append('plan', FL_PLAN);
          files.forEach(i => fd.append(`files[${i.dataset.file}]`, i.files[0]));
          j = await flFetch(url, { method: 'POST', body: fd });
        } else {
          j = await flFetch(url, { method: 'POST', json: Object.assign({ values }, geometry ? { geometry } : {}, FL_PLAN ? { plan: FL_PLAN } : {}) });
        }
        const arr = l.features.features, i = arr.findIndex(x => x.id === j.feature.id);
        if (i >= 0) arr[i] = j.feature; else arr.push(j.feature);
        flRefreshLayer(l); d.close();
        topMsg(`${flName(l)}: ${feature ? 'details saved' : 'shape saved'}.`);
      } catch (e) { d.err(e.message); btn.disabled = false; }
    };
  }
  function flPopup(f, at) {
    const l = FL.find(x => String(x.id) === String(f.properties._layer)); if (!l) return;
    const full = l.features.features.find(x => x.id === f.properties._fid) || f, p = full.properties;
    const cell = d => { const v = p[d.name]; if (v === null || v === undefined || v === '') return '—';
      if (d.type === 'image') return `<a href="${esc(v)}" target="_blank" rel="noopener"><img src="${esc(v)}" alt="${esc(d.alias || d.name)}"></a>`;
      if (d.type === 'boolean') return v ? 'Yes' : 'No';
      const it = l.subtypes && l.subtypes.field === d.name ? (l.subtypes.items || []).find(x => String(x.code) === String(v)) : null;
      return it ? `${esc(it.description)} <span class="spc-fl-note">(${esc(v)})</span>` : esc(v); };
    const html = `<div class="spc-fl-pop" data-column-picker="off"><b>${esc(flName(l))}</b><table>${(l.fields || []).map(d => `<tr><td>${esc(d.alias || d.name)}</td><td>${cell(d)}</td></tr>`).join('')}</table>`
      + `<div class="spc-fl-note">${esc(p._by || '')}${p._at ? ' · ' + esc(p._at) : ''}</div>`
      + `<div class="acts"><button type="button" data-fl-edit>Edit</button>${p._mine || l.local ? `<button type="button" data-fl-del style="color:#b91c1c" ${EDITING.has(flKey(l)) ? '' : 'disabled title="Start editing this layer first (Editor on the toolbar)"'}>Delete</button>` : ''}</div></div>`;
    const pop = new maplibregl.Popup({ maxWidth: '300px' }).setLngLat(at).setHTML(html).addTo(map);
    const el = pop.getElement();
    el.querySelector('[data-fl-edit]').onclick = () => { pop.remove(); flAttrForm(l, full, null); };
    const del = el.querySelector('[data-fl-del]');
    if (del) del.onclick = () => { pop.remove(); flDeleteFeature(l, p._fid); };
  }
  function flDeleteFeature(l, fid) {
    if (!EDITING.has(flKey(l))) { topMsg(`Start editing ${flName(l)} first (Editor on the toolbar, or the layer's menu).`); return; }
    // Its properties first (Kunle, 2026-11-23): what is about to go.
    const f = l.features.features.find(x => x.id === fid || x.properties._fid === fid), pr = f ? f.properties : {};
    const m = f ? flMeasure(f.geometry) : { len: null, area: null };
    const props = `<table class="spc-fl-t"><tbody><tr><td><b>OID</b></td><td>${esc(fid)}</td></tr>${(l.fields || []).map(dd => `<tr><td><b>${esc(dd.alias || dd.name)}</b></td><td>${esc(pr[dd.name] ?? '')}</td></tr>`).join('')}
      ${m.len !== null ? `<tr><td><b>Shape_Length</b></td><td>${fmt(m.len, 2)} m</td></tr>` : ''}${m.area !== null ? `<tr><td><b>Shape_Area</b></td><td>${fmt(m.area, 2)} m²</td></tr>` : ''}</tbody></table>`;
    const d = flDialog('<i class="fas fa-trash-can" style="color:#dc2626"></i> Delete this shape?', `${props}<p style="margin:8px 0 0">The shape and its details leave <b>${esc(flName(l))}</b>.${l.local ? '' : ' It is kept in the records (not erased).'}</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go>Delete</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-go]').onclick = async () => {
      try { if (!l.local) await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${fid}`, { method: 'DELETE' });
        l.features.features = l.features.features.filter(x => x.id !== fid); flRefreshLayer(l);
        if (l.local) { l.unsaved = true; flLocalKeep(); }
        if (selected && selected.set === 'f' && selected.id === fid) selectShape(null);
        d.close(); topMsg('Shape deleted.'); }
      catch (e) { d.err(e.message); }
    };
  }

  /* --- Create Feature / a layer's Properties…: General and Fields --- */
  /* --- Domains (user, 2026-11-23): drop-down lists for fields, like ArcGIS domains ---
   | Three ways: use a lookup list KLAES already holds (LGAs, districts, streets, file number prefixes, titles, TP
   | numbers ...: linked, read each time), create a domain by typing its values, or import one from a TXT / CSV file.
   | Created and imported domains are saved for everyone (FeatureDomainController) and reused on any layer. The
   | Domains tool on the map toolbar lists and manages them; each field's Domain button (and the table's Create /
   | import domain) picks one for a field. */
  const FL_DOM_URL = FL_URL.replace(/feature-layers$/, 'feature-domains');
  const flDomLabel = dm => !dm ? 'Domain' : (dm.kind === 'table' ? 'List: ' : '') + (dm.name || 'Domain');
  let FL_DOM_CAT = null;
  function flDomCatalog(fresh) {
    if (fresh || !FL_DOM_CAT) FL_DOM_CAT = flFetch(FL_DOM_URL).catch(e => { FL_DOM_CAT = null; throw e; });
    return FL_DOM_CAT;
  }
  // <option>s of every domain: the saved ones, then the KLAES lists by group. Value "s:<id>" or "t:<key>".
  function flDomOptions(cat, current) {
    const sel = v => current && v === (current.kind === 'saved' ? 's:' + current.id : current.kind === 'table' ? 't:' + current.source : '') ? 'selected' : '';
    const groups = {};
    cat.lists.forEach(x => { (groups[x.group] = groups[x.group] || []).push(x); });
    return (cat.domains.length ? `<optgroup label="Domains created on the maps">${cat.domains.map(x => `<option value="s:${x.id}" ${sel('s:' + x.id)}>${esc(x.name)}</option>`).join('')}</optgroup>` : '')
      + Object.entries(groups).map(([g, xs]) => `<optgroup label="KLAES lookup lists · ${esc(g)}">${xs.map(x => `<option value="t:${esc(x.key)}" ${sel('t:' + x.key)}>${esc(x.label)}</option>`).join('')}</optgroup>`).join('');
  }
  const flDomFromValue = (cat, v) => {
    if (!v) return null;
    if (v.startsWith('s:')) { const d = cat.domains.find(x => String(x.id) === v.slice(2)); return d ? { name: d.name, kind: 'saved', id: d.id, field_type: d.field_type || 'text' } : null; }
    const t = cat.lists.find(x => x.key === v.slice(2)); return t ? { name: t.label, kind: 'table', source: t.key } : null;
  };

  // A TXT (one value per line) or CSV / TSV file (comma, semicolon or tab; quoted values kept whole) as rows.
  function flParseTable(text) {
    text = text.replace(/^﻿/, '');
    const first = text.split(/\r\n|\r|\n/, 1)[0] || '';
    const sep = ['\t', ';', ','].map(c => [c, first.split(c).length]).sort((a, b) => b[1] - a[1])[0];
    const delim = sep[1] > 1 ? sep[0] : null, out = [];
    let row = [], cell = '', q = false;
    for (let k = 0; k < text.length; k++) {
      const ch = text[k];
      if (q) { if (ch === '"') { if (text[k + 1] === '"') { cell += '"'; k++; } else q = false; } else cell += ch; continue; }
      if (ch === '"' && cell === '') q = true;
      else if (delim && ch === delim) { row.push(cell); cell = ''; }
      else if (ch === '\n' || ch === '\r') { if (ch === '\r' && text[k + 1] === '\n') k++; row.push(cell); out.push(row); row = []; cell = ''; }
      else cell += ch;
    }
    if (cell !== '' || row.length) { row.push(cell); out.push(row); }
    return out.filter(r => r.some(c => c.trim() !== ''));
  }

  // A domain's values (KLAES list or saved domain): search them and tick the ones wanted (user, 2026-11-23: "I
  // thought they will be selectable"). The ticked values become a new domain (saved for everyone); onSaved(domain)
  // then gets it, e.g. to give it to a field.
  async function flDomView(q, title, onSaved) {
    const v = flDialog(`<i class="fas fa-list-ul" style="color:#1d4ed8"></i> ${esc(title)}`, '<p class="spc-fl-note" style="margin:0">Loading…</p>',
      `<span class="spc-fl-note" data-nsel></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Close</button><button type="button" class="ok" data-mk disabled><i class="fas fa-plus"></i> Create a domain from the selected</button></span>`);
    v.querySelector('[data-cancel]').onclick = v.close;
    if (FL_PORTAL) v.querySelector('[data-mk]').hidden = true;   // the portal cannot save domains
    try {
      const j = await flFetch(FL_DOM_URL + '/values?' + q);
      const b = v.querySelector('.spc-fl-b'), picked = new Set();
      b.innerHTML = `<input type="text" data-q placeholder="Search…${j.remote ? ' (type part of a number)' : ''}" style="border:1.5px solid #d1d5db;border-radius:7px;padding:7px 9px;width:100%">
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center"><button type="button" class="spc-fl-add" style="padding:5px 10px;font-size:12px" data-all><i class="fas fa-check-double"></i> Select all shown</button>
          <button type="button" class="spc-fl-add" style="padding:5px 10px;font-size:12px" data-none><i class="fas fa-xmark"></i> Clear selection</button>
          <span class="spc-fl-note" data-shown></span></div>
        <div data-list style="max-height:50vh;overflow:auto;border:1px solid #e5e7eb;border-radius:8px;font-size:13px"></div><div class="spc-fl-err" data-err hidden></div>`;
      const list = b.querySelector('[data-list]');
      const desc = new Map((j.descriptions || []).map((x, k) => [j.values[k], x]));
      let hits = j.values;
      const sync = () => {
        v.querySelector('[data-nsel]').textContent = picked.size ? `${picked.size.toLocaleString()} selected` : 'Tick the values you want';
        v.querySelector('[data-mk]').disabled = !picked.size;
      };
      const draw = () => {
        const t = b.querySelector('[data-q]').value.trim().toLowerCase();
        hits = j.remote || !t ? j.values : j.values.filter(x => x.toLowerCase().includes(t) || (desc.get(x) || '').toLowerCase().includes(t));
        list.innerHTML = hits.slice(0, 2000).map((x, k) => `<label style="display:flex;gap:8px;align-items:center;padding:5px 10px;border-bottom:1px solid #f3f4f6;font-weight:500;cursor:pointer">
            <input type="checkbox" data-k="${k}" ${picked.has(x) ? 'checked' : ''}><span style="color:#9ca3af;min-width:34px;text-align:right">${k + 1}</span><span style="font-family:ui-monospace,Consolas,monospace">${esc(x)}</span>${desc.get(x) ? `<span style="color:#6b7280">· ${esc(desc.get(x))}</span>` : ''}</label>`).join('')
          + (hits.length > 2000 ? `<div class="spc-fl-note" style="padding:6px 10px">… ${(hits.length - 2000).toLocaleString()} more: search to narrow</div>` : '') || '<div class="spc-fl-note" style="padding:8px 10px">None match.</div>';
        b.querySelector('[data-shown]').textContent = j.remote && hits.length >= 200 ? 'Type more to narrow the list' : '';
        list.querySelectorAll('[data-k]').forEach(c => c.onchange = () => { const x = hits[+c.dataset.k]; c.checked ? picked.add(x) : picked.delete(x); sync(); });
        sync();
      };
      let timer = null, seq = 0;
      b.querySelector('[data-q]').oninput = !j.remote ? draw : () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
          const my = ++seq;
          try { const r = await flFetch(FL_DOM_URL + '/values?' + q + '&q=' + encodeURIComponent(b.querySelector('[data-q]').value.trim()));
            if (my === seq) { j.values = r.values; draw(); } } catch (e) { v.err(e.message); }
        }, 250);
      };
      b.querySelector('[data-all]').onclick = () => { hits.forEach(x => picked.add(x)); draw(); };
      b.querySelector('[data-none]').onclick = () => { picked.clear(); draw(); };
      v.querySelector('[data-mk]').onclick = () => {
        const vals = j.remote ? [...picked] : j.values.filter(x => picked.has(x));   // in the list's order (a searched list: as ticked)
        flDomainEditor(null, 'typed', d => { v.close(); if (onSaved) onSaved(d); }, { name: `${title} (selected)`.slice(0, 120), items: vals.map(x => ({ code: x, description: desc.get(x) || '' })) });
      };
      draw();
      b.querySelector('[data-q]').focus();
    } catch (e) { v.err(e.message); }
  }

  /**
   * Create (typed) or import (TXT / CSV) a domain, or change a saved one, laid out as ArcGIS's Domains (Kunle's sample,
   * 2026-11-23): Domain Name and Description, Domain Properties (Field Type, Domain Type = Coded Values, Split / Merge
   * policy), and the Coded Values as lines, each a Code and its Description. Saved for everyone; onSaved(domain) gets
   * {id, name, field_type ...}. prefill: {name, items: [{code, description}]} or {name, values: [...]}.
   */
  function flDomainEditor(d, mode, onSaved, prefill) {
    const imp = mode === 'imported', pre = d || prefill || null;
    const items0 = (pre?.items || (pre?.values || []).map(v => ({ code: v, description: '' })));
    const opt = (list, cur) => list.map(([v, t]) => `<option value="${esc(v)}" ${v === cur ? 'selected' : ''}>${esc(t)}</option>`).join('');
    const cell = 'border:1px solid #d1d5db;padding:0';
    const inp = 'border:0!important;border-radius:0!important;width:100%;padding:6px 8px!important;font-size:13px;background:transparent';
    const ed = flDialog(`<i class="fas fa-${imp ? 'file-import' : 'pen-to-square'}" style="color:#1d4ed8"></i> ${d ? 'Domain · ' + esc(d.name) : imp ? 'Import domain' : 'Create new domain'}`,
      `<table style="width:100%;border-collapse:collapse;font-size:13px">
         <thead><tr style="background:#f3f4f6"><th style="${cell};padding:6px 8px;text-align:left;width:40%">Domain Name <span style="color:#dc2626">*</span></th><th style="${cell};padding:6px 8px;text-align:left">Description</th></tr></thead>
         <tbody><tr><td style="${cell}"><input type="text" data-dn maxlength="120" placeholder="e.g. landUse" value="${esc(pre?.name || '')}" style="${inp}"></td>
           <td style="${cell}"><input type="text" data-dd maxlength="255" placeholder="e.g. Land use classes" value="${esc(d?.description || '')}" style="${inp}"></td></tr></tbody></table>
       <div><div style="font-weight:700;font-size:13px;margin-bottom:4px">Domain Properties:</div>
         <table style="width:100%;border-collapse:collapse;font-size:13px"><tbody>
           <tr><td style="${cell};padding:6px 8px;width:40%;background:#f9fafb">Field Type</td><td style="${cell}"><select data-dft style="${inp}">${opt([['text', 'Text'], ['integer', 'Integer'], ['decimal', 'Decimal']], d?.field_type || 'text')}</select></td></tr>
           <tr><td style="${cell};padding:6px 8px;background:#f9fafb">Domain Type</td><td style="${cell};padding:6px 8px;color:#374151">Coded Values</td></tr>
           <tr><td style="${cell};padding:6px 8px;background:#f9fafb">Split policy</td><td style="${cell}"><select data-dsp style="${inp}">${opt([['Default Value', 'Default Value'], ['Duplicate', 'Duplicate'], ['Geometry Ratio', 'Geometry Ratio']], d?.split_policy || 'Default Value')}</select></td></tr>
           <tr><td style="${cell};padding:6px 8px;background:#f9fafb">Merge policy</td><td style="${cell}"><select data-dmp style="${inp}">${opt([['Default Value', 'Default Value'], ['Sum Values', 'Sum Values'], ['Geometry Weighted', 'Geometry Weighted']], d?.merge_policy || 'Default Value')}</select></td></tr>
         </tbody></table></div>
       <div data-imp ${imp ? '' : 'hidden'} style="display:grid;gap:8px;border:1.5px dashed #93c5fd;border-radius:10px;padding:10px 12px;background:#f8fbff">
         <label style="display:grid;gap:5px">Import a TXT or CSV file<input type="file" accept=".txt,.csv,.tsv,text/plain,text/csv" data-df></label>
         <div data-csv hidden class="spc-fl-g" style="align-items:end"><label>Code column<select data-dc></select></label><label>Description column<select data-dcd></select></label>
           <label style="display:flex;gap:6px;align-items:center;font-weight:600"><input type="checkbox" data-dh checked> First row is column names</label></div>
         <div class="spc-fl-note" data-di>A TXT file: one code per line. A CSV file (e.g. saved from Excel): pick the Code column and, if it has one, the Description column. Thousands of rows come in at once.</div></div>
       <div><div style="display:flex;align-items:center;gap:8px;margin-bottom:4px"><span style="font-weight:700;font-size:13px">Coded Values:</span><span class="spc-fl-note" data-dcount></span>
           ${imp ? '' : '<a href="#" data-toimp style="margin-left:auto;font-size:12px;color:#1d4ed8;font-weight:600"><i class="fas fa-file-import"></i> Import from a file</a>'}</div>
         <div style="max-height:42vh;overflow:auto;border:1px solid #d1d5db">
           <table style="width:100%;border-collapse:collapse;font-size:13px"><thead style="position:sticky;top:0;z-index:1"><tr style="background:#f3f4f6">
             <th style="${cell};padding:6px 4px;width:34px"></th><th style="${cell};padding:6px 8px;text-align:left;width:40%">Code</th><th style="${cell};padding:6px 8px;text-align:left">Description</th><th style="${cell};width:32px"></th></tr></thead>
             <tbody data-rows></tbody></table></div>
         <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap"><button type="button" class="spc-fl-add" data-addrow><i class="fas fa-plus"></i> Add row</button>
           <span class="spc-fl-note" style="align-self:center">Enter moves on; paste lines from Excel (Code, tab, Description) into a Code box to fill many rows.</span></div></div>`,
      `<span></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> ${d ? 'Save changes' : 'Save domain'}</button></span>`);
    const body = ed.querySelector('[data-rows]'), cnt = ed.querySelector('[data-dcount]');
    const renumber = () => { [...body.children].forEach((tr, k) => { tr.firstElementChild.textContent = k + 1; });
      const n = rows().length; cnt.textContent = n ? `${n.toLocaleString()} code(s)` : ''; };
    const rowHtml = (c, dsc) => `<tr><td style="${cell};padding:4px;text-align:center;color:#9ca3af;background:#f9fafb;font-size:11px"></td>
      <td style="${cell}"><input type="text" data-c maxlength="400" value="${esc(c)}" style="${inp};font-family:ui-monospace,Consolas,monospace"></td>
      <td style="${cell}"><input type="text" data-ds maxlength="400" value="${esc(dsc)}" style="${inp}"></td>
      <td style="${cell};text-align:center"><button type="button" data-rmrow title="Delete this row" aria-label="Delete this row" style="border:0;background:none;color:#dc2626;cursor:pointer"><i class="fas fa-xmark"></i></button></td></tr>`;
    const setRows = list => { body.innerHTML = list.map(x => rowHtml(x.code, x.description || '')).join(''); if (!list.length) body.innerHTML = rowHtml('', '') + rowHtml('', '') + rowHtml('', ''); renumber(); };
    const rows = () => [...body.children].map(tr => ({ code: tr.querySelector('[data-c]').value.trim(), description: tr.querySelector('[data-ds]').value.trim() })).filter(x => x.code || x.description);
    const addRow = (after, focus = true) => { const t = document.createElement('tbody'); t.innerHTML = rowHtml('', ''); const tr = t.firstElementChild;
      after ? after.after(tr) : body.appendChild(tr); renumber(); if (focus) tr.querySelector('[data-c]').focus(); return tr; };
    setRows(items0);
    let source = d?.source || (imp ? 'imported' : 'typed'), grid = null;
    // Rows: delete, Enter to move on, and paste of many lines (from Excel: Code <tab> Description) into a Code box.
    body.addEventListener('click', e => { const b = e.target.closest('[data-rmrow]'); if (b) { b.closest('tr').remove(); if (!body.children.length) addRow(null, false); renumber(); } });
    body.addEventListener('input', renumber);
    body.addEventListener('keydown', e => {
      if (e.key !== 'Enter') return; e.preventDefault();
      const tr = e.target.closest('tr');
      if (e.target.matches('[data-c]')) tr.querySelector('[data-ds]').focus();
      else (tr.nextElementSibling ? tr.nextElementSibling.querySelector('[data-c]').focus() : addRow(tr));
    });
    body.addEventListener('paste', e => {
      const text = (e.clipboardData || window.clipboardData)?.getData('text') || '';
      if (!/[\r\n\t]/.test(text.trim())) return;
      e.preventDefault();
      const lines = flParseTable(text).map(r => ({ code: (r[0] || '').trim(), description: (r[1] || '').trim() })).filter(x => x.code || x.description);
      let tr = e.target.closest('tr');
      lines.forEach((x, k) => { if (k > 0 || tr.querySelector('[data-c]').value.trim()) tr = addRow(tr, false); tr.querySelector('[data-c]').value = x.code; tr.querySelector('[data-ds]').value = x.description; });
      renumber();
    });
    ed.querySelector('[data-addrow]').onclick = () => addRow(null);
    const toImp = ed.querySelector('[data-toimp]');
    if (toImp) toImp.onclick = e => { e.preventDefault(); ed.querySelector('[data-imp]').hidden = false; toImp.remove(); };
    const file = ed.querySelector('[data-df]'), colSel = ed.querySelector('[data-dc]'), descSel = ed.querySelector('[data-dcd]'), head = ed.querySelector('[data-dh]');
    const fill = () => {
      if (!grid) return;
      const c = +colSel.value || 0, dc = descSel.value === '' ? -1 : +descSel.value, src = head.checked ? grid.slice(1) : grid, seen = new Set(), list = [];
      src.forEach(r => { const code = (r[c] ?? '').trim(); if (!code || seen.has(code.toLowerCase())) return; seen.add(code.toLowerCase()); list.push({ code, description: dc >= 0 ? (r[dc] ?? '').trim() : '' }); });
      setRows(list); source = 'imported';
      ed.querySelector('[data-di]').textContent = `${list.length.toLocaleString()} code(s) from ${src.length.toLocaleString()} row(s) of the file${src.length > list.length ? ' (blank and repeated ones left out)' : ''}. Check them below, then Save.`;
    };
    file.onchange = async () => {
      const f = file.files && file.files[0]; if (!f) return;
      grid = flParseTable(await f.text());
      const cols = Math.max(1, ...grid.map(r => r.length)), isCsv = /\.(csv|tsv)$/i.test(f.name) || cols > 1;
      ed.querySelector('[data-csv]').hidden = !isCsv; head.checked = isCsv;
      const names = Array.from({ length: cols }, (_, k) => isCsv && grid[0] && (grid[0][k] || '').trim() ? grid[0][k].trim() : 'Column ' + (k + 1));
      colSel.innerHTML = names.map((n, k) => `<option value="${k}">${esc(n)}</option>`).join('');
      descSel.innerHTML = '<option value="">(none: same as the code)</option>' + names.map((n, k) => `<option value="${k}" ${k === 1 ? 'selected' : ''}>${esc(n)}</option>`).join('');
      if (!ed.querySelector('[data-dn]').value.trim()) ed.querySelector('[data-dn]').value = f.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').trim().slice(0, 120);
      fill();
    };
    colSel.onchange = fill; descSel.onchange = fill; head.onchange = fill;
    ed.querySelector('[data-cancel]').onclick = ed.close;
    ed.querySelector('[data-dn]').focus();
    ed.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget, items = rows(); ed.err('');
      if (!ed.querySelector('[data-dn]').value.trim()) { ed.err('Give the domain a name.'); return; }
      if (!items.length) { ed.err(imp ? 'Choose a file, or type the coded values.' : 'Add at least one coded value (a Code and its Description).'); return; }
      const blank = items.findIndex(x => !x.code);
      if (blank >= 0) { ed.err(`Row ${blank + 1}: give the code.`); return; }
      btn.disabled = true;
      try {
        const j = await flFetch(d ? `${FL_DOM_URL}/${d.id}` : FL_DOM_URL, { method: d ? 'PUT' : 'POST',
          json: { name: ed.querySelector('[data-dn]').value.trim(), description: ed.querySelector('[data-dd]').value.trim(), source,
            field_type: ed.querySelector('[data-dft]').value, split_policy: ed.querySelector('[data-dsp]').value, merge_policy: ed.querySelector('[data-dmp]').value, items } });
        await flDomCatalog(true).catch(() => {});
        ed.close(); topMsg(`${j.domain.name}: saved.`);
        if (onSaved) onSaved(j.domain);
      } catch (e) { ed.err(e.message); btn.disabled = false; }
    };
  }

  // Saved domains and KLAES lists: view, edit, delete (from a field's Domain dialog, "Edit or delete saved domains").
  // One drop-down of every domain (Kunle, 2026-11-23: "make this drop down instead of the way the domains are
  // listed"); the chosen one's details and actions show under it.
  function flDomainManager() {
    const m = flDialog('<i class="fas fa-list-ul" style="color:#1d4ed8"></i> Domains (drop-down lists for fields)',
      `<div class="spc-fl-types">
         <button type="button" class="spc-fl-add" data-m-new><i class="fas fa-plus"></i> Create new domain</button>
         <button type="button" class="spc-fl-add" data-m-imp><i class="fas fa-file-import"></i> Import domain (TXT / CSV)</button></div>
       <label>Domain<select data-m-pick aria-label="Domain"><option value="">Loading the domains…</option></select></label>
       <div data-m-info></div>
       <div class="spc-fl-note">A field takes a domain from its own <b>Domain</b> (a layer's Properties… → Fields). KLAES lookup lists are read from their tables each time, so new entries show by themselves.</div>`,
      '<span></span><button type="button" data-cancel>Close</button>', true);
    m.querySelector('[data-cancel]').onclick = m.close;
    const pick = m.querySelector('[data-m-pick]'), info = m.querySelector('[data-m-info]');
    let cat = null;
    const btn = (attr, icon, label) => `<button type="button" class="spc-fl-add" style="padding:5px 9px;font-size:12px" ${attr}><i class="fas ${icon}"></i> ${label}</button>`;
    // The chosen domain: what it is, and View (all), Edit / Delete (a saved one, by its maker or a Super Admin).
    const show = () => {
      m.err('');
      const v = pick.value;
      if (!cat || !v) { info.innerHTML = ''; return; }
      const saved = v.startsWith('s:'), x = saved ? cat.domains.find(y => String(y.id) === v.slice(2)) : cat.lists.find(y => y.key === v.slice(2));
      if (!x) { info.innerHTML = ''; return; }
      const sub = saved
        ? `${({ integer: 'Integer', decimal: 'Decimal' })[x.field_type] || 'Text'} · Coded Values · ${x.source === 'imported' ? 'imported' : 'created'} by ${esc(x.created_by_name || '—')}${x.updated ? ' · ' + esc(x.updated) : ''}${(x.sample || []).length ? ' · ' + esc(x.sample.join(', ')) : ''}`
        : `KLAES lookup list · ${esc(x.group)} · linked to its table`;
      info.innerHTML = `<div class="spc-fl-sec" style="display:grid;gap:8px"><div><div style="font-weight:700">${esc(saved ? x.name : x.label)}${saved && x.description ? ` <span style="font-weight:500;color:#6b7280">· ${esc(x.description)}</span>` : ''}</div>
          <div class="spc-fl-note" style="overflow-wrap:anywhere">${sub}</div></div>
          <div style="display:flex;gap:6px;flex-wrap:wrap">${btn('data-m-view', 'fa-eye', 'View')}${saved && x.can_manage ? btn('data-m-edit', 'fa-pen', 'Edit') + btn('data-m-del style="color:#b91c1c"', 'fa-trash-can', 'Delete') : ''}</div></div>`;
      info.querySelector('[data-m-view]').onclick = () => flDomView(saved ? 'domain=' + x.id : 'list=' + encodeURIComponent(x.key), saved ? x.name : x.label, d => draw(true, 's:' + d.id));
      const ed = info.querySelector('[data-m-edit]');
      if (ed) ed.onclick = async () => {
        try { const j = await flFetch(FL_DOM_URL + '/values?domain=' + x.id);
          flDomainEditor(Object.assign({}, j.domain || x, { items: j.values.map((c, k) => ({ code: c, description: (j.descriptions || [])[k] || '' })) }), x.source, () => draw(true, v)); } catch (e) { m.err(e.message); } };
      const del = info.querySelector('[data-m-del]');
      if (del) del.onclick = () => {
        const c = flDialog('Delete this domain?', `<p style="margin:0"><b>${esc(x.name)}</b> leaves the list. A domain still used by a field cannot be deleted.</p>`,
          '<span></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go>Delete domain</button></span>', true);
        c.querySelector('[data-cancel]').onclick = c.close;
        c.querySelector('[data-go]').onclick = async () => { try { await flFetch(`${FL_DOM_URL}/${x.id}`, { method: 'DELETE' }); c.close(); draw(true, ''); topMsg('Domain deleted.'); } catch (e) { c.err(e.message); } };
      };
    };
    // Every domain in one drop-down (searchable): the saved ones, then the KLAES lists by group.
    const draw = async (fresh, want) => {
      try { cat = await flDomCatalog(fresh); } catch (e) { pick.innerHTML = '<option value="">The domains could not be loaded</option>'; m.err(e.message); return; }
      const keep = want !== undefined ? want : pick.value;
      pick.innerHTML = `<option value="">Choose a domain…</option>${cat.domains.length || FL_PORTAL ? '' : '<optgroup label="Domains created on the maps"><option value="" disabled>None yet: Create new domain or Import above</option></optgroup>'}` + flDomOptions(cat, null);
      pick.value = keep && pick.querySelector(`option[value="${CSS.escape(keep)}"]`) ? keep : '';
      if (jq && jq.fn && jq.fn.select2) {
        try { if (jq(pick).data('select2')) jq(pick).select2('destroy'); } catch (_) { /* not yet */ }
        try { jq(pick).select2({ width: '100%', placeholder: 'Choose a domain…', dropdownParent: jq(m.querySelector('.spc-fl-dlg')) }).off('change.spcm').on('change.spcm', show)
            .off('select2:open.spcm').on('select2:open.spcm', () => setTimeout(() => { const f = m.querySelector('.select2-container--open .select2-search__field'); if (f) f.focus(); }, 0)); } catch (_) { pick.onchange = show; }
      } else pick.onchange = show;
      show();
    };
    if (FL_PORTAL) m.querySelectorAll('[data-m-new], [data-m-imp]').forEach(b => b.remove());
    else m.querySelector('[data-m-new]').onclick = () => flDomainEditor(null, 'typed', d => draw(true, d && d.id ? 's:' + d.id : undefined));
    if (!FL_PORTAL) m.querySelector('[data-m-imp]').onclick = () => flDomainEditor(null, 'imported', d => draw(true, d && d.id ? 's:' + d.id : undefined));
    draw(false);
    return m;
  }
  function flEditor(l, opts = {}) {
    const types = Object.entries(FL_TYPES).filter(([k]) => !(FL_PORTAL && k === 'image')).map(([k, [t]]) => `<option value="${k}">${t}</option>`).join('');
    const isPlt = l && l.geometry_type === 'plotting', role = l && l.plotting_role, par = flParent(l);
    const geo = l ? l.geometry_type : opts.type || 'polygon', hasShapes = l && l.features.features.length;
    // A new layer from New plotting layer stays a plotting layer: Point / Line / Polygon greyed out (user, 2026-11-25).
    const lockType = isPlt || role || hasShapes || (!l && opts.type === 'plotting');
    // The Fields, laid out as in ArcGIS's Feature Class Properties (Kunle, 2026-11-23): Field Name | Data Type, each
    // field's Domain in front of it (never a general domain tool), and the clicked field's Field Properties (Alias,
    // Length, Domain) under the grid. A new field is typed into the empty row at the bottom. In a plotting layer's
    // Points / Lines / Polygon the fields the plotting fills in are locked (name and type); their alias, length and
    // domain can change.
    const domBtn = dm => '<i class="fas fa-list-ul"></i> ' + (dm ? esc(flDomLabel(dm)) : '<span style="color:#9ca3af">None</span>');
    const GEO_NAME = { point: 'Point', line: 'Polyline', polygon: 'Polygon', points: 'Point', lines: 'Polyline' };
    // Default Value (Kunle, 2026-11-23: "a column for default value", between Data Type and Domain): filled in on every
    // new shape, e.g. beacon_type = Beacon. Its box suits the data type; a picture field has none.
    const defCtl = (type, v, keep) => {
      const val = v === undefined || v === null ? '' : String(v);
      if (keep) return `<input type="text" data-fdef disabled value="" placeholder="— (from the plotting)" aria-label="Default value">`;
      if (type === 'image') return `<input type="text" data-fdef disabled value="" placeholder="—" aria-label="Default value">`;
      if (type === 'boolean') return `<select data-fdef aria-label="Default value"><option value="">None</option><option value="1" ${val === '1' || val === 'true' ? 'selected' : ''}>Yes</option><option value="0" ${val === '0' || val === 'false' ? 'selected' : ''}>No</option></select>`;
      const t = type === 'date' ? 'date' : type === 'integer' || type === 'decimal' ? 'number' : 'text';
      return `<input type="${t}" data-fdef ${type === 'integer' ? 'step="1"' : type === 'decimal' ? 'step="any"' : 'maxlength="400"'} value="${esc(val)}" placeholder="None" aria-label="Default value">`;
    };
    const fieldRow = (f, keepRole) => { const keep = keepRole && FL_PLT_FIELDS[keepRole].includes(f?.name);
      const domain = f?.domain ? esc(JSON.stringify(f.domain)) : '';
      return `<tr data-frow${keep ? ' data-keep' : ''}><td><input type="text" data-fn maxlength="30" placeholder="Type a new field name" value="${esc(f?.name || '')}" aria-label="Field name" ${keep ? 'readonly title="Filled in from the plotting"' : ''}></td>
      <td><select data-ft ${keep ? 'disabled' : ''} aria-label="Data type">${types}</select></td>
      <td data-fdefcell>${defCtl(f?.type || 'text', f?.default, keep)}</td>
      <td><button type="button" class="spc-fl-domain" data-domain title="This field's domain (drop-down)">${domBtn(f?.domain)}</button></td>
      <td class="x"><input type="hidden" data-fa value="${esc(f?.alias || '')}"><input type="hidden" data-fl value="${f?.length ?? ''}"><input type="hidden" data-fdomain value="${domain}">${keep ? '<i class="fas fa-lock" title="Filled in from the plotting" style="color:#9ca3af"></i>' : '<button type="button" data-rm title="Delete this field" aria-label="Delete this field"><i class="fas fa-xmark"></i></button>'}</td></tr>`; };
    const table = (key, title) => `<div class="${title ? 'spc-fl-sec' : ''}" data-ftab="${key}">${title || ''}
        <div class="spc-fl-grid"><table class="spc-fl-t"><thead><tr><th>Field Name</th><th>Data Type</th><th>Default Value</th><th>Domain</th><th></th></tr></thead>
        <tbody><tr class="sys"><td>OBJECTID</td><td>Object ID</td><td></td><td></td><td class="x"></td></tr><tr class="sys"><td>Shape</td><td data-shape>Geometry (${GEO_NAME[key] || GEO_NAME[geo] || 'Polygon'})</td><td></td><td></td><td class="x"></td></tr></tbody>
        <tbody data-rows></tbody></table></div>
        <div class="spc-fl-props" data-props></div></div>`;
    const ROLE_HEAD = { points: ['fa-location-dot', 'Points', 'each beacon'], lines: ['fa-bezier-curve', 'Lines', 'each line between beacons'], polygon: ['fa-draw-polygon', 'Polygon', 'the plot'] };
    const pltTables = `<div data-pltdef style="display:grid;gap:10px">
        <p class="spc-fl-note" style="margin:0;border:1px solid #dbeafe;background:#eff6ff;border-radius:8px;padding:8px 12px;color:#1e3a8a">A plotting layer is three layers in one: <b>Points</b>, <b>Lines</b> and <b>Polygon</b>, each with its own fields below. The <i class="fas fa-lock"></i> fields are filled in from the plotting (the beacon number is each point's name); add your own fields to any of the three. Many parcels can be plotted into one plotting layer.</p>
        ${Object.entries(ROLE_HEAD).map(([r, [ic, t, what]]) => table(r, `<h4><i class="fas ${ic}" style="color:#1d4ed8"></i> ${t} <small>· ${what}</small></h4>`)).join('')}</div>`;
    const fieldNote = '<div class="spc-fl-note">To add a field, type its name into the empty row (letters, numbers and _, no spaces, e.g. owner_name), choose its Data Type and, if it has one, its <b>Default Value</b> (filled in on every new shape, e.g. Beacon), then set its Alias, Length and Domain under Field Properties. Each field has its own <b>Domain</b> (drop-down): a domain saved on the maps, a KLAES lookup list, or a new one typed or imported from a TXT / CSV file. <b>×</b> deletes a field; values already entered for it stay in the records.</div>';
    // Opened from a layer (Properties…): General and Fields tabs, as in ArcGIS. Create Feature shows both at once.
    const tabbed = !!l, tab0 = opts.tab || 'fields';
    // Where the layer is saved (Kunle, 2026-11-23): on the KLAES server (shared), or on this computer as a Shapefile or
    // as a layer inside a File Geodatabase. Asked in a Save to pop-up when Create layer is clicked ("carry these under
    // the Save option"), not on the form; a plotting layer is always on the server.
    const storeBox = l ? (l.local ? `<div class="spc-fl-note">Saved on this computer: ${esc(FL_STORE[l.local])}${l.local === 'gdb' ? ` (${esc(l.gdb || l.name)}.gdb)` : ''}. Not stored in KLAES.</div>`
      : l.geodatabase ? `<div class="spc-fl-note">Saved on the KLAES server inside the geodatabase <b>${esc(l.geodatabase)}</b>${l.feature_dataset ? ` › feature dataset <b>${esc(l.feature_dataset)}</b>` : ''}.</div>` : '')
      : `<div data-storebox><div style="font-weight:600;font-size:13px;margin-bottom:6px">Where should the layer be saved?</div><div class="spc-fl-types" data-store>
          <label><input type="radio" name="spc_fl_store" value="server" checked><span><i class="fas fa-server"></i> KLAES server <small>(${FL_PORTAL ? 'your company and KLAES staff' : 'shared with everyone'})</small></span></label>
          <label><input type="radio" name="spc_fl_store" value="srvgdb"><span><i class="fas fa-database"></i> KLAES server: layer inside a Geodatabase</span></label>
          <label><input type="radio" name="spc_fl_store" value="shp"><span><i class="fas fa-file-zipper"></i> This computer: Shapefile</span></label>
          <label><input type="radio" name="spc_fl_store" value="gdb"><span><i class="fas fa-database"></i> This computer: layer inside a File Geodatabase</span></label></div>
        <div data-sgbox hidden style="margin-top:10px;display:grid;gap:8px">
          <label>Geodatabase on the KLAES server<select data-sg></select>
            <input type="text" data-sgnew maxlength="60" placeholder="New geodatabase name, e.g. Kano_Survey" hidden style="margin-top:6px"></label>
          <label>Feature dataset (optional: a dataset inside the geodatabase)<select data-sgfd></select>
            <input type="text" data-sgfdnew maxlength="60" placeholder="e.g. Original_Geometry (letters, numbers, _)" hidden style="margin-top:6px"></label>
        </div>
        <div data-locbox hidden style="margin-top:10px;display:grid;gap:6px">
          <div style="font-weight:600;font-size:13px">Location on this computer</div>
          <div data-locshow style="font-size:12.5px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:8px 10px;word-break:break-all;min-height:36px"></div>
          <div style="display:flex;flex-wrap:wrap;gap:8px">
            <button type="button" data-pickdir style="display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border:1px solid #93c5fd;border-radius:6px;background:#eff6ff;color:#1d4ed8;font-weight:600;font-size:13px;cursor:pointer"><i class="fas fa-folder-open"></i> Browse… (folder)</button>
            <button type="button" data-pickgdb style="display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border:1px solid #93c5fd;border-radius:6px;background:#eff6ff;color:#1d4ed8;font-weight:600;font-size:13px;cursor:pointer"><i class="fas fa-database"></i> Existing .gdb…</button>
          </div>
        </div>
        <label data-gdbname hidden style="margin-top:8px">New geodatabase name (made inside the folder)<input type="text" data-gdb maxlength="60" placeholder="e.g. Survey_work"></label>
        <label data-fdbox hidden style="margin-top:8px">Feature dataset (optional: a dataset inside the geodatabase)
          <select data-fdsel><option value="">(none: straight inside the geodatabase)</option><option value="+new">New feature dataset…</option></select>
          <input type="text" data-fdnew maxlength="60" placeholder="e.g. Original_Geometry (letters, numbers, _)" hidden style="margin-top:6px"></label>
        <div class="spc-fl-note" data-fdnote hidden></div>
        <div class="spc-fl-note" data-storenote style="margin-top:4px">${FL_PORTAL ? 'The layer is kept in KLAES: your company and KLAES staff see it.' : 'The layer is kept in KLAES and everyone sees it.'}</div></div>`;
    const general = `${role ? '' : `<div><div style="font-weight:600;font-size:13px;margin-bottom:6px">Feature type</div><div class="spc-fl-types">
        ${[['point', 'Point', 'fa-location-dot'], ['line', 'Line (polyline)', 'fa-bezier-curve'], ['polygon', 'Polygon', 'fa-draw-polygon'], ['plotting', 'Plotting layer (points + lines + polygon)', 'fa-layer-group']].map(([v, t, i]) =>
          `<label class="${lockType && v !== geo ? 'off' : ''}"><input type="radio" name="spc_fl_geo" value="${v}" ${v === geo ? 'checked' : ''} ${lockType && v !== geo ? 'disabled' : ''}><span><i class="fas ${i}"></i> ${t}</span></label>`).join('')}
        <label class="off" title="Later"><input type="radio" disabled><span><i class="fas fa-object-group"></i> Multi-part feature <small>(later)</small></span></label></div>
        ${hasShapes && !isPlt ? '<div class="spc-fl-note" style="margin-top:4px">The layer already has shapes, so its type stays.</div>' : ''}</div>`}
      ${role ? `<p class="spc-fl-note" style="margin:0">Part of the plotting layer <b>${esc(par ? par.alias || par.name : '')}</b>. The locked fields are filled in from the plotting; add your own under Fields.</p>` : ''}
      <div class="spc-fl-g"><label>Layer name <span style="color:#dc2626">*</span><input type="text" data-name maxlength="60" placeholder="e.g. Parcels" value="${esc(l?.name || opts.name || '')}" ${role ? 'readonly' : ''}></label>
        <label>Alias (shown in the Layers panel)<input type="text" data-alias maxlength="120" placeholder="e.g. Surveyed parcels" value="${esc(l?.alias || '')}"></label>
        <label>Colour<input type="color" data-color value="${esc(l?.color || '#7c3aed')}" style="height:38px;padding:2px" ${role ? 'disabled title="Set on the plotting layer"' : ''}></label></div>
      ${l ? storeBox : `<div data-storewrap hidden>${storeBox}</div>`}
      ${l ? `<div class="spc-fl-note">${isPlt ? 'Plotting layer' : GEO_NAME[l.geometry_type] + ' layer'} · made by ${esc(l.created_by_name || '—')}${isPlt ? '' : ` · ${l.features.features.length} shape${l.features.features.length === 1 ? '' : 's'}`}</div>` : ''}`;
    const fieldsPane = `${isPlt ? '' : `<div data-fielddef>${table('single')}</div>`}
      ${role ? '' : `<div data-pltwrap ${isPlt ? '' : 'hidden'}>${pltTables}</div>`}
      ${fieldNote}`;
    // Subtypes, as in ArcGIS (user, 2026-11-23): an Integer field holds the subtype code; each subtype has its own
    // default values and domains. In a layer's Properties (not on a plotting layer or its parts).
    const hasSub = tabbed && !isPlt && !role;
    const subPane = hasSub ? `<div class="spc-fl-g"><label>Subtype Field<select data-st-field aria-label="Subtype field"></select></label>
        <label>Default Subtype<select data-st-default aria-label="Default subtype"></select></label></div>
      <div data-st-body style="display:grid;gap:10px">
        <div class="spc-fl-grid"><table class="spc-fl-t"><thead><tr><th style="width:120px">Code</th><th>Description</th><th></th></tr></thead><tbody data-st-rows></tbody></table></div>
        <div class="spc-fl-props"><div class="spc-fl-ph" data-st-head>Default Values and Domains</div>
          <div style="max-height:260px;overflow:auto"><table class="spc-fl-t"><thead><tr><th>Field Name</th><th>Default Value</th><th>Domain</th></tr></thead><tbody data-st-fields></tbody></table></div></div></div>
      <div class="spc-fl-note">Choose an Integer field as the Subtype Field (a field that has its own domain cannot be one). Type each subtype's Code and Description in the empty row; click a subtype to set, for each field, its Default Value (filled in on a new shape) and its Domain (the drop-down while that subtype is chosen). The attributes box then shows the subtype field as a drop-down of these descriptions.</div>` : '';
    const body = tabbed
      ? `<div class="spc-fl-tabs" role="tablist"><button type="button" role="tab" data-tab="general">General</button><button type="button" role="tab" data-tab="fields">Fields</button>${hasSub ? '<button type="button" role="tab" data-tab="subtypes">Subtypes</button>' : ''}</div>
         <div data-pane="general" style="display:grid;gap:12px">${general}</div><div data-pane="fields" style="display:grid;gap:12px">${fieldsPane}</div>${hasSub ? `<div data-pane="subtypes" style="display:grid;gap:12px">${subPane}</div>` : ''}`
      : `${general}<div style="font-weight:700;font-size:13px">Fields</div>${fieldsPane}`;
    const d = flDialog(`<i class="fas fa-${isPlt ? 'layer-group' : 'shapes'}" style="color:#1d4ed8"></i> ${l ? (isPlt ? 'Plotting Layer Properties · ' : 'Layer Properties · ') + esc(isPlt ? l.alias || l.name : flName(l)) : 'Create Feature'}`, body,
      `<span>${l && l.can_manage && !role ? `<button type="button" class="del" data-dellayer><i class="fas fa-trash-can"></i> ${isPlt ? 'Delete plotting layer' : 'Delete layer'}</button>` : ''}</span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> ${l ? 'Save changes' : 'Create layer'}</button></span>`);
    const showTab = t => { d.querySelectorAll('[data-tab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.tab === t))); d.querySelectorAll('[data-pane]').forEach(p => { p.hidden = p.dataset.pane !== t; }); };
    if (tabbed) { d.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => { showTab(b.dataset.tab); if (b.dataset.tab === 'subtypes') stDraw(); else stKeep(); }); showTab(tab0); }
    // Point / Line / Polygon show one field grid; a plotting layer shows its three.
    const typeSync = () => { const v = (d.querySelector('[name=spc_fl_geo]:checked') || {}).value || geo, plt = v === 'plotting';
      const one = d.querySelector('[data-fielddef]'); if (one) one.hidden = plt;
      const sh = d.querySelector('[data-ftab="single"] [data-shape]'); if (sh && !plt) sh.textContent = `Geometry (${GEO_NAME[v]})`;
      const n = d.querySelector('[data-pltwrap]'); if (n) n.hidden = !plt;
      storeSync();
      d.querySelector('[data-name]').placeholder = plt ? 'e.g. Kano East layout' : 'e.g. Parcels'; d.querySelector('[data-name]').maxLength = plt ? 52 : 60; };
    const storeEl = d.querySelector('[data-storebox]');
    const storeOf = () => (l && l.local) || (storeEl && (storeEl.querySelector('[name=spc_fl_store]:checked') || {}).value) || 'server';
    function storeSync() {
      const st = storeOf(), g = storeEl && storeEl.querySelector('[data-gdbname]'), nt = storeEl && storeEl.querySelector('[data-storenote]');
      if (pickedLoc && pickedLoc.kind === 'gdb' && st !== 'gdb') pickedLoc = null;   // an existing .gdb only takes a geodatabase layer
      if (g) g.hidden = st !== 'gdb' || !!(pickedLoc && pickedLoc.kind === 'gdb');
      const fdb = storeEl && storeEl.querySelector('[data-fdbox]');
      if (fdb) { fdb.hidden = st !== 'gdb'; const sel = fdb.querySelector('[data-fdsel]'); fdb.querySelector('[data-fdnew]').hidden = sel.value !== '+new'; }
      const fdName = () => { if (!fdb || st !== 'gdb') return ''; const v = fdb.querySelector('[data-fdsel]').value; return v === '+new' ? fdb.querySelector('[data-fdnew]').value.trim() : v; };
      const sgb = storeEl && storeEl.querySelector('[data-sgbox]');
      if (sgb) {
        sgb.hidden = st !== 'srvgdb';
        const gsel = sgb.querySelector('[data-sg]'), fsel = sgb.querySelector('[data-sgfd]');
        if (!gsel.options.length) gsel.innerHTML = flSrvGdbs().map(g => `<option value="${esc(g)}">${esc(g)}</option>`).join('') + '<option value="+new">New geodatabase…</option>';
        sgb.querySelector('[data-sgnew]').hidden = gsel.value !== '+new';
        const g = gsel.value === '+new' ? '' : gsel.value, keep = fsel.value;
        if (fsel.dataset.for !== g) {
          fsel.dataset.for = g;
          fsel.innerHTML = '<option value="">(none: straight inside the geodatabase)</option>' + flSrvDatasets(g).map(x => `<option value="${esc(x)}">${esc(x)}</option>`).join('') + '<option value="+new">New feature dataset…</option>';
          if ([...fsel.options].some(o => o.value === keep)) fsel.value = keep;
        }
        sgb.querySelector('[data-sgfdnew]').hidden = fsel.value !== '+new';
      }
      const lb = storeEl && storeEl.querySelector('[data-locbox]');
      if (lb) {
        lb.hidden = st === 'server' || st === 'srvgdb';
        lb.querySelector('[data-pickgdb]').hidden = st !== 'gdb';
        const can = flCanPick();
        lb.querySelectorAll('[data-pickdir],[data-pickgdb]').forEach(b => { b.disabled = !can; });
        const gname = (storeEl.querySelector('[data-gdb]').value.trim() || (d.querySelector('[data-name]').value.trim() || 'Layer')).replace(/\.gdb$/i, '');
        lb.querySelector('[data-locshow]').innerHTML = !can ? '<i class="fas fa-circle-info"></i> Choosing a folder needs Microsoft Edge or Google Chrome on the <b>https://</b> address of KLAES; here the file is downloaded (Downloads folder).'
          : !pickedLoc ? '<i class="fas fa-download"></i> No folder chosen: the file goes to Downloads. Use Browse… to choose where it is saved.'
          : pickedLoc.kind === 'gdb' ? `<i class="fas fa-database"></i> <b style="font-family:Consolas,monospace">…\\${esc(pickedLoc.handle.name)}${fdName() ? '\\' + esc(fdName()) : ''}</b><br><span style="color:#64748b">Existing geodatabase: the layer is added to it${fdName() ? ', inside the feature dataset ' + esc(fdName()) : ''}.</span>`
          : `<i class="fas fa-folder"></i> <b style="font-family:Consolas,monospace">…\\${esc(pickedLoc.handle.name)}\\${st === 'gdb' ? esc(gname) + '.gdb' + (fdName() ? '\\' + esc(fdName()) : '') : esc(d.querySelector('[data-name]').value.trim() || 'Layer') + '.shp'}</b>`;
      }
      const plt = ((d.querySelector('[name=spc_fl_geo]:checked') || {}).value || geo) === 'plotting';
      const sgp = srvGdbChosen();
      if (nt) nt.textContent = st === 'server' || st === 'srvgdb' ? (FL_PORTAL ? 'The layer is kept in KLAES: your company and KLAES staff see it.' : 'The layer is kept in KLAES and everyone sees it.')
          + (st === 'srvgdb' ? (sgp.gdb ? ` It goes inside the geodatabase ${sgp.gdb}${sgp.fd ? ', feature dataset ' + sgp.fd : ''}; the Data Catalog lists it there and downloads the whole geodatabase as a .gdb.` : ' Choose the geodatabase, or make a new one.') : '')
          + (plt ? ' The plotting can go in with the plan when it is submitted.' : '')
        : plt ? `The plotting layer is kept on this computer only (not in KLAES), and is not linked to the plan. Create layer writes ${st === 'gdb' ? 'a File Geodatabase (.gdb) with Points, Lines and Polygon inside' : 'three Shapefiles (Points, Lines, Polygon)'} into the location chosen (or downloads it, zipped); Save the plotting to this layer writes it again with the beacons. X / Y are in the coordinate system chosen on the card.`
        : `The layer is kept on this computer only (not in KLAES). Create layer writes the ${st === 'gdb' ? 'layer inside the File Geodatabase' : 'Shapefile'} into the location chosen (or downloads it, zipped); after drawing, its menu has Save to this computer. X / Y are in the coordinate system chosen on the card.`;
    }
    if (storeEl) storeEl.querySelectorAll('[name=spc_fl_store]').forEach(r => r.onchange = storeSync);
    if (storeEl) ['[data-sg]', '[data-sgfd]'].forEach(q => { storeEl.querySelector(q).onchange = storeSync; });
    if (storeEl) ['[data-sgnew]', '[data-sgfdnew]'].forEach(q => { storeEl.querySelector(q).oninput = storeSync; });
    // The server geodatabase and feature dataset chosen (Save to › KLAES server: layer inside a Geodatabase).
    function srvGdbChosen() {
      if (!storeEl || storeOf() !== 'srvgdb') return { gdb: '', fd: '' };
      const g = storeEl.querySelector('[data-sg]'), f = storeEl.querySelector('[data-sgfd]');
      return { gdb: (g.value === '+new' ? storeEl.querySelector('[data-sgnew]').value : g.value || '').trim(),
        fd: (f.value === '+new' ? storeEl.querySelector('[data-sgfdnew]').value : f.value || '').trim() };
    }
    // Where on this computer (Kunle, 2026-11-23: "how can you say geodatabase name instead of the path?"): a folder
    // (a new .gdb is made in it, or the Shapefile goes in it) or an existing .gdb (the layer is added to it), as in
    // ArcGIS. The browser shows only the folder's own name, never the whole path.
    let pickedLoc = null;
    if (storeEl) {
      const pick = async kind => {
        try {
          const h = await window.showDirectoryPicker({ id: 'spc-fl', mode: 'readwrite', startIn: 'documents' });
          if (kind === 'gdb' && !/\.gdb$/i.test(h.name)) { topMsg(`${h.name} is not a geodatabase: choose a folder whose name ends in .gdb (or use Browse… for a folder, to make a new one in it).`); return; }
          if (kind === 'dir' && /\.gdb$/i.test(h.name)) { pickedLoc = { kind: 'gdb', handle: h }; if (storeOf() !== 'gdb') storeEl.querySelector('[name=spc_fl_store][value=gdb]').checked = true; storeSync(); flFillDatasets(h); return; }
          pickedLoc = { kind: kind === 'gdb' ? 'gdb' : 'dir', handle: h };
          storeSync();
          if (pickedLoc.kind === 'gdb') flFillDatasets(h);
        } catch (e) { if (e && e.name !== 'AbortError') topMsg('The folder could not be opened: ' + e.message); }
      };
      storeEl.querySelector('[data-pickdir]').onclick = () => pick('dir');
      storeEl.querySelector('[data-pickgdb]').onclick = () => pick('gdb');
      storeEl.querySelector('[data-gdb]').oninput = storeSync;
      storeEl.querySelector('[data-fdsel]').onchange = storeSync;
      storeEl.querySelector('[data-fdnew]').oninput = storeSync;
    }
    // The feature datasets already in a .gdb chosen on the computer (read by GDAL on the server; nothing kept).
    async function flFillDatasets(h) {
      const sel = storeEl.querySelector('[data-fdsel]'), note = storeEl.querySelector('[data-fdnote]');
      note.hidden = false; note.textContent = 'Reading the geodatabase…';
      try {
        const r = await fetch(FL_URL + '/export', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() },
          body: JSON.stringify({ as: 'datasets', into: await flReadGdb(h) }) });
        const j = await r.json(); if (!r.ok) throw new Error(j.message || 'the server said ' + r.status);
        sel.innerHTML = '<option value="">(none: straight inside the geodatabase)</option>' + j.datasets.map(x => `<option value="${esc(x)}">${esc(x)}</option>`).join('') + '<option value="+new">New feature dataset…</option>';
        const per = x => j.classes.filter(c => c.dataset === x).length;
        note.textContent = `${h.name}: ${j.classes.length} feature class(es)` + (j.datasets.length ? `; feature datasets: ${j.datasets.map(x => `${x} (${per(x)})`).join(', ')}.` : '; no feature datasets.');
      } catch (e) { note.textContent = 'The feature datasets could not be read: ' + e.message; }
      storeSync();
    }
    if (opts.storePreset && storeEl) {
      const sp = opts.storePreset, r = storeEl.querySelector(`[name=spc_fl_store][value="${sp.st}"]`);
      if (r) r.checked = true;
      if (sp.loc) pickedLoc = sp.loc;
      storeSync();
      if (sp.sg) {
        const gsel = storeEl.querySelector('[data-sg]'), fsel = storeEl.querySelector('[data-sgfd]');
        gsel.value = sp.sg; storeSync();
        if (sp.fd) { fsel.value = sp.fd; storeSync(); }
      }
      if (sp.loc && sp.loc.kind === 'gdb') flFillDatasets(sp.loc.handle).then(() => {
        if (!sp.fd) return; const sel = storeEl.querySelector('[data-fdsel]');
        if (![...sel.options].some(o => o.value === sp.fd)) sel.insertAdjacentHTML('afterbegin', `<option value="${esc(sp.fd)}">${esc(sp.fd)}</option>`);
        sel.value = sp.fd; storeSync(); });
    }
    const fdChosen = () => { if (storeOf() !== 'gdb' || !storeEl) return null; const v = storeEl.querySelector('[data-fdsel]').value; const n = v === '+new' ? storeEl.querySelector('[data-fdnew]').value.trim() : v; return n || null; };
    // The Save to pop-up: the choices are moved into it, and back into the (hidden) form when it closes.
    let storeAsked = false;
    const askStore = done => {
      const wrap = d.querySelector('[data-storewrap]');
      const pop = flDialog('<i class="fas fa-floppy-disk" style="color:#1d4ed8"></i> Save to', '',
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Save</button>', true);
      pop.querySelector('.spc-fl-b').prepend(storeEl);
      pop._onClose = () => wrap.appendChild(storeEl);
      storeSync();
      pop.querySelector('[data-cancel]').onclick = pop.close;
      pop.querySelector('[data-save]').onclick = () => {
        const g = pickedLoc && pickedLoc.kind === 'gdb' ? pickedLoc.handle.name.replace(/\.gdb$/i, '') : storeEl.querySelector('[data-gdb]').value.trim();
        if (storeOf() === 'gdb' && g && !/^[A-Za-z][A-Za-z0-9 _-]*$/.test(g)) { pop.err(`The Geodatabase name (${g}) starts with a letter and has letters, numbers, spaces, _ or - only.`); return; }
        const fdn = fdChosen(); if (fdn && !/^[A-Za-z][A-Za-z0-9_]*$/.test(fdn)) { pop.err('A feature dataset name starts with a letter and has letters, numbers or _ only (no spaces).'); return; }
        if (storeEl.querySelector('[data-fdsel]').value === '+new' && !fdn) { pop.err('Type the new feature dataset\'s name, or choose (none).'); return; }
        if (storeOf() === 'srvgdb') {
          const sg = srvGdbChosen();
          if (!sg.gdb) { pop.err('Choose the geodatabase on the KLAES server, or type the new one\'s name.'); return; }
          if (!/^[A-Za-z][A-Za-z0-9 _-]*$/.test(sg.gdb)) { pop.err(`The Geodatabase name (${sg.gdb}) starts with a letter and has letters, numbers, spaces, _ or - only.`); return; }
          if (storeEl.querySelector('[data-sgfd]').value === '+new' && !sg.fd) { pop.err('Type the new feature dataset\'s name, or choose (none).'); return; }
          if (sg.fd && !/^[A-Za-z][A-Za-z0-9_]*$/.test(sg.fd)) { pop.err('A feature dataset name starts with a letter and has letters, numbers or _ only (no spaces).'); return; }
        }
        pop.close(); done();
      };
    };
    d.querySelectorAll('[name=spc_fl_geo]').forEach(r => r.onchange = typeSync);
    const lenSync = tr => { const t = tr.querySelector('[data-ft]').value, inp = tr.querySelector('[data-fl]'), def = FL_TYPES[t][1]; inp.disabled = !def; if (!def) inp.value = ''; else if (!inp.value) inp.value = def; };
    const wire = (key, keepRole, fields) => {
      const box = d.querySelector(`[data-ftab="${key}"]`); if (!box) return;
      const rows = box.querySelector('[data-rows]');
      // The clicked field's Field Properties, under the grid.
      const showProps = () => {
        const tr = box._sel && box._sel.isConnected ? box._sel : null, p = box.querySelector('[data-props]');
        rows.querySelectorAll('tr.on').forEach(x => x.classList.remove('on'));
        const name = tr ? tr.querySelector('[data-fn]').value.trim() : '';
        if (!name) { p.innerHTML = '<div class="spc-fl-ph">Field Properties</div><div class="spc-fl-note" style="padding:8px">Click any field to see its properties.</div>'; return; }
        tr.classList.add('on');
        const fa = tr.querySelector('[data-fa]'), fl = tr.querySelector('[data-fl]');
        let dm = null; try { dm = JSON.parse(tr.querySelector('[data-fdomain]').value || 'null'); } catch (_) { dm = null; }
        p.innerHTML = `<div class="spc-fl-ph">Field Properties · ${esc(name)}</div>
          <table class="spc-fl-pt"><tr><th>Alias</th><td><input type="text" data-p-alias maxlength="60" value="${esc(fa.value)}" placeholder="e.g. Owner's Name" aria-label="Alias"></td></tr>
          <tr><th>Length</th><td><input type="number" data-p-len min="1" max="4000" value="${esc(fl.value)}" aria-label="Length" ${fl.disabled ? 'disabled placeholder="— (none for this data type)"' : ''}></td></tr>
          <tr><th>Domain</th><td><button type="button" class="spc-fl-domain" data-p-dom>${domBtn(dm)}</button></td></tr></table>`;
        p.querySelector('[data-p-alias]').oninput = ev => { fa.value = ev.target.value; };
        p.querySelector('[data-p-len]').oninput = ev => { fl.value = ev.target.value; };
        p.querySelector('[data-p-dom]').onclick = () => openDomain(tr);
      };
      const select = tr => { if (box._sel !== tr) { box._sel = tr; showProps(); } };
      const setDomain = (tr, dm) => { tr.querySelector('[data-fdomain]').value = dm ? JSON.stringify(dm) : ''; tr.querySelector('[data-domain]').innerHTML = domBtn(dm); if (box._sel === tr) showProps(); };
      // A field's drop-down, from its Domain button: choose an existing domain (saved on the maps, or a KLAES lookup
      // list), create a new one, or import one; a new one is saved for everyone, then used by this field.
      const openDomain = tr => {
        let current = null;
        try { current = JSON.parse(tr.querySelector('[data-fdomain]').value || 'null'); } catch (_) { current = null; }
        const fname = tr.querySelector('[data-fa]').value.trim() || tr.querySelector('[data-fn]').value.trim();
        const dom = flDialog('Domain for this field',
          `<p class="spc-fl-note" style="margin:0">Field <b>${esc(fname)}</b>${current ? ` · now: <b>${esc(flDomLabel(current))}</b>` : ''}</p>
           <div class="spc-fl-types">
             <label><input type="radio" name="spc_dom_way" value="pick" checked><span><i class="fas fa-list-check"></i> Choose an existing domain</span></label>
             ${FL_PORTAL ? '' : `<label><input type="radio" name="spc_dom_way" value="typed"><span><i class="fas fa-plus"></i> Create new domain</span></label>
             <label><input type="radio" name="spc_dom_way" value="imported"><span><i class="fas fa-file-import"></i> Import domain (TXT / CSV)</span></label>`}</div>
           <div data-way-pick style="display:grid;gap:6px"><label>Domain<select data-dom-pick><option value="">Loading the domains…</option></select></label>
             <div class="spc-fl-note">Domains created on the maps, and every lookup list KLAES holds (LGAs, districts, streets, file numbers, beacon numbers, TP numbers, land uses, instrument types …). A KLAES list is read from its table each time and makes the field Text. <a href="#" data-dom-view style="color:#1d4ed8;font-weight:600"><i class="fas fa-eye"></i> View its values${FL_PORTAL ? '' : ', or tick only some of them'}</a>${FL_PORTAL ? '' : ' · <a href="#" data-dom-manage style="color:#1d4ed8;font-weight:600"><i class="fas fa-pen"></i> Edit or delete saved domains</a>'}</div></div>
           <div data-way-new hidden class="spc-fl-note" style="border:1px solid #dbeafe;background:#eff6ff;border-radius:8px;padding:8px 12px;color:#1e3a8a">Continue opens the domain form: give it a name and its values (typed, or from a TXT / CSV file). It is saved for everyone, then used by this field.</div>`,
          `<span>${current ? '<button type="button" class="del" data-dom-clear><i class="fas fa-xmark"></i> No drop-down</button>' : ''}</span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Use this domain</button></span>`, true);
        const way = () => (dom.querySelector('[name=spc_dom_way]:checked') || {}).value || 'pick';
        dom.querySelectorAll('[name=spc_dom_way]').forEach(r => r.onchange = () => {
          dom.querySelector('[data-way-pick]').hidden = way() !== 'pick'; dom.querySelector('[data-way-new]').hidden = way() === 'pick';
          dom.querySelector('[data-save]').textContent = way() === 'pick' ? 'Use this domain' : 'Continue'; dom.err(''); });
        const pick = dom.querySelector('[data-dom-pick]');
        let cat = null;
        const loadCat = fresh => flDomCatalog(fresh).then(c => { cat = c; pick.innerHTML = '<option value="">Choose a domain…</option>' + flDomOptions(c, current); })
          .catch(e => { pick.innerHTML = '<option value="">The domains could not be loaded</option>'; dom.err(e.message); });
        loadCat(false);
        // The field takes the domain's Field Type (a KLAES list is Text).
        const apply = dm => {
          const ft = tr.querySelector('[data-ft]'), want = dm.kind === 'table' ? 'text' : (dm.field_type || 'text');
          if (ft.value !== want) {
            if (tr.hasAttribute('data-keep')) { if (want === 'text' && ft.value !== 'text') return 'This field is filled in from the plotting as a ' + FL_TYPES[ft.value][0] + ', so it cannot take a Text domain.'; }
            else { ft.value = want; ft.onchange(); }
          }
          setDomain(tr, dm);
          return '';
        };
        const useSaved = x => { const e = apply({ name: x.name, kind: 'saved', id: x.id, field_type: x.field_type }); if (e) { dom.err(e); return; } dom.close(); };
        dom.querySelector('[data-dom-view]').onclick = e => { e.preventDefault(); const v = pick.value; if (!v || !cat) { dom.err('Choose a domain first.'); return; }
          // Ticking some values there makes them a new domain, used by this field.
          v.startsWith('s:') ? flDomView('domain=' + v.slice(2), flDomFromValue(cat, v).name, useSaved) : flDomView('list=' + encodeURIComponent(v.slice(2)), flDomFromValue(cat, v).name, useSaved); };
        if (dom.querySelector('[data-dom-manage]')) dom.querySelector('[data-dom-manage]').onclick = e => { e.preventDefault(); const m = flDomainManager(); m._onClose = () => loadCat(true); };
        const clr = dom.querySelector('[data-dom-clear]');
        if (clr) clr.onclick = () => { setDomain(tr, null); dom.close(); };
        dom.querySelector('[data-cancel]').onclick = dom.close;
        dom.querySelector('[data-save]').onclick = () => {
          if (way() === 'pick') {
            const dm = cat && flDomFromValue(cat, pick.value);
            if (!dm) { dom.err('Choose a domain.'); return; }
            const e = apply(dm); if (e) { dom.err(e); return; }
            dom.close(); return;
          }
          // Create or import: the domain form, then this field uses the new domain.
          flDomainEditor(null, way(), x => { const e = apply({ name: x.name, kind: 'saved', id: x.id, field_type: x.field_type }); if (e) topMsg(e); dom.close(); });
        };
      };
      // Always one empty row at the bottom: typing a name into it makes a new field.
      const blankSync = tr => { const blank = !tr.querySelector('[data-fn]').value.trim(); tr.toggleAttribute('data-blank', blank); tr.querySelector('[data-domain]').disabled = blank; };
      const ensureBlank = () => { const last = rows.lastElementChild; if (!last || !last.hasAttribute('data-blank')) addRow(null); };
      const addRow = f => {
        rows.insertAdjacentHTML('beforeend', fieldRow(f, keepRole));
        const tr = rows.lastElementChild;
        tr.querySelector('[data-ft]').value = f?.type || 'text';
        tr.querySelector('[data-ft]').onchange = () => { tr.querySelector('[data-fl]').value = ''; lenSync(tr);
          const old = tr.querySelector('[data-fdef]').value, t = tr.querySelector('[data-ft]').value;
          const fits = old === '' ? '' : t === 'integer' ? (/^-?\d+$/.test(old) ? old : '') : t === 'decimal' ? (isFinite(+old) ? old : '') : t === 'date' ? (/^\d{4}-\d{2}-\d{2}$/.test(old) ? old : '') : t === 'boolean' ? (['0', '1'].includes(old) ? old : '') : t === 'image' ? '' : old;
          tr.querySelector('[data-fdefcell]').innerHTML = defCtl(t, fits, tr.hasAttribute('data-keep'));
          if (box._sel === tr) showProps(); };
        tr.querySelector('[data-fn]').addEventListener('input', () => { blankSync(tr); ensureBlank(); if (box._sel === tr) showProps(); });
        tr.addEventListener('focusin', () => select(tr));
        tr.addEventListener('click', () => select(tr));
        const rm = tr.querySelector('[data-rm]'); if (rm) rm.onclick = ev => { ev.stopPropagation(); if (box._sel === tr) box._sel = null; tr.remove(); ensureBlank(); showProps(); };
        tr.querySelector('[data-domain]').onclick = ev => { ev.stopPropagation(); select(tr); openDomain(tr); };
        lenSync(tr); blankSync(tr);
      };
      fields.forEach(addRow);
      ensureBlank(); showProps();
      box._openDomain = openDomain;
    };
    const collect = key => [...d.querySelectorAll(`[data-ftab="${key}"] [data-rows] tr`)].map(tr => {
      let domain = null;
      try { domain = JSON.parse(tr.querySelector('[data-fdomain]').value || 'null'); } catch (_) { domain = null; }
      if (domain && domain.kind === 'table') domain = { name: domain.name, kind: 'table', source: domain.source };
      return { name: tr.querySelector('[data-fn]').value.trim(), alias: tr.querySelector('[data-fa]').value.trim(),
        type: tr.querySelector('[data-ft]').value, length: tr.querySelector('[data-fl]').value ? +tr.querySelector('[data-fl]').value : null,
        domain, default: tr.querySelector('[data-fdef]') && !tr.querySelector('[data-fdef]').disabled && tr.querySelector('[data-fdef]').value.trim() !== '' ? tr.querySelector('[data-fdef]').value.trim() : null };
    }).filter(f => f.name);
    wire('single', role || null, l ? l.fields : (opts.fields || []));
    // --- Subtypes tab: ST = {field, default, items: [{code, description, defaults: {}, domains: {}}]}; sel = the one shown.
    const ST = hasSub ? JSON.parse(JSON.stringify(l.subtypes || { field: '', default: null, items: [] })) : null;
    if (ST) ST.items.forEach(it => { it.defaults = { ...(it.defaults || {}) }; it.domains = { ...(it.domains || {}) }; });
    let stSel = 0;
    const stLink = dm => !dm ? null : dm.kind === 'table' ? { name: dm.name, kind: 'table', source: dm.source } : dm.kind === 'saved' ? { name: dm.name, kind: 'saved', id: dm.id, field_type: dm.field_type } : dm;
    // What is on the tab now, back into ST (the subtype codes / descriptions, and the shown subtype's defaults and domains).
    function stKeep() {
      if (!ST) return;
      const rows = [...d.querySelectorAll('[data-st-rows] tr:not([data-blank])')];
      if (!rows.length) return;
      ST.items = rows.map((tr, i) => ({ ...(ST.items[i] || { defaults: {}, domains: {} }), code: tr.querySelector('[data-st-code]').value.trim(), description: tr.querySelector('[data-st-desc]').value.trim() }))
        .filter(it => it.code !== '' || it.description !== '');
      const cur = ST.items[stSel];
      if (cur) d.querySelectorAll('[data-st-fields] tr[data-stf]').forEach(tr => {
        const n = tr.dataset.stf, dv = tr.querySelector('[data-st-def]');
        const v = dv.type === 'checkbox' ? (dv.indeterminate ? '' : dv.checked ? '1' : '0') : dv.value.trim();
        if (v === '') delete cur.defaults[n]; else cur.defaults[n] = v;
        let dm = null; try { dm = JSON.parse(tr.querySelector('[data-fdomain]').value || 'null'); } catch (_) { dm = null; }
        if (dm) cur.domains[n] = dm; else delete cur.domains[n];
      });
      ST.field = d.querySelector('[data-st-field]').value;
      const dflt = d.querySelector('[data-st-default]').value; ST.default = dflt === '' ? null : +dflt;
    }
    function stDraw() {
      if (!ST) return;
      const fs = collect('single'), ints = fs.filter(f => f.type === 'integer' && !f.domain);
      const fsel = d.querySelector('[data-st-field]');
      if (ST.field && !ints.some(f => f.name === ST.field)) ST.field = '';
      fsel.innerHTML = '<option value="">None</option>' + ints.map(f => `<option value="${esc(f.name)}" ${f.name === ST.field ? 'selected' : ''}>${esc(f.alias || f.name)} (${esc(f.name)})</option>`).join('');
      fsel.onchange = () => { stKeep(); ST.field = fsel.value; stDraw(); };
      d.querySelector('[data-st-body]').hidden = !ST.field;
      // The subtypes grid: one row per subtype and always one empty row at the bottom; typing into the empty row makes
      // it a subtype and adds a new empty row (no redraw, so the cursor stays where it is).
      const rows = d.querySelector('[data-st-rows]');
      rows.innerHTML = '';
      const rmBtn = '<button type="button" data-st-rm title="Delete this subtype" aria-label="Delete this subtype"><i class="fas fa-xmark"></i></button>';
      const idx = tr => [...rows.querySelectorAll('tr:not([data-blank])')].indexOf(tr);
      const addRow = (it, blank) => {
        rows.insertAdjacentHTML('beforeend', `<tr ${blank ? 'data-blank' : ''}>
          <td><input type="number" step="1" data-st-code value="${esc(String(it.code ?? ''))}" placeholder="${blank ? 'New code' : ''}" aria-label="Code"></td>
          <td><input type="text" data-st-desc maxlength="120" value="${esc(it.description || '')}" placeholder="${blank ? 'Description' : ''}" aria-label="Description"></td>
          <td class="x">${blank ? '' : rmBtn}</td></tr>`);
        const tr = rows.lastElementChild;
        const pick = () => { const i = idx(tr); if (i < 0 || i === stSel) return; stKeep(); stSel = i; rows.querySelectorAll('tr.on').forEach(x => x.classList.remove('on')); tr.classList.add('on'); stFields(fs); };
        tr.addEventListener('focusin', pick);
        tr.querySelectorAll('input').forEach(inp => {
          inp.addEventListener('input', () => {
            if (!tr.hasAttribute('data-blank') || !inp.value.trim()) return;
            // The empty row becomes a subtype; a new empty row goes under it.
            tr.removeAttribute('data-blank'); tr.querySelector('td.x').innerHTML = rmBtn; wireRm(tr);
            ST.items.push({ code: '', description: '', defaults: {}, domains: {} });
            addRow({ code: '', description: '' }, true);
            if (ST.items.length === 1) stSel = 0;
            pick();
          });
          inp.addEventListener('change', () => { stKeep(); stDefaults(); stHead(); });
        });
        wireRm(tr);
        if (!blank && idx(tr) === stSel) tr.classList.add('on');
      };
      const wireRm = tr => { const rm = tr.querySelector('[data-st-rm]'); if (rm) rm.onclick = () => { const i = idx(tr); stKeep(); ST.items.splice(i, 1); stSel = Math.max(0, Math.min(stSel, ST.items.length - 1)); stDraw(); }; };
      ST.items.forEach(it => addRow(it, false));
      addRow({ code: '', description: '' }, true);
      stDefaults();
      stFields(fs);
    }
    function stHead() {
      const cur = ST.items[stSel];
      d.querySelector('[data-st-head]').textContent = cur ? `Default Values and Domains · ${cur.code} ${cur.description}` : 'Default Values and Domains (add a subtype first)';
    }
    // Default values and domains of the subtype shown: one line per field (not the subtype field, not pictures).
    function stFields(fs) {
      const cur = ST.items[stSel], tb = d.querySelector('[data-st-fields]');
      stHead();
      tb.innerHTML = !cur ? '' : fs.filter(f => f.name !== ST.field && f.type !== 'image').map(f => {
        const dv = cur.defaults[f.name] ?? '', dm = cur.domains[f.name] || null;
        const inp = f.type === 'boolean' ? `<input type="checkbox" data-st-def ${dv === '1' || dv === true ? 'checked' : ''}>`
          : `<input type="${f.type === 'date' ? 'date' : f.type === 'integer' || f.type === 'decimal' ? 'number' : 'text'}" ${f.type === 'integer' ? 'step="1"' : f.type === 'decimal' ? 'step="any"' : ''} data-st-def value="${esc(String(dv))}" aria-label="Default value">`;
        return `<tr data-stf="${esc(f.name)}" data-keep><td>${esc(f.alias || f.name)}<input type="hidden" data-fn value="${esc(f.name)}"><input type="hidden" data-fa value="${esc(f.alias || '')}"><input type="hidden" data-fl value="${f.length ?? ''}"><select data-ft hidden disabled><option value="${f.type}" selected></option></select></td>
          <td>${inp}</td><td><input type="hidden" data-fdomain value="${dm ? esc(JSON.stringify(dm)) : ''}">${['date', 'boolean'].includes(f.type) ? '<span class="spc-fl-note">—</span>' : `<button type="button" class="spc-fl-domain" data-domain>${domBtn(dm)}</button>`}</td></tr>`;
      }).join('');
      tb.querySelectorAll('tr[data-stf]').forEach(tr => {
        const cb = tr.querySelector('input[type=checkbox][data-st-def]'); if (cb && !(tr.dataset.stf in cur.defaults)) cb.indeterminate = true;
        const b = tr.querySelector('[data-domain]'); if (b) b.onclick = () => d.querySelector('[data-ftab="single"]')._openDomain(tr);
      });
    }
    function stDefaults() {
      const ds = d.querySelector('[data-st-default]'); if (!ds) return;
      const was = ST.default;
      ds.innerHTML = ST.items.filter(it => it.code !== '').map(it => `<option value="${esc(String(it.code))}" ${String(it.code) === String(was) ? 'selected' : ''}>${esc(it.code + ' · ' + (it.description || ''))}</option>`).join('');
      ds.onchange = () => { ST.default = ds.value === '' ? null : +ds.value; };
      ST.default = ds.value === '' ? null : +ds.value;
    }
    // ST as KLAES takes it: null when no subtype field; domains as links (not their values).
    const stPayload = () => {
      if (!ST) return undefined;
      if (!d.querySelector('[data-pane="subtypes"]').hidden) stKeep();
      if (!ST.field) return null;
      return { field: ST.field, default: ST.default, items: ST.items.map(it => ({ code: it.code, description: it.description, defaults: it.defaults,
        domains: Object.fromEntries(Object.entries(it.domains).map(([n, dm]) => [n, stLink(dm)])) })) };
    };
    if (!role) Object.keys(FL_PLT_DEF).forEach(r => {
      const part = isPlt ? FL.find(x => String(x.parent_id) === String(l.id) && x.plotting_role === r) : null;
      wire(r, r, part ? part.fields : [...FL_PLT_DEF[r], ...(FL_PLT_EXTRA[r] || [])]);
    });
    typeSync();
    d.querySelector('[data-cancel]').onclick = d.close;
    if (!tabbed || tab0 === 'general') d.querySelector('[data-name]').focus();
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; d.err('');
      const gt = role ? l.geometry_type : (d.querySelector('[name=spc_fl_geo]:checked') || {}).value;
      const fields = gt === 'plotting' ? [] : collect('single');
      const payload = { name: d.querySelector('[data-name]').value.trim(), alias: d.querySelector('[data-alias]').value.trim(), color: d.querySelector('[data-color]').value,
        geometry_type: gt, fields };
      if (gt === 'plotting') payload.parts_fields = Object.fromEntries(Object.keys(FL_PLT_DEF).map(r => [r, collect(r)]));
      const sub = stPayload(); if (sub !== undefined) payload.subtypes = sub;
      if (sub) {
        // The same checks KLAES makes, so a layer on this computer gets them too.
        const sf = fields.find(f => f.name === sub.field), codes = sub.items.map(it => String(it.code));
        if (!sf || sf.type !== 'integer') { d.err('Subtypes: the subtype field must be one of the Integer fields.'); return; }
        if (!sub.items.length) { d.err('Subtypes: add at least one subtype, or set the Subtype Field to None.'); return; }
        if (sub.items.some(it => !/^-?\d{1,9}$/.test(String(it.code)))) { d.err('Subtypes: each code is a whole number.'); return; }
        if (sub.items.some(it => !it.description)) { d.err('Subtypes: give each subtype a description.'); return; }
        if (codes.some((c, i) => codes.indexOf(c) !== i)) { d.err('Subtypes: a code is used twice.'); return; }
        sub.items.forEach(it => { it.code = +it.code; });
      }
      if (role) payload.color = l.color;
      if (!payload.name) { d.err('Give the layer a name.'); return; }
      const all = gt === 'plotting' ? Object.values(payload.parts_fields).flat() : fields;
      if (all.some(f => !/^[A-Za-z][A-Za-z0-9_]*$/.test(f.name))) { d.err('Each field needs a name of letters, numbers and _ only, starting with a letter (no spaces).'); return; }
      // A new layer: where it goes is asked now, in the Save to pop-up (each time Create layer is clicked), a plotting
      // layer too (Kunle, 2026-11-23: "when I clicked on save ... it didn't give me any option where to save it to").
      if (!l && !storeAsked) { askStore(() => { storeAsked = true; btn.click(); }); return; }
      storeAsked = false;
      const st = storeOf(), onPc = st === 'shp' || st === 'gdb';
      if (!l && st === 'srvgdb') { const sg = srvGdbChosen(); payload.geodatabase = sg.gdb; payload.feature_dataset = sg.fd || null; }
      if (onPc && gt === 'plotting') {
        // A plotting layer on this computer: its Points, Lines and Polygon are three layers kept here and written
        // together, as three Shapefiles in one zip or three layers inside one File Geodatabase.
        if (!/^[A-Za-z][A-Za-z0-9 _-]*$/.test(payload.name)) { d.err('The layer name starts with a letter and has letters, numbers, spaces, _ or - only.'); return; }
        const pf = payload.parts_fields;
        for (const r of Object.keys(FL_ROLE)) {
          if (pf[r].some(f => f.type === 'image')) { d.err(`${FL_ROLE[r]}: a picture (Image) field needs the KLAES server: choose KLAES server, or another field type.`); return; }
          const names = pf[r].map(f => f.name.toLowerCase());
          if (names.some((x, i) => names.indexOf(x) !== i)) { d.err(`${FL_ROLE[r]}: two fields have the same name.`); return; }
        }
        const gdb = st === 'gdb' ? (pickedLoc && pickedLoc.kind === 'gdb' ? pickedLoc.handle.name.replace(/\.gdb$/i, '') : (storeEl ? storeEl.querySelector('[data-gdb]').value.trim() : '') || (l && l.gdb) || payload.name) : null;
        if (gdb && !/^[A-Za-z][A-Za-z0-9 _-]*$/.test(gdb)) { d.err('The Geodatabase name starts with a letter and has letters, numbers, spaces, _ or - only.'); return; }
        const cur = l || { id: 'L' + Date.now(), local: st, gdb, geometry_type: 'plotting', parent_id: null, plotting_role: null, fields: [], created_by_name: 'this computer', can_manage: true, features: { type: 'FeatureCollection', features: [] } };
        Object.assign(cur, { name: payload.name, alias: payload.alias || null, color: payload.color });
        if (!l && pickedLoc) await flLocSet(cur, pickedLoc);
        if (!l && st === 'gdb') cur.fd = fdChosen();
        if (!l) FLP.push(cur);
        flPltGroup(cur);
        flLocalParts(cur, pf);
        applyOrder(); renderToc(); flTargetUi(); flPlotUi(); d.close();
        if (!l && $('flPlotSel')) { $('flPlotSel').value = 'p' + cur.id; $('flPlotSel').onchange(); }
        btn.disabled = true;
        flLocalSave(cur, true).then(() => topMsg(`${cur.alias || cur.name} ${l ? 'changed' : 'created'} on this computer (Points, Lines and Polygon, ${st === 'gdb' ? 'inside ' + cur.gdb + '.gdb' : 'three Shapefiles'}). Plot the beacons, then Save the plotting to this layer.`))
          .catch(e => topMsg(`${cur.alias || cur.name} is on the map, but the file was not made: ${e.message} Use Save to this computer in its group menu.`));
        return;
      }
      if (onPc) {
        // Kept on this computer: made here, saved to the file; nothing goes into KLAES.
        if (!/^[A-Za-z][A-Za-z0-9 _-]*$/.test(payload.name)) { d.err('The layer name starts with a letter and has letters, numbers, spaces, _ or - only.'); return; }
        if (fields.some(f => f.type === 'image')) { d.err('A picture (Image) field needs the KLAES server: choose KLAES server, or another field type.'); return; }
        const gdb = st === 'gdb' ? (pickedLoc && pickedLoc.kind === 'gdb' ? pickedLoc.handle.name.replace(/\.gdb$/i, '') : storeEl.querySelector('[data-gdb]').value.trim() || payload.name) : null;
        if (gdb && !/^[A-Za-z][A-Za-z0-9 _-]*$/.test(gdb)) { d.err('The Geodatabase name starts with a letter and has letters, numbers, spaces, _ or - only.'); return; }
        const names = fields.map(f => f.name.toLowerCase());
        if (names.some((x, i) => names.indexOf(x) !== i)) { d.err('Two fields have the same name.'); return; }
        const cur = l || { id: 'L' + Date.now(), local: st, gdb, parent_id: null, plotting_role: null, created_by_name: 'this computer', can_manage: true, features: { type: 'FeatureCollection', features: [] } };
        if (l) flRemoveMapLayer(l);
        if (!l && pickedLoc) await flLocSet(cur, pickedLoc);
        if (!l && st === 'gdb') cur.fd = fdChosen();
        Object.assign(cur, { name: payload.name, alias: payload.alias || null, color: payload.color, geometry_type: gt, fields });
        if (payload.subtypes !== undefined) cur.subtypes = payload.subtypes;
        if (!l) FL.push(cur);
        flAddMapLayer(cur); flEntry(cur); applyVis(ENTRY[flKey(cur)]); applyOrder();
        if (!l) FL_TARGET[cur.geometry_type] = String(cur.id);
        cur.unsaved = true; flLocalKeep(); renderToc(); flTargetUi(); d.close();
        if (!l && opts.after) { opts.after(cur); return; }   // the next step writes the file, with its shapes
        btn.disabled = true;
        flLocalSave(cur, true).then(() => topMsg(`${flName(cur)} ${l ? 'changed' : 'created'} and saved to this computer. Pick the ${({ point: 'Point', line: 'Line', polygon: 'Polygon' })[gt]} tool to draw into it; its menu has Save to this computer.`))
          .catch(e => topMsg(`${flName(cur)} is on the map, but the file was not made: ${e.message} Use Save to this computer in its menu.`));
        return;
      }
      btn.disabled = true;
      try {
        const j = await flFetch(l ? `${FL_URL}/${l.id}` : FL_URL, { method: l ? 'PUT' : 'POST', json: payload });
        const nl = j.layer;
        if (nl.geometry_type === 'plotting') {
          // A plotting layer: its group in the Layers panel, its three layers, and it becomes the one plotted into.
          const cur = l ? Object.assign(l, nl) : nl;
          if (!l) FLP.push(cur);
          flPltGroup(cur); flApplyParts(j.parts); d.close();
          if (!l && $('flPlotSel')) { $('flPlotSel').value = 'p' + cur.id; $('flPlotSel').onchange(); }
          topMsg(l ? `${cur.alias || cur.name}: saved.` : `${cur.alias || cur.name} created: Points, Lines and Polygon. Plot the beacons, then Save the plotting to this layer (or Submit).`);
          return;
        }
        if (l) { flRemoveMapLayer(l); Object.assign(l, nl); } else FL.push(nl);
        const cur = l || nl; flAddMapLayer(cur); flEntry(cur); applyVis(ENTRY[flKey(cur)]); applyOrder();
        // A new layer becomes the one its tool draws into.
        if (!l) FL_TARGET[cur.geometry_type] = String(cur.id);
        renderToc(); flTargetUi(); flPlotUi(); d.close();
        topMsg(l ? `${cur.alias || cur.name}: fields saved.` : `${cur.alias || cur.name} created. Pick the ${({ point: 'Point', line: 'Line', polygon: 'Polygon' })[cur.geometry_type]} tool to draw into it.`);
        if (!l && opts.after) opts.after(cur);
      } catch (e) { d.err(e.message); btn.disabled = false; }
    };
    const dl = d.querySelector('[data-dellayer]');
    if (dl) dl.onclick = () => flDeleteLayer(l, d.close);
  }
  // Delete a layer (Kunle, 2026-11-23: "if I create a layer and I don't want it again, there's no way I can delete the
  // layer from this TOC"): from its menu in the Layers panel, or from its Properties. A plotting layer goes as a whole
  // group (its Points, Lines and Polygon together), never one of the three alone.
  function flDeleteLayer(l, after) {
    const isPlt = l.geometry_type === 'plotting';
    if (l.plotting_role) { topMsg('This layer is part of a plotting layer: delete the plotting layer (its group menu) instead.'); return; }
    if (!l.can_manage) { topMsg(`Only the person who made ${l.alias || l.name} (or a Super Admin) can delete it.`); return; }
    const parts = isPlt ? FL.filter(x => String(x.parent_id) === String(l.id)) : [l];
    const n = parts.reduce((t, x) => t + x.features.features.length, 0);
    const c = flDialog(isPlt ? 'Delete this plotting layer?' : 'Delete this layer?', `<p style="margin:0"><b>${esc(l.alias || l.name)}</b>${isPlt ? ' (its Points, Lines and Polygon)' : ''} and its ${n} shape(s) leave every map.${l.local ? ' The layer is only on this computer: it is taken off this map (a file already saved stays where you saved it).' : ' They are kept in the records (not erased).'}</p>`,
      `<button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go>${isPlt ? 'Delete plotting layer' : 'Delete layer'}</button>`, true);
    c.querySelector('[data-cancel]').onclick = c.close;
    c.querySelector('[data-go]').onclick = async () => {
      try {
        if (!l.local) await flFetch(`${FL_URL}/${l.id}`, { method: 'DELETE' });
        parts.forEach(x => { flRemoveMapLayer(x); FL.splice(FL.indexOf(x), 1);
          const k = flKey(x), g = groupOf(k); if (g) g.keys.splice(g.keys.indexOf(k), 1); delete ENTRY[k];
          if (ATTR && ATTR.e.fl === x) closeAttr(); });
        if (isPlt) { FLP.splice(FLP.indexOf(l), 1); const gi = GROUPS.findIndex(x => x.id === 'plt-' + l.id); if (gi >= 0) GROUPS.splice(gi, 1); }
        if (l.local) { flLocalKeep(); flHandle(l.id, null); }
        renderToc(); flTargetUi(); flPlotUi(); c.close(); if (after) after(); topMsg(isPlt ? 'Plotting layer deleted.' : 'Layer deleted.');
      } catch (e) { c.err(e.message); }
    };
  }

  /* --- the plotting (X / Y or bearing and distance) saved into a layer; by default it stays the plan's Plotting layer --- */
  // The plotting as a plotting layer takes it: each beacon (its number, or X1, X2 ... when it has none), each line
  // between beacons (bearing and distance in the grid), and the plot when the polygon is closed. A plot digitized by
  // hand on the map (fewer than three beacons) gives its corners as X1, X2 ...
  function flPlotPayload(plotNo) {
    const code = gridCode(), f2 = n => +n.toFixed(2), f3 = n => +n.toFixed(3);
    let pts = SV.filter(o => o.lon !== undefined && !o.bad).map((o, i) => ({ lon: o.lon, lat: o.lat, x: o.x, y: o.y, z: o.z ?? null, beacon_no: o.beacon || 'X' + (i + 1), auto: !o.beacon }));
    let closed = POLY;
    if (pts.length < 3) {
      const dig = [...DRAWN].reverse().find(f => f.type === 'polygon') || [...DRAWN].reverse().find(f => f.type === 'line');
      if (dig) { pts = dig.coords.map((c, i) => { const [x, y] = toXY(code, c[0], c[1]); return { lon: c[0], lat: c[1], x, y, beacon_no: 'X' + (i + 1), auto: true }; }); closed = dig.type === 'polygon'; }
    }
    if (!pts.length) return { error: 'Plot the beacons first.' };
    const pairs = pts.slice(1).map((o, i) => [pts[i], o]); if (closed && pts.length >= 3) pairs.push([pts[pts.length - 1], pts[0]]);
    const area = closed && pts.length >= 3 ? Math.abs(pts.reduce((t, o, i) => { const n = pts[(i + 1) % pts.length]; return t + o.x * n.y - n.x * o.y; }, 0) / 2) : null;
    return {
      points: pts.map(o => ({ lon: o.lon, lat: o.lat, beacon_no: o.beacon_no, x: f3(o.x), y: f3(o.y), z: o.z == null || o.z === '' ? null : +o.z, auto: o.auto })),
      lines: pairs.map(([a, b]) => ({ from: a.beacon_no, to: b.beacon_no, coords: [[a.lon, a.lat], [b.lon, b.lat]], auto: a.auto || b.auto,
        bearing: wcb((Math.atan2(b.x - a.x, b.y - a.y) * 180 / Math.PI + 360) % 360), distance: f2(Math.hypot(b.x - a.x, b.y - a.y)),
        from_x: f3(a.x), from_y: f3(a.y), from_z: a.z == null || a.z === '' ? null : +a.z,
        to_x: f3(b.x), to_y: f3(b.y), to_z: b.z == null || b.z === '' ? null : +b.z })),
      polygon: area === null ? null : { ring: [...pts.map(o => [o.lon, o.lat]), [pts[0].lon, pts[0].lat]], plot_no: plotNo || null, area_sqm: f2(area), area_ha: +(area / 10000).toFixed(4) },
    };
  }
  const flPlanPlotNo = () => (root.closest('form')?.querySelector('[name=plot_no]')?.value || '').trim();
  function flPlotSave(p) {
    const pl = flPlotPayload(flPlanPlotNo());
    if (pl.error) { topMsg(pl.error); return; }
    const body = `<p class="spc-fl-note" style="margin:0">The plotting goes into <b>${esc(p.alias || p.name)}</b>. A beacon or line already in it (same number, or the same place when it has none) is kept once.</p>
      <table class="spc-fl-t"><tbody>
        <tr><td><b>Points</b></td><td>${pl.points.length} beacon(s): ${esc(pl.points.slice(0, 8).map(o => o.beacon_no).join(', '))}${pl.points.length > 8 ? ' …' : ''}</td></tr>
        <tr><td><b>Lines</b></td><td>${pl.lines.length} line(s), each with its bearing and distance</td></tr>
        <tr><td><b>Polygon</b></td><td>${pl.polygon ? `the plot, ${fmt(pl.polygon.area_sqm, 2)} m² (${fmt(pl.polygon.area_ha, 4)} ha)` : 'none: the polygon is not closed (use Create polygon first to add the plot)'}</td></tr>
      </tbody></table>
      ${pl.polygon ? `<label>Plot No.<input type="text" data-plotno maxlength="100" value="${esc(pl.polygon.plot_no || '')}" placeholder="e.g. 12"></label>` : ''}`;
    const d = flDialog(`<i class="fas fa-layer-group" style="color:${esc(p.color)}"></i> Save the plotting · ${esc(p.alias || p.name)}`, body,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-floppy-disk"></i> Save</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; btn.disabled = true; d.err('');
      if (pl.polygon) pl.polygon.plot_no = d.querySelector('[data-plotno]').value.trim() || null;
      if (p.local) {
        try {
          const r = flPlotLocal(p, pl); d.close();
          topMsg(`${p.alias || p.name}: ${r.points} new beacon(s)${r.points_kept ? ` (${r.points_kept} already there)` : ''}, ${r.lines} new line(s)${r.lines_kept ? ` (${r.lines_kept} already there)` : ''}${r.polygon === 'added' ? ', the plot' : r.polygon === 'kept' ? ', the plot was already there' : ''}. Writing the file…`);
          flLocalSave(p).catch(e => topMsg(`${p.alias || p.name}: the plotting is on the map, but the file was not made: ${e.message} Use Save to this computer in its group menu.`));
        } catch (e) { d.err(e.message); btn.disabled = false; }
        return;
      }
      try {
        const j = await flFetch(`${FL_URL}/${p.id}/plot`, { method: 'POST', json: Object.assign({ plotting: pl }, FL_PLAN ? { plan: FL_PLAN } : {}) });
        flApplyParts(j.parts); d.close();
        const r = j.result;
        topMsg(`${p.alias || p.name}: ${r.points} new beacon(s)${r.points_kept ? ` (${r.points_kept} already there)` : ''}, ${r.lines} new line(s)${r.lines_kept ? ` (${r.lines_kept} already there)` : ''}${r.polygon === 'added' ? ', the plot' : r.polygon === 'kept' ? ', the plot was already there' : ''}.`);
      } catch (e) { d.err(e.message); btn.disabled = false; }
    };
  }
  // The plotting into a plotting layer kept on this computer: the same rules as KLAES (PlottingLayers::save): a beacon
  // already there (same number, or the same place when it has none) and a line already there (same two beacons, either
  // way round) are kept once, the same plot shape once; a plot no. already used for a different shape is refused.
  function flPlotLocal(p, pl) {
    const part = r => FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === r);
    const P = part('points'), L = part('lines'), G = part('polygon');
    if (!P || !L || !G) throw new Error('The plotting layer is missing one of its three layers.');
    const key = v => { const t = String(v ?? '').replace(/\s+/g, ' ').trim().toLowerCase(); return t || null; };
    const at = c => (+c[0]).toFixed(7) + ',' + (+c[1]).toFixed(7);
    const lineKey = (v, g, byPlace) => { const a = key(v.from_beacon), b = key(v.to_beacon);
      if (!byPlace && a !== null && b !== null) return [a, b].sort().join('|');
      const cs = g.coordinates; return '@' + [at(cs[0]), at(cs[cs.length - 1])].sort().join('|'); };
    const ringKey = g => { const r = g.coordinates[0].slice(); if (r.length > 1 && at(r[0]) === at(r[r.length - 1])) r.pop(); return r.map(at).sort().join(';'); };
    // Each field gets the value from the plotting, or its Default Value.
    const values = (l, inp) => Object.fromEntries((l.fields || []).map(f => [f.name, f.type === 'image' ? null : inp[f.name] ?? (f.default === '' ? null : f.default ?? null)]));
    let seq = Date.now();
    const add = (l, geometry, vals) => { const fid = ++seq; l.features.features.push({ type: 'Feature', id: fid, geometry,
      properties: { ...vals, _fid: fid, _layer: l.id, _mine: true, _by: 'this computer', _at: new Date().toLocaleString('en-GB') } }); };
    const res = { points: 0, points_kept: 0, lines: 0, lines_kept: 0, polygon: 'none' };
    // The plot first: a refused plot no. leaves the layers as they were.
    let poly = null;
    if (pl.polygon) {
      const g = { type: 'Polygon', coordinates: [pl.polygon.ring] }, rk = ringKey(g), no = key(pl.polygon.plot_no);
      const same = G.features.features.find(f => ringKey(f.geometry) === rk);
      if (!same && no !== null && G.features.features.some(f => key(f.properties.plot_no) === no)) throw new Error(`Plot ${pl.polygon.plot_no} is already in ${p.alias || p.name} with a different shape.`);
      poly = same ? null : g;
      res.polygon = same ? 'kept' : 'added';
    }
    const bt = (P.fields || []).find(f => f.name === 'beacon_type'), fillType = bt && !bt.domain && bt.type === 'text';
    const seenP = new Set(); P.features.features.forEach(f => { const k = key(f.properties.beacon_no); if (k !== null) seenP.add(k); seenP.add('@' + at(f.geometry.coordinates)); });
    pl.points.forEach((o, i) => {
      const g = { type: 'Point', coordinates: [o.lon, o.lat] }, k = (!o.auto ? key(o.beacon_no) : null) ?? '@' + at(g.coordinates);
      if (seenP.has(k)) { res.points_kept++; return; }
      const inp = { beacon_no: o.beacon_no, x: o.x, y: o.y, z: o.z }; if (fillType && i === 0) inp.beacon_type = 'Reference (X1)';
      add(P, g, values(P, inp)); res.points++; seenP.add(k); seenP.add('@' + at(g.coordinates));
    });
    const seenL = new Set(); L.features.features.forEach(f => { seenL.add(lineKey(f.properties, f.geometry, false)); seenL.add(lineKey({}, f.geometry, true)); });
    pl.lines.forEach(o => {
      const g = { type: 'LineString', coordinates: o.coords }, v = { from_beacon: o.from, to_beacon: o.to, bearing: o.bearing, distance: o.distance,
        from_x: o.from_x, from_y: o.from_y, from_z: o.from_z, to_x: o.to_x, to_y: o.to_y, to_z: o.to_z }, k = lineKey(v, g, o.auto);
      if (seenL.has(k)) { res.lines_kept++; return; }
      add(L, g, values(L, v)); res.lines++; seenL.add(k); seenL.add(lineKey({}, g, true));
    });
    if (poly) add(G, poly, values(G, { plot_no: pl.polygon.plot_no, area_sqm: pl.polygon.area_sqm, area_ha: pl.polygon.area_ha }));
    [P, L, G].forEach(l => { l.unsaved = true; flRefreshLayer(l); });
    flLocalKeep();
    return res;
  }
  function flPlotUi() {
    if (!FL_URL || MODE === 'check' && root.dataset.review === '1') return;
    let box = $('flPlot');
    const anchor = $('svBrg'); if (!anchor) return;
    if (!box) {
      box = document.createElement('div'); box.className = 'spc-fl-plot'; box.id = 'spc-flPlot';
      box.innerHTML = '<i class="fas fa-layer-group"></i> Plot into <select id="spc-flPlotSel" aria-label="Layer to plot into"></select>'
        + ' <button type="button" class="spc-btn" id="spc-flPlotNew" title="A plotting layer: Points, Lines and Polygon in one"><i class="fas fa-plus"></i> New plotting layer</button>'
        + ' <button type="button" class="spc-btn spc-plot" id="spc-flPlotSave" hidden><i class="fas fa-floppy-disk"></i> Save the plotting to this layer</button>'
        + '<div class="spc-fl-note" id="spc-flPlotHint" hidden style="flex-basis:100%;font-weight:500"></div>';
      anchor.parentNode.insertBefore(box, anchor);
      $('flPlotNew').onclick = () => flEditor(null, { type: 'plotting' });
      $('flPlotSel').onchange = () => {
        const v = $('flPlotSel').value, p = v.startsWith('p') ? FLP.find(x => 'p' + x.id === v) : null;
        $('flPlotSave').hidden = !v;
        $('flPlotHint').hidden = !p;
        if (p) $('flPlotHint').innerHTML = `Beacons go into <b>Points</b>, the lines into <b>Lines</b> and the closed plot into <b>Polygon</b> of ${esc(p.alias || p.name)}.`
          + (p.local ? ' It is kept on this computer: Save the plotting to this layer writes the file (it does not go in with the plan).' : MODE === 'digital' ? ' They also go in with the plan when it is submitted.' : '');
      };
      $('flPlotSave').onclick = () => {
        const v = $('flPlotSel').value;
        if (v.startsWith('p')) { const p = FLP.find(x => 'p' + x.id === v); if (p) flPlotSave(p); return; }
        const l = FL.find(x => String(x.id) === v); if (!l) return;
        const pts = SV.filter(o => o.lon !== undefined && !o.bad).map(o => [o.lon, o.lat]);
        if (l.geometry_type === 'polygon' && pts.length < 3) { topMsg('Plot at least three beacons first.'); return; }
        if (l.geometry_type === 'line' && pts.length < 2) { topMsg('Plot at least two beacons first.'); return; }
        if (l.geometry_type === 'point' && !pts.length) { topMsg('Plot a beacon first.'); return; }
        const geometry = l.geometry_type === 'polygon' ? { type: 'Polygon', coordinates: [[...pts, pts[0]]] } : l.geometry_type === 'line' ? { type: 'LineString', coordinates: pts } : { type: 'Point', coordinates: pts[0] };
        flAttrForm(l, null, geometry);
      };
      // Submit (Digital Plotting): the plotting layer's Points, Lines and Polygon go with the plan.
      const fm = MODE === 'digital' ? root.closest('form') : null;
      if (fm) fm.addEventListener('submit', e => {
        fm.querySelectorAll('[data-plt-in]').forEach(i => i.remove());
        const v = $('flPlotSel').value;
        if (e.defaultPrevented || !v.startsWith('p')) return;
        if (FLP.find(x => 'p' + x.id === v)?.local) return;   // kept on this computer: not sent to KLAES
        const pl = flPlotPayload(flPlanPlotNo());
        if (pl.error) return;
        [['plotting_layer', v.slice(1)], ['plotting_layer_data', JSON.stringify(pl)]].forEach(([n, val]) => {
          const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = val; i.setAttribute('data-plt-in', ''); fm.appendChild(i); });
      });
    }
    const cur = $('flPlotSel').value, ls = FL.filter(l => l.geometry_type !== 'point' && !l.parent_id);
    $('flPlotSel').innerHTML = '<option value="">Plotting layer (default)</option>'
      + (FLP.length ? `<optgroup label="Plotting layers (points + lines + polygon)">${FLP.map(p => `<option value="p${p.id}" ${'p' + p.id === cur ? 'selected' : ''}>${esc(p.alias || p.name)}</option>`).join('')}</optgroup>` : '')
      + (ls.length ? `<optgroup label="Single layers">${ls.map(l => `<option value="${l.id}" ${String(l.id) === cur ? 'selected' : ''}>${esc(l.alias || l.name)} · ${l.geometry_type === 'line' ? 'line' : 'polygon'}</option>`).join('')}</optgroup>` : '');
    $('flPlotSel').onchange();
  }

  /* ---------- Catalog (Kunle, 2026-11-23, Recording 88; sample 20: "let us create a catalog like this for data
   | management: the layers and database connections"): an ArcCatalog-like window. The tree on the left has the
   | KLAES database connection (feature layers, plotting layers as datasets, domains), the Kano GIS reference layers,
   | the layers kept on this computer, and Folder Connections: folders on this computer, their sub-folders,
   | geodatabases (feature datasets and feature classes) and shapefiles. On the right: Contents, Preview (the first
   | records) and Description. Add to map, New feature class here, Connect To Folder. The browser shows a folder's own
   | name only, never its whole path. ---------- */
  const CAT_CONN_KEY = 'catalog-connections';
  const catState = { sel: null, open: new Set(['klaes', 'folders']), gdb: new Map(), conns: null };
  const catIcon = { sgdb: 'fa-database', sfds: 'fa-folder-open', klaes: 'fa-server', grp: 'fa-folder', fl: 'fa-table-cells', plt: 'fa-layer-group', dom: 'fa-list-ul', gis: 'fa-globe-africa', gisl: 'fa-map', local: 'fa-laptop',
    folders: 'fa-folder-tree', folder: 'fa-folder', gdb: 'fa-database', fds: 'fa-folder-open', gdbclass: 'fa-table-cells', shp: 'fa-file-lines', file: 'fa-file' };
  const geomOfName = g => /point/i.test(g || '') ? 'Point' : /line/i.test(g || '') ? 'Polyline' : /polygon/i.test(g || '') ? 'Polygon' : (g || '');
  async function catConns() {
    if (catState.conns) return catState.conns;
    catState.conns = ((await flHandle(CAT_CONN_KEY)) || []).filter(Boolean);
    return catState.conns;
  }
  async function catPerm(h) { try { let p = await h.queryPermission({ mode: 'read' }); if (p !== 'granted') p = await h.requestPermission({ mode: 'read' }); return p === 'granted'; } catch (_) { return false; } }
  // A node's children (loaded when it is opened).
  async function catKids(n) {
    if (n.kids) return n.kids;
    const K = [];
    if (n.kind === 'root') {
      K.push({ id: 'klaes', kind: 'klaes', name: 'KLAES (SQL Server)', type: 'Database Connection', desc: FL_PORTAL ? 'Your company\'s layers on the KLAES server (KN-MLPP-SG), seen by KLAES staff too.' : 'The KLAES server: feature layers shared with everyone, plotting layers and domains.' });
      if (GIS.length && !FL_PORTAL) K.push({ id: 'gis', kind: 'gis', name: 'Kano GIS (reference)', type: 'Reference data', desc: 'Kano GIS reference layers: never deleted from the map, only taken out of the Layers panel.' });
      else if (GIS.length) K.push({ id: 'gis', kind: 'gis', name: 'Kano GIS (reference)', type: 'Reference data', desc: 'Kano GIS reference layers.' });
      K.push({ id: 'local', kind: 'local', name: 'Layers on this computer', type: 'This browser', desc: 'Layers kept on this computer (Shapefile / File Geodatabase), not in KLAES.' });
      K.push({ id: 'folders', kind: 'folders', name: 'Folder Connections', type: 'Folder Connections', desc: 'Folders on this computer connected to the Data Catalog (Connect To Folder).' });
    } else if (n.kind === 'klaes') {
      // Geodatabases on the KLAES server first (user, 2026-11-24), then the layers not in one.
      K.push(...flSrvGdbs().map(g => ({ id: 'sg-' + g, kind: 'sgdb', name: g + '.gdb', type: 'Geodatabase (KLAES server)', g, path: 'KLAES\\' + g + '.gdb' })));
      const own = FL.filter(l => !l.local && !l.parent_id && !l.geodatabase);
      K.push(...FLP.filter(p => !p.local && !p.geodatabase).map(p => ({ id: 'plt-' + p.id, kind: 'plt', name: p.alias || p.name, type: 'Plotting layer (feature dataset)', p })));
      K.push(...own.map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: flName(l), type: `Feature class · ${geomOfName(l.geometry_type)}`, l })));
      K.push({ id: 'dom', kind: 'dom', name: 'Domains', type: 'Domains' });
    } else if (n.kind === 'sgdb' || n.kind === 'sfds') {
      const fd = n.kind === 'sfds' ? n.fd : null, at = x => !x.local && x.geodatabase === n.g && (x.feature_dataset || null) === fd;
      if (!fd) K.push(...flSrvDatasets(n.g).map(x => ({ id: 'sg-' + n.g + '/' + x, kind: 'sfds', name: x, type: 'Feature dataset', g: n.g, fd: x, path: n.path + '\\' + x })));
      K.push(...FLP.filter(at).map(p => ({ id: 'plt-' + p.id, kind: 'plt', name: p.alias || p.name, type: 'Plotting layer (Points, Lines, Polygon)', p, path: n.path + '\\' + p.name })));
      K.push(...FL.filter(l => at(l) && !l.parent_id).map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: flName(l), type: `Feature class · ${geomOfName(l.geometry_type)}`, l, path: n.path + '\\' + l.name })));
    } else if (n.kind === 'plt') {
      K.push(...FL.filter(l => String(l.parent_id) === String(n.p.id)).map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: FL_ROLE[l.plotting_role] || l.name, type: `Feature class · ${geomOfName(l.geometry_type)}`, l })));
    } else if (n.kind === 'dom') {
      try { const c = await flDomCatalog(); K.push(...c.domains.map(x => ({ id: 'd-' + x.id, kind: 'domitem', name: x.name, type: 'Coded value domain', d: x })), ...c.lists.map(x => ({ id: 't-' + x.key, kind: 'domitem', name: x.label, type: `KLAES lookup list · ${x.group}`, d: x }))); }
      catch (e) { K.push({ id: 'dom-err', kind: 'file', name: 'The domains could not be read: ' + e.message, type: '' }); }
    } else if (n.kind === 'gis') {
      K.push(...Object.values(ENTRY).filter(e => e.gis).map(e => ({ id: 'g-' + e.key, kind: 'gisl', name: e.name, type: `Reference layer · ${({ pt: 'Point', line: 'Polyline', poly: 'Polygon' })[e.kind] || ''}`, e })));
    } else if (n.kind === 'local') {
      K.push(...FLP.filter(p => p.local).map(p => ({ id: 'plt-' + p.id, kind: 'plt', name: p.alias || p.name, type: 'Plotting layer (on this computer)', p })));
      K.push(...FL.filter(l => l.local && !l.parent_id).map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: flName(l), type: `${l.local === 'gdb' ? 'File Geodatabase' : 'Shapefile'} feature class · ${geomOfName(l.geometry_type)}`, l })));
    } else if (n.kind === 'folders') {
      (await catConns()).forEach((h, i) => K.push({ id: 'conn-' + i, kind: 'folder', name: h.name, type: 'Folder connection', h, path: h.name, conn: i }));
    } else if (n.kind === 'folder') {
      if (!(await catPerm(n.h))) { K.push({ id: n.id + '-np', kind: 'file', name: 'Not allowed to read this folder: click it again to allow.', type: '' }); return K; }
      const dirs = [], gdbs = [], shps = new Map(), files = [];
      for await (const [name, e] of n.h.entries()) {
        if (e.kind === 'directory') (/\.gdb$/i.test(name) ? gdbs : dirs).push([name, e]);
        else { const m = name.match(/^(.*)\.(shp|dbf|prj|cpg|shx|sbn|sbx|xml)$/i); if (m) { const k = m[1]; if (!shps.has(k)) shps.set(k, {}); shps.get(k)[m[2].toLowerCase()] = e; }
          else if (/\.(geojson|json|kml|kmz|zip|dwg|dxf|mxd|tif|tiff|csv|txt|xlsx)$/i.test(name)) files.push([name, e]); }
      }
      const by = a => a.sort((x, y) => x[0].localeCompare(y[0], 'en', { numeric: true }));
      by(dirs).forEach(([name, h]) => K.push({ id: n.id + '/' + name, kind: 'folder', name, type: 'Folder', h, path: n.path + '\\' + name }));
      by(gdbs).forEach(([name, h]) => K.push({ id: n.id + '/' + name, kind: 'gdb', name, type: 'File Geodatabase', h, path: n.path + '\\' + name }));
      [...shps.entries()].filter(([, p]) => p.shp).sort((a, b) => a[0].localeCompare(b[0])).forEach(([base, p]) => K.push({ id: n.id + '/' + base + '.shp', kind: 'shp', name: base + '.shp', type: 'Shapefile', parts: p, path: n.path + '\\' + base + '.shp' }));
      by(files).forEach(([name, h]) => K.push({ id: n.id + '/' + name, kind: 'file', name, type: (name.split('.').pop() || '').toUpperCase() + ' file', h, path: n.path + '\\' + name }));
    } else if (n.kind === 'gdb') {
      const cat = await catGdb(n);
      const sets = {}; cat.layers.forEach(l => (sets[l.dataset || ''] = sets[l.dataset || ''] || []).push(l));
      Object.keys(sets).filter(Boolean).sort().forEach(ds => K.push({ id: n.id + '/' + ds, kind: 'fds', name: ds, type: 'Feature dataset', gdb: n, layers: sets[ds], path: n.path + '\\' + ds }));
      (sets[''] || []).forEach(l => K.push({ id: n.id + '/' + l.name, kind: 'gdbclass', name: l.name, type: `File Geodatabase feature class · ${geomOfName(l.geometry)}`, gdb: n, l, path: n.path + '\\' + l.name }));
    } else if (n.kind === 'fds') {
      n.layers.forEach(l => K.push({ id: n.id + '/' + l.name, kind: 'gdbclass', name: l.name, type: `File Geodatabase feature class · ${geomOfName(l.geometry)}`, gdb: n.gdb, l, ds: n.name, path: n.path + '\\' + l.name }));
    }
    n.kids = K;
    return K;
  }
  // A geodatabase in a connected folder: read once by GDAL on the server (zipped here; nothing is kept there).
  async function catGdb(n) {
    if (catState.gdb.has(n.id)) return catState.gdb.get(n.id);
    if (!GDB_URL) throw new Error('Geodatabases cannot be read here.');
    const parts = {};
    for await (const [name, e] of n.h.entries()) if (e.kind === 'file') parts[n.name + '/' + name] = new Uint8Array(await (await e.getFile()).arrayBuffer());
    const fd = new FormData(); fd.append('gdb', await zipDeflate(parts), n.name + '.zip');
    const cat = await postJson(GDB_URL, fd);
    catState.gdb.set(n.id, cat);
    return cat;
  }
  // A feature class / shapefile / file read as a FeatureCollection in latitude / longitude (for Preview and Add to map).
  async function catRead(n) {
    if (n.kind === 'fl') return { type: 'FeatureCollection', features: n.l.features.features };
    // Kano GIS (user, 2026-11-25: "I click on beacons, nothing is showing"): the whole layer from the server's tables,
    // not the map tiles (those hold only what is on the screen). A big layer comes as an even sample.
    if (n.kind === 'gisl') {
      if (!GIS_TABLE_URL) return { type: 'FeatureCollection', features: n.e.feats().slice(0, 2000) };
      const j = await flFetch(GIS_TABLE_URL.replace('__LAYER__', n.e.gis) + '/preview');
      const fc = { type: 'FeatureCollection', features: j.features || [] }; fc._truncated = j.total > j.shown ? j.total : 0; return fc;
    }
    if (n.kind === 'gdbclass') {
      const cat = await catGdb(n.gdb), res = await postJson(GDB_READ, JSON.stringify({ token: cat.token, layers: [n.l.name], bbox: null })), l = res.layers[0];
      const fc = toLatLon(l.fc, systemOf(l.crs), l.crs_wkt); fc.fileName = n.l.name; fc._truncated = l.truncated ? l.count : 0; return fc;
    }
    if (n.kind === 'shp') { const files = await Promise.all(Object.values(n.parts).map(e => e.getFile())); return (await readLayerFiles(files.filter(f => /\.(shp|dbf|prj|cpg)$/i.test(f.name))))[0]; }
    if (n.kind === 'file' && n.h) return (await readLayerFiles([await n.h.getFile()]))[0];
    return null;
  }
  /* Preview › Geography (user, 2026-11-24, ArcCatalog screenshots: "the preview should display the map"): the shapes
   | drawn on a plain white page, like ArcCatalog's Preview. A plotting layer, feature dataset or geodatabase draws
   | every feature class in it together; a feature class or shapefile draws its own shapes. */
  const CAT_PV_ONE = ['fl', 'gisl', 'gdbclass', 'shp', 'file'], CAT_PV_SETS = ['plt', 'sgdb', 'sfds', 'gdb', 'fds'];
  async function catReadAll(n) {
    const fl = l => ({ name: flName(l), fc: { type: 'FeatureCollection', features: l.features?.features || [] } });
    const under = p => FL.filter(l => String(l.parent_id) === String(p.id));
    if (n.kind === 'plt') return under(n.p).map(fl);
    if (n.kind === 'sgdb' || n.kind === 'sfds') {
      const at = x => !x.local && x.geodatabase === n.g && (n.kind === 'sgdb' || (x.feature_dataset || null) === n.fd);
      return [...FLP.filter(at).flatMap(under), ...FL.filter(l => at(l) && !l.parent_id && l.geometry_type !== 'plotting')].map(fl);
    }
    if (n.kind === 'gdb' || n.kind === 'fds') {
      const cat = await catGdb(n.kind === 'gdb' ? n : n.gdb), names = (n.kind === 'fds' ? n.layers : cat.layers).map(l => l.name).slice(0, 50);
      if (!names.length) return [];
      const res = await postJson(GDB_READ, JSON.stringify({ token: cat.token, layers: names, bbox: null }));
      return (res.layers || []).filter(l => l && l.fc).map((l, i) => { const fc = toLatLon(l.fc, systemOf(l.crs), l.crs_wkt); fc._truncated = l.truncated ? l.count : 0; return { name: l.name || names[i], fc }; });
    }
    const fc = await catRead(n);
    return fc ? [{ name: n.name, fc }] : [];
  }
  // The shapes as one SVG (longitude squeezed by the cosine of the middle latitude, so plots keep their shape).
  function catGeoSvg(sets) {
    const MAX = 20000, cols = ['#b91c1c', '#1d4ed8', '#047857', '#7c3aed', '#c2410c', '#0e7490'], lineCols = ['#000', '#1d4ed8', '#047857', '#7c3aed', '#c2410c', '#0e7490'];
    const walk = (g, fn) => { if (!g) return; const c = g.coordinates;
      if (g.type === 'Point') fn(c); else if (g.type === 'MultiPoint' || g.type === 'LineString') c.forEach(fn);
      else if (g.type === 'MultiLineString' || g.type === 'Polygon') c.forEach(r => r.forEach(fn));
      else if (g.type === 'MultiPolygon') c.forEach(p => p.forEach(r => r.forEach(fn)));
      else if (g.type === 'GeometryCollection') (g.geometries || []).forEach(x => walk(x, fn)); };
    let n = 0, a = Infinity, b = Infinity, c = -Infinity, e = -Infinity;
    const use = sets.map(s => { const fs = (s.fc.features || []).filter(f => f.geometry).slice(0, Math.max(0, MAX - n)); n += fs.length; return { ...s, fs }; });
    use.forEach(s => s.fs.forEach(f => walk(f.geometry, p => { if (!isFinite(p[0]) || !isFinite(p[1])) return; a = Math.min(a, p[0]); c = Math.max(c, p[0]); b = Math.min(b, p[1]); e = Math.max(e, p[1]); })));
    if (!n || !isFinite(a)) return null;
    const k = Math.cos((b + e) / 2 * Math.PI / 180), w = Math.max((c - a) * k, 1e-9), h = Math.max(e - b, 1e-9), S = 1000 / Math.max(w, h);
    const X = p => ((p[0] - a) * k * S).toFixed(2), Y = p => ((e - p[1]) * S).toFixed(2), P = p => X(p) + ' ' + Y(p);
    const ring = (r, close) => r.length ? 'M' + r.map(P).join('L') + (close ? 'Z' : '') : '';
    const path = g => g.type === 'LineString' ? ring(g.coordinates) : g.type === 'MultiLineString' ? g.coordinates.map(r => ring(r)).join('')
      : g.type === 'Polygon' ? g.coordinates.map(r => ring(r, true)).join('') : g.type === 'MultiPolygon' ? g.coordinates.map(p => p.map(r => ring(r, true)).join('')).join('')
      : g.type === 'GeometryCollection' ? (g.geometries || []).map(path).join('') : '';
    const pts = g => g.type === 'Point' ? [g.coordinates] : g.type === 'MultiPoint' ? g.coordinates : g.type === 'GeometryCollection' ? (g.geometries || []).flatMap(pts) : [];
    const layer = (s, i, want) => {
      const col = cols[i % cols.length], d = s.fs.filter(f => want(f.geometry.type)).map(f => f.geometry);
      if (!d.length) return '';
      const kind = want('Point') ? 'pt' : want('Polygon') ? 'poly' : 'line';
      const body = kind === 'pt' ? d.flatMap(pts).map(p => `<circle cx="${X(p)}" cy="${Y(p)}" r="3"/>`).join('')
        : `<path d="${d.map(path).join('')}"/>`;
      const style = kind === 'pt' ? `fill="${col}" stroke="#fff" stroke-width="1"` : kind === 'poly' ? 'fill="#ffffbe" stroke="#000" stroke-width="1.4" fill-rule="evenodd"' : `fill="none" stroke="${lineCols[use.slice(0, i).filter(x => x.fs.some(f => isLine(f.geometry.type))).length % lineCols.length]}" stroke-width="1.4"`;
      return `<g class="cw-${kind}" ${style}><title>${esc(s.name)}</title>${body}</g>`;
    };
    const isPoly = t => /Polygon/.test(t), isLine = t => /LineString/.test(t), isPt = t => /Point/.test(t);
    const svg = use.map((s, i) => layer(s, i, isPoly)).join('') + use.map((s, i) => layer(s, i, isLine)).join('') + use.map((s, i) => layer(s, i, isPt)).join('');
    const total = sets.reduce((t, s) => t + (s.fc._truncated || (s.fc.features || []).length), 0);
    return { svg, w: w * S, h: h * S, n, total };
  }
  async function catAddToMap(n) {
    if (n.kind === 'fl' || n.kind === 'plt') {
      const ls = n.kind === 'plt' ? FL.filter(l => String(l.parent_id) === String(n.p.id)) : [n.l];
      ls.forEach(l => { const e = ENTRY[flKey(l)]; if (e) { e.on = true; applyVis(e, true); } });
      renderToc(); const e = ENTRY[flKey(ls[0])]; if (e) zoomEntry(e); topMsg(`${n.name}: on the map.`); return;
    }
    if (n.kind === 'gisl') { if (REF_OUT.some(x => x.key === n.e.key)) refPutBack(n.e.key); else { n.e.on = true; applyVis(n.e, true); renderToc(); } topMsg(`${n.name}: on the map.`); return; }
    const fc = await catRead(n); if (!fc) { topMsg('This item cannot go on the map.'); return; }
    if (!fc.features.length) { topMsg(`${n.name}: no shapes.`); return; }
    fc.fileName = fc.fileName || n.name; addLayer(fc);
    if (n.kind === 'gdbclass') { const id = LYR[LYR.length - 1].id, gname = n.gdb.name.replace(/\.gdb$/i, '') + (n.ds ? ' › ' + n.ds : ''); let g = GROUPS.find(x => x.user && x.name === gname);
      if (!g) { g = { id: 'grp' + (++groupSeq), name: gname, on: true, open: true, keys: [], user: true }; GROUPS.unshift(g); } const f = groupOf(id); if (f) f.keys.splice(f.keys.indexOf(id), 1); g.keys.push(id); renderToc(); applyOrder(); }
    topMsg(`${n.name}: added to the map${fc._truncated ? ` (the first ${fc.features.length.toLocaleString()} of ${fc._truncated.toLocaleString()})` : ''}.`);
  }
  // New feature class here: Create Feature with Save to already set to this place.
  function catNewClass(n) {
    if (n.kind === 'klaes') return flEditor(null, { storePreset: { st: 'server' } });
    if (n.kind === 'sgdb') return flEditor(null, { storePreset: { st: 'srvgdb', sg: n.g } });
    if (n.kind === 'sfds') return flEditor(null, { storePreset: { st: 'srvgdb', sg: n.g, fd: n.fd } });
    if (n.kind === 'folder') return flEditor(null, { storePreset: { st: 'shp', loc: { kind: 'dir', handle: n.h } } });
    if (n.kind === 'gdb') return flEditor(null, { storePreset: { st: 'gdb', loc: { kind: 'gdb', handle: n.h } } });
    if (n.kind === 'fds') return flEditor(null, { storePreset: { st: 'gdb', loc: { kind: 'gdb', handle: n.gdb.h }, fd: n.name } });
  }
  function catDescribe(n) {
    const rows = [['Name', n.name], ['Type', n.type || '']];
    if (n.path) rows.push(['Location', '…\\' + n.path]);
    if (n.kind === 'fl') { const l = n.l; rows.push(['Geometry', geomOfName(l.geometry_type)], ['Records', l.features.features.length], ['Fields', (l.fields || []).map(f => `${f.name} (${(FL_TYPES[f.type] || [f.type])[0]})`).join(', ') || 'none'], ['Kept', l.local ? (l.local === 'gdb' ? `${l.gdb || l.name}.gdb${l.fd ? '\\' + l.fd : ''}` : 'Shapefile') + ' on this computer' : 'KLAES server'], ['Made by', l.created_by_name || '—']); }
    if (n.kind === 'plt') rows.push(['Holds', 'Points, Lines and Polygon']);
    if (n.kind === 'sgdb') rows.push(['Kept', 'On the KLAES server (SQL Server)'], ['Feature datasets', flSrvDatasets(n.g).join(', ') || '(none)'],
      ['Feature classes', FL.filter(l => !l.local && l.geodatabase === n.g && l.geometry_type !== 'plotting').length], ['Download', 'Download geodatabase (.gdb): the whole geodatabase as a File Geodatabase']);
    if (n.kind === 'sfds') rows.push(['Geodatabase', n.g + '.gdb (KLAES server)']);
    if (n.kind === 'gdbclass') rows.push(['Geometry', geomOfName(n.l.geometry)], ['Records', (n.l.count ?? '').toLocaleString()], ['Coordinate system', n.l.crs || '—'], ['Feature dataset', n.ds || '(none)']);
    if (n.kind === 'gisl') rows.push(['Source', 'Kano GIS (KLAES)'], ['Note', 'Reference: never deleted from the map']);
    if (n.kind === 'shp') rows.push(['Files', Object.keys(n.parts).map(x => '.' + x).join(' ')]);
    if (n.kind === 'domitem') rows.push(['Kind', n.d.group ? 'KLAES lookup list (read live)' : 'Saved on the maps']);
    if (n.desc) rows.push(['About', n.desc]);
    return `<table class="spc-fl-t"><tbody>${rows.map(([k, v]) => `<tr><td style="width:150px"><b>${esc(k)}</b></td><td>${esc(v)}</td></tr>`).join('')}</tbody></table>`;
  }
  async function openCatalogWindow() {
    // Named "Data Catalog" (user, 2026-11-24).
    const ROOT = { id: 'root', kind: 'root', name: 'Data Catalog' };
    const d = flDialog('<i class="fas fa-folder-tree" style="color:#1d4ed8"></i> Data Catalog',
      `<div class="spc-catw">
        <div class="spc-catw-bar"><span>Location:</span><input type="text" data-cw-loc readonly aria-label="Location">
          <button type="button" class="spc-lp-btn" data-cw-up title="Up one level"><i class="fas fa-arrow-up"></i></button>
          <button type="button" class="spc-lp-btn" data-cw-conn title="Connect To Folder" ${flCanPick() ? '' : 'disabled'}><i class="fas fa-folder-plus"></i> Connect To Folder</button>
          <button type="button" class="spc-lp-btn" data-cw-refresh title="Refresh"><i class="fas fa-rotate"></i></button></div>
        <div class="spc-catw-main"><div class="spc-catw-tree" data-cw-tree role="tree" aria-label="Data Catalog Tree"></div>
          <div class="spc-catw-right"><div class="spc-fl-tabs" role="tablist"><button type="button" data-cw-tab="contents">Contents</button><button type="button" data-cw-tab="preview">Preview</button><button type="button" data-cw-tab="description">Description</button></div>
            <div class="spc-catw-pane" data-cw-pane></div>
            <div class="spc-catw-acts"><button type="button" class="spc-lp-btn" data-cw-add disabled><i class="fas fa-plus"></i> Add to map</button><button type="button" class="spc-lp-btn" data-cw-new disabled><i class="fas fa-shapes"></i> New feature class here</button><button type="button" class="spc-lp-btn" data-cw-dl hidden><i class="fas fa-download"></i> Download geodatabase (.gdb)</button><button type="button" class="spc-lp-btn" data-cw-disc hidden><i class="fas fa-link-slash"></i> Disconnect folder</button></div></div></div>
        ${flCanPick() ? '' : '<div class="spc-fl-note">Folder Connections need Microsoft Edge or Google Chrome on the https:// address of KLAES.</div>'}</div>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    d.querySelector('.spc-fl-dlg').classList.add('wide');
    d.querySelector('[data-cancel]').onclick = d.close;
    const tree = d.querySelector('[data-cw-tree]'), pane = d.querySelector('[data-cw-pane]');
    let tab = 'contents', pv = 'geography', pvPage = 0;
    const byId = new Map([['root', ROOT]]), parent = new Map(), pvCache = new Map();
    const drawTree = async () => {
      const rows = [];
      const walk = async (n, depth) => {
        for (const c of await catKids(n)) {
          byId.set(c.id, c); parent.set(c.id, n);
          const canOpen = !['fl', 'gisl', 'gdbclass', 'shp', 'file', 'domitem'].includes(c.kind), open = catState.open.has(c.id);
          rows.push(`<div class="cw-row${catState.sel === c.id ? ' on' : ''}" data-cw="${esc(c.id)}" role="treeitem" style="padding-left:${6 + depth * 16}px">${canOpen ? `<i class="fas fa-caret-${open ? 'down' : 'right'} cw-tw" data-cw-tw="${esc(c.id)}"></i>` : '<i class="cw-tw"></i>'}<i class="fas ${catIcon[c.kind] || 'fa-file'}"></i> <span>${esc(c.name)}</span></div>`);
          if (canOpen && open) { try { await walk(c, depth + 1); } catch (e) { rows.push(`<div class="cw-row" style="padding-left:${22 + depth * 16}px;color:#b91c1c">${esc(e.message)}</div>`); } }
        }
      };
      await walk(ROOT, 0);
      tree.innerHTML = rows.join('');
      tree.querySelectorAll('[data-cw]').forEach(r => {
        r.onclick = ev => { if (ev.target.closest('[data-cw-tw]')) return; pick(r.dataset.cw); };
        r.ondblclick = () => toggle(r.dataset.cw);
      });
      tree.querySelectorAll('[data-cw-tw]').forEach(t => t.onclick = ev => { ev.stopPropagation(); toggle(t.dataset.cwTw); });
    };
    const toggle = async id => { if (catState.open.has(id)) catState.open.delete(id); else catState.open.add(id); tree.style.cursor = 'progress'; await drawTree(); tree.style.cursor = ''; };
    const drawPane = async () => {
      const n = byId.get(catState.sel) || ROOT;
      d.querySelectorAll('[data-cw-tab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.cwTab === tab)));
      d.querySelector('[data-cw-loc]').value = n === ROOT ? 'Data Catalog' : (n.path ? '…\\' + n.path : [n.name]).toString();
      d.querySelector('[data-cw-add]').disabled = !['fl', 'plt', 'gisl', 'gdbclass', 'shp', 'file'].includes(n.kind) || (n.kind === 'file' && !/\.(geojson|json|kml|zip)$/i.test(n.name));
      d.querySelector('[data-cw-new]').disabled = !['klaes', 'sgdb', 'sfds', 'folder', 'gdb', 'fds'].includes(n.kind) || (!['klaes', 'sgdb', 'sfds'].includes(n.kind) && !flCanPick());
      d.querySelector('[data-cw-dl]').hidden = n.kind !== 'sgdb';
      d.querySelector('[data-cw-disc]').hidden = n.conn === undefined;
      if (tab === 'description') { pane.innerHTML = catDescribe(n); return; }
      if (tab === 'contents') {
        pane.innerHTML = '<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> Reading…</p>';
        try {
          // A data item lists itself, as ArcCatalog's Contents does (user, 2026-11-25: "the contents is not displaying anything").
          const kids = ['fl', 'gisl', 'gdbclass', 'shp', 'file', 'domitem'].includes(n.kind) ? [n] : await catKids(n);
          kids.forEach(c => { if (c !== n) { byId.set(c.id, c); parent.set(c.id, n); } });
          pane.innerHTML = kids.length ? `<table class="spc-fl-t"><thead><tr><th>Name</th><th>Type</th></tr></thead><tbody>${kids.map(c => `<tr data-cwc="${esc(c.id)}" style="cursor:pointer"><td><i class="fas ${catIcon[c.kind] || 'fa-file'}" style="color:#64748b;width:18px"></i> ${esc(c.name)}</td><td>${esc(c.type || '')}</td></tr>`).join('')}</tbody></table>`
            : `<p class="spc-fl-note">${n.kind === 'folders' ? 'No folders connected yet: use Connect To Folder.' : ['fl', 'gisl', 'gdbclass', 'shp', 'file'].includes(n.kind) ? 'A data item: see Preview and Description.' : 'Empty.'}</p>`;
          pane.querySelectorAll('[data-cwc]').forEach(tr => { if (tr.dataset.cwc === n.id) { tr.ondblclick = () => { tab = 'preview'; drawPane(); }; return; } tr.onclick = () => pick(tr.dataset.cwc); tr.ondblclick = async () => { catState.open.add(n.id); catState.open.add(tr.dataset.cwc); catState.sel = tr.dataset.cwc; await drawTree(); drawPane(); }; });
        } catch (e) { pane.innerHTML = `<p class="spc-fl-note" style="color:#b91c1c">${esc(e.message)}</p>`; }
        return;
      }
      // A domain's Preview is its values (user, 2026-11-25: "in Domains, if I click on LGA … the preview is not working"):
      // Code and Description, 50 a page. A very large KLAES list shows its first 200 (the map's drop-down searches it).
      if (n.kind === 'domitem') {
        pane.innerHTML = '<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> Reading the values…</p>';
        const sel = n.id, k = 'dom:' + n.id;
        try {
          if (!pvCache.has(k)) pvCache.set(k, flFetch(FL_DOM_URL + '/values?' + (n.d.group ? 'list=' + encodeURIComponent(n.d.key) : 'domain=' + n.d.id)));
          let j; try { j = await pvCache.get(k); } catch (e) { pvCache.delete(k); throw e; }
          if (catState.sel !== sel || tab !== 'preview') return;
          const vals = (j.values || []).map(v => typeof v === 'object' && v ? (v.code ?? v.value ?? v.label ?? '') : v), desc = j.descriptions || [];
          const N = vals.length, PG = 50, last = Math.max(0, Math.ceil(N / PG) - 1);
          pvPage = Math.min(Math.max(0, pvPage), last);
          const from = pvPage * PG, rows = vals.slice(from, from + PG), hasDesc = desc.some(x => x != null && x !== '');
          const nav = `<span class="cw-pvnav"><button type="button" class="spc-lp-btn" data-pg="first" title="First rows" aria-label="First rows"${pvPage ? '' : ' disabled'}><i class="fas fa-backward-step"></i></button><button type="button" class="spc-lp-btn" data-pg="prev" title="Previous rows" aria-label="Previous rows"${pvPage ? '' : ' disabled'}><i class="fas fa-caret-left"></i></button><button type="button" class="spc-lp-btn" data-pg="next" title="Next rows" aria-label="Next rows"${pvPage < last ? '' : ' disabled'}><i class="fas fa-caret-right"></i></button><button type="button" class="spc-lp-btn" data-pg="last" title="Last rows" aria-label="Last rows"${pvPage < last ? '' : ' disabled'}><i class="fas fa-forward-step"></i></button>
            <span>${N ? `${(from + 1).toLocaleString()}–${(from + rows.length).toLocaleString()} ` : ''}(of ${N.toLocaleString()} value${N === 1 ? '' : 's'}${j.remote && j.total > N ? `; the first ${N.toLocaleString()} of ${(+j.total).toLocaleString()}` : ''})</span></span>`;
          pane.innerHTML = (N ? `<div class="cw-pvtable"><table class="spc-fl-t"><thead><tr><th>S/N</th><th>Code</th>${hasDesc ? '<th>Description</th>' : ''}</tr></thead>
            <tbody>${rows.map((v, i) => `<tr><td>${from + i + 1}</td><td>${esc(v)}</td>${hasDesc ? `<td>${esc(desc[from + i] ?? '')}</td>` : ''}</tr>`).join('')}</tbody></table></div>` : '<p class="spc-fl-note">This domain has no values.</p>')
            + `<div class="cw-pvbar"><b>${esc(j.name || n.name)}</b> · ${n.d.group ? 'KLAES lookup list' : 'Coded value domain'}${nav}</div>`;
          pane.querySelectorAll('[data-pg]').forEach(b => b.onclick = () => { pvPage = { first: 0, prev: pvPage - 1, next: pvPage + 1, last }[b.dataset.pg]; drawPane(); });
        } catch (e) { if (catState.sel === sel) pane.innerHTML = `<p class="spc-fl-note" style="color:#b91c1c">${esc(e.message)}</p>`; }
        return;
      }
      // Preview: Geography (the shapes drawn, as in ArcCatalog) or Table (the records), chosen at the bottom.
      const one = CAT_PV_ONE.includes(n.kind);
      if (!one && !CAT_PV_SETS.includes(n.kind)) { pane.innerHTML = `<p class="spc-fl-note">${n.kind === 'dom' ? 'Choose a domain to see its values.' : 'Choose a feature class, shapefile, feature dataset or geodatabase to preview it.'}</p>`; return; }
      const mode = one ? pv : 'geography', sel = n.id;
      pane.innerHTML = `<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> ${mode === 'table' ? 'Reading the records…' : 'Drawing…'}</p>`;
      const bar = extra => `<div class="cw-pvbar"><label>Preview: <select data-cw-pv aria-label="Preview"><option value="geography"${mode === 'geography' ? ' selected' : ''}>Geography</option><option value="table"${mode === 'table' ? ' selected' : ''}${one ? '' : ' disabled'}>Table</option></select></label>${extra}</div>`;
      const wireBar = () => { const s = pane.querySelector('[data-cw-pv]'); if (s) s.onchange = () => { pv = s.value; pvPage = 0; drawPane(); }; };
      try {
        const srvTable = mode === 'table' && n.kind === 'gisl' && GIS_TABLE_URL;
        let sets = [];
        if (!srvTable) {
          if (!pvCache.has(n.id)) pvCache.set(n.id, one ? catRead(n).then(fc => fc ? [{ name: n.name, fc }] : []) : catReadAll(n));
          try { sets = await pvCache.get(n.id); } catch (e) { pvCache.delete(n.id); throw e; }
        }
        if (catState.sel !== sel || tab !== 'preview') return;
        if (mode === 'table') {
          const PG = 50;
          let all = sets[0]?.fc?.features || [], N = all.length, fs, cols, from;
          if (srvTable) {
            // 200 records a server page; this page's 50 from it. "Last" asks for the count first.
            const get = async p => { const k = n.id + '#' + p; if (!pvCache.has(k)) pvCache.set(k, flFetch(GIS_TABLE_URL.replace('__LAYER__', n.e.gis) + '?page=' + p)); try { return await pvCache.get(k); } catch (e) { pvCache.delete(k); throw e; } };
            let j = await get(Math.floor(Math.max(0, pvPage) * PG / 200) + 1);
            N = j.total; const lastP = Math.max(0, Math.ceil(N / PG) - 1);
            if (pvPage > lastP || pvPage < 0) { pvPage = Math.min(Math.max(0, pvPage), lastP); j = await get(Math.floor(pvPage * PG / 200) + 1); }
            if (catState.sel !== sel || tab !== 'preview') return;
            from = pvPage * PG;
            const off = from - (j.page - 1) * j.per_page, shape = ({ pt: 'Point', line: 'LineString', poly: 'Polygon' })[n.e.kind] || '';
            cols = (j.columns || []).slice(0, 20);
            fs = (j.rows || []).slice(off, off + PG).map(r => ({ geometry: { type: shape }, properties: Object.fromEntries((j.columns || []).map((c, i) => [c, r[i + 1]])) }));
          } else {
            const lastP = Math.max(0, Math.ceil(N / PG) - 1);
            pvPage = Math.min(Math.max(0, pvPage), lastP);
            from = pvPage * PG; fs = all.slice(from, from + PG);
            cols = [...new Set(all.slice(0, 500).flatMap(f => Object.keys(f.properties || {})))].filter(k => !k.startsWith('_')).slice(0, 20);
          }
          const last = Math.max(0, Math.ceil(N / PG) - 1);
          const nav = `<span class="cw-pvnav"><button type="button" class="spc-lp-btn" data-pg="first" title="First rows" aria-label="First rows"${pvPage ? '' : ' disabled'}><i class="fas fa-backward-step"></i></button><button type="button" class="spc-lp-btn" data-pg="prev" title="Previous rows" aria-label="Previous rows"${pvPage ? '' : ' disabled'}><i class="fas fa-caret-left"></i></button>
            <input type="number" min="1" max="${Math.max(1, N)}" value="${N ? from + 1 : 0}" data-pg-at aria-label="Go to record" title="Go to record"><button type="button" class="spc-lp-btn" data-pg="next" title="Next rows" aria-label="Next rows"${pvPage < last ? '' : ' disabled'}><i class="fas fa-caret-right"></i></button><button type="button" class="spc-lp-btn" data-pg="last" title="Last rows" aria-label="Last rows"${pvPage < last ? '' : ' disabled'}><i class="fas fa-forward-step"></i></button>
            <span>${N ? `${(from + 1).toLocaleString()}–${(from + fs.length).toLocaleString()} ` : ''}(of ${N.toLocaleString()}${sets[0]?.fc?._truncated ? ` read; ${sets[0].fc._truncated.toLocaleString()} in all` : ''})</span></span>`;
          pane.innerHTML = (N ? `<div class="cw-pvtable"><table class="spc-fl-t"><thead><tr><th>S/N</th><th>Shape</th>${cols.map(c => `<th>${esc(c)}</th>`).join('')}</tr></thead>
            <tbody>${fs.map((f, i) => `<tr><td>${from + i + 1}</td><td>${esc(geomOfName(f.geometry?.type))}</td>${cols.map(c => `<td>${attrCell(f.properties[c])}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : '<p class="spc-fl-note">No records.</p>') + bar(nav);
          pane.querySelectorAll('[data-pg]').forEach(b => b.onclick = () => { pvPage = { first: 0, prev: pvPage - 1, next: pvPage + 1, last }[b.dataset.pg]; drawPane(); });
          const at = pane.querySelector('[data-pg-at]'); if (at) at.onchange = () => { const v = parseInt(at.value, 10); if (v > 0) { pvPage = Math.floor((v - 1) / PG); drawPane(); } };
          wireBar(); return;
        }
        const g = catGeoSvg(sets);
        const tools = `<span class="cw-pvnav"><button type="button" class="spc-lp-btn" data-geo="in" title="Zoom in" aria-label="Zoom in"><i class="fas fa-magnifying-glass-plus"></i></button><button type="button" class="spc-lp-btn" data-geo="out" title="Zoom out" aria-label="Zoom out"><i class="fas fa-magnifying-glass-minus"></i></button><button type="button" class="spc-lp-btn" data-geo="full" title="Full extent" aria-label="Full extent"><i class="fas fa-globe"></i></button>
          <span>${g ? `${g.n.toLocaleString()} shape(s)${g.total > g.n ? ` of ${g.total.toLocaleString()}` : ''}${sets.length > 1 ? ` · ${sets.length} feature classes` : ''} · drag to pan, wheel to zoom` : ''}</span></span>`;
        if (!g) { pane.innerHTML = '<p class="spc-fl-note">No shapes to draw.</p>' + bar(''); wireBar(); return; }
        const pad = Math.max(g.w, g.h) * 0.04, full = { x: -pad, y: -pad, w: g.w + 2 * pad, h: g.h + 2 * pad };
        pane.innerHTML = `<svg class="cw-geo" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Preview of ${esc(n.name)}">${g.svg}</svg>` + bar(tools);
        wireBar();
        const svg = pane.querySelector('.cw-geo'), vb = { ...full };
        const per = () => Math.max(vb.w / (svg.clientWidth || 1), vb.h / (svg.clientHeight || 1));
        const show = () => { svg.setAttribute('viewBox', `${vb.x} ${vb.y} ${vb.w} ${vb.h}`); const r = (3.5 * per()).toFixed(3); svg.querySelectorAll('circle').forEach(c => c.setAttribute('r', r)); };
        const zoom = (f, cx, cy) => { cx ??= vb.x + vb.w / 2; cy ??= vb.y + vb.h / 2; vb.x = cx - (cx - vb.x) * f; vb.y = cy - (cy - vb.y) * f; vb.w *= f; vb.h *= f; show(); };
        const at = ev => { const m = svg.getScreenCTM(); if (!m) return [undefined, undefined]; const p = svg.createSVGPoint(); p.x = ev.clientX; p.y = ev.clientY; const q = p.matrixTransform(m.inverse()); return [q.x, q.y]; };
        svg.addEventListener('wheel', ev => { ev.preventDefault(); zoom(ev.deltaY > 0 ? 1.25 : 0.8, ...at(ev)); }, { passive: false });
        svg.ondblclick = ev => zoom(0.5, ...at(ev));
        svg.onpointerdown = ev => { if (ev.button !== 0) return; const s = per(), sx = ev.clientX, sy = ev.clientY, ox = vb.x, oy = vb.y; svg.setPointerCapture(ev.pointerId); svg.classList.add('drag');
          svg.onpointermove = m => { vb.x = ox - (m.clientX - sx) * s; vb.y = oy - (m.clientY - sy) * s; show(); };
          svg.onpointerup = svg.onpointercancel = () => { svg.onpointermove = null; svg.classList.remove('drag'); }; };
        pane.querySelectorAll('[data-geo]').forEach(b => b.onclick = () => { if (b.dataset.geo === 'full') { Object.assign(vb, full); show(); } else zoom(b.dataset.geo === 'in' ? 0.5 : 2); });
        show();
      } catch (e) { if (catState.sel === sel) { pane.innerHTML = `<p class="spc-fl-note" style="color:#b91c1c">${esc(e.message)}</p>` + bar(''); wireBar(); } }
    };
    const pick = id => { if (catState.sel !== id) pvPage = 0; catState.sel = id; tree.querySelectorAll('.cw-row').forEach(r => r.classList.toggle('on', r.dataset.cw === id)); drawPane(); };
    d.querySelectorAll('[data-cw-tab]').forEach(b => b.onclick = () => { tab = b.dataset.cwTab; drawPane(); });
    d.querySelector('[data-cw-up]').onclick = () => { const p = parent.get(catState.sel); if (p && p !== ROOT) pick(p.id); else { catState.sel = null; drawPane(); } };
    d.querySelector('[data-cw-refresh]').onclick = async () => { const n = byId.get(catState.sel); const clear = x => { if (!x) return; delete x.kids; if (x.kind === 'gdb') catState.gdb.delete(x.id); }; clear(n); ['klaes', 'local', 'folders'].forEach(k => clear(byId.get(k))); delete ROOT.kids; pvCache.clear(); await drawTree(); drawPane(); };
    d.querySelector('[data-cw-conn]').onclick = async () => {
      try {
        const h = await window.showDirectoryPicker({ id: 'spc-catalog', mode: 'readwrite', startIn: 'documents' });
        const list = await catConns(); list.push(h); await flHandle(CAT_CONN_KEY, list);
        const f = byId.get('folders'); if (f) delete f.kids; catState.open.add('folders'); catState.sel = 'conn-' + (list.length - 1);
        await drawTree(); drawPane(); topMsg(`${h.name}: connected (Folder Connections).`);
      } catch (e) { if (e && e.name !== 'AbortError') topMsg('The folder could not be connected: ' + e.message); }
    };
    d.querySelector('[data-cw-disc]').onclick = async () => {
      const n = byId.get(catState.sel); if (!n || n.conn === undefined) return;
      const list = await catConns(); list.splice(n.conn, 1); await flHandle(CAT_CONN_KEY, list);
      const f = byId.get('folders'); if (f) delete f.kids; catState.sel = 'folders'; await drawTree(); drawPane(); topMsg(`${n.name}: disconnected (nothing on the computer was changed).`);
    };
    d.querySelector('[data-cw-add]').onclick = async ev => { const b = ev.currentTarget, n = byId.get(catState.sel); if (!n) return; b.disabled = true; try { await catAddToMap(n); } catch (e) { topMsg(e.message); } b.disabled = false; };
    d.querySelector('[data-cw-new]').onclick = () => { const n = byId.get(catState.sel); if (n) { d.close(); catNewClass(n); } };
    d.querySelector('[data-cw-dl]').onclick = async ev => { const b = ev.currentTarget, n = byId.get(catState.sel); if (!n || n.kind !== 'sgdb') return;
      b.disabled = true; try { await flSrvGdbDownload(n.g); } catch (e) { topMsg('The geodatabase was not downloaded: ' + e.message); } b.disabled = false; };
    await drawTree(); drawPane();
  }
  // The Catalog button, beside Add layer.
  if ($('addLayerBtn') && !$('catalogBtn')) {
    const cb = document.createElement('button');
    cb.type = 'button'; cb.className = 'mb'; cb.id = 'spc-catalogBtn'; cb.title = 'Data Catalog: KLAES layers and domains, Kano GIS, layers on this computer, folders and geodatabases';
    cb.innerHTML = '<i class="fas fa-folder-tree"></i> Data Catalog';
    $('addLayerBtn').after(cb);
    cb.onclick = () => openCatalogWindow().catch(e => topMsg('The Data Catalog could not open: ' + e.message));
  }

  /* ---------- Layout View (user, 2026-11-25, ArcMap's Layout View, Insert menu and Layout toolbar): the map in a data
   | frame on a page, with Title, Text, Neatline, Legend, North Arrow, Scale Bar, Scale Text and Picture. Everything on
   | the page is in millimetres, drawn as one SVG over the live map (the map stays usable inside its frame). Drag to
   | move, the corner handle resizes, double-click (or right-click) for Properties, Delete removes. The scale box shows
   | the scale on the page. Export draws the page to PNG or PDF. Kept until the page is closed (not saved). ---------- */
  const PAPER = { A4: [210, 297], A3: [297, 420], A2: [420, 594], Letter: [215.9, 279.4] };
  const LO = { view: 'data', paper: 'A4', orient: 'portrait', ppm: 96 / 25.4, fit: true, els: [], sel: null, frame: null, seq: 0, pan: false, touched: false, dirty() {} };
  const PT = 25.4 / 72;   // millimetres in a point
  const loWH = () => { const [a, b] = PAPER[LO.paper]; return LO.orient === 'landscape' ? [b, a] : [a, b]; };
  const loFind = id => id === 'frame' ? LO.frame : LO.els.find(e => e.id === id);
  let loEl = null, loPage, loFrame, loSvg, loHome = null, loRaf = 0, loIdle = false, loLastDown = { id: null, t: 0 };
  LO.dirty = () => { if (LO.view === 'layout' && !loRaf) loRaf = requestAnimationFrame(() => { loRaf = 0; loDraw(); }); };
  // The legend: the layers shown on the map that have something to show.
  function loLegendItems() {
    return Object.values(ENTRY).filter(e => e.name && e.sw && effOn(e)).filter(e => { if (e.gis || !e.feats) return true; try { return e.feats().length > 0; } catch (_) { return true; } })
      .map(e => ({ name: e.name, c: e.sw[0] || '#334155', k: e.sw[1] || e.kind }));
  }
  const LO_FONT = 'font-family="Arial, Helvetica, sans-serif"';
  function loText(x, y, txt, size, o = {}) {
    const fs = size * PT, lines = String(txt).split('\n');
    return `<text x="${x}" y="${y}" ${LO_FONT} font-size="${fs.toFixed(3)}"${o.bold ? ' font-weight="bold"' : ''}${o.italic ? ' font-style="italic"' : ''} text-anchor="${o.anchor || 'start'}" fill="${esc(o.color || '#000')}">`
      + lines.map((l, i) => `<tspan x="${x}" dy="${i ? (fs * 1.2).toFixed(3) : 0}">${esc(l) || ' '}</tspan>`).join('') + '</text>';
  }
  function loElSvg(el, sc) {
    if (el.type === 'title' || el.type === 'text') return loText(el.x, el.y, el.text, el.size, { ...el, anchor: el.type === 'title' ? 'middle' : 'start' });
    if (el.type === 'stext') return loText(el.x, el.y, 'Scale 1:' + Math.round(sc).toLocaleString('en-GB'), el.size, el);
    if (el.type === 'neat') return `<rect x="${el.x}" y="${el.y}" width="${el.w}" height="${el.h}" fill="none" stroke="${esc(el.color)}" stroke-width="${el.lw}"/>`
      + `<rect x="${el.x}" y="${el.y}" width="${el.w}" height="${el.h}" fill="none" stroke="transparent" stroke-width="3" pointer-events="stroke"/>`;
    if (el.type === 'pic') return `<image href="${el.href}" x="${el.x}" y="${el.y}" width="${el.w}" height="${el.h}" preserveAspectRatio="xMidYMid meet"/>`;
    if (el.type === 'north') {
      const k = el.h / 44, rot = map ? -map.getBearing() : 0;
      return `<g transform="translate(${el.x} ${el.y}) scale(${k.toFixed(4)}) rotate(${rot.toFixed(2)} 12 22)"><text x="12" y="9" ${LO_FONT} font-size="10" font-weight="bold" text-anchor="middle">N</text>`
        + '<path d="M12 12 20 38 12 33 4 38Z" fill="#000"/><path d="M12 12 12 33 4 38Z" fill="#fff" stroke="#000" stroke-width="1.2"/></g>';
    }
    if (el.type === 'sbar') {
      const mPerMm = sc / 1000, want = el.w * mPerMm, p = Math.pow(10, Math.floor(Math.log10(want))), nice = [5, 2.5, 2, 1].map(k => k * p).find(v => v <= want) || p;
      const len = nice / mPerMm, km = nice >= 1000, seg = len / 4, fs = 8 * PT, top = el.y + fs + 1.2;
      const lab = v => (km ? v / 1000 : v).toLocaleString('en-GB', { maximumFractionDigits: 2 });
      let s = '';
      for (let i = 0; i < 4; i++) s += `<rect x="${(el.x + i * seg).toFixed(3)}" y="${top}" width="${seg.toFixed(3)}" height="1.6" fill="${i % 2 ? '#fff' : '#000'}" stroke="#000" stroke-width="0.2"/>`;
      [0, 2, 4].forEach(i => { s += loText((el.x + i * seg).toFixed(3), el.y + fs, lab(nice * i / 4), 8, { anchor: 'middle' }); });
      return s + loText((el.x + len + 2).toFixed(3), top + 1.6, km ? 'Kilometres' : 'Metres', 8);
    }
    if (el.type === 'legend') {
      const items = loLegendItems(), fs = el.size * PT, row = Math.max(fs * 1.7, 4.2), x = el.x;
      let y = el.y + fs * 1.3, s = loText(x, y, el.title || 'Legend', el.size * 1.25, { bold: true });
      y += 2;
      (items.length ? items : [{ name: '(no layers shown)', k: '' }]).forEach(it => {
        const cy = y + row / 2, c = esc(it.c || '#000');
        if (it.k === 'pt') s += `<circle cx="${x + 3}" cy="${cy}" r="1.3" fill="${c}" stroke="#fff" stroke-width="0.3"/>`;
        else if (it.k === 'line') s += `<line x1="${x}" y1="${cy}" x2="${x + 6}" y2="${cy}" stroke="${c}" stroke-width="0.7"/>`;
        else if (it.k === 'poly' || it.k === 'img') s += `<rect x="${x}" y="${cy - 1.7}" width="6" height="3.4" fill="${c}" fill-opacity="0.25" stroke="${c}" stroke-width="0.35"/>`;
        else if (it.k === 'txt') s += `<rect x="${x}" y="${cy - 1.7}" width="6" height="3.4" fill="${c}"/><text x="${x + 3}" y="${cy + 1.2}" ${LO_FONT} font-size="3" font-weight="bold" text-anchor="middle" fill="#fff">A</text>`;
        s += loText(x + (it.k ? 8.5 : 0), cy + fs * 0.35, it.name, el.size);
        y += row;
      });
      return s;
    }
    return '';
  }
  // The page as SVG. exp = for export: no guides, handles or hit areas; mapHref = the map picture for the frame.
  function loSvgBody(exp, mapHref) {
    const [W, H] = loWH(), f = LO.frame, sc = mapScale(), out = [];
    if (exp) out.push(`<rect width="${W}" height="${H}" fill="#fff"/>`);
    else out.push(`<rect x="5" y="5" width="${W - 10}" height="${H - 10}" fill="none" stroke="#9ca3af" stroke-width="0.25" stroke-dasharray="1 1"/>`);
    if (mapHref) out.push(`<image href="${mapHref}" x="${f.x}" y="${f.y}" width="${f.w}" height="${f.h}" preserveAspectRatio="none"/>`);
    out.push(`<rect x="${f.x}" y="${f.y}" width="${f.w}" height="${f.h}" fill="none" stroke="#000" stroke-width="0.35"/>`);
    if (!exp) out.push(`<rect data-el="frame" x="${f.x}" y="${f.y}" width="${f.w}" height="${f.h}" fill="none" stroke="transparent" stroke-width="${(8 / LO.ppm).toFixed(3)}" pointer-events="stroke" style="cursor:move"><title>Data frame: drag its edge to move it; double-click for its size</title></rect>`);
    // A white box behind an element (bg) is drawn from its last measured size (the content only, in data-c).
    LO.els.forEach(el => out.push(`<g data-el="${el.id}"${exp ? '' : ' style="cursor:move"'}>${el.bg && el._bb ? `<rect x="${el._bb.x - 1.5}" y="${el._bb.y - 1.5}" width="${el._bb.width + 3}" height="${el._bb.height + 3}" fill="#fff" stroke="#000" stroke-width="0.2"/>` : ''}<g data-c="1">${loElSvg(el, sc)}</g></g>`));
    return out.join('');
  }
  function loDraw() {
    if (!loEl || LO.view !== 'layout' || !LO.frame) return;
    const measure = () => loSvg.querySelectorAll('g[data-el]').forEach(g => { const el = loFind(g.dataset.el), c = g.querySelector('[data-c]'); if (el && c) { try { const b = c.getBBox(); el._bb = { x: b.x, y: b.y, width: b.width, height: b.height }; } catch (_) { /* not shown */ } } });
    const sizes = () => JSON.stringify(LO.els.filter(e => e.bg).map(e => e._bb || null)), was = sizes();
    loSvg.innerHTML = loSvgBody(false); measure();
    if (sizes() !== was) { loSvg.innerHTML = loSvgBody(false); measure(); }   // a white box follows its content
    // Hit areas (everything but a neatline, which is picked by its line), then the selection and its handle.
    loSvg.querySelectorAll('g[data-el]').forEach(g => { const el = loFind(g.dataset.el); if (el && el.type !== 'neat' && el._bb) g.insertAdjacentHTML('afterbegin', `<rect x="${el._bb.x}" y="${el._bb.y}" width="${el._bb.width}" height="${el._bb.height}" fill="transparent" pointer-events="all"/>`); });
    const s = LO.sel && loFind(LO.sel); if (!s) return;
    const b = LO.sel === 'frame' || s.type === 'neat' || s.type === 'pic' ? { x: s.x, y: s.y, width: s.w, height: s.h } : s._bb; if (!b) return;
    const hs = 7 / LO.ppm, lw = (1.2 / LO.ppm).toFixed(3), resizable = LO.sel === 'frame' || ['neat', 'pic', 'sbar', 'north'].includes(s.type);
    loSvg.insertAdjacentHTML('beforeend', `<rect x="${b.x}" y="${b.y}" width="${b.width}" height="${b.height}" fill="none" stroke="#0ea5e9" stroke-width="${lw}" stroke-dasharray="${(4 / LO.ppm).toFixed(3)} ${(3 / LO.ppm).toFixed(3)}"/>`
      + (resizable ? `<rect data-h="1" x="${b.x + b.width - hs / 2}" y="${b.y + b.height - hs / 2}" width="${hs}" height="${hs}" fill="#fff" stroke="#0ea5e9" stroke-width="${lw}" pointer-events="all" style="cursor:nwse-resize"><title>Drag to resize</title></rect>` : ''));
  }
  // Page size on the screen; the map keeps what it shows when the page is zoomed.
  function loPlace(oldPpm) {
    const [W, H] = loWH(), p = LO.ppm, f = LO.frame;
    loPage.style.width = W * p + 'px'; loPage.style.height = H * p + 'px';
    Object.assign(loFrame.style, { left: f.x * p + 'px', top: f.y * p + 'px', width: f.w * p + 'px', height: f.h * p + 'px' });
    loSvg.setAttribute('viewBox', `0 0 ${W} ${H}`); loSvg.setAttribute('width', W * p); loSvg.setAttribute('height', H * p);
    if (map) { const c = map.getCenter(), z = map.getZoom(); map.resize(); if (oldPpm && oldPpm !== p) map.jumpTo({ center: c, zoom: z + Math.log2(p / oldPpm) }); }
  }
  function loZoom(ppm) {
    const [W, H] = loWH(), old = LO.ppm;
    LO.fit = ppm == null;
    if (LO.fit) ppm = Math.min((loEl.clientWidth - 48) / W, (loEl.clientHeight - 48) / H);
    LO.ppm = Math.max(0.4, Math.min(40, ppm || old));
    loPlace(old); loDraw(); scaleTag();
    const z = $('loZoom'), pc = Math.round(LO.ppm / (96 / 25.4) * 100);
    if (z) z.innerHTML = [...new Set([pc, 25, 50, 75, 100, 150, 200, 400])].sort((a, b) => a - b).map(v => `<option value="${v}"${v === pc ? ' selected' : ''}>${v}%</option>`).join('');
  }
  function loBuild() {
    if (loEl) return;
    loEl = document.createElement('div'); loEl.className = 'spc-layout'; loEl.id = 'spc-layout'; loEl.hidden = true; loEl.setAttribute('aria-label', 'Layout View: the page');
    loEl.innerHTML = '<div class="spc-lo-stage"><div class="spc-lo-page"><div class="spc-lo-frame"></div><svg class="spc-lo-svg" xmlns="http://www.w3.org/2000/svg"></svg></div></div>';
    $('map').after(loEl);
    loPage = loEl.querySelector('.spc-lo-page'); loFrame = loEl.querySelector('.spc-lo-frame'); loSvg = loEl.querySelector('.spc-lo-svg');
    if (window.ResizeObserver) new ResizeObserver(() => { if (LO.view === 'layout' && LO.fit) loZoom(null); }).observe(loEl);
    // Pick, move and resize.
    loSvg.addEventListener('pointerdown', ev => {
      if (LO.pan || ev.button !== 0) return;
      const h = ev.target.closest('[data-h]'), g = ev.target.closest('[data-el]');
      if (!h && !g) return;
      ev.preventDefault(); ev.stopPropagation();
      const id = h ? LO.sel : g.dataset.el, it = loFind(id); if (!it) return;
      // A double-click opens its Properties (counted here: each press redraws the page, so the browser's own dblclick is lost).
      if (!h && loLastDown.id === id && Date.now() - loLastDown.t < 450) { loLastDown = { id: null, t: 0 }; loProps(id); return; }
      loLastDown = { id, t: Date.now() };
      if (LO.sel !== id) { LO.sel = id; loDraw(); }
      const sx = ev.clientX, sy = ev.clientY, o = { ...it }, ppm = LO.ppm; let moved = false;
      const mv = m => {
        const dx = (m.clientX - sx) / ppm, dy = (m.clientY - sy) / ppm;
        if (!moved && Math.hypot(m.clientX - sx, m.clientY - sy) < 3) return; moved = true;
        if (h) { if ('w' in o) it.w = Math.max(5, o.w + dx); if ('h' in o) it.h = Math.max(5, o.h + dy); }
        else { it.x = o.x + dx; it.y = o.y + dy; }
        if (id === 'frame') loPlace(); loDraw();
      };
      const up = () => { window.removeEventListener('pointermove', mv); window.removeEventListener('pointerup', up); if (moved) { if (id === 'frame') scaleTag(); loChanged(); } };
      window.addEventListener('pointermove', mv); window.addEventListener('pointerup', up);
    });
    loSvg.addEventListener('contextmenu', ev => {
      const g = ev.target.closest('[data-el]'); if (!g) return;
      ev.preventDefault(); const id = g.dataset.el; LO.sel = id; loDraw();
      const i = LO.els.findIndex(e => e.id === id);
      showMenu([{ label: 'Properties…', icon: 'fa-sliders', run: () => loProps(id) },
        ...(id === 'frame' ? [] : ['-', { label: 'Bring to Front', icon: 'fa-arrow-up', run: () => { LO.els.push(...LO.els.splice(i, 1)); loDraw(); loChanged(); } },
          { label: 'Send to Back', icon: 'fa-arrow-down', run: () => { LO.els.unshift(...LO.els.splice(i, 1)); loDraw(); loChanged(); } },
          '-', { label: 'Delete', icon: 'fa-trash-can', danger: true, run: () => loDelete(id) }])], null, ev);
    });
    // Pan the page; a click on the page (not on the map or an element) clears the selection.
    loEl.addEventListener('pointerdown', ev => {
      if (LO.pan) {
        const sx = ev.clientX, sy = ev.clientY, l0 = loEl.scrollLeft, t0 = loEl.scrollTop; loEl.classList.add('panning');
        const mv = m => { loEl.scrollLeft = l0 - (m.clientX - sx); loEl.scrollTop = t0 - (m.clientY - sy); };
        const up = () => { loEl.classList.remove('panning'); window.removeEventListener('pointermove', mv); window.removeEventListener('pointerup', up); };
        window.addEventListener('pointermove', mv); window.addEventListener('pointerup', up); ev.preventDefault(); return;
      }
      if (!loFrame.contains(ev.target) && !ev.target.closest('[data-el],[data-h]') && LO.sel) { LO.sel = null; loDraw(); }
    });
    // Delete removes the selected element (before the map's own Delete key).
    document.addEventListener('keydown', ev => {
      if (LO.view !== 'layout' || !LO.sel || LO.sel === 'frame' || !['Delete', 'Backspace'].includes(ev.key)) return;
      if (ev.target.closest && ev.target.closest('input, textarea, select, [contenteditable], .spc-fl-ovl')) return;
      ev.preventDefault(); ev.stopImmediatePropagation(); loDelete(LO.sel);
    }, true);
  }
  function loDelete(id) { LO.els = LO.els.filter(e => e.id !== id); if (LO.sel === id) LO.sel = null; loDraw(); loChanged(); }
  function loView(v) {
    if (v === LO.view || !map) return;
    loBuild();
    const mapEl = $('map'), c = map.getCenter(), z = map.getZoom(), w0 = mapEl.clientWidth || 1;
    if (v === 'layout') {
      if (!LO.frame) { const [W, H] = loWH(); LO.frame = { x: 20, y: 20, w: W - 40, h: H - 40 }; }
      loHome = document.createComment('spc-map'); mapEl.before(loHome);
      LO.view = 'layout'; loEl.hidden = false; loFrame.appendChild(mapEl);
      if (!loIdle) { loIdle = true; map.on('idle', () => LO.dirty()); map.on('rotate', () => LO.dirty()); map.on('moveend', () => { if (LO.view === 'layout' && LO.touched && Date.now() > loQuietUntil) loChanged(); }); }
      loZoom(LO.fit ? null : LO.ppm);
    } else {
      LO.view = 'data'; LO.sel = null; loHome.replaceWith(mapEl); loEl.hidden = true;
    }
    map.resize();
    map.jumpTo({ center: c, zoom: z + Math.log2((mapEl.clientWidth || 1) / w0) });   // the same ground in view
    // A saved layout opens where it was saved: its centre, scale on the page and rotation.
    if (v === 'layout' && loViewToApply) { const s = loViewToApply; loViewToApply = null;
      map.jumpTo({ center: s.center, bearing: s.bearing || 0, zoom: Math.log2(40075016.686 * Math.cos(s.center[1] * Math.PI / 180) / (512 * s.scale * (0.001 / LO.ppm))) }); }
    $('viewData').setAttribute('aria-selected', String(v === 'data')); $('viewLayout').setAttribute('aria-selected', String(v === 'layout'));
    $('layoutTb').hidden = v !== 'layout';
    scaleTag();
  }
  // Insert (ArcMap's Insert menu).
  function loInsert(type) {
    const [W, H] = loWH(), f = LO.frame, id = 'e' + (++LO.seq);
    const add = el => { LO.els.push({ id, type, ...el }); LO.sel = id; loDraw(); loChanged(); };
    if (type === 'title') return add({ x: W / 2, y: Math.max(12, f.y - 5), text: 'Title', size: 24, bold: true, italic: false, color: '#000000', bg: false });
    if (type === 'text') return add({ x: f.x + f.w / 2 - 5, y: f.y + f.h / 2, text: 'Text', size: 10, bold: false, italic: false, color: '#000000', bg: false });
    if (type === 'stext') return add({ x: f.x + f.w - 45, y: f.y + f.h - 6, size: 10, bold: false, color: '#000000', bg: true });
    if (type === 'legend') return add({ x: f.x + 6, y: f.y + 6, title: 'Legend', size: 9, bg: true });
    if (type === 'north') return add({ x: f.x + f.w - 18, y: f.y + 6, h: 20 });
    if (type === 'sbar') return add({ x: f.x + 6, y: f.y + f.h - 14, w: 60, bg: true });
    if (type === 'neat') {
      // Around the data frame and everything on the page, 4 mm out, kept on the page.
      const bs = [{ x: f.x, y: f.y, width: f.w, height: f.h }, ...LO.els.filter(e => e._bb).map(e => e._bb)];
      const x0 = Math.max(1, Math.min(...bs.map(b => b.x)) - 4), y0 = Math.max(1, Math.min(...bs.map(b => b.y)) - 4);
      const x1 = Math.min(W - 1, Math.max(...bs.map(b => b.x + b.width)) + 4), y1 = Math.min(H - 1, Math.max(...bs.map(b => b.y + b.height)) + 4);
      LO.els.unshift({ id, type, x: x0, y: y0, w: x1 - x0, h: y1 - y0, lw: 0.5, color: '#000000' }); LO.sel = id; loDraw(); loChanged(); return;
    }
    if (type === 'pic') {
      const inp = document.createElement('input'); inp.type = 'file'; inp.accept = 'image/png,image/jpeg,image/gif,image/webp';
      inp.onchange = () => {
        const file = inp.files[0]; if (!file) return;
        if (file.size > 3 * 1024 * 1024) { topMsg('That picture is over 3 MB: use a smaller one.'); return; }
        const r = new FileReader();
        r.onload = () => { const img = new Image(); img.onload = () => { const w = 40, h = img.naturalWidth ? w * img.naturalHeight / img.naturalWidth : 30; add({ x: (W - w) / 2, y: (H - h) / 2, w, h, href: r.result }); }; img.onerror = () => topMsg('That picture could not be read.'); img.src = r.result; };
        r.readAsDataURL(file);
      };
      inp.click();
    }
  }
  // Properties of an element (double-click / right-click).
  function loProps(id) {
    const el = loFind(id); if (!el) return;
    const type = id === 'frame' ? 'frame' : el.type;
    const NAME = { frame: 'Data Frame', title: 'Title', text: 'Text', stext: 'Scale Text', legend: 'Legend', north: 'North Arrow', sbar: 'Scale Bar', neat: 'Neatline', pic: 'Picture' };
    const FOR = { title: ['text', 'size', 'color', 'bold', 'italic', 'bg'], text: ['text', 'size', 'color', 'bold', 'italic', 'bg'], stext: ['size', 'color', 'bold', 'bg'], legend: ['title', 'size', 'bg'],
      north: ['h'], sbar: ['w', 'bg'], neat: ['lw', 'color'], pic: ['w', 'h'], frame: ['x', 'y', 'w', 'h'] }[type];
    const LBL = { text: 'Text', size: 'Size (pt)', color: 'Colour', bold: 'Bold', italic: 'Italic', bg: 'White box behind it', title: 'Legend title', h: 'Height (mm)', w: type === 'sbar' ? 'Longest bar (mm)' : 'Width (mm)', lw: 'Line width (mm)', x: 'From the left of the page (mm)', y: 'From the top of the page (mm)' };
    const ctl = k => ['bold', 'italic', 'bg'].includes(k) ? `<label class="lo-chk"><input type="checkbox" data-k="${k}" ${el[k] ? 'checked' : ''}> ${LBL[k]}</label>`
      : `<label>${LBL[k]}${k === 'text' ? `<textarea data-k="text" rows="3">${esc(el.text)}</textarea>` : k === 'color' ? `<input type="color" data-k="color" value="${esc(el.color)}">`
        : k === 'title' ? `<input type="text" data-k="title" maxlength="60" value="${esc(el.title)}">` : `<input type="number" data-k="${k}" step="${k === 'lw' ? 0.1 : k === 'size' ? 1 : 0.5}" value="${+(+el[k]).toFixed(2)}">`}</label>`;
    const d = flDialog(`<i class="fas fa-sliders" style="color:#1d4ed8"></i> ${NAME[type]} Properties`, `<div class="spc-lo-props">${FOR.map(ctl).join('')}</div>`,
      `${type === 'frame' ? '' : '<button type="button" data-del style="margin-right:auto;color:#b91c1c"><i class="fas fa-trash-can"></i> Delete</button>'}<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>`, true);
    d.querySelector('[data-cancel]').onclick = d.close;
    const del = d.querySelector('[data-del]'); if (del) del.onclick = () => { d.close(); loDelete(id); };
    d.querySelector('[data-save]').onclick = () => {
      const v = {};
      for (const i of d.querySelectorAll('[data-k]')) {
        const k = i.dataset.k;
        if (i.type === 'checkbox') v[k] = i.checked;
        else if (i.type === 'number') { const n = parseFloat(i.value); if (!isFinite(n) || (k !== 'x' && k !== 'y' && n <= 0)) { d.err(`${LBL[k]}: type a number${k === 'x' || k === 'y' ? '' : ' above 0'}.`); i.focus(); return; } v[k] = n; }
        else v[k] = i.value;
      }
      if ('text' in v && !v.text.trim()) { d.err('Type the text.'); return; }
      if ('title' in v) v.title = v.title.trim();
      Object.assign(el, v); d.close();
      if (id === 'frame') loPlace(); loDraw(); scaleTag(); loChanged();
    };
  }
  // Export: the map is drawn again at the export resolution, then the page (SVG) on top, to PNG or PDF.
  async function loExport(kind) {
    if (!map || LO.view !== 'layout') return;
    const dpi = kind === 'pdf' ? 200 : 300, [W, H] = loWH(), f = LO.frame, pr0 = map.getPixelRatio();
    const pr = Math.min(6, Math.max(1, (f.w / 25.4 * dpi) / (loFrame.clientWidth || 1)));
    const sel = LO.sel; LO.sel = null; loDraw();
    topMsg('Making the export… (the map is drawn again at full size)');
    let href;
    try {
      map.setPixelRatio(pr);
      await new Promise(r => { const t = setTimeout(r, 20000); map.once('idle', () => { clearTimeout(t); r(); }); map.triggerRepaint(); });
      href = await new Promise((r, j) => { map.once('render', () => { try { r(map.getCanvas().toDataURL('image/png')); } catch (e) { j(e); } }); map.triggerRepaint(); });
    } catch (e) { topMsg('The map could not be exported: ' + e.message); return; }
    finally { map.setPixelRatio(pr0); LO.sel = sel; loDraw(); }
    const pw = Math.round(W / 25.4 * dpi), ph = Math.round(H / 25.4 * dpi);
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${pw}" height="${ph}" viewBox="0 0 ${W} ${H}">${loSvgBody(true, href)}</svg>`;
    const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' }));
    try {
      const img = await new Promise((r, j) => { const i = new Image(); i.onload = () => r(i); i.onerror = () => j(new Error('the page could not be drawn')); i.src = url; });
      const cv = document.createElement('canvas'); cv.width = pw; cv.height = ph;
      const cx = cv.getContext('2d'); cx.fillStyle = '#fff'; cx.fillRect(0, 0, pw, ph); cx.drawImage(img, 0, 0, pw, ph);
      const name = `map-layout-${LO.paper}-${stamp()}`;
      if (kind === 'png') { const b = await new Promise(r => cv.toBlob(r, 'image/png')); save(b, name + '.png'); }
      else {
        const jpg = Uint8Array.from(atob(cv.toDataURL('image/jpeg', 0.92).split(',')[1]), ch => ch.charCodeAt(0));
        save(loPdf(jpg, pw, ph, W / 25.4 * 72, H / 25.4 * 72), name + '.pdf');
      }
      topMsg(`Exported: ${name}.${kind} (${LO.paper} ${LO.orient}, ${dpi} dpi).`);
    } catch (e) { topMsg('The export failed: ' + e.message); }
    finally { URL.revokeObjectURL(url); }
  }
  // A one-page PDF holding the page as a JPEG.
  function loPdf(jpg, pw, ph, wPt, hPt) {
    const enc = new TextEncoder(), parts = [], offs = []; let len = 0;
    const add = x => { const b = typeof x === 'string' ? enc.encode(x) : x; parts.push(b); len += b.length; };
    const obj = (n, body) => { offs[n] = len; add(`${n} 0 obj\n`); body(); add('\nendobj\n'); };
    const w = wPt.toFixed(2), h = hPt.toFixed(2), content = `q ${w} 0 0 ${h} 0 0 cm /Im0 Do Q`;
    add('%PDF-1.4\n');
    obj(1, () => add('<< /Type /Catalog /Pages 2 0 R >>'));
    obj(2, () => add('<< /Type /Pages /Kids [3 0 R] /Count 1 >>'));
    obj(3, () => add(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${w} ${h}] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>`));
    obj(4, () => { add(`<< /Type /XObject /Subtype /Image /Width ${pw} /Height ${ph} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${jpg.length} >>\nstream\n`); add(jpg); add('\nendstream'); });
    obj(5, () => add(`<< /Length ${content.length} >>\nstream\n${content}\nendstream`));
    const xref = len;
    add(`xref\n0 6\n0000000000 65535 f \n${[1, 2, 3, 4, 5].map(n => String(offs[n]).padStart(10, '0') + ' 00000 n \n').join('')}trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`);
    return new Blob(parts, { type: 'application/pdf' });
  }
  /* Saved per plan (user, 2026-11-25): on a plan's map the layout is saved in KLAES as it changes (and opens again
   | from there); in Digital Plotting it goes in with the plan when the plan is sent; a map with no plan keeps it
   | until the page closes. */
  const LO_URL = root.dataset.layout || '', LO_FORM = MODE === 'digital' ? root.closest('form') : null;
  let loLoaded = false, loSaveT = 0, loSaving = null, loViewToApply = null, loQuietUntil = 0;   // quiet: the map placed by opening the layout is not a change
  const loStatus = (t, bad) => { const s = $('loStatus'); if (s) { s.textContent = t; s.classList.toggle('bad', !!bad); } };
  const loStatusInit = () => { if (LO_URL) { if (!LO.touched) loStatus('Saved with this plan'); } else loStatus(LO_FORM ? 'Goes in with the plan when it is sent' : 'Not saved: this map has no plan'); };
  // The layout as saved (no measured sizes); the map's centre and page scale while in Layout View.
  function loState() {
    const view = map && LO.view === 'layout' ? { center: [+map.getCenter().lng.toFixed(7), +map.getCenter().lat.toFixed(7)], scale: Math.round(mapScale() * 100) / 100, bearing: +map.getBearing().toFixed(2) } : LO.lastView;
    if (view) LO.lastView = view;
    return { paper: LO.paper, orient: LO.orient, frame: LO.frame, seq: LO.seq, els: LO.els.map(({ _bb, ...e }) => e), ...(view ? { view } : {}) };
  }
  function loChanged() {
    LO.touched = true;
    if (!LO_URL) { loStatusInit(); return; }
    loStatus('Not saved yet…'); clearTimeout(loSaveT);
    loSaveT = setTimeout(loSave, 1500);
  }
  async function loSave() {
    if (loSaving) { loSaveT = setTimeout(loSave, 800); return; }
    loStatus('Saving…');
    try { loSaving = flFetch(LO_URL, { method: 'PUT', json: { layout: JSON.stringify(loState()) } }); await loSaving; loStatus('Saved ' + new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })); }
    catch (e) { loStatus('Not saved: ' + e.message, true); }
    finally { loSaving = null; }
  }
  async function loLoad() {
    if (loLoaded || !LO_URL) return;
    loLoaded = true;
    try {
      const j = await flFetch(LO_URL), s = j && j.data && j.data.layout; if (!s) return;
      LO.paper = PAPER[s.paper] ? s.paper : 'A4'; LO.orient = s.orient === 'landscape' ? 'landscape' : 'portrait';
      LO.frame = s.frame; LO.els = (s.els || []).map(e => ({ ...e })); LO.seq = Math.max(s.seq || 0, ...LO.els.map(e => +String(e.id).slice(1) || 0));
      if (s.view && s.view.center) { loViewToApply = s.view; LO.lastView = s.view; }
      LO.touched = true;
      if ($('loPaper')) $('loPaper').value = LO.paper + '-' + LO.orient;
      loStatus('Opened as saved' + (j.data.updated_at ? ' ' + new Date(j.data.updated_at).toLocaleString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''));
    } catch (e) { loStatus('The saved layout could not be read: ' + e.message, true); }
  }
  // Leaving the page with a save still waiting: send it now.
  window.addEventListener('pagehide', () => { if (LO_URL && loSaveT && LO.touched) { clearTimeout(loSaveT); try { fetch(LO_URL, { method: 'PUT', keepalive: JSON.stringify(loState()).length < 60000, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() }, body: JSON.stringify({ layout: JSON.stringify(loState()) }) }); } catch (_) { /* closing */ } } });
  // Digital Plotting: the layout goes in with the plan.
  if (LO_FORM) LO_FORM.addEventListener('submit', e => {
    LO_FORM.querySelectorAll('[data-lo-in]').forEach(i => i.remove());
    if (e.defaultPrevented || !LO.touched || !LO.frame) return;
    const i = document.createElement('input'); i.type = 'hidden'; i.name = 'map_layout'; i.value = JSON.stringify(loState()); i.setAttribute('data-lo-in', ''); LO_FORM.appendChild(i);
  });
  if ($('viewLayout')) {
    $('viewData').onclick = () => loView('data');
    $('viewLayout').onclick = async () => { if (!map) { topMsg('The map is still loading.'); return; } await loLoad(); loQuietUntil = Date.now() + 1500; loView('layout'); loStatusInit(); };
    $('loInsert').onclick = ev => { ev.stopPropagation(); showMenu([
      { label: 'Title', icon: 'fa-heading', run: () => loInsert('title') }, { label: 'Text', icon: 'fa-font', run: () => loInsert('text') }, '-',
      { label: 'Neatline…', icon: 'fa-vector-square', run: () => loInsert('neat') }, '-',
      { label: 'Legend…', icon: 'fa-list', run: () => loInsert('legend') }, { label: 'North Arrow…', icon: 'fa-location-arrow', run: () => loInsert('north') },
      { label: 'Scale Bar…', icon: 'fa-ruler-horizontal', run: () => loInsert('sbar') }, { label: 'Scale Text…', icon: 'fa-text-width', run: () => loInsert('stext') }, '-',
      { label: 'Picture…', icon: 'fa-image', run: () => loInsert('pic') }], ev.currentTarget); };
    $('loIn').onclick = () => loZoom(LO.ppm * 1.25);
    $('loOut').onclick = () => loZoom(LO.ppm / 1.25);
    $('loWhole').onclick = () => loZoom(null);
    $('loActual').onclick = () => loZoom(96 / 25.4);
    $('loZoom').onchange = ev => loZoom(+ev.target.value / 100 * 96 / 25.4);
    $('loPan').onclick = () => { LO.pan = !LO.pan; $('loPan').classList.toggle('active', LO.pan); $('loPan').setAttribute('aria-pressed', String(LO.pan)); if (loEl) loEl.classList.toggle('pan', LO.pan); };
    $('loPaper').onchange = ev => {
      const [W0, H0] = loWH(); [LO.paper, LO.orient] = ev.target.value.split('-'); const [W, H] = loWH(), kx = W / W0, ky = H / H0;
      [LO.frame, ...LO.els].forEach(e => { if (!e) return; e.x *= kx; e.y *= ky; if (e.type === 'neat' || e === LO.frame) { e.w *= kx; e.h *= ky; } });
      if (LO.view === 'layout') loZoom(LO.fit ? null : LO.ppm);
      loChanged();
    };
    $('loExport').onclick = ev => { ev.stopPropagation(); showMenu([
      { label: 'Export PNG (300 dpi)', icon: 'fa-file-image', run: () => loExport('png') },
      { label: 'Export PDF (200 dpi)', icon: 'fa-file-pdf', run: () => loExport('pdf') }], ev.currentTarget); };
  }

  /* ---------- Geodatabase Catalog (Recording 5, 2026-11-16: "a catalog ... select the ones that you want to load") ---------- */
  // A zipped .gdb (or the .gdb folder itself, zipped here) goes to the server, which lists its feature datasets and
  // layers; the ones ticked come back as GeoJSON in their own coordinates and are added, switched on, in a group
  // named after the geodatabase and dataset. "Only what is in the map view" reads a part of a big layer.
  const GDB_URL = root.dataset.gdbCatalog || '', GDB_READ = root.dataset.gdbRead || '';
  // The names in a zip, from its central directory only (a big zip is never read whole for this).
  async function zipNames(file) {
    const tail = new DataView(await file.slice(Math.max(0, file.size - 65558)).arrayBuffer());
    let e = -1;
    for (let i = tail.byteLength - 22; i >= 0; i--) if (tail.getUint32(i, true) === 0x06054b50) { e = i; break; }
    if (e < 0) return [];
    const size = tail.getUint32(e + 12, true), off = tail.getUint32(e + 16, true);
    const cd = new DataView(await file.slice(off, off + size).arrayBuffer()), dec = new TextDecoder(), out = [];
    for (let p = 0; p + 46 <= cd.byteLength && cd.getUint32(p, true) === 0x02014b50;) {
      const n = cd.getUint16(p + 28, true), x = cd.getUint16(p + 30, true), c = cd.getUint16(p + 32, true);
      out.push(dec.decode(new Uint8Array(cd.buffer, cd.byteOffset + p + 46, n)));
      p += 46 + n + x + c;
    }
    return out;
  }
  const isGdbZip = async f => /\.zip$/i.test(f.name) && (await zipNames(f)).some(n => /\.gdb\//i.test(n.replace(/\\/g, '/')));
  // A .gdb folder picked as a folder: its files zipped (stored, not compressed) for the upload.
  async function gdbFolderZip(files) {
    const own = files.filter(f => /\.gdb\/[^/]+$/i.test((f.webkitRelativePath || f.name).replace(/\\/g, '/')));
    if (!own.length) throw new Error('That folder is not a geodatabase: pick the folder whose name ends in .gdb.');
    const parts = {};
    for (const f of own) { const rel = f.webkitRelativePath.replace(/\\/g, '/'), m = rel.match(/([^/]+\.gdb)\/([^/]+)$/i); parts[m[1] + '/' + m[2]] = new Uint8Array(await f.arrayBuffer()); }
    const name = Object.keys(parts)[0].split('/')[0];
    return { blob: await zipDeflate(parts), name };
  }
  // A zip with each file deflated by the browser (CompressionStream): a geodatabase shrinks several times for the upload.
  async function zipDeflate(files) {
    if (!window.CompressionStream) return zipStore(files);
    const enc = new TextEncoder(), parts = [], dir = [];
    let off = 0;
    for (const [name, u] of Object.entries(files)) {
      const z = new Uint8Array(await new Response(new Blob([u]).stream().pipeThrough(new CompressionStream('deflate-raw'))).arrayBuffer());
      const nm = enc.encode(name), c = crc32(u);
      const h = new DataView(new ArrayBuffer(30));
      h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint16(8, 8, true); h.setUint32(14, c, true); h.setUint32(18, z.length, true); h.setUint32(22, u.length, true); h.setUint16(26, nm.length, true);
      const d = new DataView(new ArrayBuffer(46));
      d.setUint32(0, 0x02014b50, true); d.setUint16(4, 20, true); d.setUint16(6, 20, true); d.setUint16(10, 8, true); d.setUint32(16, c, true); d.setUint32(20, z.length, true); d.setUint32(24, u.length, true); d.setUint16(28, nm.length, true); d.setUint32(42, off, true);
      parts.push(h, nm, z); dir.push(d, nm); off += 30 + nm.length + z.length;
    }
    const size = dir.reduce((t, x) => t + x.byteLength, 0), e = new DataView(new ArrayBuffer(22)), n = Object.keys(files).length;
    e.setUint32(0, 0x06054b50, true); e.setUint16(8, n, true); e.setUint16(10, n, true); e.setUint32(12, size, true); e.setUint32(16, off, true);
    return new Blob([...parts, ...dir, e]);
  }
  const catEl = document.createElement('div');
  catEl.className = 'spc-cat'; catEl.hidden = true; catEl.setAttribute('role', 'dialog'); catEl.setAttribute('aria-modal', 'true'); catEl.setAttribute('aria-label', 'Geodatabase Catalog');
  root.appendChild(catEl);
  const closeCat = () => { catEl.hidden = true; catEl.innerHTML = ''; };
  catEl.addEventListener('click', e => { if (e.target === catEl) closeCat(); });
  const geomIcon = g => /point/i.test(g) ? ['pt', '#e11d48'] : /line/i.test(g) ? ['line', '#f59e0b'] : ['poly', '#0ea5e9'];
  function catShell(title, body, foot = '') {
    catEl.innerHTML = `<div class="cat-box"><div class="cat-h"><i class="fas fa-database"></i><div><b>Catalog</b><small>${esc(title)}</small></div><button type="button" class="cat-x" aria-label="Close"><i class="fas fa-xmark"></i></button></div>
      <div class="cat-b">${body}</div>${foot ? `<div class="cat-f">${foot}</div>` : ''}</div>`;
    catEl.hidden = false;
    catEl.querySelector('.cat-x').onclick = closeCat;
  }
  async function postJson(url, body) {
    const r = await fetch(url, { method: 'POST', credentials: 'same-origin', body,
      headers: Object.assign({ 'X-CSRF-TOKEN': root.dataset.csrf || '', Accept: 'application/json' }, body instanceof FormData ? {} : { 'Content-Type': 'application/json' }) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || Object.values(j.errors || {}).flat()[0] || 'The server could not read it (' + r.status + ').');
    return j;
  }
  async function openCatalog(blob, label) {
    if (!GDB_URL) { topMsg('Geodatabases cannot be read here.'); return; }
    catShell(label, `<p class="cat-wait"><i class="fas fa-spinner fa-spin"></i> Reading ${esc(label)} (${(blob.size / 1048576).toFixed(1)} MB)…</p>`);
    let cat;
    try {
      const fd = new FormData(); fd.append('gdb', blob, /\.zip$/i.test(label) ? label : label + '.zip');
      cat = await postJson(GDB_URL, fd);
    } catch (e) { catShell(label, `<p class="cat-err"><i class="fas fa-triangle-exclamation"></i> ${esc(e.message)}</p>`); return; }
    const sets = {};
    cat.layers.forEach(l => (sets[l.dataset || ''] = sets[l.dataset || ''] || []).push(l));
    const keys = Object.keys(sets).sort((a, b) => (a === '') - (b === '') || a.localeCompare(b));
    const row = l => { const [k, c] = geomIcon(l.geometry); return `<label class="cat-l"><input type="checkbox" data-l="${esc(l.name)}"><span class="sw sw-${k}" style="--c:${c}"></span><span class="nm">${esc(l.name)}</span><small>${esc(l.geometry.replace('Multi', '').replace(' Z', ''))} · ${l.count === null ? '?' : l.count.toLocaleString()} · ${esc(l.crs || 'no CRS')}</small></label>`; };
    catShell(cat.name, `<p class="spc-note">${cat.layers.length} layer${cat.layers.length === 1 ? '' : 's'} with shapes. Tick the ones to load.</p>
      <div class="cat-tree">${keys.map(k => `<div class="cat-ds" data-ds="${esc(k)}"><label class="cat-dsh"><input type="checkbox" data-ds-all="${esc(k)}"><i class="fas ${k ? 'fa-folder' : 'fa-folder-open'}"></i><b>${k ? esc(k) : 'Outside a feature dataset'}</b><small>${sets[k].length}</small></label>
        <div class="cat-ls">${sets[k].map(row).join('')}</div></div>`).join('')}</div>`,
      `<label class="spc-check"><input type="checkbox" id="spc-catView"><span>Only what is in the map view</span></label>
       <span class="cat-n" id="spc-catN">0 ticked</span><button type="button" class="spc-btn spc-clear" id="spc-catCancel">Cancel</button><button type="button" class="spc-btn spc-plot" id="spc-catAdd" disabled><i class="fas fa-plus"></i> Add to map</button>`);
    const picked = () => [...catEl.querySelectorAll('[data-l]:checked')].map(i => i.dataset.l);
    const sync = () => {
      const n = picked().length, big = picked().some(nm => (cat.layers.find(l => l.name === nm)?.count || 0) > cat.max_features);
      $('catN').textContent = `${n} ticked` + (big && !$('catView').checked ? ` · big layers: the first ${cat.max_features.toLocaleString()} shapes, or tick "Only what is in the map view"` : '');
      $('catAdd').disabled = !n;
      catEl.querySelectorAll('[data-ds-all]').forEach(a => { const all = [...catEl.querySelectorAll(`.cat-ds[data-ds="${CSS.escape(a.dataset.dsAll)}"] [data-l]`)]; a.checked = all.every(i => i.checked); a.indeterminate = !a.checked && all.some(i => i.checked); });
    };
    catEl.querySelectorAll('[data-l]').forEach(i => i.onchange = sync);
    catEl.querySelectorAll('[data-ds-all]').forEach(a => a.onchange = () => { catEl.querySelectorAll(`.cat-ds[data-ds="${CSS.escape(a.dataset.dsAll)}"] [data-l]`).forEach(i => { i.checked = a.checked; }); sync(); });
    $('catView').onchange = sync;
    $('catCancel').onclick = closeCat;
    $('catAdd').onclick = () => catalogAdd(cat, picked(), $('catView').checked);
  }
  async function catalogAdd(cat, names, inView) {
    const b = $('catAdd'); b.disabled = true; b.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading…';
    let bbox = null;
    if (inView && mapReady) {
      const first = cat.layers.find(l => l.name === names[0]), sys = systemOf(first?.crs), bb = map.getBounds();
      const cs = [[bb.getWest(), bb.getSouth()], [bb.getEast(), bb.getSouth()], [bb.getEast(), bb.getNorth()], [bb.getWest(), bb.getNorth()]];
      const pts = sys === 'll' ? cs : sys ? cs.map(c => toXY(sys, c[0], c[1])) : null;
      if (pts) bbox = [Math.min(...pts.map(p => p[0])), Math.min(...pts.map(p => p[1])), Math.max(...pts.map(p => p[0])), Math.max(...pts.map(p => p[1]))];
    }
    let res;
    try { res = await postJson(GDB_READ, JSON.stringify({ token: cat.token, layers: names, bbox })); }
    catch (e) { b.disabled = false; b.innerHTML = '<i class="fas fa-plus"></i> Add to map'; topMsg(e.message); $('catN').textContent = e.message; return; }
    const added = {}, notes = [];
    res.layers.forEach(l => {
      if (!l.fc.features?.length) { notes.push(`${l.name}: nothing${l.bbox ? ' in the map view' : ''}`); return; }
      const fc = toLatLon(l.fc, systemOf(l.crs), l.crs_wkt);
      fc.fileName = l.name;
      addLayer(fc);
      const ds = cat.layers.find(x => x.name === l.name)?.dataset || '';
      (added[ds] = added[ds] || []).push(LYR[LYR.length - 1].id);
      if (l.truncated) notes.push(`${l.name}: first ${l.fc.features.length.toLocaleString()} of ${l.count.toLocaleString()}`);
    });
    // One group per feature dataset, named after the geodatabase, at the top of the panel.
    Object.entries(added).forEach(([ds, ids]) => {
      const g = { id: 'grp' + (++groupSeq), name: cat.name.replace(/\.gdb$/i, '') + (ds ? ' › ' + ds : ''), on: true, open: true, keys: [], user: true };
      ids.forEach(k => { const f = groupOf(k); if (f) f.keys.splice(f.keys.indexOf(k), 1); g.keys.push(k); });
      byKind(g.keys); GROUPS.unshift(g);
    });
    renderToc(); applyOrder();
    const all = Object.values(added).flat();
    if (all.length && !inView) zoomFeats(all.flatMap(k => ENTRY[k].feats()));
    closeCat();
    topMsg(`Added ${all.length} layer${all.length === 1 ? '' : 's'} from ${cat.name}.` + (notes.length ? ' ' + notes.join('; ') + '.' : ''));
  }
  // Add layer: files (shapefile, GeoJSON, KML, or a zipped .gdb) or a .gdb folder.
  const dirIn = document.createElement('input');
  dirIn.type = 'file'; dirIn.hidden = true; dirIn.webkitdirectory = true; dirIn.multiple = true;
  root.appendChild(dirIn);
  dirIn.onchange = async () => {
    const files = [...dirIn.files]; dirIn.value = '';
    if (!files.length) return;
    try { topMsg('Preparing the geodatabase…'); const z = await gdbFolderZip(files); openCatalog(z.blob, z.name); }
    catch (e) { topMsg(e.message); }
  };
  function addLayerMenu(btn) {
    if (!mapReady) return;
    showMenu([{ head: 'Add layer' },
      { label: 'Files…', icon: 'fa-file-import', hint: 'shapefile (.zip or .shp + .dbf + .prj), GeoJSON, KML or a zipped .gdb', run: () => { $('lyrFile').value = ''; $('lyrFile').click(); } },
      { label: 'Geodatabase folder (.gdb)…', icon: 'fa-database', hint: 'the folder itself; its catalog opens', disabled: !GDB_URL, run: () => dirIn.click() },
      // Scanned plan moved here from the map header (user, 2026-11-16); survey-plan-scan.js still listens on #spc-scanBtn.
      { label: 'Scanned plan / GeoTIFF…', icon: 'fa-file-image', hint: 'a GeoTIFF places itself; a plain scan needs 4 points', disabled: !$('scanBtn'), run: () => $('scanBtn').click() }], btn);
  }

  /* ---------- export ---------- */
  function exportFeatures() {
    const code = gridCode(), feats = [];
    const xyProps = c => { const [x, y] = toXY(code, c[0], c[1]); return { x: +x.toFixed(3), y: +y.toFixed(3), lat: +c[1].toFixed(8), lon: +c[0].toFixed(8) }; };
    if ($('incplan').checked) {
      const ok = l => l.filter(o => o.lon !== undefined && !o.bad);
      ok(REFS).slice(0, 1).forEach(o => feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [o.lon, o.lat] }, properties: { name: o.beacon || 'Reference', kind: 'reference coordinate', ...xyProps([o.lon, o.lat]) } }));
      const sv = ok(SV);
      sv.forEach((o, i) => feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [o.lon, o.lat] }, properties: { name: o.beacon || 'Point ' + (i + 1), kind: 'plan beacon', order: i + 1, ...xyProps([o.lon, o.lat]) } }));
      const ring = sv.map(o => [o.lon, o.lat]);
      if (POLY && ring.length >= 3) feats.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: [[...ring, ring[0]]] }, properties: { name: 'Plan polygon', kind: 'plan polygon', area_m2: +areaOf(ring).toFixed(2), length_m: +lengthOf([...ring, ring[0]]).toFixed(2) } });
      else if (ring.length >= 2) feats.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: ring }, properties: { name: 'Plan traverse', kind: 'plan traverse', length_m: +lengthOf(ring).toFixed(2) } });
      traverseFeatures().forEach(f => feats.push(f));
    }
    DRAWN.forEach(f => {
      if (f.type === 'point') feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: f.coords[0] }, properties: { name: f.name, kind: 'point', ...xyProps(f.coords[0]) } });
      else if (f.type === 'line') feats.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: f.coords }, properties: { name: f.name, kind: 'line', length_m: +lengthOf(f.coords).toFixed(2) } });
      else if (f.type === 'road') feats.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: f.coords }, properties: { name: f.name, kind: 'access road', label: f.label ?? ROAD_DEF.label, width_m: +f.width || ROAD_DEF.width, length_m: +lengthOf(f.coords).toFixed(2) } });
      else feats.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: [[...f.coords, f.coords[0]]] }, properties: { name: f.name, kind: 'parcel', area_m2: +areaOf(f.coords).toFixed(2), length_m: +lengthOf([...f.coords, f.coords[0]]).toFixed(2) } });
    });
    return feats;
  }
  const coordsOf = g => g.type === 'Point' ? [g.coordinates] : g.type === 'LineString' ? g.coordinates : g.coordinates[0];
  const stamp = () => new Date().toISOString().slice(0, 16).replace(/[-:T]/g, '');
  let CAPTURE = null;   // set by SPC_EXPORT: the next save is handed back instead of downloaded
  function save(blob, name) { if (CAPTURE) { CAPTURE(blob, name); return; } const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 2000); }
  const EXPORTS = {
    geojson(f) { save(new Blob([JSON.stringify({ type: 'FeatureCollection', features: f }, null, 1)], { type: 'application/geo+json' }), `survey-plan-${stamp()}.geojson`); },
    kml(f) {
      const pm = x => {
        const g = x.geometry, c = cs => cs.map(p => `${p[0]},${p[1]},0`).join(' ');
        const geom = g.type === 'Point' ? `<Point><coordinates>${c([g.coordinates])}</coordinates></Point>` : g.type === 'LineString' ? `<LineString><coordinates>${c(g.coordinates)}</coordinates></LineString>`
          : `<Polygon><outerBoundaryIs><LinearRing><coordinates>${c(g.coordinates[0])}</coordinates></LinearRing></outerBoundaryIs></Polygon>`;
        return `<Placemark><name>${esc(x.properties.name)}</name><ExtendedData>${Object.entries(x.properties).map(([k, v]) => `<Data name="${esc(k)}"><value>${esc(v)}</value></Data>`).join('')}</ExtendedData>${geom}</Placemark>`;
      };
      save(new Blob([`<?xml version="1.0" encoding="UTF-8"?>\n<kml xmlns="http://www.opengis.net/kml/2.2"><Document><name>Survey Plan Check</name>${f.map(pm).join('')}</Document></kml>`], { type: 'application/vnd.google-earth.kml+xml' }), `survey-plan-${stamp()}.kml`);
    },
    // X / Y in the chosen system with that system's .prj (Kunle, 2026-11-15: it always said WGS 84). shpwrite
    // writes a WGS 84 .prj only, so its zip is opened and each .prj replaced with the one ArcGIS writes.
    async shp(f) {
      const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
      const fc = { type: 'FeatureCollection', features: f.map(x => ({ ...x, geometry: mapCoords(x.geometry, xy) })) };
      const files = await unzip(await shpwrite.zip(fc, { outputType: 'arraybuffer', types: { point: 'points', polygon: 'polygons', polyline: 'lines' } }));
      const enc = new TextEncoder();
      Object.keys(files).forEach(n => { if (/\.prj$/i.test(n)) { files[n] = enc.encode(PRJ[code]); files[n.replace(/\.prj$/i, '.cpg')] = enc.encode('UTF-8'); } });
      save(new Blob([zipStore(files)], { type: 'application/zip' }), `survey-plan-${stamp()}-shapefile.zip`);
    },
    dxf(f) {
      const code = gridCode(), L = [], add = (...p) => L.push(...p);
      add('0', 'SECTION', '2', 'ENTITIES');
      f.forEach(x => {
        const pts = coordsOf(x.geometry).map(c => toXY(code, c[0], c[1])), layer = (x.properties.kind || 'DRAWN').toUpperCase().replace(/[^A-Z0-9]+/g, '_');
        if (x.geometry.type === 'Point') { add('0', 'POINT', '8', layer, '10', pts[0][0].toFixed(3), '20', pts[0][1].toFixed(3), '30', '0'); add('0', 'TEXT', '8', layer, '10', (pts[0][0] + 1).toFixed(3), '20', (pts[0][1] + 1).toFixed(3), '30', '0', '40', '1.5', '1', String(x.properties.name)); }
        else { const closed = x.geometry.type === 'Polygon'; add('0', 'POLYLINE', '8', layer, '66', '1', '70', closed ? '1' : '0'); (closed ? pts.slice(0, -1) : pts).forEach(p => add('0', 'VERTEX', '8', layer, '10', p[0].toFixed(3), '20', p[1].toFixed(3), '30', '0')); add('0', 'SEQEND'); }
      });
      add('0', 'ENDSEC', '0', 'EOF');
      save(new Blob([L.join('\r\n') + '\r\n'], { type: 'application/dxf' }), `survey-plan-${stamp()}.dxf`);
    },
    csv(f) {
      const code = gridCode(), rows = [['feature', 'kind', 'point_no', 'x_easting', 'y_northing', 'latitude', 'longitude', 'coordinate_system']];
      f.forEach(x => { const cs = coordsOf(x.geometry), pts = x.geometry.type === 'Polygon' ? cs.slice(0, -1) : cs;
        pts.forEach((c, i) => { const [ex, ny] = toXY(code, c[0], c[1]); rows.push([x.properties.name, x.properties.kind, x.properties.order || i + 1, ex.toFixed(3), ny.toFixed(3), c[1].toFixed(8), c[0].toFixed(8), GRID_NAME[code]]); }); });
      save(new Blob([rows.map(r => r.map(v => /[",\n]/.test(String(v)) ? `"${String(v).replace(/"/g, '""')}"` : v).join(',')).join('\r\n')], { type: 'text/csv' }), `survey-plan-${stamp()}.csv`);
    },
    sql(f) {
      const code = gridCode(), q = s => `N'${String(s).replace(/'/g, "''")}'`;
      const wkt = x => { const pts = coordsOf(x.geometry).map(c => toXY(code, c[0], c[1]).map(n => n.toFixed(3)).join(' '));
        return x.geometry.type === 'Point' ? `POINT (${pts[0]})` : x.geometry.type === 'LineString' ? `LINESTRING (${pts.join(', ')})` : `POLYGON ((${pts.join(', ')}))`; };
      const out = [`-- Survey Plan Check export, ${new Date().toISOString()}. Coordinate system: ${GRID_NAME[code]}.`,
        `-- CREATE TABLE plan_features (id INT IDENTITY PRIMARY KEY, name NVARCHAR(200), kind NVARCHAR(50), geom GEOMETRY);`,
        ...f.map(x => `INSERT INTO plan_features (name, kind, geom) VALUES (${q(x.properties.name)}, ${q(x.properties.kind)}, geometry::STGeomFromText('${wkt(x)}', ${code}));`)];
      save(new Blob([out.join('\r\n') + '\r\n'], { type: 'application/sql' }), `survey-plan-${stamp()}.sql`);
    },
    // Esri File Geodatabase (user, 2026-11-15): written on the server by GDAL, one layer per shape type, X / Y in
    // the chosen system. The browser sends only these features; nothing is kept on the server.
    async gdb(f) {
      const code = gridCode(), ex = $('export'), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
      const layers = { beacons: [], lines: [], parcels: [] };
      f.forEach(x => {
        const g = x.geometry, props = {};
        Object.entries(x.properties).forEach(([k, v]) => { props[k === 'order' ? 'seq' : k] = v; });
        if (g.type === 'Point') layers.beacons.push({ type: 'Feature', geometry: { type: 'Point', coordinates: xy(g.coordinates) }, properties: props });
        else if (g.type === 'LineString') layers.lines.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: g.coordinates.map(xy) }, properties: props });
        else if (g.type === 'Polygon') layers.parcels.push({ type: 'Feature', geometry: { type: 'Polygon', coordinates: g.coordinates.map(r => r.map(xy)) }, properties: props });
      });
      const r = await fetch(ex.dataset.gdb, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': ex.dataset.csrf || document.querySelector('meta[name=csrf-token]')?.content || '', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ epsg: code, name: 'survey_plan_' + stamp(), layers }) });
      if (!r.ok) { let m = 'the server said ' + r.status; try { m = (await r.json()).message || m; } catch (e) { /* not JSON */ } throw new Error(m); }
      save(await r.blob(), `survey-plan-${stamp()}-geodatabase.zip`);
    },
  };
  // Digital Plotting sends the plotting to the checker in a chosen format (Kunle, 2026-11-18): the export as a File.
  window.SPC_EXPORT = async fmt => {
    const inc = $('incplan'), was = inc ? inc.checked : true;
    if (inc) inc.checked = true;      // the plan itself always goes to the checker
    let f;
    try { f = exportFeatures(); } finally { if (inc) inc.checked = was; }
    if (!f.length) throw new Error('Nothing is plotted yet.');
    if (!EXPORTS[fmt]) throw new Error('Unknown format ' + fmt);
    let got = null;
    CAPTURE = (blob, name) => { got = new File([blob], name, { type: blob.type || 'application/octet-stream' }); };
    try { await EXPORTS[fmt](f); } finally { CAPTURE = null; }
    if (!got) throw new Error('The ' + fmt + ' file was not made.');
    return got;
  };
  document.querySelectorAll('#spc-export [data-export]').forEach(b => b.onclick = async () => {
    const f = exportFeatures(), note = $('export-note');
    if (!f.length) { note.textContent = 'Nothing to export yet: enter the reference coordinate or draw something first.'; return; }
    if (b.dataset.export === 'gdb') note.textContent = 'Writing the Geodatabase…';
    try { await EXPORTS[b.dataset.export](f); note.textContent = `${f.length} feature(s) exported as ${b.textContent.trim()}.`; }
    catch (e) { note.textContent = 'The export failed: ' + e.message; }
  });

  // Reference charts (NTM vs UTM, Sheet Index, Data Sheet) in tabs; each opens full size. Esc, Close or a click
  // beside the chart closes it. A [data-spc-guide=key] anywhere on the page (e.g. by the Map Sheet dropdowns) opens one.
  const guide = $('guide');
  if (guide) {
    let GUIDES = {};
    try { GUIDES = JSON.parse($('guideData').textContent); } catch (e) { /* the tabs still switch */ }
    const tab = k => {
      root.querySelectorAll('[data-spc-gtab]').forEach(t => { const on = t.dataset.spcGtab === k; t.classList.toggle('active', on); t.setAttribute('aria-selected', on); });
      root.querySelectorAll('[data-spc-gpane]').forEach(p => { p.hidden = p.dataset.spcGpane !== k; });
    };
    root.querySelectorAll('[data-spc-gtab]').forEach(t => t.addEventListener('click', () => tab(t.dataset.spcGtab)));
    const show = (on, k) => {
      const g = on && GUIDES[k];
      if (g) { $('guideTitle').textContent = g.title; $('guideImg').src = g.src; $('guideImg').alt = g.title; $('guideOpen').href = g.src; guide.setAttribute('aria-label', g.title); tab(k); }
      guide.hidden = !on; document.body.classList.toggle('spc-noscroll', on);
    };
    document.addEventListener('click', e => { const b = e.target.closest('[data-spc-guide]'); if (b) { e.preventDefault(); show(true, b.dataset.spcGuide || 'ntm'); } });
    guide.addEventListener('click', e => { if (e.target.closest('[data-spc-guide-close]') && !e.target.closest('img')) show(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !guide.hidden) { e.stopPropagation(); show(false); } }, true);
  }

  /* ---------- top bar: Refresh and Reset (user, 2026-11-15, as on the FC card) ---------- */
  let topMsgTimer = null;
  function topMsg(text) {
    const m = $('topMsg'); if (!m) return;
    m.textContent = text; m.hidden = false;
    clearTimeout(topMsgTimer); topMsgTimer = setTimeout(() => { m.hidden = true; }, 4000);
  }
  // Refresh: the Beacon Register again and a fresh draw; nothing typed is touched.
  if ($('refreshBtn')) $('refreshBtn').onclick = async () => {
    const b = $('refreshBtn'); b.disabled = true; b.querySelector('i').classList.add('fa-spin');
    try {
      if (mapReady) { await loadRegister(); map.resize(); map.triggerRepaint(); }
      refresh(); renderToc();
      topMsg('Refreshed: Beacon Register reloaded; your entries are kept.');
    } finally { b.disabled = false; b.querySelector('i').classList.remove('fa-spin'); }
  };
  // Reset: back to a blank card (default system, empty reference, other beacons, traverse and drawn shapes).
  // The map, its layers, imagery and any scanned plan stay as they are.
  if ($('resetBtn')) $('resetBtn').onclick = () => {
    if (tool) setTool(tool);
    setSystem('26332'); systemChanged();
    clearBody(refBody); addRow(refBody);
    clearBody(svBody); addRow(svBody); POLY = false;
    setPicked($('trStartB'), $('trStartOther'), ''); $('trStartX').value = ''; $('trStartY').value = ''; $('trStartZ').value = '';
    resetLines();
    DRAWN.length = 0; GFX.length = 0; selectShape(null); renderGfx(); renderDrawn();
    refresh();
    topMsg('Reset: the card is blank again.');
  };

  /* ---------- Digital Plotting (Recording 5, 2026-11-16): the plotting is what is sent ---------- */
  // Every plotted beacon in traverse order (X1, the reference, first) as beacons[i][...], and the plotting as JSON
  // (X / Y or traverse, closed, each line's bearing and distance, closing error, area). Nothing plotted, nothing sent.
  const form = MODE === 'digital' ? root.closest('form') : null;
  // Access road sides (Kunle, 2026-11-22: every plot has one, on one to three sides): a side of the plot that a drawn
  // access road runs along, outside the plot, nearly parallel and within 25 m. Sent with the plotting with the roads
  // (X / Y), so the printed plan draws the road on those sides; the print's pop-up can still change them.
  function roadSidesOf(ring, code) {
    const roads = DRAWN.filter(f => f.type === 'road').map(f => f.coords.map(c => toXY(code, c[0], c[1])));
    const sides = [];
    if (ring.length < 3 || !roads.length) return { sides, roads };
    const ccw = ring.reduce((s, p, i) => { const n = ring[(i + 1) % ring.length]; return s + p[0] * n[1] - n[0] * p[1]; }, 0) > 0;
    ring.forEach((a, i) => {
      const b = ring[(i + 1) % ring.length], len = Math.hypot(b[0] - a[0], b[1] - a[1]);
      if (!len) return;
      const ux = (b[0] - a[0]) / len, uy = (b[1] - a[1]) / len, mx = (a[0] + b[0]) / 2, my = (a[1] + b[1]) / 2;
      const nx = ccw ? uy : -uy, ny = ccw ? -ux : ux;   // outward
      const along = roads.some(r => r.some((c, k) => {
        if (!k) return false;
        const p = r[k - 1], sl = Math.hypot(c[0] - p[0], c[1] - p[1]);
        if (!sl) return false;
        const vx = (c[0] - p[0]) / sl, vy = (c[1] - p[1]) / sl;
        if (Math.abs(ux * vx + uy * vy) < Math.cos(20 * Math.PI / 180)) return false;
        const ta = (a[0] - p[0]) * vx + (a[1] - p[1]) * vy, tb = (b[0] - p[0]) * vx + (b[1] - p[1]) * vy;
        const overlap = Math.min(Math.max(ta, tb), sl) - Math.max(Math.min(ta, tb), 0);
        if (overlap < Math.min(0.25 * len, 0.5 * sl)) return false;
        const t = Math.max(0, Math.min(sl, (mx - p[0]) * vx + (my - p[1]) * vy)), qx = p[0] + vx * t - mx, qy = p[1] + vy * t - my;
        return qx * nx + qy * ny > 0 && Math.hypot(qx, qy) <= 25;
      }));
      if (along) sides.push(i);
    });
    return { sides, roads };
  }
  // With the road's label and width as set in Road properties (the first road drawn), for the printed plans.
  const roadJson = rs => { const r0 = DRAWN.find(f => f.type === 'road'), st = r0 ? { ...ROAD_DEF, ...r0 } : null;
    return { road_sides: rs.sides, roads: rs.roads.map(r => r.map(([x, y]) => [+x.toFixed(3), +y.toFixed(3)])),
      ...(st ? { road_style: { label: st.label, width_m: +st.width || ROAD_DEF.width, pos: st.pos, offset_m: +st.offset || 0, size: +st.size || ROAD_DEF.size } } : {}) }; };
  if (form) form.addEventListener('submit', e => {
    if (brgMode()) computeTraverse(); else refresh();
    const pts = SV.filter(o => o.lon !== undefined && !o.bad), box = $('plotInputs');
    // Digitized by hand (CR 201102026 item 1a): fewer than three beacons entered, but the plot drawn on the map with the
    // Polygon (or Line) tool. Its corners are sent as the beacons, X1 first; no reference beacon or beacon minimum.
    const dig = pts.length < 3 ? ([...DRAWN].reverse().find(f => f.type === 'polygon') || [...DRAWN].reverse().find(f => f.type === 'line')) : null;
    if (dig) {
      const code = gridCode(), hidD = (name, value) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = value; box.appendChild(i); };
      box.innerHTML = '';
      const xy = dig.coords.map(c => toXY(code, c[0], c[1]));
      xy.forEach(([x, y], i) => { hidD(`beacons[${i}][beacon_no]`, 'X' + (i + 1)); hidD(`beacons[${i}][x]`, x.toFixed(3)); hidD(`beacons[${i}][y]`, y.toFixed(3)); hidD(`beacons[${i}][source]`, 'digitized'); });
      hidD('digitized', '1');
      const area = dig.type === 'polygon' ? Math.abs(xy.reduce((s, p, i) => { const n = xy[(i + 1) % xy.length]; return s + p[0] * n[1] - n[0] * p[1]; }, 0) / 2) : null;
      hidD('plot', JSON.stringify({ mode: 'digitized', closed: dig.type === 'polygon', lines: [], closing_error: null, area,
        ...roadJson(roadSidesOf(dig.type === 'polygon' ? xy : [], code)) }));
      return;
    }
    if (pts.length < 3 || SV.some(o => o.bad)) {
      e.preventDefault();
      const v = brgMode() ? $('trVerdict') : $('refVerdict').parentElement.hidden ? null : $('refVerdict');
      topMsg(pts.length < 3 ? 'Plot the plan first: at least three beacons, or digitize it on the map with the Polygon tool.' : 'Check the beacons marked in red before sending.');
      (v && !v.hidden ? v : $(brgMode() ? 'svBrg' : 'svXY')).scrollIntoView({ block: 'center', behavior: 'smooth' });
      return;
    }
    const src = o => o.tr._reg || o.tr._src === 'captured' ? 'captured' : o.tr._src === 'extant' ? 'extant' : 'typed';
    const hid = (name, value) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = value; box.appendChild(i); };
    box.innerHTML = '';
    pts.forEach((o, i) => {
      hid(`beacons[${i}][beacon_no]`, o.beacon || 'X' + (i + 1));
      hid(`beacons[${i}][x]`, o.x.toFixed(3)); hid(`beacons[${i}][y]`, o.y.toFixed(3)); if (o.z != null) hid(`beacons[${i}][z]`, o.z); hid(`beacons[${i}][source]`, src(o));
    });
    const lines = brgMode() ? [...travBody.children].map((tr, i, all) => {
      const b = lineAzimuth(tr), last = $('trClose').checked && i === all.length - 1 && all.length >= 3;
      const to = last ? pickedName($('trStartB'), $('trStartOther')) || 'X1' : pickedName(tr.querySelector('.tb'), tr.querySelector('.tbo')) || 'X' + (i + 2);
      return { from: fromNameOf(tr) || 'X' + (i + 1), to, azimuth: b.az, distance: tr.querySelector('.dist').value.replace(/[,\s]/g, '') };
    }).filter(l => l.azimuth !== undefined && l.distance !== '') : [];
    const area = POLY ? Math.abs(pts.reduce((s, o, i) => { const n = pts[(i + 1) % pts.length]; return s + o.x * n.y - n.x * o.y; }, 0) / 2) : null;
    hid('plot', JSON.stringify({ mode: brgMode() ? 'brg' : 'xy', closed: POLY, lines, closing_error: TRAV ? TRAV.err : null, area,
      ...roadJson(roadSidesOf(POLY ? pts.map(o => [o.x, o.y]) : [], gridCode())) }));
  });

  /* ---------- start: the system and reference from the upload (Check), or blank ---------- */
  setSystem(PREFILL?.sys || '26332');
  const pr = PREFILL?.ref || {};
  addRow(refBody, pr.beacon_no || '', pr.x || '', pr.y || '', pr.source || '', pr.z || '');
  (PREFILL?.others || []).forEach(o => addRow(svBody, o.beacon_no || '', o.x || '', o.y || '', o.source || '', o.z || ''));
  if (!(PREFILL?.others || []).length) addRow(svBody);
  // A digital plotting that closed opens as its polygon.
  if (PREFILL?.closed && (PREFILL?.others || []).length >= 3) POLY = true;
  refresh();
  initMap();

  /* ---------- scanned plans (GeoTIFF): public/js/survey-plan-scan.js, 2026-11-15 ---------- */
  // The scan script runs inside this card: it gets the map and the helpers it needs from here.
  window.SPC_SCAN_API = {
    root, $, toLL, toXY, gridCode, GRID_NAME, REG_BY, key, fmt, esc, setRef, inKano, OUR,
    map: () => map, ready: () => mapReady, refs: () => REFS, sv: () => SV, base: () => BASE,
  };
  document.dispatchEvent(new CustomEvent('spc:ready'));
});
