"""Create Feature > Save to this computer (Kunle, 2026-11-23): one feature layer -> a zipped Shapefile or a layer inside
a zipped Esri File Geodatabase, with the layer's own fields (names and types) even when it has no shapes yet.
Usage: python layer_export.py <input.json> <output.zip>
input.json = {"format": "shp"|"gdb", "epsg": 26332, "name": "Parcels", "gdb": "work", "geometry_type": "point"|"line"|"polygon",
              "fields": [{"name", "type", "alias", "domain": {"name", "codes": [[code, description], ...], "note"}}],
              "subtypes": {"field", "default", "items": [{"code", "description", "defaults": {}, "domains": {field: domain}}]},
              "features": [{"geometry": GeoJSON in X / Y of epsg, "properties": {}}]}
Field types: integer, decimal, text, date, boolean, image (written as text: the picture's link).

Drop-down lists (user, 2026-11-23): in a File Geodatabase each field's domain is written as an ArcGIS coded value domain
and attached to the field, the field aliases are kept, and the subtype field gets a coded domain of the subtype codes
(GDAL cannot write ArcGIS subtypes themselves). A Shapefile cannot hold domains, so the zip carries <layer>_domains.csv;
both formats carry <layer>_subtypes.csv when the layer has subtypes (each subtype's default values and domains)."""
import csv
import ctypes
import glob
import json
import os
import shutil
import struct
import sys
import tempfile
import warnings
import zipfile

import numpy as np
import pyogrio
from pyogrio.raw import write

warnings.filterwarnings('ignore')   # GDAL's notes (Date written as DateTime ...) are not errors

GEOM = {'point': 'Point', 'line': 'LineString', 'polygon': 'Polygon'}
OGR_TYPE = {'integer': 0, 'decimal': 2, 'text': 4}          # OFTInteger, OFTReal, OFTString
ALTER_DOMAIN, ALTER_ALIAS = 0x40, 0x80                      # ALTER_DOMAIN_FLAG, ALTER_ALTERNATIVE_NAME_FLAG
ALTER_DEFAULT = 0x10                                        # ALTER_DEFAULT_FLAG


def wkb(g):
    """GeoJSON Point / LineString / Polygon as little-endian 2D WKB (no shapely in this environment)."""
    t, c = g['type'], g['coordinates']
    pt = lambda p: struct.pack('<dd', float(p[0]), float(p[1]))  # noqa: E731
    if t == 'Point':
        return struct.pack('<BI', 1, 1) + pt(c)
    if t == 'LineString':
        return struct.pack('<BII', 1, 2, len(c)) + b''.join(pt(p) for p in c)
    if t == 'Polygon':
        return struct.pack('<BII', 1, 3, len(c)) + b''.join(struct.pack('<I', len(r)) + b''.join(pt(p) for p in r) for r in c)
    raise ValueError('unsupported geometry ' + t)


def column(kind, values, gdb):
    """One field's values as a numpy array, and the mask of the blank ones (written as null)."""
    blank = np.array([v is None or v == '' for v in values], dtype=bool)
    if kind == 'integer':
        arr = np.array([0 if b else int(float(v)) for v, b in zip(values, blank)], dtype=np.int32 if gdb else np.int64)
    elif kind == 'decimal':
        arr = np.array([0.0 if b else float(v) for v, b in zip(values, blank)], dtype=np.float64)
    elif kind == 'date':
        arr = np.array([np.datetime64('NaT') if b else np.datetime64(str(v)[:10]) for v, b in zip(values, blank)], dtype='datetime64[D]')
    elif kind == 'boolean':
        arr = np.array([1 if v in (True, 1, '1', 'true') else 0 for v in values], dtype=np.int32)
    else:
        arr = np.array(['' if b else str(v) for v, b in zip(values, blank)], dtype=object)
    return arr, blank


class OgrCodedValue(ctypes.Structure):
    _fields_ = [('code', ctypes.c_char_p), ('value', ctypes.c_char_p)]


