<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Examination/Verification > Coordinate Register (docs/KLAES-CORE Survey Module.md
 * 5.6, transcript: "the register of all these coordinates"): every coordinate the
 * module holds, in one read-only list.
 *
 *   I to S       survey_its_coordinates (List of Coordinates)
 *   Private      survey_its_coordinates on a Surveyor's Report (Private)
 *   Beacon       every issued beacon number (survey_beacon_numbers), Pending until it is used; its X / Y come
 *                from the number (set when a surveyor enters it on a Surveyor's Report) or, for a one-beacon
 *                line keyed in KLAES, from the line (user, 2026-11-20)
 *   Control pt   survey_control_point_register lines with X / Y
 *   LPKN layout  survey_lpkn_coordinates (the older layout screens)
 *
 * Reads only. Northing is Y, Easting is X throughout.
 */
class CoordinateRegisterController extends Controller
{
    use \App\Http\Controllers\Survey\Concerns\ExportsRecords;

    public const SOURCES = [
        'its'     => 'I to S list',
        'private' => "Surveyor's Report (Private)",
        'beacon'  => 'Beacon Register',
        'control' => 'Control Points',
        'lpkn'    => 'LPKN layout',
    ];

    /** Beacons only: Issued (Pending, no coordinates yet) or Used (user, 2026-11-20). */
    public const STATES = ['issued' => 'Issued (Pending)', 'used' => 'Used'];

    /** Public or Private beacons, as in the Beacon Register. */
    public const LAYOUTS = ['Government' => 'Public', 'Private' => 'Private'];

    public function index(Request $r)
    {
        $q = $this->filtered($r);

        $counts = DB::connection('sqlsrv')->query()->fromSub($this->union(), 'c')
            ->selectRaw('source, COUNT(*) n')->groupBy('source')->pluck('n', 'source');

        // One summary row per letter group, as the Beacon Register lists its groups (user, 2026-11-20).
        // The points themselves load when a group is opened (groupRows), 50 at a time: every point
        // on the page at once was 2,974 rows rendered and hidden.
        $groups = (clone $q)->selectRaw('group_letter, COUNT(*) AS points, MIN(point_id) AS lowest, MAX(point_id) AS highest')
            ->groupBy('group_letter')->orderBy('group_letter')->get();

        return view('survey_module.workflow.coordinate_register', [
            'groups' => $groups,
            'counts' => $counts,
        ]);
    }

    /** One letter group's points, 50 at a time, for the group row opened on the page. */
    public function groupRows(Request $r)
    {
        $per = 50;
        $page = max(1, (int) $r->query('page', 1));
        $query = $this->filtered($r)->where('group_letter', (string) $r->query('group'));
        $total = (clone $query)->count();
        $points = $query->orderBy('point_id')->orderBy('source')->orderByDesc('recorded_at')->orderBy('link')
            ->offset(($page - 1) * $per)->limit($per)->get();
        $shown = min($total, ($page - 1) * $per + $points->count());

        return response()->json([
            'html' => view('survey_module.partials.sections._coordinate_register_rows', [
                'points' => $points,
                'groupNo' => (int) $r->query('sn'),
                'rowStart' => ($page - 1) * $per + 1,
            ])->render(),
            'next' => $shown < $total ? $r->fullUrlWithQuery(['page' => $page + 1]) : null,
            'shown' => $shown,
            'total' => $total,
        ]);
    }

    /**
     * Export Records: the current selection, for GIS. Fetched whole rather than in pages:
     * source + point is not unique, so paging over it could skip or repeat a point.
     */
    public function export(Request $r)
    {
        return $this->exportRecords($r, fn () => $this->filtered($r)->orderBy('source')->orderBy('point_id')->get(), [
            'source' => 'Source', 'point' => 'Point', 'easting' => 'Easting (X)', 'northing' => 'Northing (Y)', 'elevation' => 'Z (Height)',
            'file_number' => 'File No.', 'reference' => 'Reference', 'recorded' => 'Recorded',
        ], fn ($p) => [
            'source' => self::SOURCES[$p->source] ?? $p->source, 'point' => $p->point_id, 'easting' => $p->easting, 'northing' => $p->northing, 'elevation' => $p->elevation,
            'file_number' => $p->file_number, 'reference' => $p->reference, 'recorded' => $p->recorded_at,
        ], 'recorded_at');
    }

    private function filtered(Request $r)
    {
        $q = DB::connection('sqlsrv')->query()->fromSub($this->union(), 'c');

        if (array_key_exists($s = $r->query('source'), self::SOURCES)) $q->where('source', $s);
        // Public / Private and Issued / Used (the sidebar card, user 2026-11-20) are beacon filters.
        if (array_key_exists($l = (string) $r->query('layout'), self::LAYOUTS)) $q->where('source', 'beacon')->where('layout_type', $l);
        if (array_key_exists($st = (string) $r->query('state'), self::STATES)) $q->where('source', 'beacon')->where('beacon_state', $st);
        if ($term = trim((string) $r->query('q', ''))) {
            $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $term) . '%';
            $q->where(fn ($w) => $w->where('point_id', 'like', $like)->orWhere('file_number', 'like', $like)->orWhere('reference', 'like', $like));
        }

        return $q;
    }

    /** One row per point, with a shared first-letter group key for every coordinate source. */
    private function union()
    {
        $db = DB::connection('sqlsrv');

        $its = $db->table('survey_its_coordinates')->whereNull('deleted_at')
            ->whereNotExists(fn ($n) => $n->from('survey_beacon_numbers as bn')->whereColumn('bn.beacon_no', 'survey_its_coordinates.beacon_id')->whereNull('bn.deleted_at'))
            ->selectRaw(
            "CASE WHEN survey_change_report_id IS NOT NULL THEN 'private' ELSE 'its' END AS source, beacon_id AS point_id, CASE WHEN LEFT(LTRIM(beacon_id), 1) LIKE '[A-Za-z]' THEN UPPER(LEFT(LTRIM(beacon_id), 1)) ELSE '#' END AS group_letter, CAST(northing AS decimal(18,4)) AS northing, CAST(easting AS decimal(18,4)) AS easting,
             CAST(elevation AS decimal(18,4)) AS elevation, file_number, its_number AS reference, created_at AS recorded_at,
             CASE WHEN survey_change_report_id IS NOT NULL THEN CONCAT('private-', survey_change_report_id) WHEN survey_its_id IS NOT NULL THEN CONCAT('survey-', survey_its_id) ELSE CONCAT('cadastral-', cadastral_survey_job_id) END AS link, CAST(NULL AS nvarchar(20)) AS layout_type, CAST(NULL AS nvarchar(10)) AS beacon_state");

        $beacon = $db->table('survey_beacon_numbers as n')->join('survey_beacon_register as r', 'r.id', '=', 'n.survey_beacon_register_id')
            ->whereNull('n.deleted_at')->whereNull('r.deleted_at')->selectRaw(
            "'beacon' AS source, n.beacon_no AS point_id, CASE WHEN LEFT(LTRIM(n.beacon_no), 1) LIKE '[A-Za-z]' THEN UPPER(LEFT(LTRIM(n.beacon_no), 1)) ELSE '#' END AS group_letter,
             CAST(COALESCE(n.coord_y, CASE WHEN r.total_issued = 1 THEN r.coord_y END) AS decimal(18,4)) AS northing,
             CAST(COALESCE(n.coord_x, CASE WHEN r.total_issued = 1 THEN r.coord_x END) AS decimal(18,4)) AS easting,
             CAST(COALESCE(n.coord_z, CASE WHEN r.total_issued = 1 THEN r.coord_z END) AS decimal(18,4)) AS elevation, r.file_number, CONCAT('Line ', r.id, CASE WHEN r.beacon_to IS NOT NULL AND r.beacon_to <> r.beacon_from THEN CONCAT(' (', r.beacon_from, ' to ', r.beacon_to, ')') ELSE '' END) AS reference,
             CAST(r.issue_date AS datetime) AS recorded_at, CAST(r.id AS nvarchar(40)) AS link, CAST(r.layout_type AS nvarchar(20)) AS layout_type,
             CASE WHEN n.used = 1 OR (n.coord_x IS NOT NULL AND n.coord_y IS NOT NULL) OR (r.total_issued = 1 AND r.coord_x IS NOT NULL AND r.coord_y IS NOT NULL) THEN 'used' ELSE 'issued' END AS beacon_state");

        $control = $db->table('survey_control_point_register')->whereNull('deleted_at')->whereNotNull('coord_x')->whereNotNull('coord_y')->selectRaw(
            "'control' AS source, beacon_from AS point_id, CASE WHEN LEFT(LTRIM(beacon_from), 1) LIKE '[A-Za-z]' THEN UPPER(LEFT(LTRIM(beacon_from), 1)) ELSE '#' END AS group_letter, CAST(coord_y AS decimal(18,4)) AS northing, CAST(coord_x AS decimal(18,4)) AS easting,
             CAST(coord_z AS decimal(18,4)) AS elevation, file_number, CONCAT('Line ', id, CASE WHEN beacon_to IS NOT NULL THEN CONCAT(' (', beacon_from, ' to ', beacon_to, ')') ELSE '' END) AS reference,
             CAST(issue_date AS datetime) AS recorded_at, CAST(id AS nvarchar(40)) AS link, CAST(NULL AS nvarchar(20)) AS layout_type, CAST(NULL AS nvarchar(10)) AS beacon_state");

        $lpkn = $db->table('survey_lpkn_coordinates as c')->join('survey_lpkn as l', 'l.id', '=', 'c.survey_lpkn_id')
            ->whereNull('c.deleted_at')->whereNull('l.deleted_at')->whereNotNull('c.northing')->whereNotNull('c.easting')->selectRaw(
            "'lpkn' AS source, c.beacon_id AS point_id, CASE WHEN LEFT(LTRIM(c.beacon_id), 1) LIKE '[A-Za-z]' THEN UPPER(LEFT(LTRIM(c.beacon_id), 1)) ELSE '#' END AS group_letter, CAST(c.northing AS decimal(18,4)) AS northing, CAST(c.easting AS decimal(18,4)) AS easting,
             CAST(c.elevation AS decimal(18,4)) AS elevation, l.lpkn_number AS file_number, l.layout_name AS reference, c.created_at AS recorded_at,
             CAST(l.id AS nvarchar(40)) AS link, CAST(NULL AS nvarchar(20)) AS layout_type, CAST(NULL AS nvarchar(10)) AS beacon_state");

        return $its->unionAll($beacon)->unionAll($control)->unionAll($lpkn);
    }
}
