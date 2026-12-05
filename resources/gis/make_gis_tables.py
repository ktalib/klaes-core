"""Kano GIS layers (F:\\GIS Data) -> one SQLite file of attribute tables for the Survey Plan card's
"Open Attribute Table" on the reference layers (Kunle, 2026-11-23: "Parcels has 41,180 ... we click open,
nothing is showing").

Usage: python make_gis_tables.py OUT_FILE [layer ...]
Writes OUT_FILE (e.g. storage/app/gis-tiles/kano_gis_tables.sqlite): a table per layer with every row,
its attributes as text, the shape as GeoJSON in WGS 84 (for zooming to a row) and a lower-case search
column. Same sources and datum shift as make_vector_tiles.py, so a row's shape sits on its tile.
"""
import json
import os
import shutil
import sqlite3
import struct
import sys
import tempfile

from pyogrio.raw import read, write

G = r'F:\GIS Data'
GDB = os.path.join(G, 'ORIGINAL GEOMETRY.gdb')
MINNA_UTM32 = '+proj=utm +zone=32 +a=6378249.145 +rf=293.465 +towgs84=-92,-93,122,0,0,0,0 +units=m +no_defs'
WGS_UTM32 = 'EPSG:32632'

LAYERS = {
    # table: (source, layer, crs, fields or None = all, add the point's X / Y)
    'parcels': (GDB, 'Plot_Parcel', MINNA_UTM32, None, False),
    'beacons': (GDB, 'Beacon_Name', MINNA_UTM32, None, True),
    'roads': (os.path.join(G, 'Kano Roads', 'kano_roads.shp'), None, WGS_UTM32, None, False),
    'control_beacons': (os.path.join(G, 'KANO_METRO', 'BEACONS.shp'), None, WGS_UTM32, None, False),
    'lga': (os.path.join(G, 'kano_lgas', 'Kano_LGAs.shp'), None, 'EPSG:4326', None, False),
    'state': (os.path.join(G, 'Kanostateboundary', 'Kano.shp'), None, 'EPSG:4326', None, False),
}


def point_xy(wkb):
    """X / Y of a WKB point in the source system (metres)."""
    if wkb is None or len(wkb) < 21:
        return None, None
    order = '<' if wkb[0] == 1 else '>'
    x, y = struct.unpack(order + 'dd', wkb[5:21])
    return (None, None) if x != x or y != y else ('%.3f' % x, '%.3f' % y)


def text(v):
    if v is None:
        return None
    if isinstance(v, float):
        if v != v:   # NaN
            return None
        return ('%.6f' % v).rstrip('0').rstrip('.')
    s = str(v).strip()
    return None if s in ('', 'NaT', 'nan', 'None') else s.replace('T00:00:00', '')


def build(con, name):
    src, layer, crs, fields, xy = LAYERS[name]
    meta, _fids, geom, values = read(src, layer=layer, columns=fields)
    names = list(meta['fields'])
    vals = [v.astype(str) if v.dtype.kind in 'Mm' else v for v in values]
    # An empty point (NaN X / Y, one in Beacon_Name) stops the GeoJSON writer: the row stays, without a shape.
    geom = geom.copy()
    for i, w in enumerate(geom):
        if w is not None and meta['geometry_type'] == 'Point' and len(w) >= 21 and any(x != x for x in struct.unpack(('<' if w[0] == 1 else '>') + 'dd', w[5:21])):
            geom[i] = None
    work = tempfile.mkdtemp(prefix='kgis_tbl_')
    try:
        tmp = os.path.join(work, name + '.geojson')
        # RFC 7946 = WGS 84 lon / lat, reprojected by GDAL with the declared datum shift.
        write(tmp, geom, vals, fields=names, geometry_type=meta['geometry_type'], crs=crs, driver='GeoJSON',
              layer_options={'RFC7946': 'YES', 'COORDINATE_PRECISION': '7'})
        with open(tmp, encoding='utf-8') as fh:
            feats = json.load(fh)['features']
    finally:
        shutil.rmtree(work, ignore_errors=True)
    cols = names + (['X', 'Y'] if xy else [])
    con.execute('DROP TABLE IF EXISTS "%s"' % name)
    con.execute('CREATE TABLE "%s" (fid INTEGER PRIMARY KEY, %s, geom TEXT, q TEXT)' % (name, ', '.join('"%s" TEXT' % c for c in cols)))
    rows = []
    for i, f in enumerate(feats):
        p = f.get('properties') or {}
        r = [text(p.get(c)) for c in names]
        if xy:
            r += list(point_xy(geom[i]))
        rows.append([i + 1] + r + [json.dumps(f.get('geometry'), separators=(',', ':')),
                                   ' '.join(str(v) for v in r if v is not None).lower()])
    con.executemany('INSERT INTO "%s" VALUES (%s)' % (name, ','.join('?' * (len(cols) + 3))), rows)
    con.execute('DROP TABLE IF EXISTS "%s__cols"' % name)
    con.execute('CREATE TABLE "%s__cols" (pos INTEGER, name TEXT)' % name)
    con.executemany('INSERT INTO "%s__cols" VALUES (?, ?)' % name, list(enumerate(cols)))
    con.commit()
    print('%s: %d rows, %d columns' % (name, len(rows), len(cols)))


def main():
    out = sys.argv[1]
    tmp = out + '.building'
    if os.path.exists(tmp):
        os.remove(tmp)
    if os.path.exists(out) and sys.argv[2:]:
        shutil.copy(out, tmp)
    con = sqlite3.connect(tmp)
    for name in (sys.argv[2:] or list(LAYERS)):
        build(con, name)
    con.execute('VACUUM')
    con.close()
    os.replace(tmp, out)


if __name__ == '__main__':
    main()