def gdal():
    """GDAL's C library as bundled with pyogrio (pyogrio has no call for field domains)."""
    libs = os.path.abspath(os.path.join(os.path.dirname(pyogrio.__file__), '..', 'pyogrio.libs'))
    os.add_dll_directory(libs)
    lib = ctypes.CDLL([p for p in glob.glob(os.path.join(libs, '*.dll')) if os.path.basename(p).lower().startswith('gdal')][0])
    vp, cp = ctypes.c_void_p, ctypes.c_char_p
    sig = {
        'GDALOpenEx': (vp, [cp, ctypes.c_uint, vp, vp, vp]), 'GDALClose': (None, [vp]),
        'GDALDatasetGetLayerByName': (vp, [vp, cp]), 'OGR_L_GetLayerDefn': (vp, [vp]),
        'OGR_FD_GetFieldIndex': (ctypes.c_int, [vp, cp]), 'OGR_FD_GetFieldDefn': (vp, [vp, ctypes.c_int]),
        'OGR_Fld_GetType': (ctypes.c_int, [vp]), 'OGR_Fld_Create': (vp, [cp, ctypes.c_int]), 'OGR_Fld_Destroy': (None, [vp]),
        'OGR_Fld_SetDomainName': (None, [vp, cp]), 'OGR_Fld_SetAlternativeName': (None, [vp, cp]), 'OGR_Fld_SetDefault': (None, [vp, cp]),
        'OGR_L_AlterFieldDefn': (ctypes.c_int, [vp, ctypes.c_int, vp, ctypes.c_int]),
        'OGR_CodedFldDomain_Create': (vp, [cp, cp, ctypes.c_int, ctypes.c_int, ctypes.POINTER(OgrCodedValue)]),
        'GDALDatasetAddFieldDomain': (ctypes.c_bool, [vp, vp, ctypes.POINTER(cp)]), 'OGR_FldDomain_Destroy': (None, [vp]),
    }
    for n, (res, args) in sig.items():
        f = getattr(lib, n)
        f.restype, f.argtypes = res, args
    return lib


