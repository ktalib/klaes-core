<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureDomain;
use Illuminate\Support\Facades\DB;

/**
 * Domains (drop-down lists) for feature layer fields on the survey maps.
 *
 * Two kinds (user, 2026-11-23):
 *  - the lookup lists KLAES already holds ("we already have LGAs, TP numbers, states, districts, street names, file
 *    number prefixes, titles ... bring all the lookup tables"): a field keeps a link to the table, not a copy, so a new
 *    street or TP number shows without editing the layer;
 *  - domains created or imported on the maps (SurveyFeatureDomain): shared, reusable on any layer.
 * TP numbers are one list, public and private together; only the Survey screens split them by type.
 */
class FeatureDomainSources
{
    /**
     * key => [label, group, table, column (or 'expr:' SQL), extra where, order by]. Read-only; the values are the
     * column's distinct non-blank entries. Order: the given column, else a natural sort of the values.
     */
    public const SOURCES = [
        // Places
        'state'             => ['States', 'Places', 'States', 'StateName', null, null],
        'lga'               => ['LGAs (Kano)', 'Places', 'lgas', 'name', 'is_active = 1', null],
        'lga_ng'            => ['LGAs (all Nigeria)', 'Places', 'StatLGAs', 'LGAName', null, null],
        'district'          => ['Districts', 'Places', 'districts', 'name', 'is_active = 1', null],
        'street'            => ['Street names', 'Places', 'street_names', 'name', null, null],
        // File numbers and registries
        'fileno_prefix'     => ['File number prefixes', 'File numbers', 'prefix', 'prefix', null, null],
        'kangis_prefix'     => ['KANGIS prefixes', 'File numbers', 'kangis_prefixes', 'prefix_code', 'status = 1', null],
        'sltr_subprefix'    => ['SLTR file no. sub-prefixes', 'File numbers', 'sltr_fileno_subprefix', 'sub_prefix', null, null],
        'file_type'         => ['File types', 'File numbers', 'file_type', 'file_type_name', null, 'file_type_id'],
        'edms_file_type'    => ['EDMS file types', 'File numbers', 'edms_file_types', 'label', 'is_active = 1', 'sort_order'],
        'registry'          => ['Registries', 'File numbers', 'registry_sources', 'name', 'is_active = 1', 'id'],
        'tp'                => ['TP numbers', 'File numbers', null, null, null, null],
        // Every indexed file's number (user, 2026-11-23): about 200,000, so it is searched on the server, never sent whole.
        'file_number'       => ['File numbers (indexed files)', 'File numbers', 'file_indexings', 'file_number', null, null],
        // The indexed files' own MLS / KANGIS / New KANGIS numbers (e-Charting plot form, user 2026-11-29).
        'mls_file_no'       => ['MLS file numbers (indexed files)', 'File numbers', 'file_indexings', 'mls_file_no', null, null],
        'kangis_file_no'    => ['KANGIS file numbers (indexed files)', 'File numbers', 'file_indexings', 'kangis_file_no', null, null],
        'new_kangis_file_no' => ['New KANGIS file numbers (indexed files)', 'File numbers', 'file_indexings', 'new_kangis_file_no', null, null],
        // Land use and purpose
        'land_use_type'     => ['Land use types', 'Land use', 'land_use_types', 'name', 'is_active = 1', 'id'],
        'land_use'          => ['Land uses', 'Land use', 'land_uses', 'landuse', null, null],
        'detailed_land_use' => ['Detailed land uses', 'Land use', 'detailed_land_use', 'name', 'is_active = 1', null],
        'purpose'           => ['Purposes', 'Land use', 'purposes', 'name', null, 'id'],
        'jsi_purpose'       => ['JSI purposes', 'Land use', 'jsi_lut_purposes', 'name', 'is_active = 1', 'id'],
        'road_category'     => ['Road categories', 'Land use', 'jsi_lut_road_categories', 'name', 'is_active = 1', 'id'],
        'building_type'     => ['Building types', 'Land use', 'building_types', 'name', 'is_active = 1', 'id'],
        'vfc_building_type' => ['Building types (valuation)', 'Land use', 'vfc_building_types', 'name', 'is_active = 1', 'id'],
        // Documents and instruments
        'instrument_type'   => ['Instrument types', 'Documents', 'InstrumentTypes', 'InstrumentName', 'IsActive = 1', null],
        'st_instrument_type' => ['ST instrument types', 'Documents', 'new_instrument_types', 'name', null, 'id'],
        'page_type'         => ['Page types', 'Documents', 'PageType', 'PageType', null, 'id'],
        'page_subtype'      => ['Page sub-types', 'Documents', 'PageSubType', 'PageSubType', null, null],
        // People and offices
        'title'             => ['Titles (Mr, Mrs ...)', 'People and offices', 'titles', 'display_name', 'is_active = 1', 'sort_order'],
        'customer_type'     => ['Customer types', 'People and offices', 'customer_type', 'customer_type_name', null, 'customer_type_id'],
        'department'        => ['Departments', 'People and offices', 'departments', 'name', 'is_active = 1', null],
        'fm_unit'           => ['Units (File Movement)', 'People and offices', 'file_movement_units', 'name', 'is_active = 1', null],
        'officer_rank'      => ['Officer ranks', 'People and offices', 'officer_ranks', 'name', 'is_active = 1', 'sort_order DESC'],
        'phs_job_title'     => ['Job titles', 'People and offices', 'phs_lookups', 'name', "is_active = 1 AND type = 'job_title'", null],
        'surveyor'          => ['Surveyors (staff)', 'People and offices', 'surveyors_list', "expr:LTRIM(RTRIM(ISNULL(first_name, '') + ' ' + ISNULL(surname, '') + ' ' + ISNULL(other_name, '')))", 'is_active = 1', null],
        'bank'              => ['Banks', 'People and offices', 'vfc_banks', 'name', null, null],
        // Requests and searches
        'request_purpose'   => ['File request purposes', 'Requests', 'request_purposes', 'name', 'is_active = 1', null],
        'ls_purpose'        => ['Legal search purposes', 'Requests', 'online_ls_search_purposes', 'name', 'is_active = 1', 'sort_order'],
        'alloc_institution' => ['Allocating institutions', 'Requests', 'allocation_source_lookups', 'name', "is_active = 1 AND type LIKE 'institution%'", 'sort_order'],
        'alloc_addressee'   => ['Allocation addressees', 'Requests', 'allocation_source_lookups', 'name', "is_active = 1 AND type LIKE 'addressed_to%'", 'sort_order'],
        // Survey and GIS
        'beacon_prefix'     => ['Beacon prefixes', 'Survey and GIS', 'survey_beacon_prefixes', 'prefix', 'is_active = 1', null],
        'metric_sheet'      => ['Metric sheets (UTM)', 'Survey and GIS', 'metric_sheets', 'label', 'is_active = 1', 'id'],   // e-Charting plot form (2026-11-29)
        'survey_company'    => ['Survey companies', 'Survey and GIS', 'survey_companies', 'name', "is_active = 1 AND name NOT LIKE 'Demo Survey Company%'", null],
        // Every beacon number (user, 2026-11-23: "that beacon number field is a domain on its own"): the numbers issued in
        // the Beacon Register and the extant beacons imported from the GIS, about 123,000, so searched like file numbers.
        'beacon_no'         => ['Beacon numbers', 'Survey and GIS', null, null, null, null],
        'survey_type'       => ['Survey types', 'Survey and GIS', 'survey_types', 'name', 'is_active = 1', 'id'],
        'tree_type'         => ['Trees and crops', 'Survey and GIS', 'survey_tree_types', 'name', 'deleted_at IS NULL', null],
        'sdi_category'      => ['SDI categories', 'Survey and GIS', 'sdi_categories', 'name', 'is_active = 1 AND deleted_at IS NULL', 'sort_order'],
        'sdi_map_type'      => ['Map types', 'Survey and GIS', 'sdi_map_types', 'name', 'is_active = 1 AND deleted_at IS NULL', 'sort_order'],
    ];

