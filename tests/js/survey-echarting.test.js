// Node check of e-Charting chtCorners / chtPolygonize / chtPayload, lifted from public/js/survey-plan-check.js.
const fs = require('fs');
const src = fs.readFileSync(process.argv[2] || require('path').join(__dirname, '../../public/js/survey-plan-check.js'), 'utf8');
const grab = name => { const a = src.indexOf(`  function ${name}(`); if (a < 0) throw new Error('no ' + name); let i = src.indexOf('{', a), depth = 0;
  for (; i < src.length; i++) { if (src[i] === '{') depth++; else if (src[i] === '}' && --depth === 0) break; } return src.slice(a, i + 1); };
const CHT_ANGLE = 2, CHT_SNAP_M = 0.05, SNAP_PX = 12, map = null;
const gridCode = () => 0;
// metres from lon/lat (local flat projection, good enough for a test)
const toXY = (code, lon, lat) => [lon * 111320 * Math.cos(12 * Math.PI / 180), lat * 110574];
const wcb = az => az.toFixed(1);
eval(grab('chtCorners') + grab('chtPolygonize') + grab('chtPayload') + '; globalThis.T = { chtCorners, chtPolygonize, chtPayload };');
let fail = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fail++; };
const d = 0.0003; // ~33 m
const sq = [[8.5, 12], [8.5 + d, 12], [8.5 + d, 12 + d], [8.5, 12 + d]];
ok(T.chtCorners(sq).length === 4, 'square: 4 corners');
// a side drawn with extra clicks along it (almost straight) and a repeated click
const noisy = [[8.5, 12], [8.5 + d / 3, 12 + 0.0000001], [8.5 + 2 * d / 3, 12], [8.5 + d, 12], [8.5 + d, 12], [8.5 + d, 12 + d], [8.5, 12 + d]];
ok(T.chtCorners(noisy).length === 4, 'extra clicks on a straight side and a double click are not corners');
// a real 10-degree bend stays
const bend = [[8.5, 12], [8.5 + d, 12], [8.5 + d * 1.5, 12 + d * 0.09], [8.5 + d, 12 + d], [8.5, 12 + d]];
ok(T.chtCorners(bend).length === 5, 'a real bend stays a corner');
// four sides drawn as separate lines, one reversed, ends 1 cm apart
const e = 0.0000001;
const lines = [[sq[0], sq[1]], [sq[2], [sq[1][0] + e, sq[1][1]]], [sq[2], sq[3]], [sq[3], [sq[0][0], sq[0][1] + e]]];
const ring = T.chtPolygonize(lines);
ok(ring && T.chtCorners(ring).length === 4, 'four separate sides (one reversed, 1 cm gaps) polygonize into the plot');
ok(T.chtPolygonize(lines.slice(0, 3)) === null, 'three sides of four: not closed yet');
ok(T.chtPolygonize([[sq[0], sq[1]], [[8.6, 12.1], [8.61, 12.1]]]) === null, 'a side that does not join: no plot');
ok(T.chtPolygonize([[...sq, [sq[0][0] + e, sq[0][1]]]]) !== null, 'one line drawn all round and back to the start closes');
const pl = T.chtPayload(sq);
ok(pl.points.length === 4 && pl.lines.length === 4 && pl.points.every(p => p.auto && p.beacon_no === null), 'payload: 4 corner points without beacon numbers, 4 lines');
ok(Math.abs(pl.polygon.area_sqm - 33.4 * 33.17) < 40, 'payload: area about 1,100 m² (' + pl.polygon.area_sqm + ')');
ok(pl.lines.every((l, i) => l.coords[1][0] === pl.lines[(i + 1) % 4].coords[0][0]), 'payload: lines run corner to corner round the plot');
console.log(fail ? fail + ' FAILED' : 'ALL PASS');
process.exit(fail ? 1 : 0);
