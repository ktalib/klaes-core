// Node check of the Buffer tool's geometry (bufMake in public/js/survey-plan-check.js), with the real JSTS and proj4
// from public/maps/vendor. Run: node tests/js/survey-buffer.test.js
const fs = require('fs'), path = require('path');
const pub = path.join(__dirname, '../../public');
global.window = global; global.self = global;
const proj4 = require(path.join(pub, 'maps/vendor/proj4.js'));
const J = require(path.join(pub, 'maps/vendor/jsts.min.js'));
proj4.defs('EPSG:26332', '+proj=utm +zone=32 +ellps=clrk80 +towgs84=-92,-93,122,0,0,0,0 +units=m +no_defs');
const src = fs.readFileSync(path.join(pub, 'js/survey-plan-check.js'), 'utf8');
const grab = name => { const a = src.indexOf(`  function ${name}(`); if (a < 0) throw new Error('no ' + name); let i = src.indexOf('{', a), depth = 0;
  for (; i < src.length; i++) { if (src[i] === '{') depth++; else if (src[i] === '}' && --depth === 0) break; } return src.slice(a, i + 1); };
const gridCode = () => 26332;
const toXY = (code, lon, lat) => proj4('EPSG:4326', 'EPSG:' + code, [lon, lat]);
const toLL = (code, x, y) => proj4('EPSG:' + code, 'EPSG:4326', [x, y]);
eval(grab('bufMake') + '; globalThis.bufMake = bufMake;');

let fail = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fail++; };
// Area of a lon/lat polygon in m² (UTM), holes taken off.
const area = g => g.coordinates.reduce((t, ring, i) => { const p = ring.map(c => toXY(26332, c[0], c[1]));
  const a = Math.abs(p.slice(0, -1).reduce((s, q, k) => s + q[0] * p[k + 1][1] - p[k + 1][0] * q[1], 0) / 2); return t + (i ? -a : a); }, 0);
const at = (x, y) => toLL(26332, x, y);
const X = 480000, Y = 1305000;
const pt = (x, y, props = {}) => ({ type: 'Feature', id: props._fid, geometry: { type: 'Point', coordinates: at(x, y) }, properties: props });
const base = { side: 'FULL', end: 'ROUND', method: 'PLANAR', dis: 'NONE', list: [], dist: 10, field: null, fscale: 1 };

let r = bufMake(J, [pt(X, Y, { _fid: 7, name: 'A' })], base);
ok(r.items.length === 1 && Math.abs(area(r.items[0].geometry) - Math.PI * 100) < 3, 'point, 10 m: a circle of about 314 m² (' + area(r.items[0].geometry).toFixed(1) + ')');
ok(r.items[0].values.BUFF_DIST === 10 && r.items[0].values.ORIG_FID === 7 && r.items[0].values.name === 'A', 'NONE keeps the attributes + BUFF_DIST + ORIG_FID');

const line = { type: 'Feature', id: 1, geometry: { type: 'LineString', coordinates: [at(X, Y), at(X + 100, Y)] }, properties: { _fid: 1 } };
const aRound = area(bufMake(J, [line], base).items[0].geometry), aFlat = area(bufMake(J, [line], { ...base, end: 'FLAT' }).items[0].geometry);
ok(Math.abs(aFlat - 2000) < 5 && Math.abs(aRound - 2000 - Math.PI * 100) < 6, `line 100 m, 10 m: FLAT ${aFlat.toFixed(0)} m², ROUND ${aRound.toFixed(0)} m²`);
const left = bufMake(J, [line], { ...base, side: 'LEFT', end: 'FLAT' }).items[0].geometry, right = bufMake(J, [line], { ...base, side: 'RIGHT', end: 'FLAT' }).items[0].geometry;
const cy = g => g.coordinates[0].reduce((t, c) => t + toXY(26332, c[0], c[1])[1], 0) / g.coordinates[0].length;
ok(Math.abs(area(left) - 1000) < 5 && cy(left) > Y && cy(right) < Y, 'LEFT is north of an eastward line, RIGHT south, 1,000 m² each');

const sq = { type: 'Feature', id: 2, geometry: { type: 'Polygon', coordinates: [[at(X, Y), at(X + 20, Y), at(X + 20, Y + 20), at(X, Y + 20), at(X, Y)]] }, properties: { _fid: 2 } };
const full = bufMake(J, [sq], { ...base, dist: 5 }).items[0].geometry, out = bufMake(J, [sq], { ...base, dist: 5, side: 'OUTSIDE_ONLY' }).items[0].geometry;
ok(out.coordinates.length === 2 && Math.abs(area(full) - area(out) - 400) < 3, 'OUTSIDE_ONLY: the plot cut out as a hole (400 m² less)');

const three = [pt(X, Y, { _fid: 1, kind: 'a' }), pt(X + 8, Y, { _fid: 2, kind: 'a' }), pt(X + 500, Y, { _fid: 3, kind: 'b' })];
ok(bufMake(J, three, { ...base, dis: 'NONE', dist: 5 }).items.length === 3, 'Dissolve NONE: three buffers');
const all = bufMake(J, three, { ...base, dis: 'ALL', dist: 5 }).items;
ok(all.length === 2 && all.every(i => i.values.BUFF_DIST === 5 && !('ORIG_FID' in i.values)), 'Dissolve ALL: the two touching merge; the far one is its own piece');
const lst = bufMake(J, [...three, pt(X + 1000, Y, { _fid: 4, kind: 'a' })], { ...base, dis: 'LIST', list: ['kind'], dist: 5 }).items;
ok(lst.length === 3 && lst.filter(i => i.values.kind === 'a').length === 2 && Object.keys(lst[0].values).join() === 'kind', 'Dissolve LIST by kind: a (merged pair + far one), b; only the listed field');

const byField = bufMake(J, [pt(X, Y, { _fid: 1, d: 20 }), pt(X + 300, Y, { _fid: 2, d: null })], { ...base, dist: null, field: 'd', fscale: 1 }).items;
ok(byField.length === 1 && Math.abs(area(byField[0].geometry) - Math.PI * 400) < 10, 'Distance from a field: 20 m used; a blank distance makes no buffer');

const geo = bufMake(J, [pt(X, Y, { _fid: 1 })], { ...base, method: 'GEODESIC', dist: 1000 }).items[0].geometry;
ok(Math.abs(area(geo) - Math.PI * 1e6) / (Math.PI * 1e6) < 0.01, 'GEODESIC 1 km: within 1% of π km² (' + (area(geo) / 1e6).toFixed(4) + ' km²)');

console.log(fail ? fail + ' FAILED' : 'ALL PASS');
process.exit(fail ? 1 : 0);