def gdb_domains(path, layer, fields, subtypes):
    """Each field's coded value domain (and alias) on the layer inside the .gdb; the subtype field: the subtype codes."""
    lib = gdal()
    ds = lib.GDALOpenEx(path.encode('utf-8'), 0x04 | 0x01, None, None, None)   # GDAL_OF_VECTOR | GDAL_OF_UPDATE
    if not ds:
        raise RuntimeError('the Geodatabase could not be opened to add its domains')
    try:
        lyr = lib.GDALDatasetGetLayerByName(ds, layer.encode('utf-8'))
        defn = lib.OGR_L_GetLayerDefn(lyr)
        made = set()
        jobs = [(f['name'], f.get('alias'), f.get('domain'), f.get('default'), f.get('type')) for f in fields]
        if subtypes and subtypes.get('field'):
            jobs = [(n, a, {'name': f"{layer}_{n}_Subtypes", 'codes': [[str(it['code']), it['description']] for it in subtypes['items']]}, dv, t)
                    if n == subtypes['field'] else (n, a, dm, dv, t) for n, a, dm, dv, t in jobs]
        for fname, alias, dm, dv, kind in jobs:
            i = lib.OGR_FD_GetFieldIndex(defn, fname.encode('utf-8'))
            if i < 0:
                continue
            ftype = lib.OGR_Fld_GetType(lib.OGR_FD_GetFieldDefn(defn, i))
            flags = 0
            new = lib.OGR_Fld_Create(fname.encode('utf-8'), ftype)
            if alias and alias != fname:
                lib.OGR_Fld_SetAlternativeName(new, alias.encode('utf-8'))
                flags |= ALTER_ALIAS
            # The field's Default Value (Kunle, 2026-11-23), as GDAL writes it: text and dates quoted, numbers bare.
            if dv not in (None, ''):
                if kind in ('integer', 'decimal'):
                    lit = str(dv)
                elif kind == 'boolean':
                    lit = '1' if str(dv).lower() in ('1', 'true', 'yes') else '0'
                elif kind == 'date':
                    lit = "'%s'" % str(dv)[:10].replace('-', '/')
                else:
                    lit = "'%s'" % str(dv).replace("'", "''")
                lib.OGR_Fld_SetDefault(new, lit.encode('utf-8'))
                flags |= ALTER_DEFAULT
            codes = (dm or {}).get('codes') or []
            if codes and ftype in OGR_TYPE.values():
                dname = (dm.get('name') or fname)[:120]
                if dname not in made:
                    keep = [ctypes.c_char_p(str(c).encode('utf-8')) for c, _ in codes] + [ctypes.c_char_p(str(v if v not in (None, '') else c).encode('utf-8')) for c, v in codes]
                    arr = (OgrCodedValue * (len(codes) + 1))()
                    for k in range(len(codes)):
                        arr[k].code, arr[k].value = keep[k], keep[len(codes) + k]
                    arr[len(codes)].code, arr[len(codes)].value = None, None
                    h = lib.OGR_CodedFldDomain_Create(dname.encode('utf-8'), (dm.get('note') or '').encode('utf-8'), ftype, 0, arr)
                    why = ctypes.c_char_p()
                    if h and lib.GDALDatasetAddFieldDomain(ds, h, ctypes.byref(why)):
                        made.add(dname)
                    elif h and spec_existing(path, dname):
                        made.add(dname)   # already in the .gdb (a layer added to an existing one): use it
                    if h:
                        lib.OGR_FldDomain_Destroy(h)
                if dname in made:
                    lib.OGR_Fld_SetDomainName(new, dname.encode('utf-8'))
                    flags |= ALTER_DOMAIN
            if flags:
                lib.OGR_L_AlterFieldDefn(lyr, i, new, flags)
            lib.OGR_Fld_Destroy(new)
    finally:
        lib.GDALClose(ds)


def spec_existing(path, dname):
    """Is a domain of this name already in the .gdb (one added to before)?"""
    try:
        return dname in _domains(path)
    except Exception:
        return False


def _domains(path):
    lib = gdal()
    lib.GDALDatasetGetFieldDomainNames.restype = ctypes.POINTER(ctypes.c_char_p)
    lib.GDALDatasetGetFieldDomainNames.argtypes = [ctypes.c_void_p, ctypes.c_void_p]
    ds = lib.GDALOpenEx(path.encode('utf-8'), 0x04, None, None, None)
    if not ds:
        return set()
    try:
        arr, out, i = lib.GDALDatasetGetFieldDomainNames(ds, None), set(), 0
        while arr and arr[i]:
            out.add(arr[i].decode('utf-8'))
            i += 1
        return out
    finally:
        lib.GDALClose(ds)


def write_csvs(folder, layer, fields, subtypes, short):
    """<layer>_domains.csv (field, code, description) and <layer>_subtypes.csv, beside the data."""
    rows = [(short(f['name']), f.get('alias') or f['name'], (f['domain'] or {}).get('name', ''), c, d)
            for f in fields if f.get('domain') for c, d in (f['domain'].get('codes') or [[f['domain'].get('note', ''), '']])]
    if rows:
        with open(os.path.join(folder, layer + '_domains.csv'), 'w', newline='', encoding='utf-8-sig') as fh:
            w = csv.writer(fh)
            w.writerow(['field', 'alias', 'domain', 'code', 'description'])
            w.writerows(rows)
    if subtypes and subtypes.get('field'):
        with open(os.path.join(folder, layer + '_subtypes.csv'), 'w', newline='', encoding='utf-8-sig') as fh:
            w = csv.writer(fh)
            w.writerow(['subtype_field', 'code', 'description', 'default_subtype', 'field', 'default_value', 'domain', 'domain_values'])
            for it in subtypes['items']:
                names = sorted(set(it.get('defaults', {})) | set(it.get('domains', {}))) or ['']
                for n in names:
                    dm = it.get('domains', {}).get(n) or {}
                    w.writerow([short(subtypes['field']), it['code'], it['description'], 'yes' if it['code'] == subtypes.get('default') else '',
                                short(n) if n else '', it.get('defaults', {}).get(n, ''), dm.get('name', ''),
                                ' | '.join(str(c) for c, _ in (dm.get('codes') or [])) or dm.get('note', '')])


