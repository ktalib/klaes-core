/* GIS › GIS Reports: the GIS dashboard (2026-12-04). The map of digitized work (MapLibre, the KLAES basemap or
   imagery), the department donut, the daily trend (ApexCharts) and the CSV export. Data: window.GD and the map route. */
(function () {
  const root = document.getElementById('gd');
  if (!root) return;

  // ---- Charts ---------------------------------------------------------------------------------------------------
  function charts() {
    if (typeof ApexCharts === 'undefined') return;
    const t = GD.trend;
    const fmt = d => new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short' });
    const trendEl = document.getElementById('gd-trend');
    if (trendEl) {
      new ApexCharts(trendEl, {
        chart: { type: 'bar', height: 260, stacked: true, toolbar: { show: false }, fontFamily: 'inherit' },
        series: t.series.length ? t.series.map(s => ({ name: s.name, data: s.data })) : [{ name: 'Shapes', data: t.days.map(() => 0) }],
        colors: t.series.length ? t.series.map(s => s.colour) : ['#0f766e'],
        xaxis: { categories: t.days.map(fmt), labels: { rotate: -45, hideOverlappingLabels: true, style: { fontSize: '11px' } }, tickAmount: Math.min(t.days.length, 15) },
        yaxis: { labels: { formatter: v => Math.round(v) }, forceNiceScale: true, min: 0 },
        plotOptions: { bar: { columnWidth: t.days.length > 60 ? '90%' : '60%', borderRadius: 3 } },
        dataLabels: { enabled: false },
        legend: { position: 'top', horizontalAlign: 'left' },
        grid: { borderColor: '#f1f5f9' },
        tooltip: { y: { formatter: v => v + ' shapes' } },
        noData: { text: 'Nothing drawn in this range' },
      }).render();
    }
    const donutEl = document.getElementById('gd-donut');
    if (donutEl && GD.byDept.length) {
      new ApexCharts(donutEl, {
        chart: { type: 'donut', height: 220, fontFamily: 'inherit' },
        series: GD.byDept.map(d => d.n),
        labels: GD.byDept.map(d => d.label),
        colors: GD.byDept.map(d => d.colour),
        legend: { show: false },
        dataLabels: { enabled: false },
        stroke: { width: 2 },
        plotOptions: { pie: { donut: { size: '68%', labels: { show: true, total: { show: true, label: 'Shapes', formatter: w => w.globals.seriesTotals.reduce((a, b) => a + b, 0).toLocaleString() } } } } },
      }).render();
    }
  }

  // ---- Map ------------------------------------------------------------------------------------------------------
  const KANO = [[7.6, 10.3], [9.8, 12.8]];   // Kano State, roughly (west-south, east-north)
  const IMAGERY = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
  const busy = document.getElementById('gd-busy');
  const say = m => { if (busy) { busy.textContent = m; busy.style.display = m ? 'flex' : 'none'; } };
  let map = null;

  async function mapInit() {
    if (typeof maplibregl === 'undefined') { say('The map could not load.'); return; }
    if (typeof pmtiles !== 'undefined') { const p = new pmtiles.Protocol(); maplibregl.addProtocol('pmtiles', p.tile); }
    let style;
    try {
      style = await fetch('/maps/style-light.json').then(r => r.json());
      if (style.sprite && style.sprite.startsWith('/')) style.sprite = location.origin + style.sprite;
      if (style.glyphs && style.glyphs.startsWith('/')) style.glyphs = location.origin + style.glyphs;
      Object.values(style.sources).forEach(s => { if (s.attribution) s.attribution = s.attribution.replace(/Â©/g, '©'); });
    } catch (e) {
      style = { version: 8, sources: {}, layers: [{ id: 'background', type: 'background', paint: { 'background-color': '#e2dfda' } }] };
    }
    style.sources.imagery = { type: 'raster', tiles: [IMAGERY], tileSize: 256, maxzoom: 19, attribution: 'Imagery © Esri, Maxar, Earthstar Geographics' };
    style.layers.push({ id: 'imagery', type: 'raster', source: 'imagery', layout: { visibility: 'none' } });

    map = new maplibregl.Map({ container: 'gd-map', style, center: [8.52, 12.0], zoom: 9.5, maxBounds: [[6.9, 9.6], [10.2, 13.6]], attributionControl: { compact: true } });
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
    map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }), 'bottom-right');
    map.on('load', loadData);
  }

  async function loadData() {
    say('Loading the map…');
    let d;
    try {
      d = await fetch(root.dataset.mapUrl, { headers: { Accept: 'application/json' } }).then(r => { if (!r.ok) throw new Error(r.status); return r.json(); });
    } catch (e) { say('The map data could not load.'); return; }

    // Reference plots: a heat glow far out, dots close in.
    map.addSource('ref', { type: 'geojson', data: { type: 'FeatureCollection', features: d.reference.map(c => ({ type: 'Feature', geometry: { type: 'Point', coordinates: c } })) } });
    map.addLayer({ id: 'ref-heat', type: 'heatmap', source: 'ref', maxzoom: 14, paint: {
      'heatmap-radius': ['interpolate', ['linear'], ['zoom'], 8, 6, 13, 14],
      'heatmap-opacity': ['interpolate', ['linear'], ['zoom'], 11, 0.4, 14, 0],
      'heatmap-color': ['interpolate', ['linear'], ['heatmap-density'], 0, 'rgba(148,163,184,0)', 0.3, 'rgba(148,163,184,.45)', 0.7, 'rgba(100,116,139,.6)', 1, 'rgba(71,85,105,.75)'],
    } });
    map.addLayer({ id: 'ref-dot', type: 'circle', source: 'ref', minzoom: 12, paint: {
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 12, 1.5, 17, 4], 'circle-color': '#94a3b8', 'circle-opacity': 0.8,
    } });

    // The shapes drawn by hand, in their departments' colours.
    map.addSource('drawn', { type: 'geojson', data: d.drawn });
    map.addLayer({ id: 'drawn-fill', type: 'fill', source: 'drawn', filter: ['==', ['geometry-type'], 'Polygon'], paint: { 'fill-color': ['get', 'colour'], 'fill-opacity': 0.35 } });
    map.addLayer({ id: 'drawn-line', type: 'line', source: 'drawn', filter: ['!=', ['geometry-type'], 'Point'], paint: { 'line-color': ['get', 'colour'], 'line-width': ['interpolate', ['linear'], ['zoom'], 10, 1.5, 17, 3] } });
    map.addLayer({ id: 'drawn-pt', type: 'circle', source: 'drawn', filter: ['==', ['geometry-type'], 'Point'], paint: {
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 10, 3, 17, 6], 'circle-color': ['get', 'colour'], 'circle-stroke-color': '#fff', 'circle-stroke-width': 1.5,
    } });
    // Far out, every shape drawn is a bold dot so a few plots are still seen on the whole of Kano.
    map.addSource('drawn-c', { type: 'geojson', data: { type: 'FeatureCollection', features: d.drawn.features.map(f => ({ type: 'Feature', properties: f.properties, geometry: { type: 'Point', coordinates: centre(f.geometry) } })).filter(f => f.geometry.coordinates) } });
    map.addLayer({ id: 'drawn-far', type: 'circle', source: 'drawn-c', maxzoom: 13, paint: {
      'circle-radius': 5, 'circle-color': ['get', 'colour'], 'circle-stroke-color': '#fff', 'circle-stroke-width': 1.5, 'circle-opacity': ['interpolate', ['linear'], ['zoom'], 12, 1, 13, 0],
    } });

    ['drawn-fill', 'drawn-line', 'drawn-pt', 'drawn-far'].forEach(id => {
      map.on('click', id, e => popup(e));
      map.on('mouseenter', id, () => { map.getCanvas().style.cursor = 'pointer'; });
      map.on('mouseleave', id, () => { map.getCanvas().style.cursor = ''; });
    });

    // Fit to the shapes inside Kano State: a few early samples sit elsewhere (near Abuja) and would zoom out to Nigeria.
    const inKano = f => { const c = centre(f.geometry); return c && c[0] >= KANO[0][0] && c[0] <= KANO[1][0] && c[1] >= KANO[0][1] && c[1] <= KANO[1][1]; };
    const kano = d.drawn.features.filter(inKano), outside = d.drawn.features.length - kano.length;
    const b = bounds(kano);
    if (b) map.fitBounds(b, { padding: 60, maxZoom: 15, duration: 0 });
    const note = document.getElementById('gd-map-note');
    if (note) note.textContent = `${d.drawn.features.length.toLocaleString()} shape${d.drawn.features.length === 1 ? '' : 's'} drawn${d.more ? ` (the newest ${d.limit.toLocaleString()})` : ''}, coloured by department`
      + (outside ? ` (${outside} outside Kano State, not on this map)` : '') + ` · ${d.reference.length.toLocaleString()} reference plots in grey.`;
    say('');
  }

  function centre(g) {
    const pts = [];
    const walk = c => { if (typeof c[0] === 'number') pts.push(c); else c.forEach(walk); };
    try { walk(g.coordinates); } catch (e) { return null; }
    if (!pts.length) return null;
    return [pts.reduce((a, p) => a + p[0], 0) / pts.length, pts.reduce((a, p) => a + p[1], 0) / pts.length];
  }

  function bounds(features) {
    let w = 180, s = 90, e = -180, n = -90, any = false;
    const walk = c => { if (typeof c[0] === 'number') { any = true; w = Math.min(w, c[0]); e = Math.max(e, c[0]); s = Math.min(s, c[1]); n = Math.max(n, c[1]); } else c.forEach(walk); };
    features.forEach(f => { try { walk(f.geometry.coordinates); } catch (x) { /* skip */ } });
    return any ? [[w, s], [e, n]] : null;
  }

  const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  function popup(e) {
    const p = e.features[0].properties;
    new maplibregl.Popup({ closeButton: true, maxWidth: '260px' }).setLngLat(e.lngLat).setHTML(
      `<div style="font-weight:700;margin-bottom:4px"><span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:${esc(p.colour)};margin-right:6px"></span>${esc(p.layer)}${p.oid != null ? ' · OID ' + esc(p.oid) : ''}</div>`
      + `<div>${esc(p.dept)}</div><div style="color:#64748b">Drawn by <b style="color:#0f172a">${esc(p.who)}</b><br>${esc(p.when)}</div>`
    ).addTo(map);
  }

  document.querySelectorAll('.gd-mapbar [data-base]').forEach(btn => btn.addEventListener('click', () => {
    if (!map || !map.getLayer('imagery')) return;
    const img = btn.dataset.base === 'imagery';
    map.setLayoutProperty('imagery', 'visibility', img ? 'visible' : 'none');
    document.querySelectorAll('.gd-mapbar [data-base]').forEach(b => b.classList.toggle('on', b === btn));
  }));
  const refBtn = document.querySelector('.gd-mapbar [data-ref]');
  if (refBtn) refBtn.addEventListener('click', () => {
    if (!map || !map.getLayer('ref-dot')) return;
    const on = !refBtn.classList.contains('on');
    refBtn.classList.toggle('on', on);
    ['ref-heat', 'ref-dot'].forEach(id => map.setLayoutProperty(id, 'visibility', on ? 'visible' : 'none'));
  });

  // ---- Export: the table on the tab shown, as CSV (opens in Excel) ----------------------------------------------
  window.gdExport = function (tab) {
    const t = document.getElementById('gd-t-' + tab);
    if (!t) return;
    const cell = td => '"' + td.innerText.replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"';
    const rows = [...t.querySelectorAll('tr')].filter(tr => !tr.querySelector('td[colspan]')).map(tr => [...tr.children].map(cell).join(','));
    const blob = new Blob(['﻿' + rows.join('\r\n')], { type: 'text/csv;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${GD.exportName}-${tab}.csv`;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  };

  charts();
  mapInit();
  if (window.lucide) window.lucide.createIcons();
})();
