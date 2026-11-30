<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use PDO;

/**
 * The attribute tables of the Kano GIS reference layers (Kunle, 2026-11-23: "Parcels has 41,180 … if we click
 * Open, nothing is showing"). The map's vector tiles only hold the part of the map loaded, so the table reads
 * every row from storage/app/gis-tiles/kano_gis_tables.sqlite (built by resources/gis/make_gis_tables.py from the
 * same sources as the tiles), a page at a time, with a filter and a sort.
 *
 * MLPP-SG surveyors get the parcels' public set only, as on their tiles (shape, plot, block, TP plan, layout,
 * district, LGA); the filter searches those columns only.
 */
class GisTablesController extends Controller
{
    private const TABLES = [
        'parcels' => 'parcels',
        'beacons' => 'beacons',
        'roads' => 'roads',
        'control-beacons' => 'control_beacons',
        'lga' => 'lga',
        'state' => 'state',
    ];

    private const PUBLIC_PARCEL_FIELDS = ['plotNo', 'blockNo', 'tpPlanNo', 'approvedPlanNo', 'layoutName', 'districtName', 'lgaName', 'SHAPE_Length', 'SHAPE_Area'];

    private const PER_PAGE = 200;

    public function index(Request $request, string $layer)
    {
        [$db, $table, $cols] = $this->open($request, $layer);

        $where = '';
        $bind = [];
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $where = ' WHERE ' . $this->searchExpr($request, $layer, $cols) . " LIKE ? ESCAPE '\\'";
            $bind[] = '%' . addcslashes($q, '%_\\') . '%';
        }

        $order = 'fid';
        $sort = (string) $request->query('sort', '');
        if (in_array($sort, $cols, true)) {
            $dir = $request->query('dir') === 'desc' ? 'DESC' : 'ASC';
            $col = '"' . $sort . '"';
            $numeric = $db->query("SELECT COUNT(*) FROM (SELECT $col v FROM \"$table\" WHERE $col IS NOT NULL LIMIT 200) WHERE v GLOB '*[^0-9.-]*'")->fetchColumn() == 0;
            $order = "($col IS NULL OR $col = ''), " . ($numeric ? "CAST($col AS REAL)" : "$col COLLATE NOCASE") . " $dir, fid";   // blanks last
        }

        $count = $db->prepare("SELECT COUNT(*) FROM \"$table\"$where");
        $count->execute($bind);
        $total = (int) $count->fetchColumn();

        $page = max(1, (int) $request->query('page', 1));
        $select = implode(', ', array_map(fn ($c) => '"' . $c . '"', $cols));
        $stmt = $db->prepare("SELECT fid, $select FROM \"$table\"$where ORDER BY $order LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $stmt->execute($bind);

        return response()->json([
            'total' => $total,
            'all' => $q === '' ? $total : (int) $db->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn(),
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'columns' => $cols,
            'rows' => $stmt->fetchAll(PDO::FETCH_NUM),
        ]);
    }

    /**
     * Table Options on the GIS tables (user, 2026-11-24: "they should also have those options"): the fids of every
     * record matching the table's filter, and, when a field is given, a test on it (Select By Attributes, Find).
     * No field = every record under the filter (Select All, Switch Selection).
     */
    public function select(Request $request, string $layer)
    {
        [$db, $table, $cols] = $this->open($request, $layer);
        $where = [];
        $bind = [];
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $where[] = $this->searchExpr($request, $layer, $cols) . " LIKE ? ESCAPE '\\'";
            $bind[] = '%' . addcslashes($q, '%_\\') . '%';
        }