REL_TYPE = {'composite': 0, 'simple': 1}            # GDAL GRT_COMPOSITE, GRT_ASSOCIATION (ArcGIS "simple")
ONE_TO_MANY = 1                                     # GDAL GRC_ONE_TO_MANY


def gdb_relationships(path, rels):
    """Relationship classes in the .gdb (Kunle, Relationship Class.docx; 2026-11-29): each {name, origin, origin_key,
    destination, foreign_key, type, forward, backward}, one-to-many. Returns the names written."""
    lib = gdal()
    vp, cp = ctypes.c_void_p, ctypes.c_char_p
    for n, (res, args) in {
        'GDALRelationshipCreate': (vp, [cp, cp, cp, ctypes.c_int]), 'GDALDestroyRelationship': (None, [vp]),
        'GDALRelationshipSetLeftTableFields': (None, [vp, ctypes.POINTER(cp)]), 'GDALRelationshipSetRightTableFields': (None, [vp, ctypes.POINTER(cp)]),
        'GDALRelationshipSetType': (None, [vp, ctypes.c_int]), 'GDALRelationshipSetForwardPathLabel': (None, [vp, cp]),
        'GDALRelationshipSetBackwardPathLabel': (None, [vp, cp]), 'GDALRelationshipSetRelatedTableType': (None, [vp, cp]),
        'GDALDatasetAddRelationship': (ctypes.c_bool, [vp, vp, ctypes.POINTER(cp)]),
    }.items():
        f = getattr(lib, n)
        f.restype, f.argtypes = res, args
    ds = lib.GDALOpenEx(path.encode('utf-8'), 0x04 | 0x01, None, None, None)   # GDAL_OF_VECTOR | GDAL_OF_UPDATE
    if not ds:
        raise RuntimeError('the Geodatabase could not be opened to add its relationship classes')
    done = []
    try:
        for r in rels:
            h = lib.GDALRelationshipCreate(r['name'].encode('utf-8'), r['origin'].encode('utf-8'), r['destination'].encode('utf-8'), ONE_TO_MANY)
            try:
                lst = lambda s: (cp * 2)(s.encode('utf-8'), None)   # noqa: E731  a one-name, NULL-ended list
                lib.GDALRelationshipSetLeftTableFields(h, lst(r['origin_key']))
                lib.GDALRelationshipSetRightTableFields(h, lst(r['foreign_key']))
                lib.GDALRelationshipSetType(h, REL_TYPE[r['type']])
                lib.GDALRelationshipSetForwardPathLabel(h, r['forward'].encode('utf-8'))
                lib.GDALRelationshipSetBackwardPathLabel(h, r['backward'].encode('utf-8'))
                lib.GDALRelationshipSetRelatedTableType(h, b'features' if r.get('features', True) else b'media')
                why = cp()
                if not lib.GDALDatasetAddRelationship(ds, h, ctypes.byref(why)):
                    raise RuntimeError('relationship class %s: %s' % (r['name'], (why.value or b'refused').decode('utf-8', 'replace')))
                done.append(r['name'])
            finally:
                lib.GDALDestroyRelationship(h)
    finally:
        lib.GDALClose(ds)
    return done