    /**
     * The lists a private surveyor on the KN-MLPP-SG portal may use (user, 2026-11-23: "own layers on their PC", domains
     * from the safe KLAES lists): places, layouts, land use, roads, buildings, beacons, survey types and trees. Not staff
     * names, offices, every indexed file number, internal file / registry / instrument lists, banks or request lists.
     */
    public const PORTAL = ['state', 'lga', 'lga_ng', 'district', 'street', 'fileno_prefix', 'kangis_prefix', 'sltr_subprefix', 'tp',
        'land_use_type', 'land_use', 'detailed_land_use', 'purpose', 'jsi_purpose', 'road_category', 'building_type', 'title',
        'beacon_prefix', 'beacon_no', 'survey_type', 'tree_type', 'sdi_category', 'sdi_map_type'];

    /** Lists too long to send whole: the drop-down searches them on the server (search(), match()). */
    public const LARGE = ['file_number', 'beacon_no', 'mls_file_no', 'kangis_file_no', 'new_kangis_file_no'];

    /**
     * A large list's values as a UNION; each {op} becomes the test on the value column ("LIKE ?", "= ?") and takes the
     * same binding. file_number: file_number, or temp_file_no for a (T) file indexed without one.
     */
    private const LARGE_SQL = [
        'file_number' => "SELECT LTRIM(RTRIM(file_number)) AS v FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND file_number {op}
            UNION SELECT LTRIM(RTRIM(temp_file_no)) FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND LTRIM(ISNULL(file_number, '')) = '' AND temp_file_no {op}",
        // Indexed files hold all three kinds in file_number (MLS RES-/CON-/COM-..., KANGIS KNML/MLKN/KNGP/MNKL, New KANGIS
        // KN...), plus the file's own mls_file_no / kangis_file_no / new_kangis_file_no.
        'mls_file_no' => "SELECT LTRIM(RTRIM(file_number)) AS v FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND file_number LIKE '%-%' AND file_number NOT LIKE 'KN%' AND file_number NOT LIKE 'MLKN%' AND file_number NOT LIKE 'MNKL%' AND file_number {op}
            UNION SELECT LTRIM(RTRIM(mls_file_no)) FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND mls_file_no {op}",
        'kangis_file_no' => "SELECT LTRIM(RTRIM(file_number)) AS v FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND (file_number LIKE 'KNML %' OR file_number LIKE 'MLKN %' OR file_number LIKE 'KNGP %' OR file_number LIKE 'MNKL %') AND file_number {op}
            UNION SELECT LTRIM(RTRIM(kangis_file_no)) FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND kangis_file_no {op}",
        'new_kangis_file_no' => "SELECT LTRIM(RTRIM(file_number)) AS v FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND (file_number LIKE 'KN [0-9]%' OR file_number LIKE 'KN[0-9]%') AND file_number {op}
            UNION SELECT LTRIM(RTRIM(new_kangis_file_no)) FROM file_indexings WITH (NOLOCK) WHERE ISNULL(is_deleted, 0) = 0 AND new_kangis_file_no {op}",
        'beacon_no' => "SELECT LTRIM(RTRIM(beacon_no)) AS v FROM survey_beacon_numbers WITH (NOLOCK) WHERE deleted_at IS NULL AND beacon_no {op}
            UNION SELECT LTRIM(RTRIM(beacon_name)) FROM survey_extant_beacons WITH (NOLOCK) WHERE beacon_name <> '<Null>' AND beacon_name {op}",
    ];