        $field = (string) $request->query('field', '');
        $op = (string) $request->query('op', '=');
        $value = trim((string) $request->query('value', ''));
        if ($field === '*') {
            // Find in all fields: the same search text the filter uses.
            if ($value === '') {
                return response()->json(['fids' => []]);
            }
            $where[] = $this->searchExpr($request, $layer, $cols) . " LIKE ? ESCAPE '\\'";
            $bind[] = '%' . addcslashes(mb_strtolower($value), '%_\\') . '%';
        } elseif ($field !== '') {
            abort_unless(in_array($field, $cols, true), 422, 'Unknown field.');
            $col = '"' . $field . '"';
            $text = "lower(coalesce(CAST($col AS TEXT), ''))";
            $numeric = is_numeric($value);
            switch ($op) {
                case 'null': $where[] = "($col IS NULL OR $col = '')"; break;
                case 'notnull': $where[] = "($col IS NOT NULL AND $col <> '')"; break;
                case 'like': $where[] = "$text LIKE ? ESCAPE '\\'"; $bind[] = '%' . addcslashes(mb_strtolower($value), '%_\\') . '%'; break;
                case 'starts': $where[] = "$text LIKE ? ESCAPE '\\'"; $bind[] = addcslashes(mb_strtolower($value), '%_\\') . '%'; break;
                case '=': case '<>': case '>': case '>=': case '<': case '<=':
                    if ($numeric) {
                        $where[] = "($col IS NOT NULL AND $col <> '' AND CAST($col AS REAL) $op ?)";
                        $bind[] = (float) $value;
                    } else {
                        $where[] = "$text $op ?";
                        $bind[] = mb_strtolower($value);
                    }
                    break;
                default: abort(422, 'Unknown test.');
            }
        }