def fabric_relationships(layers, safe):
    """The Plot Fabric's relationship classes for the plotting / e-Charting layers written (each part carries its role,
    its group and KLAES_OID, the shape's own KLAES id, which the keys hold): Plot -> Lines and Plot -> Points (composite,
    on PlotID), Point -> Lines on FromPointID and on ToPointID (simple), Plan -> Plots on PlanID and Sheet -> Plots on SheetID (simple)."""
    groups = {}
    for lay in layers:
        if lay.get('role') and lay.get('group'):
            groups.setdefault(lay['group'], {})[lay['role']] = safe(lay.get('name'), 'layer')
    rels = []
    for g, parts in groups.items():
        base = safe(g, 'Plotting')
        poly, lines, pts, sheets, plan = parts.get('polygon'), parts.get('lines'), parts.get('points'), parts.get('sheets'), parts.get('plan')
        if poly and lines:
            rels.append({'name': base + '_Plot_Lines', 'origin': poly, 'origin_key': 'KLAES_OID', 'destination': lines, 'foreign_key': 'PlotID',
                         'type': 'composite', 'forward': 'Lines', 'backward': 'Plot'})
        if poly and pts:
            rels.append({'name': base + '_Plot_Points', 'origin': poly, 'origin_key': 'KLAES_OID', 'destination': pts, 'foreign_key': 'PlotID',
                         'type': 'composite', 'forward': 'Points', 'backward': 'Plot'})
        if pts and lines:
            rels.append({'name': base + '_FromPoint_Lines', 'origin': pts, 'origin_key': 'KLAES_OID', 'destination': lines, 'foreign_key': 'FromPointID',
                         'type': 'simple', 'forward': 'Lines from it', 'backward': 'From point'})
            rels.append({'name': base + '_ToPoint_Lines', 'origin': pts, 'origin_key': 'KLAES_OID', 'destination': lines, 'foreign_key': 'ToPointID',
                         'type': 'simple', 'forward': 'Lines to it', 'backward': 'To point'})
        if plan and poly:   # e-Charting starts from the Plan (Kunle, 2026-11-29); its plots carry its SheetID (they have no PlanID, 2026-12-04)
            rels.append({'name': base + '_Plan_Plots', 'origin': plan, 'origin_key': 'SheetID', 'destination': poly, 'foreign_key': 'SheetID',
                         'type': 'simple', 'forward': 'Plots', 'backward': 'Plan'})
        if sheets and poly:
            rels.append({'name': base + '_Sheet_Plots', 'origin': sheets, 'origin_key': 'SheetID', 'destination': poly, 'foreign_key': 'SheetID',
                         'type': 'simple', 'forward': 'Plots', 'backward': 'Sheet'})
    return rels


def write_layer(work, fmt, epsg, gdbname, lay, safe, fdataset=None):
    """One layer: a Shapefile in work/, or a layer inside work/<gdbname>.gdb (added beside any already there)."""
    name = safe(lay.get('name'), 'layer')
    # A table (New > Table, 2026-11-27): rows with no shapes; a standalone table in a .gdb, a .dbf for a Shapefile.
    table = lay['geometry_type'] == 'table'
    gtype = None if table else GEOM[lay['geometry_type']]
    feats = list(lay.get('features') or []) if table else [f for f in lay.get('features') or [] if (f.get('geometry') or {}).get('type') == gtype]
    fields = lay.get('fields') or []
    subtypes = lay.get('subtypes') or None
    short = (lambda n: n[:10]) if fmt == 'shp' else (lambda n: n)   # a shapefile keeps 10 characters of a name
    geom = None if table else np.array([wkb(f['geometry']) for f in feats], dtype=object)
    crs = None if table else 'EPSG:%d' % epsg
    data, masks, names = [], [], []
    for fd in fields:
        arr, blank = column(fd['type'], [(f.get('properties') or {}).get(fd['name']) for f in feats], fmt == 'gdb')
        data.append(arr)
        masks.append(blank)
        names.append(short(fd['name']))
    if fmt == 'shp':
        path = os.path.join(work, name + '.shp')
        write(path, geom, data, fields=names, field_mask=masks, geometry_type=gtype, crs=crs, driver='ESRI Shapefile', encoding='UTF-8')
    else:
        path = os.path.join(work, gdbname + '.gdb')
        # Inside a feature dataset of the geodatabase (Kunle, 2026-11-23): GDAL makes the dataset when it is not there yet.
        opts = {'FEATURE_DATASET': fdataset} if fdataset and not table else {}   # a table never sits in a feature dataset
        write(path, geom, data, fields=names, field_mask=masks, geometry_type=gtype, crs=crs, driver='OpenFileGDB', layer=name, layer_options=opts)
        if any(f.get('domain') or f.get('default') not in (None, '') or (f.get('alias') and f['alias'] != f['name']) for f in fields) or subtypes:
            gdb_domains(path, name, fields, subtypes)
    write_csvs(work, name, fields, subtypes, short)
    return len(feats)


