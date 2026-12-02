"""Cut several georeferenced sheets (scanned map sheets, GeoTIFFs) into ONE set of web map tiles.

The sheets are stacked in a VRT in the order given, so a later sheet is drawn over an earlier one where they overlap
(give them west to east, and the next sheet covers the legend strip of the one before). Only the tiles over a sheet
are rendered, not the whole box around them. Tiles and merging as make_tiles.py (XYZ, Web Mercator, 256 px WebP).

Usage: make_sheet_tiles.py OUT_DIR MIN_ZOOM MAX_ZOOM SHEET.tif [SHEET.tif ...] [--each] [--workers 24] [--quality 82]
       a sheet may be given as LABEL=PATH to name it in tiles.json.
Writes OUT_DIR/{z}/{x}/{y}.webp and OUT_DIR/tiles.json (bounds, zooms, count, sheets).
With --each, one set per sheet instead: OUT_DIR/<sheet>/{z}/{x}/{y}.webp + tiles.json, and OUT_DIR/index.json.
"""
import argparse, json, os, re, sys, tempfile, time
from multiprocessing import Pool
from xml.sax.saxutils import escape

import rasterio
from rasterio.warp import transform_bounds

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import make_tiles as mt  # noqa: E402

DTYPES = {'uint8': 'Byte', 'uint16': 'UInt16', 'int16': 'Int16'}


def build_vrt(sheets, path):
    infos = []
    for label, src in sheets:
        with rasterio.open(src) as ds:
            if ds.transform.b or ds.transform.d:
                raise SystemExit(f'{src}: turned (not north-up); run scan_to_geotiff.py on it first')
            infos.append(dict(label=label, src=os.path.abspath(src), crs=ds.crs, b=ds.bounds, w=ds.width, h=ds.height,
                              count=ds.count, dtype=ds.dtypes[0], nodata=ds.nodata, res=ds.transform.a))
    crs = infos[0]['crs']
    for i in infos:
        if i['crs'] != crs:
            raise SystemExit(f"{i['src']}: {i['crs']}, not {crs} like the first sheet")
    res = min(i['res'] for i in infos)
    left, top = min(i['b'].left for i in infos), max(i['b'].top for i in infos)
    right, bottom = max(i['b'].right for i in infos), min(i['b'].bottom for i in infos)
    W, H = int(round((right - left) / res)), int(round((top - bottom) / res))
    out = [f'<VRTDataset rasterXSize="{W}" rasterYSize="{H}">', f'  <SRS>{escape(crs.to_wkt())}</SRS>',
           f'  <GeoTransform>{left!r}, {res!r}, 0, {top!r}, 0, {-res!r}</GeoTransform>']
    for band in (1, 2, 3):
        out.append(f'  <VRTRasterBand dataType="UInt16" band="{band}"><NoDataValue>256</NoDataValue>')
        for i in infos:
            b = i['b']
            dx, dy = (b.left - left) / res, (top - b.top) / res
            dw, dh = (b.right - b.left) / res, (b.top - b.bottom) / res
            nd = f"<NODATA>{i['nodata']:g}</NODATA>" if i['nodata'] is not None else ''
            out.append(f"    <ComplexSource><SourceFilename relativeToVRT=\"0\">{escape(i['src'])}</SourceFilename>"
                       f"<SourceBand>{min(band, i['count'])}</SourceBand>"
                       f"<SrcRect xOff=\"0\" yOff=\"0\" xSize=\"{i['w']}\" ySize=\"{i['h']}\"/>"
                       f"<DstRect xOff=\"{dx:.6f}\" yOff=\"{dy:.6f}\" xSize=\"{dw:.6f}\" ySize=\"{dh:.6f}\"/>{nd}</ComplexSource>")
        out.append('  </VRTRasterBand>')
    out.append('</VRTDataset>')
    with open(path, 'w', encoding='utf-8') as f:
        f.write('\n'.join(out))
    return infos, crs, (left, bottom, right, top)