        $stmt = $db->prepare("SELECT fid FROM \"$table\"" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY fid');
        $stmt->execute($bind);

        return response()->json(['fids' => array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))]);
    }

    /**
     * Data Driven Pages (Kunle, 2026-11-25: "each of those plots forms a page"): every record of the index layer as a
     * page, in the Sort Field's order: [fid, name, page number, rotation, scale]. Only the fields asked for are read
     * (no shapes): the map fetches a page's shape and values when it goes to that page (rows?fids=).
     */
    public function pages(Request $request, string $layer)
    {
        [$db, $table, $cols] = $this->open($request, $layer);
        $field = function (string $key) use ($request, $cols) {
            $v = (string) $request->query($key, '');
            abort_unless($v === '' || in_array($v, $cols, true), 422, 'Unknown field: ' . $v);

            return $v;
        };
        $name = $field('name');
        $sort = $field('sort');
        $pageNo = $field('page');
        $rotation = $field('rotation');
        $scale = $field('scale');
        $q = fn ($c) => $c === '' ? 'NULL' : '"' . $c . '"';

        $order = 'fid';
        if ($sort !== '') {
            $dir = $request->query('dir') === 'desc' ? 'DESC' : 'ASC';
            $col = $q($sort);
            $numeric = $db->query("SELECT COUNT(*) FROM (SELECT $col v FROM \"$table\" WHERE $col IS NOT NULL AND $col <> '' LIMIT 500) WHERE v GLOB '*[^0-9.-]*'")->fetchColumn() == 0;
            $order = "($col IS NULL OR $col = ''), " . ($numeric ? "CAST($col AS REAL)" : "$col COLLATE NOCASE") . " $dir, fid";   // blanks last
        } elseif ($request->query('dir') === 'desc') {
            $order = 'fid DESC';
        }
        $rows = $db->query("SELECT fid, {$q($name)}, {$q($pageNo)}, {$q($rotation)}, {$q($scale)} FROM \"$table\" ORDER BY $order")->fetchAll(PDO::FETCH_NUM);

        return response()->json([
            'total' => count($rows),
            'rows' => array_map(fn ($r) => [(int) $r[0], $r[1], $r[2], $r[3], $r[4]], $rows),
        ]);
    }

    /**
     * Up to 300 records by fid, with their values (in the table's columns) and, unless geom=0, their shapes: what
     * the row menu and Table Options act on (Flash, Zoom To, Identify, Copy, Export / Print of a selection, and the
     * selection drawn on the map).
     */
    public function rows(Request $request, string $layer)
    {
        [$db, $table, $cols] = $this->open($request, $layer);
        $fids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $request->query('fids', '')))))), 0, 300);
        if (!$fids) {
            return response()->json(['columns' => $cols, 'rows' => []]);
        }
        $geom = $request->query('geom') !== '0';
        $select = implode(', ', array_map(fn ($c) => '"' . $c . '"', $cols));
        $stmt = $db->prepare("SELECT fid, $select" . ($geom ? ', geom' : '') . " FROM \"$table\" WHERE fid IN (" . implode(',', array_fill(0, count($fids), '?')) . ') ORDER BY fid');
        $stmt->execute($fids);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $r) {
            $row = ['fid' => (int) $r[0], 'values' => array_slice($r, 1, count($cols))];
            if ($geom) {
                $row['geometry'] = json_decode((string) $r[count($cols) + 1]);
            }
            $rows[] = $row;
        }

        return response()->json(['columns' => $cols, 'rows' => $rows]);
    }

    /** Export…: every record under the table's filter as CSV, streamed (all 41,180 parcels at most). */
    public function export(Request $request, string $layer)
    {
        [$db, $table, $cols] = $this->open($request, $layer);
        $where = '';
        $bind = [];
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $where = ' WHERE ' . $this->searchExpr($request, $layer, $cols) . " LIKE ? ESCAPE '\\'";
            $bind[] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $select = implode(', ', array_map(fn ($c) => '"' . $c . '"', $cols));
        $stmt = $db->prepare("SELECT $select FROM \"$table\"$where ORDER BY fid");
        $stmt->execute($bind);

        return response()->streamDownload(function () use ($stmt, $cols) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $cols);
            while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                fputcsv($out, $r);
            }
            fclose($out);
        }, $layer . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** One row's shape (GeoJSON, WGS 84), to go to it on the map. */
    public function feature(Request $request, string $layer, int $fid)
    {
        [$db, $table] = $this->open($request, $layer);
        $stmt = $db->prepare("SELECT geom FROM \"$table\" WHERE fid = ?");
        $stmt->execute([$fid]);
        $geom = $stmt->fetchColumn();
        abort_if($geom === false, 404);

        return response()->json(['geometry' => json_decode((string) $geom)]);
    }

    /**
     * Data Catalog › Preview › Geography (user, 2026-11-25: "I click on beacons, nothing is showing"): a whole layer's
     * shapes from the tables, not from the map tiles (those only hold what is on the screen). A big layer comes as an
     * even sample of at most `max` shapes (every n-th record), co-ordinates to 6 decimals (about 10 cm).
     */
    public function preview(Request $request, string $layer)
    {
        [$db, $table] = $this->open($request, $layer);
        $total = (int) $db->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn();
        $max = max(100, min(20000, (int) $request->query('max', 20000)));
        $step = max(1, (int) ceil($total / $max));
        $rows = $db->query("SELECT geom FROM \"$table\"" . ($step > 1 ? " WHERE fid % $step = 0" : '') . " ORDER BY fid LIMIT $max")->fetchAll(PDO::FETCH_COLUMN);
        $round = function ($c) use (&$round) {
            if (! is_array($c)) {
                return $c;
            }

            return isset($c[0]) && is_numeric($c[0]) ? array_map(fn ($v) => is_numeric($v) ? round((float) $v, 6) : $v, $c) : array_map($round, $c);
        };
        $features = [];
        foreach ($rows as $g) {
            $g = json_decode((string) $g, true);
            if (! is_array($g) || empty($g['type'])) {
                continue;
            }
            if (isset($g['coordinates'])) {
                $g['coordinates'] = $round($g['coordinates']);
            }
            $features[] = ['type' => 'Feature', 'properties' => new \stdClass(), 'geometry' => $g];
        }

        return response()->json(['type' => 'FeatureCollection', 'total' => $total, 'shown' => count($features), 'features' => $features]);
    }

    private function open(Request $request, string $layer): array
    {
        abort_unless(isset(self::TABLES[$layer]), 404);
        $path = storage_path('app/gis-tiles/kano_gis_tables.sqlite');
        abort_unless(is_file($path), 404, 'The GIS tables have not been built yet.');

        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $table = self::TABLES[$layer];
        $cols = $db->query("SELECT name FROM \"{$table}__cols\" ORDER BY pos")->fetchAll(PDO::FETCH_COLUMN);
        if ($layer === 'parcels' && $this->portal($request)) {
            $cols = array_values(array_intersect($cols, self::PUBLIC_PARCEL_FIELDS));
        }

        return [$db, $table, $cols];
    }

    private function searchExpr(Request $request, string $layer, array $cols): string
    {
        if ($layer === 'parcels' && $this->portal($request)) {
            return 'lower(' . implode(" || ' ' || ", array_map(fn ($c) => "coalesce(\"$c\", '')", $cols)) . ')';
        }

        return 'q';
    }

    private function portal(Request $request): bool
    {
        return $request->routeIs('surveyor-portal.*');
    }
}
