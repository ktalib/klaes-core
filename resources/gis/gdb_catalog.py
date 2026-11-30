"""
Geodatabase Catalog for the Survey Plan card (Recording 5, 2026-11-16): a browser cannot read an Esri File
Geodatabase, so the server lists what is inside it and sends back only the layers picked, as GeoJSON.

  gdb_catalog.py list <folder.gdb> [--tables]              -> JSON on stdout: every layer with its feature dataset
                                                              (--tables: standalone tables too, geometry null; used by
                                                              replica Synchronize, 2026-11-27)
  gdb_catalog.py read <folder.gdb> <out.json> <max> [--bbox=x1,y1,x2,y2] L1 L2 -> out.json: {layers: [{name, crs, count, truncated, fc}]}

Coordinates are left as stored (no reprojection): the card converts them with its own Minna definitions, as it does
for a shapefile's .prj (an ESRI CRS leaves out the Minna datum shift). Run with the gis-py venv (pyogrio / GDAL).
"""
import json
import os
import sys
import tempfile
import warnings

warnings.filterwarnings('ignore')

import pyogrio
import pyogrio.raw as raw


def datasets(gdb):
    """Layer name -> its feature dataset, from the GDB_Items system table (paths like \\Dataset\\Layer)."""
    out = {}
    try:
        meta, _, _, fields = raw.read(gdb, layer='GDB_Items', read_geometry=False, columns=['Path', 'Name'], LIST_ALL_TABLES='YES')
        cols = list(meta['fields'])
        paths = fields[cols.index('Path')]
        for p in paths:
            if not p:
                continue
            parts = [x for x in str(p).split('\\') if x]
            if len(parts) == 2:
                out[parts[1].lower()] = parts[0]
    except Exception:
        pass
    return out


def crs_name(wkt):
    if not wkt:
        return ''
    for key in ('PROJCRS["', 'PROJCS["', 'GEOGCRS["', 'GEOGCS["'):
        i = wkt.find(key)
        if i >= 0:
            return wkt[i + len(key):wkt.find('"', i + len(key))]
    return wkt[:60]


def cmd_list(gdb, tables=False):
    ds = datasets(gdb)
    layers = []
    for name, geom in pyogrio.list_layers(gdb):
        name = str(name)
        if geom is None and (not tables or name.upper().startswith('GDB_')):   # tables: nothing to draw (system tables never)
            continue
        try:
            info = pyogrio.read_info(gdb, layer=name)
            count, crs = int(info.get('features') or 0), info.get('crs') or ''
        except Exception:
            count, crs = None, ''
        layers.append({'name': name, 'dataset': ds.get(name.lower(), ''), 'geometry': str(geom) if geom is not None else None, 'count': count, 'crs': crs_name(crs), 'crs_wkt': crs})
    print(json.dumps({'layers': layers}))


def plain(v):
    """A table cell as JSON: numpy numbers to Python, dates to ISO text, NaN / NaT to null."""
    if v is None:
        return None
    if hasattr(v, 'item'):
        try:
            v = v.item()
        except Exception:
            v = str(v)
    if isinstance(v, float) and v != v:
        return None
    if isinstance(v, bytes):
        return v.decode('utf-8', 'replace')
    if hasattr(v, 'isoformat'):
        return v.isoformat()
    if isinstance(v, (int, float, str, bool)):
        return v
    s = str(v)
    return None if s in ('NaT', 'nan') else s


def cmd_read(gdb, out, cap, names, bbox=None):
    result = []
    for name in names:
        info = pyogrio.read_info(gdb, layer=name)
        total = int(info.get('features') or 0)
        if not info.get('geometry_type'):   # a standalone table: rows with no shape
            meta, _, _, fields = raw.read(gdb, layer=name, max_features=cap, read_geometry=False)
            cols = list(meta['fields'])
            feats = [{'type': 'Feature', 'geometry': None, 'properties': {c: plain(fields[k][i]) for k, c in enumerate(cols)}}
                     for i in range(len(fields[0]) if fields else 0)]
            result.append({'name': name, 'crs': '', 'crs_wkt': '', 'count': total, 'truncated': len(feats) >= cap, 'bbox': False,
                           'table': True, 'fc': {'type': 'FeatureCollection', 'features': feats}})
            continue
        meta, _, geom, fields = raw.read(gdb, layer=name, max_features=cap, bbox=bbox)
        tmp = tempfile.NamedTemporaryFile(suffix='.geojson', delete=False)
        tmp.close()
        os.unlink(tmp.name)
        try:
            # GeoJSON as stored: no RFC 7946 reprojection to WGS 84.
            raw.write(tmp.name, geom, fields, fields=meta['fields'], driver='GeoJSON', geometry_type=meta['geometry_type'],
                      crs=None, encoding='UTF-8', layer=name, RFC7946='NO')
            with open(tmp.name, encoding='utf-8') as fh:
                fc = json.load(fh)
        finally:
            if os.path.exists(tmp.name):
                os.unlink(tmp.name)
        fc.pop('crs', None)
        result.append({'name': name, 'crs': crs_name(meta.get('crs') or ''), 'crs_wkt': meta.get('crs') or '', 'count': total,
                       'truncated': len(fc.get('features', [])) >= cap, 'bbox': bool(bbox), 'fc': fc})
    with open(out, 'w', encoding='utf-8') as fh:
        json.dump({'layers': result}, fh)


if __name__ == '__main__':
    if sys.argv[1] == 'list':
        cmd_list(sys.argv[2], '--tables' in sys.argv[3:])
    elif sys.argv[1] == 'read':
        rest = sys.argv[5:]
        box = next((a for a in rest if a.startswith('--bbox=')), None)
        names = [a for a in rest if not a.startswith('--bbox=')]
        cmd_read(sys.argv[2], sys.argv[3], int(sys.argv[4]), names, tuple(float(v) for v in box[7:].split(',')) if box else None)