def main(src, out):
    spec = json.load(open(src, encoding='utf-8'))
    fmt, epsg = spec['format'], int(spec['epsg'])
    safe = lambda s, d: (''.join(ch if ch.isalnum() or ch == '_' else '_' for ch in (s or ''))[:60] or d)  # noqa: E731
    gdbname = safe(spec.get('gdb'), 'layers')
    # A plotting layer (Kunle, 2026-11-23): "layers" = its Points, Lines and Polygon, written into the same zip / .gdb.
    layers = spec.get('layers') or [spec]
    work = tempfile.mkdtemp(prefix='flexp_')
    try:
        # An existing .gdb chosen on the computer: the layers go into a copy of it (a layer of the same name replaced).
        if spec.get('existing_gdb'):
            shutil.copytree(spec['existing_gdb'], os.path.join(work, gdbname + '.gdb'))
        fd = safe(spec.get('feature_dataset'), '') if fmt == 'gdb' and spec.get('feature_dataset') else None
        # A layer may name its own feature dataset (a KLAES server geodatabase downloaded whole, 2026-11-24).
        n = sum(write_layer(work, fmt, epsg, gdbname, lay, safe, safe(lay['feature_dataset'], '') if fmt == 'gdb' and lay.get('feature_dataset') else fd)
                for lay in layers)
        # A plotting / e-Charting layer in a .gdb: its relationship classes (2026-11-29).
        rels = fabric_relationships(layers, safe) if fmt == 'gdb' else []
        if rels:
            gdb_relationships(os.path.join(work, gdbname + '.gdb'), rels)
        with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
            for d, _s, files in os.walk(work):
                for f in files:
                    p = os.path.join(d, f)
                    z.write(p, os.path.relpath(p, work))
        print('ok', n)
    finally:
        shutil.rmtree(work, ignore_errors=True)


def datasets(gdb):
    """The feature datasets of a .gdb and the feature classes in each (GDB_Items), as JSON on stdout."""
    from pyogrio.raw import read
    m = read(gdb, layer='GDB_Items', columns=['Name', 'Path', 'Type'], read_geometry=False, LIST_ALL_TABLES='YES')
    cols = {n: i for i, n in enumerate(m[0]['fields'])}
    rows = list(zip(*m[3]))
    FD, FC = '{74737149-DCB5-4257-8904-B9724E32A530}', '{70737809-852C-4A03-9E22-2CECEA5B9BFA}'
    out = {'datasets': [], 'classes': []}
    for r in rows:
        t, name, path = str(r[cols['Type']]).upper(), r[cols['Name']], r[cols['Path']] or ''
        if t == FD:
            out['datasets'].append(name)
        elif t == FC:
            parts = [x for x in path.split('\\') if x]
            out['classes'].append({'name': name, 'dataset': parts[0] if len(parts) > 1 else None})
    print(json.dumps(out))


if __name__ == '__main__':
    if sys.argv[1] == '--datasets':
        datasets(sys.argv[2])
    else:
        main(sys.argv[1], sys.argv[2])