def cut(sheets, out, minz, maxz, workers, quality):
    """Cut the sheets (stacked in the order given) into one tile set in OUT; returns what tiles.json holds."""
    os.makedirs(out, exist_ok=True)
    # The VRT names the source paths, so it is kept out of OUT_DIR (served to the browser) and removed at the end.
    vrt = os.path.join(tempfile.gettempdir(), f'klaes-sheets-{os.getpid()}.vrt')
    infos, crs, box = build_vrt(sheets, vrt)
    t0 = time.time()

    # The tiles over each sheet, at every zoom (a set: neighbouring sheets share tiles).
    want = {z: set() for z in range(minz, maxz + 1)}
    for i in infos:
        b3857 = transform_bounds(crs, 'EPSG:3857', *i['b'])
        i['ll'] = transform_bounds(crs, 'EPSG:4326', *i['b'])
        for z in want:
            xs, ys = mt.tile_range(z, b3857)
            want[z].update((x, y) for x in xs for y in ys)

    jobs = [(maxz, x, y, out, quality) for x, y in sorted(want[maxz])]
    print(f'{len(infos)} sheets; z{maxz}: {len(jobs)} tiles to render', flush=True)
    total = 0
    with Pool(workers, initializer=mt._init, initargs=(vrt, None)) as pool:
        done = 0
        for k, r in enumerate(pool.imap_unordered(mt.render, jobs, chunksize=16)):
            done += r
            if k and k % 5000 == 0:
                print(f'  {k}/{len(jobs)} ({time.time() - t0:.0f}s)', flush=True)
    total += done
    print(f'z{maxz}: {done} written, {time.time() - t0:.0f}s', flush=True)
    for z in range(maxz - 1, minz - 1, -1):
        jobs = [(z, x, y, out, quality) for x, y in sorted(want[z])]
        with Pool(workers) as pool:
            done = sum(pool.imap_unordered(mt.merge, jobs, chunksize=16))
        total += done
        print(f'z{z}: {done} written, {time.time() - t0:.0f}s', flush=True)

    ll = transform_bounds(crs, 'EPSG:4326', *box)
    info = {'source': ', '.join(i['label'] for i in infos), 'bounds': ll, 'minzoom': minz, 'maxzoom': maxz,
            'tiles': total, 'format': 'webp', 'made': time.strftime('%Y-%m-%d %H:%M'),
            'sheets': [{'name': i['label'], 'file': os.path.basename(i['src']), 'bounds': i['ll']} for i in infos]}
    json.dump(info, open(os.path.join(out, 'tiles.json'), 'w'), indent=1)
    os.remove(vrt)
    print('done', total, 'tiles', f'{time.time() - t0:.0f}s')
    return info


def slug(label):
    return re.sub(r'[^a-z0-9]+', '-', label.lower()).strip('-')


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('out'); ap.add_argument('minz', type=int); ap.add_argument('maxz', type=int); ap.add_argument('sheets', nargs='+')
    ap.add_argument('--workers', type=int, default=24); ap.add_argument('--quality', type=int, default=82)
    # --each: one tile set per sheet, OUT_DIR/<sheet>/..., so each sheet is its own layer on the map (user, 2026-12-02:
    # "the 18 GeoTIFFs shld be listed not combined"); OUT_DIR/index.json lists them in the order given.
    ap.add_argument('--each', action='store_true')
    a = ap.parse_args()
    sheets = [(s.split('=', 1) if '=' in s and not os.path.exists(s) else (os.path.splitext(os.path.basename(s))[0], s)) for s in a.sheets]
    if not a.each:
        cut(sheets, a.out, a.minz, a.maxz, a.workers, a.quality)
        return
    index = []
    for label, src in sheets:
        key = slug(label)
        print(f'--- {label} -> {key}', flush=True)
        info = cut([(label, src)], os.path.join(a.out, key), a.minz, a.maxz, a.workers, a.quality)
        index.append({'key': key, 'name': label, 'file': os.path.basename(src), 'bounds': info['bounds'],
                      'minzoom': a.minz, 'maxzoom': a.maxz, 'tiles': info['tiles'], 'made': info['made']})
    json.dump({'made': time.strftime('%Y-%m-%d %H:%M'), 'sheets': index}, open(os.path.join(a.out, 'index.json'), 'w'), indent=1)


if __name__ == '__main__':
    main()