    /** A large list's UNION with {op} filled in, and its bindings. */
    private static function largeSql(string $key, string $op, ?string $binding): array
    {
        $sql = self::LARGE_SQL[$key];
        $n = substr_count($sql, '{op}');

        return [str_replace('{op}', $op, $sql), $binding === null ? [] : array_fill(0, $n, $binding)];
    }

    private static array $memo = [];

    public static function isLarge(?string $key): bool
    {
        return in_array($key, self::LARGE, true);
    }

    public static function exists(?string $key): bool
    {
        return $key !== null && isset(self::SOURCES[$key]);
    }

    public static function label(string $key): string
    {
        return self::SOURCES[$key][0] ?? $key;
    }

    /** The KLAES lists for the Domains dialogs, by group, with how many values each holds. */
    public static function catalog(?array $only = null): array
    {
        return collect($only === null ? self::SOURCES : array_intersect_key(self::SOURCES, array_flip($only)))->map(fn ($s, $key) => ['key' => $key, 'label' => $s[0], 'group' => $s[1], 'count' => self::count($key), 'remote' => self::isLarge($key)])
            ->filter(fn ($s) => $s['count'] > 0)->values()->all();
    }

    /** How many values a list holds. */
    public static function count(string $key): int
    {
        if (! self::isLarge($key)) return count(self::values($key));
        try {
            if (! isset(self::$memo["count:$key"])) {
                [$sql, $b] = self::largeSql($key, "<> ''", null);
                self::$memo["count:$key"] = (int) DB::connection('sqlsrv')->selectOne("SELECT COUNT(*) AS n FROM ($sql) x WHERE v <> ''", $b)->n;
            }

            return self::$memo["count:$key"];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Up to $limit values of a list matching $q (case ignored): those starting with it first, then those containing it.
     * A blank $q gives the first $limit values.
     */
    public static function search(string $key, string $q, int $limit = 200): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $q));
        if (! self::isLarge($key)) {
            $vals = self::values($key);
            if ($q === '') return array_slice($vals, 0, $limit);
            $t = mb_strtolower($q);
            $starts = array_filter($vals, fn ($v) => str_starts_with(mb_strtolower($v), $t));
            $has = array_filter($vals, fn ($v) => ! str_starts_with(mb_strtolower($v), $t) && str_contains(mb_strtolower($v), $t));

            return array_slice(array_values(array_merge($starts, $has)), 0, $limit);
        }
        $like = str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q);
        $db = DB::connection('sqlsrv');
        $out = [];
        $take = function (string $pattern) use ($db, &$out, $limit, $key) {
            if (count($out) >= $limit) return;
            [$sql, $b] = self::largeSql($key, 'LIKE ?', $pattern);
            $rows = $db->select("SELECT TOP " . (int) $limit . " v FROM ($sql) x WHERE v <> '' ORDER BY v", $b);
            foreach ($rows as $r) {
                $k = mb_strtoupper($r->v);
                if (! isset($out[$k]) && count($out) < $limit) $out[$k] = $r->v;
            }
        };
        try {
            if ($q === '' && $key === 'file_number') {
                // Nothing typed yet: the first numbers, straight from the file_number index.
                return $db->table('file_indexings')->lock('WITH (NOLOCK)')->whereRaw('ISNULL(is_deleted, 0) = 0')->where('file_number', '<>', '')
                    ->orderBy('file_number')->limit($limit)->pluck('file_number')->map(fn ($v) => trim((string) $v))->all();
            }
            if ($q === '') {
                $take('%');

                return array_values($out);
            }
            $take($like . '%');
            $take('%' . $like . '%');
        } catch (\Throwable $e) {
            report($e);
        }

        return array_values($out);
    }

    /**
     * A value checked against a field's domain: the value as the list spells it, null when it is not in the list,
     * or false when the domain has no values (nothing to check).
     */
    public static function match(?array $domain, $v)
    {
        $t = trim(preg_replace('/\s+/u', ' ', (string) $v));
        if (($domain['kind'] ?? null) === 'table' && self::isLarge($domain['source'] ?? null)) {
            try {
                [$sql, $b] = self::largeSql($domain['source'], '= ?', $t);
                $hit = DB::connection('sqlsrv')->selectOne("SELECT TOP 1 v FROM ($sql) x", $b);
            } catch (\Throwable $e) {
                report($e);

                return false;   // the list cannot be read: do not block the save
            }

            return $hit ? $hit->v : null;
        }
        $list = self::valuesFor($domain);
        if (! $list) return false;
        foreach ($list as $x) {
            if (mb_strtolower(trim((string) $x)) === mb_strtolower($t)) return $x;
        }

        return null;
    }

    /** A KLAES list's values, each once (case and spaces ignored). Empty when the table cannot be read. */
    public static function values(string $key): array
    {
        if (! self::exists($key) || self::isLarge($key)) return [];   // a large list is searched, never read whole
        if (isset(self::$memo[$key])) return self::$memo[$key];
        [, , $table, $col, $where, $order] = self::SOURCES[$key];
        try {
            if ($key === 'tp') {
                // Every TP number KLAES holds, each number once (user, 2026-11-23: "about 3k"): the Public Layout Plans
                // register, the private layouts (LayoutPlanNumbers), the older register rows (hidden from the register
                // screens since 2026-11-05, still TP numbers), and the TP No. list the OP / Land forms use (tp_lookups).
                $db = DB::connection('sqlsrv');
                $older = $db->table('survey_tp_numbers')->whereNull('deleted_at')->whereNotNull('tp_no')->orderBy('tp_no')->pluck('tp_no');
                $seen = [];
                foreach (LayoutPlanNumbers::both()->pluck('no')->concat($older)->concat($db->table('tp_lookups')->orderBy('tp_no')->pluck('tp_no')) as $no) {
                    $no = trim((string) $no);
                    $k = mb_strtoupper(str_replace(' ', '', $no));
                    if ($no !== '' && ! isset($seen[$k])) $seen[$k] = $no;
                }

                return self::$memo[$key] = array_values($seen);
            }
            $expr = str_starts_with($col, 'expr:') ? substr($col, 5) : "[$col]";
            $q = DB::connection('sqlsrv')->table($table)->selectRaw("$expr AS v")->whereRaw("LTRIM(RTRIM(ISNULL(CAST($expr AS NVARCHAR(400)), ''))) <> ''");
            if ($where) $q->whereRaw($where);
            $order ? $q->orderByRaw($order) : $q->orderByRaw($expr);
            $raw = $q->limit(20000)->pluck('v');
        } catch (\Throwable $e) {
            report($e);

            return self::$memo[$key] = [];
        }
        $out = [];
        foreach ($raw as $v) {
            $t = trim(preg_replace('/\s+/u', ' ', (string) $v));
            $k = mb_strtolower($t);
            if ($t !== '' && $k !== 'other' && $k !== 'all' && ! isset($out[$k])) $out[$k] = $t;   // 'Other' and 'ALL' are not values
        }
        if (! $order) natcasesort($out);

        return self::$memo[$key] = array_values($out);
    }

    /**
     * The JSI purposes of one detailed land use (by its name, case ignored), as Physical Planning's JSI form lists them:
     * Land Use brings the Purpose (Kunle, 2026-12-05, Site Plan_Sketch). Its OTHERS row is left out: the drop-down has
     * its own Other (specify).
     */
    public static function purposesOfUse(string $use): array
    {
        $use = trim($use);
        if ($use === '') return self::values('jsi_purpose');
        try {
            $db = DB::connection('sqlsrv');
            $id = $db->table('detailed_land_use')->where('is_active', 1)->whereRaw('LOWER(LTRIM(RTRIM(name))) = ?', [mb_strtolower($use)])->value('id');
            if (! $id) return [];
            $raw = $db->table('jsi_lut_purposes')->where('is_active', 1)->where('land_use_id', $id)->orderBy('name')->pluck('name');
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $t = trim(preg_replace('/\s+/u', ' ', (string) $v));
            $k = mb_strtolower($t);
            if ($t !== '' && ! in_array($k, ['other', 'others', 'all'], true) && ! isset($out[$k])) $out[$k] = $t;
        }

        return array_values($out);
    }

    /** A field's drop-down values: a KLAES list, a saved domain, or (older fields) the values typed for it. */
    public static function valuesFor(?array $domain): array
    {
        if (! $domain) return [];
        $kind = $domain['kind'] ?? null;
        if ($kind === 'table') return self::values((string) ($domain['source'] ?? ''));
        if ($kind === 'saved') {
            $id = (int) ($domain['id'] ?? 0);
            if (! array_key_exists("saved:$id", self::$memo)) {
                $d = $id > 0 && SurveyFeatureDomain::installed() ? SurveyFeatureDomain::find($id) : null;
                self::$memo["saved:$id"] = $d ? $d->codes() : [];
                self::$memo["saved-desc:$id"] = $d ? array_column($d->items(), 'description') : [];
            }

            return self::$memo["saved:$id"];
        }

        return array_values((array) ($domain['values'] ?? []));
    }

    /** A saved domain's descriptions, in the same order as valuesFor() (a blank one shows the code). */
    public static function descriptionsFor(?array $domain): array
    {
        if (($domain['kind'] ?? null) !== 'saved') return [];
        self::valuesFor($domain);

        return self::$memo['saved-desc:' . (int) ($domain['id'] ?? 0)] ?? [];
    }

    /** Forget what was read in this request (after a saved domain changes). */
    public static function forget(): void
    {
        self::$memo = [];
    }
}
