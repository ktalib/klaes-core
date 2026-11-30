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
  const THIS_PLAN = 'This map';   // the map's own work (Kunle, 2026-11-29: "This map" everywhere, was "This plan")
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
      // The imagery stays off at first on every map: the Cadastral map opens on the GeoTIFF instead (survey-plan-scan.js;
      // user, 2026-11-29: "the raster file is the GeoTIFF images ... not the imagery").
      imageryReady.then(() => { addImagery(); renderToc(); });
      addGis();
      tocApply();
      flInit();
      map.on('moveend', drawGrid); map.on('resize', drawGrid);
      map.on('resize', () => POPS.forEach(p => p._spcFit && setTimeout(p._spcFit, 0)));
      // The cursor's X / Y in the chosen system, as ArcMap shows them (Recording 5, 2026-11-16).
      const xy = document.createElement('div'); xy.className = 'spc-xy'; xy.setAttribute('aria-live', 'off');
      xy.innerHTML = '<i class="fas fa-crosshairs"></i> <span>Move over the map for X / Y</span>';
      ($('mapStatus') || $('map')).appendChild(xy);   // the status strip above the map (2026-11-30), not over it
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
    popFit(new maplibregl.Popup({ maxWidth: '260px' }).setLngLat(at || f.geometry.coordinates).setHTML(html).addTo(map));
  }
  // A card on the map stays wholly inside the map (user, 2026-11-30: with the attribute table open, a card opened on the
  // map ran under the table and could not be read until the table was closed): no taller than the map, scrolling inside,
  // and the map moves to bring it into view; again when the map changes size (the table opening or closing).
  const POPS = new Set();
  function popFit(pop) {
    if (!pop || !map) return pop;
    const fit = () => {
      if (!pop.isOpen()) return;
      const box = map.getContainer().getBoundingClientRect(), el = pop.getElement(), c = el && el.querySelector('.maplibregl-popup-content');
      if (!c || box.height < 60) return;
      c.style.maxHeight = Math.max(120, box.height - 40) + 'px';
      const r = el.getBoundingClientRect(), m = 8; let dx = 0, dy = 0;
      if (r.bottom > box.bottom - m) dy = r.bottom - box.bottom + m;
      if (r.top - dy < box.top + m) dy = r.top - box.top - m;
      if (r.right > box.right - m) dx = r.right - box.right + m;
      if (r.left - dx < box.left + m) dx = r.left - box.left - m;
      if (Math.abs(dx) > 1 || Math.abs(dy) > 1) map.panBy([dx, dy], { duration: 250 });
    };
    pop._spcFit = fit; POPS.add(pop); pop.on('close', () => POPS.delete(pop));
    requestAnimationFrame(fit);
    return pop;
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
    if (dbSketch && tool !== dbSketch.tool) { dbSketch = null; topMsg('Sketch cancelled.'); }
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
    if (dbSketch && ((tool === 'g-poly' && draft.length >= 3) || (tool === 'g-line' && draft.length >= 2))) {
      const coords = draft.slice(), sk = dbSketch; draft = []; hover = null; renderDraft(); dbSketch = null; setTool(null); dbSketchDone(sk, coords); return;
    }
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
      if (pl) { e.preventDefault(); showMenu([{ head: pl.name }, { label: 'Add access road', icon: 'fa-road', hint: pl.line ? 'along this line' : 'on the sides you choose', run: () => addRoadAlong(pl.name, pl.ring, pl.line) }], null, e.originalEvent); return; }
      if (dbVx && map.queryRenderedFeatures(e.point, { layers: ['dbvx-pt'] }).length) return;
      const dbf = dbFeatAt(e.point);
      if (dbf) { e.preventDefault(); if (e.originalEvent) e.originalEvent.preventDefault(); dbFeatMenu(dbf.l, dbf.f, dbf.oid, e.originalEvent); return; }
      // Nothing under the mouse: the data frame's menu, as ArcMap's (Kunle, 2026-11-25).
      e.preventDefault(); if (e.originalEvent) e.originalEvent.preventDefault(); frameMenu(e);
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
  let dbSketch = null, dbVx = null;  // drawing a new feature into / moving the corners of a database class's feature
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
    // Charting layers (Physical Planning) (Kunle: "draw the polygon and then come with the dimension like you did before"):
    // each plot saved in a layer that is on shows its sides and area as a drawn one does (2026-11-29).
    let saved = [];
    try {
      saved = FL.filter(l => tplOf(l) && ENTRY[flKey(l)] && effOn(ENTRY[flKey(l)]))
        .flatMap(l => (l.features.features || []).filter(f => f.geometry && f.geometry.type === 'Polygon').map(f => ({ type: 'polygon', coords: f.geometry.coordinates[0].slice(0, -1) })));
    } catch (_) { saved = []; }   // before the feature layers are read
    if ($('dimsOn')?.checked !== false) [...DRAWN, ...saved].filter(f => f.type !== 'point').forEach(f => {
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
      ...(LYR.some(l => l.db) ? [{ label: 'Save Into Feature Class…', icon: 'fa-database', hint: 'a new feature, in the chosen version', run: () => dbSaveGraphic(g) }] : []),
      { label: 'Properties…', icon: 'fa-sliders', run: () => gfxProps(g) },
    ], null, ev);
  }
  // Headless checks only (window.__SPC_DEBUG set before the page loads): a look inside, never used by the page.
  if (window.__SPC_DEBUG) window.__spc = { map: () => map, FL: () => FL, selected: () => selected, openAttr: k => openAttr(ENTRY[k]), gdbImportAll: n => gdbImportAll(n), catConns: hs => { catState.conns = hs; catState.connNames = hs.map(h => h.name); } };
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
    // A layer switched off in List By Selection (Selectable unticked) is skipped.
    const fl = typeof FL !== 'undefined' ? FL.filter(l => ENTRY[flKey(l)]?.selectable !== false).flatMap(l => ['-point', '-line', '-fill'].map(x => flKey(l) + x)).filter(id => map.getLayer(id)) : [];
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
    ...['plot', 'roads'].filter(k => ENTRY[k]).map(k => ({ key: k, name: THIS_PLAN + ': ' + ENTRY[k].name })),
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
    renderLayers(); if (!fc._noZoom) zoomLayer(l);
  }
  // Zooming to a layer leaves out the part of the map under the docked Data Catalog (2026-11-27).
  const fitPad = p => { const w = (document.querySelector('.spc-fl-ovl.dock .spc-fl-dlg') || {}).offsetWidth || 0; return w ? { top: p, bottom: p, left: p, right: p + w } : p; };
  function zoomLayer(l) {
    const bb = new maplibregl.LngLatBounds();
    let any = false;
    l.fc.features.forEach(f => lyrParts(f.geometry, c => { bb.extend(c); any = true; }, () => {}));
    if (any) map.fitBounds(bb, { padding: fitPad(60), maxZoom: 18, duration: 500 });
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
    const pop = popFit(new maplibregl.Popup({ maxWidth: '320px', className: 'spc-gp-wrap' }).setLngLat(at).setHTML(html).addTo(map));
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
  // Off when the map opens (Kunle, 2026-11-29); its beacons still snap and fill the search.
  ent({ key: 'reg', name: 'Beacon Register', kind: 'pt', sw: ['#2563eb', 'pt'], ids: ['register'], labels: ['register-label'], group: 'ref', on: false,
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
    { id: 'plan', name: THIS_PLAN, on: true, open: true, keys: [], kids: true },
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
    if (e.fl && tplOf(e.fl)) setTimeout(renderDims, 0);
    if (e.fl && e.fl.by_area && user) flAreaAll();   // its plots' sides and area go with it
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
  /* List by (Kunle, 2026-11-27, ArcMap's Table of Contents buttons 1-5): Drawing Order (the default, the groups and drag
   | to reorder), Source (by where each layer comes from: a database connection, a geodatabase, a file, Kano GIS),
   | Visibility (visible first, then the ones switched off), Selection (which layers the Select tool may pick from, and
   | what is selected), and Options (Sort layers by, Show selected features in selection list, Show group layer name).
   | Kept per browser. Only Drawing Order changes the drawing order. */
  const TOC_VIEW_KEY = 'spc-toc-view';
  const TOC_VIEW = Object.assign({ list: 'order', sort: 'drawn', showSel: true, groupName: false }, (() => { try { return JSON.parse(localStorage.getItem(TOC_VIEW_KEY)) || {}; } catch (_) { return {}; } })());
  const tocViewSave = () => { try { localStorage.setItem(TOC_VIEW_KEY, JSON.stringify(TOC_VIEW)); } catch (_) { /* private window */ } };
  const TOC_LISTS = [['order', 'fa-layer-group', 'List By Drawing Order'], ['source', 'fa-database', 'List By Source'], ['visibility', 'fa-eye', 'List By Visibility'], ['selection', 'fa-arrow-pointer', 'List By Selection']];
  // Where a layer comes from, for List By Source.
  function tocSource(e) {
    const g = groupOf(e.key), top = g && (parentOf(g) || g);
    if (e.fl) { const l = e.fl;
      if (l.local) return l.local === 'gdb' ? `${l.gdb || l.name}.gdb (this computer)${l.fd ? ' › ' + l.fd : ''}` : 'Shapefiles (this computer)';
      return 'KLAES (SQL Server)' + (l.geodatabase ? ` › ${l.geodatabase}.gdb${l.feature_dataset ? ' › ' + l.feature_dataset : ''}` : ''); }
    if (e.lyr) return e.lyr.fc._source || 'Files added from this computer';
    if (e.gis) return 'Kano GIS (KLAES server)';
    if (top && top.id === 'plan') return THIS_PLAN;
    if (top && top.id === 'ref') return 'Reference layers (KLAES)';
    return top ? top.name : 'Other';
  }
  const tocPickable = e => !!e.fl;   // the Select tool picks feature-layer shapes (and this plan's graphics, always)
  function tocSelected(e) {
    if (typeof selected === 'undefined' || !selected) return 0;
    if (e.fl) return selected.set === 'f' && String(selected.layer) === String(e.fl.id) ? 1 : 0;
    if (selected.set === 'g' && ['gpt', 'gline', 'gfx', 'gtext'].includes(e.key)) { try { return e.feats().some(f => +f.properties.fid === +selected.id) ? 1 : 0; } catch (_) { return 0; } }
    return 0;
  }
  // The rows of a flat list (every list but Drawing Order): the same row, without the drag handle.
  function tocFlat(keys) {
    let ks = keys.filter(k => ENTRY[k]);
    if (TOC_VIEW.sort === 'name') ks = ks.slice().sort((a, b) => ENTRY[a].name.localeCompare(ENTRY[b].name, 'en', { numeric: true }));
    return ks.map(k => { const e = ENTRY[k], g = groupOf(k);
      let r = tocRow(e).replace('draggable="true"', 'draggable="false"').replace('<span class="grip"', '<span class="grip" hidden');
      if (TOC_VIEW.groupName && g) r = r.replace('<span class="nm">', `<span class="nm"><small class="toc-meta" style="display:block">${esc(gName(g))}</small>`);
      if (TOC_VIEW.list === 'selection') {
        const n = tocSelected(e), pick = tocPickable(e);
        r = r.replace('<button type="button" class="tl-menu"', `${pick ? `<label class="toc-selectable" title="The Select tool may pick from this layer"><input type="checkbox" data-selectable="${esc(k)}" ${e.selectable === false ? '' : 'checked'}> Selectable</label>` : ''}${TOC_VIEW.showSel && n ? `<span class="toc-selcount" title="Selected features">${n} selected</span>` : ''}<button type="button" class="tl-menu"`);
      }
      return r; }).join('');
  }
  function tocSection(id, name, keys, empty) {
    const open = !(TOC_VIEW.shut || []).includes(id);
    return `<div class="tg tg-list" data-list-sec="${esc(id)}"><div class="tg-h"><button type="button" class="tg-fold" data-lfold="${esc(id)}" aria-expanded="${open}"><i class="fas fa-caret-${open ? 'down' : 'right'}"></i></button><span class="tg-name">${esc(name)}</span><span class="tg-c">${keys.length}</span></div>
      <div class="tg-b" ${open ? '' : 'hidden'}>${keys.length ? tocFlat(keys) : `<p class="toc-none">${esc(empty || 'None.')}</p>`}</div></div>`;
  }
  function tocListBody() {
    const all = flatGroups().flatMap(g => g.keys).filter(k => ENTRY[k]);
    if (TOC_VIEW.list === 'source') {
      const by = new Map(); all.forEach(k => { const s = tocSource(ENTRY[k]); if (!by.has(s)) by.set(s, []); by.get(s).push(k); });
      return [...by.entries()].map(([s, ks], i) => tocSection('src:' + s, s, ks)).join('') || '<p class="toc-none">No layers.</p>';
    }
    if (TOC_VIEW.list === 'visibility') {
      const on = all.filter(k => effOn(ENTRY[k]));
      return tocSection('vis:on', 'Visible', on, 'No layer is switched on.') + tocSection('vis:off', 'Not visible', all.filter(k => !on.includes(k)), 'Every layer is switched on.');
    }
    const pick = all.filter(k => tocPickable(ENTRY[k]) && ENTRY[k].selectable !== false), notPick = all.filter(k => !pick.includes(k));
    const plan = ['gtext', 'gpt', 'gline', 'gfx'].filter(k => ENTRY[k]);
    return tocSection('sel:pick', 'Selectable', [...plan, ...pick], 'No feature layer can be selected: tick Selectable.')
      + tocSection('sel:no', 'Not selectable', notPick.filter(k => !plan.includes(k)), 'None.');
  }
  function tocOptions() {
    const p = flDialog('<i class="fas fa-list-check" style="color:#1d4ed8"></i> Table Of Contents Options',
      `<div class="spc-fl-tabs" role="tablist"><button type="button" aria-selected="true">Preferences</button></div>
       <fieldset style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px"><legend style="font-weight:700;font-size:13px;padding:0 4px">Selection</legend>
         <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-o="showSel" ${TOC_VIEW.showSel ? 'checked' : ''}> Show selected features in selection list</label></fieldset>
       <fieldset style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;display:grid;gap:8px"><legend style="font-weight:700;font-size:13px;padding:0 4px">Display and Selection</legend>
         <label>Sort layers by:<select data-o="sort"><option value="drawn" ${TOC_VIEW.sort === 'drawn' ? 'selected' : ''}>Order layers are drawn</option><option value="name" ${TOC_VIEW.sort === 'name' ? 'selected' : ''}>Layer name</option></select></label>
         <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-o="groupName" ${TOC_VIEW.groupName ? 'checked' : ''}> Show group layer name</label></fieldset>
       <p class="spc-fl-note" style="margin:0">These apply to List By Source, Visibility and Selection. List By Drawing Order always shows the drawing order (drag to change it).</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" data-apply>Apply</button><button type="button" class="ok" data-save>OK</button>', true);
    const apply = () => { TOC_VIEW.showSel = p.querySelector('[data-o="showSel"]').checked; TOC_VIEW.sort = p.querySelector('[data-o="sort"]').value; TOC_VIEW.groupName = p.querySelector('[data-o="groupName"]').checked; tocViewSave(); renderToc(); };
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-apply]').onclick = apply;
    p.querySelector('[data-save]').onclick = () => { apply(); p.close(); };
  }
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
      <div class="toc-lists" role="toolbar" aria-label="List layers by">${TOC_LISTS.map(([v, ic, t]) => `<button type="button" data-tlist="${v}" class="${TOC_VIEW.list === v ? 'on' : ''}" aria-pressed="${TOC_VIEW.list === v}" title="${t}" aria-label="${t}"><i class="fas ${ic}"></i></button>`).join('')}<span class="sep"></span><button type="button" data-tlist-opt title="Options" aria-label="Table Of Contents Options"><i class="fas fa-list-check"></i></button></div>
      <p class="toc-tip">${TOC_VIEW.list === 'order' ? 'Drag <i class="fas fa-grip-vertical"></i> to reorder · right-click a layer for its menu' : `${esc(TOC_LISTS.find(x => x[0] === TOC_VIEW.list)[2])} · List By Drawing Order to reorder`}</p>
      ${TOC_VIEW.list === 'order' ? GROUPS.filter(g => !g.parent).map(grp).join('') : tocListBody()}
      ${fixed('scan', 'Scanned plans (GeoTIFF)', '<div id="spc-tocScan"><p class="toc-none">None on this map yet.</p></div>')}
      ${fixed('base', 'Base layers', imageryRows() + [['satellite', 'Online satellite'], ['street', 'Online street map']].map(([v, t]) => `<label class="toc-row"><input type="radio" name="spc_tocbase" value="${v}" ${base === v ? 'checked' : ''}><span>${t}</span></label>`).join(''))}`;
    box.querySelectorAll('[data-on]').forEach(i => i.onchange = () => { const e = ENTRY[i.dataset.on]; e.on = i.checked; applyVis(e, true); i.closest('.tl').classList.toggle('dim', !effOn(e)); });
    box.querySelectorAll('[data-gon]').forEach(i => i.onchange = () => { const g = GROUPS.find(x => x.id === i.dataset.gon); g.on = i.checked; gKeys(g).forEach(k => applyVis(ENTRY[k], true)); renderToc(); });
    box.querySelectorAll('[data-fold]').forEach(b => b.onclick = () => { const g = GROUPS.find(x => x.id === b.dataset.fold); g.open = !g.open; renderToc(); });
    box.querySelectorAll('[data-ffold]').forEach(b => b.onclick = () => { fold[b.dataset.ffold] = !fold[b.dataset.ffold]; renderToc(); });
    box.querySelectorAll('[data-img]').forEach(i => i.onchange = () => { showImagery(i.dataset.img, i.checked); if (i.checked) zoomIfAway(i.dataset.img); });
    box.querySelectorAll('[data-img-menu]').forEach(b => b.onclick = ev => { ev.stopPropagation(); imageryMenu(b.dataset.imgMenu, b); });
    box.querySelectorAll('[data-imgrow]').forEach(r => r.addEventListener('contextmenu', ev => { ev.preventDefault(); imageryMenu(r.dataset.imgrow, null, ev); }));
    // No "None" row (Kunle, 2026-11-29): clicking the basemap that is on turns it off.
    box.querySelectorAll('[name=spc_tocbase]').forEach(r => {
      r.onpointerdown = () => { r._was = r.checked; };
      r.onclick = () => {
        if (!map || !mapReady) return;
        if (r._was) { r.checked = false; $('baseOn').checked = false; $('baseOn').dispatchEvent(new Event('change')); }
        else pickBase(r.value);
        r._was = false;
        renderToc();
      };
    });
    box.querySelectorAll('[data-menu]').forEach(b => b.onclick = ev => { ev.stopPropagation(); layerMenu(ENTRY[b.dataset.menu], b); });
    box.querySelectorAll('[data-gmenu]').forEach(b => b.onclick = ev => { ev.stopPropagation(); groupMenu(GROUPS.find(x => x.id === b.dataset.gmenu), b); });
    box.querySelectorAll('.tl').forEach(r => r.addEventListener('contextmenu', ev => { ev.preventDefault(); layerMenu(ENTRY[r.dataset.k], null, ev); }));
    box.querySelectorAll('.tg-h[data-gh]').forEach(h => h.addEventListener('contextmenu', ev => { ev.preventDefault(); groupMenu(GROUPS.find(x => x.id === h.dataset.gh), null, ev); }));
    $('tocAdd').onclick = e => { e.stopPropagation(); addLayerMenu(e.currentTarget); };
    $('tocGroup').onclick = () => newGroup();
    box.querySelectorAll('[data-tlist]').forEach(b => b.onclick = () => { TOC_VIEW.list = b.dataset.tlist; tocViewSave(); renderToc(); });
    const opt = box.querySelector('[data-tlist-opt]'); if (opt) opt.onclick = tocOptions;
    box.querySelectorAll('[data-lfold]').forEach(b => b.onclick = () => { const s = new Set(TOC_VIEW.shut || []), id = b.dataset.lfold; if (s.has(id)) s.delete(id); else s.add(id); TOC_VIEW.shut = [...s].slice(-200); tocViewSave(); renderToc(); });
    box.querySelectorAll('[data-selectable]').forEach(i => i.onchange = () => { const e = ENTRY[i.dataset.selectable]; e.selectable = i.checked;
      if (!i.checked && selected && selected.set === 'f' && e.fl && String(selected.layer) === String(e.fl.id)) selectShape(null); renderToc(); });
    if (TOC_VIEW.list === 'order') wireDrag(box);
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
    if (e.fl && flIsTable(e.fl)) return tableMenu(e, btn, ev);
    const g = groupOf(e.key);
    const dl = e.lyr && e.lyr.db ? e.lyr : null, dlWhy = dl ? dbEditWhy(dl) : '';
    const items = [
      { head: e.name },
      ...(dl ? [{ label: 'New Feature (draw)…', icon: 'fa-pen-nib', disabled: !!dlWhy || !/Polygon|Polyline/.test(dl.db.geometry || ''), hint: dlWhy || dbWhere(dl), run: () => dbStartSketch(dl) }, '-'] : []),
      { label: 'Zoom To Layer', icon: 'fa-magnifying-glass-location', run: () => zoomEntry(e), disabled: e.grid },
      { label: 'Open Attribute Table', icon: 'fa-table', run: () => openAttr(e), disabled: e.grid },
      ...(e.fl && !pltType(e.fl.geometry_type) ? [{ label: 'Buffer…', icon: 'fa-bullseye', disabled: !(e.fl.features.features || []).length, run: () => bufferTool(e.fl) }] : []),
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
  // A table's menu (2026-11-27): no map items; Open, its Properties, Export, Start / Stop Editing, Delete.
  function tableMenu(e, btn, ev) {
    const l = e.fl, g = groupOf(e.key);
    showMenu([{ head: e.name },
      { label: 'Open', icon: 'fa-table', hint: 'attribute table', run: () => openAttr(e) },
      { label: 'Table Properties…', icon: 'fa-table-list', disabled: !l.can_manage, hint: l.can_manage ? 'fields, domains, subtypes' : 'made by ' + (l.created_by_name || 'someone else'), run: () => flEditor(l, { tab: 'fields' }) },
      { label: 'Export…', icon: 'fa-file-csv', hint: 'all rows (CSV)', run: () => { openAttr(e); attrExport(e, ATTR, l.features.features); } },
      '-',
      { label: 'Move to group', icon: 'fa-folder-tree', run: b => showMenu([{ head: 'Move ' + e.name + ' to' }, ...flatGroups().filter(x => x !== g && !x.kids).map(x => ({ label: gName(x), icon: 'fa-folder', run: () => moveTo(e.key, x) })), '-', { label: 'New group…', icon: 'fa-folder-plus', run: () => newGroup([e.key]) }], b) },
      editables().some(x => x.key === e.key) && EDITING.has(e.key)
        ? { label: 'Stop Editing', icon: 'fa-circle-stop', run: () => setEditing([e.key], false) }
        : { label: 'Start Editing', icon: 'fa-pen-to-square', disabled: true },   // as every layer's (user, 2026-11-24): the Editor on the toolbar starts it
      { label: 'Delete table', icon: 'fa-trash-can', danger: true, disabled: !l.can_manage, hint: l.can_manage ? 'from every map' : 'made by ' + (l.created_by_name || 'someone else'), run: () => flDeleteLayer(l) }], btn, ev);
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
      ...(g.plt && !g.plt.local ? [{ label: 'Export to File Geodatabase', icon: 'fa-database', hint: 'Points, Lines, Plots and their relationship classes',
        run: () => flPltExportGdb(g.plt).catch(x => topMsg('Not exported: ' + x.message)) }] : []),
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
    if (e.lyr.db) dbKeepLayers();
    renderToc();
  }

  /* zoom, export */
  function zoomFeats(fs) {
    const bb = new maplibregl.LngLatBounds(); let any = false;
    fs.forEach(f => lyrParts(f.geometry, c => { bb.extend(c); any = true; }, () => {}));
    if (any && mapReady) map.fitBounds(bb, { padding: fitPad(60), maxZoom: 18, duration: 500 });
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
      dbRestoreLayers();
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
      : [['Data Type', THIS_PLAN + ' (on the card)'], ['Note', e.group === 'plan-feat' ? 'Goes with the plan when it is submitted' : e.group === 'plan-gfx' || e.group === 'plan-text' ? 'Graphics stay on this map: they are not submitted with the plan' : '']];
    src.push(['Projected Coordinate System', GRID_NAME[code] || code], ['Records', feats.length]);
    const scaleSel = (k, val) => `<select data-lp="${k}"><option value="0">&lt;None&gt;</option>${[...new Set([...LP_SCALES, val || 0].filter(Boolean))].sort((a, b) => a - b).map(s => `<option value="${s}" ${s === val ? 'selected' : ''}>1:${s.toLocaleString('en')}</option>`).join('')}</select>`;
    const fieldsList = lpFields(e), colsAll = l ? [...(SHOW_OID_TABLE ? ['_oid'] : []), '_shape', ...fieldsList, ...(l.geometry_type !== 'point' ? ['_len'] : []), ...(l.geometry_type === 'polygon' ? ['_area'] : [])] : fieldsList;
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

  /* ---------- Buffer (Kunle, 2026-11-29, ArcToolbox's Buffer dialog + its help) ----------
   | Buffer polygons around the features of a layer, to a distance: a value in a unit, or a number field of the input
   | (each feature its own distance). Side Type FULL / LEFT / RIGHT (lines) / OUTSIDE_ONLY (polygons); End Type ROUND /
   | FLAT (lines); Method PLANAR (in the card's coordinate system, metres) or GEODESIC (each feature in its own
   | transverse Mercator, centred on it); Dissolve Type NONE (one buffer per feature, keeping its attributes, BUFF_DIST, ORIG_FID),
   | ALL (one merged buffer) or LIST (merged where the Dissolve Fields are the same). Written into a new or existing
   | polygon feature class. The geometry is JSTS (maps/vendor/jsts.min.js, loaded when the tool opens). A merged buffer
   | made of separate pieces is saved as one feature per piece: feature classes hold single-part shapes. */
  const BUF_UNITS = { Meters: 1, Kilometers: 1000, Feet: 0.3048, Yards: 0.9144, Miles: 1609.344, 'Nautical Miles': 1852 };
  const BUF_MAX = 2000;
  let jstsReady = null;
  function loadJsts() {
    if (window.jsts) return Promise.resolve(window.jsts);
    if (jstsReady) return jstsReady;
    const base = document.querySelector('script[src*="maps/vendor/proj4.js"]');
    const src = base ? base.src.replace(/proj4\.js.*$/, 'jsts.min.js') : '/maps/vendor/jsts.min.js';
    jstsReady = new Promise((ok, no) => { const s = document.createElement('script'); s.src = src; s.onload = () => window.jsts ? ok(window.jsts) : no(new Error('The geometry library did not load.')); s.onerror = () => { jstsReady = null; no(new Error('The geometry library could not be loaded.')); }; document.head.appendChild(s); });
    return jstsReady;
  }
  // The layers a buffer can be made from: feature classes with shapes (a plotting layer's Points / Lines / Polygon too)
  // and the shapes drawn on this map.
  function bufInputs() {
    const out = FL.filter(l => !flIsTable(l) && !pltType(l.geometry_type) && (l.features.features || []).length)
      .map(l => ({ id: String(l.id), name: flName(l) + (l.local ? ' (this computer)' : ''), geo: l.geometry_type, fields: (l.fields || []).filter(f => f.type !== 'image'), feats: () => l.features.features, l }));
    const dr = DRAWN.filter(f => ['point', 'line', 'polygon', 'road'].includes(f.type));
    if (dr.length) out.push({ id: 'drawn', name: 'Drawn shapes (this map)', geo: 'mixed', fields: [{ name: 'name', alias: 'Name', type: 'text', length: 120 }],
      feats: () => dr.map(f => ({ type: 'Feature', id: f.id, geometry: f.type === 'point' ? { type: 'Point', coordinates: f.coords[0] } : f.type === 'polygon' ? { type: 'Polygon', coordinates: [[...f.coords, f.coords[0]]] } : { type: 'LineString', coordinates: f.coords }, properties: { name: f.name, _fid: f.id } })) });
    return out;
  }
  function bufferTool(pre) {
    if (!FL_URL) { topMsg('Feature layers are not available on this map.'); return; }
    const ins = bufInputs();
    if (!ins.length) { topMsg('There is nothing to buffer: add a layer with features, or draw a shape first.'); return; }
    const in0 = pre ? ins.find(x => x.id === String(pre.id)) : null;
    const unitOpts = Object.keys(BUF_UNITS).map(u => `<option ${u === 'Meters' ? 'selected' : ''}>${u}</option>`).join('');
    const d = flDialog('<i class="fas fa-bullseye" style="color:#1d4ed8"></i> Buffer',
      // One column, Property | Value, as the Plan properties' Attributes (user, 2026-11-29: "no need to make this side by side").
      `<div class="spc-fl-at"><table class="spc-fl-pg"><thead><tr><th>Property</th><th>Value</th></tr></thead><tbody>
         <tr><th><label for="spc-bf-in">Input Features</label></th><td><select id="spc-bf-in" data-bf="in">${ins.map(x => `<option value="${esc(x.id)}" ${in0 && in0.id === x.id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select></td></tr>
         <tr><th>Selected features only</th><td><label style="display:flex;gap:8px;align-items:center;font-weight:400"><input type="checkbox" data-bf="sel"> <span data-bf-seltext></span></label></td></tr>
         <tr><th><label for="spc-bf-out">New layer name</label></th><td><input type="text" id="spc-bf-out" data-bf="out" maxlength="60"><div class="spc-fl-note" style="margin-top:4px">The buffers go into a new layer with this name. After OK you choose where it is saved (KLAES server or this computer); find it again in the Layers panel or under My saved buffers below.</div></td></tr>
         <tr><th>Distance from</th><td><label style="display:inline-flex;gap:6px;align-items:center;font-weight:400;margin-right:14px"><input type="radio" name="spc_bf_dk" value="unit" checked> Linear unit</label><label style="display:inline-flex;gap:6px;align-items:center;font-weight:400"><input type="radio" name="spc_bf_dk" value="field"> Field</label></td></tr>
         <tr><th><label for="spc-bf-dist">Distance</label></th><td><input id="spc-bf-dist" type="number" step="any" data-bf="dist" placeholder="e.g. 100" aria-label="Distance"></td></tr>
         <tr><th><label for="spc-bf-unit">Distance unit</label></th><td><select id="spc-bf-unit" data-bf="unit" aria-label="Unit">${unitOpts}</select></td></tr>
         <tr><th><label for="spc-bf-dfield">Distance field</label></th><td><select id="spc-bf-dfield" data-bf="dfield" aria-label="Distance field" disabled></select></td></tr>
         <tr><th><label for="spc-bf-funit">Field unit</label></th><td><select id="spc-bf-funit" data-bf="funit" aria-label="Unit of the field" disabled>${unitOpts}</select></td></tr>
         <tr><th><label for="spc-bf-side">Side Type</label></th><td><select id="spc-bf-side" data-bf="side"><option value="FULL">FULL</option><option value="LEFT">LEFT</option><option value="RIGHT">RIGHT</option><option value="OUTSIDE_ONLY">OUTSIDE_ONLY</option></select></td></tr>
         <tr><th><label for="spc-bf-end">End Type</label></th><td><select id="spc-bf-end" data-bf="end"><option value="ROUND">ROUND</option><option value="FLAT">FLAT</option></select></td></tr>
         <tr><th><label for="spc-bf-method">Method</label></th><td><select id="spc-bf-method" data-bf="method"><option value="PLANAR">PLANAR</option><option value="GEODESIC">GEODESIC</option></select></td></tr>
         <tr><th><label for="spc-bf-dis">Dissolve Type</label></th><td><select id="spc-bf-dis" data-bf="dis"><option value="NONE">NONE</option><option value="ALL">ALL</option><option value="LIST">LIST</option></select></td></tr>
         <tr><th style="vertical-align:top">Dissolve Field(s)</th><td><fieldset data-bf="listbox" style="border:0;padding:0;margin:0" disabled>
           <div data-bf="list" style="display:grid;gap:4px;max-height:140px;overflow:auto"></div>
           <div style="display:flex;gap:8px;margin-top:6px"><button type="button" data-bf="all">Select All</button><button type="button" data-bf="none">Unselect All</button></div></fieldset></td></tr>
       </tbody></table></div>
       <div class="spc-fl-note" data-bf="note"></div>
       <details data-bf="saved" style="border:1.5px solid #cbd5e1;border-radius:6px;padding:6px 10px"></details>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> OK</button>', true);
    const q = k => d.querySelector(`[data-bf="${k}"]`);
    const inp = () => ins.find(x => x.id === q('in').value);
    const selIds = x => {
      if (!x.l) return [];
      if (ATTR && ATTR.e.fl === x.l && ATTR.sel && ATTR.sel.size) return [...ATTR.sel].map(i => ATTR.fs[i]).map(f => String(f.properties._fid ?? f.id));
      return selected && selected.set === 'f' && String(selected.layer) === x.id ? [String(selected.id)] : [];
    };
    const sync = () => {
      const x = inp(), ids = selIds(x), numeric = x.fields.filter(f => ['integer', 'decimal'].includes(f.type));
      q('sel').disabled = !ids.length; if (!ids.length) q('sel').checked = false;
      d.querySelector('[data-bf-seltext]').textContent = `Selected features only (${ids.length} selected)`;
      const keepD = q('dfield').value;
      q('dfield').innerHTML = numeric.length ? numeric.map(f => `<option value="${esc(f.name)}" ${f.name === keepD ? 'selected' : ''}>${esc(f.alias || f.name)}</option>`).join('') : '<option value="">(no number field)</option>';
      const byField = (d.querySelector('[name=spc_bf_dk]:checked') || {}).value === 'field';
      q('dist').disabled = byField; q('unit').disabled = byField; q('dfield').disabled = !byField || !numeric.length; q('funit').disabled = !byField;
      const keepL = new Set([...d.querySelectorAll('[data-bf="list"] input:checked')].map(i => i.value));
      q('list').innerHTML = x.fields.map(f => `<label style="display:flex;gap:8px;align-items:center;font-size:13px"><input type="checkbox" value="${esc(f.name)}" ${keepL.has(f.name) ? 'checked' : ''}> ${esc(f.alias || f.name)}</label>`).join('') || '<span class="spc-fl-note">This layer has no fields.</span>';
      q('listbox').disabled = q('dis').value !== 'LIST';
      // The buffers always go into a new layer, as ArcGIS's Buffer (user, 2026-11-30: "these two options are confusing";
      // chose "always a new layer"): its name follows the input until it is typed over.
      if (!q('out').dataset.typed) q('out').value = bufName(x);
      const n = (q('sel').checked ? ids.length : x.feats().length);
      q('note').innerHTML = `${n} feature(s) will be buffered${x.geo === 'polygon' ? '' : x.geo === 'point' ? ' (End Type does not apply to points)' : ''}. PLANAR uses <b>${esc(GRID_NAME[gridCode()] || gridCode())}</b>, the coordinate system chosen on the card.`;
    };
    // My saved buffers (user, 2026-11-30: "where will they go back to the ones that they saved before ... edit or delete"):
    // the layers made by this tool that this map shows (one's own), with Open table, Zoom to and Delete.
    const savedIn = l => l.local ? `this computer (${l.local === 'gdb' ? (l.gdb || 'File Geodatabase') + '.gdb' : 'Shapefile'})` : `KLAES server${l.geodatabase ? ' · ' + l.geodatabase + (l.feature_dataset ? ' › ' + l.feature_dataset : '') : ''}`;
    const drawSaved = () => {
      const bs = FL.filter(l => l.is_buffer && !l.parent_id).sort((a, b) => flName(a).localeCompare(flName(b)));
      const box = q('saved'), was = box.open;
      box.innerHTML = `<summary style="cursor:pointer;font-weight:600;font-size:13px"><i class="fas fa-layer-group" style="color:#1d4ed8"></i> My saved buffers (${bs.length})</summary>`
        + (bs.length ? `<table class="spc-fl-t" style="margin-top:6px;width:100%;table-layout:fixed"><thead><tr><th style="width:44px">S/N</th><th>Layer</th><th style="width:44px"></th></tr></thead><tbody>${bs.map((l, i) => `<tr data-bl="${esc(l.id)}"><td>${i + 1}</td>
            <td style="overflow-wrap:anywhere"><b>${esc(flName(l))}</b><div class="spc-fl-note">${l.features.features.length.toLocaleString('en')} shape(s) · ${esc(savedIn(l))}</div></td>
            <td><button type="button" class="tl-menu" data-ba aria-label="Actions" title="Actions"><i class="fas fa-ellipsis-vertical"></i></button></td></tr>`).join('')}</tbody></table>`
          : '<p class="spc-fl-note" style="margin:6px 0 0">None yet. A buffer saved into a new layer is listed here, and in the Layers panel.</p>');
      box.open = was || (bs.length > 0 && bs.length <= 5);
      box.querySelectorAll('tr[data-bl]').forEach(tr => {
        const l = FL.find(y => String(y.id) === tr.dataset.bl), e = l && ENTRY[flKey(l)]; if (!l) return;
        const show = () => { if (e && !e.on) { e.on = true; applyVis(e, true); renderToc(); } };
        tr.querySelector('[data-ba]').onclick = ev => { ev.stopPropagation(); showMenu([
          { label: 'Open table', icon: 'fa-table', hint: 'edit or delete its buffers', run: () => { d.close(); show(); if (e) openAttr(e); } },
          { label: 'Zoom to', icon: 'fa-magnifying-glass-location', run: () => { d.close(); show(); if (!zoomFeats(l.features.features)) topMsg(`${flName(l)} has no shapes.`); bufReveal(l); } },
          '-',
          { label: 'Delete layer', icon: 'fa-trash-can', danger: true, disabled: !l.can_manage, hint: l.can_manage ? '' : 'made by someone else', run: () => flDeleteLayer(l, () => { drawSaved(); sync(); }) },
        ], ev.currentTarget); };
      });
    };
    drawSaved();
    q('in').onchange = sync; q('sel').onchange = sync; q('dis').onchange = sync;
    q('out').oninput = () => { q('out').dataset.typed = q('out').value.trim() ? '1' : ''; d.err(''); };
    d.querySelectorAll('[name=spc_bf_dk]').forEach(r => r.onchange = sync);
    q('all').onclick = () => d.querySelectorAll('[data-bf="list"] input').forEach(i => { i.checked = true; });
    q('none').onclick = () => d.querySelectorAll('[data-bf="list"] input').forEach(i => { i.checked = false; });
    sync();
    if (in0 && selIds(in0).length) { q('sel').checked = true; sync(); }
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; d.err('');
      const x = inp(), ids = new Set(q('sel').checked ? selIds(x) : []);
      const feats = x.feats().filter(f => !ids.size || ids.has(String(f.properties._fid ?? f.id)));
      const byField = (d.querySelector('[name=spc_bf_dk]:checked') || {}).value === 'field';
      const opt = { side: q('side').value, end: q('end').value, method: q('method').value, dis: q('dis').value,
        list: [...d.querySelectorAll('[data-bf="list"] input:checked')].map(i => i.value),
        dist: byField ? null : +q('dist').value * BUF_UNITS[q('unit').value], field: byField ? q('dfield').value : null, fscale: BUF_UNITS[q('funit').value] };
      if (!feats.length) { d.err('No features to buffer.'); return; }
      const name = q('out').value.trim();
      if (!/^[A-Za-z][A-Za-z0-9 _-]*$/.test(name)) { d.err('New layer name: start with a letter; letters, numbers, spaces, _ or - only.'); q('out').focus(); return; }
      if (feats.length > BUF_MAX) { d.err(`At most ${BUF_MAX.toLocaleString('en')} features at a time: select some first.`); return; }
      if (!byField && (!isFinite(opt.dist) || opt.dist === 0)) { d.err('Type the distance.'); return; }
      if (byField && !opt.field) { d.err('Choose the field that holds each feature\'s distance.'); return; }
      if (opt.dis === 'LIST' && !opt.list.length) { d.err('Tick the Dissolve Field(s), or choose another Dissolve Type.'); return; }
      if ((opt.side === 'LEFT' || opt.side === 'RIGHT') && x.geo !== 'line' && x.geo !== 'mixed') { d.err(`Side Type ${opt.side} is for line features only.`); return; }
      if (opt.side === 'OUTSIDE_ONLY' && x.geo !== 'polygon' && x.geo !== 'mixed') { d.err('Side Type OUTSIDE_ONLY is for polygon features only.'); return; }
      btn.disabled = true;
      let res;
      try { res = bufMake(await loadJsts(), feats, opt); } catch (e) { d.err(e.message); btn.disabled = false; return; }
      if (!res.items.length) { d.err('No buffer was made: check the distance (a zero or blank distance makes none).'); btn.disabled = false; return; }
      const fields = bufFields(x, opt);
      const go = l => bufWrite(l, res, x);
      d.close(); flEditor(null, { type: 'polygon', name: name, fields, madeBy: 'buffer', after: go });
    };
  }
  const bufName = x => ((x.l ? (x.l.name || 'Layer') : 'Drawn').replace(/[^A-Za-z0-9 _-]/g, '').replace(/^[^A-Za-z]+/, '') || 'Layer').slice(0, 50) + '_Buffer';
  // The output's fields: NONE keeps the input's fields (keys become plain numbers) + BUFF_DIST, ORIG_FID; LIST the
  // Dissolve Fields; ALL none but BUFF_DIST when the distance is one value.
  function bufFields(x, opt) {
    const plain = f => ({ name: f.name, alias: f.alias || f.name, type: f.type, length: f.length ?? null });
    const bd = { name: 'BUFF_DIST', alias: 'Buffer distance (m)', type: 'decimal', length: 18 }, of = { name: 'ORIG_FID', alias: 'Original FID', type: 'integer', length: 18 };
    if (opt.dis === 'NONE') return [...x.fields.filter(f => !['BUFF_DIST', 'ORIG_FID'].includes(f.name)).map(plain), bd, of];
    if (opt.dis === 'LIST') return x.fields.filter(f => opt.list.includes(f.name)).map(plain);
    return opt.field ? [] : [bd];
  }
  // The buffers, in lon / lat: [{ geometry (Polygon), values }].
  function bufMake(J, feats, opt) {
    const R = new J.io.GeoJSONReader(), W = new J.io.GeoJSONWriter(), BP = J.operation.buffer.BufferParameters, BO = J.operation.buffer.BufferOp;
    const code = gridCode();
    const projOf = f => {
      if (opt.method === 'PLANAR') return { fwd: c => toXY(code, c[0], c[1]), inv: c => toLL(code, c[0], c[1]) };
      // GEODESIC: the feature's own transverse Mercator, centred on it at scale 1 (true to well under 0.01% within a
      // few kilometres of the feature), not the card's zone.
      const cs = []; const walk = a => Array.isArray(a[0]) ? a.forEach(walk) : cs.push(a); walk(f.geometry.coordinates);
      const lon0 = cs.reduce((t, c) => t + c[0], 0) / cs.length, lat0 = cs.reduce((t, c) => t + c[1], 0) / cs.length;
      const def = `+proj=tmerc +lat_0=${lat0} +lon_0=${lon0} +k=1 +x_0=0 +y_0=0 +datum=WGS84 +units=m +no_defs`;
      return { fwd: c => proj4('EPSG:4326', def, [c[0], c[1]]), inv: c => proj4(def, 'EPSG:4326', [c[0], c[1]]) };
    };
    const mapC = (a, fn) => Array.isArray(a[0]) ? a.map(x => mapC(x, fn)) : fn(a);
    const out = [];
    feats.forEach(f => {
      const g0 = f.geometry; if (!g0 || !g0.coordinates) return;
      let m = opt.dist;
      if (opt.field) { const v = f.properties[opt.field]; m = v === null || v === undefined || v === '' ? NaN : +v * opt.fscale; }
      if (!isFinite(m) || m === 0) return;
      const t = g0.type, isLine = /LineString/.test(t), isPoly = /Polygon/.test(t);
      if (m < 0 && !isPoly) return;                                   // only a polygon shrinks (a negative distance)
      const pr = projOf(f), g = R.read({ type: t, coordinates: mapC(g0.coordinates, pr.fwd) });
      const bp = new BP(); bp.setQuadrantSegments(16);
      if (isLine && opt.end === 'FLAT') bp.setEndCapStyle(BP.CAP_FLAT);
      let b;
      if (isLine && (opt.side === 'LEFT' || opt.side === 'RIGHT')) { bp.setSingleSided(true); b = BO.bufferOp(g, opt.side === 'LEFT' ? Math.abs(m) : -Math.abs(m), bp); }
      else b = BO.bufferOp(g, m, bp);
      if (isPoly && opt.side === 'OUTSIDE_ONLY') b = b.difference(g);
      if (b.isEmpty()) return;
      out.push({ jg: b, pr, props: f.properties, fid: f.properties._fid ?? f.id, m });
    });
    // Back to lon / lat, each piece of a multi-part result its own polygon.
    const pieces = (jg, pr) => { const gj = W.write(jg); const polys = gj.type === 'Polygon' ? [gj.coordinates] : gj.type === 'MultiPolygon' ? gj.coordinates : [];
      return polys.map(p => ({ type: 'Polygon', coordinates: p.map(ring => ring.map(c => { const ll = pr.inv(c); return [+ll[0].toFixed(8), +ll[1].toFixed(8)]; })) })); };
    const items = [];
    if (opt.dis === 'NONE') {
      out.forEach(o => { const v = {}; Object.entries(o.props).forEach(([k, val]) => { if (!k.startsWith('_')) v[k] = val; }); v.BUFF_DIST = +o.m.toFixed(3); v.ORIG_FID = /^\d+$/.test(String(o.fid)) ? +o.fid : null;
        pieces(o.jg, o.pr).forEach(geometry => items.push({ geometry, values: v })); });
    } else {
      // Merged: in one projection (the card's system), so the pieces can be joined.
      const pl = { fwd: c => toXY(code, c[0], c[1]), inv: c => toLL(code, c[0], c[1]) };
      const inPlanar = o => { if (opt.method === 'PLANAR') return o.jg; const gj = W.write(o.jg); return R.read({ type: gj.type, coordinates: mapC(mapC(gj.coordinates, o.pr.inv), pl.fwd) }); };
      const groups = new Map();
      out.forEach(o => { const key = opt.dis === 'ALL' ? '*' : JSON.stringify(opt.list.map(n => o.props[n] ?? null)); if (!groups.has(key)) groups.set(key, []); groups.get(key).push(o); });
      const gf = new J.geom.GeometryFactory();
      groups.forEach(os => {
        const u = J.operation.union.UnaryUnionOp.union(gf.createGeometryCollection(os.map(inPlanar)));
        const v = {}; if (opt.dis === 'LIST') opt.list.forEach(n => { v[n] = os[0].props[n] ?? null; });
        if (opt.dis === 'ALL' && !opt.field) v.BUFF_DIST = +os[0].m.toFixed(3);
        pieces(u, pl).forEach(geometry => items.push({ geometry, values: v }));
      });
    }
    return { items, made: out.length };
  }
  async function bufWrite(l, res, x) {
    const has = n => (l.fields || []).some(f => f.name === n);
    let n = 0;
    const made = [];
    topMsg(`Buffer: writing ${res.items.length} polygon(s) into ${flName(l)}…`);
    try {
      for (const it of res.items) {
        const values = {}; Object.entries(it.values).forEach(([k, v]) => { if (has(k)) values[k] = v; });
        if (l.local) { const fid = Date.now() + n; const f = { type: 'Feature', id: fid, geometry: it.geometry, properties: { ...values, _fid: fid, _layer: l.id, _mine: true, _by: 'this computer', _at: new Date().toLocaleString('en-GB') } }; l.features.features.push(f); made.push(f); }
        else { const j = await flFetch(`${FL_URL}/${l.id}/features`, { method: 'POST', json: Object.assign({ values, geometry: it.geometry }, FL_PLAN ? { plan: FL_PLAN } : {}) }); l.features.features.push(j.feature); made.push(j.feature); }
        n++;
      }
    } catch (e) { topMsg(`Buffer: ${n} of ${res.items.length} written, then: ${e.message}`); flRefreshLayer(l); return; }
    flRefreshLayer(l);
    if (l.local) { l.unsaved = true; flLocalKeep(); flLocalSave(l, true).catch(() => {}); }
    // Where they went (user, 2026-11-30): the layer is turned on, lit up in the Layers panel and the map zooms to them.
    const e = ENTRY[flKey(l)]; if (e && !e.on) { e.on = true; applyVis(e, true); renderToc(); }
    zoomFeats(made); bufReveal(l);
    topMsg(`Buffer: ${res.made} feature(s) of ${x.name} buffered; ${n} polygon(s) saved in ${flName(l)} (${l.local ? 'this computer' : 'KLAES server'}). Find it again in the Layers panel, or Buffer › My saved buffers.`);
  }
  // The layer's row in the Layers panel: scrolled to and lit up for a few seconds.
  function bufReveal(l) {
    setTimeout(() => {
      const row = root.querySelector(`.tl[data-k="${CSS.escape(flKey(l))}"]`); if (!row) return;
      row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      row.style.transition = 'background-color .3s'; row.style.backgroundColor = '#fef08a';
      setTimeout(() => { row.style.backgroundColor = ''; }, 4000);
    }, 150);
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
  function openAttr(e, pick) {
    if (e.gis && GIS_TABLE_URL) return openGisTable(e);
    const l = e.fl, MAX = 2000;
    let fs, cols;
    if (l) {
      fs = l.features.features;
      const fields = l.fields || [], gt = l.geometry_type, shape = { point: 'Point', line: 'Polyline', polygon: 'Polygon' }[gt];
      cols = [...(SHOW_OID_TABLE ? [{ k: '_oid', h: 'OBJECTID *', a: 'Object ID', v: f => flOid(f) }] : []), ...(gt === 'table' ? [] : [{ k: '_shape', h: 'Shape *', a: 'Geometry', v: () => shape }]),
        ...fields.map(d => ({ k: d.name, h: d.name, a: d.alias && d.alias !== d.name ? d.alias : '', v: f => flKeyShow(f.properties, d.name), field: d })),
        ...(gt !== 'point' && gt !== 'table' ? [{ k: '_len', h: 'Shape_Length', a: 'Metres', v: f => { const m = flMeasure(f.geometry); return m.len === null ? '' : m.len.toFixed(6); } }] : []),
        ...(gt === 'polygon' ? [{ k: '_area', h: 'Shape_Area', a: 'Square metres', v: f => { const m = flMeasure(f.geometry); return m.area === null ? '' : m.area.toFixed(6); } }] : [])];
    } else {
      fs = e.feats();
      cols = (e.cols || [...new Set(fs.slice(0, 500).flatMap(f => Object.keys(f.properties || {})))].filter(k => !k.startsWith('_')).slice(0, 30))
        .map(c => ({ k: c, h: c, a: '', v: f => f.properties?.[c] }));
    }
    const prev = ATTR && ATTR.e === e ? ATTR : null;
    if (e.attrOrder) { const pos = k => { const i = e.attrOrder.indexOf(k); return i < 0 ? 999 : i; }; cols.sort((a, b) => pos(a.k) - pos(b.k)); }
    // pick: OBJECTIDs to start selected (Sheet Directory › Select its plots).
    ATTR = { e, fs, cols, sel: new Set(pick ? fs.map((f, i) => pick.has(String(f.properties?._fid ?? f.id)) ? i : -1).filter(i => i >= 0) : []), off: prev ? prev.off : new Set(e.attrOff || []), alias: prev ? prev.alias : !!e.attrAlias, sort: prev ? prev.sort : null, sorts: prev ? prev.sorts : null,
      frozen: prev ? prev.frozen : new Set(), anchor: null };
    // Frozen columns stand first and stay in view while the table scrolls sideways (phase 3, 2026-11-27).
    const A = ATTR, shown = () => { const s = A.cols.filter(c => !A.off.has(c.k)); return [...s.filter(c => A.frozen.has(c.k)), ...s.filter(c => !A.frozen.has(c.k))]; };
    // Sorting: one field (heading click), or several (Advanced Sorting: up to four, each ascending or descending).
    const cmpVals = (x, y) => { const nx = parseFloat(x), ny = parseFloat(y);
      return Number.isFinite(nx) && Number.isFinite(ny) && /^-?[\d.]+$/.test(String(x)) && /^-?[\d.]+$/.test(String(y)) ? nx - ny : String(x ?? '').localeCompare(String(y ?? ''), 'en', { numeric: true }); };
    const order = () => { const idx = fs.map((f, i) => i).slice(0, MAX), keys = (A.sorts || (A.sort ? [A.sort] : [])).map(s => [A.cols.find(x => x.k === s.k), s.dir]).filter(([c]) => c);
      if (keys.length) idx.sort((a, b) => { for (const [c, dir] of keys) { const r = cmpVals(c.v(fs[a]), c.v(fs[b])); if (r) return dir * r; } return a - b; }); return idx; };
    const canDel = f => l && (l.local || f?.properties?._mine) && EDITING.has(flKey(l));
    const tbl = flIsTable(l);
    const tools = `<span class="at-tools"><button type="button" data-at-opt title="Table Options"><i class="fas fa-table-list"></i> Table Options <i class="fas fa-caret-down"></i></button>`
      // A table's rows are added here (2026-11-27): Editor > Start Editing first.
      + (tbl ? `<button type="button" data-at-add title="Add Row: a new row (Start Editing first)"><i class="fas fa-plus"></i> Add Row</button>` : '')
      + (l ? `<button type="button" data-at-edit disabled title="Open the selected record's attributes (or double-click a row)"><i class="fas fa-pen-to-square"></i> Attributes</button><button type="button" data-at-del disabled title="Delete the selected records"><i class="fas fa-trash-can"></i> Delete</button>` : '') + '</span>';
    attrShow(`<b><i class="fas fa-table"></i> ${esc(e.name)}</b><span class="spc-note" data-at-count></span>${tools}`, '<table><thead></thead><tbody></tbody></table>');
    const thead = attrEl.querySelector('thead'), tbody = attrEl.querySelector('tbody'), count = attrEl.querySelector('[data-at-count]');
    const draw = () => {
      const cs = shown();
      const sortMark = k => { const ss = A.sorts || (A.sort ? [A.sort] : []), i = ss.findIndex(x => x.k === k); return i < 0 ? '' : (ss[i].dir > 0 ? ' ▲' : ' ▼') + (ss.length > 1 ? i + 1 : ''); };
      thead.innerHTML = `<tr><th>S/N</th>${cs.map(c => `<th data-col="${esc(c.k)}" title="${esc(c.a || c.h)} · right-click: sort, summarize, statistics, calculate, freeze, turn off">${A.frozen.has(c.k) ? '<i class="fas fa-thumbtack" style="font-size:9px;color:#64748b"></i> ' : ''}${esc(A.alias && c.a ? c.a : c.h)}${sortMark(c.k)}</th>`).join('')}</tr>`;
      const idx = order();
      tbody.innerHTML = idx.length ? idx.map((i, n) => `<tr data-r="${i}" class="${A.sel.has(i) ? 'sel' : ''}"><td>${n + 1}</td>${cs.map(c => `<td>${attrCell(c.v(fs[i]))}</td>`).join('')}</tr>`).join('')
        : `<tr class="none"><td colspan="${cs.length + 1}">No records yet${tbl ? ': Start Editing (Editor on the toolbar), then Add Row.' : l ? ': draw a shape into this layer and it is listed here.' : '.'}</td></tr>`;
      syncSel();
      // Freeze: S/N and the frozen columns stick to the left edge.
      const nf = cs.filter(c => A.frozen.has(c.k)).length;
      if (nf) { const ths = [...thead.querySelectorAll('th')].slice(0, nf + 1), lefts = ths.map(th => th.offsetLeft);
        attrEl.querySelectorAll('tr').forEach(tr => [...tr.children].slice(0, nf + 1).forEach((td, i) => { td.style.position = 'sticky'; td.style.left = lefts[i] + 'px'; td.style.zIndex = td.tagName === 'TH' ? 3 : 1; td.style.background = td.tagName === 'TH' ? '' : (tr.classList.contains('sel') ? '' : '#fff'); if (i === nf) td.style.boxShadow = '2px 0 0 #cbd5e1'; })); }
    };
    // The selection: highlighted in the table and on the map; the buttons follow it.
    const syncSel = () => {
      tbody.querySelectorAll('tr[data-r]').forEach(tr => tr.classList.toggle('sel', A.sel.has(+tr.dataset.r)));
      count.textContent = `${fs.length.toLocaleString()} record${fs.length === 1 ? '' : 's'}${fs.length > MAX ? ` · first ${MAX.toLocaleString()} shown` : ''} · ${A.sel.size} selected`;
      if (mapReady && !tbl) { attrHl([...A.sel].map(i => fs[i]).filter(Boolean)); }
      if (tbl) { const ab = attrEl.querySelector('[data-at-add]'), ed = EDITING.has(flKey(l)), hist = l.versioned && typeof VER !== 'undefined' && VER.hist;
        ab.disabled = !ed || !!hist; ab.title = hist ? 'A historical version is read only' : ed ? 'Add Row: a new row in this table' : 'Start editing this table first (Editor on the toolbar)'; }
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
        ...(tbl ? [] : [{ label: 'Flash', icon: 'fa-bolt', run: () => attrFlash([f]) },
        { label: 'Zoom To', icon: 'fa-magnifying-glass-plus', run: () => attrGoTo(f.geometry) },
        { label: 'Pan To', icon: 'fa-hand', run: () => attrPan([f]) }]),
        { label: 'Identify…', icon: 'fa-circle-info', run: () => attrIdentify(e, f) },
        { label: A.sel.has(i) && A.sel.size > 1 ? 'Unselect' : 'Select/Unselect', icon: 'fa-square-check', run: () => { if (A.sel.has(i)) A.sel.delete(i); else A.sel.add(i); syncSel(); } },
        ...(l ? [{ label: 'Attributes…', icon: 'fa-pen-to-square', run: () => flAttrForm(l, f, null) }] : []),
        '-',
        { label: 'Zoom To Selected', icon: 'fa-magnifying-glass-location', disabled: !many.length || tbl, run: () => zoomFeats(many) },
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
      // The column menu, as ArcMap's (phase 3, 2026-11-27).
      const ed = l && (l.local || EDITING.has(flKey(l))), hist = l && l.versioned && typeof VER !== 'undefined' && VER.hist;
      const calcOk = l && c.field && c.field.type !== 'image' && !(l.editor_tracking && ATTR_TRACK.includes(c.k));
      const why = !l ? 'feature layers only' : !c.field ? 'not a field' : c.field.type === 'image' ? 'a picture field' : !calcOk ? 'KLAES fills it (editor tracking)' : hist ? 'historical: read only' : !ed ? 'start editing first' : '';
      showMenu([{ head: c.a || c.h },
        { label: 'Sort Ascending', icon: 'fa-arrow-up-a-z', run: () => { A.sort = { k, dir: 1 }; A.sorts = null; draw(); } },
        { label: 'Sort Descending', icon: 'fa-arrow-down-z-a', run: () => { A.sort = { k, dir: -1 }; A.sorts = null; draw(); } },
        { label: 'Advanced Sorting…', icon: 'fa-arrow-down-wide-short', run: () => attrAdvSort(A, draw) }, '-',
        { label: 'Summarize…', icon: 'fa-layer-group', run: () => attrSummarize(e, A, k, selFeats()) },
        { label: 'Statistics…', icon: 'fa-chart-column', run: () => attrStats(e, A, k, selFeats()) }, '-',
        { label: 'Field Calculator…', icon: 'fa-calculator', disabled: !calcOk || !ed || !!hist, hint: why, run: () => attrCalc(e, A, k, selFeats(), draw) },
        { label: 'Calculate Geometry…', icon: 'fa-ruler-combined', disabled: !calcOk || !ed || !!hist || flIsTable(l) || !['decimal', 'integer', 'text'].includes(c.field?.type), hint: why || (['decimal', 'integer', 'text'].includes(c.field?.type) ? '' : 'a number or text field'), run: () => attrCalcGeom(e, A, k, selFeats(), draw) }, '-',
        { label: 'Turn Field Off', icon: 'fa-eye-slash', disabled: shown().length <= 1, run: () => { A.off.add(k); draw(); } },
        { label: A.frozen.has(k) ? 'Unfreeze Column' : 'Freeze Column', icon: 'fa-thumbtack', run: () => { if (A.frozen.has(k)) A.frozen.delete(k); else A.frozen.add(k); draw(); } }, '-',
        { label: 'Delete Field', icon: 'fa-trash-can', danger: true, disabled: !l || !c.field || !l.can_manage || !!l.portal && !FL_PORTAL, hint: !l || !c.field ? 'not a field' : l.can_manage ? '' : 'made by someone else', run: () => attrDeleteField(e, l, c.field) },
        { label: 'Properties…', icon: 'fa-sliders', disabled: !(c.field && l && l.can_manage), run: () => flEditor(l, { tab: 'fields' }) }], null, ev);
    };
    thead.onclick = ev => { const th = ev.target.closest('th[data-col]'); if (!th) return; const k = th.dataset.col; A.sorts = null; A.sort = A.sort && A.sort.k === k ? { k, dir: -A.sort.dir } : { k, dir: 1 }; draw(); };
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
    if (tbl) attrEl.querySelector('[data-at-add]').onclick = () => flAttrForm(l, null, null);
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
    const rows = l ? [...(SHOW_OID ? [['OID', flOid(f)]] : []), ...(l.fields || []).map(d => [d.alias || d.name, flKeyShow(p, d.name)])] : Object.entries(p).filter(([k]) => !k.startsWith('_'));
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
      // Move Point (2026-11-29): a plot corner moves with its lines and plots (PlotFabricEdits on the server).
      ...(gt === 'point' && !l.local ? [{ label: 'Move Point', icon: 'fa-up-down-left-right', disabled: !(own || l.can_manage) || !ed,
        hint: !(own || l.can_manage) ? 'drawn by someone else' : !ed ? 'start editing the layer first' : l.plotting_role === 'points' && f.properties.PlotID != null ? 'its lines and plot follow' : 'drag it, then Save',
        run: () => flMovePoint(l, f) }] : []),
      { label: 'Add access road', icon: 'fa-road', disabled: gt === 'point', hint: gt === 'point' ? 'a line or a polygon' : gt === 'polygon' ? 'on the sides you choose' : 'along this line', run: () => addRoadAlong(flName(l), ring, line) },
      '-',
      { label: 'Open Attribute Table', icon: 'fa-table', run: () => { const e = ENTRY[flKey(l)]; if (e) openAttr(e); } },
      { label: 'Delete', icon: 'fa-trash-can', danger: true, disabled: !own || !ed, hint: !own ? 'drawn by someone else' : !ed ? 'start editing the layer first' : 'its properties show first',
        run: () => { selectShape({ set: 'f', layer: l.id, id: f.id }); deleteSelected(); } },
      { label: 'Layer Properties…', icon: 'fa-sliders', disabled: !l.can_manage, run: () => flEditor(l, { tab: 'fields' }) },
    ], null, ev);
  }
  /* Move Point (2026-11-29, the plan's 2a): the point as a handle; drag it (it snaps to other points and corners), Save
   | sends the new place with its X / Y in the map's grid. A plot corner of a plotting / e-Charting layer takes its copies,
   | lines and plots with it (the server answers with the parts to redraw); inside a version a corner is refused. */
  let flMv = null;
  function flMovePoint(l, f) {
    if (flMv) flMvEnd();
    if (typeof dbVx !== 'undefined' && dbVx) dbVxEnd();
    const corner = l.plotting_role === 'points' && f.properties.PlotID != null;
    const bar = document.createElement('div');
    bar.className = 'spc-dbvx-bar';
    bar.style.cssText = 'position:absolute;top:10px;left:50%;transform:translateX(-50%);z-index:30;background:#fff;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 4px 14px rgba(0,0,0,.18);padding:5px 8px;display:flex;gap:8px;align-items:center;font-size:12px;white-space:nowrap;max-width:calc(100% - 20px)';
    bar.innerHTML = `<i class="fas fa-up-down-left-right" style="color:#1d4ed8"></i> <span style="overflow:hidden;text-overflow:ellipsis">Moving <b>${esc(flName(l))} ${esc(f.properties._fid)}</b>: drag it${corner ? '; its lines and plot follow' : ''}</span>
      <span data-mv-xy style="color:#64748b"></span>
      <button type="button" data-mv-cancel style="padding:3px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff">Cancel</button>
      <button type="button" data-mv-save style="padding:3px 10px;border:0;border-radius:6px;background:#1d4ed8;color:#fff" disabled>Save</button>`;
    map.getContainer().appendChild(bar);
    flMv = { l, f, bar, at: [...f.geometry.coordinates], drag: false };
    map.addSource('flmv', { type: 'geojson', data: { type: 'Point', coordinates: flMv.at } });
    map.addLayer({ id: 'flmv-pt', type: 'circle', source: 'flmv', paint: { 'circle-radius': 8, 'circle-color': '#f59e0b', 'circle-stroke-color': '#fff', 'circle-stroke-width': 2 } });
    map.on('mousedown', 'flmv-pt', flMvDown); map.on('mousemove', flMvMove); map.on('mouseup', flMvUp);
    bar.querySelector('[data-mv-cancel]').onclick = () => { flMvEnd(); topMsg('Point not moved.'); };
    bar.querySelector('[data-mv-save]').onclick = async ev => {
      const b = ev.currentTarget; b.disabled = true;
      const p = f.properties, values = Object.fromEntries((l.fields || []).filter(fd => fd.type !== 'image').map(fd => [fd.name, p[fd.name] ?? null]));
      const xy = toXY(gridCode(), flMv.at[0], flMv.at[1]), names = (l.fields || []).map(fd => fd.name);
      if (names.includes('x')) values.x = +xy[0].toFixed(3);
      if (names.includes('y')) values.y = +xy[1].toFixed(3);
      try {
        const j = await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${p._fid}`, { method: 'POST', json: { values, geometry: { type: 'Point', coordinates: flMv.at } } });
        flMvEnd();
        if (j.parts && j.parts.length) flApplyParts(j.parts);
        else { const arr = l.features.features, i = arr.findIndex(x => x.id === j.feature.id); if (i >= 0) arr[i] = j.feature; flRefreshLayer(l); }
        topMsg(`${flName(l)} ${p._fid}: moved${j.parts && j.parts.length ? ' with its lines and plot' : ''}.`);
      } catch (e) { b.disabled = false; topMsg(e.message); }
    };
  }
  function flMvDown(e) { if (!flMv || e.originalEvent.button !== 0) return; e.preventDefault(); flMv.drag = true; map.dragPan.disable(); map.getCanvas().style.cursor = 'grabbing'; }
  function flMvMove(e) {
    if (!flMv || !flMv.drag) return;
    const s = typeof snapAt === 'function' ? snapAt(e.point) : null;
    flMv.at = s && s.c ? [s.c[0], s.c[1]] : [e.lngLat.lng, e.lngLat.lat];
    map.getSource('flmv').setData({ type: 'Point', coordinates: flMv.at });
    const xy = toXY(gridCode(), flMv.at[0], flMv.at[1]);
    flMv.bar.querySelector('[data-mv-xy]').textContent = `X ${fmt(xy[0], 3)}  Y ${fmt(xy[1], 3)}`;
    flMv.bar.querySelector('[data-mv-save]').disabled = false;
  }
  function flMvUp() { if (!flMv || !flMv.drag) return; flMv.drag = false; map.dragPan.enable(); map.getCanvas().style.cursor = ''; }
  function flMvEnd() {
    if (!flMv) return;
    map.off('mousedown', 'flmv-pt', flMvDown); map.off('mousemove', flMvMove); map.off('mouseup', flMvUp);
    if (map.getLayer('flmv-pt')) map.removeLayer('flmv-pt');
    if (map.getSource('flmv')) map.removeSource('flmv');
    flMv.bar.remove(); map.dragPan.enable(); flMv = null;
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
      `<div style="max-height:300px;overflow:auto"><table class="spc-fl-t"><thead><tr>${SHOW_OID ? '<th>OID</th>' : ''}${fields.map(x => `<th>${esc(x.alias || x.name)}</th>`).join('')}</tr></thead>
        <tbody>${feats.map(f => `<tr>${SHOW_OID ? `<td>${esc(f.properties._fid ?? f.id)}</td>` : ''}${fields.map(x => `<td>${attrCell(f.properties[x.name])}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
       <p style="margin:8px 0 0">They leave <b>${esc(flName(l))}</b>.${l.local ? '' : ' They are kept in the records (not erased).'}</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go><i class="fas fa-trash-can"></i> Delete all</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-go]').onclick = async ev => {
      ev.currentTarget.disabled = true; let n = 0;
      try {
        for (const f of feats) {
          const fid = f.properties._fid ?? f.id;
          // A plot corner deleted earlier in this loop takes its copies with it: those are gone already.
          if (!l.features.features.some(x => (x.properties._fid ?? x.id) === fid)) { n++; continue; }
          const j = !l.local ? await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${fid}`, { method: 'DELETE' }) : null;
          l.features.features = l.features.features.filter(x => x !== f); n++;
          if (j && j.parts) flApplyParts(j.parts);   // a plot corner: its lines and plot changed too (2026-11-29)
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
  // Data Catalog and versioning: a KLAES Super Admin only; greyed out for everyone else and for every portal surveyor
  // (Kunle's recap, 2026-11-28; user, 2026-11-29: option 3). The desktop keeps them (the heavy work goes there).
  const GIS_ADMIN = root.dataset.gisAdmin === '1' && !FL_PORTAL;
  const GIS_ADMIN_ONLY = 'Super Admin only';
  const FL = [];                                   // layers from the server, each with .features (FeatureCollection)
  // OBJECTID / OID hidden on the maps for now (user, 2026-11-29); KLAES still keeps it (keys, selection). true shows it again.
  const SHOW_OID = false;
  // ...except as the first column of the attribute table (user, 2026-11-30: "show the ... objects ID ... only on the
  // attribute table, not the card"), so PlotID / FromPointID / ToPointID can be matched to the rows they name.
  const SHOW_OID_TABLE = true;
  // The OBJECTID shown is the shape's number within its layer, 1, 2, 3 ... (user, 2026-11-30: the shared row ids ran past
  // 1,034,000); a shape new in a version has none until it is posted. Shapes on this computer keep their own numbers.
  const flOid = f => { const p = (f && f.properties) || {}; return '_oid' in p ? (p._oid ?? '') : (p._fid ?? f.id); };
  // PlotID / FromPointID / ToPointID hold KLAES row ids; shown as the OBJECTIDs they name (_ko from KLAES).
  const flKeyShow = (p, n) => p && p._ko && p._ko[n] != null ? p._ko[n] : p ? p[n] : undefined;
  const FLP = [];                                  // plotting layers: each has three layers in FL (parent_id, plotting_role)
  const FL_ROLE = { points: 'Points', lines: 'Lines', polygon: 'Polygon' };
  const FL_ROLE_TOC = { points: 'Points (beacons)', lines: 'Lines (bearing, distance)', polygon: 'Polygon (plots)' };
  const FL_ROLE_CHT = { plan: 'Sheet', points: 'Points (corners)', lines: 'Lines (sides)', polygon: 'Plots' };   // e-Charting (2026-11-28; Sheet table 2026-11-29)
  const FL_ROLE_ORDER = ['plan', 'points', 'lines', 'polygon'];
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
  /* Configurable Entries › Plotting Layer Fields (user, 2026-11-27): KLAES sends the default fields with the layers; they
   | replace the built-in ones above. All of them (fixed + extra) are locked on a plotting layer. A plotting layer kept on
   | this computer is brought in line too: the locked fields' alias, length and default; an extra field added (empty). */
  function pltDefaults(defs) {
    if (!defs) return;
    Object.keys(FL_PLT_DEF).forEach(r => {
      const list = (defs[r] || []).map(f => ({ name: f.name, alias: f.alias, type: f.type, length: f.length, ...(f.key ? { key: true } : {}), ...(f.default !== null && f.default !== undefined && f.default !== '' ? { default: f.default } : {}) }));
      if (!list.length) return;
      FL_PLT_DEF[r] = list.filter((f, i) => (defs[r][i] || {}).fixed);
      FL_PLT_EXTRA[r] = list.filter((f, i) => !(defs[r][i] || {}).fixed);
      FL_PLT_FIELDS[r] = list.map(f => f.name);
    });
    let changed = false;
    FL.filter(l => l.local && l.plotting_role && FL_PLT_FIELDS[l.plotting_role]).forEach(l => {
      const want = [...FL_PLT_DEF[l.plotting_role], ...(FL_PLT_EXTRA[l.plotting_role] || [])];
      want.forEach(d => { const i = l.fields.findIndex(f => f.name === d.name);
        if (i < 0) { l.fields.push({ ...d, domain: null }); changed = true; }
        else if (l.fields[i].type === d.type) { const nf = { ...l.fields[i], alias: d.alias, length: d.length }; if (d.default !== undefined) nf.default = d.default; else delete nf.default;
          if (JSON.stringify(nf) !== JSON.stringify(l.fields[i])) { l.fields[i] = nf; changed = true; } } });
    });
    if (changed) flLocalKeep();
  }
  /* e-Charting layers (Kunle, 2026-11-28): a plotting layer's three parts with the plot's SheetID and his "Charting Layer
   | Fields.xlsx" fields; KLAES staff only. Plot Fabric keys (PlotID, LineID, PointID, Sequence, FromPointID, ToPointID,
   | SheetID) are filled by KLAES on save: shown, never typed (fields marked key). */
  const pltType = g => g === 'plotting' || g === 'charting';
  const FL_CHT_DEF = { plan: [], points: [], lines: [], polygon: [] }, FL_CHT_EXTRA = { plan: [], points: [], lines: [], polygon: [] };
  let FL_CHT_ON = false, FL_SHEETS = [];
  function chtDefaults(defs) {
    if (!defs || FL_PORTAL) return;
    FL_CHT_ON = true;
    Object.keys(FL_CHT_DEF).forEach(r => {
      const list = (defs[r] || []).map(f => ({ name: f.name, alias: f.alias, type: f.type, length: f.length, ...(f.key ? { key: true } : {}), ...(f.default !== null && f.default !== undefined && f.default !== '' ? { default: f.default } : {}) }));
      FL_CHT_DEF[r] = list.filter((f, i) => (defs[r][i] || {}).fixed);
      FL_CHT_EXTRA[r] = list.filter((f, i) => !(defs[r][i] || {}).fixed);
    });
  }
  // The names locked on a part of this kind (fixed + extra default fields).
  // Charting layer (Physical Planning) (2026-11-29): one polygon layer; its fields from Configurable Entries (kind planning).
  // Building layer (KADCA) (2026-11-29): the same, its outlines carry the PlotID of the plot they sit in.
  let FL_PLN = null, FL_BLD = null;
  const FL_PP = root.dataset.pp === '1';   // opened from the Physical Planning sidebar
  // Each department's layer type is made only on its own map (user, 2026-11-29): e-Charting from Cadastral (?url=cadastral),
  // Charting layer (Physical Planning) from Physical Planning (?url=pp), Building layer (KADCA) from KADCA (?url=kadca).
  // Survey keeps Point, Line, Polygon and Plotting. Layers already made show and work everywhere.
  const FL_AREA = root.dataset.flArea || (FL_PP ? 'pp' : '');
  // KAMMA (?url=kamma, 2026-11-29) makes the same Charting layer as Physical Planning (Kunle: "physical planning and KAMMA").
  const FL_MAKE = { charting: FL_AREA === 'cadastral', planning: FL_AREA === 'pp' || FL_AREA === 'kamma', building: FL_AREA === 'kadca' };
  const FL_AREA_KIND = { pp: 'planning', kamma: 'planning', kadca: 'building' }[FL_AREA] || null;   // the polygon layer this map draws into first
  const PLN_NAME = FL_AREA === 'kamma' ? 'Charting layer (KAMMA)' : 'Charting layer (Physical Planning)';
  const TPL_KINDS = ['planning', 'building'];
  const tplOf = l => l && TPL_KINDS.includes(l.layer_kind) ? l.layer_kind : null;
  const tplFields = defs => !defs || FL_PORTAL ? null : defs.map(f => ({ name: f.name, alias: f.alias, type: f.type, length: f.length, ...(f.key ? { key: true } : {}), ...(f.default !== null && f.default !== undefined && f.default !== '' ? { default: f.default } : {}) }));
  function plnDefaults(defs, bdefs) { FL_PLN = tplFields(defs); FL_BLD = tplFields(bdefs); }
  const tplDefs = kind => kind === 'building' ? FL_BLD : FL_PLN;
  const pltLocked = (kind, role) => TPL_KINDS.includes(kind) ? (tplDefs(kind) || []).map(f => f.name) : kind === 'charting' ? [...FL_CHT_DEF[role], ...FL_CHT_EXTRA[role]].map(f => f.name) : (FL_PLT_FIELDS[role] || []);
  const pltNew = (kind, role) => TPL_KINDS.includes(kind) ? [...(tplDefs(kind) || [])] : kind === 'charting' ? [...FL_CHT_DEF[role], ...FL_CHT_EXTRA[role]] : [...FL_PLT_DEF[role], ...(FL_PLT_EXTRA[role] || [])];
  const flParent = l => l && l.parent_id ? FLP.find(x => String(x.id) === String(l.parent_id)) : null;
  const flName = l => { const p = flParent(l); return p ? `${p.alias || p.name} · ${FL_ROLE[l.plotting_role]}` : (l.alias || l.name); };
  // The layer each feature tool draws into (Kunle, 2026-11-23, Recording 88: "once I select that polygon feature, it
  // should prompt me ... I have to put it in a layer"): a layer's id, 'plan' (Polygon only: this plan's plot, digitized
  // by hand) or '' = not chosen yet, asked when the tool is picked.
  const FL_TARGET = { point: '', line: '', polygon: '' };
  const FL_GEOM = { point: 'Point', line: 'LineString', polygon: 'Polygon' };
  const FL_TYPES = { integer: ['Integer', 10], decimal: ['Decimal', 18], text: ['Text (string)', 255], date: ['Date', 0], boolean: ['Yes / No', 0], image: ['Image (attachment)', 0] };
  const FL_KIND = { point: 'pt', line: 'line', polygon: 'poly', table: 'tbl' };   // table: New > Table (2026-11-27)
  const flIsTable = l => !!l && l.geometry_type === 'table';
  const flCsrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  async function flFetch(url, opts = {}) {
    // Versioning (2026-11-27): while a version is chosen, the versioned layers are read and edited in it (verRewrite).
    if (window.__spcVerRewrite) url = window.__spcVerRewrite(url, opts);
    const r = await fetch(url, Object.assign({ credentials: 'same-origin', headers: Object.assign({ Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() }, opts.json ? { 'Content-Type': 'application/json' } : {}) }, opts, opts.json ? { body: JSON.stringify(opts.json) } : {}));
    let j = null; try { j = await r.json(); } catch (e) { j = null; }
    if (!r.ok) { const errs = j && j.errors ? Object.values(j.errors).flat() : []; throw new Error(errs.join(' ') || (j && j.message) || 'Not saved (' + r.status + ').'); }
    return j;
  }
  (function flStyle() {
    if (!FL_URL || document.getElementById('spc-fl-style')) return;
    // .spc-fl-dlg is position:relative so a drop-down list (select2, dropdownParent the dialog) opens under its field when
    // the pop-up has been scrolled; it opened that much higher, over the rows above (user, 2026-11-29: Land Use).
    const s = document.createElement('style'); s.id = 'spc-fl-style';
    s.textContent = `.spc-fl-ovl{position:fixed;inset:0;z-index:4000;background:rgba(15,23,42,.45);display:flex;align-items:flex-start;justify-content:center;padding:40px 16px;overflow:auto}
.spc-fl-ovl[hidden],.spc-fl-ovl [hidden]{display:none!important}
.spc-fl-locked td{background:#f1f5f9}.spc-fl-locked input,.spc-fl-locked select,.spc-fl-locked button{background:#f1f5f9!important;color:#64748b!important;border-color:#e2e8f0!important;cursor:not-allowed!important;pointer-events:none}
.spc-fl-ovl.dock{inset:0 0 0 auto;width:var(--dockw,520px);max-width:100vw;background:none;padding:0;display:block;overflow:visible;pointer-events:none}
.spc-fl-ovl.dock .spc-fl-dlg{pointer-events:auto;width:100%!important;max-width:none!important;height:100vh;border-radius:0;display:flex;flex-direction:column;box-shadow:-8px 0 24px rgba(15,23,42,.18);position:relative}
.spc-fl-ovl.dock .spc-fl-b{flex:1;overflow:auto;align-content:start}.spc-fl-ovl.dock .spc-catw-main{grid-template-columns:1fr;min-height:0}
.spc-fl-ovl.dock .spc-catw-tree{max-height:32vh}.spc-fl-ovl.dock .spc-catw-bar [data-cw-conn] span{display:none}
.spc-fl-h [data-dock]{margin-left:auto;font-size:14px}.spc-fl-h [data-dock]+[data-x]{margin-left:4px}
.spc-fl-pg input:disabled,.spc-fl-pg input[readonly]{background:#f3f4f6!important;color:#6b7280;cursor:not-allowed}.spc-sd-pop{position:fixed;z-index:3900;width:min(460px,calc(100vw - 16px));display:flex;flex-direction:column;background:#fff;border:1px solid #d1d5db;border-radius:10px;box-shadow:0 14px 36px rgba(15,23,42,.22);font-size:14px;color:#111827}.spc-sd-pop .spc-pd-lbl{font-weight:600;font-size:13px}.spc-sd-pop .select2-container .select2-selection--single{height:38px;border:1.5px solid #d1d5db;border-radius:7px}.spc-sd-pop .select2-selection__rendered{line-height:35px!important;font-size:14px}.spc-sd-pop .select2-selection__arrow{height:36px!important}.spc-sd-pop .select2-results__options{max-height:260px}.spc-pd{display:grid;gap:8px}.spc-pd-bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.spc-pd-grid{max-height:300px;overflow:auto;border:1px solid #e5e7eb;border-radius:6px}.spc-pd-grid tr.on td{background:#dbeafe}.spc-pd-active{display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:8px 10px;background:#fdf2f8;border:1px solid #fbcfe8;border-radius:6px;font-size:13px}.spc-pp-row{display:grid;grid-template-columns:200px 1fr;gap:8px;align-items:center;font-size:13px;font-weight:500}.spc-pp-row:has(textarea){align-items:start}.spc-pp-row:has(textarea)>textarea{margin-top:0}.spc-pp-row textarea,.spc-pd input[type=search]{width:100%;border:1.5px solid #d1d5db;border-radius:7px;padding:7px 9px;font:inherit;font-size:14px;font-weight:400;background:#fff;box-sizing:border-box}.spc-pp-row textarea{min-height:110px;resize:vertical}.spc-pp-row .select2-container .select2-selection--single,.spc-pd-bar .select2-container .select2-selection--single{height:38px;border:1.5px solid #d1d5db;border-radius:7px}.spc-pp-row .select2-selection__rendered,.spc-pd-bar .select2-selection__rendered{line-height:35px!important;font-size:14px}.spc-pp-row .select2-selection__arrow,.spc-pd-bar .select2-selection__arrow{height:36px!important}.spc-pd input[type=search]:focus,.spc-pp-row textarea:focus{outline:2px solid #93c5fd;outline-offset:0;border-color:#3b82f6}.spc-pp-box{border:1px solid #d1d5db;border-radius:6px;padding:10px 12px;display:grid;gap:8px;margin:0 0 10px}.spc-pp-box legend{font-weight:600;font-size:13px;padding:0 4px}
.cw-grip{position:absolute;left:-4px;top:0;bottom:0;width:8px;cursor:ew-resize;z-index:2}.spc-fl-ovl:not(.dock) .cw-grip{display:none}
.cw-status{font-size:12.5px;color:#334155;display:flex;align-items:center;gap:6px;min-height:18px}.cw-status.err{color:#b91c1c}.cw-status.ok{color:#047857}.spc-fl-dlg{position:relative;background:#fff;border-radius:12px;width:100%;max-width:760px;box-shadow:0 20px 50px rgba(0,0,0,.25);font-size:14px;color:#111827}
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
.spc-fl-b .cw-pvtable{overflow:auto;border:1px solid #e5e7eb;border-radius:6px}.spc-fl-pop .acts{display:flex;gap:6px;margin-top:8px}.spc-fl-pop .acts button{padding:4px 10px;border-radius:6px;border:1px solid #d1d5db;background:#fff;font-weight:700;font-size:12px;cursor:pointer}`;
    document.head.appendChild(s);
  })();

  // A dialog shell (in the page, not the browser's boxes).
  function flDialog(title, bodyHtml, foot, small) {
    const o = document.createElement('div'); o.className = 'spc-fl-ovl'; o.setAttribute('data-column-picker', 'off'); o.setAttribute('role', 'dialog'); o.setAttribute('aria-modal', 'true');
    o.innerHTML = `<div class="spc-fl-dlg${small ? ' sm' : ''}"><div class="spc-fl-h">${title}<button type="button" data-x aria-label="Close">&times;</button></div><div class="spc-fl-b">${bodyHtml}<div class="spc-fl-err" data-err hidden></div></div><div class="spc-fl-f">${foot}</div></div>`;
    document.body.appendChild(o);
    const close = () => { o.remove(); document.removeEventListener('keydown', onKey, true); if (o._onClose) o._onClose(); };
    const onKey = ev => { if (ev.key === 'Escape' && menuEl.hidden) { ev.stopPropagation(); close(); } };   // an open menu closes first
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
  // Feature datasets made empty with New > Feature Dataset (2026-11-27) are listed too.
  const SRV_DS = [];
  const flSrvGdbs = () => [...new Set([...flSrvAll().map(x => x.geodatabase), ...SRV_DS.map(x => x.geodatabase)])].sort((a, b) => a.localeCompare(b, 'en', { numeric: true }));
  const flSrvDatasets = g => [...new Set([...flSrvAll().filter(x => x.geodatabase === g && x.feature_dataset).map(x => x.feature_dataset), ...SRV_DS.filter(x => x.geodatabase === g).map(x => x.name)])].sort();
  // A server geodatabase downloaded whole: every layer in it (a plotting layer's three), each in its feature dataset,
  // in the card's coordinate system, as one zipped File Geodatabase.
  async function flSrvGdbDownload(g) {
    const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
    const ls = FL.filter(l => !l.local && l.geodatabase === g && !pltType(l.geometry_type));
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
    // A plotting / e-Charting part (2026-11-29): its role, group and each shape's own id (KLAES_OID in the .gdb, which
    // the keys hold), so the .gdb gets the relationship classes.
    ...(x.plotting_role && flParent(x) ? { role: x.plotting_role, group: flParent(x).name } : {}),
    features: x.features.features.map(f => ({ geometry: mapCoords(f.geometry, xy), properties: Object.fromEntries(Object.entries(f.properties).filter(([k]) => !k.startsWith('_'))),
      ...(x.plotting_role ? { oid: f.properties._fid } : {}) })) });
  async function flLocalSave(l, quiet) {
    if (l.plotting_role) l = flParent(l) || l;   // a part of a plotting layer: the three are written together
    const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
    const one = x => flOneSpec(x, xy);
    const isPlt = pltType(l.geometry_type), parts = isPlt ? Object.keys(FL_ROLE).map(r => FL.find(x => String(x.parent_id) === String(l.id) && x.plotting_role === r)).filter(Boolean) : [l];
    const body = Object.assign({ format: l.local, epsg: code, gdb: l.local === 'gdb' ? (l.gdb || l.name) : null, feature_dataset: l.local === 'gdb' && l.fd ? l.fd : null }, isPlt
      ? { name: l.name, geometry_type: l.geometry_type, fields: [], layers: parts.map(one) } : one(l));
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
    if (!mapReady || flIsTable(l)) return;   // a table's rows have no shapes: it lists under Standalone Tables only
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
    const nm = (p.geometry_type === 'charting' && !/^e-Charting/i.test(p.alias || p.name) ? 'e-Charting · ' : '') + (p.alias || p.name);
    if (!g) { g = { id: 'plt-' + p.id, name: nm, on: true, open: true, keys: [], plt: p, empty: 'Its layers could not be loaded.' }; GROUPS.unshift(g); }
    g.name = nm; g.plt = p;
    return g;
  }
  function flEntry(l) {
    if (flIsTable(l)) return flTableEntry(l);
    const k = flKey(l), kind = FL_KIND[l.geometry_type], par = flParent(l);
    ent({ key: k, name: par ? (par.geometry_type === 'charting' ? FL_ROLE_CHT : FL_ROLE_TOC)[l.plotting_role] : l.alias || l.name, kind, sw: [l.color || '#7c3aed', kind], group: par ? 'plt-' + par.id : 'feat', fl: l,
      ids: [k + '-fill', k + '-line', k + '-point', ...repIds(l)], labels: [k + '-label'],
      meta: () => `${({ point: 'Point', line: 'Line', polygon: 'Polygon' })[l.geometry_type]} layer${l.representation ? ' · representation: ' + l.representation.name : ''} · ${l.by_area ? `${(l.feature_count || 0).toLocaleString('en-GB')} shapes (${l.features.features.length.toLocaleString('en-GB')} in view${l._areaNote ? ', ' + l._areaNote : ''})` : `${l.features.features.length} shape${l.features.features.length === 1 ? '' : 's'}`} · ${l.fields.length} field${l.fields.length === 1 ? '' : 's'}`
        + (l.local ? ` · ${l.local === 'gdb' ? 'in ' + (l.gdb || l.name) + '.gdb' : 'Shapefile'} on this computer${flLocText(l)}${l.unsaved ? ' · NOT SAVED to the file yet' : ''}` : '')
        + (l.geodatabase && !par ? ` · in ${l.geodatabase}${l.feature_dataset ? ' › ' + l.feature_dataset : ''} (KLAES server)` : '')
        + (l.portal && !FL_PORTAL ? ` · from KN-MLPP-SG: ${l.created_by_name || ''}` : ''),
      feats: () => l.features.features.map(f => ({ ...f, properties: Object.fromEntries(Object.entries(f.properties).filter(([p]) => !p.startsWith('_'))) })) });
    if (groupOf(k)) return;
    let g = par ? flPltGroup(par) : l.geodatabase && !l.local ? srvGdbGroup(l.geodatabase) : GROUPS.find(x => x.id === 'feat');
    if (!g) { g = { id: 'feat', name: 'Feature layers', on: true, open: true, keys: [], empty: 'None yet. Use Create Feature on the map tools.' }; GROUPS.unshift(g); }
    if (!g.keys.includes(k)) g.keys.push(k);
    // A plotting / e-Charting layer's parts in their order: Points, Lines, Polygon (Kunle, 2026-11-29).
    if (par) g.keys.sort((a, b) => FL_ROLE_ORDER.indexOf(ENTRY[a]?.fl?.plotting_role) - FL_ROLE_ORDER.indexOf(ENTRY[b]?.fl?.plotting_role));
  }
  // The Layers list group of a KLAES server geodatabase (user, 2026-11-28: "I did not see the version I created on the
  // map"): named with the version the map reads, renamed when the version changes (verUi).
  const srvGdbGroupName = g => `${g}.gdb (${GV_URL ? verCur().full_name : 'KLAES server'})`;
  function srvGdbGroup(g) {
    let grp = GROUPS.find(x => x.id === 'sgdb-' + g);
    if (!grp) {
      grp = { id: 'sgdb-' + g, name: srvGdbGroupName(g), on: true, open: true, keys: [], user: true };
      const i = GROUPS.findIndex(x => x.id === 'feat');
      GROUPS.splice(i < 0 ? 0 : i, 0, grp);
    }
    return grp;
  }
  function srvGdbGroupsRename() {
    GROUPS.filter(x => String(x.id).startsWith('sgdb-')).forEach(x => { x.name = srvGdbGroupName(String(x.id).slice(5)); });
  }
  // A table (New > Table, 2026-11-27), as ArcMap's standalone tables: listed in its own group, never drawn; its rows
  // are opened, added (Editor > Start Editing) and changed in the attribute table.
  function flTableEntry(l) {
    const k = flKey(l), n = () => l.features.features.length, par = flParent(l);
    ent({ key: k, name: par ? FL_ROLE_CHT[l.plotting_role] || l.alias || l.name : l.alias || l.name, kind: 'tbl', sw: [l.color || '#7c3aed', 'tbl'], group: par ? 'plt-' + par.id : 'tables', fl: l, ids: [], labels: [],
      meta: () => `Table · ${n()} row${n() === 1 ? '' : 's'} · ${l.fields.length} field${l.fields.length === 1 ? '' : 's'}`
        + (l.geodatabase ? ` · in ${l.geodatabase} (KLAES server)` : '') + (l.versioned ? ' · versioned' : '') + (l.portal && !FL_PORTAL ? ` · from KN-MLPP-SG: ${l.created_by_name || ''}` : ''),
      feats: () => l.features.features.map(f => ({ ...f, properties: Object.fromEntries(Object.entries(f.properties).filter(([p]) => !p.startsWith('_'))) })) });
    if (groupOf(k)) return;
    // An e-Charting layer's Plan table (2026-11-29): first in its group, before Points, Lines and Plots.
    if (par) { const pg = flPltGroup(par); if (!pg.keys.includes(k)) pg.keys.push(k); pg.keys.sort((a, b) => FL_ROLE_ORDER.indexOf(ENTRY[a]?.fl?.plotting_role) - FL_ROLE_ORDER.indexOf(ENTRY[b]?.fl?.plotting_role)); return; }
    let g = GROUPS.find(x => x.id === 'tables');
    if (!g) { g = { id: 'tables', name: 'Standalone Tables', on: true, open: true, keys: [], empty: 'No tables yet: Data Catalog › KLAES › New › Table…' }; const i = GROUPS.findIndex(x => x.id === 'feat'); GROUPS.splice(i < 0 ? 0 : i + 1, 0, g); }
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
    // A large layer's part comes back without shapes: read its area again (2026-11-29).
    (parts || []).forEach(np => { const l = FL.find(x => x.id === np.id); if (l && l.by_area) flAreaLoad(l); });
    if ((parts || []).some(np => np.by_area) && !FL_AREA_HOOKED) { FL_AREA_HOOKED = true; map.on('moveend', flAreaAll); }
  }
  /* Large layers read by area (2026-11-29: the general e-Charting layer starts with the 41,180 Kano GIS parcels): from
   | zoom AREA_ZOOM, the shapes in the view (and a margin) are asked for as the map moves; zoomed out, none are drawn and the
   | Layers panel says to zoom in. A shape drawn or changed shows at once; the next move reads the area again. */
  const AREA_ZOOM = 15;
  let areaTimer = 0, FL_AREA_HOOKED = false;
  function flAreaLoad(l) {
    if (!l || !l.by_area || l.local || !mapReady) return;
    const e = ENTRY[flKey(l)], far = map.getZoom() < AREA_ZOOM;
    if (!e || !effOn(e) || far) {
      l._areaNote = far ? 'zoom in to see them' : '';
      if (l.features.features.length) { l.features = { type: 'FeatureCollection', features: [] }; flRefreshLayer(l); } else renderToc();
      return;
    }
    const b = map.getBounds(), dx = (b.getEast() - b.getWest()) * 0.2, dy = (b.getNorth() - b.getSouth()) * 0.2;
    const bbox = [b.getWest() - dx, b.getSouth() - dy, b.getEast() + dx, b.getNorth() + dy].map(v => v.toFixed(7)).join(',');
    const seq = l._areaSeq = (l._areaSeq || 0) + 1;
    flFetch(`${FL_URL}/${l.id}/area?bbox=${bbox}`).then(j => {
      if (seq !== l._areaSeq) return;   // the map moved again meanwhile
      l.features = j.features; l.feature_count = j.feature_count; l._areaNote = j.truncated ? 'zoom in further to see them all' : '';
      flRefreshLayer(l);
    }).catch(err => { l._areaNote = 'could not be read: ' + err.message; renderToc(); });
  }
  function flAreaAll() { clearTimeout(areaTimer); areaTimer = setTimeout(() => FL.filter(l => l.by_area).forEach(flAreaLoad), 250); }
  function flRefreshLayer(l) {
    if (mapReady && map.getSource(flKey(l))) map.getSource(flKey(l)).setData(flData(l));
    if (tplOf(l)) renderDims();
    renderToc(); flTargetUi();
    if (ATTR && ATTR.e.fl === l && !attrEl.hidden) openAttr(ATTR.e);   // an open table shows the change
  }
  /* Which server layers this map lists (Kunle, 2026-11-29): Cadastral charts, so it shows e-Charting and never the
   | plotting layer; every other map is the other way round. On KLAES a person sees the general layers and the layers
   | they made, not everyone's (the portal has its own scope). */
  function flShown(l, all) {
    const top = (l.parent_id && all.find(x => String(x.id) === String(l.parent_id))) || l;
    if (top.geometry_type === 'charting' && FL_AREA !== 'cadastral') return false;
    if (top.geometry_type === 'plotting' && FL_AREA === 'cadastral') return false;
    if (top.gis_plots && FL_AREA === 'cadastral') return false;   // the Kano GIS plots stay off the charting map (user, 2026-11-30)
    return FL_PORTAL || !!(top.is_general || top.mine);
  }
  /* Cadastral charts into the e-Charting layer only (Kunle, 2026-11-29): the tools that make feature layers or other
   | features are shown greyed out; Select, Line, Polygon (they draw the plot), Buffer, Snap, Delete and Sizes stay. A Super Admin
   | keeps them (Kunle: "anybody with the admin will get the option ... if you are not an admin you can't create"). The
   | Plan Directory button on the Features toolbar opens its card, greyed until the e-Charting layer is in. */
  function flCadastralTools() {
    if (FL_AREA !== 'cadastral') return;
    const tb = $('tools');
    if (tb && !$('flSheetDir')) {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'mb'; b.id = 'spc-flSheetDir'; b.disabled = true;
      b.setAttribute('aria-label', 'Sheet Directory'); b.setAttribute('aria-haspopup', 'dialog'); b.setAttribute('aria-expanded', 'false'); b.title = 'Sheet Directory: loading the e-Charting layer…';
      b.innerHTML = '<i class="fas fa-book-open"></i><span class="tb-txt">Sheet Directory</span>';
      const at = $('flCreate'); if (at) at.before(b); else tb.insertBefore(b, tb.querySelector('[data-tool="select"]'));
    }
    if (GIS_ADMIN) return;
    // Buffer stays: GIS under Cadastral uses it (Kunle, recording 144).
    ['flCreate', 'flDomains'].map($).concat([...document.querySelectorAll('#spc-tools [data-tool="point"], #spc-tools [data-tool="road"]')])
      .forEach(b => { if (!b) return; b.disabled = true; b.title = (b.getAttribute('aria-label') || '') + ': not on e-Charting (Cadastral charts into the e-Charting layer)'; });
  }
  async function flInit() {
    if (!FL_URL) return;
    flToolbar();
    try {
      flCadastralTools();
      const j = await flFetch(FL_URL);
      j.layers = (j.layers || []).filter(l => flShown(l, j.layers));
      (j.layers || []).forEach(l => { if (pltType(l.geometry_type)) { FLP.push(l); flPltGroup(l); } });
      pltDefaults(j.plotting_fields); chtDefaults(j.charting_fields); plnDefaults(j.planning_fields, j.building_fields); FL_SHEETS = j.charting_sheets || [];
      (j.layers || []).forEach(l => { if (pltType(l.geometry_type)) return; FL.push(l); flAddMapLayer(l); flEntry(l); applyVis(ENTRY[flKey(l)]); });
      // Large layers come without shapes: read for the view as the map moves (2026-11-29).
      if (FL.some(l => l.by_area)) { FL_AREA_HOOKED = true; map.on('moveend', flAreaAll); flAreaAll(); }
      const local = flLocalLoad();
      local.forEach(l => { if (pltType(l.geometry_type)) { FLP.push(l); flPltGroup(l); } });
      local.forEach(l => { if (pltType(l.geometry_type)) return; FL.push(l); flAddMapLayer(l); flEntry(l); applyVis(ENTRY[flKey(l)]); });
      pltDefaults(j.plotting_fields);   // plotting layers kept on this computer, too
      // No empty "Feature layers" group (Kunle, recording 144): flEntry makes it with the first feature layer.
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
      // Buffer (Kunle, 2026-11-29), as ArcToolbox's.
      const bfn = document.createElement('button');
      bfn.type = 'button'; bfn.className = 'mb'; bfn.id = 'spc-flBuffer'; bfn.title = 'Buffer: polygons around features at a distance (Side, End, Method, Dissolve as in ArcGIS)';
      bfn.setAttribute('aria-label', 'Buffer'); bfn.innerHTML = '<i class="fas fa-bullseye"></i>';
      dbn.after(bfn);
      bfn.onclick = () => bufferTool(null);
    }
    if (!$('flTarget')) {
      const t = document.createElement('div'); t.className = 'spc-fl-target'; t.id = 'spc-flTarget'; t.hidden = true;
      t.innerHTML = '<i class="fas fa-layer-group"></i> Draw into <select id="spc-flTargetSel" aria-label="Layer to draw into"></select>';
      $('map').appendChild(t);
      $('flTargetSel').onchange = () => { const type = $('flTarget').dataset.type; if (!type) return;
        if ($('flTargetSel').value === '+new') { flTargetUi(); flEditor(null, { type }); return; }
        if ($('flTargetSel').value === '+cht') { flTargetUi(); flEditor(null, { type: 'charting' }); return; }
        if ($('flTargetSel').value === '+pln') { flTargetUi(); flEditor(null, { type: 'planning' }); return; }
        if ($('flTargetSel').value === '+bld') { flTargetUi(); flEditor(null, { type: 'building' }); return; }
        FL_TARGET[type] = $('flTargetSel').value; };
    }
  }
  function flTargetUi() {
    const box = $('flTarget'); if (!box) return;
    const type = tool === 'polygon' ? 'polygon' : tool === 'line' ? 'line' : tool === 'point' ? 'point' : null;
    if (!type) { box.hidden = true; return; }
    const ls = FL.filter(l => l.geometry_type === type && flParent(l)?.geometry_type !== 'charting'), plan = type === 'polygon' && !!root.closest('form');
    if (FL_AREA_KIND && type === 'polygon') ls.sort((a, b) => (b.layer_kind === FL_AREA_KIND ? 1 : 0) - (a.layer_kind === FL_AREA_KIND ? 1 : 0));
    const cs = type === 'point' || FL_PP ? [] : chtLayers();
    if (FL_AREA_KIND && type === 'polygon' && !FL_TARGET.polygon) { const p = ls.find(l => l.layer_kind === FL_AREA_KIND); if (p) FL_TARGET.polygon = String(p.id); }
    // e-Charting first and chosen (Kunle, recording 148: "let the e-charting layer be the first option"): the general one.
    if (cs.length && !FL_TARGET[type]) { const c = cs.find(x => x.is_general) || cs[0]; FL_TARGET[type] = 'c' + c.id; }
    if (FL_TARGET[type] && FL_TARGET[type] !== 'plan' && !ls.some(l => String(l.id) === String(FL_TARGET[type])) && !cs.some(c => 'c' + c.id === FL_TARGET[type])) FL_TARGET[type] = '';
    if (FL_TARGET[type] === 'plan' && !plan) FL_TARGET[type] = '';
    $('flTargetSel').innerHTML = (FL_TARGET[type] ? '' : '<option value="" selected disabled>Choose the layer…</option>')
      + (cs.length ? `<optgroup label="e-Charting (the plot; corners and lines made for you)">${cs.map(c => `<option value="c${c.id}" ${'c' + c.id === FL_TARGET[type] ? 'selected' : ''}>${esc(c.alias || c.name)}${c.is_general ? ' (general)' : ''}</option>`).join('')}</optgroup>` : '')
      + (plan ? `<option value="plan" ${FL_TARGET[type] === 'plan' ? 'selected' : ''}>This plan: the plot, digitized</option>` : '')
      + ls.map(l => `<option value="${l.id}" ${String(l.id) === String(FL_TARGET[type]) ? 'selected' : ''}>${esc(flName(l))}${l.layer_kind === 'planning' ? ' (Charting)' : l.layer_kind === 'building' ? ' (Building, KADCA)' : ''}</option>`).join('')
      + (FL_CHT_ON && FL_MAKE.charting && type !== 'point' ? '<option value="+cht">+ New e-Charting layer…</option>' : '')
      + (FL_PLN && FL_MAKE.planning && type === 'polygon' ? `<option value="+pln">+ New ${PLN_NAME}…</option>` : '')
      + (FL_BLD && FL_MAKE.building && type === 'polygon' ? '<option value="+bld">+ New Building layer (KADCA)…</option>' : '')
      + '<option value="+new">+ New layer…</option>';
    box.dataset.type = type; box.hidden = false;
  }
  // Which layer a new point / line / polygon goes into: asked when the tool is picked and nothing is chosen yet.
  function flAskTarget(type, after) {
    if (!FL_URL) return;
    const ls = FL.filter(l => l.geometry_type === type && flParent(l)?.geometry_type !== 'charting'), plan = type === 'polygon' && !!root.closest('form');
    const cs = type === 'point' ? [] : chtLayers();
    const cur = FL_TARGET[type];
    if (!after && (cur === 'plan' ? plan : ls.some(l => String(l.id) === String(cur)) || cs.some(c => 'c' + c.id === cur))) return;
    const T = { point: 'point', line: 'line', polygon: 'polygon' }[type];
    const opt = (v, t, sub, on) => `<label style="display:flex;gap:10px;align-items:flex-start;padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;cursor:pointer">
        <input type="radio" name="spc_fl_tgt" value="${esc(v)}" ${on ? 'checked' : ''} style="margin-top:3px"><span><b>${esc(t)}</b>${sub ? `<br><small style="color:#64748b">${esc(sub)}</small>` : ''}</span></label>`;
    const where = l => l.local ? (l.local === 'gdb' ? 'in ' + (l.gdb || l.name) + '.gdb on this computer' : 'Shapefile on this computer') : l.portal && !FL_PORTAL ? 'KN-MLPP-SG' : 'KLAES server';
    const d = flDialog(`<i class="fas fa-layer-group" style="color:#1d4ed8"></i> Which ${T} layer?`,
      `<p class="spc-fl-note" style="margin:0">A ${T} feature goes into a ${T} layer (feature class). Choose one, or make a new one: it is added to the Layers panel under Feature layers.</p>
       <div style="display:grid;gap:6px;max-height:320px;overflow:auto">
         ${cs.map((c, i) => opt('c' + c.id, (/^e-Charting/i.test(c.alias || c.name) ? '' : 'e-Charting · ') + (c.alias || c.name), type === 'polygon' ? 'Draw the plot: a point goes on each corner and the lines are made for you.' : 'Draw the sides of the plot: when they close, the plot, its corner points and lines are made.', 'c' + c.id === cur || (!cur && (c.is_general || (i === 0 && !cs.some(x => x.is_general)))))).join('')}
         ${plan ? opt('plan', 'This plan: the plot, digitized', 'The plot drawn by hand (when the beacons are not typed in); goes in with the plan.', cur === 'plan') : ''}
         ${ls.map((l, i) => opt(String(l.id), flName(l), `${where(l)} · ${l.features.features.length} shape(s)`, String(l.id) === String(cur) || (!cur && !plan && !cs.length && i === 0))).join('')}
         ${!ls.length && !plan && !cs.length ? `<p class="spc-fl-note" style="margin:0">There is no ${T} layer yet: create one.</p>` : ''}
       </div>`,
      `<span><button type="button" data-new><i class="fas fa-plus"></i> Create a new ${T} layer…</button></span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save ${ls.length || plan || cs.length ? '' : 'disabled'}><i class="fas fa-check"></i> Draw into it</button></span>`, true);
    let chosen = false;
    d._onClose = () => { if (!chosen && !FL_TARGET[type] && tool === type) setTool(type); };   // closed without a layer: the tool is put down
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-new]').onclick = () => { chosen = true; d.close(); flEditor(null, { type: FL_AREA_KIND && type === 'polygon' && (FL_AREA_KIND === 'building' ? FL_BLD : FL_PLN) ? FL_AREA_KIND : type }); };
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
    if (String(lid).startsWith('c')) {        // e-Charting: the plot (or a side of it) drawn into a charting layer
      const cp = chtLayers().find(x => 'c' + x.id === lid);
      if (cp && (t === 'polygon' || t === 'line')) { chtTake(cp, t, coords); return true; }
    }
    const l = lid && FL.find(x => String(x.id) === String(lid));
    if (!l) { flAskTarget(t, () => flTake(type, coords)); return true; }
    const geometry = t === 'point' ? { type: 'Point', coordinates: coords[0] } : t === 'line' ? { type: 'LineString', coordinates: coords } : { type: 'Polygon', coordinates: [[...coords, coords[0]]] };
    flAttrForm(l, null, geometry);
    return true;
  }
  /* ---------- e-Charting (Kunle, 2026-11-28, Recording 136 + recap) ----------
   | Charting comes before beacons: staff draw only the plot. With the Polygon tool the plot is drawn as a shape; with the
   | Line tool its sides are drawn as lines, and once they close the plot is made from them (polygonize). KLAES then puts
   | an ordinary point (no beacon number) on every corner, an angle of the outline (a bend of less than CHT_ANGLE degrees
   | is a straight side, not a corner), makes the lines between them, asks for the Sheet (UTM / Intelligent Sheet) and
   | the plot's details, and saves all three with the Plot Fabric keys (PlottingLayers::save). */
  const CHT_ANGLE = 2, CHT_SNAP_M = 0.05;
  const CHT_PENDING = {};                           // charting layer id -> lines drawn so far (DRAWN ids), not yet closed
  // The e-Charting layers to draw into (Kunle, 2026-11-29): the general one, or one the person made.
  const chtLayers = () => FLP.filter(p => p.geometry_type === 'charting' && !p.local && (p.is_general || p.can_manage)).sort((a, b) => (b.is_general ? 1 : 0) - (a.is_general ? 1 : 0));
  // The corners of a ring (lon/lat, not closed): repeated points dropped, then every vertex whose outline turns by less
  // than CHT_ANGLE degrees, until none is left (a long side drawn with several clicks becomes one side).
  function chtCorners(ring) {
    const code = gridCode();
    let pts = ring.map(c => ({ c, xy: toXY(code, c[0], c[1]) }));
    pts = pts.filter((p, i) => { const q = pts[(i + pts.length - 1) % pts.length]; return i === 0 || Math.hypot(p.xy[0] - q.xy[0], p.xy[1] - q.xy[1]) > 0.01; });
    if (pts.length > 1 && Math.hypot(pts[0].xy[0] - pts[pts.length - 1].xy[0], pts[0].xy[1] - pts[pts.length - 1].xy[1]) <= 0.01) pts.pop();
    const turn = i => { const a = pts[(i + pts.length - 1) % pts.length].xy, b = pts[i].xy, c = pts[(i + 1) % pts.length].xy;
      const h1 = Math.atan2(b[1] - a[1], b[0] - a[0]), h2 = Math.atan2(c[1] - b[1], c[0] - b[0]);
      let t = Math.abs(h2 - h1) * 180 / Math.PI; if (t > 180) t = 360 - t; return t; };
    for (let changed = true; changed && pts.length > 3;) {
      changed = false;
      let min = Infinity, at = -1; pts.forEach((p, i) => { const t = turn(i); if (t < min) { min = t; at = i; } });
      if (min < CHT_ANGLE) { pts.splice(at, 1); changed = true; }
    }
    return pts.map(p => p.c);
  }
  // Lines joined end to end into one closed ring (lon/lat, not closed), or null while they do not close. Ends meet when
  // they are within CHT_SNAP_M metres, or within the map's snap distance on screen (a click on the same corner).
  function chtPolygonize(lines) {
    if (!lines.length) return null;
    const code = gridCode();
    const near = (a, b) => { const pa = toXY(code, a[0], a[1]), pb = toXY(code, b[0], b[1]);
      if (Math.hypot(pa[0] - pb[0], pa[1] - pb[1]) <= CHT_SNAP_M) return true;
      if (!map) return false; const sa = map.project(a), sb = map.project(b); return Math.hypot(sa.x - sb.x, sa.y - sb.y) <= SNAP_PX; };
    const left = lines.map(l => l.slice());
    let chain = left.shift();
    while (left.length) {
      const end = chain[chain.length - 1];
      const i = left.findIndex(l => near(l[0], end) || near(l[l.length - 1], end));
      if (i < 0) return null;                      // a line that does not join on
      const l = left.splice(i, 1)[0], seg = near(l[0], end) ? l : l.slice().reverse();
      chain = chain.concat(seg.slice(1));
    }
    if (chain.length < 4 || !near(chain[0], chain[chain.length - 1])) return null;
    chain.pop();
    return chain;
  }
  // A shape finished with the Polygon / Line tool while drawing into an e-Charting layer.
  function chtTake(p, type, coords) {
    if (type === 'polygon') { chtSave(p, coords.map(c => [...c])); return; }
    // A line: kept on the map with the others drawn for this plot until they close.
    const id = nextId++;
    DRAWN.push({ id, type: 'line', name: `e-Charting side ${(CHT_PENDING[p.id] || []).length + 1}`, coords: coords.map(c => [...c]), cht: p.id });
    (CHT_PENDING[p.id] = CHT_PENDING[p.id] || []).push(id); renderDrawn();
    const lines = CHT_PENDING[p.id].map(i => DRAWN.find(f => f.id === i)).filter(Boolean).map(f => f.coords);
    const ring = chtPolygonize(lines);
    if (!ring) { topMsg(`${p.alias || p.name}: ${lines.length} side(s) drawn. Draw the next side from the end of the last one; the plot is made when the sides close.`); return; }
    chtSave(p, ring, () => chtClearPending(p.id));
  }
  function chtClearPending(pid) {
    const ids = CHT_PENDING[pid] || [];
    for (let i = DRAWN.length - 1; i >= 0; i--) if (ids.includes(DRAWN[i].id)) DRAWN.splice(i, 1);
    delete CHT_PENDING[pid]; renderDrawn();
  }
  // The plotting payload made from the plot's outline: a point on each corner, a line along each side, the plot.
  function chtPayload(ring) {
    const code = gridCode(), f2 = n => +n.toFixed(2), f3 = n => +n.toFixed(3);
    const corners = chtCorners(ring);
    if (corners.length < 3) return { error: 'The plot needs at least three corners.' };
    const pts = corners.map(c => { const [x, y] = toXY(code, c[0], c[1]); return { lon: c[0], lat: c[1], x, y }; });
    const area = Math.abs(pts.reduce((t, o, i) => { const n = pts[(i + 1) % pts.length]; return t + o.x * n.y - n.x * o.y; }, 0) / 2);
    return {
      points: pts.map(o => ({ lon: o.lon, lat: o.lat, beacon_no: null, x: f3(o.x), y: f3(o.y), z: null, auto: true })),
      lines: pts.map((a, i) => { const b = pts[(i + 1) % pts.length];
        return { from: null, to: null, coords: [[a.lon, a.lat], [b.lon, b.lat]], auto: true,
          bearing: wcb((Math.atan2(b.x - a.x, b.y - a.y) * 180 / Math.PI + 360) % 360), distance: f2(Math.hypot(b.x - a.x, b.y - a.y)),
          from_x: f3(a.x), from_y: f3(a.y), from_z: null, to_x: f3(b.x), to_y: f3(b.y), to_z: null }; }),
      polygon: { ring: [...pts.map(o => [o.lon, o.lat]), [pts[0].lon, pts[0].lat]], plot_no: null, area_sqm: f2(area), area_ha: +(area / 10000).toFixed(4) },
    };
  }
  // The plot's details (the attribute form after the shape, Kunle), then Save. The plot goes on the active UTM sheet
  // (Kunle, recording 148: the sheet in place of the plan), shown first and changeable. The fields run straight down, one
  // per line, as ArcGIS's Parcel Details (Property | Value), all of them showing; TP numbers are a searchable drop-down.
  function chtSave(p, ring, done) {
    const pl = chtPayload(ring);
    if (pl.error) { topMsg(pl.error); return; }
    const P = chtPlanPart(p), plan = P ? chtActivePlan(p) : null;
    // No plan in the layer yet: the Plan Directory first, to create one.
    if (P && !P.features.features.length) { topMsg('Create the sheet first: Sheet Directory → Create Sheet…, then Set as Active Sheet.'); planDirectory(p, () => chtSave(p, ring, done)); return; }
    const sheet = planSheet(plan);
    const G = FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === 'polygon');
    const own = ['plot_no', 'area_sqm', 'area_ha'];
    const extra = (G ? G.fields : []).filter(f => !f.key && !own.includes(f.name) && f.type !== 'image');
    const TP_FIELDS = ['TPPlanNo', 'approvedPlanNo'];
    // Lookup tables as drop-downs (user, 2026-11-29: "LGA, district, land use ... metric sheet number ... lookup tables from
    // the database"), each with one Other (specify). Only on this form: the imported Kano GIS plots keep their own spellings.
    // Surveyed / Drawn / Checked / Passed By: the surveyors' names (user, 2026-11-29).
    // Then (user, 2026-11-29): Company (survey companies), the MLS / KANGIS / New KANGIS file numbers (from the indexed
    // files, searched as you type), TP numbers and Scale; every one with Other (specify).
    const CHT_LISTS = { districtName: 'district', lgaName: 'lga', landUse: 'land_use_type', streetName: 'street', metricSheetNo: 'metric_sheet',
      SurveyedBy: 'surveyor', DrawnBy: 'surveyor', CheckedBy: 'surveyor', PassedBy: 'surveyor', Company: 'survey_company',
      mlsfNo: 'mls_file_no', kangisFileNo: 'kangis_file_no', NewKANGISFileno: 'new_kangis_file_no', TPPlanNo: 'tp', approvedPlanNo: 'tp', Scale: 'fixed:scale' };
    const CHT_REMOTE = ['mls_file_no', 'kangis_file_no', 'new_kangis_file_no'];
    const sheetIndex = sh => ((sh && String(sh.label).match(/\(([^)]+)\)/)) || [])[1] || '';
    // Editor Tracking fields (Created by / on, Last edited by / on): the signed-in user and now, greyed out; KLAES fills them on save.
    const now = new Date(), z = n => String(n).padStart(2, '0'), nowTxt = `${now.getFullYear()}-${z(now.getMonth() + 1)}-${z(now.getDate())} ${z(now.getHours())}:${z(now.getMinutes())}`;
    const TRACK = { created_user: root.dataset.me || '', created_date: nowTxt, last_edited_user: root.dataset.me || '', last_edited_date: nowTxt };
    const input = f => {
      const id = 'cht-f-' + f.name;
      // Beacon Control Name (user, 2026-11-29): from the Beacon Register / Control Point Register; X and Y follow it.
      if (f.name === 'beaconControlName') return `<tr><th><label for="${id}">${esc(f.alias || f.name)}</label></th><td><select id="${id}" data-cf="${esc(f.name)}" data-beacon-ctl data-other="1"><option value="">Choose…</option></select>
            <input type="text" data-other-for="${esc(f.name)}" maxlength="${f.length || 255}" placeholder="Specify ${esc(f.alias || f.name)}" aria-label="Specify ${esc(f.alias || f.name)}" hidden style="margin-top:6px"></td></tr>`;
      if (f.name in TRACK) return `<tr><th><label for="${id}">${esc(f.alias || f.name)}</label></th><td><input type="text" id="${id}" value="${esc(TRACK[f.name])}" disabled title="Filled in by KLAES: the signed-in user and the time of saving"></td></tr>`;
      let v = f.default ?? '';
      if (f.name === 'metricSheetNo' && sheet) v = sheet.label;            // backfilled from the sheet chosen above
      if (f.name === 'metricSheetIndex' && sheet) v = sheetIndex(sheet);
      const vals = f.domain && Array.isArray(f.domain.values) && f.domain.values.length ? f.domain.values : null;
      const lk = CHT_LISTS[f.name] || (TP_FIELDS.includes(f.name) ? 'tp' : null);
      const ctl = lk && !vals ? `<select id="${id}" data-cf="${esc(f.name)}" data-fl-dom="${lk.startsWith('fixed:') ? lk : 'list:' + lk}" data-remote="${CHT_REMOTE.includes(lk) ? '1' : '0'}" data-other="1"><option value="">Choose…</option>${v !== '' ? `<option value="${esc(String(v))}" selected>${esc(String(v))}</option>` : ''}</select>
            <input type="text" data-other-for="${esc(f.name)}" maxlength="${f.length || 255}" placeholder="Specify ${esc(f.alias || f.name)}" aria-label="Specify ${esc(f.alias || f.name)}" hidden style="margin-top:6px">`
        : vals ? `<select id="${id}" data-cf="${esc(f.name)}"><option value=""></option>${vals.map((x, i) => `<option value="${esc(x)}" ${String(x) === String(v) ? 'selected' : ''}>${esc((f.domain.descriptions || [])[i] || x)}</option>`).join('')}</select>`
        : f.type === 'boolean' ? `<input type="checkbox" id="${id}" data-cf="${esc(f.name)}" ${v === true || v === 1 || v === '1' ? 'checked' : ''}>`
        : `<input id="${id}" data-cf="${esc(f.name)}" type="${f.type === 'date' ? 'date' : f.type === 'integer' || f.type === 'decimal' ? 'number' : 'text'}" ${f.type === 'integer' ? 'step="1"' : f.type === 'decimal' ? 'step="any"' : `maxlength="${f.length || 255}"`} value="${esc(String(v))}">`;
      return `<tr><th><label for="${id}">${esc(f.alias || f.name)}</label></th><td>${ctl}</td></tr>`;
    };
    const body = `<p class="spc-fl-note" style="margin:0">The plot goes into <b>${esc(p.alias || p.name)}</b> with <b>${pl.points.length} corner point(s)</b> and <b>${pl.lines.length} line(s)</b>, ${fmt(pl.polygon.area_sqm, 2)} m² (${fmt(pl.polygon.area_ha, 4)} ha). The links (SheetID, PlotID, Sequence, From / To Point ID) are filled in by KLAES.</p>
      <div class="spc-pd-active"><i class="fas fa-book-open"></i> <label for="cht-plan">Sheet</label> <span style="flex:1;min-width:240px"><select id="cht-plan" data-plan-sel aria-label="Sheet">${planOptions(p, plan && plan.properties._fid)}</select></span>
        <span class="spc-fl-note" data-plan-sheet style="flex-basis:100%">${sheet ? 'UTM sheet: <b>' + esc(sheet.label) + '</b>' : plan ? 'This sheet has no UTM sheet ID: set it in the Sheet Directory › Properties….' : ''}</span></div>
      <div class="spc-fl-at"><table class="spc-fl-pg"><tbody>
        <tr><th><label for="cht-plotno">Plot No.</label></th><td><input type="text" id="cht-plotno" data-plotno maxlength="100" placeholder="e.g. 12"></td></tr>
        ${extra.map(input).join('')}</tbody></table></div>`;
    const d = flDialog(`<i class="fas fa-map" style="color:${esc(p.color)}"></i> ${/^e-Charting/i.test(p.alias || p.name) ? '' : 'e-Charting · '}${esc(p.alias || p.name)}`, body,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-floppy-disk"></i> Save the plot</button>', true);
    const sel = d.querySelector('[data-plan-sel]');
    if (sel) try { jq(sel).select2({ width: '100%', placeholder: 'Choose the sheet', allowClear: true, dropdownParent: jq(d.querySelector('.spc-fl-dlg')) }); } catch (_) { /* plain list */ }
    flDomSelects(d);
    // Beacon Control Name: searched in the Beacon Register and the Control Point Register; a beacon chosen fills in its X
    // and Y (locked); Other (specify) leaves them to be typed.
    const bc = d.querySelector('[data-beacon-ctl]');
    if (bc) {
      const bx = d.querySelector('[data-cf=beaconControlX]'), by = d.querySelector('[data-cf=beaconControlY]');
      const setXY = b => [[bx, b && b.x], [by, b && b.y]].forEach(([el, v]) => { if (!el) return; el.value = v == null ? '' : v; el.readOnly = !!b; el.title = b ? `From the ${b.kind}` : ''; });
      try {
        jq(bc).select2({ width: '100%', placeholder: 'Type the beacon, e.g. K2400', allowClear: true, minimumInputLength: 0, dropdownParent: jq(d.querySelector('.spc-fl-dlg')),
          templateSelection: o => (o.b ? o.b.name : o.text),   // the beacon's name once chosen (its X / Y are in their own rows)
          ajax: { url: FL_URL + '/control-beacons', dataType: 'json', delay: 250, data: q => ({ q: q.term || '' }),
            processResults: r => ({ results: (r.results || []).map(b => ({ id: b.name, text: `${b.name} · X ${b.x} · Y ${b.y} (${b.kind})`, b }))
              .concat([{ id: FL_OTHER, text: 'Other (specify)' }]) }) } })
          .on('select2:open', () => setTimeout(() => { const f = document.querySelector('.select2-container--open .select2-search__field'); if (f) f.focus(); }, 0))
          .on('select2:select', e => setXY(e.params.data.b || null))
          .on('change', () => {
            const box = d.querySelector('[data-other-for=beaconControlName]');
            if (box) { box.hidden = bc.value !== FL_OTHER; box.required = !box.hidden; if (box.hidden) box.value = ''; else box.focus(); }
            if (!bc.value || bc.value === FL_OTHER) setXY(null);
          });
      } catch (_) { /* plain list */ }
    }
    // A land (MLS) file chosen (user, 2026-11-29): its KANGIS and New KANGIS file numbers fill in from KLAES, and the Land
    // Use from the file number's prefix (RES- residential; CON-COM- commercial: the use after CON- / ST- / CMD-; the RC of
    // RES-RC- is a version, not a use). What is filled is greyed out; another land file, or none, clears what was filled
    // and opens the field again. A block land file with several KANGIS files leaves KANGIS open and names them.
    const mls = d.querySelector('[data-cf=mlsfNo]');
    if (mls) {
      const mlsBox = d.querySelector('[data-other-for=mlsfNo]');
      const fill = (cf, v, note) => {
        const el = d.querySelector(`[data-cf=${cf}]`); if (!el) return;
        const box = d.querySelector(`[data-other-for=${cf}]`);
        if (v) { if (![...el.options].some(o => o.value === v)) el.add(new Option(v, v)); el.value = v; el.dataset.filled = '1'; }
        else if (el.dataset.filled) { el.value = ''; delete el.dataset.filled; }
        el.disabled = !!v; el.title = v ? 'Filled from the land file' : '';
        jq(el).trigger('change');
        if (box && v) { box.hidden = true; box.required = false; box.value = ''; }
        let n = el.closest('td').querySelector('[data-link-note]');
        if (note && !n) { n = document.createElement('div'); n.className = 'spc-fl-note'; n.dataset.linkNote = ''; n.style.marginTop = '4px'; el.closest('td').appendChild(n); }
        if (n) { n.textContent = note || ''; n.hidden = !note; }
      };
      const LAND_USE_OF = { RES: 'RESIDENTIAL', COM: 'COMMERCIAL', IND: 'INDUSTRIAL', AG: 'AGRICULTURAL' };
      const useOf = no => { const p = String(no || '').toUpperCase().split('-').map(s => s.trim()); return LAND_USE_OF[['CON', 'ST', 'CMD'].includes(p[0]) ? p[1] : p[0]] || null; };
      let seq = 0;
      const follow = async () => {
        const no = (mls.value === FL_OTHER ? (mlsBox ? mlsBox.value : '') : mls.value).trim(), my = ++seq;
        fill('landUse', useOf(no));
        let j = { kangis: [], new_kangis: [] };
        if (no) try { j = await flFetch(`${FL_URL}/file-links?file=${encodeURIComponent(no)}`); } catch (_) { /* left to be chosen */ }
        if (my !== seq) return;   // another land file was chosen meanwhile
        const many = (j.kangis || []).length > 1, manyNew = (j.new_kangis || []).length > 1;
        fill('kangisFileNo', many ? null : (j.kangis || [])[0] || null, many ? `This land file has ${j.kangis.length} KANGIS files: ${j.kangis.join(', ')}. Choose the one for this plot.` : '');
        fill('NewKANGISFileno', manyNew ? null : (j.new_kangis || [])[0] || null, manyNew ? `This land file has ${j.new_kangis.length} New KANGIS files: ${j.new_kangis.join(', ')}. Choose the one for this plot.` : '');
      };
      jq(mls).on('change', follow);
      if (mlsBox) mlsBox.addEventListener('change', follow);
      if (mls.value) follow();
    }
    // Another plan above: its sheet shows, and Metric Sheet No. and Metric Sheet Index follow it.
    if (sel) jq(sel).on('change', () => {
      const pf = planById(p, sel.value), sh = planSheet(pf);
      d.querySelector('[data-plan-sheet]').innerHTML = sh ? 'UTM sheet: <b>' + esc(sh.label) + '</b>' : pf ? 'This sheet has no UTM sheet ID: set it in the Sheet Directory › Properties….' : '';
      if (!sh) return;
      const ms = d.querySelector('[data-cf=metricSheetNo]');
      if (ms) { if (![...ms.options].some(o => o.value === sh.label)) ms.add(new Option(sh.label, sh.label)); ms.value = sh.label; jq(ms).trigger('change'); }
      const mi = d.querySelector('[data-cf=metricSheetIndex]'); if (mi && mi.tagName === 'INPUT') mi.value = sheetIndex(sh);
    });
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; btn.disabled = true; d.err('');
      pl.polygon.plot_no = d.querySelector('[data-plotno]').value.trim() || null;
      const chosenPlan = sel ? planById(p, sel.value) : null, sh = planSheet(chosenPlan);
      if (!chosenPlan) { d.err('Choose the sheet the plot goes on.'); btn.disabled = false; return; }
      if (!sh) { d.err(`${planName(chosenPlan)} has no UTM sheet ID: set it in the Sheet Directory › Properties….`); btn.disabled = false; return; }
      // Other (specify): the value typed is the one kept; it may not be left blank.
      const blankOther = [...d.querySelectorAll('select[data-other]')].find(x => x.value === FL_OTHER && !d.querySelector(`[data-other-for="${x.dataset.cf}"]`).value.trim());
      if (blankOther) { d.err(`${blankOther.closest('tr').querySelector('th').textContent.trim()}: specify the value (Other).`); d.querySelector(`[data-other-for="${blankOther.dataset.cf}"]`).focus(); btn.disabled = false; return; }
      pl.polygon.sheet_id = sh.id; chtSetActive(p, chosenPlan);   // the plan's sheet; no PlanID on the plot (recording 148)
      const valOf = i => i.tagName === 'SELECT' && i.value === FL_OTHER ? d.querySelector(`[data-other-for="${i.dataset.cf}"]`).value : i.value;
      pl.polygon.attributes = Object.fromEntries([...d.querySelectorAll('[data-cf]')].map(i => [i.dataset.cf, i.type === 'checkbox' ? i.checked : String(valOf(i) || '').trim() === '' ? null : String(valOf(i)).trim()]));
      try {
        const j = await flFetch(`${FL_URL}/${p.id}/plot`, { method: 'POST', json: Object.assign({ plotting: pl }, GV_URL && VER.id !== 1 && !VER.hist ? { version: VER.id } : {}) });
        flApplyParts(j.parts); d.close(); if (done) done();
        const r = j.result;
        topMsg(`${p.alias || p.name}: ${r.polygon === 'kept' ? 'the plot was already there' : 'the plot'}, ${r.points} corner point(s) and ${r.lines} line(s) saved${r.points_kept || r.lines_kept ? ` (${r.points_kept + r.lines_kept} already there)` : ''} on ${planName(chosenPlan)} (sheet ${sheetLabel(pl.polygon.sheet_id)}).`);
      } catch (e) { d.err(e.message); btn.disabled = false; }
    };
  }

  /* --- The Plan (Kunle, recordings 142-145 and his Plan Directory screenshots, 2026-11-29): e-Charting starts from a
   | plan, a row of the layer's flat Plan table. The Plan Directory (toolbar) lists the plans (List: all, or those of one
   | UTM sheet; Search), Create Plan… opens the Plan properties (General, Record Format, Corrections, Attributes), and Set
   | as Active Plan makes it the plan the plots drawn go on. Since recording 148 a plot carries no PlanID: it takes the
   | active plan's sheet as its SheetID (user, 2026-11-29: "SheetID from the plan"). The active plan is kept in this browser. --- */
  const PLAN_KEY = 'spc-active-plan';
  const chtPlanPart = p => p ? FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === 'plan') : null;
  const planName = f => f ? (f.properties.Name || 'Sheet ' + f.properties._fid) : '';
  const sheetLabel = id => (FL_SHEETS.find(x => String(x.id) === String(id)) || {}).label || '';
  const planSheet = f => (f ? FL_SHEETS.find(x => String(x.id) === String(f.properties.SheetID)) : null) || null;
  // The plans as a drop-down (Kunle, recording 144: "they will have to select the plan from a drop-down list").
  const planOptions = (p, cur) => { const P = chtPlanPart(p), fs = P ? P.features.features.slice().sort((a, b) => planName(a).localeCompare(planName(b))) : [];
    return `<option value="">${fs.length ? '(choose the sheet)' : '(no sheet yet: Sheet Directory → Create Sheet…)'}</option>`
      + fs.map(f => `<option value="${f.properties._fid}" ${String(f.properties._fid) === String(cur ?? '') ? 'selected' : ''}>${esc(planName(f))}${sheetLabel(f.properties.SheetID) && sheetLabel(f.properties.SheetID) !== planName(f) ? ' · ' + esc(sheetLabel(f.properties.SheetID)) : ''}</option>`).join(''); };
  const planById = (p, id) => (chtPlanPart(p)?.features.features || []).find(f => String(f.properties._fid) === String(id)) || null;
  function chtActivePlan(p) {
    const P = chtPlanPart(p); if (!P) return null;
    let id = null;
    try { id = (JSON.parse(localStorage.getItem(PLAN_KEY) || '{}') || {})[p.id]; } catch (_) { /* private window */ }
    return P.features.features.find(f => String(f.properties._fid) === String(id)) || null;
  }
  function chtSetActive(p, f) {
    try { const m = JSON.parse(localStorage.getItem(PLAN_KEY) || '{}') || {}; if (f) m[p.id] = f.properties._fid; else delete m[p.id]; localStorage.setItem(PLAN_KEY, JSON.stringify(m)); } catch (_) { /* private window */ }
    renderToc(); if (FL_AREA === 'cadastral' && $('flPlot')) flChartUi();
  }
  function planDirectory(p, after) {
    const P = chtPlanPart(p);
    if (!P) { topMsg(`${p.alias || p.name} has no Sheet table.`); return; }
    const act = chtActivePlan(p);
    const body = `<div class="spc-pd">
        <div class="spc-pd-bar"><label>List: <select data-pd-list aria-label="List"><option value="">All</option>${FL_SHEETS.map(x => `<option value="${x.id}">${esc(x.label)}</option>`).join('')}</select></label>
          <button type="button" class="spc-lp-btn" data-pd-new><i class="fas fa-plus"></i> Create Sheet…</button></div>
        <input type="search" data-pd-q placeholder="Search Results List" aria-label="Search Results List">
        <div class="spc-pd-grid"><table class="spc-fl-t"><thead><tr><th>Sheet Name</th><th>Description</th><th>Survey Date</th><th>Legal Date</th><th>Surveyor</th></tr></thead><tbody data-pd-rows></tbody></table></div>
        <div class="spc-pd-bar"><button type="button" class="spc-lp-btn" data-pd-plots disabled><i class="fas fa-object-group"></i> Select its plots</button><span class="spc-fl-note" data-pd-plotsmsg></span></div>
        <div class="spc-fl-note" data-pd-act>${act ? 'Active sheet: <b>' + esc(planName(act)) + '</b>' : 'No active sheet yet: choose one (or Create Sheet…), then Set as Active Sheet.'}</div></div>`;
    const d = flDialog('<i class="fas fa-book-open" style="color:#be185d"></i> Sheet Directory', body,
      '<button type="button" data-cancel>Close</button><button type="button" data-pd-props disabled><i class="fas fa-sliders"></i> Properties…</button><button type="button" class="ok" data-pd-set disabled><i class="fas fa-check"></i> Set as Active Sheet</button>');
    d.querySelector('.spc-fl-dlg').classList.add('wide');
    const q = d.querySelector('[data-pd-q]'), list = d.querySelector('[data-pd-list]'), rows = d.querySelector('[data-pd-rows]');
    let pick = act ? String(act.properties._fid) : null;
    const fmtD = v => v ? String(v).slice(0, 10) : '';
    const chosen = () => P.features.features.find(f => String(f.properties._fid) === pick) || null;
    const sync = () => { const c = chosen(); d.querySelector('[data-pd-set]').disabled = !c; d.querySelector('[data-pd-props]').disabled = !c; d.querySelector('[data-pd-plots]').disabled = !c; };
    // Select its plots (Kunle, recording 144: "I can even query all ... under this plan"): every plot on the plan's sheet (SheetID),
    // read from KLAES (the Plots are read by area), selected in the Plots table and zoomed to.
    d.querySelector('[data-pd-plots]').onclick = async ev => {
      const c = chosen(), btn = ev.currentTarget, msg = d.querySelector('[data-pd-plotsmsg]'); if (!c) return;
      btn.disabled = true; msg.textContent = 'Finding its plots…';
      try {
        if (!c.properties.SheetID) { msg.textContent = `${planName(c)} has no UTM sheet ID: set it in Properties….`; btn.disabled = false; return; }
        const j = await flFetch(`${FL_URL}/${p.id}/sheet-plots?sheet=${encodeURIComponent(c.properties.SheetID)}`);
        const G = FL.find(x => String(x.id) === String(j.layer)), got = j.features.features;
        if (!got.length) { msg.textContent = `${planName(c)}: no plots on it yet.`; btn.disabled = false; return; }
        if (G) { const have = new Set(G.features.features.map(f => String(f.properties._fid))); got.forEach(f => { if (!have.has(String(f.properties._fid))) G.features.features.push(f); }); flRefreshLayer(G); }
        d.close();
        const e = G && ENTRY[flKey(G)];
        if (e) { e.on = true; applyVis(e, true); openAttr(e, new Set(got.map(f => String(f.properties._fid)))); }
        zoomFeats(got);
        topMsg(`${planName(c)}: ${got.length.toLocaleString()} plot${got.length === 1 ? '' : 's'} selected${j.truncated ? ' (the first ' + got.length.toLocaleString() + ')' : ''}.`);
      } catch (x) { msg.textContent = x.message; btn.disabled = false; }
    };
    const draw = () => {
      const t = q.value.trim().toLowerCase(), sh = list.value;
      const fs = P.features.features.filter(f => (!sh || String(f.properties.SheetID ?? '') === sh)
        && (!t || ['Name', 'Description', 'Surveyor', 'Company'].some(k => String(f.properties[k] ?? '').toLowerCase().includes(t))))
        .sort((a, b) => planName(a).localeCompare(planName(b)));
      rows.innerHTML = fs.length ? fs.map(f => `<tr data-pid="${f.properties._fid}" class="${String(f.properties._fid) === pick ? 'on' : ''}" style="cursor:pointer"><td>${esc(planName(f))}</td><td>${esc(f.properties.Description || '')}</td><td>${esc(fmtD(f.properties.SurveyDate))}</td><td>${esc(fmtD(f.properties.LegalDate))}</td><td>${esc(f.properties.Surveyor || '')}</td></tr>`).join('')
        : `<tr class="none"><td colspan="5">${P.features.features.length ? 'No sheet matches.' : 'No sheets yet: Create Sheet…'}</td></tr>`;
      rows.querySelectorAll('tr[data-pid]').forEach(tr => {
        tr.onclick = () => { pick = tr.dataset.pid; rows.querySelectorAll('tr.on').forEach(x => x.classList.remove('on')); tr.classList.add('on'); sync(); };
        tr.ondblclick = () => { pick = tr.dataset.pid; setActive(); };
      });
      sync();
    };
    const setActive = () => { const c = chosen(); if (!c) return; chtSetActive(p, c); d.close(); topMsg(`${planName(c)} is the active sheet: the plots you chart go on it${sheetLabel(c.properties.SheetID) ? ' (' + sheetLabel(c.properties.SheetID) + ')' : ''}.`); if (after) after(); };
    try { jq(list).select2({ width: '280px', dropdownParent: jq(d.querySelector('.spc-fl-dlg')) }).on('change', draw); } catch (_) { list.onchange = draw; }
    q.oninput = draw;
    d.querySelector('[data-pd-set]').onclick = setActive;
    d.querySelector('[data-pd-props]').onclick = () => { const c = chosen(); if (c) planProps(p, c, f => { pick = String(f.properties._fid); draw(); }); };
    d.querySelector('[data-pd-new]').onclick = () => planProps(p, null, f => { pick = String(f.properties._fid); draw(); });
    d.querySelector('[data-cancel]').onclick = d.close;
    draw();
  }
  // Plan properties, as ArcGIS's: General, Record Format, Corrections and Attributes (every field of the Plan table, the
  // ones an admin added too). One set of values: a change on one tab shows on the others.
  const PLAN_CURVES = ['Radius and Chord Length', 'Radius and Arc Length', 'Radius and Delta', 'Chord Length and Delta'];
  function planProps(p, f, done) {
    const P = chtPlanPart(p), fields = P.fields || [];
    const cur = {};
    fields.forEach(x => { cur[x.name] = f ? (f.properties[x.name] ?? null) : (x.default ?? null); });
    // The plan's Name is chosen from the UTM sheets and its Sheet follows, greyed (user, 2026-11-29: "the name should be the
    // drop down ... the UTM sheet ... grayed out by default ... what they select as a name will now backfeed").
    if (!f) cur.Name = '';
    const [crvP, crvD] = String(cur.LineParameters || 'Radius and Chord Length, Chord').split(/\s*,\s*/);
    const has = n => fields.some(x => x.name === n);
    const opts = (vals, v) => vals.map(x => `<option value="${esc(x)}" ${String(x) === String(v ?? '') ? 'selected' : ''}>${esc(x)}</option>`).join('');
    const dom = n => ((fields.find(x => x.name === n) || {}).domain || {}).values || [];
    const pick = (n, label) => has(n) ? `<label class="spc-pp-row">${esc(label)}<select data-pv="${n}">${opts(dom(n), cur[n])}</select></label>` : '';
    const PLAN_LISTS = { Surveyor: 'surveyor', Company: 'survey_company' };
    const ctl = x => {
      const v = cur[x.name], nm = esc(x.name);
      if (PLAN_LISTS[x.name] && !(x.domain && (x.domain.values || []).length)) return `<select data-pv="${nm}" data-cf="${nm}" data-fl-dom="list:${PLAN_LISTS[x.name]}" data-remote="0" data-other="1"><option value="">Choose…</option>${v ? `<option value="${esc(String(v))}" selected>${esc(String(v))}</option>` : ''}</select>
        <input type="text" data-other-for="${nm}" maxlength="${x.length || 255}" placeholder="Specify ${esc(x.alias || x.name)}" aria-label="Specify ${esc(x.alias || x.name)}" hidden style="margin-top:6px">`;
      if (x.name === 'Name') return nameCtl();
      if (x.name === 'SheetID') return `<select data-pv="SheetID" data-pv-sheet disabled title="Filled from the Name"><option value="">(from the Name)</option>${FL_SHEETS.map(s => `<option value="${s.id}" ${String(s.id) === String(v ?? '') ? 'selected' : ''}>${esc(s.label)}</option>`).join('')}</select>`;
      if (x.type === 'boolean') return `<select data-pv="${nm}" data-bool><option value="1" ${v === true || v === 1 || v === '1' ? 'selected' : ''}>True</option><option value="0" ${v === true || v === 1 || v === '1' ? '' : 'selected'}>False</option></select>`;
      if (x.domain && (x.domain.values || []).length) return `<select data-pv="${nm}"><option value=""></option>${opts(x.domain.values, v)}</select>`;
      const type = x.type === 'date' ? 'date' : x.type === 'integer' || x.type === 'decimal' ? 'number' : 'text';
      return `<input type="${type}" data-pv="${nm}" ${x.type === 'integer' ? 'step="1"' : x.type === 'decimal' ? 'step="any"' : `maxlength="${x.length || 255}"`} value="${esc(v == null ? '' : x.type === 'date' ? String(v).slice(0, 10) : String(v))}">`;
    };
    // An older plan named before the sheets list keeps its name as a choice of its own.
    const nameCtl = () => { const v = String(cur.Name ?? ''), known = FL_SHEETS.some(s => s.label === v);
      return `<select data-pv="Name" data-pv-name><option value="">Choose the UTM sheet…</option>${v && !known ? `<option value="${esc(v)}" selected>${esc(v)}</option>` : ''}${FL_SHEETS.map(s => `<option value="${esc(s.label)}" ${s.label === v ? 'selected' : ''}>${esc(s.label)}</option>`).join('')}</select>`; };
    const sheetF = fields.find(x => x.name === 'SheetID');
    const body = `<div class="spc-fl-tabs" role="tablist"><button type="button" data-pt="general" aria-selected="true">General</button><button type="button" data-pt="format" aria-selected="false">Record Format</button><button type="button" data-pt="corr" aria-selected="false">Corrections</button><button type="button" data-pt="attr" aria-selected="false">Attributes</button></div>
      <div data-pp="general" style="display:grid;gap:10px;margin-top:10px">
        <label class="spc-pp-row">Name:${nameCtl()}</label>
        <label class="spc-pp-row">Description:<textarea data-pv="Description" rows="6" maxlength="1000">${esc(cur.Description || '')}</textarea></label>
        ${sheetF ? `<label class="spc-pp-row">Sheet ID (UTM / Intelligent Sheet):${ctl(sheetF)}</label>` : ''}</div>
      <div data-pp="format" hidden style="margin-top:10px">
        <fieldset class="spc-pp-box"><legend>Directions and Distances</legend>${pick('DirectionFormat', 'Direction or Angle Type:')}${pick('AngleUnits', 'Direction and Angle Units:')}${pick('DistanceUnits', 'Distance and Length Units:')}${pick('AreaUnits', 'Area Units:')}</fieldset>
        ${has('LineParameters') ? `<fieldset class="spc-pp-box"><legend>Circular Curves</legend>
          <label class="spc-pp-row">Circular Curve Parameters:<select data-crv="p">${opts(PLAN_CURVES, crvP)}</select></label>
          <label class="spc-pp-row">Circular Curve Direction:<select data-crv="d">${opts(['Chord', 'Tangent'], crvD || 'Chord')}</select></label></fieldset>` : ''}</div>
      <div data-pp="corr" hidden style="margin-top:10px">
        <fieldset class="spc-pp-box"><legend>Distance Corrections</legend><p class="spc-fl-note" style="margin:0">Distances on the sheet are assumed to be horizontal and at ground height.</p>
          <p class="spc-fl-note" style="margin:0">The least squares adjustment uses the heights on the Control Points to convert ground distances into grid distances. Stored distances are unchanged.</p></fieldset>
        ${has('TrueMidBrg') ? `<fieldset class="spc-pp-box"><legend>Bearing Corrections</legend><label style="display:flex;gap:8px;align-items:center;font-weight:500"><input type="checkbox" data-pv="TrueMidBrg" data-chk ${cur.TrueMidBrg === true || cur.TrueMidBrg === 1 || cur.TrueMidBrg === '1' ? 'checked' : ''}> Uses true mid-bearings</label>
          <p class="spc-fl-note" style="margin:0">Check this option if the bearings on your sheet are given at the midpoint of the line.</p></fieldset>` : ''}</div>
      <div data-pp="attr" hidden style="margin-top:10px"><div class="spc-fl-at"><table class="spc-fl-pg"><thead><tr><th>Property</th><th>Value</th></tr></thead><tbody>
        ${fields.map(x => `<tr><th>${esc(x.name)}</th><td>${ctl(x)}</td></tr>`).join('')}</tbody></table></div></div>`;
    const d = flDialog('<i class="fas fa-book-open" style="color:#be185d"></i> Sheet properties', body,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>');
    // One value per field: whatever is changed shows on every tab.
    const read = el => el.dataset.chk !== undefined ? el.checked : el.dataset.bool !== undefined ? el.value === '1' : el.value;
    const put = (n, v, from) => d.querySelectorAll(`[data-pv="${CSS.escape(n)}"]`).forEach(el => {
      if (el === from) return;
      if (el.dataset.chk !== undefined) el.checked = !!v; else if (el.dataset.bool !== undefined) el.value = v ? '1' : '0'; else el.value = v ?? '';
      if (el._s2) jq(el).trigger('change.select2');
    });
    const setName = (v, from) => { cur.Name = v; put('Name', v, from);
      const s = FL_SHEETS.find(x => x.label === v); if (s) { cur.SheetID = s.id; put('SheetID', s.id); } else if (!v) { cur.SheetID = null; put('SheetID', ''); } };
    d.querySelectorAll('[data-pv]').forEach(el => el.addEventListener(el.tagName === 'SELECT' || el.type === 'checkbox' ? 'change' : 'input', () => { cur[el.dataset.pv] = read(el); put(el.dataset.pv, cur[el.dataset.pv], el); }));
    d.querySelectorAll('[data-crv]').forEach(el => { el.onchange = () => { cur.LineParameters = `${d.querySelector('[data-crv=p]').value}, ${d.querySelector('[data-crv=d]').value}`; put('LineParameters', cur.LineParameters); }; });
    d.querySelectorAll('[data-pv-sheet]').forEach(el => { try { jq(el).select2({ width: '100%', dropdownParent: jq(d.querySelector('.spc-fl-dlg')) }); el._s2 = true; } catch (_) { /* plain list */ } });
    d.querySelectorAll('[data-pv-name]').forEach(el => {
      try { jq(el).select2({ width: '100%', placeholder: 'Choose the UTM sheet…', allowClear: true, dropdownParent: jq(d.querySelector('.spc-fl-dlg')) }).on('change', () => setName(el.value, el)); el._s2 = true; }
      catch (_) { el.onchange = () => setName(el.value, el); }
    });
    d.querySelectorAll('[data-pt]').forEach(b => { b.onclick = () => { d.querySelectorAll('[data-pt]').forEach(x => x.setAttribute('aria-selected', String(x === b))); d.querySelectorAll('[data-pp]').forEach(x => { x.hidden = x.dataset.pp !== b.dataset.pt; }); }; });
    flDomSelects(d);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; d.err('');
      if (!String(cur.Name || '').trim()) { d.err('Name: choose the UTM sheet.'); return; }
      for (const sel of d.querySelectorAll('select[data-other]')) {
        const box = d.querySelector(`[data-other-for="${sel.dataset.cf}"]`);
        if (sel.value === FL_OTHER && !box.value.trim()) { d.err(`${sel.dataset.cf}: specify the value (Other).`); box.focus(); return; }
        cur[sel.dataset.pv] = sel.value === FL_OTHER ? box.value.trim() : sel.value;
      }
      const values = Object.fromEntries(fields.map(x => [x.name, cur[x.name] === '' || cur[x.name] === undefined ? null : cur[x.name]]));
      btn.disabled = true;
      try {
        let row;
        if (f) {
          const j = await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${f.properties._fid}`, { method: 'POST', json: { values } });
          row = j.feature; const i = P.features.features.indexOf(f); if (i >= 0) P.features.features[i] = row;
        } else {
          const j = await flFetch(`${FL_URL}/${P.id}/features`, { method: 'POST', json: { values } });
          row = j.feature; P.features.features.push(row);
        }
        d.close(); renderToc(); if (FL_AREA === 'cadastral' && $('flPlot')) flChartUi();
        topMsg(`${planName(row)} ${f ? 'saved' : 'created'}.`);
        if (done) done(row);
      } catch (e) { d.err(e.message); btn.disabled = false; }
    };
  }
  const flImgVal = (l, f) => (l.fields || []).filter(d => d.type === 'image');
  // Drop-downs whose values KLAES sends when asked (a long list searched as you type, e.g. TP numbers).
  const FL_OTHER = '__other__';
  // Drop-downs that are not KLAES tables: the map scales (as the map's Scale list, plus 1:2,000 of the UTM sheets).
  const FL_FIXED_LISTS = { scale: ['1:500', '1:1000', '1:2000', '1:2500', '1:5000', '1:10000', '1:24000', '1:50000', '1:100000', '1:250000', '1:500000', '1:1000000'] };
  function flDomSelects(d) {
    d.querySelectorAll('select[data-fl-dom]').forEach(sel => { try {
      const key = sel.dataset.flDom, remote = sel.dataset.remote === '1', other = sel.dataset.other === '1';
      const fixed = key.startsWith('fixed:') ? (FL_FIXED_LISTS[key.slice(6)] || []) : null;
      jq(sel).select2({ width: '100%', placeholder: remote ? 'Type part of the number…' : 'Choose…', allowClear: true, minimumInputLength: 0,
        dropdownParent: jq(d.querySelector('.spc-fl-dlg')),
        ...(fixed ? { data: fixed.filter(x => ![...sel.options].some(o => o.value === x)).map(x => ({ id: x, text: x })).concat(other ? [{ id: FL_OTHER, text: 'Other (specify)' }] : []) } : {}),
        ajax: fixed ? undefined : { url: FL_DOM_URL + '/values', dataType: 'json', delay: 250, cache: true,
          data: q => key.startsWith('domain:') ? { domain: key.slice(7) } : { list: key.slice(5), q: q.term || '', limit: 50 },
          processResults: (r, q) => { const t = (q.term || '').toLowerCase(), ds = r.descriptions || [];
            let out = (r.values || []).map((x, k) => ({ id: x, text: ds[k] && ds[k] !== x ? `${ds[k]} (${x})` : x }));
            if (!r.remote && t) out = out.filter(o => o.text.toLowerCase().includes(t));
            out = out.slice(0, 200);
            if (other) out.push({ id: FL_OTHER, text: 'Other (specify)' });
            return { results: out }; } } })
        .on('select2:open', () => setTimeout(() => { const f = document.querySelector('.select2-container--open .select2-search__field'); if (f) f.focus(); }, 0));
      if (other) jq(sel).on('change', () => {
        const box = d.querySelector(`[data-other-for="${sel.dataset.cf}"]`); if (!box) return;
        box.hidden = sel.value !== FL_OTHER; box.required = !box.hidden; if (box.hidden) box.value = ''; else box.focus();
      });
    } catch (_) {} });
  }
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
    // A Charting layer (Physical Planning): Area / Perimeter of the shape, shown at once (KLAES works them out again on save).
    if (l.layer_kind === 'building' && geometry && geometry.type === 'Polygon') cur.footprint_sqm = +areaOf(geometry.coordinates[0].slice(0, -1)).toFixed(2);
    // The building site plan placed on the map (control points) goes with the building, with its four corners.
    const placed = l.layer_kind === 'building' && !l.local && (l.fields || []).some(f => f.name === 'site_plan') && window.SPC_SCAN_PLACED ? window.SPC_SCAN_PLACED() : null;
    if (l.layer_kind === 'planning' && geometry && geometry.type === 'Polygon') {
      const ring = geometry.coordinates[0], open = ring.slice(0, -1);
      cur.area_sqm = +areaOf(open).toFixed(2);
      cur.perimeter_m = +ring.slice(1).reduce((t, c, i) => { const a = toXY(gridCode(), ...ring[i]), b = toXY(gridCode(), ...c); return t + Math.hypot(b[0] - a[0], b[1] - a[1]); }, 0).toFixed(2);
    }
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
      // A Plot Fabric key (2026-11-28): filled by KLAES on save; shown, never typed.
      if (d.key && d.type === 'image') return `<span class="spc-fl-note" id="${id}" title="Filled by KLAES">${v ? `<a href="${esc(v)}" target="_blank" rel="noopener">Open the picture</a>` : placed ? 'the site plan on the map (below)' : 'none'}</span>`;
      if (d.key && d.name === 'site_plan_corners') return `<span class="spc-fl-note" id="${id}" title="Filled by KLAES">${v ? 'kept (4 corners)' : '—'}</span>`;
      if (d.key) return `<span class="spc-fl-note" id="${id}" title="Filled by KLAES (key)"><i class="fas fa-key" style="color:#be185d"></i> ${esc((feature ? flKeyShow(feature.properties, d.name) : v) ?? 'filled on save')}</span>`;
      // Editor tracking (2026-11-27): KLAES fills these on every save; nobody types them.
      if (l.editor_tracking && ATTR_TRACK.includes(d.name)) return `<span class="spc-fl-note" id="${id}" title="Filled by KLAES (editor tracking)">${esc(v ?? 'filled on save')}</span>`;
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
    const body = `<div class="spc-fl-at-h"><i class="fas fa-layer-group" style="color:${esc(l.color)}"></i> <b>${esc(flName(l))}</b> ${SHOW_OID ? `<span class="spc-fl-note">› ${esc(String(oid))}</span>` : ''}</div>
      <div class="spc-fl-at"><table class="spc-fl-pg"><tbody>
        ${SHOW_OID ? `<tr class="ro"><th>OID</th><td>${esc(String(oid))}</td></tr>` : ''}</tbody><tbody data-at-rows>${rowsHtml()}</tbody><tbody>
        ${g && g.type !== 'Point' ? `<tr class="ro"><th>Shape_Length</th><td>${len.toFixed(6)}</td></tr>` : ''}
        ${area !== null ? `<tr class="ro"><th>Shape_Area</th><td>${area.toFixed(6)}</td></tr>` : ''}
      </tbody></table></div>
      <div class="spc-fl-pg-info" data-at-info>${fields.length ? info(eff()[0]) : flIsTable(l) ? 'This table has no fields yet: add them in Table Properties.' : 'This layer has no fields: Save keeps the shape only.'}</div>
      ${placed ? `<label style="display:flex;gap:8px;align-items:flex-start;margin-top:8px;font-weight:500"><input type="checkbox" data-siteplan ${feature && cur.site_plan ? '' : 'checked'} style="margin-top:3px"> <span>Save the building site plan placed on the map (<b>${esc(placed.name || 'scan')}</b>) with this building${feature && cur.site_plan ? ': it replaces the one kept' : ''}.</span></label>` : ''}
      ${l.layer_kind === 'building' && geometry ? '<p class="spc-fl-note" style="margin:6px 0 0"><i class="fas fa-circle-info"></i> KLAES fills the Plot ID from the plot of the general plotting (or e-Charting) layer the outline sits in; an outline outside every plot, or across a boundary, is refused.</p>' : ''}`;
    const d = flDialog(`<i class="fas fa-table-list" style="color:${esc(l.color)}"></i> Attributes`, body,
      `<button type="button" data-cancel>${feature || flIsTable(l) ? 'Cancel' : 'Cancel (discard the shape)'}</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> Save</button>`, true);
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
      flDomSelects(d);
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
      // The site plan: the picture as placed (JPEG) and its four corners (longitude / latitude).
      let siteBlob = null;
      if (placed && d.querySelector('[data-siteplan]')?.checked) {
        siteBlob = await new Promise(res => placed.canvas.toBlob(res, 'image/jpeg', 0.85));
        if (!siteBlob) { d.err('The site plan could not be read from the map: place it again.'); btn.disabled = false; return; }
      }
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
        if (files.length || siteBlob) {
          const fd = new FormData();
          fd.append('values', JSON.stringify(values));
          if (geometry) fd.append('geometry', JSON.stringify(geometry));
          if (FL_PLAN) fd.append('plan', FL_PLAN);
          files.forEach(i => fd.append(`files[${i.dataset.file}]`, i.files[0]));
          if (siteBlob) { fd.append('files[site_plan]', siteBlob, 'site-plan.jpg'); fd.append('site_plan_corners', JSON.stringify(placed.corners)); }
          j = await flFetch(url, { method: 'POST', body: fd });
        } else {
          j = await flFetch(url, { method: 'POST', json: Object.assign({ values }, geometry ? { geometry } : {}, FL_PLAN ? { plan: FL_PLAN } : {}) });
        }
        const arr = l.features.features, i = arr.findIndex(x => x.id === j.feature.id);
        if (i >= 0) arr[i] = j.feature; else arr.push(j.feature);
        flRefreshLayer(l); d.close();
        topMsg(`${flName(l)}: ${feature ? 'details saved' : flIsTable(l) ? 'row added' : 'shape saved'}.`);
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
      + `<div class="acts"><button type="button" data-fl-edit>Edit</button>${l.layer_kind === 'building' && p.site_plan && p.site_plan_corners ? `<button type="button" data-fl-site>${map.getLayer('siteplan-' + p._fid) ? 'Hide site plan' : 'Show site plan'}</button>` : ''}${p._mine || l.local ? '<button type="button" data-fl-del style="color:#b91c1c">Delete</button>' : ''}</div></div>`;
    const pop = popFit(new maplibregl.Popup({ maxWidth: '300px' }).setLngLat(at).setHTML(html).addTo(map));
    const el = pop.getElement();
    el.querySelector('[data-fl-edit]').onclick = () => { pop.remove(); flAttrForm(l, full, null); };
    const site = el.querySelector('[data-fl-site]');
    if (site) site.onclick = () => { pop.remove(); flSitePlan(p); };
    const del = el.querySelector('[data-fl-del]');
    if (del) del.onclick = () => { pop.remove(); flDeleteFeature(l, p._fid); };
  }
  // A KADCA building's site plan (2026-11-29): the picture kept with it, put back where it was placed, see-through, under
  // the outlines; the same button takes it off.
  function flSitePlan(p) {
    const id = 'siteplan-' + p._fid;
    if (map.getLayer(id)) { map.removeLayer(id); map.removeSource(id); topMsg('Site plan taken off the map.'); return; }
    let c; try { c = JSON.parse(p.site_plan_corners); } catch (_) { c = null; }
    if (!Array.isArray(c) || c.length !== 4) { topMsg('This site plan has no corners kept.'); return; }
    map.addSource(id, { type: 'image', url: p.site_plan, coordinates: c });
    const below = FL.map(x => flKey(x)).find(k => map.getLayer(k + '-fill') || map.getLayer(k));
    map.addLayer({ id, type: 'raster', source: id, paint: { 'raster-opacity': 0.7, 'raster-fade-duration': 0 } }, below && (map.getLayer(below + '-fill') ? below + '-fill' : below));
    const b = new maplibregl.LngLatBounds(); c.forEach(x => b.extend(x)); map.fitBounds(b, { padding: 40, duration: 500 });
    topMsg('Site plan on the map (see-through). Click the building again and Hide site plan to take it off.');
  }
  function flDeleteFeature(l, fid) {
    if (!EDITING.has(flKey(l))) setEditing([flKey(l)], true);   // easier to delete (user, 2026-11-29): editing goes on by itself
    // Its properties first (Kunle, 2026-11-23): what is about to go.
    const f = l.features.features.find(x => x.id === fid || x.properties._fid === fid), pr = f ? f.properties : {};
    const m = f ? flMeasure(f.geometry) : { len: null, area: null };
    const props = `<table class="spc-fl-t"><tbody>${SHOW_OID ? `<tr><td><b>OID</b></td><td>${esc(fid)}</td></tr>` : ''}${(l.fields || []).map(dd => `<tr><td><b>${esc(dd.alias || dd.name)}</b></td><td>${esc(flKeyShow(pr, dd.name) ?? '')}</td></tr>`).join('')}
      ${m.len !== null ? `<tr><td><b>Shape_Length</b></td><td>${fmt(m.len, 2)} m</td></tr>` : ''}${m.area !== null ? `<tr><td><b>Shape_Area</b></td><td>${fmt(m.area, 2)} m²</td></tr>` : ''}</tbody></table>`;
    const corner = l.plotting_role === 'points' && !l.local && pr.PlotID != null ? '<p class="spc-fl-note" style="margin:8px 0 0"><i class="fas fa-circle-info"></i> A plot corner: it leaves every plot that has it, the two lines there become one, and the plot loses this corner (not allowed below three corners).</p>'
      : l.plotting_role === 'polygon' && l.parent_id && !l.local ? (() => {
        const part = r => FL.find(x => String(x.parent_id) === String(l.parent_id) && x.plotting_role === r);
        const n = r => ((part(r) || {}).features || { features: [] }).features.filter(x => String(x.properties.PlotID) === String(fid)).length;
        return `<p class="spc-fl-note" style="margin:8px 0 0"><i class="fas fa-circle-info"></i> A plot: its own corner points (${n('points')}) and lines (${n('lines')}) go with it. A neighbour's corners and sides stay.</p>`; })() : '';
    const d = flDialog('<i class="fas fa-trash-can" style="color:#dc2626"></i> Delete this shape?', `${props}${corner}<p style="margin:8px 0 0">The shape and its details leave <b>${esc(flName(l))}</b>.${l.local ? '' : ' It is kept in the records (not erased).'}</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" style="background:#dc2626;border-color:#dc2626" data-go>Delete</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-go]').onclick = async () => {
      try { const j = !l.local ? await flFetch(`${FL_URL.replace(/\/feature-layers$/, '')}/layer-features/${fid}`, { method: 'DELETE' }) : null;
        l.features.features = l.features.features.filter(x => x.id !== fid); flRefreshLayer(l);
        if (j && j.parts) flApplyParts(j.parts);   // a plot corner: its lines and plot changed too (2026-11-29)
        if (l.local) { l.unsaved = true; flLocalKeep(); }
        if (selected && selected.set === 'f' && selected.id === fid) selectShape(null);
        d.close(); topMsg(j && j.with ? `Plot deleted with its ${j.with.points} corner point(s) and ${j.with.lines} line(s).` : 'Shape deleted.'); }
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
    const isPlt = l && pltType(l.geometry_type), role = l && l.plotting_role, par = flParent(l);
    // Charting layer (Physical Planning) (2026-11-29): a polygon layer whose fields come from Configurable Entries.
    // Building layer (KADCA) (2026-11-29) likewise.
    const tplKind = l ? tplOf(l) : TPL_KINDS.includes(opts.type) ? opts.type : null, isPln = !!tplKind;
    const geo = tplKind || (l ? l.geometry_type : opts.type || 'polygon'), hasShapes = l && l.features.features.length;
    // plotting | charting | planning | building: which default fields a grid locks (e-Charting, 2026-11-28).
    const edKind = tplKind ? tplKind : isPlt ? l.geometry_type : par ? par.geometry_type : opts.type === 'charting' ? 'charting' : 'plotting';
    // A new layer from New plotting layer stays a plotting layer: Point / Line / Polygon greyed out (user, 2026-11-25).
    const lockType = isPlt || role || hasShapes || (!l && pltType(opts.type)) || geo === 'table' || (l && isPln);   // a table stays a table (2026-11-27)
    // Create Feature opens with no type ticked: the user picks one (Kunle, 2026-11-29).
    const geoPick = l || opts.type ? geo : '';
    // The Fields, laid out as in ArcGIS's Feature Class Properties (Kunle, 2026-11-23): Field Name | Data Type, each
    // field's Domain in front of it (never a general domain tool), and the clicked field's Field Properties (Alias,
    // Length, Domain) under the grid. A new field is typed into the empty row at the bottom. In a plotting layer's
    // Points / Lines / Polygon the fields the plotting fills in are locked (name and type); their alias, length and
    // domain can change.
    const domBtn = dm => '<i class="fas fa-list-ul"></i> ' + (dm ? esc(flDomLabel(dm)) : '<span style="color:#9ca3af">None</span>');
    const GEO_NAME = { point: 'Point', line: 'Polyline', polygon: 'Polygon', points: 'Point', lines: 'Polyline', planning: 'Polygon', building: 'Polygon' };
    // Default Value (Kunle, 2026-11-23: "a column for default value", between Data Type and Domain): filled in on every
    // new shape, e.g. beacon_type = Beacon. Its box suits the data type; a picture field has none.
    const defCtl = (type, v, keep) => {
      const val = v === undefined || v === null ? '' : String(v);
      if (keep) return `<input type="text" data-fdef disabled value="${esc(val)}" placeholder="—" aria-label="Default value" title="Set in Configurable Entries › Plotting Layer Fields: it cannot be changed here">`;
      if (type === 'image') return `<input type="text" data-fdef disabled value="" placeholder="—" aria-label="Default value">`;
      if (type === 'boolean') return `<select data-fdef aria-label="Default value"><option value="">None</option><option value="1" ${val === '1' || val === 'true' ? 'selected' : ''}>Yes</option><option value="0" ${val === '0' || val === 'false' ? 'selected' : ''}>No</option></select>`;
      const t = type === 'date' ? 'date' : type === 'integer' || type === 'decimal' ? 'number' : 'text';
      return `<input type="${t}" data-fdef ${type === 'integer' ? 'step="1"' : type === 'decimal' ? 'step="any"' : 'maxlength="400"'} value="${esc(val)}" placeholder="None" aria-label="Default value">`;
    };
    const fieldRow = (f, keepRole) => { const keep = keepRole && pltLocked(edKind, keepRole).includes(f?.name);
      const domain = f?.domain ? esc(JSON.stringify(f.domain)) : '';
      return `<tr data-frow${keep ? ' data-keep class="spc-fl-locked"' : ''}><td><input type="text" data-fn maxlength="30" placeholder="Type a new field name" value="${esc(f?.name || '')}" aria-label="Field name" ${keep ? 'readonly tabindex="-1" title="Set in Configurable Entries › Plotting Layer Fields: it cannot be changed here"' : ''}></td>
      <td><select data-ft ${keep ? 'disabled' : ''} aria-label="Data type">${types}</select></td>
      <td data-fdefcell>${defCtl(f?.type || 'text', f?.default, keep)}</td>
      <td><button type="button" class="spc-fl-domain" data-domain title="${keep ? 'Set in Configurable Entries › Plotting Layer Fields: it cannot be changed here' : "This field's domain (drop-down)"}" ${keep ? 'disabled' : ''}>${domBtn(f?.domain)}</button></td>
      <td class="x"><input type="hidden" data-fa value="${esc(f?.alias || '')}"><input type="hidden" data-fl value="${f?.length ?? ''}"><input type="hidden" data-fdomain value="${domain}">${keep ? '<i class="fas fa-lock" title="Set in Configurable Entries › Plotting Layer Fields: it cannot be changed here" style="color:#9ca3af"></i>' : '<button type="button" data-rm title="Delete this field" aria-label="Delete this field"><i class="fas fa-xmark"></i></button>'}</td></tr>`; };
    const table = (key, title) => `<div class="${title ? 'spc-fl-sec' : ''}" data-ftab="${key}">${title || ''}
        <div class="spc-fl-grid"><table class="spc-fl-t"><thead><tr><th>Field Name</th><th>Data Type</th><th>Default Value</th><th>Domain</th><th></th></tr></thead>
        <tbody>${SHOW_OID ? '<tr class="sys"><td>OBJECTID</td><td>Object ID</td><td></td><td></td><td class="x"></td></tr>' : ''}${geo === 'table' || key === 'plan' ? '' : `<tr class="sys"><td>Shape</td><td data-shape>Geometry (${GEO_NAME[key] || GEO_NAME[geo] || 'Polygon'})</td><td></td><td></td><td class="x"></td></tr>`}</tbody>
        <tbody data-rows></tbody></table></div>
        <div class="spc-fl-props" data-props></div></div>`;
    // An e-Charting layer's Plan table (2026-11-29): its fields are added and changed here too (a table: no shapes, plots are not linked to it).
    const ROLE_HEAD = { ...(edKind === 'charting' ? { plan: ['fa-book-open', 'Sheet', 'the sheet table (no shapes)'] } : {}),
      points: ['fa-location-dot', 'Points', 'each beacon'], lines: ['fa-bezier-curve', 'Lines', 'each line between beacons'], polygon: ['fa-draw-polygon', 'Polygon', 'the plot'] };
    const PART_ROLES = Object.keys(ROLE_HEAD);
    const pltTables = `<div data-pltdef style="display:grid;gap:10px">
        <p class="spc-fl-note" style="margin:0;border:1px solid #dbeafe;background:#eff6ff;border-radius:8px;padding:8px 12px;color:#1e3a8a">${edKind === 'charting' ? 'An e-Charting layer has its <b>Sheet</b> table, then <b>Points</b>, <b>Lines</b> and <b>Polygon</b> (the plots, each on its UTM sheet), each with its own fields below. Add fields to the Plan here to extend it.' : 'A plotting layer is three layers in one: <b>Points</b>, <b>Lines</b> and <b>Polygon</b>, each with its own fields below.'} The <i class="fas fa-lock"></i> fields are the plotting layer's default fields (filled in from the plotting, or set by an administrator in Configurable Entries › Plotting Layer Fields): they cannot be changed here. Add your own fields to any of the three. Many parcels can be plotted into one plotting layer.</p>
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
        ${/* The type names only (user, 2026-11-29: "no need for description"), as on the desktop. */ ''}${[['point', 'Point', 'fa-location-dot'], ['line', 'Line', 'fa-bezier-curve'], ['polygon', 'Polygon', 'fa-draw-polygon'], ['plotting', 'Plotting layer', 'fa-layer-group'], ...((FL_CHT_ON && FL_MAKE.charting) || geo === 'charting' ? [['charting', 'e-Charting', 'fa-map']] : []), ...((FL_PLN && FL_MAKE.planning) || geo === 'planning' ? [['planning', PLN_NAME, 'fa-ruler-combined']] : []), ...((FL_BLD && FL_MAKE.building) || geo === 'building' ? [['building', 'Building layer (KADCA)', 'fa-building']] : []), ...(geo === 'table' ? [['table', 'Table', 'fa-table']] : [])]
          // A new layer whose type is set (New plotting layer, + New … layer): only that type, nothing greyed out.
          .filter(([v]) => l || !lockType || v === geo).map(([v, t, i]) =>
          `<label class="${lockType && v !== geo ? 'off' : ''}"><input type="radio" name="spc_fl_geo" value="${v}" ${v === geoPick ? 'checked' : ''} ${lockType && v !== geo ? 'disabled' : ''}><span><i class="fas ${i}"></i> ${t}</span></label>`).join('')}
        ${!l && lockType ? '' : '<label class="off" title="Later"><input type="radio" disabled><span><i class="fas fa-object-group"></i> Multi-part feature <small>(later)</small></span></label>'}</div>
        ${hasShapes && !isPlt ? '<div class="spc-fl-note" style="margin-top:4px">The layer already has shapes, so its type stays.</div>' : ''}</div>`}
      ${role ? `<p class="spc-fl-note" style="margin:0">Part of the plotting layer <b>${esc(par ? par.alias || par.name : '')}</b>. The locked fields are filled in from the plotting; add your own under Fields.</p>` : ''}
      <div class="spc-fl-g"><label>Layer name <span style="color:#dc2626">*</span><input type="text" data-name maxlength="60" placeholder="e.g. Parcels" value="${esc(l?.name || opts.name || '')}" ${role ? 'readonly' : ''}></label>
        <label>Alias (shown in the Layers panel)<input type="text" data-alias maxlength="120" placeholder="e.g. Surveyed parcels" value="${esc(l?.alias || '')}"></label>
        ${isPlt && l.can_set_general ? `<label style="display:flex;gap:8px;align-items:center;grid-column:1/-1"><input type="checkbox" data-general ${l.is_general ? 'checked' : ''}> General ${l.geometry_type === 'charting' ? 'e-Charting' : 'plotting'} layer: ${l.geometry_type === 'charting' ? 'the cadastral departments chart into it' : 'everybody in the state plots into it (the default of Plot into, KN-MLPP-SG too)'}; only one at a time</label>` : ''}
        <label>Colour<input type="color" data-color value="${esc(l?.color || '#7c3aed')}" style="height:38px;padding:2px" ${role ? 'disabled title="Set on the plotting layer"' : ''}></label></div>
      ${l ? storeBox : `<div data-storewrap hidden>${storeBox}</div>`}
      ${l ? `<div class="spc-fl-note">${isPlt ? 'Plotting layer' : geo === 'table' ? 'Table' : GEO_NAME[l.geometry_type] + ' layer'} · made by ${esc(l.created_by_name || '—')}${isPlt ? '' : ` · ${l.features.features.length} ${geo === 'table' ? 'row' : 'shape'}${l.features.features.length === 1 ? '' : 's'}`}</div>` : ''}`;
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
    const isTbl = geo === 'table';   // New > Table (2026-11-27)
    const d = flDialog(`<i class="fas fa-${isPlt ? 'layer-group' : isTbl ? 'table' : 'shapes'}" style="color:#1d4ed8"></i> ${l ? (isPlt ? 'Plotting Layer Properties · ' : isTbl ? 'Table Properties · ' : 'Layer Properties · ') + esc(isPlt ? l.alias || l.name : flName(l)) : isTbl ? 'New Table' : 'Create Feature'}`, body,
      `<span>${l && l.can_manage && !role ? `<button type="button" class="del" data-dellayer><i class="fas fa-trash-can"></i> ${isPlt ? 'Delete plotting layer' : isTbl ? 'Delete table' : 'Delete layer'}</button>` : ''}</span><span style="display:flex;gap:8px"><button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> ${l ? 'Save changes' : isTbl ? 'Create table' : 'Create layer'}</button></span>`);
    const showTab = t => { d.querySelectorAll('[data-tab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.tab === t))); d.querySelectorAll('[data-pane]').forEach(p => { p.hidden = p.dataset.pane !== t; }); };
    if (tabbed) { d.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => { showTab(b.dataset.tab); if (b.dataset.tab === 'subtypes') stDraw(); else stKeep(); }); showTab(tab0); }
    // Point / Line / Polygon show one field grid; a plotting layer shows its three.
    const typeSync = () => { const v = (d.querySelector('[name=spc_fl_geo]:checked') || {}).value || geo, plt = pltType(v);
      // Plotting <-> e-Charting on a new layer: their parts start with different fields, so the form opens again for it.
      if (!l && plt && v !== edKind) { const nm = d.querySelector('[data-name]').value; d.close(); flEditor(null, { type: v, name: nm }); return; }
      // To or from a Charting layer (Physical Planning): its own fields, so the form opens again too.
      if (!l && (TPL_KINDS.includes(v) ? v : null) !== tplKind) { const nm = d.querySelector('[data-name]').value; d.close(); flEditor(null, { type: v, name: nm }); return; }
      const one = d.querySelector('[data-fielddef]'); if (one) one.hidden = plt;
      const sh = d.querySelector('[data-ftab="single"] [data-shape]'); if (sh && !plt) sh.textContent = d.querySelector('[name=spc_fl_geo]:checked') || l ? `Geometry (${GEO_NAME[v]})` : 'Geometry (choose the feature type)';
      const n = d.querySelector('[data-pltwrap]'); if (n) n.hidden = !plt;
      storeSync();
      d.querySelector('[data-name]').placeholder = plt ? 'e.g. Kano East layout' : 'e.g. Parcels'; d.querySelector('[data-name]').maxLength = plt ? 52 : 60; };
    const storeEl = d.querySelector('[data-storebox]');
    // A table (2026-11-27) is kept on the KLAES server (shared, or inside a server geodatabase), not on this computer.
    if (geo === 'table' && storeEl) storeEl.querySelectorAll('[name=spc_fl_store][value=shp], [name=spc_fl_store][value=gdb]').forEach(r => r.closest('label').remove());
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
      const plt = pltType((d.querySelector('[name=spc_fl_geo]:checked') || {}).value || geo);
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
      if (sp.gdb) storeEl.querySelector('[data-gdb]').value = sp.gdb;   // New File Geodatabase (Data Catalog)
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
        const fa = tr.querySelector('[data-fa]'), fl = tr.querySelector('[data-fl]'), lk = tr.hasAttribute('data-keep');
        let dm = null; try { dm = JSON.parse(tr.querySelector('[data-fdomain]').value || 'null'); } catch (_) { dm = null; }
        p.innerHTML = `<div class="spc-fl-ph">Field Properties · ${esc(name)}${lk ? ' <i class="fas fa-lock" style="color:#9ca3af"></i>' : ''}</div>
          <table class="spc-fl-pt"><tr><th>Alias</th><td><input type="text" data-p-alias maxlength="60" value="${esc(fa.value)}" placeholder="e.g. Owner's Name" aria-label="Alias" ${lk ? 'disabled' : ''}></td></tr>
          <tr><th>Length</th><td><input type="number" data-p-len min="1" max="4000" value="${esc(fl.value)}" aria-label="Length" ${fl.disabled ? 'disabled placeholder="— (none for this data type)"' : lk ? 'disabled' : ''}></td></tr>
          <tr><th>Domain</th><td><button type="button" class="spc-fl-domain" data-p-dom ${lk ? 'disabled' : ''}>${domBtn(dm)}</button></td></tr></table>
          ${lk ? '<div class="spc-fl-note" style="padding:6px 8px"><i class="fas fa-lock"></i> A plotting layer default field: its name, type, alias, length and default value are set by an administrator in <b>Configurable Entries › Plotting Layer Fields</b>.</div>' : ''}`;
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
    wire('single', isPln ? 'polygon' : role || null, l ? l.fields : isPln ? pltNew(tplKind, 'polygon') : (opts.fields || []));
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
    if (!role && !isPln) PART_ROLES.forEach(r => {   // a Charting layer (Physical Planning) has one grid
      const part = isPlt ? FL.find(x => String(x.parent_id) === String(l.id) && x.plotting_role === r) : null;
      wire(r, r, part ? part.fields : pltNew(edKind, r));
    });
    typeSync();
    d.querySelector('[data-cancel]').onclick = d.close;
    if (!tabbed || tab0 === 'general') d.querySelector('[data-name]').focus();
    d.querySelector('[data-save]').onclick = async ev => {
      const btn = ev.currentTarget; d.err('');
      const gt = role ? l.geometry_type : (d.querySelector('[name=spc_fl_geo]:checked') || {}).value;
      if (!gt) { d.err('Choose the feature type.'); return; }
      const fields = pltType(gt) ? [] : collect('single');
      const payload = { name: d.querySelector('[data-name]').value.trim(), alias: d.querySelector('[data-alias]').value.trim(), color: d.querySelector('[data-color]').value,
        geometry_type: gt, fields };
      if (!l && opts.madeBy && gt === 'polygon') payload.made_by = opts.madeBy;   // a Buffer layer (My saved buffers)
      if (pltType(gt)) payload.parts_fields = Object.fromEntries(PART_ROLES.filter(r => r !== 'plan' || gt === 'charting').map(r => [r, collect(r)]));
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
      const all = pltType(gt) ? Object.values(payload.parts_fields).flat() : fields;
      if (all.some(f => !/^[A-Za-z][A-Za-z0-9_]*$/.test(f.name))) { d.err('Each field needs a name of letters, numbers and _ only, starting with a letter (no spaces).'); return; }
      // A new layer: where it goes is asked now, in the Save to pop-up (each time Create layer is clicked), a plotting
      // layer too (Kunle, 2026-11-23: "when I clicked on save ... it didn't give me any option where to save it to").
      if (!l && !storeAsked) { askStore(() => { storeAsked = true; btn.click(); }); return; }
      storeAsked = false;
      const st = storeOf(), onPc = st === 'shp' || st === 'gdb';
      if (!l && st === 'srvgdb') { const sg = srvGdbChosen(); payload.geodatabase = sg.gdb; payload.feature_dataset = sg.fd || null; }
      if (onPc && gt === 'charting') { d.err('An e-Charting layer is kept on the KLAES server: choose KLAES server in Save to.'); return; }
      if (onPc && TPL_KINDS.includes(gt)) { d.err(`A ${gt === 'building' ? 'Building layer (KADCA)' : PLN_NAME} is kept on the KLAES server: choose KLAES server in Save to.`); return; }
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
        // The Plot Fabric keys stay marked (filled on save, never typed) on a layer kept here too.
        Object.keys(pf).forEach(r => { const ks = FL_PLT_DEF[r].filter(f => f.key).map(f => f.name); pf[r] = pf[r].map(f => ks.includes(f.name) ? { ...f, key: true, domain: null } : f); });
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
        if (!l && payload.made_by === 'buffer') cur.is_buffer = true;   // kept with the layer in this browser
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
        const gk = l && d.querySelector('[data-general]');
        if (gk) payload.is_general = gk.checked;
        const j = await flFetch(l ? `${FL_URL}/${l.id}` : FL_URL, { method: l ? 'PUT' : 'POST', json: payload });
        const nl = j.layer;
        // One general layer per kind: the one before becomes ordinary.
        if (gk) FLP.forEach(x => { if (x.geometry_type === nl.geometry_type) x.is_general = String(x.id) === String(nl.id) ? !!nl.is_general : (nl.is_general ? false : x.is_general); });
        if (pltType(nl.geometry_type)) {
          // A plotting layer: its group in the Layers panel, its three layers, and it becomes the one plotted into.
          // An e-Charting layer: the same, and it becomes the layer the Polygon / Line tools chart into.
          const cur = l ? Object.assign(l, nl) : nl;
          if (!l) FLP.push(cur);
          flPltGroup(cur); flApplyParts(j.parts); d.close();
          if (nl.geometry_type === 'charting') {
            if (!l) { FL_TARGET.polygon = 'c' + cur.id; FL_TARGET.line = 'c' + cur.id; flTargetUi(); }
            topMsg(l ? `${cur.alias || cur.name}: saved.` : `${cur.alias || cur.name} created. Draw a plot with the Polygon tool (or its lines with the Line tool): KLAES puts a point on each corner and makes the lines.`);
            return;
          }
          if (!l && $('flPlotSel')) { $('flPlotSel').value = 'p' + cur.id; $('flPlotSel').onchange(); }
          topMsg(l ? `${cur.alias || cur.name}: saved.` : `${cur.alias || cur.name} created: Points, Lines and Polygon. Plot the beacons, then Save the plotting to this layer (or Submit).`);
          return;
        }
        if (l) { flRemoveMapLayer(l); Object.assign(l, nl); } else FL.push(nl);
        const cur = l || nl; flAddMapLayer(cur); flEntry(cur); applyVis(ENTRY[flKey(cur)]); applyOrder();
        // A new layer becomes the one its tool draws into.
        if (!l && !flIsTable(cur)) FL_TARGET[cur.geometry_type] = String(cur.id);
        renderToc(); flTargetUi(); flPlotUi(); d.close();
        topMsg(l ? `${cur.alias || cur.name}: fields saved.` : flIsTable(cur) ? `${cur.alias || cur.name} created under Standalone Tables. Open it, Start Editing (Editor on the toolbar), then Add Row.`
          : cur.layer_kind === 'planning' ? `${cur.alias || cur.name} created. Draw the plot with the Polygon tool: its sides and area show, and its details open when you finish it.`
          : cur.layer_kind === 'building' ? `${cur.alias || cur.name} created. Place the building site plan (Add data › Scanned plan, 4 control points), then draw each building outline inside its plot with the Polygon tool.`
          : `${cur.alias || cur.name} created. Pick the ${({ point: 'Point', line: 'Line', polygon: 'Polygon' })[cur.geometry_type]} tool to draw into it.`);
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
    const isPlt = pltType(l.geometry_type);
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
    // An e-Charting layer: the plot goes on the active plan's sheet (no PlanID, recording 148); none yet, the Plan Directory first.
    const cht = p.geometry_type === 'charting', plan = cht ? chtActivePlan(p) : null, sheet = planSheet(plan);
    if (cht && chtPlanPart(p) && !plan) { topMsg('Set the sheet first: choose it in the Sheet Directory, then Set as Active Sheet.'); planDirectory(p, () => flPlotSave(p)); return; }
    if (cht && !sheet) { topMsg(`${planName(plan) || 'The sheet'} has no UTM sheet ID: set it in the Sheet Directory › Properties….`); return; }
    if (sheet && pl.polygon) pl.polygon.sheet_id = sheet.id;
    const body = `<p class="spc-fl-note" style="margin:0">The plotting goes into <b>${esc(p.alias || p.name)}</b>. A beacon or line already in it (same number, or the same place when it has none) is kept once.</p>
      <table class="spc-fl-t"><tbody>
        <tr><td><b>Points</b></td><td>${pl.points.length} beacon(s): ${esc(pl.points.slice(0, 8).map(o => o.beacon_no).join(', '))}${pl.points.length > 8 ? ' …' : ''}</td></tr>
        <tr><td><b>Lines</b></td><td>${pl.lines.length} line(s), each with its bearing and distance</td></tr>
        <tr><td><b>Polygon</b></td><td>${pl.polygon ? `the plot, ${fmt(pl.polygon.area_sqm, 2)} m² (${fmt(pl.polygon.area_ha, 4)} ha)` : 'none: the polygon is not closed (use Create polygon first to add the plot)'}</td></tr>
      </tbody></table>
      ${pl.polygon ? `<label>Plot No.<input type="text" data-plotno maxlength="100" value="${esc(pl.polygon.plot_no || '')}" placeholder="e.g. 12"></label>` : ''}`;
    const d = flDialog(`<i class="fas fa-layer-group" style="color:${esc(p.color)}"></i> ${cht ? 'Save the charting' : 'Save the plotting'} · ${esc(p.alias || p.name)}${plan ? ' · ' + esc(planName(plan)) : ''}`, body,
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
        // The new plot's attribute card opens by itself, to fill in its details (user, 2026-11-29).
        if (r.polygon === 'added' && r.plot_id) {
          const G = FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === 'polygon');
          const nf = G && G.features.features.find(x => String(x.properties._fid ?? x.id) === String(r.plot_id));
          if (nf) setTimeout(() => flAttrForm(G, nf, null), 200);
        }
        topMsg(`${p.alias || p.name}: ${r.points} new beacon(s)${r.points_kept ? ` (${r.points_kept} already there)` : ''}, ${r.lines} new line(s)${r.lines_kept ? ` (${r.lines_kept} already there)` : ''}${r.polygon === 'added' ? ', the plot' : r.polygon === 'kept' ? ', the plot was already there' : ''}.`);
      } catch (e) { d.err(e.message); btn.disabled = false; }
    };
  }
  // The plotting into a plotting layer kept on this computer: the same rules and Plot Fabric keys as KLAES
  // (PlottingLayers::save): the plot first (PlotID = its own id), then its points (PointID, PlotID) and lines (LineID,
  // PlotID, Sequence, FromPointID, ToPointID), kept per plot: a corner or side shared with a neighbouring plot is kept
  // again for this plot. Within the plot a beacon already there (same number, or the same place when it has none) and a
  // line already there (same two beacons, either way round) are kept once, the same plot shape once; a plot no. already
  // used for a different shape is refused.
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
    const has = (l, n) => (l.fields || []).some(f => f.name === n);
    // Each field gets the value from the plotting, or its Default Value; a key is set below.
    const values = (l, inp) => Object.fromEntries((l.fields || []).map(f => [f.name, f.type === 'image' || f.key ? null : inp[f.name] ?? (f.default === '' ? null : f.default ?? null)]));
    const keyed = (l, vals, keys) => { Object.entries(keys).forEach(([k, v]) => { if (has(l, k)) vals[k] = v; }); return vals; };
    let seq = Date.now();
    const add = (l, geometry, vals, own) => { const fid = ++seq; if (own && has(l, own)) vals[own] = fid;   // only layers made before 2026-11-29 have an own-ID field
      l.features.features.push({ type: 'Feature', id: fid, geometry, properties: { ...vals, _fid: fid, _layer: l.id, _mine: true, _by: 'this computer', _at: new Date().toLocaleString('en-GB') } }); return fid; };
    const ofPlot = (l, pid) => l.features.features.filter(f => (f.properties.PlotID ?? null) === null ? pid === null : +f.properties.PlotID === pid);
    const res = { points: 0, points_kept: 0, lines: 0, lines_kept: 0, polygon: 'none' };
    // The plot first: a refused plot no. leaves the layers as they were.
    let pid = null;
    if (pl.polygon) {
      const g = { type: 'Polygon', coordinates: [pl.polygon.ring] }, rk = ringKey(g), no = key(pl.polygon.plot_no);
      const same = G.features.features.find(f => ringKey(f.geometry) === rk);
      if (!same && no !== null && G.features.features.some(f => key(f.properties.plot_no) === no)) throw new Error(`Plot ${pl.polygon.plot_no} is already in ${p.alias || p.name} with a different shape.`);
      if (same) { pid = same.id; res.polygon = 'kept'; }
      else { pid = add(G, g, values(G, { plot_no: pl.polygon.plot_no, area_sqm: pl.polygon.area_sqm, area_ha: pl.polygon.area_ha }), 'PlotID'); res.polygon = 'added'; }
    }
    const bt = (P.fields || []).find(f => f.name === 'beacon_type'), fillType = bt && !bt.domain && bt.type === 'text';
    const seenP = new Map(); ofPlot(P, pid).forEach(f => { const k = key(f.properties.beacon_no); if (k !== null && !seenP.has(k)) seenP.set(k, f.id); if (!seenP.has('@' + at(f.geometry.coordinates))) seenP.set('@' + at(f.geometry.coordinates), f.id); });
    const ids = new Map();
    pl.points.forEach((o, i) => {
      const g = { type: 'Point', coordinates: [o.lon, o.lat] }, k = (!o.auto ? key(o.beacon_no) : null) ?? '@' + at(g.coordinates);
      let id = seenP.get(k);
      if (id !== undefined) res.points_kept++;
      else {
        const inp = { beacon_no: o.beacon_no, x: o.x, y: o.y, z: o.z }; if (fillType && i === 0) inp.beacon_type = 'Reference (X1)';
        id = add(P, g, keyed(P, values(P, inp), { PlotID: pid }), 'PointID'); res.points++; seenP.set(k, id); if (!seenP.has('@' + at(g.coordinates))) seenP.set('@' + at(g.coordinates), id);
      }
      ids.set('@' + at(g.coordinates), id); const bk = key(o.beacon_no); if (bk !== null && !ids.has('#' + bk)) ids.set('#' + bk, id);
    });
    const end = (c, no) => ids.get('@' + at(c)) ?? (key(no) !== null ? ids.get('#' + key(no)) : undefined) ?? null;
    const seenL = new Set(); ofPlot(L, pid).forEach(f => { seenL.add(lineKey(f.properties, f.geometry, false)); seenL.add(lineKey({}, f.geometry, true)); });
    pl.lines.forEach((o, i) => {
      const g = { type: 'LineString', coordinates: o.coords }, v = { from_beacon: o.from, to_beacon: o.to, bearing: o.bearing, distance: o.distance,
        from_x: o.from_x, from_y: o.from_y, from_z: o.from_z, to_x: o.to_x, to_y: o.to_y, to_z: o.to_z }, k = lineKey(v, g, o.auto);
      if (seenL.has(k)) { res.lines_kept++; return; }
      add(L, g, keyed(L, values(L, v), { PlotID: pid, Sequence: i + 1, FromPointID: end(o.coords[0], o.from), ToPointID: end(o.coords[o.coords.length - 1], o.to) }), 'LineID');
      res.lines++; seenL.add(k); seenL.add(lineKey({}, g, true));
    });
    [P, L, G].forEach(l => { l.unsaved = true; flRefreshLayer(l); });
    flLocalKeep();
    return res;
  }
  /* Cadastral charts, it does not plot (Kunle, 2026-11-29): its row under the beacons is Chart into (the e-Charting layers: the general one and the person's own), + New
   | e-Charting layer (Super Admin: "admin will add and extend") and Save the charting to this layer; the plan is chosen in
   | the Plan Directory on the toolbar (the Sheet drop-down went, user 2026-11-29: "remove the sheet"). */
  function flChartUi() {
    let box = $('flPlot');
    // Its own place on the Cadastral card (2026-11-29: the X / Y and traverse entry is hidden there).
    const anchor = $('chartAnchor') || $('svBrg'); if (!anchor) return;
    if (!box) {
      box = document.createElement('div'); box.className = 'spc-fl-plot'; box.id = 'spc-flPlot';
      box.innerHTML = '<span><i class="fas fa-map"></i> Chart into</span> <select id="spc-flPlotSel" aria-label="e-Charting layer to chart into"></select>'
        + (GIS_ADMIN ? ' <button type="button" class="spc-btn" id="spc-flPlotNew" title="An e-Charting layer: Points, Lines and Plots"><i class="fas fa-plus"></i> New e-Charting layer</button>' : '')
        + ($('chartAnchor') ? '' : ' <button type="button" class="spc-btn spc-plot" id="spc-flPlotSave"><i class="fas fa-floppy-disk"></i> Save the charting to this layer</button>')
        + '<div class="spc-fl-note" id="spc-flPlotHint" style="flex-basis:100%;font-weight:500"></div>';
      anchor.parentNode.insertBefore(box, anchor);
      const cur = () => FLP.find(x => 'p' + x.id === $('flPlotSel').value) || null;
      if ($('flPlotNew')) $('flPlotNew').onclick = () => flEditor(null, { type: 'charting' });
      $('flPlotSel').onchange = () => {
        const p = cur(), a = p ? chtActivePlan(p) : null, sh = planSheet(a);
        if ($('flPlotSave')) $('flPlotSave').disabled = !p;
        const sd = $('flSheetDir');
        if (sd) { sd.disabled = !p || !chtPlanPart(p); sd.onclick = () => { const q = cur(); if (q) planDirectory(q, () => flChartUi()); }; sd.title = p ? `Sheet Directory: ${a ? 'active sheet ' + planName(a) : 'no active sheet yet'}. Set the sheet before charting.` : 'Sheet Directory: no e-Charting layer yet.'; }
        $('flPlotHint').innerHTML = p ? `The plot drawn on the map goes into <b>Plots</b> of ${esc(p.alias || p.name)}${a ? ` under sheet <b>${esc(planName(a))}</b>${sh ? `, UTM sheet <b>${esc(sh.label)}</b>` : ''}` : ' (set the sheet first: Sheet Directory on the toolbar)'}, its corners into <b>Points</b> and its sides into <b>Lines</b>.` : 'No e-Charting layer yet.';
      };
      if ($('flPlotSave')) $('flPlotSave').onclick = () => { const p = cur(); if (p) flPlotSave(p); };
    }
    const was = $('flPlotSel').value;
    const gen = FLP.filter(p => p.geometry_type === 'charting' && p.is_general), mine = FLP.filter(p => p.geometry_type === 'charting' && !p.is_general);
    const pick = was && [...gen, ...mine].some(p => 'p' + p.id === was) ? was : gen.length ? 'p' + gen[0].id : mine.length ? 'p' + mine[0].id : '';
    $('flPlotSel').innerHTML = (gen.length || mine.length ? '' : '<option value="">(no e-Charting layer yet)</option>')
      + gen.map(p => `<option value="p${p.id}" ${'p' + p.id === pick ? 'selected' : ''}>${esc(p.alias || p.name)} (default)</option>`).join('')
      + (mine.length ? `<optgroup label="My e-Charting layers">${mine.map(p => `<option value="p${p.id}" ${'p' + p.id === pick ? 'selected' : ''}>${esc(p.alias || p.name)}</option>`).join('')}</optgroup>` : '');
    $('flPlotSel').onchange();
  }
  function flPlotUi() {
    if (FL_URL && FL_AREA === 'cadastral') { flChartUi(); return; }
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
        // A plotting layer registered as versioned goes into the version chosen on the map (2026-11-27).
        [['plotting_layer', v.slice(1)], ['plotting_layer_data', JSON.stringify(pl)], ...(GV_URL && VER.id !== 1 && !VER.hist ? [['gdb_version', VER.id]] : [])].forEach(([n, val]) => {
          const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = val; i.setAttribute('data-plt-in', ''); fm.appendChild(i); });
      });
    }
    // Two choices only (Kunle, 2026-11-29): the general plotting layer everybody in the state plots into (the default),
    // or a plotting layer the person made. Layers brought in (imported) and single feature layers are not offered.
    const cur = $('flPlotSel').value;
    const gen = FLP.filter(p => p.geometry_type === 'plotting' && p.is_general), mine = FLP.filter(p => p.geometry_type === 'plotting' && !p.is_general && (p.local || p.can_manage));
    const pick = cur && [...gen, ...mine].some(p => 'p' + p.id === cur) ? cur : gen.length ? 'p' + gen[0].id : '';
    $('flPlotSel').innerHTML = (gen.length ? '' : '<option value="">This plan only (no general plotting layer yet)</option>')
      + gen.map(p => `<option value="p${p.id}" ${'p' + p.id === pick ? 'selected' : ''}>${esc(p.alias || p.name)} (default)</option>`).join('')
      + (mine.length ? `<optgroup label="My plotting layers">${mine.map(p => `<option value="p${p.id}" ${'p' + p.id === pick ? 'selected' : ''}>${esc(p.alias || p.name)}</option>`).join('')}</optgroup>` : '');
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
  const catState = { sel: null, open: new Set(['klaes', 'folders']), gdb: new Map(), conns: null, db: new Map(), dbDone: new Map(), dbList: null };
  const catIcon = { sgdb: 'fa-database', sfds: 'fa-folder-open', klaes: 'fa-server', grp: 'fa-folder', fl: 'fa-table-cells', plt: 'fa-layer-group', dom: 'fa-list-ul', gis: 'fa-globe-africa', gisl: 'fa-map', local: 'fa-laptop',
    folders: 'fa-folder-tree', folder: 'fa-folder', gdb: 'fa-database', fds: 'fa-folder-open', gdbclass: 'fa-table-cells', shp: 'fa-file-lines', file: 'fa-file',
    dbconns: 'fa-network-wired', dbadd: 'fa-plus', dbc: 'fa-database', dbfds: 'fa-folder-open', dbclass: 'fa-table-cells', dbtable: 'fa-table', dbdoms: 'fa-list-ul', dbdom: 'fa-list' };
  /* Database Connections (Kunle, 2026-11-27, "MS SQL Database SDE Connection.pdf"; plan
   | docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 1): ArcCatalog's Add Database Connection. Each user's saved SQL
   | Server connections (an ArcGIS enterprise geodatabase such as SectionalTitlingDB, or plain spatial tables), read
   | on the KLAES server and browsed read-only: feature datasets, feature classes, tables, domains, versions. KLAES
   | staff only (not the surveyor portal). */
  const GDBC_URL = (!FL_PORTAL && root.dataset.gdbConn) || '';
  const DB_DATA = ['dbclass', 'dbtable', 'dbdom'];
  async function dbConnList(force) {
    if (!GDBC_URL) return [];
    if (!catState.dbList || force) catState.dbList = await flFetch(GDBC_URL);
    return catState.dbList.connections || [];
  }
  async function dbCatalog(c, force) {
    // The loaded catalog is also kept as is (dbDone), for menus that need it straight away.
    if (!catState.db.has(c.id) || force) catState.db.set(c.id, flFetch(`${GDBC_URL}/${c.id}/catalog`).then(j => { catState.dbDone.set(c.id, j); return j; }));
    try { return await catState.db.get(c.id); } catch (e) { catState.db.delete(c.id); throw e; }
  }
  const dbShort = name => String(name || '').split('.').pop();
  const geomOfName = g => /point/i.test(g || '') ? 'Point' : /line/i.test(g || '') ? 'Polyline' : /polygon/i.test(g || '') ? 'Polygon' : (g || '');
  async function catConns() {
    if (catState.conns) return catState.conns;
    catState.conns = ((await flHandle(CAT_CONN_KEY)) || []).filter(Boolean);
    catState.connNames = (await flHandle(CAT_CONN_KEY + '-names')) || [];
    return catState.conns;
  }
  // Rename (user, 2026-11-26, ArcCatalog's folder menu): the connection's own name in the tree; the folder keeps its name.
  const catConnNamesSave = () => flHandle(CAT_CONN_KEY + '-names', catState.connNames || []);
  async function catPerm(h, mode) { mode = mode || 'read'; try { let p = await h.queryPermission({ mode }); if (p !== 'granted') p = await h.requestPermission({ mode }); return p === 'granted'; } catch (_) { return false; } }
  // A node's children (loaded when it is opened).
  async function catKids(n) {
    if (n.kids) return n.kids;
    const K = [];
    if (n.kind === 'root') {
      K.push({ id: 'klaes', kind: 'klaes', name: 'KLAES (SQL Server)', type: 'Database Connection', desc: FL_PORTAL ? 'Your company\'s layers on the KLAES server (KN-MLPP-SG), seen by KLAES staff too.' : 'The KLAES server: feature layers shared with everyone, plotting layers and domains.' });
      if (GDBC_URL) K.push({ id: 'dbconns', kind: 'dbconns', name: 'Database Connections', type: 'Database Connections', desc: 'SQL Server databases and enterprise geodatabases (SDE) you connected: Add Database Connection. Read only.' });
      if (GIS.length && !FL_PORTAL) K.push({ id: 'gis', kind: 'gis', name: 'Kano GIS (reference)', type: 'Reference data', desc: 'Kano GIS reference layers: never deleted from the map, only taken out of the Layers panel.' });
      else if (GIS.length) K.push({ id: 'gis', kind: 'gis', name: 'Kano GIS (reference)', type: 'Reference data', desc: 'Kano GIS reference layers.' });
      K.push({ id: 'local', kind: 'local', name: 'Layers on this computer', type: 'This browser', desc: 'Layers kept on this computer (Shapefile / File Geodatabase), not in KLAES.' });
      K.push({ id: 'folders', kind: 'folders', name: 'Folder Connections', type: 'Folder Connections', desc: 'Folders on this computer connected to the Data Catalog (Connect To Folder).' });
    } else if (n.kind === 'klaes') {
      // Geodatabases on the KLAES server first (user, 2026-11-24), then the layers not in one.
      K.push(...flSrvGdbs().map(g => ({ id: 'sg-' + g, kind: 'sgdb', name: g + '.gdb', type: 'Geodatabase (KLAES server)', g, path: 'KLAES\\' + g + '.gdb' })));
      const own = FL.filter(l => !l.local && !l.parent_id && !l.geodatabase);
      K.push(...FLP.filter(p => !p.local && !p.geodatabase).map(p => ({ id: 'plt-' + p.id, kind: 'plt', name: p.alias || p.name, type: p.geometry_type === 'charting' ? 'e-Charting layer (feature dataset)' : 'Plotting layer (feature dataset)', p })));
      K.push(...own.map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: flName(l), type: flIsTable(l) ? 'Table' : `Feature class · ${geomOfName(l.geometry_type)}`, l })));
      K.push({ id: 'dom', kind: 'dom', name: 'Domains', type: 'Domains' });
    } else if (n.kind === 'sgdb' || n.kind === 'sfds') {
      const fd = n.kind === 'sfds' ? n.fd : null, at = x => !x.local && x.geodatabase === n.g && (x.feature_dataset || null) === fd;
      if (!fd) K.push(...flSrvDatasets(n.g).map(x => ({ id: 'sg-' + n.g + '/' + x, kind: 'sfds', name: x, type: 'Feature dataset', g: n.g, fd: x, path: n.path + '\\' + x })));
      K.push(...FLP.filter(at).map(p => ({ id: 'plt-' + p.id, kind: 'plt', name: p.alias || p.name, type: p.geometry_type === 'charting' ? 'e-Charting layer (Points, Lines, Plots)' : 'Plotting layer (Points, Lines, Polygon)', p, path: n.path + '\\' + p.name })));
      K.push(...FL.filter(l => at(l) && !l.parent_id).map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: flName(l), type: flIsTable(l) ? 'Table' : `Feature class · ${geomOfName(l.geometry_type)}`, l, path: n.path + '\\' + l.name })));
    } else if (n.kind === 'plt') {
      K.push(...FL.filter(l => String(l.parent_id) === String(n.p.id)).map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: FL_ROLE[l.plotting_role] || l.name, type: flIsTable(l) ? 'Table' : `Feature class · ${geomOfName(l.geometry_type)}`, l })));
    } else if (n.kind === 'dom') {
      try { const c = await flDomCatalog(); K.push(...c.domains.map(x => ({ id: 'd-' + x.id, kind: 'domitem', name: x.name, type: 'Coded value domain', d: x })), ...c.lists.map(x => ({ id: 't-' + x.key, kind: 'domitem', name: x.label, type: `KLAES lookup list · ${x.group}`, d: x }))); }
      catch (e) { K.push({ id: 'dom-err', kind: 'file', name: 'The domains could not be read: ' + e.message, type: '' }); }
    } else if (n.kind === 'gis') {
      K.push(...Object.values(ENTRY).filter(e => e.gis).map(e => ({ id: 'g-' + e.key, kind: 'gisl', name: e.name, type: `Reference layer · ${({ pt: 'Point', line: 'Polyline', poly: 'Polygon' })[e.kind] || ''}`, e })));
    } else if (n.kind === 'local') {
      K.push(...FLP.filter(p => p.local).map(p => ({ id: 'plt-' + p.id, kind: 'plt', name: p.alias || p.name, type: 'Plotting layer (on this computer)', p })));
      K.push(...FL.filter(l => l.local && !l.parent_id).map(l => ({ id: 'fl-' + l.id, kind: 'fl', name: flName(l), type: `${l.local === 'gdb' ? 'File Geodatabase' : 'Shapefile'} feature class · ${geomOfName(l.geometry_type)}`, l })));
    } else if (n.kind === 'folders') {
      (await catConns()).forEach((h, i) => K.push({ id: 'conn-' + i, kind: 'folder', name: (catState.connNames || [])[i] || h.name, type: 'Folder connection', h, path: h.name, conn: i }));
    } else if (n.kind === 'folder') {
      if (!(await catPerm(n.h))) { K.push({ id: n.id + '-np', kind: 'file', name: 'Still connected. The browser asks again after the page is reopened: click the folder and choose Allow (or Allow on every visit).', type: '' }); return K; }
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
    } else if (n.kind === 'dbconns') {
      K.push({ id: 'dbc-add', kind: 'dbadd', name: 'Add Database Connection', type: 'Add Database Connection…' });
      (await dbConnList()).forEach(c => K.push({ id: 'dbc-' + c.id, kind: 'dbc', name: c.name, type: `Database connection · SQL Server${c.kind === 'esri_sde' ? ' (enterprise geodatabase)' : ''}`, c, path: c.name }));
    } else if (n.kind === 'dbc' || n.kind === 'dbfds') {
      // As ArcCatalog lists a connection: feature datasets, then feature classes and tables outside them; domains last.
      const cat = await dbCatalog(n.c), items = cat.items || [], here = n.kind === 'dbfds' ? n.item.name : null;
      const kid = i => ({ id: `dbc-${n.c.id}:${i.path}`, kind: i.type === 'Feature Class' ? 'dbclass' : 'dbtable', name: i.name, c: n.c, item: i, ds: here,
        type: i.type === 'Feature Class' ? `Feature class · ${i.geometry || '?'}${i.versioned ? ' · versioned' : ''}` : `Table${i.versioned ? ' · versioned' : ''}`, path: n.path + '\\' + i.name });
      if (!here) items.filter(i => i.type === 'Feature Dataset').forEach(i => K.push({ id: `dbc-${n.c.id}:${i.path}`, kind: 'dbfds', name: i.name, type: 'Feature dataset', c: n.c, item: i, path: n.path + '\\' + i.name }));
      items.filter(i => ['Feature Class', 'Table'].includes(i.type) && (i.dataset || null) === here).forEach(i => K.push(kid(i)));
      const doms = items.filter(i => /Domain/.test(i.type));
      if (!here && doms.length) K.push({ id: `dbc-${n.c.id}:domains`, kind: 'dbdoms', name: 'Domains', type: `Domains (${doms.length})`, c: n.c, doms, path: n.path + '\\Domains' });
    } else if (n.kind === 'dbdoms') {
      n.doms.forEach(i => K.push({ id: `dbc-${n.c.id}:${i.path}`, kind: 'dbdom', name: i.name, type: i.type, c: n.c, item: i }));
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
      const fc = toLatLon(l.fc, systemOf(l.crs), l.crs_wkt); fc.fileName = n.l.name; fc._truncated = l.truncated ? l.count : 0;
      fc._source = '…\\' + (n.gdb.path || n.gdb.name) + (n.ds ? '\\' + n.ds : ''); return fc;
    }
    // A feature class / table from a Database Connection: read on the KLAES server, in the class's own coordinates
    // (its ArcGIS spatial reference, e.g. Minna UTM 32N), turned to latitude / longitude here.
    if (n.kind === 'dbclass' || n.kind === 'dbtable') {
      const j = await flFetch(`${GDBC_URL}/${n.c.id}/features?path=${encodeURIComponent(n.item.path)}${n._limit ? '&limit=' + n._limit : ''}${n._bbox ? '&bbox=' + n._bbox.map(v => v.toFixed(2)).join(',') : ''}`);
      const fc = j.fc.features.some(f => f.geometry) ? toLatLon(j.fc, systemOf(j.srtext), j.srtext && /PROJCS|GEOGCS/i.test(j.srtext) ? j.srtext : null) : j.fc;
      fc.fileName = dbShort(n.item.name); fc._truncated = j.truncated ? j.total : 0; fc._srtext = j.srtext || null;
      fc._db = { editable: !!j.editable, direct: !!j.direct, oid: j.oid_field || null, fields: j.fields || [], geometry: j.geometry || null };
      // List By Source shows it as ArcMap does: the version and the server, then the feature dataset.
      fc._source = `${n.c.version && n.c.version !== 'DEFAULT' ? n.c.version : (n.c.kind === 'esri_sde' ? 'sde.DEFAULT' : 'DEFAULT')} (${n.c.instance}) · ${n.c.database}${n.ds ? ' › ' + dbShort(n.ds) : ''}`;
      return fc;
    }
    if (n.kind === 'shp') { const files = await Promise.all(Object.values(n.parts).map(e => e.getFile())); return (await readLayerFiles(files.filter(f => /\.(shp|dbf|prj|cpg)$/i.test(f.name))))[0]; }
    if (n.kind === 'file' && n.h) return (await readLayerFiles([await n.h.getFile()]))[0];
    return null;
  }
  /* Preview › Geography (user, 2026-11-24, ArcCatalog screenshots: "the preview should display the map"): the shapes
   | drawn on a plain white page, like ArcCatalog's Preview. A plotting layer, feature dataset or geodatabase draws
   | every feature class in it together; a feature class or shapefile draws its own shapes. */
  const CAT_PV_ONE = ['fl', 'gisl', 'gdbclass', 'shp', 'file', 'dbclass', 'dbtable'], CAT_PV_SETS = ['plt', 'sgdb', 'sfds', 'gdb', 'fds', 'dbfds'];
  async function catReadAll(n) {
    const fl = l => ({ name: flName(l), fc: { type: 'FeatureCollection', features: l.features?.features || [] } });
    const under = p => FL.filter(l => String(l.parent_id) === String(p.id));
    if (n.kind === 'plt') return under(n.p).map(fl);
    if (n.kind === 'sgdb' || n.kind === 'sfds') {
      const at = x => !x.local && x.geodatabase === n.g && (n.kind === 'sgdb' || (x.feature_dataset || null) === n.fd);
      return [...FLP.filter(at).flatMap(under), ...FL.filter(l => at(l) && !l.parent_id && !pltType(l.geometry_type))].map(fl);
    }
    if (n.kind === 'gdb' || n.kind === 'fds') {
      const cat = await catGdb(n.kind === 'gdb' ? n : n.gdb), names = (n.kind === 'fds' ? n.layers : cat.layers).map(l => l.name).slice(0, 50);
      if (!names.length) return [];
      const res = await postJson(GDB_READ, JSON.stringify({ token: cat.token, layers: names, bbox: null }));
      return (res.layers || []).filter(l => l && l.fc).map((l, i) => { const fc = toLatLon(l.fc, systemOf(l.crs), l.crs_wkt); fc._truncated = l.truncated ? l.count : 0; return { name: l.name || names[i], fc }; });
    }
    // A feature dataset in a Database Connection: every feature class in it, the first 5,000 shapes of each.
    if (n.kind === 'dbfds') {
      const ks = (await catKids(n)).filter(k => k.kind === 'dbclass' && k.item.count !== 0).slice(0, 30);
      const out = await Promise.all(ks.map(async k => ({ name: dbShort(k.name), fc: await catRead(Object.assign({}, k, { _limit: 5000 })) })));
      return out.filter(s => s.fc);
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
    // A table has no shapes: Add opens it (2026-11-27).
    if (n.kind === 'fl' && flIsTable(n.l)) { const e = ENTRY[flKey(n.l)]; if (e) openAttr(e); topMsg(`${n.name}: a table (no shapes), opened.`); return; }
    if (n.kind === 'fl' || n.kind === 'plt') {
      const ls = n.kind === 'plt' ? FL.filter(l => String(l.parent_id) === String(n.p.id)) : [n.l];
      ls.forEach(l => { const e = ENTRY[flKey(l)]; if (e) { e.on = true; applyVis(e, true); } });
      renderToc(); const e = ENTRY[flKey(ls[0])]; if (e) zoomEntry(e); topMsg(`${n.name}: on the map.`); return;
    }
    if (n.kind === 'gisl') { if (REF_OUT.some(x => x.key === n.e.key)) refPutBack(n.e.key); else { n.e.on = true; applyVis(n.e, true); renderToc(); } topMsg(`${n.name}: on the map.`); return; }
    const fc = await catRead(n); if (!fc) { topMsg('This item cannot go on the map.'); return; }
    if (n._restore) fc._noZoom = true;
    if (!fc.features.length) { topMsg(`${n.name}: no shapes.`); return; }
    fc.fileName = fc.fileName || n.name; addLayer(fc);
    if (n.kind === 'dbclass') {
      const l = LYR[LYR.length - 1];
      l.db = { n, fwd: dbFwd(fc._srtext), ...(fc._db || {}) };
      if (fc._truncated) dbLiveLayer(l, n, fc._srtext);
      dbKeepLayers();
    }
    if (n.kind === 'gdbclass' || n.kind === 'dbclass') { const id = LYR[LYR.length - 1].id, gname = n.kind === 'dbclass' ? `${n.c.name.replace(/\.sde$/i, '')} (${n.c.version || 'DEFAULT'})${n.ds ? ' › ' + dbShort(n.ds) : ''}` : n.gdb.name.replace(/\.gdb$/i, '') + (n.ds ? ' › ' + n.ds : ''); let g = GROUPS.find(x => x.user && x.name === gname);
      if (!g) { g = { id: 'grp' + (++groupSeq), name: gname, on: true, open: true, keys: [], user: true }; GROUPS.unshift(g); } const f = groupOf(id); if (f) f.keys.splice(f.keys.indexOf(id), 1); g.keys.push(id); renderToc(); applyOrder(); }
    topMsg(`${n.name}: added to the map${fc._truncated ? ` (the first ${fc.features.length.toLocaleString()} of ${fc._truncated.toLocaleString()})` : ''}.`);
  }
  // A database class too big to load whole (Building_Outlines: 648,147 buildings) is drawn as the map shows it:
  // each time the map stops moving, the shapes inside the view are read again (in the class's own coordinates,
  // through its spatial index), at most DB_LIVE_MAX of them.
  const DB_LIVE_MAX = 8000;
  let dbLiveBound = false, dbLiveTimer = null;
  // Latitude / longitude to a class's own coordinates (its ArcGIS spatial reference).
  function dbFwd(srtext) {
    const sys = systemOf(srtext);
    if (sys && sys !== 'll') return (lon, lat) => toXY(sys, lon, lat);
    if (srtext && /PROJCS/i.test(srtext)) { try { const p = proj4('EPSG:4326', srtext); return (lon, lat) => p.forward([lon, lat]); } catch (e) { return null; } }
    return (lon, lat) => [lon, lat];
  }
  function dbLiveLayer(l, n, srtext) {
    const fwd = dbFwd(srtext);
    if (!fwd) return;
    l.live = { n: { ...n, _limit: DB_LIVE_MAX }, fwd, seq: 0 };
    if (!dbLiveBound) { dbLiveBound = true; map.on('moveend', () => { clearTimeout(dbLiveTimer); dbLiveTimer = setTimeout(dbLiveRefresh, 350); }); }
    dbLiveRefresh();
  }
  async function dbLiveRefresh() {
    const b = map.getBounds(), corners = [[b.getWest(), b.getSouth()], [b.getEast(), b.getSouth()], [b.getEast(), b.getNorth()], [b.getWest(), b.getNorth()]];
    for (const l of LYR.filter(x => x.live && x.on !== false)) {
      const xy = corners.map(c => l.live.fwd(c[0], c[1])), xs = xy.map(c => c[0]), ys = xy.map(c => c[1]);
      const seq = ++l.live.seq;
      try {
        const fc = await catRead({ ...l.live.n, _bbox: [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)] });
        if (seq !== l.live.seq || !map.getSource(l.id)) continue;
        fc.features = fc.features.filter(f => f && f.geometry).map(f => ({ ...f, properties: { ...(f.properties || {}), _label: lyrLabel(f.properties) } }));
        // More than one read in view: draw none rather than a patch of the first ones, which reads as missing data.
        l.fc = { ...l.fc, features: fc._truncated ? [] : fc.features };
        map.getSource(l.id).setData(l.fc);
        if (fc._truncated) topMsg(`${l.name}: ${fc._truncated.toLocaleString()} shapes in this view; zoom in to see them (up to ${DB_LIVE_MAX.toLocaleString()} at a time).`);
      } catch (e) { topMsg(`${l.name}: ${e.message}`); }
    }
  }
  /* ---------- Editing an ArcGIS class in a version (user, 2026-11-27: "let read and write") ----------
   | A class added from a Database Connection can be edited when ArcGIS made it an editing view (registered as
   | versioned; never the KANGISFabric parcel fabric) and the connection reads a version other than DEFAULT. Edits go
   | to the server in the class's own coordinates, all or nothing, and the layer is read again afterwards. */
  const dbVersionOf = l => String((l.db && l.db.n.c.version) || 'DEFAULT');
  const dbOnDefault = l => /^(sde\.)?DEFAULT$/i.test(dbVersionOf(l));
  const dbEditWhy = l => !l.db.editable ? 'view only: not registered as versioned, or a parcel fabric class' : !l.db.direct && dbOnDefault(l) ? 'choose a version first (Geodatabase Connection Properties)' : '';
  // Where an edit lands: a KLAES-made class is edited directly; an ArcGIS class in the chosen version.
  const dbWhere = l => l.db.direct ? 'directly (not versioned)' : 'in version ' + dbVersionOf(l);
  function dbFeatAt(pt) {
    const box = [[pt.x - 4, pt.y - 4], [pt.x + 4, pt.y + 4]];
    const ls = LYR.filter(l => l.db && l.on !== false);
    const ids = ls.flatMap(l => ['-point', '-line', '-fill'].map(x => l.id + x)).filter(id => map.getLayer(id));
    const h = ids.length ? map.queryRenderedFeatures(box, { layers: ids })[0] : null; if (!h) return null;
    const l = ls.find(x => h.layer.id.startsWith(x.id + '-')); if (!l) return null;
    const oid = l.db.oid ? h.properties[l.db.oid] : h.id;
    const f = l.fc.features.find(x => String(l.db.oid ? x.properties[l.db.oid] : x.id) === String(oid));
    return f ? { l, f, oid } : null;
  }
  // Lat / lon GeoJSON to the class's coordinates.
  function dbGeomOut(l, g) {
    const conv = c => l.db.fwd(c[0], c[1]).map(v => +v.toFixed(4));
    const walk = c => typeof c[0] === 'number' ? conv(c) : c.map(walk);
    return { type: g.type, coordinates: walk(g.coordinates) };
  }
  async function dbSaveEdits(l, ops) {
    const j = await flFetch(`${GDBC_URL}/${l.db.n.c.id}/edits`, { method: 'POST', json: { path: l.db.n.item.path, ops } });
    if (l.live) await dbLiveRefresh();
    else { const fc = await catRead(l.db.n); l.fc = { ...l.fc, features: fc.features.filter(f => f && f.geometry).map(f => ({ ...f, properties: { ...(f.properties || {}), _label: lyrLabel(f.properties) } })) }; map.getSource(l.id).setData(l.fc); }
    return j;
  }
  function dbIdentify(l, f) {
    const rows = Object.entries(f.properties).filter(([k]) => !k.startsWith('_'));
    const p = flDialog(`<i class="fas fa-circle-info" style="color:#1d4ed8"></i> Identify · ${esc(l.name)}`,
      `<p class="spc-fl-note" style="margin:0">${esc(l.db.n.c.name)} · version ${esc(dbVersionOf(l))}</p><div class="cw-pvtable" style="max-height:360px"><table class="spc-fl-t"><tbody>${rows.map(([k, v]) => `<tr><td style="width:160px"><b>${esc(k)}</b></td><td>${esc(v ?? '')}</td></tr>`).join('')}</tbody></table></div>`,
      '<button type="button" class="ok" data-cancel>Close</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
  }
  // The attribute form: one box per field the class has (not its row id, shape or ArcGIS's own columns).
  function dbAttrForm(l, f, title, done) {
    const skip = new Set([String(l.db.oid || '').toUpperCase(), 'SHAPE', 'SDE_STATE_ID', 'GDB_GEOMATTR_DATA', 'GLOBALID']);
    const fields = l.db.fields.filter(x => !skip.has(String(x.name).toUpperCase()));
    const num = t => /int|numeric|decimal|float|real|money/.test(t);
    const p = flDialog(`<i class="fas fa-pen-to-square" style="color:#1d4ed8"></i> ${esc(title)}`,
      `<p class="spc-fl-note" style="margin:0">${esc(l.name)} · ${l.db.direct ? 'edited directly (not versioned)' : `version <b>${esc(dbVersionOf(l))}</b>`} of ${esc(l.db.n.c.name)}</p>
       <div style="max-height:380px;overflow:auto;display:grid;grid-template-columns:1fr 1fr;gap:6px 10px">${fields.map(x => `<label style="margin:0">${esc(x.name)}<input type="${num(x.type) ? 'number' : 'text'}" step="any" data-f="${esc(x.name)}" value="${esc(f ? (f.properties[x.name] ?? '') : '')}"></label>`).join('')}</div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Save</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const props = {};
      p.querySelectorAll('[data-f]').forEach(i => { const was = f ? (f.properties[i.dataset.f] ?? '') : ''; if (!f || String(i.value) !== String(was)) props[i.dataset.f] = i.value.trim(); });
      ev.currentTarget.disabled = true;
      try { await done(props); p.close(); } catch (e) { p.err(e.message); ev.currentTarget.disabled = false; }
    };
  }
  function dbFeatMenu(l, f, oid, ev) {
    const why = dbEditWhy(l);
    showMenu([
      { head: `${l.name} · ${l.db.oid || 'ID'} ${oid}` },
      { label: 'Identify…', icon: 'fa-circle-info', run: () => dbIdentify(l, f) },
      { label: 'Zoom To', icon: 'fa-magnifying-glass-plus', run: () => attrGoTo(f.geometry) },
      '-',
      { label: 'Edit Attributes…', icon: 'fa-pen-to-square', disabled: !!why, hint: why || dbWhere(l),
        run: () => dbAttrForm(l, f, 'Edit Attributes', async props => { if (!Object.keys(props).length) return; await dbSaveEdits(l, [{ op: 'update', id: +oid, properties: props }]); topMsg(`${l.name} ${oid}: saved ${dbWhere(l)}.`); }) },
      { label: 'Edit Shape (move corners)', icon: 'fa-bezier-curve', disabled: !!why || !/Polygon|LineString/.test(f.geometry.type), hint: why || 'drag a corner; drag a midpoint to add one', run: () => dbVertexEdit(l, f, oid) },
      { label: 'New Feature (draw)…', icon: 'fa-pen-nib', disabled: !!why || !/Polygon|Polyline/.test(l.db.geometry || ''), hint: why || 'draw it on the map', run: () => dbStartSketch(l) },
      { label: 'Replace Shape With Selected Graphic', icon: 'fa-draw-polygon', disabled: !!why || !selected || selected.set !== 'g', hint: why || (!selected || selected.set !== 'g' ? 'draw and select a graphic first' : ''),
        run: async () => { const gf = gfxFeatures().find(x => x.properties.fid === selected.id); if (!gf) return;
          try { await dbSaveEdits(l, [{ op: 'update', id: +oid, geometry: dbGeomOut(l, gf.geometry) }]); topMsg(`${l.name} ${oid}: new shape saved ${dbWhere(l)}.`); } catch (e) { topMsg(e.message); } } },
      { label: 'Delete', icon: 'fa-trash-can', danger: true, disabled: !!why, hint: why,
        run: () => { const q = flDialog('<i class="fas fa-trash" style="color:#b91c1c"></i> Delete feature', `<p style="margin:0">Delete ${esc(l.name)} ${esc(l.db.oid || 'ID')} ${esc(oid)} ${l.db.direct ? '<b>for good</b> (this class is not versioned)' : `in version <b>${esc(dbVersionOf(l))}</b>? DEFAULT keeps it until the version is posted`}.</p>`,
          '<button type="button" data-cancel>Cancel</button><button type="button" class="ok danger" data-save>Delete</button>', true);
          q.querySelector('[data-cancel]').onclick = q.close;
          q.querySelector('[data-save]').onclick = async () => { try { await dbSaveEdits(l, [{ op: 'delete', id: +oid }]); q.close(); topMsg(`${l.name} ${oid}: deleted ${dbWhere(l)}.`); } catch (e) { q.err(e.message); } }; } },
    ], null, ev);
  }
  // New Feature (draw): the polygon / line tool starts; double-click finishes; the attributes are asked; saved into
  // the class (in the version, or directly for a KLAES-made class). Esc or another tool cancels.
  function dbStartSketch(l) {
    const t = l.db.geometry === 'Polyline' ? 'g-line' : 'g-poly';
    setTool(null); setTool(t); dbSketch = { l, tool: t };
    topMsg(`Draw the new ${l.db.geometry === 'Polyline' ? 'line' : 'polygon'} for ${l.name}: click each corner, double-click to finish (Esc cancels).`);
  }
  function dbSketchDone(sk, coords) {
    const l = sk.l, geom = l.db.geometry === 'Polyline' ? { type: 'LineString', coordinates: coords } : { type: 'Polygon', coordinates: [[...coords, coords[0]]] };
    dbAttrForm(l, null, 'New Feature', async props => { const j = await dbSaveEdits(l, [{ op: 'insert', properties: props, geometry: dbGeomOut(l, geom) }]);
      topMsg(`${l.name}: new feature ${j.done[0].id} saved ${dbWhere(l)}.`); });
  }
  // Edit Shape: the feature's corners as handles; drag one to move it, drag a midpoint to add a corner, right-click a
  // corner to remove it. Save sends the new shape (in the version / directly); Cancel leaves it as it was.
  function dbVertexEdit(l, f, oid) {
    if (dbVx) dbVxEnd();
    const poly = /Polygon/.test(f.geometry.type);
    let ring = f.geometry.type === 'Polygon' ? f.geometry.coordinates[0] : f.geometry.type === 'MultiPolygon' ? f.geometry.coordinates[0][0] : f.geometry.type === 'LineString' ? f.geometry.coordinates : f.geometry.coordinates[0];
    ring = ring.map(c => [c[0], c[1]]);
    if (poly && ring.length > 1 && ring[0][0] === ring[ring.length - 1][0] && ring[0][1] === ring[ring.length - 1][1]) ring.pop();
    if (f.geometry.type.startsWith('Multi')) topMsg('This feature has several parts: only its first part is edited.');
    const bar = document.createElement('div');
    bar.className = 'spc-dbvx-bar';
    bar.style.cssText = 'position:absolute;top:10px;left:50%;transform:translateX(-50%);z-index:30;background:#fff;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 4px 14px rgba(0,0,0,.18);padding:5px 8px;display:flex;gap:8px;align-items:center;font-size:12px;white-space:nowrap;max-width:calc(100% - 20px)';
    bar.title = 'Drag a corner to move it, drag a midpoint to add a corner, right-click a corner to remove it';
    bar.innerHTML = `<i class="fas fa-bezier-curve" style="color:#1d4ed8"></i> <span style="overflow:hidden;text-overflow:ellipsis">Editing <b>${esc(l.name)} ${esc(oid)}</b>: drag corners</span>
      <button type="button" data-vx-cancel style="padding:3px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff">Cancel</button>
      <button type="button" data-vx-save style="padding:3px 10px;border:0;border-radius:6px;background:#1d4ed8;color:#fff">Save shape</button>`;
    map.getContainer().appendChild(bar);
    dbVx = { l, f, oid, poly, ring, bar, drag: -1 };
    map.addSource('dbvx', { type: 'geojson', data: dbVxData() });
    map.addLayer({ id: 'dbvx-line', type: 'line', source: 'dbvx', filter: ['==', ['get', 'k'], 'shape'], paint: { 'line-color': '#f59e0b', 'line-width': 2.5, 'line-dasharray': [2, 1] } });
    map.addLayer({ id: 'dbvx-mid', type: 'circle', source: 'dbvx', filter: ['==', ['get', 'k'], 'mid'], paint: { 'circle-radius': 4, 'circle-color': '#fff', 'circle-stroke-color': '#f59e0b', 'circle-stroke-width': 1.5 } });
    map.addLayer({ id: 'dbvx-pt', type: 'circle', source: 'dbvx', filter: ['==', ['get', 'k'], 'vx'], paint: { 'circle-radius': 6, 'circle-color': '#f59e0b', 'circle-stroke-color': '#fff', 'circle-stroke-width': 2 } });
    map.on('mousedown', 'dbvx-pt', dbVxDown); map.on('mousedown', 'dbvx-mid', dbVxMidDown);
    map.on('mousemove', dbVxMove); map.on('mouseup', dbVxUp); map.on('contextmenu', 'dbvx-pt', dbVxRemove);
    bar.querySelector('[data-vx-cancel]').onclick = () => { dbVxEnd(); topMsg('Shape not changed.'); };
    bar.querySelector('[data-vx-save]').onclick = async ev => {
      const r = dbVx.ring, geom = dbVx.poly ? { type: 'Polygon', coordinates: [[...r, r[0]]] } : { type: 'LineString', coordinates: r };
      ev.currentTarget.disabled = true;
      try { await dbSaveEdits(l, [{ op: 'update', id: +oid, geometry: dbGeomOut(l, geom) }]); dbVxEnd(); topMsg(`${l.name} ${oid}: new shape saved ${dbWhere(l)}.`); }
      catch (e) { ev.currentTarget.disabled = false; topMsg(e.message); }
    };
  }
  function dbVxData() {
    const r = dbVx.ring, line = dbVx.poly ? [...r, r[0]] : r, mids = [];
    for (let i = 0; i < line.length - 1; i++) mids.push({ type: 'Feature', properties: { k: 'mid', i }, geometry: { type: 'Point', coordinates: [(line[i][0] + line[i + 1][0]) / 2, (line[i][1] + line[i + 1][1]) / 2] } });
    return { type: 'FeatureCollection', features: [
      { type: 'Feature', properties: { k: 'shape' }, geometry: { type: 'LineString', coordinates: line } }, ...mids,
      ...r.map((c, i) => ({ type: 'Feature', properties: { k: 'vx', i }, geometry: { type: 'Point', coordinates: c } }))] };
  }
  const dbVxDraw = () => { const src = map.getSource('dbvx'); if (src) src.setData(dbVxData()); };
  function dbVxDown(e) { if (!dbVx || e.originalEvent.button !== 0) return; e.preventDefault(); dbVx.drag = e.features[0].properties.i; map.dragPan.disable(); map.getCanvas().style.cursor = 'grabbing'; }
  function dbVxMidDown(e) { if (!dbVx || e.originalEvent.button !== 0) return; e.preventDefault(); const i = e.features[0].properties.i; dbVx.ring.splice(i + 1, 0, [e.lngLat.lng, e.lngLat.lat]); dbVx.drag = i + 1; map.dragPan.disable(); dbVxDraw(); }
  function dbVxMove(e) { if (!dbVx || dbVx.drag < 0) return; const s = typeof snapAt === 'function' ? snapAt(e.point) : null; dbVx.ring[dbVx.drag] = s && s.c ? [s.c[0], s.c[1]] : [e.lngLat.lng, e.lngLat.lat]; dbVxDraw(); }
  function dbVxUp() { if (!dbVx || dbVx.drag < 0) return; dbVx.drag = -1; map.dragPan.enable(); map.getCanvas().style.cursor = ''; }
  function dbVxRemove(e) {
    if (!dbVx) return; e.preventDefault(); if (e.originalEvent) { e.originalEvent.preventDefault(); e.originalEvent.stopPropagation(); }
    if (dbVx.ring.length <= (dbVx.poly ? 3 : 2)) { topMsg(`A ${dbVx.poly ? 'polygon needs at least three' : 'line needs at least two'} corners.`); return; }
    dbVx.ring.splice(e.features[0].properties.i, 1); dbVxDraw();
  }
  function dbVxEnd() {
    if (!dbVx) return;
    map.off('mousedown', 'dbvx-pt', dbVxDown); map.off('mousedown', 'dbvx-mid', dbVxMidDown);
    map.off('mousemove', dbVxMove); map.off('mouseup', dbVxUp); map.off('contextmenu', 'dbvx-pt', dbVxRemove);
    ['dbvx-pt', 'dbvx-mid', 'dbvx-line'].forEach(id => { if (map.getLayer(id)) map.removeLayer(id); });
    if (map.getSource('dbvx')) map.removeSource('dbvx');
    dbVx.bar.remove(); map.dragPan.enable(); dbVx = null;
  }
  // A drawn graphic saved as a new feature of an ArcGIS class (its attributes asked for first).
  function dbSaveGraphic(g) {
    const gf = gfxFeatures().find(x => x.properties.fid === g.id);
    if (!gf || !gf.geometry) { topMsg('This graphic has no shape to save.'); return; }
    const kind = /Polygon/.test(gf.geometry.type) ? 'Polygon' : /LineString/.test(gf.geometry.type) ? 'Polyline' : 'Point';
    const ls = LYR.filter(l => l.db && l.db.geometry === kind);
    if (!ls.length) { topMsg(`Add a ${kind.toLowerCase()} class from a Database Connection to the map first.`); return; }
    showMenu([{ head: 'Save into' }, ...ls.map(l => ({ label: l.name, icon: 'fa-database', disabled: !!dbEditWhy(l), hint: dbEditWhy(l) || dbWhere(l),
      run: () => dbAttrForm(l, null, 'New Feature', async props => { const j = await dbSaveEdits(l, [{ op: 'insert', properties: props, geometry: dbGeomOut(l, gf.geometry) }]);
        topMsg(`${l.name}: new feature ${j.done[0].id} saved ${dbWhere(l)}.`); }) }))]);
  }
  /* Layers added from a Database Connection stay on the map (user, 2026-11-27: refreshing the page should not lose
   | them): which connection and class each one is, kept with the person's map settings in KLAES, and added again
   | when the map opens, in the version that connection reads now. Removing the layer forgets it. */
  const DB_KEEP_KEY = '_dblayers';
  function dbKeepLayers() {
    if (!MS_URL) return;
    const list = LYR.filter(l => l.db && l.db.n && l.db.n.c).map(l => ({ c: l.db.n.c.id, path: l.db.n.item.path, ds: l.db.n.ds || null }));
    msSet(DB_KEEP_KEY, 'db', list.length ? list : null);
  }
  async function dbRestoreLayers() {
    const saved = ((MS[DB_KEEP_KEY] || {}).db || []).filter(x => x && x.c && x.path);
    if (!saved.length || !GDBC_URL) return;
    let conns;
    try { conns = await dbConnList(); } catch (e) { return; }
    const missed = [];
    for (const x of saved) {
      if (LYR.some(l => l.db && l.db.n.c.id === x.c && l.db.n.item.path === x.path)) continue;
      const c = conns.find(k => k.id === x.c);
      try {
        if (!c) throw new Error('connection gone');
        const item = ((await dbCatalog(c)).items || []).find(i => i.path === x.path);
        if (!item) throw new Error('class gone');
        await catAddToMap({ id: 'dbc-' + c.id + ':' + item.path, kind: 'dbclass', c, item, ds: x.ds, name: item.name, type: item.type, _restore: true });
      } catch (e) { missed.push(String(x.path).split(/[\\.]/).pop()); console.warn('Database layer not put back', x.path, e && e.message); }
    }
    if (missed.length) topMsg(`Not put back on the map (connection or class not reachable now): ${missed.join(', ')}.`);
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
      ['Feature classes', FL.filter(l => !l.local && l.geodatabase === n.g && !pltType(l.geometry_type)).length], ['Download', 'Download geodatabase (.gdb): the whole geodatabase as a File Geodatabase']);
    if (n.kind === 'sfds') rows.push(['Geodatabase', n.g + '.gdb (KLAES server)']);
    if (n.kind === 'gdbclass') rows.push(['Geometry', geomOfName(n.l.geometry)], ['Records', (n.l.count ?? '').toLocaleString()], ['Coordinate system', n.l.crs || '—'], ['Feature dataset', n.ds || '(none)']);
    if (n.kind === 'gisl') rows.push(['Source', 'Kano GIS (KLAES)'], ['Note', 'Reference: never deleted from the map']);
    if (n.kind === 'shp') rows.push(['Files', Object.keys(n.parts).map(x => '.' + x).join(' ')]);
    if (n.kind === 'domitem') rows.push(['Kind', n.d.group ? 'KLAES lookup list (read live)' : 'Saved on the maps']);
    if (n.kind === 'dbc') rows.push(['Platform', 'SQL Server'], ['Instance', n.c.instance], ['Database', n.c.database],
      ['Authentication', n.c.auth === 'klaes' ? 'KLAES server login' : `Database authentication (${n.c.username || ''})`], ['Kind', n.c.kind === 'esri_sde' ? 'Enterprise geodatabase (SDE)' : n.c.kind === 'sql_spatial' ? 'SQL Server spatial tables' : 'Not read yet'],
      ['Version', n.c.version || 'DEFAULT'], ['Access', 'Read only']);
    if (DB_DATA.includes(n.kind) || n.kind === 'dbfds') {
      const i = n.item; rows.push(['Connection', n.c.name]);
      if (i.dataset) rows.push(['Feature dataset', i.dataset]);
      if (i.geometry) rows.push(['Geometry', i.geometry]);
      if (i.count != null) rows.push(['Records', Number(i.count).toLocaleString()]);
      if (i.srid) rows.push(['Coordinate system', `EPSG:${i.srid}${GRID_NAME[i.srid] ? ' · ' + GRID_NAME[i.srid] : ''}`]);
      if (i.versioned != null) rows.push(['Registered as versioned', i.versioned ? 'Yes (KLAES reads DEFAULT)' : 'No']);
      if (i.read_from) rows.push(['Read from', i.read_from + (/_evw$/i.test(i.read_from) ? ' (versioned view)' : '')]);
    }
    if (n.desc) rows.push(['About', n.desc]);
    return `<table class="spc-fl-t"><tbody>${rows.map(([k, v]) => `<tr><td style="width:150px"><b>${esc(k)}</b></td><td>${esc(v)}</td></tr>`).join('')}</tbody></table>`;
  }
  /* The Data Catalog docks on the right of the map (user, 2026-11-27: "the catalog card should have docker, instead of
   | blocking the whole page"), as ArcMap's Catalog window: no backdrop, the map and its tools stay usable and a layer added
   | shows at once. The header button floats it (the centred window) or docks it again; the left edge resizes it. Both are
   | kept per browser. */
  const CAT_DOCK_KEY = 'spc-cat-dock';
  function catDockable(o) {
    let pref = { dock: true, w: 520 };
    try { pref = Object.assign(pref, JSON.parse(localStorage.getItem(CAT_DOCK_KEY)) || {}); } catch (_) { /* private window */ }
    const keep = () => { try { localStorage.setItem(CAT_DOCK_KEY, JSON.stringify(pref)); } catch (_) { /* private window */ } };
    const btn = document.createElement('button');
    btn.type = 'button'; btn.dataset.dock = '1';
    o.querySelector('.spc-fl-h [data-x]').before(btn);
    const grip = document.createElement('div'); grip.className = 'cw-grip'; grip.title = 'Drag to make the Catalog wider or narrower';
    o.querySelector('.spc-fl-dlg').prepend(grip);
    const dlg = o.querySelector('.spc-fl-dlg'), head = o.querySelector('.spc-fl-h');
    const apply = () => {
      o.classList.toggle('dock', pref.dock); o.setAttribute('aria-modal', String(!pref.dock));
      dlg.style.transform = pref.dock ? '' : `translate(${pref.x || 0}px, ${pref.y || 0}px)`;
      o.style.setProperty('--dockw', Math.max(360, Math.min(pref.w, window.innerWidth - 120)) + 'px');
      btn.innerHTML = `<i class="fas ${pref.dock ? 'fa-window-restore' : 'fa-table-columns'}"></i>`;
      btn.title = pref.dock ? 'Float: a window in the middle of the page' : 'Dock: on the right of the map, the map stays usable';
      btn.setAttribute('aria-label', btn.title);
    };
    btn.onclick = () => { pref.dock = !pref.dock; keep(); apply(); };
    // Movable by its title bar (Kunle, 2026-11-29): dragging a docked Catalog floats it under the pointer.
    head.style.cursor = 'move'; head.title = 'Drag to move the Data Catalog';
    head.onpointerdown = ev => {
      if (ev.button !== 0 || ev.target.closest('button')) return;
      ev.preventDefault(); head.setPointerCapture(ev.pointerId);
      if (pref.dock) {
        pref.dock = false; pref.x = pref.y = 0; apply();
        const r = dlg.getBoundingClientRect();
        pref.x = Math.round(ev.clientX - (r.left + r.width / 2)); pref.y = Math.round(ev.clientY - r.top - 14); apply();
      }
      const sx = ev.clientX, sy = ev.clientY, x0 = pref.x || 0, y0 = pref.y || 0;
      const move = e => {
        pref.x = x0 + e.clientX - sx; pref.y = y0 + e.clientY - sy; apply();
        // The title bar stays on the screen.
        const b = dlg.getBoundingClientRect();
        if (b.top < 0) pref.y -= b.top; else if (b.top > window.innerHeight - 40) pref.y -= b.top - (window.innerHeight - 40);
        if (b.right < 80) pref.x += 80 - b.right; else if (b.left > window.innerWidth - 80) pref.x -= b.left - (window.innerWidth - 80);
        apply();
      };
      const up = () => { head.removeEventListener('pointermove', move); head.removeEventListener('pointerup', up); keep(); };
      head.addEventListener('pointermove', move); head.addEventListener('pointerup', up);
    };
    grip.onpointerdown = ev => {
      ev.preventDefault(); grip.setPointerCapture(ev.pointerId);
      const move = e => { pref.w = Math.round(window.innerWidth - e.clientX); apply(); };
      const up = () => { grip.removeEventListener('pointermove', move); grip.removeEventListener('pointerup', up); keep(); };
      grip.addEventListener('pointermove', move); grip.addEventListener('pointerup', up);
    };
    apply();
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
            <div class="spc-catw-acts"><button type="button" class="spc-lp-btn" data-cw-add disabled><i class="fas fa-plus"></i> Add to map</button><button type="button" class="spc-lp-btn" data-cw-new disabled><i class="fas fa-shapes"></i> New feature class here</button><button type="button" class="spc-lp-btn" data-cw-dl hidden><i class="fas fa-download"></i> Download geodatabase (.gdb)</button><button type="button" class="spc-lp-btn" data-cw-disc hidden><i class="fas fa-link-slash"></i> Disconnect folder</button></div>
            <div class="cw-status" data-cw-status aria-live="polite"></div></div></div>
        ${flCanPick() ? '' : '<div class="spc-fl-note">Folder Connections need Microsoft Edge or Google Chrome on the https:// address of KLAES.</div>'}</div>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    d.querySelector('.spc-fl-dlg').classList.add('wide');
    d.querySelector('[data-cancel]').onclick = d.close;
    catDockable(d);
    const tree = d.querySelector('[data-cw-tree]'), pane = d.querySelector('[data-cw-pane]');
    let tab = 'contents', pv = 'geography', pvPage = 0;
    const byId = new Map([['root', ROOT]]), parent = new Map(), pvCache = new Map();
    const drawTree = async () => {
      const rows = [];
      const walk = async (n, depth) => {
        for (const c of await catKids(n)) {
          byId.set(c.id, c); parent.set(c.id, n);
          const canOpen = !['fl', 'gisl', 'gdbclass', 'shp', 'file', 'domitem', 'dbadd', ...DB_DATA].includes(c.kind), open = catState.open.has(c.id);
          rows.push(`<div class="cw-row${catState.sel === c.id ? ' on' : ''}" data-cw="${esc(c.id)}" role="treeitem" style="padding-left:${6 + depth * 16}px">${canOpen ? `<i class="fas fa-caret-${open ? 'down' : 'right'} cw-tw" data-cw-tw="${esc(c.id)}"></i>` : '<i class="cw-tw"></i>'}<i class="fas ${c.kind === 'fl' && flIsTable(c.l) ? 'fa-table' : catIcon[c.kind] || 'fa-file'}"></i> <span>${esc(c.name)}</span></div>`);
          if (canOpen && open) { try { await walk(c, depth + 1); } catch (e) { rows.push(`<div class="cw-row" style="padding-left:${22 + depth * 16}px;color:#b91c1c">${esc(e.message)}</div>`); } }
        }
      };
      await walk(ROOT, 0);
      tree.innerHTML = rows.join('');
      tree.querySelectorAll('[data-cw]').forEach(r => {
        r.onclick = ev => { if (ev.target.closest('[data-cw-tw]')) return; if (r.dataset.cw === 'dbc-add') { dbConnDialog(null); return; } pick(r.dataset.cw); };
        r.ondblclick = () => { if (r.dataset.cw !== 'dbc-add') toggle(r.dataset.cw); };
      });
      tree.querySelectorAll('[data-cw-tw]').forEach(t => t.onclick = ev => { ev.stopPropagation(); toggle(t.dataset.cwTw); });
    };
    const toggle = async id => { if (catState.open.has(id)) catState.open.delete(id); else catState.open.add(id); tree.style.cursor = 'progress'; await drawTree(); tree.style.cursor = ''; };
    const drawPane = async () => {
      const n = byId.get(catState.sel) || ROOT;
      d.querySelectorAll('[data-cw-tab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.cwTab === tab)));
      d.querySelector('[data-cw-loc]').value = n === ROOT ? 'Data Catalog' : (n.path ? '…\\' + n.path : [n.name]).toString();
      d.querySelector('[data-cw-add]').disabled = !['fl', 'plt', 'gisl', 'gdbclass', 'shp', 'file', 'dbclass'].includes(n.kind) || (n.kind === 'file' && !/\.(geojson|json|kml|zip)$/i.test(n.name));
      d.querySelector('[data-cw-new]').disabled = !['klaes', 'sgdb', 'sfds', 'folder', 'gdb', 'fds'].includes(n.kind) || (!['klaes', 'sgdb', 'sfds'].includes(n.kind) && !flCanPick());
      d.querySelector('[data-cw-dl]').hidden = n.kind !== 'sgdb';
      d.querySelector('[data-cw-disc]').hidden = n.conn === undefined;
      if (tab === 'description') { pane.innerHTML = catDescribe(n); return; }
      if (tab === 'contents') {
        pane.innerHTML = '<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> Reading…</p>';
        try {
          // A data item lists itself, as ArcCatalog's Contents does (user, 2026-11-25: "the contents is not displaying anything").
          const kids = ['fl', 'gisl', 'gdbclass', 'shp', 'file', 'domitem', ...DB_DATA].includes(n.kind) ? [n] : await catKids(n);
          kids.forEach(c => { if (c !== n) { byId.set(c.id, c); parent.set(c.id, n); } });
          pane.innerHTML = kids.length ? `<table class="spc-fl-t"><thead><tr><th>Name</th><th>Type</th></tr></thead><tbody>${kids.map(c => `<tr data-cwc="${esc(c.id)}" style="cursor:pointer"><td><i class="fas ${c.kind === 'fl' && flIsTable(c.l) ? 'fa-table' : catIcon[c.kind] || 'fa-file'}" style="color:#64748b;width:18px"></i> ${esc(c.name)}</td><td>${esc(c.type || '')}</td></tr>`).join('')}</tbody></table>`
            : `<p class="spc-fl-note">${n.kind === 'folders' ? 'No folders connected yet: use Connect To Folder.' : ['fl', 'gisl', 'gdbclass', 'shp', 'file', ...DB_DATA].includes(n.kind) ? 'A data item: see Preview and Description.' : 'Empty.'}</p>`;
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
    d.querySelector('[data-cw-refresh]').onclick = async () => { const n = byId.get(catState.sel); const clear = x => { if (!x) return; delete x.kids; if (x.kind === 'gdb') catState.gdb.delete(x.id); if (x.kind === 'dbc') catState.db.delete(x.c.id); if (x.kind === 'dbconns') catState.dbList = null; }; clear(n); ['klaes', 'local', 'folders'].forEach(k => clear(byId.get(k))); delete ROOT.kids; pvCache.clear(); await drawTree(); drawPane(); };
    const cwConnect = async () => {
      try {
        const h = await window.showDirectoryPicker({ id: 'spc-catalog', mode: 'readwrite', startIn: 'documents' });
        const list = await catConns(); list.push(h); await flHandle(CAT_CONN_KEY, list);
        catState.connNames = (catState.connNames || []).slice(0, list.length - 1); catState.connNames[list.length - 1] = ''; await catConnNamesSave();
        // Kept until Disconnect (user, 2026-11-26): asks the browser never to clear this site's stored folders.
        try { if (navigator.storage && navigator.storage.persist) await navigator.storage.persist(); } catch (_) { /* best effort */ }
        const f = byId.get('folders'); if (f) delete f.kids; catState.open.add('folders'); catState.sel = 'conn-' + (list.length - 1);
        await drawTree(); drawPane(); topMsg(`${h.name}: connected (Folder Connections).`);
      } catch (e) { if (e && e.name !== 'AbortError') topMsg('The folder could not be connected: ' + e.message); }
    };
    d.querySelector('[data-cw-conn]').onclick = cwConnect;
    const cwDisconnect = async n => {
      if (!n || n.conn === undefined) return;
      const list = await catConns(); list.splice(n.conn, 1); await flHandle(CAT_CONN_KEY, list);
      (catState.connNames || []).splice(n.conn, 1); await catConnNamesSave();
      [...catState.open].filter(id => id.startsWith('conn-')).forEach(id => catState.open.delete(id));   // the numbers move up
      const f = byId.get('folders'); if (f) delete f.kids; catState.sel = 'folders'; await drawTree(); drawPane(); topMsg(`${n.name}: disconnected (nothing on the computer was changed).`);
    };
    d.querySelector('[data-cw-disc]').onclick = () => cwDisconnect(byId.get(catState.sel));
    // Refresh one node: its children are read again (a geodatabase is read again by the server too).
    const cwRefresh = async n => { const clear = x => { if (!x) return; delete x.kids; if (x.kind === 'gdb') catState.gdb.delete(x.id); if (x.kind === 'dbc') catState.db.delete(x.c.id); if (x.kind === 'dbconns') catState.dbList = null; }; clear(n); pvCache.clear(); await drawTree(); drawPane(); };
    const cwAsk = (title, label, value, done) => {
      const p = flDialog(title, `<label>${esc(label)}<input type="text" data-v maxlength="120" value="${esc(value)}"></label>`,
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
      const i = p.querySelector('[data-v]'); i.focus(); i.select();
      p.querySelector('[data-cancel]').onclick = p.close;
      const ok = async () => { const m = await done(i.value.trim()); if (m) { p.err(m); return; } p.close(); };
      p.querySelector('[data-save]').onclick = ok; i.onkeydown = ev => { if (ev.key === 'Enter') { ev.preventDefault(); ok(); } };
    };
    const cwRename = n => cwAsk('<i class="fas fa-i-cursor" style="color:#1d4ed8"></i> Rename connection', `Name shown in Folder Connections (the folder on the computer stays "${n.h.name}"):`, n.name, async v => {
      if (!v) return 'Type a name.';
      const names = catState.connNames || (catState.connNames = []); names[n.conn] = v === n.h.name ? '' : v; await catConnNamesSave();
      const f = byId.get('folders'); if (f) delete f.kids; await drawTree(); drawPane(); topMsg(`Connection renamed to ${v}.`);
    });
    const cwBadName = v => !v ? 'Type a name.' : /[\\/:*?"<>|]/.test(v) ? 'A name cannot have \\ / : * ? " < > |' : /^\.+$/.test(v) ? 'Not a valid name.' : '';
    const cwNewFolder = n => cwAsk('<i class="fas fa-folder-plus" style="color:#1d4ed8"></i> New Folder', `New folder in ${n.name}:`, 'New Folder', async v => {
      const bad = cwBadName(v); if (bad) return bad;
      if (!(await catPerm(n.h, 'readwrite'))) return 'Writing to this folder was not allowed.';
      try { await n.h.getDirectoryHandle(v); return `${v} is already in ${n.name}.`; } catch (_) { /* not there: make it */ }
      try { await n.h.getDirectoryHandle(v, { create: true }); } catch (e) { return 'The folder could not be made: ' + e.message; }
      catState.open.add(n.id); await cwRefresh(n); topMsg(`${v}: folder made in ${n.name}.`);
    });
    // New File Geodatabase: the .gdb is made in the folder with its first feature class (Create layer writes both).
    const cwNewGdb = n => cwAsk('<i class="fas fa-database" style="color:#1d4ed8"></i> New File Geodatabase', `Geodatabase name (made in ${n.name} with its first feature class):`, 'New File Geodatabase', async v => {
      v = v.replace(/\.gdb$/i, ''); const bad = cwBadName(v); if (bad) return bad;
      if (!(await catPerm(n.h, 'readwrite'))) return 'Writing to this folder was not allowed.';
      try { await n.h.getDirectoryHandle(v + '.gdb'); return `${v}.gdb is already in ${n.name}: open it and use New feature class here.`; } catch (_) { /* free */ }
      d.close(); flEditor(null, { storePreset: { st: 'gdb', loc: { kind: 'dir', handle: n.h }, gdb: v } });
    });
    function cwProps(n) {
      const rows = [['Name', n.name], ['Type', n.type || '']];
      if (n.conn !== undefined) rows.push(['Folder on the computer', n.h.name], ['Kept', 'In this browser on this computer, until Disconnect Folder']);
      if (n.path) rows.push(['Location', '…\\' + n.path]);
      const kids = n.kids, cnt = k => kids.filter(c => c.kind === k).length;
      if (kids) rows.push(['Contents', `${cnt('folder')} folder(s), ${cnt('gdb')} geodatabase(s), ${cnt('shp')} shapefile(s), ${cnt('file')} other file(s)`]);
      const p = flDialog(`<i class="fas fa-circle-info" style="color:#1d4ed8"></i> ${esc(n.name)} Properties`,
        `<table class="spc-fl-t"><tbody>${rows.map(([k, v]) => `<tr><td style="width:170px"><b>${esc(k)}</b></td><td>${esc(v)}</td></tr>`).join('')}</tbody></table>
         <p class="spc-fl-note" style="margin:0">The browser shows a folder's own name only, never its whole path.</p>`, '<button type="button" class="ok" data-cancel>Close</button>', true);
      p.querySelector('[data-cancel]').onclick = p.close;
    }
    /* ---- Database Connections (2026-11-27): ArcCatalog's Add Database Connection, Connection Properties,
     | Geodatabase Connection Properties and the connection's right-click menu. ---- */
    const DB_PLATFORMS = ['ALTIBASE', 'DB2', 'DB2 for z/OS', 'Dameng', 'Informix', 'Netezza', 'Oracle', 'PostgreSQL', 'SAP HANA', 'SQL Server', 'Teradata'];
    const dbReload = async (selId, openIds = []) => {
      const f = byId.get('dbconns'); if (f) delete f.kids; catState.dbList = null;
      catState.open.add('dbconns'); openIds.forEach(id => catState.open.add(id));
      if (selId) catState.sel = selId;
      await drawTree(); drawPane();
    };
    function dbConnDialog(c) {
      const edit = !!c, auth0 = c ? c.auth : 'database';
      const p = flDialog(`<i class="fas fa-database" style="color:#1d4ed8"></i> ${edit ? esc(c.name) + ': Connection Properties' : 'Database Connection'}`,
        `<label>Database Platform:<select data-db="platform">${DB_PLATFORMS.map(x => `<option value="${x === 'SQL Server' ? 'sqlserver' : ''}" ${x === 'SQL Server' ? 'selected' : 'disabled'}>${esc(x)}</option>`).join('')}</select></label>
         <label>Instance:<input type="text" data-db="instance" maxlength="255" placeholder="DC-01\\SQLEXPRESS" value="${esc(c ? c.instance : 'DC-01\\SQLEXPRESS')}" autocomplete="off"></label>
         <label>Authentication Type:<select data-db="auth">
           <option value="database" ${auth0 === 'database' ? 'selected' : ''}>Database authentication</option>
           <option value="klaes" ${auth0 === 'klaes' ? 'selected' : ''}>KLAES server login (no password)</option>
           <option value="" disabled>Operating system authentication (desktop app only)</option></select></label>
         <div data-db-cred style="display:grid;gap:10px;padding-left:14px;border-left:3px solid #e5e7eb">
           <label>User name:<input type="text" data-db="username" maxlength="128" autocomplete="off" value="${esc(c && c.username || '')}"></label>
           <label>Password:<input type="password" data-db="password" maxlength="128" autocomplete="new-password" placeholder="${edit ? '(unchanged)' : ''}" style="border:1.5px solid #d1d5db;border-radius:7px;padding:7px 9px;font:inherit;font-size:14px;width:100%"></label>
           <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-db="save" ${!c || c.save_credentials ? 'checked' : ''}> Save user name and password</label></div>
         <label>Database:<span style="display:flex;gap:6px"><select data-db="database" style="flex:1">${c ? `<option selected>${esc(c.database)}</option>` : '<option value="">(click to list the databases)</option>'}</select>
           <button type="button" class="spc-lp-btn" data-db-list title="List the databases on this instance"><i class="fas fa-rotate"></i></button></span></label>
         <p class="spc-fl-note" style="margin:0">Read only: KLAES never changes the database. The KLAES server login opens only the geodatabases the administrator allows (SectionalTitlingDB). Use a read-only login, never <b>sa</b>.</p>`,
        `<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>`, true);
      const v = k => p.querySelector(`[data-db="${k}"]`);
      const showCred = () => { p.querySelector('[data-db-cred]').hidden = v('auth').value === 'klaes'; };
      v('auth').onchange = () => { showCred(); listed = false; };
      showCred();
      const body = () => ({ platform: 'sqlserver', instance: v('instance').value.trim(), auth: v('auth').value, username: v('username').value.trim(), password: v('password').value, save_credentials: v('save').checked, database: v('database').value, ...(edit ? { id: c.id } : {}) });
      let listed = false;
      const list = async () => {
        const sel = v('database'), was = sel.value;
        sel.innerHTML = '<option value="">Reading the databases…</option>';
        try {
          const j = await flFetch(`${GDBC_URL}/databases`, { method: 'POST', json: body() });
          const ds = j.databases || [];
          sel.innerHTML = ds.length ? ds.map(x => `<option ${x === was ? 'selected' : ''}>${esc(x)}</option>`).join('') : '<option value="">(no database this login may open)</option>';
          listed = true; p.err('');
        } catch (e) { sel.innerHTML = '<option value="">(not listed)</option>'; p.err(e.message); }
      };
      ['instance', 'username', 'password'].forEach(k => v(k).addEventListener('change', () => { listed = false; }));
      v('database').addEventListener('mousedown', () => { if (!listed) list(); });
      p.querySelector('[data-db-list]').onclick = list;
      p.querySelector('[data-cancel]').onclick = p.close;
      p.querySelector('[data-save]').onclick = async ev => {
        const b = ev.currentTarget; b.disabled = true; p.err('');
        try {
          const j = await flFetch(edit ? `${GDBC_URL}/${c.id}` : GDBC_URL, { method: edit ? 'PUT' : 'POST', json: body() });
          p.close(); if (edit) catState.db.delete(c.id);
          await dbReload('dbc-' + j.connection.id);
          topMsg(`${j.connection.name}: ${edit ? 'saved' : 'connected'} (${j.connection.kind === 'esri_sde' ? 'enterprise geodatabase' : 'SQL Server'}).`);
        } catch (e) { p.err(e.message); b.disabled = false; }
      };
      setTimeout(() => (edit ? v('password') : v('instance')).focus(), 0);
    }
    async function dbGdbProps(n) {
      const klaes = n.kind === 'klaes';
      let j;
      try { j = klaes ? { versions: await flFetch(GDBC_URL.replace(/connections$/, 'klaes/versions')).then(x => x.versions.map(r => ({ ...r, name: r.name, owner: r.owner }))), current: 'DEFAULT' }
        : await flFetch(`${GDBC_URL}/${n.c.id}/versions`); }
      catch (e) { topMsg('The versions could not be read: ' + e.message); return; }
      const esri = !klaes && j.kind === 'esri_sde';
      const vs = j.versions || [];
      const key = r => r.full_name || r.name;
      // The connection stores a full name ("KLAESDB.MyEdits"); DEFAULT is stored as plain "DEFAULT".
      const isDefault = v => /^(sde\.)?DEFAULT$/i.test(String(v || 'DEFAULT'));
      let cur = isDefault(j.current) ? (vs.find(r => r.name === 'DEFAULT') ? key(vs.find(r => r.name === 'DEFAULT')) : 'DEFAULT') : j.current;
      const p = flDialog('<i class="fas fa-code-branch" style="color:#1d4ed8"></i> Geodatabase Connection Properties',
        `<label style="display:flex;align-items:center;gap:6px"><input type="radio" name="dbv" checked> Transactional version</label>
         <div class="cw-pvtable" style="max-height:220px"><table class="spc-fl-t"><thead><tr><th>Name</th><th>Owner</th><th>Access</th><th>Parent</th><th>Description</th></tr></thead>
           <tbody>${vs.map(r => `<tr data-v="${esc(key(r))}" style="cursor:pointer"><td>${esc(r.name)}</td><td>${esc(r.owner)}</td><td>${esc(r.access || '')}</td><td>${esc(r.parent || (r.parent_id ? '#' + r.parent_id : ''))}</td><td>${esc(r.description || '')}</td></tr>`).join('')}</tbody></table></div>
         <label style="display:flex;align-items:center;gap:6px;color:#9ca3af"><input type="radio" name="dbv" disabled> Historical version</label>
         <p class="spc-fl-note" style="margin:0">${klaes ? 'KLAES geodatabase versions are managed in the Version Manager (Versioning toolbar).'
           : esri ? 'KLAES reads and edits this geodatabase in the version chosen here. <b>New Version</b> and <b>Delete</b> are here; Reconcile and Post are on the connection\'s menu.'
           : 'Not an enterprise geodatabase: it has no versions, only its tables as they are.'}</p>`,
        `<button type="button" data-cancel>Cancel</button>${esri ? '<button type="button" data-newv><i class="fas fa-plus"></i> New Version…</button><button type="button" data-delv><i class="fas fa-trash"></i> Delete</button>' : ''}<button type="button" class="ok" data-save ${klaes ? 'disabled' : ''}>OK</button>`, true);
      const mark = () => {
        p.querySelectorAll('[data-v]').forEach(tr => { tr.style.background = tr.dataset.v === cur ? '#dbeafe' : ''; });
        const del = p.querySelector('[data-delv]');
        if (del) del.disabled = isDefault(cur);
      };
      p.querySelectorAll('[data-v]').forEach(tr => tr.onclick = () => { cur = tr.dataset.v; mark(); });
      mark();
      p.querySelector('[data-cancel]').onclick = p.close;
      const reopen = () => { p.close(); dbGdbProps(n); };
      const nv = p.querySelector('[data-newv]');
      if (nv) nv.onclick = () => dbNewVersion(n, vs.map(key), isDefault(cur) ? 'sde.DEFAULT' : cur, reopen);
      const dv = p.querySelector('[data-delv]');
      if (dv) dv.onclick = () => {
        const q = flDialog('<i class="fas fa-trash" style="color:#b91c1c"></i> Delete version', `<p style="margin:0">Delete the version <b>${esc(cur)}</b> from ${esc(n.name)}? Edits made in it that were not posted are lost. Its parent and DEFAULT are not touched.</p>`,
          '<button type="button" data-cancel>Cancel</button><button type="button" class="ok danger" data-save>Delete</button>', true);
        q.querySelector('[data-cancel]').onclick = q.close;
        q.querySelector('[data-save]').onclick = async () => {
          try { await flFetch(`${GDBC_URL}/${n.c.id}/versions`, { method: 'DELETE', json: { version: cur } }); } catch (e) { q.err(e.message); return; }
          q.close(); if (String(n.c.version || '') === cur) { n.c.version = 'DEFAULT'; catState.db.delete(n.c.id); pvCache.clear(); }
          topMsg(`${cur}: version deleted.`); reopen();
        };
      };
      p.querySelector('[data-save]').onclick = async () => {
        const pick = isDefault(cur) ? 'DEFAULT' : cur;
        try { await flFetch(`${GDBC_URL}/${n.c.id}/version`, { method: 'PUT', json: { version: pick } }); } catch (e) { p.err(e.message); return; }
        p.close(); n.c.version = pick; catState.db.delete(n.c.id); pvCache.clear();
        topMsg(`${n.name}: now reads version ${pick}.`); drawPane();
      };
    }
    // Reconcile / Post on an ArcGIS connection (KLAES's own, 2026-11-27): what would change, each conflict settled
    // (Target is ArcGIS's default), then Reconcile (bring the target's changes in) or Reconcile and Post (Super Admin).
    async function dbReconcile(n) {
      let j;
      try { j = await flFetch(`${GDBC_URL}/${n.c.id}/reconcile`); } catch (e) { topMsg(e.message); return; }
      const cls = j.classes || [], nPost = cls.reduce((t, c) => t + c.post.length, 0), nPull = cls.reduce((t, c) => t + c.pull.length, 0), nCon = cls.reduce((t, c) => t + c.conflicts.length, 0);
      const chg = x => ({ added: 'added', deleted: 'deleted', changed: 'changed' }[x] || x);
      const p = flDialog('<i class="fas fa-code-merge" style="color:#1d4ed8"></i> Reconcile / Post',
        `<p style="margin:0">Version <b>${esc(j.version)}</b> with target <b>${esc(j.target)}</b></p>
         <table class="spc-fl-t"><thead><tr><th>Feature class</th><th>To post</th><th>To bring in</th><th>Conflicts</th></tr></thead>
           <tbody>${cls.length ? cls.map(c => `<tr><td>${esc(c.name)}</td><td>${c.post.length}</td><td>${c.pull.length}</td><td>${c.conflicts.length}</td></tr>`).join('') : '<tr><td colspan="4">No differences: the version and the target hold the same.</td></tr>'}</tbody></table>
         ${nCon ? `<p style="margin:6px 0 2px;font-weight:600">Conflicts: the same feature changed in both. Choose which to keep.</p>
           <div class="cw-pvtable" style="max-height:220px"><table class="spc-fl-t"><thead><tr><th>Class</th><th>ID</th><th>In version</th><th>In target</th><th>Fields</th><th>Keep</th></tr></thead><tbody>
           ${cls.flatMap(c => c.conflicts.map(x => `<tr><td>${esc(c.name)}</td><td>${x.id}</td><td>${chg(x.version)}</td><td>${chg(x.target)}</td><td>${esc((x.fields || []).join(', '))}</td>
             <td><select data-p="${esc(c.path)}" data-id="${x.id}" aria-label="Keep for ${x.id}" style="width:auto;padding:2px 4px"><option value="target">Target</option><option value="version">Version</option></select></td></tr>`)).join('')}
           </tbody></table></div>` : ''}
         ${(j.skipped || []).length ? `<p class="spc-fl-note" style="margin:0">Not reconciled (view-only classes, e.g. the parcel fabric): ${esc(j.skipped.map(x => `${x.name} (${x.version_changes} in the version, ${x.target_changes} in the target)`).join('; '))}.</p>` : ''}
         <p class="spc-fl-note" style="margin:0"><b>Reconcile</b> brings the target's changes into your version. <b>Reconcile and Post</b> then sends your version's changes to ${esc(j.target)}${/DEFAULT$/i.test(j.target) ? ', where everyone sees them' : ''}${j.can_post ? '' : ' (Super Admin only)'}.</p>`,
        `<button type="button" data-cancel>Cancel</button><button type="button" data-rec ${nPull + nCon ? '' : 'disabled'}>Reconcile</button><button type="button" class="ok" data-post ${j.can_post && (nPost + nPull + nCon) ? '' : 'disabled'}>Reconcile and Post</button>`, true);
      p.querySelector('[data-cancel]').onclick = p.close;
      const go = async (post, b) => {
        const resolve = {};
        p.querySelectorAll('select[data-p]').forEach(i => { (resolve[i.dataset.p] = resolve[i.dataset.p] || {})[i.dataset.id] = i.value; });
        b.disabled = true;
        try {
          const r = await flFetch(`${GDBC_URL}/${n.c.id}/reconcile`, { method: 'POST', json: { post, resolve } });
          p.close(); pvCache.clear();
          for (const l of LYR.filter(x => x.db && x.db.n.c.id === n.c.id)) { try { if (l.live) await dbLiveRefresh(); else { const fc = await catRead(l.db.n); l.fc = { ...l.fc, features: fc.features.filter(f => f && f.geometry) }; map.getSource(l.id).setData(l.fc); } } catch (e) { /* the message below still says what was done */ } }
          topMsg(`${r.version}: ${r.reconciled} change(s) brought in from ${r.target}${post ? `, ${r.posted} posted to ${r.target}` : r.still_to_post ? `; ${r.still_to_post} still to post` : ''}.`);
        } catch (e) { p.err(e.message); b.disabled = false; }
      };
      p.querySelector('[data-rec]').onclick = ev => go(false, ev.currentTarget);
      p.querySelector('[data-post]').onclick = ev => go(true, ev.currentTarget);
    }
    // New Feature Dataset / Feature Class inside an ArcGIS geodatabase, made by KLAES (2026-11-27): a dataset is a
    // KLAES grouping kept on the database; a class is a real spatial table there, edited directly (not versioned).
    const dbNewKlaesDataset = n => cwAsk('<i class="fas fa-folder-plus" style="color:#1d4ed8"></i> New Feature Dataset', 'Name (letters, digits and _):', '', async x => {
      if (!/^[A-Za-z][A-Za-z0-9_]{0,59}$/.test(x)) return 'Start with a letter; letters, digits and _ only.';
      try { await flFetch(`${GDBC_URL}/${n.c.id}/klaes-datasets`, { method: 'POST', json: { name: x } }); } catch (e) { return e.message; }
      catState.db.delete(n.c.id); await dbReload('dbc-' + n.c.id); topMsg(`Feature dataset ${x} made in ${n.c.name}.`);
    });
    async function dbNewKlaesClass(n, dataset) {
      let cat; try { cat = await dbCatalog(n.c); } catch (e) { topMsg(e.message); return; }
      const dss = (cat.items || []).filter(i => i.type === 'Feature Dataset' && i.klaes).map(i => i.name);
      const row = (f = {}) => `<tr data-fr><td><input type="text" data-fn maxlength="60" value="${esc(f.name || '')}" placeholder="e.g. PlotNo"></td>
        <td><select data-ft>${[['text', 'Text'], ['integer', 'Whole number'], ['double', 'Number (decimal)'], ['date', 'Date']].map(([v, t]) => `<option value="${v}" ${f.type === v ? 'selected' : ''}>${t}</option>`).join('')}</select></td>
        <td><input type="number" data-fl min="1" max="4000" value="${f.length || 255}" style="width:80px"></td><td><button type="button" data-fx aria-label="Remove field">&times;</button></td></tr>`;
      const p = flDialog('<i class="fas fa-table-cells" style="color:#1d4ed8"></i> New Feature Class',
        `<p class="spc-fl-note" style="margin:0">In <b>${esc(n.c.name)}</b>, in the coordinate system its feature classes use. Made by KLAES: edited directly, not versioned.</p>
         <label>Name<input type="text" data-n maxlength="60" placeholder="e.g. Survey_Plots"></label>
         <label>Shape type<select data-g><option>Polygon</option><option>Polyline</option><option>Point</option></select></label>
         <label>Feature dataset<select data-d><option value="">(none)</option>${dss.map(x => `<option ${x === dataset ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select></label>
         <p style="margin:6px 0 2px;font-weight:600">Fields <span class="spc-fl-note">(${SHOW_OID ? 'OBJECTID and Shape are' : 'Shape is'} added)</span></p>
         <div class="cw-pvtable" style="max-height:200px"><table class="spc-fl-t"><thead><tr><th>Name</th><th>Type</th><th>Length (text)</th><th></th></tr></thead><tbody data-fb>${row()}</tbody></table></div>
         <button type="button" data-fa style="align-self:flex-start"><i class="fas fa-plus"></i> Add field</button>`,
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Create</button>', true);
      const body = p.querySelector('[data-fb]');
      const wire = () => body.querySelectorAll('[data-fx]').forEach(b => b.onclick = () => b.closest('tr').remove());
      wire();
      p.querySelector('[data-fa]').onclick = () => { body.insertAdjacentHTML('beforeend', row()); wire(); };
      p.querySelector('[data-cancel]').onclick = p.close;
      p.querySelector('[data-save]').onclick = async ev => {
        const name = p.querySelector('[data-n]').value.trim();
        const fields = [...body.querySelectorAll('[data-fr]')].map(tr => ({ name: tr.querySelector('[data-fn]').value.trim(), type: tr.querySelector('[data-ft]').value, length: +tr.querySelector('[data-fl]').value || null })).filter(f => f.name);
        if (!/^[A-Za-z][A-Za-z0-9_]{0,59}$/.test(name)) { p.err('The name starts with a letter and has only letters, digits and _.'); return; }
        const bad = fields.find(f => !/^[A-Za-z][A-Za-z0-9_]{0,59}$/.test(f.name));
        if (bad) { p.err(`Field "${bad.name}": start with a letter; letters, digits and _ only.`); return; }
        ev.currentTarget.disabled = true;
        try {
          await flFetch(`${GDBC_URL}/${n.c.id}/klaes-classes`, { method: 'POST', json: { name, geometry: p.querySelector('[data-g]').value, dataset: p.querySelector('[data-d]').value || null, fields } });
          p.close(); catState.db.delete(n.c.id); await dbReload('dbc-' + n.c.id); topMsg(`Feature class ${name} made in ${n.c.name}: add it to the map to draw into it.`);
        } catch (e) { p.err(e.message); ev.currentTarget.disabled = false; }
      };
    }
    function dbDeleteKlaes(n) {
      const ds = n.kind === 'dbfds';
      const q = flDialog('<i class="fas fa-trash" style="color:#b91c1c"></i> Delete', `<p style="margin:0">Delete the ${ds ? 'feature dataset' : 'feature class'} <b>${esc(n.item.name)}</b> from ${esc(n.c.name)}?${ds ? '' : ' Its table and every feature in it go for good.'}</p>`,
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok danger" data-save>Delete</button>', true);
      q.querySelector('[data-cancel]').onclick = q.close;
      q.querySelector('[data-save]').onclick = async () => {
        try { await flFetch(`${GDBC_URL}/${n.c.id}/${ds ? 'klaes-datasets' : 'klaes-classes'}`, { method: 'DELETE', json: ds ? { name: n.item.name } : { path: n.item.path } }); } catch (e) { q.err(e.message); return; }
        q.close(); catState.db.delete(n.c.id); await dbReload('dbc-' + n.c.id); topMsg(`${n.item.name}: deleted.`);
      };
    }
    // New Version in an ArcGIS geodatabase connection (sde.create_version), as ArcGIS's New Version dialog.
    function dbNewVersion(n, parents, parent, done) {
      const p = flDialog('<i class="fas fa-code-branch" style="color:#1d4ed8"></i> New Version',
        `<label>Name<input type="text" data-n maxlength="62" placeholder="e.g. MyEdits"></label>
         <label>Parent version<select data-p>${parents.map(x => `<option value="${esc(x)}" ${x === parent ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select></label>
         <label>Description<input type="text" data-d maxlength="128"></label>
         <fieldset style="border:0;padding:0;margin:0"><legend style="font-size:12px;font-weight:600">Permission</legend>
           ${['private', 'public', 'protected'].map(x => `<label style="display:inline-flex;align-items:center;gap:4px;margin-right:12px"><input type="radio" name="dbacc" value="${x}" ${x === 'public' ? 'checked' : ''}> ${x[0].toUpperCase() + x.slice(1)}</label>`).join('')}
         </fieldset>
         <p class="spc-fl-note" style="margin:0">Letters, digits and _ only, starting with a letter. The version belongs to the login this connection uses.</p>`,
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
      const i = p.querySelector('[data-n]'); i.focus();
      p.querySelector('[data-cancel]').onclick = p.close;
      p.querySelector('[data-save]').onclick = async () => {
        const name = i.value.trim();
        if (!/^[A-Za-z][A-Za-z0-9_]{0,61}$/.test(name)) { p.err('A version name starts with a letter and has only letters, digits and _.'); return; }
        try {
          const j = await flFetch(`${GDBC_URL}/${n.c.id}/versions`, { method: 'POST', json: { name, parent: p.querySelector('[data-p]').value, access: p.querySelector('input[name="dbacc"]:checked').value, description: p.querySelector('[data-d]').value.trim() } });
          p.close(); topMsg(`${j.version}: version created.`); done();
        } catch (e) { p.err(e.message); }
      };
    }
    async function dbProps(n) {
      const rows = [['Name', n.name], ['Type', n.type || '']];
      if (n.kind === 'dbc') {
        rows.push(['Instance', n.c.instance], ['Database', n.c.database], ['Authentication', n.c.auth === 'klaes' ? 'KLAES server login' : 'Database authentication: ' + (n.c.username || '')], ['Version', n.c.version || 'DEFAULT']);
        try { const cat = await dbCatalog(n.c); const its = cat.items || [], c = t => its.filter(i => i.type === t).length;
          rows.push(['Geodatabase', cat.info.kind === 'esri_sde' ? `Enterprise geodatabase (SDE) · ${cat.info.release || ''}` : 'SQL Server (not an enterprise geodatabase)'],
            ['Contents', `${c('Feature Dataset')} feature dataset(s), ${c('Feature Class')} feature class(es), ${c('Table')} table(s), ${its.filter(i => /Domain/.test(i.type)).length} domain(s)`],
            ['Registered as versioned', its.filter(i => i.versioned).length + ' item(s)']); }
        catch (e) { rows.push(['Connection', 'Could not connect: ' + e.message]); }
        rows.push(['Last connected', n.c.last_connected_at || '—'], ['Access', 'Read and write: versions, editing, Reconcile and Post']);
      }
      const p = flDialog(`<i class="fas fa-circle-info" style="color:#1d4ed8"></i> ${esc(n.name)} Properties`,
        n.kind === 'dbc' ? `<table class="spc-fl-t"><tbody>${rows.map(([k, x]) => `<tr><td style="width:170px"><b>${esc(k)}</b></td><td>${esc(x)}</td></tr>`).join('')}</tbody></table>` : catDescribe(n),
        '<button type="button" class="ok" data-cancel>Close</button>', true);
      p.querySelector('[data-cancel]').onclick = p.close;
    }
    const dbRename = n => cwAsk('<i class="fas fa-i-cursor" style="color:#1d4ed8"></i> Rename', 'Name shown in Database Connections:', n.name, async x => {
      if (!x) return 'Type a name.';
      try { await flFetch(`${GDBC_URL}/${n.c.id}`, { method: 'PUT', json: { name: x } }); } catch (e) { return e.message; }
      await dbReload('dbc-' + n.c.id); topMsg(`Connection renamed to ${x}.`);
    });
    const dbDelete = n => {
      const p = flDialog('<i class="fas fa-trash" style="color:#b91c1c"></i> Delete connection', `<p style="margin:0">Delete the connection <b>${esc(n.name)}</b>? Only the saved connection goes: the database itself is not touched.</p>`,
        '<button type="button" data-cancel>Cancel</button><button type="button" class="ok danger" data-save>Delete</button>', true);
      p.querySelector('[data-cancel]').onclick = p.close;
      p.querySelector('[data-save]').onclick = async () => {
        try { await flFetch(`${GDBC_URL}/${n.c.id}`, { method: 'DELETE' }); } catch (e) { p.err(e.message); return; }
        p.close(); catState.db.delete(n.c.id); [...catState.open].filter(id => id.startsWith('dbc-' + n.c.id)).forEach(id => catState.open.delete(id));
        await dbReload('dbconns'); topMsg(`${n.name}: connection deleted.`);
      };
    };
    const dbDisconnect = async n => { catState.db.delete(n.c.id); delete n.kids; [...catState.open].filter(id => id.startsWith('dbc-' + n.c.id)).forEach(id => catState.open.delete(id)); pvCache.clear(); await drawTree(); drawPane(); topMsg(`${n.name}: disconnected.`); };
    const LATER = 'versioning';
    function dbMenu(n, ev) {
      if (n.kind === 'dbconns') return showMenu([{ head: 'Database Connections' },
        { label: 'Add Database Connection…', icon: 'fa-plus', run: () => dbConnDialog(null) },
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) }], null, ev);
      if (n.kind === 'klaes') return showMenu([{ head: n.name },
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) },
        // The KLAES geodatabase is versioned (phase 2): its connection's version is the map's (Change Version).
        { label: 'Geodatabase Connection Properties…', icon: 'fa-code-branch', hint: verCur().full_name, run: () => verChangeDialog().catch(e => topMsg(e.message)) },
        { label: 'Administer Geodatabase…', icon: 'fa-screwdriver-wrench', run: () => verManager().catch(e => topMsg(e.message)) }, '-',
        // New / Import / Export on the KLAES geodatabase (2026-11-27, gaps left in phase 1).
        { head: 'New' },
        { label: 'Feature Dataset…', icon: 'fa-folder-open', run: () => gdbNewDataset() },
        { label: 'Feature Class…', icon: 'fa-table-cells', run: () => { d.close(); catNewClass(n); } },
        { label: 'Table…', icon: 'fa-table', run: () => { d.close(); flEditor(null, { type: 'table', storePreset: { st: 'server' } }); } },
        { head: 'Import' },
        { label: 'Feature Class (single)…', icon: 'fa-file-import', run: () => gdbImportDialog(false) },
        { label: 'Feature Class (multiple)…', icon: 'fa-file-import', run: () => gdbImportDialog(true) },
        { head: 'Export' },
        { label: 'To File Geodatabase…', icon: 'fa-database', run: () => gdbExportKlaes() },
        { head: 'Distributed Geodatabase' },
        { label: 'Create Replica…', icon: 'fa-clone', run: () => repCreateDialog() },
        { label: 'Synchronize Changes…', icon: 'fa-cloud-arrow-up', run: () => repSyncDialog() },
        { label: 'Manage Replicas…', icon: 'fa-boxes-stacked', run: () => repManager() }], null, ev);
      if (n.kind === 'fl') {
        const l = n.l, can = VER.sa && !l.local && !l.portal, own = !l.local && !l.portal && l.can_manage;
        return showMenu([{ head: flName(l) }, { head: 'Manage' },
          { label: 'Register As Versioned…', icon: 'fa-code-branch', disabled: !can || l.versioned || !!l.plotting_role, hint: !VER.sa ? 'Super Admin' : l.plotting_role ? 'register its plotting layer' : l.versioned ? 'registered' : '', run: () => verRegister(l, true) },
          { label: 'Unregister As Versioned', icon: 'fa-link-slash', disabled: !can || !l.versioned || !!l.plotting_role, run: () => verRegister(l, false) },
          { label: l.editor_tracking ? 'Disable Editor Tracking' : 'Enable Editor Tracking…', icon: 'fa-user-clock', disabled: !own || !!l.plotting_role, hint: l.plotting_role ? 'on its plotting layer' : own ? '' : 'its maker or a Super Admin', run: () => gdbTracking(l, !l.editor_tracking) },
          { label: 'Privileges…', icon: 'fa-user-lock', disabled: !!(l.local || l.portal), hint: l.restricted ? 'restricted' : '', run: () => gdbPrivileges(l) }, '-',
          { head: 'Export' },
          { label: 'To File Geodatabase…', icon: 'fa-database', run: () => gdbExportLayer(l, 'gdb').catch(e => topMsg(e.message)) },
          { label: 'To Shapefile…', icon: 'fa-file-lines', run: () => gdbExportLayer(l, 'shp').catch(e => topMsg(e.message)) }], null, ev);
      }
      if (n.kind === 'plt') {
        const pl = n.p, can = VER.sa && !pl.portal;
        return showMenu([{ head: pl.alias || pl.name }, { head: 'Manage' },
          { label: 'Register As Versioned…', icon: 'fa-code-branch', disabled: !can || pl.versioned, hint: !VER.sa ? 'Super Admin' : pl.versioned ? 'registered' : 'with its Points, Lines and Polygon', run: () => verRegister(pl, true) },
          { label: 'Unregister As Versioned', icon: 'fa-link-slash', disabled: !can || !pl.versioned, run: () => verRegister(pl, false) },
          { label: pl.editor_tracking ? 'Disable Editor Tracking' : 'Enable Editor Tracking…', icon: 'fa-user-clock', disabled: !pl.can_manage, run: () => gdbTracking(pl, !pl.editor_tracking) },
          { label: 'Privileges…', icon: 'fa-user-lock', hint: pl.restricted ? 'restricted' : '', run: () => gdbPrivileges(pl) }], null, ev);
      }
      // Kunle 2026-11-29 (recordings 143-144): the version items open from one "Version Manager ▸", the new items from
      // one "New ▸", and Delete sits at the bottom.
      if (n.kind === 'dbc') return showMenu([{ head: n.name },
        { label: 'Rename…', icon: 'fa-i-cursor', hint: 'F2', run: () => dbRename(n) },
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) }, '-',
        // Read and write since 2026-11-27 (user: "let read and write, there should be version"): versions are made and
        // deleted here with ArcGIS's own functions. New datasets / classes, Register, Reconcile and Post have no SQL
        // route in ArcGIS, so they stay in ArcGIS.
        { label: 'Version Manager', icon: 'fa-code-branch', hint: '▸ ' + (n.c.version && !/^(sde\.)?DEFAULT$/i.test(n.c.version) ? n.c.version : 'DEFAULT'), ...subMenu([{ head: 'Version Manager' },
          { label: 'Version Manager…', icon: 'fa-code-branch', hint: n.c.version && !/^(sde\.)?DEFAULT$/i.test(n.c.version) ? 'reading ' + n.c.version : 'reading DEFAULT', run: () => dbGdbProps(n) },
          { label: 'Create Version…', icon: 'fa-plus', run: async () => { try { const j = await flFetch(`${GDBC_URL}/${n.c.id}/versions`); if (j.kind !== 'esri_sde') { topMsg('Not an enterprise geodatabase: it has no versions.'); return; } dbNewVersion(n, j.versions.map(r => r.full_name || r.name), 'sde.DEFAULT', () => dbGdbProps(n)); } catch (e) { topMsg(e.message); } } },
          { label: 'Reconcile / Post…', icon: 'fa-code-merge', disabled: !n.c.version || /^(sde\.)?DEFAULT$/i.test(n.c.version), hint: !n.c.version || /^(sde\.)?DEFAULT$/i.test(n.c.version) ? 'choose a version first' : n.c.version + ' with its parent', run: () => dbReconcile(n) }]) },
        { label: 'New', icon: 'fa-plus', hint: '▸', ...subMenu([{ head: 'New' },
          { label: 'Feature Dataset…', icon: 'fa-folder-open', run: () => dbNewKlaesDataset(n) },
          { label: 'Feature Class…', icon: 'fa-table-cells', run: () => dbNewKlaesClass(n, null) }]) },
        { label: 'Administer Geodatabase…', icon: 'fa-screwdriver-wrench', run: () => arcAdmin(n).catch(e => topMsg(e.message)) }, '-',
        { label: 'Connect', icon: 'fa-plug', disabled: catState.db.has(n.c.id), run: async () => { catState.open.add(n.id); await drawTree(); drawPane(); } },
        { label: 'Disconnect', icon: 'fa-link-slash', disabled: !catState.db.has(n.c.id), run: () => dbDisconnect(n) },
        { label: 'Connection Properties…', icon: 'fa-sliders', run: () => dbConnDialog(n.c) },
        { label: 'Geodatabase Connection Properties…', icon: 'fa-code-branch', run: () => dbGdbProps(n) }, '-',
        { label: 'Properties…', icon: 'fa-circle-info', run: () => dbProps(n) }, '-',
        { label: 'Delete', icon: 'fa-trash', danger: true, run: () => dbDelete(n) }], null, ev);
      return showMenu([{ head: dbShort(n.name) },
        ...(n.kind === 'dbclass' ? [{ label: 'Add to map', icon: 'fa-plus', run: async () => { try { await catAddToMap(n); } catch (e) { topMsg(e.message); } } }] : []),
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) }, '-',
        ...(n.kind === 'dbclass' ? srcExportItems(n) : []),
        ...(n.kind === 'dbfds' && n.item.klaes ? [{ head: 'New' }, { label: 'Feature Class…', icon: 'fa-table-cells', run: () => dbNewKlaesClass(n, n.item.name) }] : []),
        { head: 'Manage' }, dbRegisteredItem(n),
        ...(n.item && n.item.klaes ? [{ label: 'Delete', icon: 'fa-trash-can', danger: true, hint: n.kind === 'dbfds' ? 'only when empty' : 'the table and its features', run: () => dbDeleteKlaes(n) }] : []), '-',
        { label: 'Properties…', icon: 'fa-circle-info', run: () => dbProps(n) }], null, ev);
    }
    // Register As Versioned on an ArcGIS class, table or feature dataset: ArcGIS registers a feature dataset as a
    // whole (every class in it together), so the item says whether it is registered and, inside a dataset, that it
    // went with its dataset. Registering is done in ArcGIS.
    function dbRegisteredItem(n) {
      const cat = catState.dbDone.get(n.c && n.c.id), its = (cat && cat.items) || [];
      if (n.kind === 'dbfds' && !(n.item && n.item.klaes)) {
        const kids = its.filter(i => i.dataset === n.item.name && i.type === 'Feature Class'), reg = kids.filter(i => i.versioned).length;
        if (kids.length && reg === kids.length) return { label: 'Registered As Versioned', icon: 'fa-circle-check', hint: `all ${kids.length} classes`, run: () => topMsg(`${dbShort(n.item.name)}: all ${kids.length} feature classes registered as versioned, together.`) };
        const txt = !kids.length ? 'no feature classes' : reg ? `${reg} of ${kids.length} classes registered` : 'none of its classes';
        return { label: reg ? 'Partly Registered As Versioned' : 'Not Registered As Versioned', icon: 'fa-circle-minus', hint: txt, run: () => topMsg(`${dbShort(n.item.name)}: ${txt}.`) };
      }
      const it = n.item || {};
      if (it.klaes) return { label: 'Not Registered As Versioned', icon: 'fa-circle-minus', hint: n.kind === 'dbfds' ? 'a KLAES feature dataset' : 'made in KLAES: edited directly', run: () => topMsg(`${it.name}: made in KLAES, edited directly (not versioned).`) };
      if (it.versioned) return { label: 'Registered As Versioned', icon: 'fa-circle-check', hint: it.dataset ? 'with its feature dataset' : 'registered', run: () => topMsg(`${dbShort(it.name)}: registered as versioned${it.dataset ? ' with its feature dataset ' + dbShort(it.dataset) : ''}.`) };
      const book = /_(Jobs|JobObjects|IDSequencer)$/i.test(dbShort(it.name || ''));
      return { label: 'Not Registered As Versioned', icon: 'fa-circle-minus', hint: book ? 'parcel fabric bookkeeping table: never versioned' : 'not versioned',
        run: () => topMsg(`${dbShort(it.name || n.name)}: not registered as versioned${book ? ' (a parcel fabric bookkeeping table, never versioned)' : ''}.`) };
    }
    // Right-click menu on the tree (user, 2026-11-26, ArcCatalog's): Folder Connections, a connected folder, a sub-folder.
    function cwMenu(n, ev) {
      if (n.kind === 'folders') return showMenu([
        { label: 'Connect To Folder…', icon: 'fa-folder-plus', disabled: !flCanPick(), run: cwConnect },
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) }], null, ev);
      const conn = n.conn !== undefined, canW = flCanPick();
      showMenu([
        { head: n.name },
        ...(conn ? [{ label: 'Disconnect Folder', icon: 'fa-link-slash', run: () => cwDisconnect(n) }, { label: 'Rename…', icon: 'fa-i-cursor', hint: 'F2', run: () => cwRename(n) }] : []),
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) }, '-',
        { label: 'New Folder…', icon: 'fa-folder-plus', disabled: !canW, run: () => cwNewFolder(n) },
        { label: 'New File Geodatabase…', icon: 'fa-database', disabled: !canW, run: () => cwNewGdb(n) },
        { label: 'New Shapefile…', icon: 'fa-file-lines', disabled: !canW, run: () => { d.close(); catNewClass(n); } }, '-',
        { label: 'Properties…', icon: 'fa-circle-info', run: () => cwProps(n) }], null, ev);
    }
    tree.addEventListener('contextmenu', ev => {
      const r = ev.target.closest('[data-cw]'), n = r && byId.get(r.dataset.cw);
      if (n && (n.kind === 'dbadd')) { ev.preventDefault(); return; }
      if (n && (['dbconns', 'dbc', 'dbfds', 'dbdoms', ...DB_DATA].includes(n.kind) || ((n.kind === 'klaes' || (n.kind === 'fl' && !n.l.local) || (n.kind === 'plt' && n.p && !n.p.local)) && GDBC_URL))) { ev.preventDefault(); pick(n.id); dbMenu(n, ev); return; }
      // A file geodatabase class, shapefile or file on the computer: Export it (into KLAES, or to a .gdb / .shp).
      if (n && ['gdbclass', 'shp', 'file'].includes(n.kind) && GDBC_URL) { ev.preventDefault(); pick(n.id); showMenu([{ head: n.name },
        { label: 'Add to map', icon: 'fa-plus', run: async () => { try { await catAddToMap(n); } catch (e) { topMsg(e.message); } } }, '-', ...srcExportItems(n)], null, ev); return; }
      if (n && ['folders', 'folder'].includes(n.kind)) { ev.preventDefault(); pick(n.id); cwMenu(n, ev); return; }
      // Every other item (Kano GIS, Layers on this computer, a KLAES or file geodatabase and its datasets, Domains,
      // a layer kept on this computer) gets the menu ArcCatalog gives every node (user, 2026-11-27: right-click did
      // nothing on them): Add to map where it can go on the map, New Feature Class where one can be made, Refresh,
      // Properties.
      if (!n || n.kind === 'dbadd') return;
      ev.preventDefault(); pick(n.id);
      const addable = ['fl', 'plt', 'gisl', 'gdbclass', 'shp', 'file'].includes(n.kind);
      const canNew = ['sgdb', 'sfds', 'gdb', 'fds'].includes(n.kind) && (n.kind.startsWith('s') || flCanPick());
      showMenu([{ head: n.name },
        ...(n.kind === 'gdb' && GDBC_URL ? [{ label: 'Import to KLAES Server…', icon: 'fa-file-import', hint: 'every feature class in it, in one geodatabase', run: () => gdbImportAll(n) }, '-'] : []),
        ...(addable ? [{ label: 'Add to map', icon: 'fa-plus', run: async () => { try { await catAddToMap(n); } catch (e) { topMsg(e.message); } } }] : []),
        ...(canNew && !['sgdb', 'sfds'].includes(n.kind) ? [{ label: 'New Feature Class…', icon: 'fa-table-cells', run: () => { d.close(); catNewClass(n); } }] : []),
        ...(n.kind === 'sgdb' ? [
          { label: 'New', icon: 'fa-plus', hint: '▸', ...subMenu([{ head: 'New' },
            { label: 'Feature Dataset…', icon: 'fa-folder-open', hint: 'a group of layers', run: () => gdbNewDataset(n.g) },
            { label: 'Feature Class…', icon: 'fa-table-cells', hint: 'a layer', run: () => { d.close(); catNewClass(n); } },
            { label: 'Table…', icon: 'fa-table', run: () => { d.close(); flEditor(null, { type: 'table', storePreset: { st: 'srvgdb', sg: n.g } }); } }]) },
          ...(GV_URL ? [{ label: 'Version Manager', icon: 'fa-code-branch', hint: '▸ ' + verCur().full_name, ...subMenu([{ head: 'Version Manager' },
            { label: 'Version Manager…', icon: 'fa-code-branch', run: () => verManager().catch(e => topMsg(e.message)) },
            { label: 'Create Version…', icon: 'fa-plus', run: () => verNewDialog() },
            { label: 'Change Version…', icon: 'fa-right-left', hint: verCur().full_name, run: () => verChangeDialog().catch(e => topMsg(e.message)) }]) }] : []), '-'] : []),
        ...(n.kind === 'sfds' ? srvDatasetItems(n, () => d.close()) : []),
        { label: 'Refresh', icon: 'fa-rotate', hint: 'F5', run: () => cwRefresh(n) }, '-',
        { label: 'Properties…', icon: 'fa-circle-info', run: () => dbProps(n) }], null, ev);
    });
    // F5 / F2 on the selected node, as ArcCatalog.
    d.addEventListener('keydown', ev => {
      const n = byId.get(catState.sel); if (!n || ev.target.closest('input, textarea, select')) return;
      if (ev.key === 'F5') { ev.preventDefault(); cwRefresh(n); }
      else if (ev.key === 'F2' && n.conn !== undefined) { ev.preventDefault(); cwRename(n); }
      else if (ev.key === 'F2' && n.kind === 'dbc') { ev.preventDefault(); dbRename(n); }
    });
    // Add to map (2026-11-27: "I click on it but I don't see any progress"): a spinner while the shapes are read (a big
    // database class takes a while), then what was added; the map zooms to it.
    d.querySelector('[data-cw-add]').onclick = async ev => {
      const b = ev.currentTarget, n = byId.get(catState.sel), st = d.querySelector('[data-cw-status]'); if (!n) return;
      const was = b.innerHTML, cnt = n.item && n.item.count != null ? Number(n.item.count) : null;
      b.disabled = true; b.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Adding…';
      st.className = 'cw-status'; st.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Reading ${esc(dbShort ? dbShort(n.name) : n.name)}${cnt ? ` (${cnt.toLocaleString()} record${cnt === 1 ? '' : 's'}${cnt > 20000 ? ': the first 20,000 are sent' : ''})` : ''}…`;
      try {
        await catAddToMap(n);
        const msg = ($('topMsg') || {}).textContent || `${n.name}: added to the map.`;
        st.className = 'cw-status ok'; st.innerHTML = `<i class="fas fa-circle-check"></i> ${esc(msg)}${d.classList.contains('dock') ? '' : ' Close or dock the Catalog to see it.'}`;
      } catch (e) { st.className = 'cw-status err'; st.innerHTML = `<i class="fas fa-triangle-exclamation"></i> ${esc(e.message)}`; topMsg(e.message); }
      b.innerHTML = was; b.disabled = false;
    };
    d.querySelector('[data-cw-new]').onclick = () => { const n = byId.get(catState.sel); if (n) { d.close(); catNewClass(n); } };
    d.querySelector('[data-cw-dl]').onclick = async ev => { const b = ev.currentTarget, n = byId.get(catState.sel); if (!n || n.kind !== 'sgdb') return;
      b.disabled = true; try { await flSrvGdbDownload(n.g); } catch (e) { topMsg('The geodatabase was not downloaded: ' + e.message); } b.disabled = false; };
    await drawTree(); drawPane();
  }
  /* ---------- Versioning (Kunle, 2026-11-27, Recordings 107 / 112 and the ArcMap Versioning toolbar; plan
   | docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 2). Layers registered as versioned show as the chosen version sees
   | them and are edited only in a version: everyone works in their own version (DEFAULT is protected), Reconcile pulls
   | the parent's changes in (a feature changed on both sides is a conflict), Post (Super Admin) pushes them up.
   | The chosen version is kept per browser. ---------- */
  // The portal (2026-11-27) has versioning without Database Connections: its own base URL.
  const GV_URL = GDBC_URL ? GDBC_URL.replace(/\/connections$/, '') : (FL_PORTAL && root.dataset.gdbVer) || '';
  const VER_KEY = 'spc-gdb-version';
  const VER = { id: 1, list: [], registered: [], sa: false, hist: null };
  const verCur = () => VER.hist ? { id: 1, full_name: VER.hist.label, is_default: true, parent_id: null, historical: true }
    : VER.list.find(v => v.id === VER.id) || { id: 1, full_name: 'KLAES.DEFAULT', is_default: true, parent_id: null };
  const verName = id => (VER.list.find(v => v.id === id) || {}).full_name || ('#' + id);
  const flById = id => (typeof FL !== 'undefined' ? FL.find(l => String(l.id) === String(id) && !l.local) : null);
  const reEsc = s => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  // Edits of a versioned layer go to the chosen version (the same forms and buttons as always).
  window.__spcVerRewrite = (url, opts) => {
    if (!GV_URL || !FL_URL) return url;
    const method = String(opts.method || 'GET').toUpperCase(), base = FL_URL.replace(/\/feature-layers$/, '');
    // A historical version (2026-11-27): DEFAULT as at a moment, read only.
    if (VER.hist) {
      if (method === 'GET' && url === FL_URL) return FL_URL + (VER.hist.marker ? '?historical=' + VER.hist.marker : '?moment=' + encodeURIComponent(VER.hist.moment));
      const hit = method !== 'GET' && (url.match(new RegExp('^' + reEsc(FL_URL) + '/(\\d+)/(features|plot|features/bulk)$')) || []);
      const lid = hit[1], v = lid && (flById(lid) || (typeof FLP !== 'undefined' ? FLP.find(x => String(x.id) === lid) : null));
      if ((v && v.versioned) || (method !== 'GET' && /\/layer-features\/-?\d+$/.test(url) && (typeof FL !== 'undefined' ? FL : []).some(x => x.versioned && (x.features?.features || []).some(f => url.endsWith('/layer-features/' + f.properties._fid)))))
        throw new Error(`${VER.hist.label} is read only: Change Version to a transactional version to edit.`);
      return url;
    }
    if (VER.id === 1) return url;
    if (method === 'GET' && url === FL_URL) return FL_URL + '?version=' + VER.id;
    let m = url.match(new RegExp('^' + reEsc(FL_URL) + '/(\\d+)/features$'));
    if (m && method === 'POST' && flById(m[1])?.versioned) return `${GV_URL}/versions/${VER.id}/layers/${m[1]}/features`;
    // Field Calculator / Calculate Geometry on a versioned layer: into the version (phase 3).
    m = url.match(new RegExp('^' + reEsc(FL_URL) + '/(\\d+)/features/bulk$'));
    if (m && flById(m[1])?.versioned) return `${GV_URL}/versions/${VER.id}/layers/${m[1]}/features/bulk`;
    // Plot into a versioned plotting layer: the server puts it in this version.
    if (/\/plot$/.test(url) && opts.json) { opts.json.version = VER.id; return url; }
    m = url.match(new RegExp('^' + reEsc(base) + '/layer-features/(-?\\d+)$'));
    if (m) {
      const l = (typeof FL !== 'undefined' ? FL : []).find(x => !x.local && x.versioned && (x.features?.features || []).some(f => String(f.properties._fid) === m[1]));
      if (l) {
        if (opts.json) opts.json.layer = l.id; else if (opts.body instanceof FormData) opts.body.append('layer', l.id);
        return `${GV_URL}/versions/${VER.id}/features/${m[1]}`;
      }
    }
    return url;
  };
  async function verLoad() {
    const j = await flFetch(GV_URL + '/versions');
    VER.list = j.versions || []; VER.registered = j.registered || []; VER.sa = !!j.super_admin; VER.mode = j.create_mode || 'anyone';
    if (!VER.list.some(v => v.id === VER.id)) VER.id = 1;
    verUi();
  }
  function verUi() {
    const c = verCur(), lab = $('verCur');
    if (lab) { lab.textContent = c.full_name; lab.title = `The versioned layers show ${c.full_name}${c.historical ? ' (a historical version: read only)' : c.is_default ? ' (protected: Change Version to edit them)' : ''}`; }
    if (!GIS_ADMIN) { if (lab) lab.title = c.is_default ? 'The versioned layers show DEFAULT (read only). A Super Admin makes a version for you to edit them.' : `You work in ${c.full_name}, made for you by a Super Admin, who reconciles and posts it.`; return; }
    const dflt = !!c.is_default;
    if ($('verReconcile')) $('verReconcile').disabled = dflt;
    if ($('verPost')) { $('verPost').disabled = dflt || !VER.sa; $('verPost').title = VER.sa ? 'Post: push this version\'s changes into its parent (reconcile first)' : 'Post: only a Super Admin posts (decision 3)'; }
    if ($('verConflicts')) $('verConflicts').disabled = dflt;
    if ($('verChanges')) $('verChanges').disabled = dflt;
  }
  // Read the versioned layers again as the chosen version sees them (Refresh, Change Version, after Reconcile / Post).
  async function verReload(quiet) {
    if (!FL_URL) return;
    try {
      const j = await flFetch(FL_URL);
      (j.layers || []).forEach(n => { const l = flById(n.id); if (!l) return; const was = !!l.versioned; l.versioned = !!n.versioned;
        if (n.versioned || was) { l.features = n.features; flRefreshLayer(l); } });
      if (!quiet) topMsg(`Versioned layers: ${verCur().full_name}.`);
    } catch (e) { topMsg('The versioned layers could not be read: ' + e.message); }
  }
  async function verSet(id) {
    VER.id = id; VER.hist = null; try { localStorage.setItem(VER_KEY, String(id)); } catch (_) { /* private window */ }
    verUi(); srvGdbGroupsRename(); renderToc(); await verReload(true);
    topMsg(`Change Version: ${verCur().full_name}${verCur().is_default ? ' (protected: versioned layers cannot be edited here)' : ''}.`);
  }
  const verRows = (list, cur) => list.map(v => `<tr data-v="${v.id}" style="cursor:pointer${v.id === cur ? ';background:#dbeafe' : ''}"><td>${esc(v.name)}</td><td>${esc(v.owner)}</td><td>${esc(v.access)}</td><td>${esc(v.parent_id ? verName(v.parent_id) : '')}</td><td>${esc(String(v.modified || '').slice(0, 16))}</td></tr>`).join('');
  async function verChangeDialog() {
    await verLoad();
    let pick = VER.id, kind = VER.hist ? 'hist' : 'tx', hm = VER.hist && VER.hist.marker ? VER.hist.marker : null, markers = [];
    try { markers = (await flFetch(GV_URL + '/historical')).markers || []; } catch (_) { /* before the tables exist */ }
    const now = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    const p = flDialog('<i class="fas fa-right-left" style="color:#1d4ed8"></i> Change Version',
      `<div class="spc-fl-tabs" role="tablist"><button type="button" data-k="tx">Transactional</button><button type="button" data-k="hist">Historical</button></div>
       <div data-tx><p class="spc-fl-note" style="margin:0 0 6px">Choose the version the versioned layers show. You edit them in your own version; DEFAULT is protected.</p>
       <div class="cw-pvtable" style="max-height:300px"><table class="spc-fl-t"><thead><tr><th>Name</th><th>Owner</th><th>Access</th><th>Parent</th><th>Modified</th></tr></thead><tbody data-rows>${verRows(VER.list, pick)}</tbody></table></div></div>
       <div data-hist hidden><p class="spc-fl-note" style="margin:0 0 6px">A historical version is DEFAULT as it stood at a moment: read only. Its history begins when a layer was registered as versioned (and Compress keeps only what the markers need).</p>
         <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="radio" name="vhk" value="m" ${VER.hist && !VER.hist.marker ? '' : 'checked'}> Historical marker</label>
         <div class="cw-pvtable" style="max-height:200px"><table class="spc-fl-t"><thead><tr><th>Name</th><th>Moment</th><th>Made by</th></tr></thead><tbody data-hrows></tbody></table></div>
         <label style="display:flex;align-items:center;gap:6px;font-weight:500;margin-top:6px"><input type="radio" name="vhk" value="d" ${VER.hist && !VER.hist.marker ? 'checked' : ''}> Historical date and time</label>
         <input type="datetime-local" data-moment max="${now}" value="${esc(VER.hist && VER.hist.moment ? String(VER.hist.moment).replace(' ', 'T').slice(0, 16) : now)}" style="border:1.5px solid #d1d5db;border-radius:7px;padding:6px 8px"></div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>');
    const draw = () => {
      p.querySelectorAll('[data-k]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.k === kind)));
      p.querySelector('[data-tx]').hidden = kind !== 'tx'; p.querySelector('[data-hist]').hidden = kind !== 'hist';
      p.querySelector('[data-rows]').innerHTML = verRows(VER.list, pick); p.querySelectorAll('[data-v]').forEach(tr => { tr.onclick = () => { pick = +tr.dataset.v; draw(); }; tr.ondblclick = () => { pick = +tr.dataset.v; ok(); }; });
      p.querySelector('[data-hrows]').innerHTML = markers.map(m => `<tr data-m="${m.id}" style="cursor:pointer${m.id === hm ? ';background:#dbeafe' : ''}"><td>${esc(m.name)}</td><td>${esc(String(m.moment).slice(0, 16))}</td><td>${esc(m.by || '')}</td></tr>`).join('') || '<tr><td colspan="3">No historical markers yet (a Super Admin makes them in the Version Manager).</td></tr>';
      p.querySelectorAll('[data-m]').forEach(tr => tr.onclick = () => { hm = +tr.dataset.m; p.querySelector('[name=vhk][value=m]').checked = true; draw(); });
    };
    const ok = async () => {
      if (kind === 'tx') { p.close(); await verSet(pick); return; }
      const byMarker = p.querySelector('[name=vhk]:checked').value === 'm';
      if (byMarker && !hm) { p.err('Choose a historical marker, or a date and time.'); return; }
      const m = markers.find(x => x.id === hm), mo = p.querySelector('[data-moment]').value;
      if (!byMarker && !mo) { p.err('Type the date and time.'); return; }
      VER.hist = byMarker ? { marker: hm, label: 'Historical: ' + m.name } : { moment: mo.replace('T', ' ') + ':00', label: 'Historical: ' + mo.replace('T', ' ') };
      p.close(); verUi(); await verReload(true);
      topMsg(`Change Version: ${VER.hist.label} (DEFAULT as it stood then, read only).`);
    };
    p.querySelectorAll('[data-k]').forEach(b => b.onclick = () => { kind = b.dataset.k; draw(); });
    draw();
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = ok;
  }
  async function verNewDialog(parentId) {
    parentId = parentId || VER.id;
    // Configurable Entries > Survey Versions (2026-11-27): who may create versions. A Super Admin is never limited.
    if (VER.mode === 'super_admin' && !VER.sa) { topMsg('Only a Super Admin creates versions (Configurable Entries > Survey Versions).'); return; }
    const perPlan = VER.mode === 'per_plan', planHere = /^\d+$/.test(root.dataset.flPlan || '') ? root.dataset.flPlan : '';   // the plan this map is open on
    const p = flDialog('<i class="fas fa-code-branch" style="color:#1d4ed8"></i> Create New Version',
      `<p class="spc-fl-note" style="margin:0">A child of <b>${esc(verName(parentId))}</b>: identical to it when made.</p>
       ${VER.mode === 'per_person' && !VER.sa ? '<p class="spc-fl-note" style="margin:0">One version per person: you can hold one version at a time.</p>' : ''}
       ${perPlan ? `<label>Survey plan${VER.sa ? ' (optional for a Super Admin)' : ''}<input type="text" data-plan maxlength="40" placeholder="e.g. SPU-2026-0005" value="${planHere ? '#' + planHere : ''}"></label>
       <p class="spc-fl-note" style="margin:0">One version per survey plan: the version belongs to this plan. Leave the name empty to name it after the plan.</p>` : ''}
       ${VER.sa && !FL_PORTAL ? `<label>Version for<input type="text" data-for list="spc-verFor" autocomplete="off" placeholder="Me (type a name, username or email for someone else)"><datalist id="spc-verFor"></datalist></label>
       <p class="spc-fl-note" style="margin:0" data-for-note>The version is theirs: their map opens in it and their edits go into it. You reconcile and post it.</p>` : ''}
       <label>Name<input type="text" data-n maxlength="64" placeholder="${perPlan ? 'e.g. SPU_2026_0005' : 'e.g. Kunle'}"></label>
       <label>Description<input type="text" data-d maxlength="255"></label>
       <fieldset style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;display:flex;gap:16px"><legend style="font-weight:700;font-size:13px;padding:0 4px">Permission</legend>
         ${['private', 'protected', 'public'].map(a => `<label style="display:flex;align-items:center;gap:5px;font-weight:500"><input type="radio" name="vacc" value="${a}" ${a === 'private' ? 'checked' : ''}> ${a[0].toUpperCase() + a.slice(1)}</label>`).join('')}</fieldset>
       <p class="spc-fl-note" style="margin:0">Private: only you see and edit it. Protected: everyone sees it, only you edit it. Public: everyone sees and edits it.</p>
       <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-ch checked> Change to the new version</label>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
    p.querySelector('[data-n]').focus();
    p.querySelector('[data-cancel]').onclick = p.close;
    // Version for: the people found as the Super Admin types (2 letters or more); "label (username)" picks one.
    const forEl = p.querySelector('[data-for]'), people = new Map();
    const forLabel = x => `${x.name}${x.username ? ' (' + x.username + ')' : ''}`;
    const forId = () => { const v = forEl ? forEl.value.trim() : ''; return v ? (people.get(v) || null) : 0; };   // 0 = me, null = not one of the list
    if (forEl) {
      const note = p.querySelector('[data-for-note]'); note.hidden = true;
      let seq = 0, tm = 0;
      forEl.oninput = () => {
        clearTimeout(tm);
        const q = forEl.value.trim(), picked = forId();
        note.hidden = !picked; if (picked) p.querySelector('[data-ch]').checked = false;
        if (q.length < 2 || picked) return;
        tm = setTimeout(async () => {
          const n = ++seq;
          try {
            const j = await flFetch(`${GV_URL}/versions/people?q=${encodeURIComponent(q)}`);
            if (n !== seq) return;
            p.querySelector('#spc-verFor').innerHTML = (j.people || []).map(x => { people.set(forLabel(x), x.id); return `<option value="${esc(forLabel(x))}">${esc(x.email || '')}</option>`; }).join('');
          } catch (_) { /* the list stays as it was */ }
        }, 250);
      };
    }
    p.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget; b.disabled = true;
      try {
        const pl = perPlan ? p.querySelector('[data-plan]').value.trim().replace(/^#/, '') : '';
        if (perPlan && !pl && !VER.sa) { p.err('Type the survey plan (SPU-…).'); b.disabled = false; return; }
        const who = forId();
        if (who === null) { p.err('Version for: choose a person from the list, or leave it empty for yourself.'); b.disabled = false; return; }
        const j = await flFetch(GV_URL + '/versions', { method: 'POST', json: { parent_id: parentId, name: p.querySelector('[data-n]').value.trim(), description: p.querySelector('[data-d]').value.trim(),
          access: p.querySelector('[name=vacc]:checked').value, ...(pl ? { plan: pl } : {}), ...(who ? { for_user: who } : {}) } });
        p.close(); await verLoad();
        topMsg(`${j.version.full_name}: version made${who ? ' for ' + forEl.value.trim() : ''} (child of ${verName(parentId)}).`);
        if (p.querySelector('[data-ch]').checked) await verSet(j.version.id);
      } catch (e) { p.err(e.message); b.disabled = false; }
    };
  }
  async function verReconcileDialog() {
    const c = verCur(); if (c.is_default) return;
    const p = flDialog('<i class="fas fa-code-merge" style="color:#1d4ed8"></i> Reconcile',
      `<p style="margin:0">Pull the changes made in <b>${esc(verName(c.parent_id))}</b> (the target version) into <b>${esc(c.full_name)}</b>.</p>
       <label>Target Version<input type="text" value="${esc(verName(c.parent_id))}" readonly></label>
       <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-abort> Abort if conflicts are detected</label>
       <fieldset style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;display:grid;gap:4px"><legend style="font-weight:700;font-size:13px;padding:0 4px">Conflict Definition</legend>
         <label style="display:flex;align-items:center;gap:5px;font-weight:500"><input type="radio" name="vdef" value="object" checked> By Object (by row)</label>
         <label style="display:flex;align-items:center;gap:5px;font-weight:500" title="A feature changed on both sides is a conflict only when both changed the same field (or both the shape)"><input type="radio" name="vdef" value="attribute"> By Attribute (by column)</label></fieldset>
       <fieldset style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;display:grid;gap:4px"><legend style="font-weight:700;font-size:13px;padding:0 4px">Conflict Resolution</legend>
         <label style="display:flex;align-items:center;gap:5px;font-weight:500"><input type="radio" name="vpol" value="target" checked> In favor of the Target Version</label>
         <label style="display:flex;align-items:center;gap:5px;font-weight:500"><input type="radio" name="vpol" value="edit"> In favor of the Edit Version</label></fieldset>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget; b.disabled = true;
      try {
        const j = await flFetch(`${GV_URL}/versions/${c.id}/reconcile`, { method: 'POST', json: { policy: p.querySelector('[name=vpol]:checked').value, abort: p.querySelector('[data-abort]').checked, definition: p.querySelector('[name=vdef]:checked').value } });
        p.close(); await verLoad(); await verReload(true);
        const n = (j.conflicts || []).length;
        if (j.aborted) topMsg(`Reconcile stopped: ${n} conflict(s) found and nothing was changed. Reconcile again without "Abort if conflicts are detected" to see them.`);
        else { topMsg(`Reconciled with ${verName(c.parent_id)}: ${j.pulled} change(s) from the target${j.merged ? `, ${j.merged} merged by attribute` : ''}${n ? `, ${n} conflict(s)` : ', no conflicts'}.`); if (n) verConflicts(); }
      } catch (e) { p.err(e.message); b.disabled = false; }
    };
  }
  function verPost() {
    const c = verCur(); if (c.is_default || !VER.sa) return;
    const p = flDialog('<i class="fas fa-upload" style="color:#1d4ed8"></i> Post', `<p style="margin:0">Post the changes in <b>${esc(c.full_name)}</b> into <b>${esc(verName(c.parent_id))}</b>?</p>
      <p class="spc-fl-note" style="margin:0">The version must be reconciled first, with nothing new on ${esc(verName(c.parent_id))} since.</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Post</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget; b.disabled = true;
      try { const j = await flFetch(`${GV_URL}/versions/${c.id}/post`, { method: 'POST' }); p.close(); await verLoad(); await verReload(true);
        topMsg(`Posted to ${verName(c.parent_id)}: ${j.inserted} added, ${j.updated} changed, ${j.deleted} deleted.`); }
      catch (e) { p.err(e.message); b.disabled = false; }
    };
  }
  function verZoom(g) {
    if (!g || !mapReady) return;
    const bb = new maplibregl.LngLatBounds(); let any = false;
    lyrParts(g, c => { bb.extend(c); any = true; }, () => {});
    if (any) map.fitBounds(bb, { padding: 80, maxZoom: 19.5, duration: 500 });
  }
  const verVals = f => f ? Object.assign({}, f.v || {}) : null;
  async function verConflicts() {
    const c = verCur(); if (c.is_default) return;
    let j; try { j = await flFetch(`${GV_URL}/versions/${c.id}/conflicts`); } catch (e) { topMsg(e.message); return; }
    const list = j.conflicts || [];
    let sel = list[0]?.id;
    const p = flDialog('<i class="fas fa-triangle-exclamation" style="color:#d97706"></i> Conflicts',
      `<div style="display:grid;grid-template-columns:240px 1fr;gap:12px;min-height:260px">
         <div class="cw-pvtable" style="max-height:360px" data-list></div><div data-detail></div></div>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    p.querySelector('.spc-fl-dlg').classList.add('wide');
    const RES = { edit: 'Pre-reconcile (edit version)', target: 'Conflict (target version)', ancestor: 'Common ancestor' };
    const draw = () => {
      p.querySelector('[data-list]').innerHTML = list.length ? `<table class="spc-fl-t"><thead><tr><th>Layer</th><th>Feature</th><th>Stands</th></tr></thead><tbody>${list.map(x => `<tr data-c="${x.id}" style="cursor:pointer${x.id === sel ? ';background:#dbeafe' : ''}"><td>${esc(x.layer)}</td><td>${x.fid} <small>${esc(x.kind)}</small></td><td>${esc(x.resolution || '')}</td></tr>`).join('')}</tbody></table>`
        : `<p class="spc-fl-note">${j.reconcile ? 'The last reconcile found no conflicts.' : 'This version has not been reconciled yet.'}</p>`;
      p.querySelectorAll('[data-c]').forEach(tr => tr.onclick = () => { sel = +tr.dataset.c; draw(); });
      const x = list.find(y => y.id === sel), box = p.querySelector('[data-detail]');
      if (!x) { box.innerHTML = ''; return; }
      const cols = [['edit', x.edit], ['target', x.target], ['ancestor', x.ancestor]], keys = [...new Set(cols.flatMap(([, f]) => Object.keys(verVals(f) || {})))];
      const cell = (f, k) => f ? esc(String((f.v || {})[k] ?? '')) : '<i style="color:#b91c1c">deleted</i>';
      box.innerHTML = `<p style="margin:0 0 6px"><b>${esc(x.layer)}</b> · feature ${x.fid} · ${esc(x.kind)} · now: <b>${esc(RES[x.resolution] || x.resolution || '')}</b></p>
        <div class="cw-pvtable" style="max-height:250px"><table class="spc-fl-t"><thead><tr><th>Field</th>${cols.map(([k]) => `<th>${esc(RES[k])}</th>`).join('')}</tr></thead>
          <tbody>${keys.map(k => `<tr><td><b>${esc(k)}</b></td>${cols.map(([, f]) => `<td>${cell(f, k)}</td>`).join('')}</tr>`).join('')}
          <tr><td><b>Shape</b></td>${cols.map(([, f]) => `<td>${f ? esc(f.g?.type || '') : '—'}</td>`).join('')}</tr></tbody></table></div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px">${cols.map(([k, f]) => `<button type="button" class="spc-lp-btn" data-with="${k}">Replace With ${k === 'edit' ? 'Edit' : k === 'target' ? 'Target' : 'Ancestor'}</button><button type="button" class="spc-lp-btn" data-zoom="${k}" ${f ? '' : 'disabled'} title="Zoom to it"><i class="fas fa-magnifying-glass-location"></i></button>`).join('')}</div>`;
      box.querySelectorAll('[data-zoom]').forEach(b => b.onclick = () => verZoom(({ edit: x.edit, target: x.target, ancestor: x.ancestor })[b.dataset.zoom]?.g));
      box.querySelectorAll('[data-with]').forEach(b => b.onclick = async () => {
        b.disabled = true;
        try { await flFetch(`${GV_URL}/versions/${c.id}/conflicts/${x.id}`, { method: 'POST', json: { with: b.dataset.with } }); x.resolution = b.dataset.with; await verReload(true); draw(); topMsg(`Feature ${x.fid}: replaced with the ${b.dataset.with} version.`); }
        catch (e) { p.err(e.message); b.disabled = false; }
      });
    };
    draw();
    p.querySelector('[data-cancel]').onclick = p.close;
  }
  async function verChanges() {
    const c = verCur(); if (c.is_default) return;
    let j; try { j = await flFetch(`${GV_URL}/versions/${c.id}/changes`); } catch (e) { topMsg(e.message); return; }
    const ch = j.changes || [], icon = { inserted: 'fa-plus', updated: 'fa-pen', deleted: 'fa-trash' };
    const p = flDialog('<i class="fas fa-list-check" style="color:#1d4ed8"></i> Version Changes',
      `<p style="margin:0"><b>${esc(c.full_name)}</b> against <b>${esc(verName(c.parent_id))}</b>: ${ch.length} change(s).</p>
       <div class="cw-pvtable" style="max-height:360px">${ch.length ? `<table class="spc-fl-t"><thead><tr><th>S/N</th><th>Layer</th><th>Feature</th><th>Change</th><th></th></tr></thead><tbody>${ch.map((x, i) => `<tr><td>${i + 1}</td><td>${esc(x.layer)}</td><td>${x.fid}</td><td><i class="fas ${icon[x.change]}"></i> ${esc(x.change)}</td><td><button type="button" class="spc-lp-btn" data-z="${i}" title="Zoom to it"><i class="fas fa-magnifying-glass-location"></i></button></td></tr>`).join('')}</tbody></table>` : '<p class="spc-fl-note">No changes: this version is the same as its parent.</p>'}</div>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    p.querySelectorAll('[data-z]').forEach(b => b.onclick = () => { const x = ch[+b.dataset.z]; verZoom((x.feature || x.before)?.g); });
    p.querySelector('[data-cancel]').onclick = p.close;
  }
  // Version Manager = ArcGIS's Geodatabase Administration window: Versions (Transactional / Tree View, Properties), Connections, Locks.
  async function verManager() {
    await verLoad();
    let tab = 'versions', view = 'list', sel = VER.id;
    const p = flDialog('<i class="fas fa-sitemap" style="color:#1d4ed8"></i> Geodatabase Administration (KLAES)',
      `<div class="spc-fl-tabs" role="tablist" data-tabs>${['versions', 'historical', 'replicas', 'connections', 'locks'].map(t => `<button type="button" data-t="${t}">${t[0].toUpperCase() + t.slice(1)}</button>`).join('')}</div><div data-body></div>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    p.querySelector('.spc-fl-dlg').classList.add('wide');
    const body = p.querySelector('[data-body]');
    const tree = () => { const out = [], walk = (pid, d) => VER.list.filter(v => (v.parent_id || null) === pid).forEach(v => { out.push([v, d]); walk(v.id, d + 1); }); walk(null, 0); return out; };
    const draw = async () => {
      p.querySelectorAll('[data-t]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.t === tab)));
      if (tab === 'historical') return verHistTab(body);
      if (tab === 'replicas') return repTab(body, p);
      if (tab !== 'versions') {
        body.innerHTML = '<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> Reading…</p>';
        try { const a = await flFetch(GV_URL + '/admin'), rows = tab === 'locks' ? a.locks : a.connections;
          body.innerHTML = `<div class="cw-pvtable" style="max-height:380px"><table class="spc-fl-t"><thead><tr><th>S/N</th><th>User Name</th><th>Version</th><th>Connection Type</th><th>Client Machine</th><th>Date</th></tr></thead><tbody>${(rows || []).map((s, i) => `<tr><td>${i + 1}</td><td>${esc(s.user)}</td><td>${esc(s.version)}</td><td>${esc(s.client === 'desktop' ? 'Desktop app' : 'Web map')}${s.editing ? ' · editing' : ''}</td><td>${esc(s.machine || '')}</td><td>${esc(String(s.last_seen).slice(0, 16))}</td></tr>`).join('') || `<tr><td colspan="6">${tab === 'locks' ? 'No locks.' : 'Nobody connected in the last 30 minutes.'}</td></tr>`}</tbody></table></div>
            <p class="spc-fl-note">${tab === 'locks' ? 'A version is locked while it is reconciled or posted.' : 'People who opened a version in the last 30 minutes.'}</p>`; }
        catch (e) { body.innerHTML = `<p class="spc-fl-note" style="color:#b91c1c">${esc(e.message)}</p>`; }
        return;
      }
      const v = VER.list.find(x => x.id === sel) || VER.list[0];
      const rows = view === 'tree' ? tree().map(([x, d]) => `<tr data-v="${x.id}" style="cursor:pointer${x.id === sel ? ';background:#dbeafe' : ''}"><td style="padding-left:${8 + d * 18}px">${d ? '└ ' : ''}<i>${esc(x.full_name)}</i>${x.plan_ref ? ` <span class="spc-fl-note">(${esc(x.plan_ref)})</span>` : ''}</td></tr>`).join('')
        : VER.list.map((x, i) => `<tr data-v="${x.id}" style="cursor:pointer${x.id === sel ? ';background:#dbeafe' : ''}"><td>${i + 1}</td><td>${esc(x.name)}</td><td>${esc(x.owner)}</td><td>${esc(x.plan_ref || '—')}</td><td>${esc(String(x.modified || '').slice(0, 16))}</td></tr>`).join('');
      body.innerHTML = `<div style="display:grid;grid-template-columns:1.2fr 1fr;gap:12px">
        <div><div class="cw-pvtable" style="max-height:330px"><table class="spc-fl-t"><thead><tr>${view === 'tree' ? '<th>Version tree</th>' : '<th>S/N</th><th>Name</th><th>Owner</th><th>Survey plan</th><th>Modified</th>'}</tr></thead><tbody>${rows}</tbody></table></div>
          <div style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap"><button type="button" class="spc-lp-btn" data-view="list" ${view === 'list' ? 'disabled' : ''}>Transactional</button><button type="button" class="spc-lp-btn" data-view="tree" ${view === 'tree' ? 'disabled' : ''}>Tree View</button>
            <span style="flex:1"></span><span class="spc-fl-note">${VER.list.length} version(s)</span></div></div>
        <div style="display:grid;gap:8px;align-content:start">
          <b>Properties</b>
          <label>Name:<input type="text" data-p="name" value="${esc(v.name)}" ${v.can_manage ? '' : 'readonly'}></label>
          <label>Owner:<input type="text" value="${esc(v.owner)}" readonly></label>
          <label>Parent:<input type="text" value="${esc(v.parent_id ? verName(v.parent_id) : '')}" readonly></label>
          <label>Survey plan:<input type="text" value="${esc(v.plan_ref || '')}" placeholder="none" readonly></label>
          <label>Description:<input type="text" data-p="description" value="${esc(v.description || '')}" ${v.can_manage ? '' : 'readonly'}></label>
          <label>Access:<select data-p="access" ${v.can_manage ? '' : 'disabled'}>${['private', 'protected', 'public'].map(a => `<option ${a === v.access ? 'selected' : ''}>${a}</option>`).join('')}</select></label>
          <p class="spc-fl-note" style="margin:0">Created: ${esc(String(v.created || '').slice(0, 16))} · Modified: ${esc(String(v.modified || '').slice(0, 16))} · Is Locked: ${v.is_locked ? 'True' : 'False'}</p>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <button type="button" class="spc-lp-btn" data-act="save" ${v.can_manage ? '' : 'disabled'}><i class="fas fa-floppy-disk"></i> Save</button>
            <button type="button" class="spc-lp-btn" data-act="change"><i class="fas fa-right-left"></i> Change to it</button>
            <button type="button" class="spc-lp-btn" data-act="new"><i class="fas fa-code-branch"></i> New Version</button>
            <button type="button" class="spc-lp-btn" data-act="reconcile" ${v.is_default || !(v.can_manage || v.can_edit) ? 'disabled' : ''}><i class="fas fa-code-merge"></i> Reconcile Version</button>
            <button type="button" class="spc-lp-btn danger" data-act="delete" ${v.can_manage ? '' : 'disabled'}><i class="fas fa-trash"></i> Delete Version</button></div>
          ${VER.sa ? '<div style="border-top:1px solid #e5e7eb;padding-top:8px"><button type="button" class="spc-lp-btn" data-act="compress" title="Remove the rows no version needs any more"><i class="fas fa-compress"></i> Compress…</button></div>' : ''}</div></div>`;
      body.querySelectorAll('[data-v]').forEach(tr => tr.onclick = () => { sel = +tr.dataset.v; draw(); });
      body.querySelectorAll('[data-view]').forEach(b => b.onclick = () => { view = b.dataset.view; draw(); });
      const act = async (a) => {
        try {
          if (a === 'save') { await flFetch(`${GV_URL}/versions/${v.id}`, { method: 'PUT', json: { name: body.querySelector('[data-p=name]').value.trim(), description: body.querySelector('[data-p=description]').value, access: body.querySelector('[data-p=access]').value } }); await verLoad(); topMsg(`${v.full_name}: properties saved.`); }
          if (a === 'change') { await verSet(v.id); }
          if (a === 'compress') { return verCompress(); }
          if (a === 'new') { p.close(); return verNewDialog(v.id); }
          if (a === 'reconcile') { if (VER.id !== v.id) await verSet(v.id); p.close(); return verReconcileDialog(); }
          if (a === 'delete') { if (!window.confirm(`Delete version ${v.full_name}? Its changes not posted are lost.`)) return; await flFetch(`${GV_URL}/versions/${v.id}`, { method: 'DELETE' }); if (VER.id === v.id) await verSet(v.parent_id || 1); await verLoad(); sel = VER.id; topMsg(`${v.full_name}: deleted.`); }
          draw();
        } catch (e) { p.err(e.message); }
      };
      body.querySelectorAll('[data-act]').forEach(b => b.onclick = () => act(b.dataset.act));
    };
    p.querySelectorAll('[data-t]').forEach(b => b.onclick = () => { tab = b.dataset.t; draw(); });
    p.querySelector('[data-cancel]').onclick = p.close;
    draw();
  }
  // Register As Versioned / Unregister (Super Admin), from the Data Catalog's feature class menu.
  async function verRegister(l, on) {
    try {
      await flFetch(`${GV_URL}/layers/${l.id}/register`, { method: on ? 'POST' : 'DELETE' });
      l.versioned = on; await verLoad(); await verReload(true);
      topMsg(`${flName(l)}: ${on ? 'registered as versioned. Edit it in your own version (Change Version)' : 'unregistered: edited directly again'}.`);
    } catch (e) { topMsg(e.message); }
  }
  (async function verInit() {
    if (!GV_URL || !$('verTb')) return;
    // Greyed out unless Super Admin: the map reads DEFAULT and the buttons stay off (verUi leaves them off on DEFAULT).
    if (!GIS_ADMIN) {
      $('verTb').querySelectorAll('button').forEach(b => { b.disabled = true; b.title = `${b.getAttribute('aria-label') || b.title}: ${GIS_ADMIN_ONLY}`; });
      $('verTb').classList.add('spc-off');
      VER.id = 1;
      try {
        await verLoad();
        const mine = VER.list.filter(v => v.is_mine && !v.is_default && v.can_edit).sort((a, b) => b.id - a.id)[0];
        if (mine) { VER.id = mine.id; verUi(); srvGdbGroupsRename(); renderToc(); await verReload(true); }
      } catch (_) { /* the label stays empty */ }
      return;
    }
    try { const saved = +(localStorage.getItem(VER_KEY) || 1); VER.id = saved > 0 ? saved : 1; } catch (_) { VER.id = 1; }
    $('verManager').onclick = () => verManager().catch(e => topMsg(e.message));
    $('verNew').onclick = () => verNewDialog();
    $('verRefresh').onclick = async () => { await verLoad().catch(() => {}); await verReload(); };
    $('verChange').onclick = () => verChangeDialog().catch(e => topMsg(e.message));
    $('verReconcile').onclick = () => verReconcileDialog();
    $('verPost').onclick = () => verPost();
    $('verConflicts').onclick = () => verConflicts();
    $('verChanges').onclick = () => verChanges();
    try { await verLoad(); srvGdbGroupsRename(); renderToc(); if (VER.id !== 1) await verReload(true); } catch (e) { topMsg('Versions could not be read: ' + e.message); }
  })();

  /* ---------- Attribute table column menu (phase 3, 2026-11-27; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md item 7):
   | Advanced Sorting, Summarize, Statistics, Field Calculator, Calculate Geometry, Freeze / Unfreeze, Delete Field.
   | Calculations change a layer being edited (Editor > Start Editing), and only shapes you may change; a versioned
   | layer is changed in the version chosen, and never in a historical version. ---------- */
  const ATTR_TRACK = ['created_user', 'created_date', 'last_edited_user', 'last_edited_date'];
  const attrNum = v => v !== null && v !== undefined && v !== '' && Number.isFinite(+v) ? +v : null;
  function attrAdvSort(A, draw) {
    const cs = A.cols, cur = A.sorts || (A.sort ? [A.sort] : []);
    const row = i => `<div style="display:grid;grid-template-columns:90px 1fr 150px;gap:8px;align-items:center"><b>${i ? 'Then by' : 'Sort by'}</b>
      <select data-k="${i}"><option value="">(none)</option>${cs.map(c => `<option value="${esc(c.k)}" ${cur[i] && cur[i].k === c.k ? 'selected' : ''}>${esc(c.a ? `${c.h} (${c.a})` : c.h)}</option>`).join('')}</select>
      <select data-d="${i}"><option value="1">Ascending</option><option value="-1" ${cur[i] && cur[i].dir < 0 ? 'selected' : ''}>Descending</option></select></div>`;
    const d = flDialog('<i class="fas fa-arrow-down-wide-short" style="color:#1d4ed8"></i> Advanced Table Sorting', [0, 1, 2, 3].map(row).join(''),
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => {
      const s = [0, 1, 2, 3].map(i => ({ k: d.querySelector(`[data-k="${i}"]`).value, dir: +d.querySelector(`[data-d="${i}"]`).value })).filter(x => x.k);
      A.sorts = s.length ? s : null; A.sort = null; d.close(); draw();
    };
  }
  const attrRecs = (A, sel, onlySel) => onlySel && sel.length ? sel : A.fs.slice(0, 2000);
  // Summarize: one row per value of the field, with the count and the chosen statistics of the number fields.
  function attrSummarize(e, A, k, sel) {
    const c = A.cols.find(x => x.k === k), nums = A.cols.filter(x => x.k !== k && (x.field ? ['integer', 'decimal'].includes(x.field.type) : ['_len', '_area'].includes(x.k) || A.fs.slice(0, 200).some(f => attrNum(x.v(f)) !== null)));
    const ST = ['Minimum', 'Maximum', 'Average', 'Sum'];
    const d = flDialog(`<i class="fas fa-layer-group" style="color:#1d4ed8"></i> Summarize · ${esc(c.a || c.h)}`,
      `<p class="spc-fl-note" style="margin:0">One row for each value of <b>${esc(c.h)}</b>, with its count. Tick the statistics wanted for the number fields.</p>
       <div class="cw-pvtable" style="max-height:220px"><table class="spc-fl-t"><thead><tr><th>Field</th>${ST.map(t => `<th>${t}</th>`).join('')}</tr></thead><tbody>
         ${nums.map(x => `<tr><td>${esc(x.h)}</td>${ST.map(t => `<td><input type="checkbox" data-s="${esc(x.k)}|${t}" style="width:auto"></td>`).join('')}</tr>`).join('') || '<tr><td colspan="5">No number fields: the count only.</td></tr>'}</tbody></table></div>
       <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-only ${sel.length ? 'checked' : 'disabled'} style="width:auto"> Summarize on the selected records only (${sel.length})</label><div data-out></div>`,
      '<button type="button" data-cancel>Close</button><button type="button" data-csv disabled><i class="fas fa-file-csv"></i> Export CSV</button><button type="button" class="ok" data-save>Summarize</button>');
    d.querySelector('.spc-fl-dlg').classList.add('wide');
    d.querySelector('[data-cancel]').onclick = d.close;
    let rows = null;
    d.querySelector('[data-save]').onclick = () => {
      const pick = [...d.querySelectorAll('[data-s]:checked')].map(i => i.dataset.s.split('|')), recs = attrRecs(A, sel, d.querySelector('[data-only]').checked), groups = new Map();
      recs.forEach(f => { const g = String(c.v(f) ?? ''); if (!groups.has(g)) groups.set(g, []); groups.get(g).push(f); });
      const head = [c.h, 'Count', ...pick.map(([x, t]) => `${t}_${A.cols.find(y => y.k === x).h}`)];
      rows = [head, ...[...groups.entries()].sort((a, b) => cmpAttr(a[0], b[0])).map(([g, fs]) => [g === '' ? '(blank)' : g, fs.length, ...pick.map(([x, t]) => {
        const col = A.cols.find(y => y.k === x), v = fs.map(f => attrNum(col.v(f))).filter(n => n !== null);
        if (!v.length) return ''; const sum = v.reduce((a, b) => a + b, 0);
        return +(t === 'Minimum' ? Math.min(...v) : t === 'Maximum' ? Math.max(...v) : t === 'Sum' ? sum : sum / v.length).toFixed(6); })])];
      d.querySelector('[data-out]').innerHTML = `<div class="cw-pvtable" style="max-height:260px"><table class="spc-fl-t"><thead><tr><th>S/N</th>${head.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.slice(1).map((r, i) => `<tr><td>${i + 1}</td>${r.map(v => `<td>${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
        <p class="spc-fl-note" style="margin:4px 0 0">${groups.size} value(s) from ${recs.length} record(s).</p>`;
      d.querySelector('[data-csv]').disabled = false;
    };
    d.querySelector('[data-csv]').onclick = () => { if (!rows) return; const csv = rows.map(r => r.map(v => { const s = String(v); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; }).join(',')).join('\r\n');
      save(new Blob(['﻿' + csv], { type: 'text/csv' }), `Sum_Output_${String(e.name).replace(/[^\w.-]+/g, '_')}_${c.h}.csv`); };
  }
  const cmpAttr = (x, y) => { const a = attrNum(x), b = attrNum(y); return a !== null && b !== null ? a - b : String(x).localeCompare(String(y), 'en', { numeric: true }); };
  // Statistics: count, minimum, maximum, sum, mean, standard deviation, blanks, and a frequency distribution.
  function attrStats(e, A, k, sel) {
    const nums = A.cols.filter(x => (x.field ? ['integer', 'decimal'].includes(x.field.type) : true) && A.fs.slice(0, 300).some(f => attrNum(x.v(f)) !== null));
    let fk = nums.some(x => x.k === k) ? k : nums[0]?.k;
    const d = flDialog(`<i class="fas fa-chart-column" style="color:#1d4ed8"></i> Statistics · ${esc(e.name)}`,
      `<div class="spc-fl-g"><label>Field<select data-f>${nums.map(x => `<option value="${esc(x.k)}" ${x.k === fk ? 'selected' : ''}>${esc(x.a ? `${x.h} (${x.a})` : x.h)}</option>`).join('')}</select></label></div>
       <p class="spc-fl-note" style="margin:0">${sel.length ? `The ${sel.length} selected record(s).` : 'All records'}${A.fs.length > 2000 && !sel.length ? ' (the first 2,000)' : ''}.</p>
       <div style="display:grid;grid-template-columns:200px 1fr;gap:12px"><table class="spc-fl-t" data-t></table><div data-h></div></div>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    d.querySelector('.spc-fl-dlg').classList.add('wide');
    d.querySelector('[data-cancel]').onclick = d.close;
    const draw = () => {
      const c = A.cols.find(x => x.k === fk); if (!c) { d.querySelector('[data-t]').innerHTML = '<tr><td>No number fields.</td></tr>'; return; }
      const recs = sel.length ? sel : A.fs.slice(0, 2000), v = recs.map(f => attrNum(c.v(f))).filter(n => n !== null), n = v.length;
      const sum = v.reduce((a, b) => a + b, 0), mean = n ? sum / n : 0, sd = n ? Math.sqrt(v.reduce((a, b) => a + (b - mean) ** 2, 0) / n) : 0, mn = n ? Math.min(...v) : 0, mx = n ? Math.max(...v) : 0;
      const f6 = x => n ? (+x.toFixed(6)).toLocaleString('en-GB', { maximumFractionDigits: 6 }) : '';
      d.querySelector('[data-t]').innerHTML = `<tbody>${[['Count', n.toLocaleString()], ['Minimum', f6(mn)], ['Maximum', f6(mx)], ['Sum', f6(sum)], ['Mean', f6(mean)], ['Standard Deviation', f6(sd)], ['Nulls', (recs.length - n).toLocaleString()]]
        .map(([a, b]) => `<tr><td><b>${a}:</b></td><td>${b}</td></tr>`).join('')}</tbody>`;
      // Frequency distribution: ten classes from the minimum to the maximum.
      const bins = Array(10).fill(0), w = (mx - mn) / 10 || 1; v.forEach(x => bins[Math.min(9, Math.floor((x - mn) / w))]++);
      const top = Math.max(1, ...bins), W = 360, H = 170;
      d.querySelector('[data-h]').innerHTML = `<b style="font-size:13px">Frequency Distribution</b><svg viewBox="0 0 ${W} ${H + 22}" style="width:100%;max-width:${W}px;display:block">
        ${bins.map((b, i) => `<rect x="${i * W / 10 + 2}" y="${H - b / top * H}" width="${W / 10 - 4}" height="${b / top * H}" fill="#3b82f6"><title>${f6(mn + i * w)} – ${f6(mn + (i + 1) * w)}: ${b}</title></rect>`).join('')}
        <line x1="0" y1="${H}" x2="${W}" y2="${H}" stroke="#64748b"/><text x="0" y="${H + 16}" font-size="11" fill="#334155">${esc(f6(mn))}</text><text x="${W}" y="${H + 16}" font-size="11" fill="#334155" text-anchor="end">${esc(f6(mx))}</text></svg>`;
    };
    d.querySelector('[data-f]').onchange = ev => { fk = ev.target.value; draw(); };
    draw();
  }
  /* Field Calculator expressions: numbers, 'text' or "text", fields as [name] or !name!, + - * / % &, comparisons
   | (= <> < > <= >=), AND OR NOT, brackets, and the functions below. Parsed here (nothing is run as code). */
  const CALC_FN = {
    UPPER: s => String(s ?? '').toUpperCase(), LOWER: s => String(s ?? '').toLowerCase(), TRIM: s => String(s ?? '').trim(), LEN: s => String(s ?? '').length,
    LEFT: (s, n) => String(s ?? '').slice(0, n), RIGHT: (s, n) => { s = String(s ?? ''); return n > 0 ? s.slice(-n) : ''; }, MID: (s, a, n) => String(s ?? '').substr(Math.max(0, a - 1), n ?? undefined),
    REPLACE: (s, a, b) => String(s ?? '').split(String(a)).join(String(b ?? '')), ROUND: (x, n) => +(+x).toFixed(n || 0), ABS: x => Math.abs(x), INT: x => Math.trunc(x),
    SQRT: x => Math.sqrt(x), IIF: (c, a, b) => c ? a : b, STR: x => x === null || x === undefined ? '' : String(x), NUM: x => +x, NZ: (x, y) => x === null || x === undefined || x === '' ? y : x,
    PROPER: s => String(s ?? '').toLowerCase().replace(/(^|\s)\S/g, m => m.toUpperCase()), CONCAT: (...a) => a.map(x => x ?? '').join(''),
  };
  function calcCompile(src) {
    const toks = [], re = /\s*(?:(\d+\.?\d*|\.\d+)|"((?:[^"]|"")*)"|'((?:[^']|'')*)'|\[([^\]]+)\]|!([A-Za-z_][\w]*)!|([A-Za-z_]\w*)|(<>|<=|>=|[-+*/%&(),=<>]))/y;
    let m; re.lastIndex = 0;
    while (re.lastIndex < src.length && (m = re.exec(src))) {
      if (m[1] !== undefined) toks.push({ t: 'n', v: +m[1] }); else if (m[2] !== undefined) toks.push({ t: 's', v: m[2].replace(/""/g, '"') }); else if (m[3] !== undefined) toks.push({ t: 's', v: m[3].replace(/''/g, "'") });
      else if (m[4] !== undefined || m[5] !== undefined) toks.push({ t: 'f', v: (m[4] ?? m[5]).trim() }); else if (m[6] !== undefined) toks.push({ t: 'id', v: m[6] }); else toks.push({ t: 'op', v: m[7] });
      if (/^\s*$/.test(src.slice(re.lastIndex))) break;
    }
    if (re.lastIndex < src.length && !/^\s*$/.test(src.slice(re.lastIndex))) throw new Error('The expression cannot be read near: ' + src.slice(re.lastIndex, re.lastIndex + 12));
    let i = 0; const peek = () => toks[i], eat = v => { if (toks[i] && toks[i].v === v) { i++; return true; } return false; };
    const P = { OR: 1, AND: 2, '=': 4, '<>': 4, '<': 4, '>': 4, '<=': 4, '>=': 4, '&': 5, '+': 5, '-': 5, '*': 6, '/': 6, '%': 6 };
    const opOf = t => t && (t.t === 'op' && P[t.v] ? t.v : t.t === 'id' && ['AND', 'OR'].includes(t.v.toUpperCase()) ? t.v.toUpperCase() : null);
    const prim = () => {
      const t = toks[i++]; if (!t) throw new Error('The expression ends too soon.');
      if (t.t === 'n' || t.t === 's') return () => t.v;
      if (t.t === 'f') return r => r(t.v);
      if (t.t === 'op' && t.v === '(') { const e = expr(0); if (!eat(')')) throw new Error('A ) is missing.'); return e; }
      if (t.t === 'op' && t.v === '-') { const e = prim(); return r => -e(r); }
      if (t.t === 'id') {
        const u = t.v.toUpperCase();
        if (u === 'TRUE') return () => true; if (u === 'FALSE') return () => false; if (u === 'NULL') return () => null;
        if (u === 'NOT') { const e = prim(); return r => !e(r); }
        const fn = CALC_FN[u]; if (!fn || !eat('(')) throw new Error(`${t.v}: not a function here (fields go in [brackets]).`);
        const args = []; if (!eat(')')) { do args.push(expr(0)); while (eat(',')); if (!eat(')')) throw new Error(`${u}( needs a closing ).`); }
        return r => fn(...args.map(a => a(r)));
      }
      throw new Error('Unexpected ' + t.v);
    };
    const expr = min => {
      let l = prim();
      for (let op = opOf(peek()); op && P[op] > min; op = opOf(peek())) {
        i++; const r = expr(P[op]), a = l;
        l = ({ '+': x => (y => typeof x === 'string' || typeof y === 'string' ? String(x ?? '') + String(y ?? '') : x + y),
          '-': x => y => x - y, '*': x => y => x * y, '/': x => y => x / y, '%': x => y => x % y, '&': x => y => String(x ?? '') + String(y ?? ''),
          '=': x => y => String(x ?? '') === String(y ?? ''), '<>': x => y => String(x ?? '') !== String(y ?? ''), '<': x => y => cmpAttr(x, y) < 0, '>': x => y => cmpAttr(x, y) > 0,
          '<=': x => y => cmpAttr(x, y) <= 0, '>=': x => y => cmpAttr(x, y) >= 0, AND: x => y => x && y, OR: x => y => x || y })[op];
        const f = l; l = row => f(a(row))(r(row));
      }
      return l;
    };
    const out = expr(0); if (i < toks.length) throw new Error('Something is left over: ' + toks[i].v);
    return out;
  }
  // The new values: a calculation can change your own shapes only (as Find and Replace), in a layer being edited.
  async function attrBulkSave(l, changes) {
    if (!changes.length) return 0;
    if (l.local) { changes.forEach(([f, vals]) => Object.assign(f.properties, vals)); l.unsaved = true; flLocalKeep(); flRefreshLayer(l); return changes.length; }
    let n = 0;
    for (let i = 0; i < changes.length; i += 500) {
      const part = changes.slice(i, i + 500);
      const j = await flFetch(`${FL_URL}/${l.id}/features/bulk`, { method: 'POST', json: { updates: part.map(([f, vals]) => ({ fid: f.properties._fid ?? f.id, values: vals })) } });
      (j.features || []).forEach(nf => { const arr = l.features.features, x = arr.findIndex(f => String(f.properties._fid ?? f.id) === String(nf.properties._fid ?? nf.id)); if (x >= 0) arr[x] = nf; });
      n += part.length;
    }
    flRefreshLayer(l);
    return n;
  }
  const attrMine = (l, f) => l.local || f.properties._mine;
  function attrCalc(e, A, k, sel) {
    const l = e.fl, c = A.cols.find(x => x.k === k), fld = c.field;
    const fields = (l.fields || []).filter(x => x.type !== 'image');
    const d = flDialog(`<i class="fas fa-calculator" style="color:#1d4ed8"></i> Field Calculator · ${esc(fld.name)}`,
      `<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div><b style="font-size:13px">Fields</b><div class="cw-pvtable" style="max-height:170px">${fields.map(x => `<div data-ins="[${esc(x.name)}]" style="padding:3px 6px;cursor:pointer" title="Double-click to add">${esc(x.name)} <small style="color:#64748b">${esc((FL_TYPES[x.type] || [x.type])[0])}</small></div>`).join('')}</div></div>
        <div><b style="font-size:13px">Functions</b><div class="cw-pvtable" style="max-height:170px">${Object.keys(CALC_FN).map(n => `<div data-ins="${n}( )" style="padding:3px 6px;cursor:pointer">${n}( )</div>`).join('')}</div></div></div>
       <label>${esc(fld.name)} =<textarea data-expr rows="3" style="border:1.5px solid #d1d5db;border-radius:7px;padding:7px;font:13px Consolas,monospace" placeholder="e.g. [area_sqm] / 10000   or   UPPER([owner])   or   'Plot ' & [plot_no]"></textarea></label>
       <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-only ${sel.length ? 'checked' : 'disabled'} style="width:auto"> Selected records only (${sel.length})</label>
       <p class="spc-fl-note" style="margin:0">Fields in [brackets] (or !name!); text in quotes; &amp; joins text; IIF([x] &gt; 1, 'big', 'small'). Only shapes you may change are calculated; each value is checked against the field (${esc((FL_TYPES[fld.type] || [fld.type])[0])}${fld.length ? ', ' + fld.length : ''}${fld.domain ? ', drop-down ' + esc(fld.domain.name || '') : ''}).</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" data-test>Verify</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> OK</button>');
    const x = d.querySelector('[data-expr]');
    d.querySelectorAll('[data-ins]').forEach(el => el.ondblclick = () => { const p0 = x.selectionStart, v = el.dataset.ins; x.value = x.value.slice(0, p0) + v + x.value.slice(x.selectionEnd); x.focus(); });
    d.querySelector('[data-cancel]').onclick = d.close;
    const run = () => {
      const fn = calcCompile(x.value.trim() || '""'), known = new Set((l.fields || []).map(y => y.name.toLowerCase()));
      const recs = (d.querySelector('[data-only]').checked ? sel : A.fs).filter(f => attrMine(l, f));
      return recs.map(f => { const get = n => { if (!known.has(n.toLowerCase())) throw new Error(`[${n}] is not a field of ${flName(l)}.`); const key = (l.fields || []).find(y => y.name.toLowerCase() === n.toLowerCase()).name; return f.properties[key] ?? null; };
        let v = fn(get); if (typeof v === 'number' && !Number.isFinite(v)) v = null;
        if (fld.type === 'integer' && v !== null && v !== '') v = Math.round(+v); if (typeof v === 'boolean' && fld.type !== 'boolean') v = v ? 1 : 0;
        return [f, { [fld.name]: v }]; });
    };
    d.querySelector('[data-test]').onclick = () => { try { const r = run(); d.err(''); topMsg(`The expression works: ${r.length} record(s); the first gives ${r.length ? JSON.stringify(r[0][1][fld.name]) : '—'}.`); } catch (err) { d.err(err.message); } };
    d.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget; let ch; try { ch = run(); } catch (err) { d.err(err.message); return; }
      const skip = (d.querySelector('[data-only]').checked ? sel : A.fs).length - ch.length;
      if (!ch.length) { d.err('Nothing to calculate: only your own shapes can change.'); return; }
      b.disabled = true;
      try { const n = await attrBulkSave(l, ch); d.close(); topMsg(`Field Calculator: ${fld.name} calculated for ${n} record(s)${skip ? ` (${skip} made by others left)` : ''}.`); }
      catch (err) { d.err(err.message); b.disabled = false; }
    };
  }
  // Calculate Geometry: area, perimeter / length, X / Y (the card's system) or latitude / longitude of each shape.
  function attrCalcGeom(e, A, k, sel) {
    const l = e.fl, fld = A.cols.find(x => x.k === k).field, gt = l.geometry_type, code = gridCode();
    const props = gt === 'polygon' ? [['area', 'Area'], ['perim', 'Perimeter'], ['cx', 'X Coordinate of Centroid'], ['cy', 'Y Coordinate of Centroid'], ['lat', 'Latitude of Centroid'], ['lon', 'Longitude of Centroid']]
      : gt === 'line' ? [['len', 'Length'], ['sx', 'X Coordinate of Line Start'], ['sy', 'Y Coordinate of Line Start'], ['ex', 'X Coordinate of Line End'], ['ey', 'Y Coordinate of Line End']]
        : [['px', 'X Coordinate of Point'], ['py', 'Y Coordinate of Point'], ['lat', 'Latitude'], ['lon', 'Longitude']];
    const units = { area: [['m2', 'Square Metres'], ['ha', 'Hectares'], ['ac', 'Acres'], ['km2', 'Square Kilometres']], len: [['m', 'Metres'], ['km', 'Kilometres'], ['ft', 'Feet']] };
    const d = flDialog(`<i class="fas fa-ruler-combined" style="color:#1d4ed8"></i> Calculate Geometry · ${esc(fld.name)}`,
      `<div class="spc-fl-g"><label>Property<select data-p>${props.map(([v, t]) => `<option value="${v}">${t}</option>`).join('')}</select></label>
        <label>Units<select data-u></select></label><label>Decimal places<input type="number" data-dp min="0" max="9" value="3"></label></div>
       <p class="spc-fl-note" style="margin:0">Coordinate system: ${esc(GRID_NAME[code] || code)} (the one chosen on the card).</p>
       <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-only ${sel.length ? 'checked' : 'disabled'} style="width:auto"> Selected records only (${sel.length})</label>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-check"></i> OK</button>', true);
    const pSel = d.querySelector('[data-p]'), uSel = d.querySelector('[data-u]');
    const fillU = () => { const p = pSel.value, u = p === 'area' ? units.area : ['perim', 'len'].includes(p) ? units.len : ['lat', 'lon'].includes(p) ? [['dd', 'Decimal Degrees']] : [['m', 'Metres (' + (GRID_NAME[code] || code) + ')']];
      uSel.innerHTML = u.map(([v, t]) => `<option value="${v}">${t}</option>`).join(''); d.querySelector('[data-dp]').value = ['lat', 'lon'].includes(p) ? 7 : 3; };
    pSel.onchange = fillU; fillU();
    d.querySelector('[data-cancel]').onclick = d.close;
    const centroid = g => { const r = g.coordinates[0].map(q => toXY(code, q[0], q[1])); let a = 0, x = 0, y = 0;
      for (let i = 0; i < r.length - 1; i++) { const c0 = r[i][0] * r[i + 1][1] - r[i + 1][0] * r[i][1]; a += c0; x += (r[i][0] + r[i + 1][0]) * c0; y += (r[i][1] + r[i + 1][1]) * c0; }
      return a ? [x / (3 * a), y / (3 * a)] : r[0]; };
    d.querySelector('[data-save]').onclick = async ev => {
      const p = pSel.value, u = uSel.value, dp = Math.max(0, Math.min(9, +d.querySelector('[data-dp]').value || 0)), b = ev.currentTarget;
      const conv = { m2: 1, ha: 1e-4, ac: 1 / 4046.8564224, km2: 1e-6, m: 1, km: 1e-3, ft: 1 / 0.3048 }[u] ?? 1;
      const ch = (d.querySelector('[data-only]').checked ? sel : A.fs).filter(f => attrMine(l, f) && f.geometry).map(f => {
        const g = f.geometry, ms = flMeasure(g); let v;
        if (p === 'area') v = ms.area * conv; else if (p === 'perim' || p === 'len') v = ms.len * conv;
        else if (['cx', 'cy'].includes(p)) v = centroid(g)[p === 'cx' ? 0 : 1];
        else if (['lat', 'lon'].includes(p)) { const c0 = gt === 'point' ? toXY(code, ...g.coordinates) : centroid(g), ll = gt === 'point' ? g.coordinates : proj4('EPSG:' + code, 'EPSG:4326', c0); v = ll[p === 'lon' ? 0 : 1]; }
        else { const q = p === 'px' || p === 'py' ? g.coordinates : p[0] === 's' ? g.coordinates[0] : g.coordinates[g.coordinates.length - 1]; v = toXY(code, q[0], q[1])[p.endsWith('x') ? 0 : 1]; }
        v = +(+v).toFixed(dp); if (fld.type === 'integer') v = Math.round(v); if (fld.type === 'text') v = v.toFixed(dp);
        return [f, { [fld.name]: v }]; });
      if (!ch.length) { d.err('Nothing to calculate: only your own shapes can change.'); return; }
      b.disabled = true;
      try { const n = await attrBulkSave(l, ch); d.close(); topMsg(`Calculate Geometry: ${fld.name} = ${pSel.selectedOptions[0].text} for ${n} record(s).`); }
      catch (err) { d.err(err.message); b.disabled = false; }
    };
  }
  function attrDeleteField(e, l, fld) {
    const d = flDialog('<i class="fas fa-trash-can" style="color:#b91c1c"></i> Delete Field', `<p style="margin:0">Delete the field <b>${esc(fld.name)}</b> from <b>${esc(flName(l))}</b>?</p>
      <p class="spc-fl-note" style="margin:0">It leaves the layer's table${l.local ? '' : '; the values already typed stay in the records (as when a field is removed in Properties › Fields)'}.</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok danger" data-save>Delete Field</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = async () => {
      try {
        if (l.local) { l.fields = l.fields.filter(x => x.name !== fld.name); l.unsaved = true; flLocalKeep(); }
        else { const j = await flFetch(`${FL_URL}/${l.id}/fields/${encodeURIComponent(fld.name)}`, { method: 'DELETE' }); l.fields = j.layer.fields; }
        d.close(); openAttr(e); renderToc(); topMsg(`${fld.name}: deleted from ${flName(l)}.`);
      } catch (err) { d.err(err.message); }
    };
  }

  /* ---------- Gaps left in phases 1-2, closed (2026-11-27): historical markers, Compress, Manage (Editor Tracking,
   | Privileges), New Feature Dataset, Import / Export, ArcGIS Administer (read only). Then phase 4: replicas. ---------- */
  async function verHistTab(body) {
    body.innerHTML = '<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> Reading…</p>';
    let j; try { j = await flFetch(GV_URL + '/historical'); } catch (e) { body.innerHTML = `<p class="spc-fl-note" style="color:#b91c1c">${esc(e.message)}</p>`; return; }
    const ms = j.markers || [];
    body.innerHTML = `<p class="spc-fl-note" style="margin:0 0 6px">Historical markers: named moments of DEFAULT, read with Change Version › Historical. Compress keeps what they need.</p>
      <div class="cw-pvtable" style="max-height:260px"><table class="spc-fl-t"><thead><tr><th>S/N</th><th>Name</th><th>Moment</th><th>Description</th><th>Made by</th><th></th></tr></thead><tbody>
      ${ms.map((m, i) => `<tr><td>${i + 1}</td><td>${esc(m.name)}</td><td>${esc(String(m.moment).slice(0, 16))}</td><td>${esc(m.description || '')}</td><td>${esc(m.by || '')}</td><td>${j.super_admin ? `<button type="button" class="spc-lp-btn danger" data-del="${m.id}" title="Delete the marker (DEFAULT is not changed)"><i class="fas fa-trash"></i></button>` : ''}</td></tr>`).join('') || '<tr><td colspan="6">None yet.</td></tr>'}</tbody></table></div>
      ${j.super_admin ? `<div style="display:grid;grid-template-columns:1fr 1fr 190px auto;gap:6px;align-items:end;margin-top:8px"><label>Name<input type="text" data-n maxlength="64"></label><label>Description<input type="text" data-d maxlength="255"></label>
        <label>Moment<input type="datetime-local" data-m style="border:1.5px solid #d1d5db;border-radius:7px;padding:6px"></label><button type="button" class="spc-lp-btn" data-add><i class="fas fa-plus"></i> New Marker</button></div>` : '<p class="spc-fl-note">Only a Super Admin makes markers.</p>'}`;
    body.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => { try { await flFetch(`${GV_URL}/historical/${b.dataset.del}`, { method: 'DELETE' }); verHistTab(body); } catch (e) { topMsg(e.message); } });
    const add = body.querySelector('[data-add]');
    if (add) add.onclick = async () => { try { const mo = body.querySelector('[data-m]').value; await flFetch(GV_URL + '/historical', { method: 'POST', json: { name: body.querySelector('[data-n]').value.trim(), description: body.querySelector('[data-d]').value.trim() || null, moment: mo ? mo.replace('T', ' ') + ':00' : null } }); verHistTab(body); topMsg('Historical marker made.'); } catch (e) { topMsg(e.message); } };
  }
  function verCompress() {
    const p = flDialog('<i class="fas fa-compress" style="color:#1d4ed8"></i> Compress', `<p style="margin:0">Compress the KLAES geodatabase?</p>
      <p class="spc-fl-note" style="margin:0">Removes the rows no version needs any more: changes superseded inside a version, and DEFAULT's history older than every child version and historical marker (a historical date before that can no longer be read). Nobody's current view changes.</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Compress</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => { ev.currentTarget.disabled = true;
      try { const j = await flFetch(GV_URL + '/compress', { method: 'POST' }); p.close(); topMsg(`Compressed: ${j.edits} superseded change(s), ${j.default_history} DEFAULT history row(s), ${j.states} state(s) removed.`); }
      catch (e) { p.err(e.message); ev.currentTarget.disabled = false; } };
  }
  // Read the layer definitions again (fields, tracking, privileges) after a Manage change.
  async function flReloadDefs() {
    const j = await flFetch(FL_URL);
    (j.layers || []).forEach(n => { const l = [...FL, ...FLP].find(x => !x.local && String(x.id) === String(n.id)); if (!l) return;
      ['fields', 'editor_tracking', 'restricted', 'can_insert', 'can_update', 'can_delete', 'versioned'].forEach(k => { l[k] = n[k]; }); });
    renderToc();
  }
  async function gdbTracking(l, on) {
    try { await flFetch(`${GV_URL}/layers/${l.id}/tracking`, { method: 'PUT', json: { on } }); await flReloadDefs();
      topMsg(`${l.alias || l.name}: editor tracking ${on ? 'on. created_user, created_date, last_edited_user and last_edited_date are filled by KLAES on every save' : 'off (the fields and their values stay)'}.`); }
    catch (e) { topMsg(e.message); }
  }
  async function gdbPrivileges(l) {
    let j; try { j = await flFetch(`${GV_URL}/layers/${l.id}/privileges`); } catch (e) { topMsg(e.message); return; }
    let rows = j.privileges || []; const can = j.can_manage, OPS = ['select', 'insert', 'update', 'delete'];
    const p = flDialog(`<i class="fas fa-user-lock" style="color:#1d4ed8"></i> Privileges · ${esc(l.alias || l.name)}`,
      `<p class="spc-fl-note" style="margin:0">With nobody listed, everyone signed in uses this feature class as before. Once someone is listed, only those listed may read (Select) it or Insert / Update / Delete its features; its maker and a Super Admin always may.${pltType(l.geometry_type) ? ' Its Points, Lines and Polygon follow.' : ''}</p>
       <div class="cw-pvtable" style="max-height:260px"><table class="spc-fl-t"><thead><tr><th>S/N</th><th>User</th>${OPS.map(o => `<th>${o[0].toUpperCase() + o.slice(1)}</th>`).join('')}<th></th></tr></thead><tbody data-rows></tbody></table></div>
       ${can ? `<label>Add a user<input type="search" data-q placeholder="Type a name or email (2+ letters)"></label><div data-hits style="display:grid;gap:2px"></div>` : '<p class="spc-fl-note">Only its maker or a Super Admin changes them.</p>'}`,
      `<button type="button" data-cancel>${can ? 'Cancel' : 'Close'}</button>${can ? '<button type="button" class="ok" data-save>Save</button>' : ''}`);
    const draw = () => { p.querySelector('[data-rows]').innerHTML = rows.map((r, i) => `<tr><td>${i + 1}</td><td>${esc(r.user_name || '#' + r.user_id)}</td>${OPS.map(o => `<td><input type="checkbox" data-i="${i}" data-o="${o}" ${r[o] ? 'checked' : ''} ${can ? '' : 'disabled'} style="width:auto"></td>`).join('')}<td>${can ? `<button type="button" data-rm="${i}" aria-label="Remove">&times;</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7">Nobody listed: open to everyone signed in.</td></tr>';
      p.querySelectorAll('[data-o]').forEach(c => c.onchange = () => { const r = rows[+c.dataset.i]; r[c.dataset.o] = c.checked; if (c.dataset.o !== 'select' && c.checked) r.select = true; if (c.dataset.o === 'select' && !c.checked) OPS.forEach(o => { r[o] = false; }); draw(); });
      p.querySelectorAll('[data-rm]').forEach(b => b.onclick = () => { rows.splice(+b.dataset.rm, 1); draw(); }); };
    draw();
    p.querySelector('[data-cancel]').onclick = p.close;
    if (!can) return;
    let t = null;
    p.querySelector('[data-q]').oninput = ev => { clearTimeout(t); const q = ev.target.value.trim(); if (q.length < 2) { p.querySelector('[data-hits]').innerHTML = ''; return; }
      t = setTimeout(async () => { try { const h = (await flFetch(`${GV_URL}/users?q=${encodeURIComponent(q)}`)).users || [];
        p.querySelector('[data-hits]').innerHTML = h.map(u => `<button type="button" class="spc-lp-btn" data-u="${u.id}" data-n="${esc(u.name)}" style="text-align:left">${esc(u.name)} <small>${esc(u.email || '')}</small></button>`).join('') || '<span class="spc-fl-note">Nobody found.</span>';
        p.querySelectorAll('[data-u]').forEach(b => b.onclick = () => { if (!rows.some(r => r.user_id === +b.dataset.u)) rows.push({ user_id: +b.dataset.u, user_name: b.dataset.n, select: true, insert: false, update: false, delete: false }); draw(); }); } catch (e) { p.err(e.message); } }, 300); };
    p.querySelector('[data-save]').onclick = async () => { try { await flFetch(`${GV_URL}/layers/${l.id}/privileges`, { method: 'PUT', json: { privileges: rows } }); p.close(); await flReloadDefs();
      topMsg(`${l.alias || l.name}: privileges saved${rows.length ? ` (${rows.length} user(s) listed)` : ' (open to everyone signed in)'}.`); } catch (e) { p.err(e.message); } };
  }
  async function srvDatasetsLoad() { if (!GV_URL) return; try { const j = await flFetch(GV_URL + '/datasets'); SRV_DS.splice(0, SRV_DS.length, ...(j.datasets || [])); } catch (_) { /* before the table */ } }
  function gdbNewDataset(preset) {
    const gs = flSrvGdbs();
    const p = flDialog('<i class="fas fa-folder-open" style="color:#1d4ed8"></i> New Feature Dataset', `<p class="spc-fl-note" style="margin:0">A feature dataset in a geodatabase on the KLAES server. Feature classes go in it with Create Feature › Save to › KLAES server: layer inside a Geodatabase.</p>
      <label>Geodatabase<select data-g>${gs.map(g => `<option>${esc(g)}</option>`).join('')}<option value="+new">New geodatabase…</option></select></label>
      <label data-gn ${gs.length ? 'hidden' : ''}>New geodatabase name<input type="text" data-gnew maxlength="60" placeholder="e.g. Survey_2026"></label>
      <label>Feature dataset name<input type="text" data-n maxlength="60" placeholder="e.g. Cadastral"></label>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
    const g = p.querySelector('[data-g]'); if (!gs.length) g.value = '+new'; else if (preset && gs.includes(preset)) g.value = preset;
    g.onchange = () => { p.querySelector('[data-gn]').hidden = g.value !== '+new'; };
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async () => {
      const geodatabase = g.value === '+new' ? p.querySelector('[data-gnew]').value.trim() : g.value, name = p.querySelector('[data-n]').value.trim();
      try { await flFetch(GV_URL + '/datasets', { method: 'POST', json: { geodatabase, name } }); await srvDatasetsLoad(); p.close(); topMsg(`${geodatabase}.gdb › ${name}: feature dataset made.`); if (typeof catState !== 'undefined') catState.open.add('klaes'); }
      catch (e) { p.err(e.message); }
    };
  }
  // A FeatureCollection read on the map (any source) as a layer the file writer / importer takes.
  function fcAsLayer(fc, name) {
    const kinds = { Point: 'point', MultiPoint: 'point', LineString: 'line', MultiLineString: 'line', Polygon: 'polygon', MultiPolygon: 'polygon' }, cnt = {};
    fc.features.forEach(f => { const k = f.geometry && kinds[f.geometry.type]; if (k) cnt[k] = (cnt[k] || 0) + 1; });
    const gt = Object.entries(cnt).sort((a, b) => b[1] - a[1])[0]?.[0]; if (!gt) throw new Error(`${name}: no points, lines or polygons in it.`);
    const one = { point: 'Point', line: 'LineString', polygon: 'Polygon' }[gt], multi = 'Multi' + one;
    const skipK = /^(_.*|objectid|fid|shape|shape_length|shape_area|shape_leng|shape\..*|globalid|st_area.*|st_length.*)$/i, keys = [];
    fc.features.slice(0, 2000).forEach(f => Object.keys(f.properties || {}).forEach(k => { if (!skipK.test(k) && !keys.includes(k)) keys.push(k); }));
    const used = new Set(), map = {};
    const fields = keys.slice(0, 60).map(k => {
      let n = String(k).replace(/[^A-Za-z0-9_]/g, '_').replace(/^[^A-Za-z]+/, '') || 'field'; n = n.slice(0, 30); let m = n, i = 1; while (used.has(m.toLowerCase())) m = n.slice(0, 27) + '_' + (++i); used.add(m.toLowerCase()); map[k] = m;
      const vs = fc.features.slice(0, 2000).map(f => f.properties?.[k]).filter(v => v !== null && v !== undefined && v !== '');
      const allInt = vs.length && vs.every(v => typeof v === 'number' ? Number.isInteger(v) && Math.abs(v) < 2147483647 : /^-?\d{1,9}$/.test(String(v)));
      const allNum = vs.length && vs.every(v => typeof v === 'number' || /^-?\d+(\.\d+)?$/.test(String(v)));
      const len = Math.min(4000, Math.max(255, ...vs.map(v => String(v).length)));
      return { name: m, alias: m !== k ? String(k).slice(0, 60) : null, type: allInt ? 'integer' : allNum ? 'decimal' : 'text', length: allInt ? 10 : allNum ? 18 : len };
    });
    const features = [];
    fc.features.forEach(f => { if (!f.geometry) return; const props = Object.fromEntries(keys.slice(0, 60).map(k => [map[k], f.properties?.[k] ?? null]));
      if (f.geometry.type === one) features.push({ geometry: f.geometry, properties: props });
      else if (f.geometry.type === multi) f.geometry.coordinates.forEach(c => features.push({ geometry: { type: one, coordinates: c }, properties: props })); });
    const nm = (String(name).replace(/\.[a-z0-9]+$/i, '').replace(/[^A-Za-z0-9 _-]/g, '_').replace(/^[^A-Za-z]+/, '') || 'Layer').slice(0, 60);
    return { name: nm, geometry_type: gt, fields, features: { type: 'FeatureCollection', features } };
  }
  async function flDownload(body, fallback) {
    const r = await fetch(FL_URL + '/export', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': flCsrf() }, body: JSON.stringify(body) });
    if (!r.ok) { let m = 'the server said ' + r.status; try { const j = await r.json(); m = (j.errors ? Object.values(j.errors).flat().join(' ') : '') || j.message || m; } catch (_) { /* not JSON */ } throw new Error(m); }
    if (body.as === 'files') return r.json();
    const name = (r.headers.get('Content-Disposition') || '').match(/filename="?([^";]+)/), blob = await r.blob();
    save(blob, name ? name[1] : fallback); return name ? name[1] : fallback;
  }
  /* A plotting / e-Charting layer to a File Geodatabase (2026-11-29, the plan's 3): its Points, Lines and Plots in one
   | .gdb with the Plot Fabric's relationship classes (Plot -> Lines / Points composite on PlotID, Point -> Lines on From /
   | To Point ID; e-Charting: Sheet -> Plots on SheetID with a Sheets table). Each class carries KLAES_OID. A part read by
   | area carries only the shapes loaded for the view. */
  async function flPltExportGdb(p) {
    const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
    const parts = Object.keys(FL_ROLE).map(r => FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === r)).filter(Boolean);
    if (parts.length !== 3) throw new Error('its Points, Lines and Polygon are not all on the map.');
    const planPart = p.geometry_type === 'charting' ? FL.find(x => String(x.parent_id) === String(p.id) && x.plotting_role === 'plan') : null;   // its Plan table too
    if (planPart) parts.unshift(planPart);
    const partial = parts.filter(x => x.by_area).map(x => flName(x));
    const name = (String(p.name).replace(/[^A-Za-z0-9 _-]/g, '_').replace(/^[^A-Za-z]+/, '') || 'Plotting').slice(0, 52);
    const file = await flDownload({ format: 'gdb', epsg: code, name, gdb: name, geometry_type: p.geometry_type, fields: [], layers: parts.map(x => flOneSpec(x, xy)) }, `${name}.zip`);
    topMsg(`${p.alias || p.name}: exported to ${file} with its relationship classes (${GRID_NAME[code] || code})${partial.length ? `. ${partial.join(', ')}: only the shapes loaded for the view` : ''}.`);
  }
  // Export a layer (KLAES, or read from any source) To File Geodatabase / To Shapefile: downloaded, in the card's system.
  async function gdbExportLayer(l, format) {
    const code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
    if (pltType(l.geometry_type)) throw new Error('Export its Points, Lines or Polygon, or Save to this computer in its group menu.');
    const spec = flOneSpec(l, xy), file = await flDownload(Object.assign({ format, epsg: code, gdb: format === 'gdb' ? spec.name : null, feature_dataset: null }, spec), `${spec.name}.zip`);
    topMsg(`${flName(l)}: exported to ${format === 'gdb' ? 'a File Geodatabase' : 'a Shapefile'} (${file}, ${GRID_NAME[code] || code}).`);
  }
  function srcExportItems(n) {
    const read = async () => { const fc = await catRead(n); if (!fc || !fc.features.length) throw new Error(`${n.name}: no shapes.`); return fcAsLayer(fc, dbShort(n.name)); };
    return [{ head: 'Export' },
      { label: 'To KLAES (Import)…', icon: 'fa-file-import', run: async () => { try { gdbImportOne(await read(), n.name); } catch (e) { topMsg(e.message); } } },
      { label: 'To File Geodatabase…', icon: 'fa-database', run: async () => { try { await gdbExportLayer(await read(), 'gdb'); } catch (e) { topMsg(e.message); } } },
      { label: 'To Shapefile…', icon: 'fa-file-lines', run: async () => { try { await gdbExportLayer(await read(), 'shp'); } catch (e) { topMsg(e.message); } } }];
  }
  // Export the KLAES geodatabase's feature classes (ticked) To File Geodatabase: one .gdb, each class in its dataset.
  function gdbExportKlaes() {
    const ls = FL.filter(l => !l.local && !l.portal && !pltType(l.geometry_type));
    if (!ls.length) { topMsg('The KLAES geodatabase has no feature classes yet.'); return; }
    const p = flDialog('<i class="fas fa-database" style="color:#1d4ed8"></i> Export To File Geodatabase', `<label>Geodatabase name<input type="text" data-g maxlength="60" value="KLAES_Export"></label>
      <div class="cw-pvtable" style="max-height:300px">${ls.map(l => `<label style="display:flex;gap:6px;align-items:center;font-weight:500;padding:2px 4px"><input type="checkbox" data-l="${l.id}" checked style="width:auto"> ${esc(flName(l))} <small style="color:#64748b">${l.features.features.length} shape(s)${l.versioned ? ' · as ' + esc(verCur().full_name) : ''}</small></label>`).join('')}</div>
      <p class="spc-fl-note" style="margin:0">In ${esc(GRID_NAME[gridCode()] || gridCode())}. Names are kept; a plotting layer's parts go as three classes.</p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Export</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const pick = ls.filter(l => p.querySelector(`[data-l="${l.id}"]`).checked), g = p.querySelector('[data-g]').value.trim(), code = gridCode(), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(3));
      if (!pick.length) { p.err('Tick at least one feature class.'); return; }
      ev.currentTarget.disabled = true;
      try { const f = await flDownload({ kind: 'geodatabase', epsg: code, gdb: g, layers: pick.map(l => ({ ...flOneSpec(l, xy), feature_dataset: l.feature_dataset || null })) }, `${g}.zip`); p.close(); topMsg(`${g}.gdb exported: ${pick.length} feature class(es) (${f}).`); }
      catch (e) { p.err(e.message); ev.currentTarget.disabled = false; }
    };
  }
  // Import a layer into KLAES as a new feature class (its shapes too).
  function gdbImportOne(src, label) {
    const gs = flSrvGdbs();
    const p = flDialog('<i class="fas fa-file-import" style="color:#1d4ed8"></i> Feature Class To Feature Class (Import)', `<p class="spc-fl-note" style="margin:0">Input: <b>${esc(label || src.name)}</b> · ${src.features.features.length.toLocaleString()} ${src.geometry_type} shape(s) · ${src.fields.length} field(s). Multi-part shapes are split.</p>
      <label>Output Feature Class<input type="text" data-n maxlength="60" value="${esc(src.name)}"></label>
      <label>Geodatabase on the KLAES server<select data-g><option value="">(none: KLAES server)</option>${gs.map(g => `<option>${esc(g)}</option>`).join('')}</select></label>
      <label data-fdl hidden>Feature dataset<select data-fd></select></label>
      <div class="cw-pvtable" style="max-height:180px"><table class="spc-fl-t"><thead><tr><th>Field</th><th>Type</th><th>From</th></tr></thead><tbody>${src.fields.map(f => `<tr><td>${esc(f.name)}</td><td>${esc((FL_TYPES[f.type] || [f.type])[0])}</td><td>${esc(f.alias || f.name)}</td></tr>`).join('') || '<tr><td colspan="3">No fields.</td></tr>'}</tbody></table></div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Import</button>', true);
    const g = p.querySelector('[data-g]'), fd = p.querySelector('[data-fd]');
    g.onchange = () => { const ds = g.value ? flSrvDatasets(g.value) : []; p.querySelector('[data-fdl]').hidden = !g.value; fd.innerHTML = '<option value="">(none)</option>' + ds.map(x => `<option>${esc(x)}</option>`).join(''); };
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget; b.disabled = true;
      try {
        if (src.features.features.length > 20000) throw new Error('At most 20,000 shapes in one import.');
        const j = await flFetch(FL_URL + '/import', { method: 'POST', json: { name: p.querySelector('[data-n]').value.trim(), alias: null, geometry_type: src.geometry_type, color: LYR_COLOURS[FL.length % LYR_COLOURS.length],
          fields: src.fields, geodatabase: g.value || null, feature_dataset: fd.value || null, features: src.features.features.map(f => ({ geometry: f.geometry, properties: f.properties })) } });
        const l = j.layer; FL.push(l); flAddMapLayer(l); flEntry(l); applyVis(ENTRY[flKey(l)]); applyOrder(); renderToc(); flTargetUi();
        p.close(); topMsg(`${l.name}: imported into KLAES, ${j.imported.toLocaleString()} shape(s)${j.skipped ? `, ${j.skipped} skipped (not a ${l.geometry_type})` : ''}${j.blank_values ? `, ${j.blank_values} value(s) left blank (did not fit the field)` : ''}.`);
      } catch (e) { p.err(e.message); b.disabled = false; }
    };
  }
  /* Import to KLAES Server (user, 2026-11-28): a whole File Geodatabase in one go. Every feature class comes in, kept
   | together in a KLAES server geodatabase named after the .gdb (Dump.gdb → Dump.gdb), each in its own feature dataset,
   | and is registered as versioned when asked, so the versions are worked from that geodatabase's own menu. */
  const gdbSafeName = (x, fb) => (String(x || '').replace(/\.gdb$/i, '').replace(/[^A-Za-z0-9 _-]/g, '_').replace(/^[^A-Za-z]+/, '') || fb).slice(0, 60);
  async function gdbImportAll(n) {
    let cat; try { cat = await catGdb(n); } catch (e) { topMsg(e.message); return; }
    const ls = (cat.layers || []).filter(l => l.geometry && !/^none$/i.test(String(l.geometry)));
    const tables = (cat.layers || []).length - ls.length;
    if (!ls.length) { topMsg(`${n.name}: no feature classes to import.`); return; }
    const base = gdbSafeName(n.name, 'Imported'), have = flSrvGdbs();
    const free = nm => { if (!have.includes(nm)) return nm; let i = 2; while (have.includes(`${nm}_${i}`)) i++; return `${nm}_${i}`; };
    const exists = have.includes(base);
    const p = flDialog('<i class="fas fa-file-import" style="color:#1d4ed8"></i> Import to KLAES Server',
      `<p class="spc-fl-note" style="margin:0">From <b>${esc(n.name)}</b>: ${ls.length} feature class(es)${tables ? `, ${tables} table(s) left out` : ''}.</p>
       <div class="cw-pvtable" style="max-height:220px">${ls.map((l, i) => `<label style="display:flex;gap:6px;align-items:center;font-weight:500;padding:2px 4px"><input type="checkbox" data-i="${i}" checked style="width:auto"> ${esc(l.name)} <small style="color:#64748b">${esc(geomOfName(l.geometry))}${l.dataset ? ' · ' + esc(l.dataset) : ''}${l.count != null ? ' · ' + Number(l.count).toLocaleString() : ''}</small></label>`).join('')}</div>
       ${exists ? `<fieldset style="border:1px solid #e2e8f0;border-radius:6px;padding:6px 10px;margin:0"><legend style="font-size:12px;font-weight:600">${esc(base)}.gdb is already on the KLAES server</legend>
         <label style="display:block"><input type="radio" name="gim" value="new" checked style="width:auto"> Import as a new geodatabase</label>
         <label style="display:block"><input type="radio" name="gim" value="add" style="width:auto"> Add into the existing ${esc(base)}.gdb</label>
         <label style="display:block"><input type="radio" name="gim" value="replace" style="width:auto"> Replace ${esc(base)}.gdb (its feature classes and their shapes are deleted first)</label></fieldset>` : ''}
       <label>Geodatabase on the KLAES server<input type="text" data-g maxlength="60" value="${esc(exists ? free(base) : base)}"></label>
       ${GV_URL ? `<label style="display:flex;gap:6px;align-items:center;font-weight:500"><input type="checkbox" data-reg ${VER.sa ? 'checked' : 'disabled'} style="width:auto"> Register them as versioned${VER.sa ? '' : ' (Super Admin only)'}</label>` : ''}
       ${GV_URL ? `<fieldset style="border:0;padding:0;margin:0"><legend style="font-size:12px;font-weight:600">Permission</legend>
         ${[['private', 'Private'], ['public', 'Public'], ['protected', 'Protected']].map(([v, t]) => `<label style="display:inline-flex;align-items:center;gap:4px;margin-right:12px;font-weight:500"><input type="radio" name="gacc" value="${v}" ${v === 'public' ? 'checked' : ''} style="width:auto"> ${t}</label>`).join('')}
         <p class="spc-fl-note" style="margin:2px 0 0">Private: only you (and a Super Admin) see and edit it. Public: everyone sees and edits it. Protected: everyone sees it, only you edit it.</p></fieldset>` : ''}
       <p data-prog class="spc-fl-note" style="margin:0"></p>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Import</button>', true);
    const gIn = p.querySelector('[data-g]');
    p.querySelectorAll('input[name="gim"]').forEach(r => r.onchange = () => { gIn.value = r.value === 'new' ? free(base) : base; gIn.disabled = r.value !== 'new'; });
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const pick = ls.filter((l, i) => p.querySelector(`[data-i="${i}"]`).checked), mode = (p.querySelector('input[name="gim"]:checked') || {}).value || 'new';
      const g = gdbSafeName(gIn.value.trim(), '');
      if (!pick.length) { p.err('Tick at least one feature class.'); return; }
      if (!/^[A-Za-z][A-Za-z0-9 _-]*$/.test(g)) { p.err('The geodatabase name starts with a letter; letters, digits, space, _ and - only.'); return; }
      if (mode === 'new' && have.includes(g)) { p.err(`${g}.gdb is already on the KLAES server: choose another name.`); return; }
      const reg = !!(p.querySelector('[data-reg]') || {}).checked, prog = p.querySelector('[data-prog]'), btn = ev.currentTarget;
      const access = (p.querySelector('input[name="gacc"]:checked') || {}).value || 'public';
      btn.disabled = true; p.querySelector('[data-cancel]').disabled = true;
      const done = [], skipped = [];
      try {
        if (mode === 'replace') {
          const old = FL.filter(x => !x.local && x.geodatabase === g && !x.parent_id && !x.plotting_role);
          for (const x of old) { prog.textContent = `Deleting ${x.name} from ${g}.gdb…`; await flFetch(`${FL_URL}/${x.id}`, { method: 'DELETE' }); flDropLocal(x); }
        }
        for (const l of pick) {
          prog.textContent = `Reading ${l.name} (${done.length + skipped.length + 1} of ${pick.length})…`;
          const res = await postJson(GDB_READ, JSON.stringify({ token: cat.token, layers: [l.name], bbox: null })), r = res.layers[0];
          if (r.truncated) { skipped.push(`${l.name} (more than ${Number(r.fc.features.length).toLocaleString()} shapes)`); continue; }
          const fc = toLatLon(r.fc, systemOf(r.crs), r.crs_wkt); let src;
          try { src = fcAsLayer(fc, l.name); } catch (e) { skipped.push(`${l.name} (${e.message})`); continue; }
          if (src.features.features.length > 20000) { skipped.push(`${l.name} (more than 20,000 shapes)`); continue; }
          prog.textContent = `Importing ${l.name} into ${g}.gdb…`;
          const j = await flFetch(FL_URL + '/import', { method: 'POST', json: { name: gdbSafeName(src.name, 'Layer'), alias: null, geometry_type: src.geometry_type, color: LYR_COLOURS[FL.length % LYR_COLOURS.length],
            fields: src.fields, geodatabase: g, feature_dataset: l.dataset ? gdbSafeName(l.dataset, 'Dataset').replace(/[ -]/g, '_') : null, features: src.features.features.map(f => ({ geometry: f.geometry, properties: f.properties })) } });
          const nl = j.layer; FL.push(nl); flAddMapLayer(nl); flEntry(nl); applyVis(ENTRY[flKey(nl)]);
          if (reg) { try { await flFetch(`${GV_URL}/layers/${nl.id}/register`, { method: 'POST' }); nl.versioned = true; } catch (e) { skipped.push(`${nl.name} not registered (${e.message})`); } }
          if (access !== 'public') { try { await flFetch(`${GV_URL}/layers/${nl.id}/access`, { method: 'PUT', json: { access } }); nl.restricted = true; } catch (e) { skipped.push(`${nl.name}: permission not set (${e.message})`); } }
          done.push(`${nl.name} (${Number(j.imported).toLocaleString()})`);
        }
      } catch (e) { p.err((done.length ? `Imported ${done.join(', ')}, then: ` : '') + e.message); btn.disabled = false; p.querySelector('[data-cancel]').disabled = false; applyOrder(); renderToc(); flTargetUi(); return; }
      if (reg && GV_URL) { try { await verLoad(); } catch (_) { /* the toolbar refreshes itself later */ } }
      applyOrder(); renderToc(); flTargetUi(); p.close();
      const rf = document.querySelector('[data-cw-refresh]'); if (rf) rf.click();   // the Data Catalog, when open, shows the new geodatabase
      topMsg(`${g}.gdb on the KLAES server: ${done.length} feature class(es) imported${reg ? ' and registered as versioned' : ''}${access !== 'public' ? `, ${access}` : ''}${skipped.length ? '; left out: ' + skipped.join('; ') : ''}.`);
    };
  }
  // Takes a deleted layer off this page (map, Layers list, attribute table).
  function flDropLocal(x) {
    flRemoveMapLayer(x); const i = FL.indexOf(x); if (i >= 0) FL.splice(i, 1);
    const k = flKey(x), g = groupOf(k); if (g) g.keys.splice(g.keys.indexOf(k), 1); delete ENTRY[k];
    if (ATTR && ATTR.e.fl === x) closeAttr();
  }
  // A feature dataset (a group of layers) in a KLAES server geodatabase: New ▸ Feature Class into it, and Manage ▸
  // Register As Versioned for the whole group, as ArcGIS (Kunle, 2026-11-28). Registered, every layer in it is, and a
  // layer made in it later is registered too (the server does that). Register is offered only when it is not
  // registered, Unregister only when it is.
  // A menu item that opens a submenu beside itself (New ▸, Manage ▸, Version Manager ▸): read where the row is before the
  // menu is redrawn, then open the submenu at its right edge.
  const subMenu = items => ({ keep: true, run: b => { const r = b.getBoundingClientRect(); showMenu(items, null, { clientX: r.right - 4, clientY: r.top - 4 }); } });
  function srvDatasetItems(n, closeCatalog) {
    const ds = SRV_DS.find(x => x.geodatabase === n.g && x.name === n.fd);
    const ls = FL.filter(x => !x.local && x.geodatabase === n.g && x.feature_dataset === n.fd && !x.parent_id && !x.plotting_role);
    const reg = ds ? !!ds.versioned : !!(ls.length && ls.every(x => x.versioned));
    const sa = !!(GV_URL && VER.sa);
    const go = async on => {
      try { const j = await flFetch(`${GV_URL}/datasets/register`, { method: on ? 'POST' : 'DELETE', json: { geodatabase: n.g, name: n.fd } });
        ls.forEach(x => { x.versioned = on; }); await srvDatasetsLoad(); try { await verLoad(); await verReload(true); } catch (_) { /* the toolbar shows it */ }
        topMsg(`${n.fd}: ${on ? 'registered as versioned' : 'unregistered'} with its ${j.classes} layer(s)${on ? '; layers made in it later are registered too' : ''}.`);
      } catch (e) { topMsg(e.message); }
    };
    return [
      { label: 'New', icon: 'fa-plus', hint: '▸', ...subMenu([{ head: 'New' }, { label: 'Feature Class…', icon: 'fa-table-cells', hint: 'a layer in ' + n.fd, run: () => { closeCatalog(); catNewClass(n); } }]) },
      ...(GV_URL ? [{ label: 'Manage', icon: 'fa-sliders', hint: '▸ ' + (reg ? 'registered' : 'not registered'), ...subMenu([{ head: 'Manage' },
        { label: 'Register As Versioned…', icon: 'fa-code-branch', disabled: reg || !sa, hint: !sa ? 'Super Admin' : reg ? 'registered' : `the group and its ${ls.length} layer(s)`, run: () => go(true) },
        { label: 'Unregister As Versioned', icon: 'fa-link-slash', disabled: !reg || !sa, hint: !sa ? 'Super Admin' : '', run: () => go(false) }]) }] : []), '-'];
  }
  // Import > Feature Class (single / multiple): the layers on the map read from files or other databases.
  function gdbImportDialog(multi) {
    const srcs = LYR.filter(x => x.fc && x.fc.features && x.fc.features.length);
    if (!srcs.length) { topMsg('Add the Shapefile, File Geodatabase class, GeoJSON or KML to the map first (Add layer, or Data Catalog › Add to map), then import it. A catalog item can also be right-clicked › Export › To KLAES.'); return; }
    const p = flDialog(`<i class="fas fa-file-import" style="color:#1d4ed8"></i> Import Feature Class (${multi ? 'multiple' : 'single'})`, `<p class="spc-fl-note" style="margin:0">Input: layers on the map read from files or databases. Each becomes a new KLAES feature class with its own name.</p>
      <div class="cw-pvtable" style="max-height:280px">${srcs.map((x, i) => `<label style="display:flex;gap:6px;align-items:center;font-weight:500;padding:2px 4px"><input type="${multi ? 'checkbox' : 'radio'}" name="imsrc" data-i="${i}" ${i === 0 ? 'checked' : ''} style="width:auto"> ${esc(x.name)} <small style="color:#64748b">${x.fc.features.length.toLocaleString()} shape(s)</small></label>`).join('')}</div>`,
      `<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>${multi ? 'Import' : 'Next…'}</button>`, true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const pick = [...p.querySelectorAll('[data-i]:checked')].map(i => srcs[+i.dataset.i]);
      if (!pick.length) { p.err('Tick at least one layer.'); return; }
      if (!multi) { let one; try { one = fcAsLayer(pick[0].fc, pick[0].name); } catch (e) { p.err(e.message); return; } p.close(); gdbImportOne(one, pick[0].name); return; }
      ev.currentTarget.disabled = true; const done = [];
      try {
        for (const x of pick) { const s = fcAsLayer(x.fc, x.name);
          const j = await flFetch(FL_URL + '/import', { method: 'POST', json: { name: s.name, geometry_type: s.geometry_type, color: LYR_COLOURS[FL.length % LYR_COLOURS.length], fields: s.fields, features: s.features.features } });
          const l = j.layer; FL.push(l); flAddMapLayer(l); flEntry(l); applyVis(ENTRY[flKey(l)]); done.push(`${l.name} (${j.imported})`); }
        applyOrder(); renderToc(); flTargetUi(); p.close(); topMsg(`Imported into KLAES: ${done.join(', ')}.`);
      } catch (e) { applyOrder(); renderToc(); p.err((done.length ? `Imported ${done.join(', ')}, then: ` : '') + e.message); ev.currentTarget.disabled = false; }
    };
  }
  // Administer Geodatabase on an ArcGIS connection: read only (decision 1: ArcGIS data is not changed from KLAES).
  async function arcAdmin(n) {
    const j = await flFetch(`${GDBC_URL}/${n.c.id}/admin`);
    let tab = 'versions';
    const p = flDialog(`<i class="fas fa-screwdriver-wrench" style="color:#1d4ed8"></i> Geodatabase Administration · ${esc(n.name)} (read only)`,
      `<div class="spc-fl-tabs" role="tablist">${['versions', 'connections', 'locks'].map(t => `<button type="button" data-t="${t}">${t[0].toUpperCase() + t.slice(1)}</button>`).join('')}</div><div data-body></div>
       <p class="spc-fl-note" style="margin:0">${j.kind === 'esri_sde' ? 'The versions, connections and locks of this geodatabase.' : 'Not an enterprise geodatabase: no versions, connections or locks to show.'}</p>`,
      '<button type="button" class="ok" data-cancel>Close</button>');
    p.querySelector('.spc-fl-dlg').classList.add('wide');
    const tbl = (h, rows) => `<div class="cw-pvtable" style="max-height:340px"><table class="spc-fl-t"><thead><tr><th>S/N</th>${h.map(x => `<th>${x}</th>`).join('')}</tr></thead><tbody>${rows.map((r, i) => `<tr><td>${i + 1}</td>${r.map(v => `<td>${esc(v ?? '')}</td>`).join('')}</tr>`).join('') || `<tr><td colspan="${h.length + 1}">None.</td></tr>`}</tbody></table></div>`;
    const draw = () => { p.querySelectorAll('[data-t]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.t === tab)));
      p.querySelector('[data-body]').innerHTML = tab === 'versions' ? tbl(['Name', 'Owner', 'Parent', 'Access', 'Created', 'Description'], (j.versions || []).map(v => [v.name, v.owner, v.parent, v.access, String(v.created || '').slice(0, 16), v.description]))
        : tab === 'connections' ? tbl(['ID', 'User Name', 'Client Machine', 'Direct', 'Date'], (j.connections || []).map(c => [c.sde_id, c.user, c.machine, c.direct === null ? '' : c.direct ? 'Yes' : 'No', String(c.start || '').slice(0, 16)]))
          : tbl(['ID', 'User', 'Kind', 'On', 'Lock'], (j.locks || []).map(l => [l.sde_id, l.user, l.kind, l.on, l.type])); };
    p.querySelectorAll('[data-t]').forEach(b => b.onclick = () => { tab = b.dataset.t; draw(); });
    p.querySelector('[data-cancel]').onclick = p.close;
    draw();
  }

  /* ---------- Replication (phase 4, Recording 107: "a copy on your own PC for the weekend"). Create Replica makes a
   | private version for the copy and writes its feature classes into a File Geodatabase (each record carries KLAES_FID);
   | edit it anywhere offline (ArcMap, QGIS, the desktop app); Synchronize Changes sends it back: deletions, new
   | records and changes become edits in the replica's version, optionally reconciled, and the synchronised copy
   | replaces the .gdb. A Super Admin posts the version as any other. ---------- */
  const repGdbName = r => 'Replica_' + r.name;
  // The replica's classes as a File Geodatabase: in its coordinate system, with KLAES_FID on every record.
  function repSpec(rep, layers, fidField) {
    const code = String(rep.epsg), xy = c => toXY(code, c[0], c[1]).map(n => +n.toFixed(4));
    return { kind: 'geodatabase', epsg: code, gdb: repGdbName(rep), layers: layers.map(L => ({ name: L.name, geometry_type: L.geometry_type, feature_dataset: L.feature_dataset || null,
      fields: [{ name: fidField, type: 'integer', alias: 'KLAES feature id (do not change)' }, ...L.fields.map(f => ({ name: f.name, type: f.type, alias: f.alias || null, domain: f.domain || null, default: f.default ?? null }))],
      subtypes: L.subtypes || null, features: L.features.map(f => ({ geometry: mapCoords(f.geometry, xy), properties: Object.assign({}, f.properties, { [fidField]: f.fid }) })) })) };
  }
  // Pictures (2026-11-27): a picture field holds the picture's file name; the pictures sit in Replica_<name>_Pictures.
  const repPicDir = r => repGdbName(r) + '_Pictures';
  const repPicCount = layers => layers.reduce((n, L) => n + (L.pictures || []).length, 0);
  async function repWritePictures(rep, layers, dir) {
    try { await dir.removeEntry(repPicDir(rep), { recursive: true }); } catch (_) { /* not there yet */ }
    if (!repPicCount(layers)) return 0;
    const pd = await dir.getDirectoryHandle(repPicDir(rep), { create: true });
    let n = 0;
    for (const L of layers) for (const p of L.pictures || []) {
      const r = await fetch(`${GV_URL}/versions/${rep.version_id}/features/${p.fid}/attachment/${encodeURIComponent(p.field)}?layer=${L.id}`, { credentials: 'same-origin' });
      if (!r.ok) continue;
      const w = await (await pd.getFileHandle(p.name, { create: true })).createWritable();
      await w.write(await r.blob()); await w.close(); n++;
    }
    return n;
  }
  async function repWrite(rep, layers, fidField, dir) {
    const spec = repSpec(rep, layers, fidField), pics = repPicCount(layers);
    if (dir) {
      let ok = (await dir.queryPermission({ mode: 'readwrite' })) === 'granted';
      if (!ok) ok = (await dir.requestPermission({ mode: 'readwrite' }).catch(() => 'denied')) === 'granted';
      if (ok) {
        const j = await flDownload(Object.assign({ as: 'files' }, spec));
        try { await dir.removeEntry(repGdbName(rep) + '.gdb', { recursive: true }); } catch (_) { /* not there yet */ }
        await flWriteFiles(dir, j.files || [], false);
        const n = await repWritePictures(rep, layers, dir);
        await flHandle('replica-' + rep.id, dir);
        return `…\\${dir.name}\\${repGdbName(rep)}.gdb${n ? ` (+ ${n} picture(s) in ${repPicDir(rep)})` : ''}`;
      }
    }
    const got = await flDownload(spec, repGdbName(rep) + '.zip');
    if (pics) {   // the pictures as a second zip: unzip it beside the .gdb
      const r = await fetch(`${GV_URL}/replicas/${rep.id}/pictures`, { credentials: 'same-origin' });
      if (r.ok) { save(await r.blob(), repPicDir(rep) + '.zip'); return `Downloads: ${got} + ${repPicDir(rep)}.zip (unzip both into one folder)`; }
    }
    return 'Downloads: ' + got;
  }
  async function repCreateDialog() {
    await verLoad().catch(() => {});
    const ls = FL.filter(l => !l.local && l.versioned), par = l => l.parent_id ? FLP.find(x => String(x.id) === String(l.parent_id)) : null;
    if (!ls.length) { topMsg('Create Replica copies feature classes and tables registered as versioned: register one first (Data Catalog › feature class › Manage › Register As Versioned).'); return; }
    const vs = VER.list, cur = VER.hist ? 1 : VER.id, code = gridCode();
    const p = flDialog('<i class="fas fa-clone" style="color:#1d4ed8"></i> Create Replica', `<p class="spc-fl-note" style="margin:0">A copy for working away from KLAES (two-way). A private version is made for it; edit the .gdb anywhere, then Synchronize Changes. Nothing is locked: others keep working.</p>
      <div class="spc-fl-g"><label>Replica name<input type="text" data-n maxlength="41" placeholder="e.g. Weekend_Kunle"></label>
        <label>From version<select data-v>${vs.map(v => `<option value="${v.id}" ${v.id === cur ? 'selected' : ''}>${esc(v.full_name)}</option>`).join('')}</select></label>
        <label>Coordinate system<select data-e>${Object.entries(GRID_NAME).map(([c, t]) => `<option value="${c}" ${String(c) === String(code) ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></label></div>
      <b style="font-size:13px">Feature classes and tables (versioned)</b>
      <div class="cw-pvtable" style="max-height:220px">${ls.map(l => `<label style="display:flex;gap:6px;align-items:center;font-weight:500;padding:2px 4px"><input type="checkbox" data-l="${l.id}" checked style="width:auto"> ${esc(par(l) ? (par(l).alias || par(l).name) + ' › ' : '')}${esc(flName(l))}${flIsTable(l) ? ' <span class="spc-fl-note">(table)</span>' : ''}</label>`).join('')}</div>
      <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-dir ${flCanPick() ? '' : 'disabled'} style="width:auto"> Write it into a folder on this computer${flCanPick() ? ' (chosen next)' : ' (needs Edge / Chrome on https: downloaded instead)'}</label>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Create</button>', true);
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget, ids = ls.filter(l => p.querySelector(`[data-l="${l.id}"]`).checked).map(l => l.id);
      let dir = null;
      if (p.querySelector('[data-dir]').checked) { try { dir = await window.showDirectoryPicker({ mode: 'readwrite' }); } catch (_) { return; } }
      b.disabled = true;
      try {
        const j = await flFetch(GV_URL + '/replicas', { method: 'POST', json: { name: p.querySelector('[data-n]').value.trim(), parent_id: +p.querySelector('[data-v]').value, layers: ids, epsg: p.querySelector('[data-e]').value } });
        const where = await repWrite(j.replica, j.layers, j.fid_field, dir);
        p.close(); await verLoad().catch(() => {});
        topMsg(`Replica ${j.replica.name} made (version ${j.replica.version}): ${repGdbName(j.replica)}.gdb with ${j.layers.length} feature class(es) / table(s) → ${where}.`);
      } catch (e) { p.err(e.message); b.disabled = false; }
    };
  }
  // The .gdb read back on the server (zipped here when it is a folder), each class turned to latitude / longitude.
  async function repReadGdb(src, rep) {
    let blob, label;
    if (src.kind === 'dir') {
      const h = await src.dir.getDirectoryHandle(repGdbName(rep) + '.gdb').catch(() => null);
      if (!h) throw new Error(`${repGdbName(rep)}.gdb is not in …\\${src.dir.name}.`);
      const parts = {}; for await (const [name, e] of h.entries()) if (e.kind === 'file') parts[h.name + '/' + name] = new Uint8Array(await (await e.getFile()).arrayBuffer());
      blob = await zipDeflate(parts); label = h.name + '.zip';
    } else { blob = src.file; label = src.file.name; }
    const fd = new FormData(); fd.append('gdb', blob, label); fd.append('tables', '1');   // a replica's tables come back too
    const cat = await postJson(GDB_URL, fd), names = (cat.layers || []).map(x => x.name), want = {};
    rep.layers.forEach(L => { const hit = names.find(x => x.toLowerCase() === L.name.toLowerCase()); if (hit) want[hit] = L.id; });
    if (!Object.keys(want).length) throw new Error(`None of the replica's feature classes / tables (${rep.layers.map(x => x.name).join(', ')}) is in ${label}.`);
    const res = await postJson(GDB_READ, JSON.stringify({ token: cat.token, layers: Object.keys(want), bbox: null })), out = {};
    for (const L of res.layers) {
      if (L.truncated) throw new Error(`${L.name} has more records than can be synchronised at once (${L.count}).`);
      const fc = L.table ? L.fc : toLatLon(L.fc, systemOf(L.crs), L.crs_wkt);   // a table's rows have no shape
      out[want[L.name]] = fc.features.map(f => { const pr = f.properties || {}, fk = Object.keys(pr).find(k => k.toLowerCase() === 'klaes_fid');
        return { fid: fk && pr[fk] !== null && pr[fk] !== '' ? +pr[fk] : null, geometry: f.geometry, properties: pr }; });
    }
    await repSendPictures(src, rep, out);
    return out;
  }
  // A picture field whose file name is not the one KLAES gave it is a new picture: sent from Replica_<name>_Pictures
  // (the folder, or the pictures chosen with a zip) and the field then carries its stored path.
  async function repSendPictures(src, rep, out) {
    const safe = s => String(s).replace(/[^A-Za-z0-9_-]/g, '_');
    let pd = null;
    if (src.kind === 'dir') pd = await src.dir.getDirectoryHandle(repPicDir(rep)).catch(() => null);
    const chosen = {}; (src.pics || []).forEach(f => { chosen[f.name.toLowerCase()] = f; });
    for (const L of rep.layers) {
      const fields = L.pictures || [], rows = out[L.id];
      if (!fields.length || !rows) continue;
      for (const row of rows) for (const fn of fields) {
        const k = Object.keys(row.properties).find(x => x.toLowerCase() === fn.toLowerCase());
        const v = k ? String(row.properties[k] ?? '').trim() : '';
        if (!v) continue;
        const given = row.fid !== null && new RegExp(`^${safe(L.name)}_${row.fid}_${fn}\\.(jpe?g|png|webp)$`, 'i').test(v);
        if (given) continue;   // unchanged
        const file = pd ? await pd.getFileHandle(v).then(h => h.getFile()).catch(() => null) : chosen[v.toLowerCase()];
        if (!file) throw new Error(`${L.name}: picture ${v} is not in ${repPicDir(rep)}${pd ? '' : ' (choose the new pictures with the zip)'}.`);
        const fd = new FormData(); fd.append('file', file, v);
        const j = await postJson(`${GV_URL}/replicas/${rep.id}/pictures`, fd);
        row.properties[k] = j.path;
      }
    }
  }
  async function repSyncDialog(repId) {
    let j; try { j = await flFetch(GV_URL + '/replicas'); } catch (e) { topMsg(e.message); return; }
    const reps = (j.replicas || []).filter(r => r.status === 'out');
    if (!reps.length) { topMsg('You have no replicas: Create Replica first.'); return; }
    const p = flDialog('<i class="fas fa-cloud-arrow-up" style="color:#1d4ed8"></i> Synchronize Changes', `<label>Replica<select data-r>${reps.map(r => `<option value="${r.id}" ${r.id === repId ? 'selected' : ''}>${esc(r.name)} · ${esc(r.version)}${r.last_sync ? ' · last ' + esc(String(r.last_sync).slice(0, 16)) : ''}</option>`).join('')}</select></label>
      <fieldset style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;display:grid;gap:4px"><legend style="font-weight:700;font-size:13px;padding:0 4px">The replica's .gdb</legend>
        <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="radio" name="rsrc" value="dir" ${flCanPick() ? 'checked' : 'disabled'} style="width:auto"> The folder that holds Replica_….gdb (it is replaced by the synchronised copy)</label>
        <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="radio" name="rsrc" value="zip" ${flCanPick() ? '' : 'checked'} style="width:auto"> A zip of the .gdb folder (the synchronised copy is downloaded)</label>
        <input type="file" data-zip accept=".zip" hidden>
        <label data-picsl hidden style="font-weight:500">New pictures (only those given new file names in Replica_…_Pictures)<input type="file" data-pics accept=".jpg,.jpeg,.png,.webp" multiple></label></fieldset>
      <label style="display:flex;align-items:center;gap:6px;font-weight:500"><input type="checkbox" data-rec checked style="width:auto"> Reconcile with the parent version afterwards (bring in others' posted work)</label>
      <label>A feature changed on both sides keeps<select data-pol><option value="target">the parent's (target version)</option><option value="edit">mine (edit version)</option></select></label>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>Synchronize</button>', true);
    const zipIn = p.querySelector('[data-zip]');
    const picsL = p.querySelector('[data-picsl]'), hasPics = reps.some(r => r.layers.some(x => (x.pictures || []).length));
    const showZip = () => { const z = p.querySelector('[name=rsrc]:checked').value === 'zip'; zipIn.hidden = !z; picsL.hidden = !z || !hasPics; };
    p.querySelectorAll('[name=rsrc]').forEach(r => r.onchange = showZip);
    showZip();
    p.querySelector('[data-cancel]').onclick = p.close;
    p.querySelector('[data-save]').onclick = async ev => {
      const b = ev.currentTarget, rep = reps.find(r => r.id === +p.querySelector('[data-r]').value), kind = p.querySelector('[name=rsrc]:checked').value;
      let src;
      if (kind === 'dir') { let dir = await flHandle('replica-' + rep.id); try { if (!dir) dir = await window.showDirectoryPicker({ mode: 'readwrite' }); } catch (_) { return; } src = { kind, dir }; }
      else { if (!zipIn.files[0]) { p.err('Choose the zip of the .gdb folder.'); return; } src = { kind, file: zipIn.files[0], pics: [...p.querySelector('[data-pics]').files] }; }
      b.disabled = true; p.err('');
      try {
        topMsg(`Reading ${repGdbName(rep)}.gdb…`);
        const layers = await repReadGdb(src, rep);
        const r = await flFetch(`${GV_URL}/replicas/${rep.id}/synchronize`, { method: 'POST', json: { layers, reconcile: p.querySelector('[data-rec]').checked, policy: p.querySelector('[data-pol]').value } });
        const where = await repWrite(r.replica, r.layers, r.fid_field, src.kind === 'dir' ? src.dir : null);
        p.close(); await verLoad().catch(() => {}); if (VER.id === rep.version_id) await verReload(true);
        const c = r.changes;
        topMsg(`${rep.name} synchronised: ${c.inserted} added, ${c.updated} changed, ${c.deleted} deleted in ${r.replica.version}${r.reconcile ? `; reconciled (${r.reconcile.pulled} from the parent, ${r.reconcile.conflicts} conflict(s))` : ''}. The synchronised copy → ${where}.`);
      } catch (e) { p.err(e.message); b.disabled = false; }
    };
  }
  async function repTab(body, dlg) {
    body.innerHTML = '<p class="spc-fl-note"><i class="fas fa-spinner fa-spin"></i> Reading…</p>';
    let j; try { j = await flFetch(GV_URL + '/replicas'); } catch (e) { body.innerHTML = `<p class="spc-fl-note" style="color:#b91c1c">${esc(e.message)}</p>`; return; }
    const reps = j.replicas || [];
    body.innerHTML = `<div class="cw-pvtable" style="max-height:300px"><table class="spc-fl-t"><thead><tr><th>S/N</th><th>Name</th><th>Version</th><th>Feature classes</th><th>Owner</th><th>Status</th><th>Last synchronised</th><th></th></tr></thead><tbody>
      ${reps.map((r, i) => `<tr><td>${i + 1}</td><td>${esc(r.name)}</td><td>${esc(r.version)}</td><td>${esc(r.layers.map(x => x.name).join(', '))}</td><td>${esc(r.owner || '')}</td><td>${r.status === 'out' ? 'Checked out' : 'Unregistered'}</td><td>${esc(r.last_sync ? String(r.last_sync).slice(0, 16) : '—')}</td>
        <td style="white-space:nowrap">${r.status === 'out' ? `<button type="button" class="spc-lp-btn" data-sync="${r.id}" title="Synchronize Changes"><i class="fas fa-cloud-arrow-up"></i></button><button type="button" class="spc-lp-btn" data-get="${r.id}" title="Get the replica again (another computer)"><i class="fas fa-download"></i></button><button type="button" class="spc-lp-btn" data-ver="${r.version_id}" title="Change to its version"><i class="fas fa-right-left"></i></button><button type="button" class="spc-lp-btn danger" data-un="${r.id}" title="Unregister Replica (its version stays)"><i class="fas fa-link-slash"></i></button>` : ''}</td></tr>`).join('') || '<tr><td colspan="8">No replicas yet.</td></tr>'}</tbody></table></div>
      <div style="display:flex;gap:6px;margin-top:8px"><button type="button" class="spc-lp-btn" data-new><i class="fas fa-clone"></i> Create Replica…</button></div>
      <p class="spc-fl-note">A replica's edits sit in its own version until a Super Admin posts it. Unregister ends the replica; edits not synchronised from the .gdb are not taken in.</p>`;
    body.querySelector('[data-new]').onclick = () => { dlg.close(); repCreateDialog(); };
    body.querySelectorAll('[data-sync]').forEach(b => b.onclick = () => { dlg.close(); repSyncDialog(+b.dataset.sync); });
    body.querySelectorAll('[data-ver]').forEach(b => b.onclick = async () => { await verSet(+b.dataset.ver); });
    body.querySelectorAll('[data-get]').forEach(b => b.onclick = async () => { try { const d = await flFetch(`${GV_URL}/replicas/${b.dataset.get}/data`); let dir = null;
      if (flCanPick()) { try { dir = await window.showDirectoryPicker({ mode: 'readwrite' }); } catch (_) { return; } } topMsg(`Replica ${d.replica.name} → ${await repWrite(d.replica, d.layers, d.fid_field, dir)}.`); } catch (e) { topMsg(e.message); } });
    body.querySelectorAll('[data-un]').forEach(b => b.onclick = async () => { if (!window.confirm('Unregister this replica? Its version stays; the .gdb can no longer be synchronised.')) return;
      try { await flFetch(`${GV_URL}/replicas/${b.dataset.un}`, { method: 'DELETE' }); repTab(body, dlg); } catch (e) { topMsg(e.message); } });
  }
  async function repManager() {
    const p = flDialog('<i class="fas fa-boxes-stacked" style="color:#1d4ed8"></i> Manage Replicas', '<div data-body></div>', '<button type="button" class="ok" data-cancel>Close</button>');
    p.querySelector('.spc-fl-dlg').classList.add('wide');
    p.querySelector('[data-cancel]').onclick = p.close;
    repTab(p.querySelector('[data-body]'), p);
  }
  (function gapsInit() {
    if (!GV_URL) return;
    if (!FL_PORTAL) srvDatasetsLoad();   // feature datasets are KLAES only; replicas are on the portal too (2026-11-27)
    // Distributed Geodatabase buttons on the Versioning toolbar.
    if ($('repCreate')) $('repCreate').onclick = () => repCreateDialog();
    if ($('repSync')) $('repSync').onclick = () => repSyncDialog();
    if ($('repManage')) $('repManage').onclick = () => repManager();
  })();

  // The Catalog button, beside Add layer.
  if ($('addLayerBtn') && !$('catalogBtn')) {
    const cb = document.createElement('button');
    cb.type = 'button'; cb.className = 'mb'; cb.id = 'spc-catalogBtn'; cb.title = 'Data Catalog: KLAES layers and domains, Kano GIS, layers on this computer, folders and geodatabases';
    cb.innerHTML = '<i class="fas fa-folder-tree"></i> Data Catalog';
    $('addLayerBtn').after(cb);
    cb.onclick = () => openCatalogWindow().catch(e => topMsg('The Data Catalog could not open: ' + e.message));
    if (!GIS_ADMIN) { cb.disabled = true; cb.title = `Data Catalog: ${GIS_ADMIN_ONLY}`; }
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
    if (el.type === 'title' || el.type === 'text') return loText(el.x, el.y, dynText(el.text), el.size, { ...el, anchor: el.type === 'title' ? 'middle' : 'start' });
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
    const flw = f.lw ?? 0.35;
    if (flw > 0) out.push(`<rect x="${f.x}" y="${f.y}" width="${f.w}" height="${f.h}" fill="none" stroke="${esc(f.color || '#000000')}" stroke-width="${flw}"/>`);
    if (!exp) out.push(`<rect data-el="frame" x="${f.x}" y="${f.y}" width="${f.w}" height="${f.h}" fill="none" stroke="transparent" stroke-width="${(8 / LO.ppm).toFixed(3)}" pointer-events="stroke" style="cursor:move"><title>Data frame${f.name ? ' (' + esc(f.name) + ')' : ''}: drag its edge to move it; double-click for Data Frame Properties</title></rect>`);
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
      showMenu([{ label: id === 'frame' ? 'Data Frame Properties…' : 'Properties…', icon: 'fa-sliders', run: () => loProps(id) },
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
    if ($('ddpTb')) ddpUi();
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
    if (id === 'frame') { dfProps(); return; }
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
  // The map's pixel ratio for a page at this dpi (set once for a run of Data Driven Pages).
  const loRatio = dpi => Math.min(6, Math.max(1, (LO.frame.w / 25.4 * dpi) / (loFrame.clientWidth || 1)));
  // The map as drawn now, once it has loaded what it shows (a picture for the data frame).
  async function loMapShot() {
    await new Promise(r => { const t = setTimeout(r, 20000); map.once('idle', () => { clearTimeout(t); r(); }); map.triggerRepaint(); });
    return new Promise((r, j) => { map.once('render', () => { try { r(map.getCanvas().toDataURL('image/png')); } catch (e) { j(e); } }); map.triggerRepaint(); });
  }
  // The page drawn to a canvas, the map picture in the data frame.
  async function loPageCanvas(href, dpi) {
    const [W, H] = loWH(), pw = Math.round(W / 25.4 * dpi), ph = Math.round(H / 25.4 * dpi);
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${pw}" height="${ph}" viewBox="0 0 ${W} ${H}">${loSvgBody(true, href)}</svg>`;
    const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' }));
    try {
      const img = await new Promise((r, j) => { const i = new Image(); i.onload = () => r(i); i.onerror = () => j(new Error('the page could not be drawn')); i.src = url; });
      const cv = document.createElement('canvas'); cv.width = pw; cv.height = ph;
      const cx = cv.getContext('2d'); cx.fillStyle = '#fff'; cx.fillRect(0, 0, pw, ph); cx.drawImage(img, 0, 0, pw, ph);
      return { cv, pw, ph, wPt: W / 25.4 * 72, hPt: H / 25.4 * 72 };
    } finally { URL.revokeObjectURL(url); }
  }
  const loJpeg = cv => Uint8Array.from(atob(cv.toDataURL('image/jpeg', 0.9).split(',')[1]), ch => ch.charCodeAt(0));
  async function loExport(kind) {
    if (!map || LO.view !== 'layout') return;
    const dpi = kind === 'pdf' ? 200 : 300, pr0 = map.getPixelRatio();
    const sel = LO.sel; LO.sel = null; loDraw();
    topMsg('Making the export… (the map is drawn again at full size)');
    let href;
    try { map.setPixelRatio(loRatio(dpi)); href = await loMapShot(); }
    catch (e) { topMsg('The map could not be exported: ' + e.message); return; }
    finally { map.setPixelRatio(pr0); LO.sel = sel; loDraw(); }
    try {
      const pg = await loPageCanvas(href, dpi), name = `map-layout-${LO.paper}-${stamp()}`;
      if (kind === 'png') { const b = await new Promise(r => pg.cv.toBlob(r, 'image/png')); save(b, name + '.png'); }
      else save(loPdf([{ jpg: loJpeg(pg.cv), pw: pg.pw, ph: pg.ph }], pg.wPt, pg.hPt), name + '.pdf');
      topMsg(`Exported: ${name}.${kind} (${LO.paper} ${LO.orient}, ${dpi} dpi).`);
    } catch (e) { topMsg('The export failed: ' + e.message); }
  }
  // A PDF holding each page as a JPEG (one page, or every Data Driven Page in one file).
  function loPdf(pages, wPt, hPt) {
    const enc = new TextEncoder(), parts = [], offs = []; let len = 0;
    const add = x => { const b = typeof x === 'string' ? enc.encode(x) : x; parts.push(b); len += b.length; };
    const obj = (n, body) => { offs[n] = len; add(`${n} 0 obj\n`); body(); add('\nendobj\n'); };
    const w = wPt.toFixed(2), h = hPt.toFixed(2), content = `q ${w} 0 0 ${h} 0 0 cm /Im0 Do Q`, n = pages.length;
    add('%PDF-1.4\n');
    obj(1, () => add('<< /Type /Catalog /Pages 2 0 R >>'));
    obj(2, () => add(`<< /Type /Pages /Kids [${pages.map((_, i) => `${3 + i * 3} 0 R`).join(' ')}] /Count ${n} >>`));
    pages.forEach((p, i) => {
      const o = 3 + i * 3;
      obj(o, () => add(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${w} ${h}] /Resources << /XObject << /Im0 ${o + 1} 0 R >> >> /Contents ${o + 2} 0 R >>`));
      obj(o + 1, () => { add(`<< /Type /XObject /Subtype /Image /Width ${p.pw} /Height ${p.ph} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${p.jpg.length} >>\nstream\n`); add(p.jpg); add('\nendstream'); });
      obj(o + 2, () => add(`<< /Length ${content.length} >>\nstream\n${content}\nendstream`));
    });
    const xref = len, total = 3 + n * 3;
    add(`xref\n0 ${total}\n0000000000 65535 f \n${Array.from({ length: total - 1 }, (_, k) => String(offs[k + 1]).padStart(10, '0') + ' 00000 n \n').join('')}trailer\n<< /Size ${total} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`);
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
    return { paper: LO.paper, orient: LO.orient, frame: LO.frame, seq: LO.seq, els: LO.els.map(({ _bb, ...e }) => e), ...(view ? { view } : {}),
      ...(LO.ddp.layer ? { ddp: { ...LO.ddp, cur: Math.max(0, DDP.cur) } } : {}) };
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
      if (s.ddp && typeof s.ddp === 'object') { LO.ddp = { ...DDP_DEF, ...s.ddp }; delete LO.ddp.cur; DDP.want = +s.ddp.cur || 0; }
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
    // Data Driven Pages work in both views (user, 2026-11-26): the current page's shape is fitted again in the new view.
    $('viewData').onclick = () => { if (LO.view === 'data') return; loView('data'); ddpRefit(); };
    $('viewLayout').onclick = async () => { if (!map) { topMsg('The map is still loading.'); return; } extHook(); await loLoad(); loQuietUntil = Date.now() + 1500; loView('layout'); loStatusInit();
      if (LO.ddp.on && !DDP.built) ddpBuild(DDP.want || 0).catch(e => topMsg('Data Driven Pages: ' + e.message)); else { ddpRefit(); ddpUi(); } };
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
      { label: 'Export PDF (200 dpi)', icon: 'fa-file-pdf', run: () => loExport('pdf') }, '-',
      { label: 'Export Data Driven Pages…', icon: 'fa-copy', disabled: !LO.ddp.on || !DDP.pages.length, hint: LO.ddp.on ? `${DDP.pages.length.toLocaleString('en-GB')} pages: all, the current one or a range` : 'set up Data Driven Pages first', run: () => ddpExportDialog() }], ev.currentTarget); };
  }

  /* ---------- Data Driven Pages (Kunle, 2026-11-25, with ArcMap's Set Up Data Driven Pages, the Data Driven Pages
   | toolbar and Data Frame Properties): an index layer (polygons only) makes one page per shape. The data frame goes
   | to each shape in turn (Best Fit with a margin, the current scale kept, or a scale from a field), the page's name,
   | number and values fill the page's text (Page Text), and Export makes every page, the current one or a range.
   | Kept with the layout (saved per plan). The page's shape is outlined in red over a light fill. ---------- */
  const DDP_DEF = { on: false, layer: '', name: '', sort: 'OID', asc: true, rot: '', sr: '', pnum: '', start: 1, ext: 'fit', margin: 125, munit: 'pct', round: 10, sfield: '', show: 'name' };
  LO.ddp = { ...DDP_DEF };
  const DDP = { pages: [], cur: -1, rec: null, want: 0, seq: 0, built: false };   // rec: the current page's { props, geometry }; built: the pages were read
  const ddpGisUrl = (e, tail) => GIS_TABLE_URL.replace('__LAYER__', e.gis) + tail;
  // Index layers: polygon layers only ("they don't use points, they don't use lines"); graphics are not features.
  const ddpLayers = () => Object.values(ENTRY).filter(e => e.kind === 'poly' && e.key !== 'gfx' && !e.grid && (e.gis ? !!GIS_TABLE_URL : typeof e.feats === 'function'));
  const ddpPolys = e => { try { return (e.feats() || []).filter(f => f && f.geometry && /Polygon$/.test(f.geometry.type)); } catch (_) { return []; } };
  // A layer's fields (OID first, as ArcMap's Sort Field lists it).
  async function ddpFields(e) {
    if (!e) return [];
    if (e.gis) {
      if (!e.cols) { try { const j = await flFetch(ddpGisUrl(e, '?page=1')); if (j && Array.isArray(j.columns)) e.cols = j.columns; } catch (_) { /* none */ } }
      return ['OID', ...(e.cols || []).filter(c => !['geom', 'q'].includes(c))];
    }
    const keys = new Set(e.fl ? (e.fl.fields || []).map(f => f.name) : e.cols || []);
    ddpPolys(e).slice(0, 300).forEach(f => Object.keys(f.properties || {}).forEach(k => { if (!k.startsWith('_')) keys.add(k); }));
    return ['OID', ...[...keys].filter(k => k !== 'OID')];
  }
  const ddpNum = v => { const n = parseFloat(String(v ?? '').replace(/^\s*1\s*:\s*/, '').replace(/,/g, '')); return isFinite(n) ? n : NaN; };
  const ddpCmp = (a, b) => { const x = ddpNum(a), y = ddpNum(b), ea = a == null || a === '', eb = b == null || b === '';
    if (ea || eb) return ea === eb ? 0 : ea ? 1 : -1;   // blanks last
    return isFinite(x) && isFinite(y) && /^[\s\d.,:-]+$/.test(String(a)) && /^[\s\d.,:-]+$/.test(String(b)) ? x - y : String(a).localeCompare(String(b), 'en', { numeric: true, sensitivity: 'base' }); };
  // The pages of the index layer, in the Sort Field's order; then page `go` (an index) is shown.
  async function ddpBuild(go) {
    const d = LO.ddp, e = ENTRY[d.layer], seq = ++DDP.seq;
    DDP.pages = []; DDP.cur = -1; DDP.rec = null; DDP.built = true;
    if (!d.on || !e) { ddpDrawCur(); ddpUi(); LO.dirty(); if (d.on && d.layer) topMsg('Data Driven Pages: the index layer is not on this map.'); return; }
    ddpUi('Reading the pages…');
    let pages;
    if (e.gis) {
      const f = k => (d[k] && d[k] !== 'OID' ? d[k] : '');
      const qs = new URLSearchParams({ name: f('name'), sort: f('sort'), dir: d.asc ? 'asc' : 'desc', page: f('pnum'), rotation: f('rot'), scale: d.ext === 'field' ? f('sfield') : '' });
      const j = await flFetch(ddpGisUrl(e, '/pages?' + qs));
      pages = (j.rows || []).map(r => ({ fid: r[0], oid: r[0], name: d.name && d.name !== 'OID' ? String(r[1] ?? '') : String(r[0]), num: r[2], rot: r[3], scale: r[4] }));
    } else {
      const get = (x, k) => !k ? '' : k === 'OID' ? x.oid : x.f.properties?.[k];
      const list = ddpPolys(e).map((f, i) => ({ f, oid: f.properties?._fid ?? f.properties?.OID ?? f.id ?? i + 1 }));
      if (d.sort && d.sort !== 'OID') list.sort((a, b) => ddpCmp(get(a, d.sort), get(b, d.sort)) * (d.asc ? 1 : -1));
      else if (!d.asc) list.reverse();
      pages = list.map(x => ({ f: x.f, oid: x.oid, name: String(get(x, d.name || 'OID') ?? ''), num: get(x, d.pnum), rot: get(x, d.rot), scale: get(x, d.sfield) }));
    }
    if (seq !== DDP.seq) return;
    pages.forEach((p, i) => { const n = d.pnum ? parseInt(p.num, 10) : NaN; p.no = isFinite(n) ? n : (Math.trunc(+d.start) || 1) + i; });
    DDP.pages = pages;
    if (!pages.length) { ddpDrawCur(); ddpUi(); LO.dirty(); topMsg(`Data Driven Pages: ${e.name} has no polygons, so there are no pages.`); return; }
    if (go === null) { ddpUi(); return; }   // pages read, the map left where it is
    await ddpGo(Math.min(pages.length - 1, Math.max(0, go || 0)));
  }
  // Data View: the saved set-up is read first (so a change never saves over the saved layout), and the pages are read
  // on first use rather than when the page opens, so the map is not moved off the plan until the user asks.
  async function ddpEnsure() {
    await loLoad();
    if (LO.ddp.on && !DDP.built) await ddpBuild(null);
  }
  // The current page's shape fitted to the view now showing (the frame on the page, or the map on the screen).
  function ddpRefit() { const p = DDP.pages[DDP.cur]; if (LO.ddp.on && p && DDP.rec && map) { ddpFrame(p, DDP.rec); LO.dirty(); } }
  // Go to a page (an index into the pages): its shape and values, then the data frame.
  async function ddpGo(i) {
    if (!DDP.pages.length || !map) return false;
    i = Math.max(0, Math.min(DDP.pages.length - 1, i));
    const p = DDP.pages[i], e = ENTRY[LO.ddp.layer], seq = ++DDP.seq;
    let rec;
    if (p.f) rec = { props: { OID: p.oid, ...p.f.properties }, geometry: p.f.geometry };
    else {
      const j = await flFetch(ddpGisUrl(e, '/rows?fids=' + p.fid)), r = j.rows && j.rows[0];
      if (!r) throw new Error(`page ${p.no} was not found in ${e.name} (OID ${p.fid}): Refresh the pages`);
      rec = { props: { OID: p.fid, ...Object.fromEntries(j.columns.map((c, k) => [c, r.values[k]])) }, geometry: r.geometry };
    }
    if (seq !== DDP.seq) return false;   // another page was asked for meanwhile
    DDP.cur = i; DDP.rec = rec;
    ddpFrame(p, rec); ddpDrawCur(); ddpUi(); LO.dirty();
    return true;
  }
  // The data frame's size on the page (mm); in Data View, the map's size on the screen.
  const ddpFrameMm = () => LO.view === 'layout' && LO.frame ? [LO.frame.w, LO.frame.h]
    : (c => [c.clientWidth * SCREEN_M_PER_PX * 1000, c.clientHeight * SCREEN_M_PER_PX * 1000])(map.getContainer());
  const zoomForScale = (S, lat) => Math.log2(40075016.686 * Math.cos(lat * Math.PI / 180) / (512 * S * paperMPerPx()));
  // The scale and centre for a page's shape (Extent tab), turned by the Rotation field when one is set.
  function ddpView(p, geometry) {
    const d = LO.ddp, pts = []; lyrParts(geometry, c => pts.push(c), () => {});
    if (!pts.length) return null;
    const lon = pts.map(c => c[0]), lat = pts.map(c => c[1]), o = [(Math.min(...lon) + Math.max(...lon)) / 2, (Math.min(...lat) + Math.max(...lat)) / 2];
    const r = d.rot ? ddpNum(p.rot) : NaN, bearing = isFinite(r) ? r : map.getBearing(), th = bearing * Math.PI / 180, cs = Math.cos(th), sn = Math.sin(th);
    // On the screen: across = e·cos − n·sin, up = e·sin + n·cos (the bearing's direction is up).
    const M = pts.map(c => toM(o, c)).map(([x, y]) => [x * cs - y * sn, x * sn + y * cs]);
    const xs = M.map(m => m[0]), ys = M.map(m => m[1]), x0 = Math.min(...xs), x1 = Math.max(...xs), y0 = Math.min(...ys), y1 = Math.max(...ys);
    const cr = (x0 + x1) / 2, cu = (y0 + y1) / 2, centre = offset(o, cr * cs + cu * sn, -cr * sn + cu * cs);
    const [fw, fh] = ddpFrameMm();
    let S = d.ext === 'center' ? mapScale() : d.ext === 'field' ? ddpNum(p.scale) : NaN;
    if (!(S > 0)) {
      let w = x1 - x0, h = y1 - y0, aw = fw, ah = fh;
      const m = Math.max(0, +d.margin || 0);
      if (d.munit === 'map') { w += 2 * m; h += 2 * m; }
      else if (d.munit === 'page') { aw = Math.max(1, fw - 2 * m); ah = Math.max(1, fh - 2 * m); }
      else { w *= 1 + m / 100; h *= 1 + m / 100; }
      S = Math.max(w * 1000 / aw, h * 1000 / ah, 1);
      if (+d.round > 0) S = Math.ceil(S / +d.round) * +d.round;   // up, so the shape still fits
    }
    return { centre, bearing, scale: S };
  }
  function ddpFrame(p, rec) {
    if (!rec.geometry) return;
    const v = ddpView(p, rec.geometry); if (!v) return;
    // Spatial Reference field: the page's coordinate system, when it holds one the map knows (an EPSG code).
    if (LO.ddp.sr) { const c = String(rec.props[LO.ddp.sr] ?? '').match(/\d{4,5}/); if (c && GRID_NAME[c[0]] && c[0] !== gridCode()) setGridCode(c[0]); }
    map.jumpTo({ center: v.centre, bearing: v.bearing, zoom: zoomForScale(v.scale, v.centre[1]) });
    scaleTag();
  }
  // The page's shape on the map: red outline, light fill, over the GIS parcels and under the beacons.
  function ddpDrawCur() {
    if (!mapReady) return;
    if (!map.getSource('ddp-cur')) {
      map.addSource('ddp-cur', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } });
      const before = ['gis-beacons', 'grid-halo'].find(id => map.getLayer(id));
      map.addLayer({ id: 'ddp-cur-fill', type: 'fill', source: 'ddp-cur', paint: { 'fill-color': '#fbbf77', 'fill-opacity': 0.45 } }, before);
      map.addLayer({ id: 'ddp-cur-line', type: 'line', source: 'ddp-cur', paint: { 'line-color': '#dc2626', 'line-width': 2.5 } }, before);
    }
    const g = LO.ddp.on && DDP.rec && DDP.rec.geometry;
    map.getSource('ddp-cur').setData({ type: 'FeatureCollection', features: g ? [{ type: 'Feature', properties: {}, geometry: g }] : [] });
  }
  // The coordinate system on the system card (the same as choosing it there).
  function setGridCode(code) {
    code = String(code);
    if (code === '26332') $('sysMinna').checked = true;
    else if (code === '32632') $('sysUtm').checked = true;
    else { const b = root.querySelector(`input[name=spc_belt][value="${code}"]`); if (!b) return; b.checked = true; $('sysNtm').checked = true; }
    root.querySelector('input[data-sys]:checked').dispatchEvent(new Event('change', { bubbles: true }));
  }
  // Dynamic text, as ArcMap writes it: <dyn type="page" property="name|index|count|<field>"/>.
  function dynText(s) {
    s = String(s ?? '');
    if (!/<dyn\b/i.test(s)) return s;
    return s.replace(/<dyn\b([^>]*?)\/?>/gi, (m, a) => {
      const at = {}; a.replace(/(\w+)\s*=\s*"([^"]*)"/g, (_, k, v) => { at[k.toLowerCase()] = v; });
      if ((at.type || '').toLowerCase() !== 'page') return m;
      const pr = at.property || 'name', pg = DDP.pages[DDP.cur];
      if (!LO.ddp.on || !pg) return '‹' + pr + '›';
      const lc = pr.toLowerCase();
      if (lc === 'name') return pg.name;
      if (lc === 'index' || lc === 'number') return String(pg.no);
      if (lc === 'count') return String(DDP.pages.length);
      const props = DDP.rec ? DDP.rec.props : {}, k = pr in props ? pr : Object.keys(props).find(x => x.toLowerCase() === lc);
      const v = k === undefined ? '' : props[k];
      return v == null ? '' : String(v);
    });
  }
  // The toolbar: page box (name or page number), arrows, count.
  function ddpUi(busy) {
    if (!$('ddpTb')) return;
    const wait = LO.ddp.on && !DDP.built;   // set up, pages not read yet: the arrows read them
    const on = LO.ddp.on && DDP.pages.length > 0, n = DDP.pages.length, i = DDP.cur, p = DDP.pages[i];
    ['ddpFirst', 'ddpPrev'].forEach(id => { $(id).disabled = !wait && (!on || i <= 0); });
    ['ddpNext', 'ddpLast'].forEach(id => { $(id).disabled = !wait && (!on || i >= n - 1); });
    ['ddpRefresh'].forEach(id => { $(id).disabled = !LO.ddp.on; });
    ['ddpTable', 'ddpPage', 'ddpShow'].forEach(id => { $(id).disabled = !wait && !on; });
    $('ddpText').disabled = !on || LO.view !== 'layout';
    $('ddpText').title = LO.view === 'layout' ? "Page Text: the page's number, name or a value on the layout" : 'Page Text goes on the layout: open Layout View';
    const box = $('ddpPage');
    if (document.activeElement !== box) box.value = !on || !p ? (LO.ddp.on ? '' : 'Show Name') : LO.ddp.show === 'page' ? String(p.no) : (p.name || `(page ${p.no})`);
    $('ddpCount').textContent = busy || (wait ? 'Set up: press an arrow to open the pages' : on ? (p ? `Page ${p.no} · ${i + 1} of ${n.toLocaleString('en-GB')}` : `${n.toLocaleString('en-GB')} pages`) : LO.ddp.on ? 'No pages' : '');
  }
  // A typed page: its number (Show Page) or its name (Show Name: the whole name, else the first that starts with it).
  function ddpFind(t) {
    t = String(t || '').trim(); if (!t) return -1;
    const ps = DDP.pages, lc = t.toLowerCase();
    if (LO.ddp.show === 'page' || /^\d+$/.test(t) && !ps.some(p => p.name.toLowerCase() === lc)) { const i = ps.findIndex(p => String(p.no) === t); if (i >= 0) return i; }
    let i = ps.findIndex(p => p.name.toLowerCase() === lc);
    if (i < 0) i = ps.findIndex(p => p.name.toLowerCase().startsWith(lc));
    return i;
  }
  const ddpGoSafe = i => ddpGo(i).catch(e => topMsg('Data Driven Pages: ' + e.message));
  // A toolbar move: the pages are read first when they have not been yet (Data View). at() gives the page after that;
  // Next / Previous (rel) on pages just read open the page the layout was saved on.
  const ddpNav = (at, rel) => { const fresh = LO.ddp.on && !DDP.built;
    return ddpEnsure().then(() => ddpGo(fresh && rel ? DDP.want || 0 : at())).catch(e => topMsg('Data Driven Pages: ' + e.message)); };

  // Set Up Data Driven Pages: Definition (index layer, name, sort, optional fields) and Extent.
  async function ddpSetup() {
    await loLoad();   // Data View: the saved set-up first
    const d0 = { ...LO.ddp }, layers = ddpLayers();
    const opt = (v, t, sel) => `<option value="${esc(v)}"${sel ? ' selected' : ''}>${esc(t)}</option>`;
    const dlg = flDialog('<i class="fas fa-file-lines" style="color:#1d4ed8"></i> Set Up Data Driven Pages',
      `<div class="spc-fl-tabs" role="tablist"><button type="button" data-tab="def" aria-selected="true">Definition</button><button type="button" data-tab="ext" aria-selected="false">Extent</button></div>
       <div data-pane="def" class="ddp-pane">
         <p class="ddp-what"><i class="fas fa-circle-info"></i> <b>What are data driven pages?</b><br>An index layer is used to produce multiple output pages using a single layout. Each page shows the data at a different extent. The extents are defined by the features in the index layer.</p>
         <label class="lo-chk"><input type="checkbox" data-k="on" ${d0.on ? 'checked' : ''}> Enable Data Driven Pages</label>
         <div class="ddp-cols">
           <fieldset><legend>Index Layer</legend>
             <label>Data Frame:<select data-k="frame">${opt('frame', LO.frame && LO.frame.name || 'Layers', true)}</select></label>
             <label>Layer:<select data-k="layer">${layers.length ? layers.map(e => opt(e.key, e.name + (e.gis ? ' (Kano GIS)' : ''), e.key === d0.layer)).join('') : opt('', '(no polygon layer on the map)', true)}</select></label>
             <label>Name Field:<select data-k="name"></select></label>
             <label>Sort Field:<select data-k="sort"></select></label>
             <label class="lo-chk"><input type="checkbox" data-k="asc" ${d0.asc ? 'checked' : ''}> Sort Ascending</label>
           </fieldset>
           <fieldset><legend>Optional Fields</legend>
             <label>Rotation:<select data-k="rot"></select></label>
             <label>Spatial Reference:<select data-k="sr"></select></label>
             <label>Page Number:<select data-k="pnum"></select></label>
             <label>Starting Page Number:<input type="number" data-k="start" min="0" step="1" value="${esc(d0.start)}"></label>
           </fieldset>
         </div>
       </div>
       <div data-pane="ext" class="ddp-pane" hidden>
         <fieldset><legend>Map Extent</legend>
           <label class="lo-chk"><input type="radio" name="ddp-ext" value="fit" ${d0.ext === 'fit' ? 'checked' : ''}> Best Fit</label>
           <fieldset class="ddp-sub"><legend>Margin</legend><div class="ddp-cols">
             <label>Size:<input type="number" data-k="margin" min="0" step="any" value="${esc(d0.margin)}"></label>
             <label>Specify Using:<select data-k="munit">${opt('pct', 'Percentage', d0.munit === 'pct')}${opt('map', 'Map Units (metres)', d0.munit === 'map')}${opt('page', 'Page Units (mm)', d0.munit === 'page')}</select></label></div></fieldset>
           <label class="ddp-ind">Round Scale To Nearest:<input type="number" data-k="round" min="0" step="1" value="${esc(d0.round)}"></label>
           <label class="lo-chk"><input type="radio" name="ddp-ext" value="center" ${d0.ext === 'center' ? 'checked' : ''}> Center And Maintain Current Scale</label>
           <label class="lo-chk"><input type="radio" name="ddp-ext" value="field" ${d0.ext === 'field' ? 'checked' : ''}> Data Driven Scale</label>
           <label class="ddp-ind"><select data-k="sfield"></select></label>
         </fieldset>
       </div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>');
    dlg.querySelector('.spc-fl-dlg').style.maxWidth = '600px';
    const q = k => dlg.querySelector(`[data-k="${k}"]`);
    dlg.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => dlg.querySelectorAll('[data-tab]').forEach(x => {
      x.setAttribute('aria-selected', String(x === b)); dlg.querySelector(`[data-pane="${x.dataset.tab}"]`).hidden = x !== b; }));
    const enable = () => {
      const on = q('on').checked, ext = (dlg.querySelector('input[name=ddp-ext]:checked') || {}).value || 'fit';
      dlg.querySelectorAll('[data-pane] select, [data-pane] input:not([data-k=on])').forEach(i => { i.disabled = !on; });
      if (on) { ['margin', 'munit', 'round'].forEach(k => { q(k).disabled = ext !== 'fit'; }); q('sfield').disabled = ext !== 'field'; }
      dlg.querySelectorAll('fieldset').forEach(f => f.classList.toggle('off', !on));
    };
    // The field lists follow the layer (as ArcMap: Name, Sort; Rotation, Spatial Reference, Page Number "none").
    const fill = async keep => {
      const e = ENTRY[q('layer').value], fs = await ddpFields(e), real = fs.filter(f => f !== 'OID');
      const pickName = keep && d0.name && fs.includes(d0.name) ? d0.name : real.find(f => /^name$/i.test(f)) || real.find(f => /^plot_?no$/i.test(f)) || real.find(f => /plot|name/i.test(f)) || real[0] || 'OID';
      q('name').innerHTML = fs.map(f => opt(f, f, f === pickName)).join('');
      q('sort').innerHTML = fs.map(f => opt(f, f, f === (keep && fs.includes(d0.sort) ? d0.sort : 'OID'))).join('');
      ['rot', 'sr', 'pnum'].forEach(k => { q(k).innerHTML = opt('', 'none', true) + real.map(f => opt(f, f, keep && f === d0[k])).join(''); });
      q('sfield').innerHTML = real.length ? real.map(f => opt(f, f, keep && f === d0.sfield)).join('') : opt('', '(no fields)', true);
      enable();
    };
    q('layer').onchange = () => fill(false);
    q('on').onchange = enable;
    dlg.querySelectorAll('input[name=ddp-ext]').forEach(r => r.onchange = enable);
    await fill(true);
    dlg.querySelector('[data-cancel]').onclick = dlg.close;
    dlg.querySelector('[data-save]').onclick = async () => {
      const on = q('on').checked, ext = (dlg.querySelector('input[name=ddp-ext]:checked') || {}).value || 'fit';
      const v = { on, layer: q('layer').value, name: q('name').value, sort: q('sort').value, asc: q('asc').checked, rot: q('rot').value, sr: q('sr').value, pnum: q('pnum').value,
        start: parseInt(q('start').value, 10), ext, margin: parseFloat(q('margin').value), munit: q('munit').value, round: parseFloat(q('round').value), sfield: q('sfield').value, show: d0.show };
      if (on) {
        if (!v.layer || !ENTRY[v.layer]) { dlg.err('Choose the index layer: a polygon layer on the map.'); return; }
        if (!isFinite(v.start) || v.start < 0) { dlg.err('Starting Page Number: a whole number, 0 or more.'); return; }
        if (ext === 'fit' && !(v.margin >= 0)) { dlg.err('Margin size: a number, 0 or more.'); return; }
        if (ext === 'fit' && !(v.round >= 0)) { dlg.err('Round Scale To Nearest: a number, 0 or more (0 = no rounding).'); return; }
        if (ext === 'field' && !v.sfield) { dlg.err('Data Driven Scale: choose the field that holds each page\'s scale.'); return; }
      } else Object.assign(v, { start: Number.isFinite(v.start) ? v.start : d0.start, margin: v.margin >= 0 ? v.margin : d0.margin, round: v.round >= 0 ? v.round : d0.round });
      dlg.close();
      LO.ddp = v; loChanged();
      // The index layer is switched on, so its shapes (the neighbours) show around each page's shape.
      const ie = ENTRY[v.layer]; if (on && ie && !effOn(ie)) { ie.on = true; const g = groupOf(ie.key); if (g) { g.on = true; const pg = parentOf(g); if (pg) pg.on = true; } Object.values(ENTRY).forEach(x => applyVis(x)); renderToc(); }
      try { await ddpBuild(0); } catch (e) { topMsg('Data Driven Pages: ' + e.message); ddpUi(); }
      if (on && DDP.pages.length) topMsg(`Data Driven Pages: ${DDP.pages.length.toLocaleString('en-GB')} pages from ${ENTRY[v.layer].name}.`);
    };
  }
  // The pages as a list, to go to one (the page box's list).
  function ddpTable() {
    const ps = DDP.pages, d = flDialog('<i class="fas fa-table-list" style="color:#1d4ed8"></i> Data Driven Pages',
      `<input type="text" data-q placeholder="Search page number or name" aria-label="Search the pages">
       <div class="spc-fl-at" style="max-height:50vh"><table class="spc-fl-pg ddp-list"><thead><tr><th style="width:60px">S/N</th><th style="width:90px">Page</th><th>Name</th></tr></thead><tbody></tbody></table></div>
       <div class="spc-fl-note" data-n></div>`, '<span></span><button type="button" data-cancel>Close</button>', true);
    const tb = d.querySelector('tbody'), MAX = 500;
    const draw = () => {
      const t = d.querySelector('[data-q]').value.trim().toLowerCase();
      const hits = []; for (let i = 0; i < ps.length && hits.length < MAX; i++) if (!t || ps[i].name.toLowerCase().includes(t) || String(ps[i].no) === t) hits.push(i);
      tb.innerHTML = hits.map((i, k) => `<tr data-i="${i}"${i === DDP.cur ? ' class="on"' : ''} style="cursor:pointer"><td>${k + 1}</td><td>${esc(ps[i].no)}</td><td>${esc(ps[i].name) || '<span class="spc-fl-note">(no name)</span>'}</td></tr>`).join('');
      d.querySelector('[data-n]').textContent = hits.length >= MAX ? `The first ${MAX} shown of ${ps.length.toLocaleString('en-GB')} pages: search to find one.` : `${hits.length.toLocaleString('en-GB')} of ${ps.length.toLocaleString('en-GB')} pages.`;
    };
    d.querySelector('[data-q]').oninput = draw;
    tb.onclick = ev => { const r = ev.target.closest('tr[data-i]'); if (r) { d.close(); ddpGoSafe(+r.dataset.i); } };
    d.querySelector('[data-cancel]').onclick = d.close;
    draw(); d.querySelector('[data-q]').focus();
  }
  // Page Text (as ArcMap's): dynamic text placed on the page as a Text element.
  async function ddpPageText(kind) {
    const tags = { index: 'Page <dyn type="page" property="index"/>', name: '<dyn type="page" property="name"/>', count: 'Page <dyn type="page" property="index"/> of <dyn type="page" property="count"/>' };
    const put = text => { loInsert('text'); const el = LO.els[LO.els.length - 1]; if (el) { el.text = text; loDraw(); loChanged(); } };
    if (kind !== 'attr') { put(tags[kind]); return; }
    const fs = (await ddpFields(ENTRY[LO.ddp.layer])).filter(f => f !== 'OID');
    const d = flDialog('<i class="fas fa-font" style="color:#1d4ed8"></i> Data Driven Page Attribute',
      `<label>Field<select data-f>${fs.map(f => `<option>${esc(f)}</option>`).join('')}</select></label>
       <label class="lo-chk"><input type="checkbox" data-lbl checked> Put the field name before the value</label>`, '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save>OK</button>', true);
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-save]').onclick = () => { const f = d.querySelector('[data-f]').value; if (!f) { d.err('Choose a field.'); return; } d.close();
      put((d.querySelector('[data-lbl]').checked ? f + ': ' : '') + `<dyn type="page" property="${f.replace(/"/g, '')}"/>`); };
  }
  // Export Data Driven Pages (as ArcMap's Export Map › Pages): all, the current page or a range; one PDF or a file each.
  function ddpExportDialog() {
    const n = DDP.pages.length, cur = DDP.pages[DDP.cur], canDir = flCanPick();
    const d = flDialog('<i class="fas fa-copy" style="color:#1d4ed8"></i> Export Data Driven Pages',
      `<fieldset class="ddp-sub"><legend>Pages</legend>
         <label class="lo-chk"><input type="radio" name="ddp-pg" value="all" checked> All (${n.toLocaleString('en-GB')} page${n === 1 ? '' : 's'})</label>
         <label class="lo-chk"><input type="radio" name="ddp-pg" value="cur"> Current page${cur ? ` (page ${esc(cur.no)}${cur.name ? ': ' + esc(cur.name) : ''})` : ''}</label>
         <label class="lo-chk"><input type="radio" name="ddp-pg" value="range"> Page range <input type="text" data-range placeholder="e.g. 1-5, 8, 11-13" style="max-width:200px"></label>
         <span class="spc-fl-note">Page numbers as shown in the page box (Show Page).</span></fieldset>
       <div class="ddp-cols">
         <label>Export pages as<select data-as><option value="one">Single PDF file</option><option value="names">Multiple files (page names)</option><option value="nums">Multiple files (page numbers)</option></select></label>
         <label>Format<select data-fmt><option value="pdf">PDF</option><option value="png">PNG</option></select></label>
         <label>Resolution<select data-dpi><option value="200">200 dpi</option><option value="300">300 dpi</option></select></label></div>
       <label>File name starts with<input type="text" data-prefix maxlength="60" value="${esc((LO.frame && LO.frame.name && LO.frame.name !== 'Layers' ? LO.frame.name : 'Page').replace(/[\\/:*?"<>|]+/g, '_'))}"></label>
       <p class="spc-fl-note" style="margin:0">${canDir ? 'Multiple files go into a folder you choose.' : 'Multiple files come as one .zip.'} At most ${DDP_MAX} pages in one export. Each page waits for the map to load, so large runs take a while; keep this tab open.</p>
       <div data-prog class="ddp-prog" hidden><div class="bar"><span></span></div><div data-ptext></div></div>`,
      '<button type="button" data-cancel>Cancel</button><button type="button" class="ok" data-save><i class="fas fa-file-export"></i> Export</button>', true);
    const fmt = d.querySelector('[data-fmt]'), as = d.querySelector('[data-as]');
    fmt.onchange = () => { as.querySelector('[value=one]').disabled = fmt.value === 'png'; if (fmt.value === 'png' && as.value === 'one') as.value = 'names'; };
    d.querySelector('[data-range]').onfocus = () => { d.querySelector('input[name=ddp-pg][value=range]').checked = true; };
    let run = null;
    d.querySelector('[data-cancel]').onclick = () => { if (run) run.stop = true; else d.close(); };
    d.querySelector('[data-save]').onclick = async ev => {
      const which = d.querySelector('input[name=ddp-pg]:checked').value;
      let idx = which === 'all' ? DDP.pages.map((_, i) => i) : which === 'cur' ? [DDP.cur] : ddpRange(d.querySelector('[data-range]').value);
      if (typeof idx === 'string') { d.err(idx); return; }
      if (!idx.length) { d.err('No pages to export.'); return; }
      if (idx.length > DDP_MAX) { d.err(`${idx.length.toLocaleString('en-GB')} pages: export at most ${DDP_MAX} at a time (use a page range).`); return; }
      d.err('');
      run = { stop: false }; ev.currentTarget.disabled = true; d.querySelector('[data-cancel]').textContent = 'Stop';
      d.querySelectorAll('fieldset input, .ddp-cols select, [data-prefix]').forEach(i => { i.disabled = true; });
      const prog = d.querySelector('[data-prog]'); prog.hidden = false;
      try {
        await ddpExport(idx, { as: as.value, fmt: fmt.value, dpi: +d.querySelector('[data-dpi]').value, prefix: d.querySelector('[data-prefix]').value.trim() || 'Page' }, run,
          (k, t) => { prog.querySelector('span').style.width = (100 * k / idx.length).toFixed(1) + '%'; prog.querySelector('[data-ptext]').textContent = t; });
        d.close();
      } catch (e) { d.err(e.message); run = null; d.querySelector('[data-cancel]').textContent = 'Close'; }
    };
  }
  const DDP_MAX = 200;
  // "1-5, 8" → page indexes (by page number), or a message.
  function ddpRange(t) {
    const out = new Set(), nums = new Map(DDP.pages.map((p, i) => [p.no, i]));
    for (const part of String(t || '').split(',').map(x => x.trim()).filter(Boolean)) {
      const m = part.match(/^(\d+)\s*(?:-\s*(\d+))?$/); if (!m) return `"${part}" is not a page number or range (e.g. 1-5, 8).`;
      const a = +m[1], b = m[2] ? +m[2] : a; if (b < a) return `"${part}": the first page is after the last.`;
      for (let k = a; k <= b && out.size <= DDP_MAX; k++) if (nums.has(k)) out.add(nums.get(k));
    }
    return out.size ? [...out].sort((x, y) => x - y) : 'Type the pages to export, e.g. 1-5, 8.';
  }
  const ddpFileName = (opt, p) => `${opt.prefix}_${(opt.as === 'nums' ? String(p.no) : p.name || String(p.no)).replace(/[\\/:*?"<>|\s]+/g, '_').slice(0, 80)}`;
  async function ddpExport(idx, opt, run, prog) {
    if (!map || LO.view !== 'layout') throw new Error('Open Layout View first.');
    let dir = null;
    if (opt.as !== 'one' && flCanPick()) {
      try { dir = await window.showDirectoryPicker({ id: 'spc-ddp-export', mode: 'readwrite', startIn: 'documents' }); }
      catch (e) { if (e && e.name === 'AbortError') throw new Error('No folder chosen: nothing exported.'); dir = null; }
    }
    const back = DDP.cur, pr0 = map.getPixelRatio(), sel = LO.sel, pdfPages = [], zip = {}, used = new Set();
    let wPt = 0, hPt = 0, done = 0;
    LO.sel = null; loDraw();
    try {
      map.setPixelRatio(loRatio(opt.dpi));
      for (const i of idx) {
        if (run.stop) throw new Error(`Stopped after ${done} of ${idx.length} pages${done && opt.as !== 'one' && dir ? ' (those are in the folder)' : ''}.`);
        const p = DDP.pages[i];
        prog(done, `Page ${p.no}${p.name ? ': ' + p.name : ''} (${done + 1} of ${idx.length})…`);
        await ddpGo(i);
        const pg = await loPageCanvas(await loMapShot(), opt.dpi); wPt = pg.wPt; hPt = pg.hPt;
        if (opt.as === 'one') pdfPages.push({ jpg: loJpeg(pg.cv), pw: pg.pw, ph: pg.ph });
        else {
          let name = ddpFileName(opt, p); while (used.has(name.toLowerCase())) name += '_' + p.no; used.add(name.toLowerCase());
          const blob = opt.fmt === 'png' ? await new Promise(r => pg.cv.toBlob(r, 'image/png')) : loPdf([{ jpg: loJpeg(pg.cv), pw: pg.pw, ph: pg.ph }], pg.wPt, pg.hPt);
          const file = `${name}.${opt.fmt}`;
          if (dir) { const fh = await dir.getFileHandle(file, { create: true }), w = await fh.createWritable(); await w.write(blob); await w.close(); }
          else zip[file] = new Uint8Array(await blob.arrayBuffer());
        }
        done++;
      }
      prog(done, 'Saving…');
      const base = `${opt.prefix}_${stamp()}`;
      if (opt.as === 'one') save(loPdf(pdfPages, wPt, hPt), `${base}.pdf`);
      else if (!dir) save(zipStore(zip), `${base}.zip`);
      topMsg(`Exported ${done} page${done === 1 ? '' : 's'}${opt.as === 'one' ? ` as ${base}.pdf` : dir ? ` into the folder ${dir.name}` : ` as ${base}.zip`} (${opt.dpi} dpi).`);
    } finally {
      map.setPixelRatio(pr0); LO.sel = sel;
      if (back >= 0 && back !== DDP.cur) await ddpGo(back).catch(() => {}); else loDraw();
    }
  }

  /* Data Frame Properties (Kunle's screenshot): General, Coordinate System, Frame, Size and Position. */
  const dfWkt = code => { const w = PRJ[code] || '', g = re => (w.match(re) || [])[1] || '';
    const params = [...w.matchAll(/PARAMETER\["([^"]+)",([-\d.]+)\]/g)].map(m => `${m[1]}: ${m[2]}`);
    return [g(/^PROJCS\["([^"]+)"/), `WKID: ${code} Authority: EPSG`, '', `Projection: ${g(/PROJECTION\["([^"]+)"/)}`, ...params, `Linear Unit: Meter (1.0)`, '',
      `Geographic Coordinate System: ${g(/GEOGCS\["([^"]+)"/)}`, `Datum: ${g(/DATUM\["([^"]+)"/)}`, `Spheroid: ${g(/SPHEROID\["([^"]+)"/)}`].join('\n'); };
  function dfProps(tab) {
    if (!LO.frame) { const [W, H] = loWH(); LO.frame = { x: 20, y: 20, w: W - 40, h: H - 40 }; }
    const f = LO.frame, codes = Object.keys(GRID_NAME); let pick = gridCode();
    const num = (k, v, step, lbl) => `<label>${lbl}<input type="number" data-k="${k}" step="${step}" value="${+(+v).toFixed(2)}"></label>`;
    const d = flDialog('<i class="fas fa-sliders" style="color:#1d4ed8"></i> Data Frame Properties',
      `<div class="spc-fl-tabs" role="tablist">${[['gen', 'General'], ['crs', 'Coordinate System'], ['frm', 'Frame'], ['pos', 'Size and Position']].map(([k, t]) => `<button type="button" data-tab="${k}" aria-selected="${k === (tab || 'gen')}">${t}</button>`).join('')}</div>
       <div data-pane="gen" class="ddp-pane"><label>Name:<input type="text" data-k="name" maxlength="60" value="${esc(f.name || 'Layers')}"></label>
         ${num('rot', map ? map.getBearing() : 0, 'any', 'Rotation (degrees):')}
         <p class="spc-fl-note" style="margin:0">Data Driven Pages with a Rotation field turn the data frame page by page.</p></div>
       <div data-pane="crs" class="ddp-pane" hidden>
         <input type="text" data-crsq placeholder="Search coordinate systems" aria-label="Search coordinate systems">
         <div class="df-crs" role="listbox" aria-label="Coordinate systems"></div>
         <label>Current coordinate system:<textarea data-crsinfo rows="9" readonly></textarea></label></div>
       <div data-pane="frm" class="ddp-pane" hidden><fieldset class="ddp-sub"><legend>Border</legend><div class="ddp-cols">
         ${num('lw', f.lw ?? 0.35, 0.05, 'Width (mm, 0 = none):')}<label>Colour:<input type="color" data-k="color" value="${esc(f.color || '#000000')}"></label></div></fieldset></div>
       <div data-pane="pos" class="ddp-pane" hidden><div class="ddp-cols">${num('x', f.x, 0.5, 'X (from the left of the page, mm):')}${num('y', f.y, 0.5, 'Y (from the top of the page, mm):')}
         ${num('w', f.w, 0.5, 'Width (mm):')}${num('h', f.h, 0.5, 'Height (mm):')}</div></div>`,
      '<button type="button" data-cancel>Cancel</button><span style="display:flex;gap:8px"><button type="button" data-apply>Apply</button><button type="button" class="ok" data-save>OK</button></span>');
    d.querySelector('.spc-fl-dlg').style.maxWidth = '520px';
    const q = k => d.querySelector(`[data-k="${k}"]`);
    d.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => d.querySelectorAll('[data-tab]').forEach(x => {
      x.setAttribute('aria-selected', String(x === b)); d.querySelector(`[data-pane="${x.dataset.tab}"]`).hidden = x !== b; }));
    const list = d.querySelector('.df-crs'), info = d.querySelector('[data-crsinfo]');
    const drawCrs = () => { const t = d.querySelector('[data-crsq]').value.trim().toLowerCase();
      list.innerHTML = '<div class="hd"><i class="fas fa-folder-open"></i> Projected Coordinate Systems</div>' + codes.filter(c => !t || GRID_NAME[c].toLowerCase().includes(t) || c.includes(t))
        .map(c => `<div role="option" data-c="${c}" aria-selected="${c === pick}" class="${c === pick ? 'on' : ''}"><i class="fas fa-globe"></i> ${esc(GRID_NAME[c])}</div>`).join('');
      info.value = dfWkt(pick); };
    list.onclick = ev => { const r = ev.target.closest('[data-c]'); if (r) { pick = r.dataset.c; drawCrs(); } };
    d.querySelector('[data-crsq]').oninput = drawCrs; drawCrs();
    const apply = () => {
      const v = {}; for (const k of ['rot', 'lw', 'x', 'y', 'w', 'h']) { const n = parseFloat(q(k).value); if (!isFinite(n) || (['w', 'h'].includes(k) && n < 5) || (k === 'lw' && (n < 0 || n > 10))) { d.err(k === 'lw' ? 'Border width: 0 to 10 mm.' : k === 'w' || k === 'h' ? 'Width and height: at least 5 mm.' : 'Type a number.'); q(k).focus(); return false; } v[k] = n; }
      d.err('');
      Object.assign(f, { name: q('name').value.trim() || 'Layers', lw: v.lw, color: q('color').value, x: v.x, y: v.y, w: v.w, h: v.h });
      if (map && Math.abs(map.getBearing() - v.rot) > 1e-6) map.setBearing(v.rot);
      if (pick !== gridCode()) setGridCode(pick);
      if (LO.view === 'layout') loPlace(); loDraw(); scaleTag(); loChanged();
      return true;
    };
    d.querySelector('[data-cancel]').onclick = d.close;
    d.querySelector('[data-apply]').onclick = apply;
    d.querySelector('[data-save]').onclick = () => { if (apply()) d.close(); };
  }

  // The data frame's menu (right-click on the map where nothing is): as ArcMap's, with Data Frame Properties.
  const EXT = { back: [], fwd: [], skip: false, last: null, on: false };
  const extNow = () => ({ center: map.getCenter(), zoom: map.getZoom(), bearing: map.getBearing() });
  function extHook() {
    if (EXT.on || !map) return; EXT.on = true; EXT.last = extNow();
    map.on('moveend', () => { if (EXT.skip) { EXT.skip = false; EXT.last = extNow(); return; } EXT.back.push(EXT.last); if (EXT.back.length > 50) EXT.back.shift(); EXT.fwd = []; EXT.last = extNow(); });
  }
  const extGo = (from, to) => { const x = from.pop(); if (!x) return; to.push(extNow()); EXT.skip = true; map.jumpTo(x); };
  function frameMenu(e) {
    extHook();
    const sel = (srcData('sel')?.features || []), hasSel = sel.length > 0;
    const selBounds = () => { const bb = new maplibregl.LngLatBounds(); sel.forEach(f => lyrParts(f.geometry, c => bb.extend(c), () => {})); return bb; };
    showMenu([
      { head: LO.frame && LO.frame.name || 'Layers' },
      { label: 'Full Extent', icon: 'fa-earth-africa', run: () => { if ([...REFS, ...SV].some(o => o.lon !== undefined && !o.bad)) fitAll(); else map.fitBounds(KANO_BOUNDS, { padding: 20, duration: 500 }); } },
      { label: 'Go Back To Previous Extent', icon: 'fa-arrow-left', disabled: !EXT.back.length, run: () => extGo(EXT.back, EXT.fwd) },
      { label: 'Go To Next Extent', icon: 'fa-arrow-right', disabled: !EXT.fwd.length, run: () => extGo(EXT.fwd, EXT.back) }, '-',
      { label: 'Fixed Zoom In', icon: 'fa-down-left-and-up-right-to-center', run: () => map.zoomIn() },
      { label: 'Fixed Zoom Out', icon: 'fa-up-right-and-down-left-from-center', run: () => map.zoomOut() },
      { label: 'Center', icon: 'fa-crosshairs', hint: 'here', run: () => map.easeTo({ center: e.lngLat, duration: 400 }) }, '-',
      { label: 'Select Features', icon: 'fa-arrow-pointer', run: () => setTool('select') },
      { label: 'Identify…', icon: 'fa-circle-info', hint: 'what is here', run: () => map.fire('click', { lngLat: e.lngLat, point: e.point, originalEvent: e.originalEvent }) }, '-',
      { label: 'Zoom To Selected Features', icon: 'fa-magnifying-glass-plus', disabled: !hasSel, run: () => map.fitBounds(selBounds(), { padding: 60, maxZoom: 19.75, duration: 500 }) },
      { label: 'Pan To Selected Features', icon: 'fa-hand', disabled: !hasSel, run: () => map.easeTo({ center: selBounds().getCenter(), duration: 500 }) },
      { label: 'Clear Selected Features', icon: 'fa-xmark', disabled: !hasSel, run: () => selectShape(null) }, '-',
      { label: 'Data Frame Properties…', icon: 'fa-sliders', run: () => dfProps() },
    ], null, e.originalEvent);
  }

  if ($('ddpTb')) {
    $('ddpSetup').onclick = () => ddpSetup().catch(e => topMsg('Data Driven Pages: ' + e.message));
    $('ddpRefresh').onclick = () => loLoad().then(() => ddpBuild(DDP.cur)).then(() => { if (DDP.pages.length) topMsg(`Data Driven Pages: ${DDP.pages.length.toLocaleString('en-GB')} pages read again.`); }).catch(e => topMsg('Data Driven Pages: ' + e.message));
    $('ddpTable').onclick = () => ddpEnsure().then(() => { if (DDP.pages.length) ddpTable(); else ddpUi(); }).catch(e => topMsg('Data Driven Pages: ' + e.message));
    $('ddpFirst').onclick = () => ddpNav(() => 0);
    $('ddpPrev').onclick = () => ddpNav(() => DDP.cur - 1, true);
    $('ddpNext').onclick = () => ddpNav(() => DDP.cur + 1, true);
    $('ddpLast').onclick = () => ddpNav(() => DDP.pages.length - 1);
    const box = $('ddpPage');
    box.addEventListener('keydown', ev => {
      if (ev.key === 'Enter') { ev.preventDefault(); const t = box.value; ddpEnsure().then(() => { const i = ddpFind(t); if (i < 0) { topMsg(`No page "${t.trim()}".`); box.select(); return; } box.blur(); ddpGoSafe(i); }).catch(e => topMsg('Data Driven Pages: ' + e.message)); }
      else if (ev.key === 'Escape') { box.blur(); ddpUi(); }
    });
    box.addEventListener('focus', () => box.select());
    box.addEventListener('blur', () => setTimeout(() => ddpUi(), 0));
    $('ddpShow').onclick = ev => { ev.stopPropagation(); showMenu([
      { label: 'Show Name', checked: LO.ddp.show !== 'page', run: () => { LO.ddp.show = 'name'; ddpUi(); loChanged(); } },
      { label: 'Show Page', checked: LO.ddp.show === 'page', run: () => { LO.ddp.show = 'page'; ddpUi(); loChanged(); } }], $('ddpBox')); };
    $('ddpText').onclick = ev => { ev.stopPropagation(); if (LO.view !== 'layout') return; showMenu([
      { label: 'Data Driven Page Number', icon: 'fa-hashtag', run: () => ddpPageText('index') },
      { label: 'Data Driven Page Name', icon: 'fa-tag', run: () => ddpPageText('name') },
      { label: 'Data Driven Page Attribute…', icon: 'fa-table-cells', run: () => ddpPageText('attr').catch(e => topMsg(e.message)) },
      { label: 'Data Driven Page with Count', icon: 'fa-list-ol', run: () => ddpPageText('count') }], ev.currentTarget); };
    ddpUi();
    // The saved set-up shows on the toolbar in Data View too (read only; the map stays on the plan).
    if (LO_URL) loLoad().then(() => ddpUi());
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
