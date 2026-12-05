<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Services\Survey\FeatureDomainSources;
use App\Services\Survey\PlottingLayers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Feature layers on the survey maps (Kunle via the user, 2026-11-22). Create Feature defines a layer: its geometry
 * type (point, line, polygon) and its attribute table (field name, alias, type, length). Layers are shared by everyone
 * who uses the maps; anyone can make one, only its creator or a Super Admin changes or deletes it. Shapes digitised
 * into a layer are saved with their attribute values. JSON only; used by public/js/survey-plan-check.js.
 * A plotting layer (Daniel via the user, 2026-11-22) is one named layer of three: Points, Lines and Polygon
 * (PlottingLayers); the plotting is saved into all three at once (plot()).
 */
class FeatureLayerController extends Controller
{
    private const MAX_FEATURES = 5000;

    /**
     * A layer with more shapes than this is read by area (2026-11-29: the general e-Charting layer starts with the 41,180
     * Kano GIS parcels): the layer list sends it without shapes (by_area, feature_count) and the maps ask for the shapes in
     * their view (area()). Its responses never carry every shape.
     */
    public const AREA_MIN = 3000;
    public const AREA_MAX = 4000;   // shapes sent for one view at most
    protected array $countMemo = [];

    protected function featureCount(Layer $l): int
    {
        return $this->countMemo[$l->id] ??= Feature::where('survey_feature_layer_id', $l->id)->count();
    }

    protected function isByArea(Layer $l): bool
    {
        return ! $l->isTable() && ! $l->isPlotting() && Feature::bboxInstalled() && $this->featureCount($l) > self::AREA_MIN;
    }

    /**
     * OBJECTIDs within the layer (2026-11-30, survey_layer_features.oid): the row id stays the internal key, the maps show
     * oid. PlotID / FromPointID / ToPointID hold row ids; _ko gives the OBJECTIDs they name, for showing.
     */
    protected array $oidMemo = [];
    protected array $partMemo = [];
    protected array $ownIdMemo = [];

    protected function oidsOf(?Layer $l): array
    {
        if (! $l) return [];

        return $this->oidMemo[$l->id] ??= Feature::withTrashed()->where('survey_feature_layer_id', $l->id)->whereNotNull('oid')->pluck('oid', 'id')->map(fn ($x) => (int) $x)->all();
    }

    protected function keyOids(Layer $l, array $vals): array
    {
        if (! Feature::oidInstalled() || ! in_array($l->plotting_role, ['points', 'lines'], true)) return [];
        $out = [];
        foreach (['PlotID' => 'polygon', 'FromPointID' => 'points', 'ToPointID' => 'points'] as $k => $role) {
            $v = $vals[$k] ?? null;
            if (! is_numeric($v) || (int) $v <= 0) continue;
            $ref = $this->partMemo[$l->parent_id . ':' . $role] ??= Layer::query()->where('parent_id', $l->parent_id)->where('plotting_role', $role)->first();
            // A plot layer with its own numbered PlotID (SLTR_Geometry, 2026-12-04): its corners and sides show that number.
            if ($k === 'PlotID' && $ref && ($pf = \App\Services\Survey\SltrPlotIds::fieldOf((int) $ref->id))) {
                $own = $this->ownIdMemo[$ref->id] ??= Feature::withTrashed()->where('survey_feature_layer_id', $ref->id)->get(['id', 'attribute_values'])
                    ->mapWithKeys(fn ($x) => [(int) $x->id => ((array) $x->attribute_values)[$pf] ?? null])->all();
                if (($o = $own[(int) $v] ?? null) !== null) { $out[$k] = (int) $o; continue; }
            }
            if (($o = $this->oidsOf($ref)[(int) $v] ?? null) !== null) $out[$k] = $o;
        }

        return $out;
    }

    /** The layer's shapes for a response: all of them, or none for a layer read by area. */
    protected function featuresFor(Layer $l)
    {
        if ($this->isByArea($l)) return collect();
        $q = $l->features()->orderBy('id');
        if (($ag = $this->agencyHere()) && self::hasAgency($l)) $q->whereRaw("JSON_VALUE(attribute_values, '$.Agency') = ?", [$ag]);

        return $q->get();
    }

    /*
     | Site Plan_Sketch is one layer for Physical Planning and KAMMA, each seeing only its own (user, 2026-12-04: "KAMMA
     | will not see Physical Planning, Physical Planning will not see KAMMA"; KAMMA's are inside the buffer, PP's
     | outside). A layer with an Agency field is split so: each shape is stamped with the agency whose map drew it, and
     | that map lists, changes and deletes only its agency's. Other maps (Cadastral views it) see both.
     */
    private const AGENCY_OF_AREA = ['pp' => 'PP', 'kamma' => 'KAMMA'];

    /** PP or KAMMA when the request comes from that agency's map (or the KAMMA app's bridge), else null. */
    protected function agencyHere(): ?string
    {
        if ($this->portal()) return null;
        if (request()->attributes->get('gis_bridge') === 'kamma') return 'KAMMA';

        return self::AGENCY_OF_AREA[\App\Services\Survey\GisAreas::fromRequest(request())] ?? null;
    }

    protected static function hasAgency(Layer $l): bool
    {
        return collect((array) $l->fields)->contains(fn ($f) => ($f['name'] ?? null) === 'Agency');
    }

    /** Refused when the shape belongs to the other agency. */
    protected function abortUnlessAgency(Feature $f, Layer $l): void
    {
        if (! self::hasAgency($l) || ! ($ag = $this->agencyHere())) return;
        $own = ((array) $f->attribute_values)['Agency'] ?? null;
        abort_if($own && $own !== $ag, 403, 'This sketch is ' . ($own === 'PP' ? 'Physical Planning' : $own) . "'s: it is not on your map.");
    }

    /**
     * The shapes of a layer read by area in a box (bbox = west,south,east,north): those whose box meets it, at most
     * AREA_MAX (truncated says so), plus any shape saved in bulk without a box yet.
     */
    /**
     * Layer Properties > Symbology > Categories > Add All Values (Kunle, 2026-11-30, as ArcMap's Unique values): every
     * value of one field and how many shapes have it, over the whole layer (not only the shapes in view), top 200.
     */
    public function fieldValues(Request $r, Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_unless($this->privilegeAllows($layer, 'select'), 403);
        $field = (string) $r->query('field', '');
        $known = collect($layer->fields ?? [])->pluck('name')->map(fn ($n) => (string) $n)->all();
        abort_unless(preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $field) && in_array($field, $known, true), 422, 'Choose a field of this layer.');
        $rows = DB::connection('sqlsrv')->select("SET LOCK_TIMEOUT 20000; SELECT TOP 200 ISNULL(JSON_VALUE(attribute_values, '$.\"{$field}\"'), '') AS v, COUNT(*) AS n
            FROM survey_layer_features WITH (NOLOCK) WHERE survey_feature_layer_id = ? AND deleted_at IS NULL
            GROUP BY ISNULL(JSON_VALUE(attribute_values, '$.\"{$field}\"'), '') ORDER BY COUNT(*) DESC", [$layer->id]);

        return response()->json(['field' => $field, 'values' => collect($rows)->map(fn ($x) => ['value' => (string) $x->v, 'count' => (int) $x->n])->values(),
            'total' => $this->featureCount($layer)]);
    }

    public function area(Request $r, Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_unless($this->privilegeAllows($layer, 'select'), 403);
        $b = array_map('floatval', explode(',', (string) $r->query('bbox', '')));
        abort_unless(count($b) === 4 && $b[0] <= $b[2] && $b[1] <= $b[3] && abs($b[0]) <= 180 && abs($b[2]) <= 180 && abs($b[1]) <= 90 && abs($b[3]) <= 90, 422, 'bbox is west,south,east,north.');
        $q = Feature::where('survey_feature_layer_id', $layer->id)
            ->when(($ag = $this->agencyHere()) && self::hasAgency($layer), fn ($w) => $w->whereRaw("JSON_VALUE(attribute_values, '$.Agency') = ?", [$ag]))
            ->where(fn ($w) => $w->whereNull('bbox_w')->orWhere(fn ($x) => $x->where('bbox_e', '>=', $b[0])->where('bbox_w', '<=', $b[2])->where('bbox_n', '>=', $b[1])->where('bbox_s', '<=', $b[3])));
        $rows = $q->orderBy('id')->limit(self::AREA_MAX + 1)->get();

        return response()->json(['features' => ['type' => 'FeatureCollection', 'features' => $rows->take(self::AREA_MAX)->map(fn ($f) => $this->featureJson($f, $layer))->values()],
            'truncated' => $rows->count() > self::AREA_MAX, 'feature_count' => $this->featureCount($layer)]);
    }

    /** The plots on one UTM sheet of an e-Charting layer (SheetID, indexed as rel_sheet_id), for Sheet Directory › Select its plots. */
    public function sheetPlots(Request $r, Layer $layer)
    {
        abort_unless($layer->isCharting() && ($poly = $layer->part('polygon')), 404);
        $this->abortUnlessVisible($poly);
        abort_unless($this->privilegeAllows($poly, 'select'), 403);
        $sheet = (int) $r->query('sheet');
        abort_unless($sheet > 0 && DB::connection('sqlsrv')->table('metric_sheets')->where('id', $sheet)->exists(), 404, 'No such sheet.');
        $rows = Feature::where('survey_feature_layer_id', $poly->id)->where('rel_sheet_id', $sheet)->orderBy('id')->limit(self::AREA_MAX + 1)->get();

        return response()->json(['layer' => $poly->id, 'features' => ['type' => 'FeatureCollection', 'features' => $rows->take(self::AREA_MAX)->map(fn ($f) => $this->featureJson($f, $poly))->values()],
            'truncated' => $rows->count() > self::AREA_MAX]);
    }

    /**
     * Control beacons with their coordinates (e-Charting plot form, user 2026-11-29: Beacon Control Name from its lookup,
     * X / Y backfilled): single beacons of the Beacon Register and the Control Point Register with a valid X (six-digit
     * Easting) and Y (seven-digit Northing). ?q= any part of the name; at most 50.
     */
    public function controlBeacons(Request $r)
    {
        abort_if($this->portal(), 404);
        $q = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $r->query('q', ''))), 0, 40);
        $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q) . '%';
        $db = DB::connection('sqlsrv');
        $part = fn (string $table, string $kind) => $db->table($table)->whereNull('deleted_at')
            ->whereBetween('coord_x', [100000, 999999.9999])->whereBetween('coord_y', [1000000, 1999999.9999])
            ->where(fn ($w) => $w->whereNull('beacon_to')->orWhereColumn('beacon_to', 'beacon_from'))
            ->when($q !== '', fn ($w) => $w->where('beacon_from', 'like', $like))
            ->selectRaw("LTRIM(RTRIM(beacon_from)) AS name, coord_x AS x, coord_y AS y, coord_z AS z, ? AS kind, id", [$kind]);
        $rows = $db->query()->fromSub($part('survey_control_point_register', 'Control Point Register')->unionAll($part('survey_beacon_register', 'Beacon Register')), 'b')
            ->orderByRaw('CASE WHEN name = ? THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END', [$q, str_replace('%', '', $like) . '%'])->orderBy('name')->limit(50)->get();
        $seen = [];

        return response()->json(['results' => $rows->filter(function ($b) use (&$seen) {
            $k = mb_strtolower($b->name);
            if ($b->name === '' || isset($seen[$k])) return false;   // a beacon in both registers: the Control Point Register's

            return $seen[$k] = true;
        })->map(fn ($b) => ['name' => $b->name, 'x' => round((float) $b->x, 3), 'y' => round((float) $b->y, 3), 'z' => is_numeric($b->z) ? round((float) $b->z, 3) : null, 'kind' => $b->kind])->values()]);
    }

    /**
     * e-Charting plot card (user, 2026-11-29): a land (MLS) file chosen fills in its KANGIS and New KANGIS file numbers.
     * KANGIS: the KANGIS Registry records holding the land file as their Related File No. (KangisBlockIndexing), then the
     * land file's own index (kangis_file_no, KANGIS numbers in its related_fileno). New KANGIS: the land file's own
     * new_kangis_file_no or a KN number in its related_fileno, then its KANGIS records'. A block land file can list several.
     * READ ONLY.
     */
    public function fileLinks(Request $r)
    {
        abort_if($this->portal(), 404);
        $mls = mb_substr(trim((string) $r->query('file', '')), 0, 100);
        $kangis = $new = [];
        if ($mls === '') return response()->json(['file' => '', 'kangis' => [], 'new_kangis' => [], 'plot_no' => null, 'district' => null, 'lga' => null]);
        $add = function (array &$list, $v) { $v = trim((string) $v); if ($v !== '' && ! in_array(mb_strtoupper($v), array_map('mb_strtoupper', $list), true)) $list[] = $v; };
        $isK = fn ($v) => (bool) preg_match('/^(KNML|MLKN|KNGP|MNKL)\s*\d/i', trim((string) $v));
        $isNk = fn ($v) => (bool) preg_match('/^KN\s?\d/i', trim((string) $v));
        $kb = app(\App\Services\FileIndexing\KangisBlockIndexing::class);
        $db = DB::connection('sqlsrv');

        foreach ($kb->kangisFilesFor($mls) as $k) if ($isK($k)) $add($kangis, $k);
        $land = $db->select("SELECT kangis_file_no, new_kangis_file_no, related_fileno, plot_number, district, lga FROM file_indexings WITH (NOLOCK)
            WHERE file_number = ? AND ISNULL(is_deleted, 0) = 0 AND ISNULL(general_registry, '') <> ?", [$mls, $kb::REGISTRY]);
        // The plot's own details from the file's indexing (2026-11-30): Plot No., district and LGA (the first one given).
        $first = fn ($col) => collect($land)->map(fn ($row) => trim((string) ($row->{$col} ?? '')))->first(fn ($v) => $v !== '');
        foreach ($land as $row) {
            if ($isK($row->kangis_file_no)) $add($kangis, $row->kangis_file_no);
            if ($isNk($row->new_kangis_file_no)) $add($new, $row->new_kangis_file_no);
            foreach ($kb::landFilesFrom($row->related_fileno) as $v) { if ($isK($v)) $add($kangis, $v); elseif ($isNk($v)) $add($new, $v); }
        }
        if ($kangis) {
            $marks = implode(',', array_fill(0, count($kangis), '?'));
            foreach ($db->select("SELECT new_kangis_file_no FROM file_indexings WITH (NOLOCK) WHERE file_number IN ($marks) AND ISNULL(is_deleted, 0) = 0", $kangis) as $row)
                if ($isNk($row->new_kangis_file_no)) $add($new, $row->new_kangis_file_no);
        }

        // Original / Current Allottee (Change Request 02122026 item 3).
        $al = app(\App\Services\Survey\PlotAllottees::class)->forFile($mls);

        return response()->json(['file' => $mls, 'kangis' => $kangis, 'new_kangis' => $new,
            'plot_no' => $first('plot_number'), 'district' => $first('district'), 'lga' => $first('lga'),
            'original_allottee' => $al['original'], 'current_allottee' => $al['current']]);
    }

    public function __construct(protected PlottingLayers $plotting)
    {
    }

    /* ------------------------------------------------- who is working (the portal controller overrides these) */
    // KLAES staff here; on the KN-MLPP-SG portal a surveyor (SurveyorPortal\PortalFeatureLayerController, 2026-11-23):
    // their company's layers only, seen by KLAES staff too.

    /** The portal account at work, or null for KLAES staff. */
    protected function portal(): ?\App\Models\Survey\SurveyorPortalAccount
    {
        return null;
    }

    /** The layers this person sees: staff see every layer, a portal layer included. */
    protected function visible($q)
    {
        return $q;
    }

    /** The layers a new name must differ from: staff layers among themselves; a portal company's among its own. */
    protected function sameOwner($q)
    {
        return Layer::portalInstalled() ? $q->whereNull('portal_account_id') : $q;
    }

    protected function canManageLayer(Layer $l): bool
    {
        // A portal layer belongs to its company: on KLAES only a Super Admin changes it.
        if ($l->portal_account_id ?? null) return (bool) optional(Auth::user())->isSuperAdmin();

        return $l->canManage(Auth::user());
    }

    protected function isMine(Feature $f, Layer $l): bool
    {
        return (! ($f->portal_account_id ?? null) && (int) $f->created_by === (int) Auth::id()) || $this->changesAnyShape($l);
    }

    /**
     * Who may change or delete a shape someone else drew (user, 2026-12-02: "who drew and admin only"): a Super Admin.
     * The layer's maker no longer can. The portal keeps its own rule (PortalLayerScope).
     */
    protected function changesAnyShape(Layer $l): bool
    {
        return (bool) optional(Auth::user())->isSuperAdmin();
    }

    protected function abortUnlessMine(Feature $f, Layer $l): void
    {
        abort_unless($this->isMine($f, $l), 403, 'Only the person who drew this shape or a Super Admin can change it.');
    }

    /**
     * A corner shared with a plot someone else drew is not moved (user, 2026-12-02): that plot would follow without its
     * drawer's say. Its drawer or a Super Admin moves it; corners shared only with one's own plots move as before.
     */
    protected function abortIfSharedCorner(Feature $point, array $parts): void
    {
        foreach (app(\App\Services\Survey\PlotFabricEdits::class)->plotsOf($point) as $pid => $no) {
            $plot = Feature::find($pid);
            if (! $plot || $this->isMine($plot, $parts['polygon'])) continue;
            $who = trim((string) ($plot->created_by_name ?: optional(\App\Models\User::find($plot->created_by))->name)) ?: 'someone else';
            $name = $no !== '' ? "Plot {$no}" : 'Plot OID ' . ($this->oidsOf($parts['polygon'])[$pid] ?? $pid);
            abort(403, "This corner is shared with {$name} drawn by {$who}. Ask them or a Super Admin.");
        }
    }

    protected function byName(): string
    {
        return mb_substr((string) optional(Auth::user())->name, 0, 255);
    }

    /** Columns that say who owns a new layer / shape (the portal's account and company). */
    protected function ownerStamp(bool $layer): array
    {
        return [];
    }

    /** Saves run as they are for staff; the portal saves without the staff created_by / updated_by stamp. */
    /** Set by abortIfVersioned() when a Super Admin edits a versioned layer on DEFAULT: the note for DEFAULT's history. */
    protected ?string $onDefault = null;

    protected function quietly(callable $fn)
    {
        return $this->onDefault !== null ? app(\App\Services\Survey\Gdb\DefaultEdits::class)->run(Auth::user(), $this->onDefault, $fn) : $fn();
    }

    protected function abortUnlessVisible(Layer $l): void
    {
    }

    protected function attachmentRoute(): string
    {
        return 'survey-module.survey-plans.feature-layers.attachment';
    }

    /**
     * The Data Catalog's list (user, 2026-12-04: "even though you are anywhere ... once the folder open, it will show
     * all the items"): every KLAES server layer, whatever map is open, without shapes. Super Admin only, as the
     * catalog itself is for now.
     */
    public function catalogList()
    {
        $u = Auth::user();
        abort_unless($u && ! $this->portal() && method_exists($u, 'isSuperAdmin') && $u->isSuperAdmin(), 403, 'The Data Catalog is for a Super Admin.');
        $counts = Feature::query()->whereNull('deleted_at')->groupBy('survey_feature_layer_id')
            ->selectRaw('survey_feature_layer_id, COUNT(*) n')->pluck('n', 'survey_feature_layer_id');
        $layers = Layer::query()->orderBy('name')->get()->map(fn (Layer $l) => [
            'id' => (int) $l->id, 'name' => $l->name, 'alias' => $l->alias, 'geometry_type' => $l->geometry_type,
            'layer_kind' => Layer::layerKindInstalled() ? $l->layer_kind : null,
            'parent_id' => $l->parent_id ? (int) $l->parent_id : null, 'plotting_role' => $l->plotting_role,
            'geodatabase' => $l->geodatabase, 'feature_dataset' => $l->feature_dataset, 'is_general' => (bool) ($l->is_general ?? false),
            'feature_count' => (int) ($counts[$l->id] ?? 0),
            'area' => \App\Services\Survey\GisAreas::areaOfLayer($l),
        ])->values();

        return response()->json(['layers' => $layers]);
    }

    /** Every layer with its features, as GeoJSON. */
    public function index()
    {
        $u = Auth::user();
        // A department's map (Change Request 02122026 items 8-9) lists its own dataset's layers and those in no department's.
        $area = $this->portal() ? null : \App\Services\Survey\GisAreas::fromRequest(request());
        $layers = $this->visible(Layer::query())->orderBy('name')->get()->filter(fn (Layer $l) => $this->privilegeAllows($l, 'select') && \App\Services\Survey\GisAreas::shownIn($l, $area)
            && ($this->portal() || \App\Services\Survey\GisAreas::canUse($u, \App\Services\Survey\GisAreas::areaOfLayer($l))))->values();
        // Large layers are read by area (AREA_MIN): counted here, their shapes left out of this list.
        $this->countMemo = Feature::whereIn('survey_feature_layer_id', $layers->pluck('id'))->groupBy('survey_feature_layer_id')
            ->selectRaw('survey_feature_layer_id, COUNT(*) AS n')->pluck('n', 'survey_feature_layer_id')->map(fn ($n) => (int) $n)->all()
            + $layers->pluck('id')->mapWithKeys(fn ($id) => [$id => 0])->all();
        $whole = $layers->reject(fn (Layer $l) => $this->isByArea($l))->pluck('id');
        $feats = Feature::whereIn('survey_feature_layer_id', $whole)->orderBy('id')->limit(self::MAX_FEATURES * 4)->get()->groupBy('survey_feature_layer_id');
        $out = $layers->map(fn (Layer $l) => $this->layerJson($l, $u, $feats->get($l->id, collect())))->values()->all();

        // Change Version (2026-11-27): a layer registered as versioned shows as the chosen version sees it.
        $vs = $this->versions();
        // Historical versions (2026-11-27): DEFAULT as at a marker or a moment, read only.
        if ($vs && (ctype_digit((string) request()->query('historical')) || request()->filled('moment'))) {
            $h = $vs->historical(ctype_digit((string) request()->query('historical')) ? (int) request()->query('historical') : null, request()->query('moment'));
            $dflt = $vs->find(\App\Services\Survey\Gdb\Versions::DEFAULT_ID);
            foreach ($out as $i => $lj) {
                if ($lj['versioned'] && empty($lj['by_area'])) {
                    $out[$i]['features']['features'] = array_map(fn ($f) => $this->versionFeatureJson($dflt, $layers->firstWhere('id', $lj['id']), $f[0], $f[1], $u, true),
                        array_map(null, array_keys($r = $vs->readDefault((int) $lj['id'], $h['state'])), array_values($r)));
                }
            }

            return response()->json(['layers' => $out, 'historical' => $h, 'plotting_fields' => app(\App\Services\Survey\PlottingFieldDefaults::class)->definitions(), 'charting_fields' => $this->chartingFields(), 'charting_sheets' => $this->chartingSheets(), 'planning_fields' => $this->planningFields(), 'building_fields' => $this->planningFields(Layer::BUILDING)]);
        }
        $v = $vs && ctype_digit((string) request()->query('version')) ? $vs->find((int) request()->query('version')) : null;
        if ($v && $vs->canSee($v, $u) && (int) $v->id !== \App\Services\Survey\Gdb\Versions::DEFAULT_ID) {
            $byId = $layers->keyBy('id');
            // A large layer stays read by area (2026-11-29: the 41,264 e-Charting plots in a version made a 39 MB list and
            // ran the web server out of memory, so no layer loaded at all).
            foreach ($out as $i => $lj) {
                if ($lj['versioned'] && empty($lj['by_area'])) {
                    $out[$i]['features']['features'] = $this->versionFeatures($v, $byId[$lj['id']]);
                }
            }
            $vs->touch($v, $u, request()->is('api/desktop/*') ? 'desktop' : 'web');   // a portal surveyor: sg:<account>
        }

        return response()->json(['layers' => $out, 'plotting_fields' => app(\App\Services\Survey\PlottingFieldDefaults::class)->definitions(), 'charting_fields' => $this->chartingFields(), 'charting_sheets' => $this->chartingSheets(), 'planning_fields' => $this->planningFields(), 'building_fields' => $this->planningFields(Layer::BUILDING)]);
    }

    /** The versioning service, or null before KLAES_GDB has its tables. */
    /** e-Charting layers' default fields (KLAES staff only; none on the portal). */
    protected function chartingFields(): ?array
    {
        return ! $this->portal() && \App\Services\Survey\PlottingFieldDefaults::kindsInstalled()
            ? app(\App\Services\Survey\PlottingFieldDefaults::class)->definitions(Layer::CHARTING) : null;
    }

    /**
     * Charting layer (Physical Planning) / Building layer (KADCA) fields (Configurable Entries, kind planning / building),
     * KLAES only; null before their migrations.
     */
    protected function planningFields(string $kind = Layer::PLANNING): ?array
    {
        if ($this->portal() || ! \App\Services\Survey\PlottingFieldDefaults::planningInstalled()) return null;
        // Not offered until its migration has seeded its rows in Configurable Entries.
        static $seeded = [];
        $seeded[$kind] ??= DB::connection('sqlsrv')->table('survey_plotting_fields')->where('kind', $kind)->exists();

        return $seeded[$kind] ? (app(\App\Services\Survey\PlottingFieldDefaults::class)->definitions($kind)['polygon'] ?? []) : null;
    }

    /**
     * What KLAES fills from the shape (2026-11-29). A Charting layer (Physical Planning): Area / Perimeter. A Building
     * layer (KADCA): Footprint Area, the PlotID of the general plotting layer's plot it sits in (refused outside one), and
     * the corners of the building site plan sent with it (the picture itself is stored as its image field).
     */
    protected function measured(Layer $layer, ?array $geometry, array $values, ?Request $r = null): array
    {
        $kind = $layer->templateKind();
        if (! $kind) return $values;
        $names = array_column((array) ($layer->fields ?: []), 'name');
        $set = function ($k, $v) use (&$values, $names) { if (in_array($k, $names, true)) $values[$k] = $v; };
        if ($geometry && ($m = \App\Services\Survey\PolygonMeasures::of($geometry))) {
            if ($kind === Layer::PLANNING) foreach ($m as $k => $v) $set($k, $v);
            else $set('footprint_sqm', $m['area_sqm']);
        }
        if ($kind !== Layer::BUILDING) return $values;
        if ($geometry) $set('PlotID', app(\App\Services\Survey\BuildingPlots::class)->plotFor($geometry));
        if ($r && $r->hasFile('files.site_plan')) {
            $c = $r->input('site_plan_corners');
            $c = is_string($c) ? json_decode($c, true) : $c;
            $ok = is_array($c) && count($c) === 4 && collect($c)->every(fn ($q) => is_array($q) && count($q) === 2 && is_numeric($q[0]) && is_numeric($q[1])
                && abs((float) $q[0]) <= 180 && abs((float) $q[1]) <= 90);
            if (! $ok) throw ValidationException::withMessages(['site_plan' => 'The site plan came without its four corners: place it on the map again.']);
            $set('site_plan_corners', json_encode(array_map(fn ($q) => [round((float) $q[0], 8), round((float) $q[1], 8)], array_values($c))));
        } elseif (array_key_exists('site_plan', $values) && $values['site_plan'] === null) {
            $set('site_plan_corners', null);   // the picture removed: its corners go too
        }

        return $values;
    }

    /** The UTM / Intelligent Sheets an e-Charting plot is charted on (metric_sheets): [{id, label}]. */
    protected function chartingSheets(): ?array
    {
        if ($this->portal() || ! \App\Services\CadastralDept\MetricSheets::installed()) return null;

        return DB::connection('sqlsrv')->table('metric_sheets')->where('is_active', 1)->orderBy('id')->get(['id', 'label'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'label' => $r->label])->all();
    }

    protected function versions(): ?\App\Services\Survey\Gdb\Versions
    {
        static $ok = null;
        try {
            $ok ??= \Illuminate\Support\Facades\Schema::connection('gdb')->hasTable('gdb_registered');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return $ok ? app(\App\Services\Survey\Gdb\Versions::class) : null;
    }

    /** A layer's features as a version sees them, as the maps' GeoJSON (a feature made in the version has a negative id). */
    protected function versionFeatures(object $v, Layer $l): array
    {
        $u = Auth::user();
        $out = [];
        foreach ($this->versions()->read($v, (int) $l->id) as $key => $f) {
            $out[] = $this->versionFeatureJson($v, $l, $key, $f, $u);
        }

        return $out;
    }

    protected function versionFeatureJson(object $v, Layer $l, string $key, array $f, $u, bool $historical = false): array
    {
        $id = \App\Services\Survey\Gdb\Versions::keyToId($key);
        $vals = (array) ($f['v'] ?? []);
        // A picture as the version holds it (2026-11-27): one uploaded in the version is served from there.
        $desktop = request()->is('api/desktop/*');
        foreach ((array) $l->fields as $fd) {
            if ($fd['type'] === 'image' && ! empty($vals[$fd['name']]) && is_string($vals[$fd['name']]) && str_starts_with($vals[$fd['name']], 'app/')) {
                $vals[$fd['name']] = ! $historical && (int) $v->id !== \App\Services\Survey\Gdb\Versions::DEFAULT_ID
                    ? route($desktop ? 'desktop.gdb.versions.attachment' : 'survey-module.survey-plans.gdb.versions.attachment', [$v->id, $id, $fd['name'], 'layer' => $l->id])
                    : ($id > 0 ? route($this->attachmentRoute(), [$id, $fd['name']]) : null);
            }
        }

        return ['type' => 'Feature', 'id' => $id, 'geometry' => $l->isTable() ? null : $f['g'],
            'properties' => $vals + ['_fid' => $id, '_oid' => $id > 0 ? ($this->oidsOf($l)[$id] ?? null) : null, '_layer' => $l->id, '_by' => $f['by'] ?? null, '_at' => $f['at'] ?? null, '_version' => (int) $v->id,
                '_mine' => ! $historical && (((int) ($f['uid'] ?? 0) === (int) optional($u)->id) || $this->changesAnyShape($l))]
                + (($ko = $this->keyOids($l, (array) ($f['v'] ?? []))) ? ['_ko' => $ko] : []) + ($historical ? ['_historical' => true] : [])];
    }

    /** Manage > Enable Editor Tracking / Privileges (2026-11-27), or null before KLAES_GDB has their tables. */
    protected function manage(): ?\App\Services\Survey\Gdb\LayerManage
    {
        return \App\Services\Survey\Gdb\LayerManage::installed() ? app(\App\Services\Survey\Gdb\LayerManage::class) : null;
    }

    /** Privileges: a feature class with any granted is open only to those listed (and its maker / a Super Admin). */
    protected function privilegeAllows(Layer $l, string $op): bool
    {
        $m = $this->manage();
        if (! $m || $this->portal()) return true;
        $id = \App\Services\Survey\Gdb\LayerManage::ownerId($l);
        if (! $m->restricted($id)) return true;
        $owner = $id === (int) $l->id ? $l : (Layer::find($id) ?? $l);

        return $this->canManageLayer($owner) || $m->has($id, Auth::id(), $op);
    }

    protected function abortUnlessPrivilege(Layer $l, string $op): void
    {
        // A department's dataset (Change Request 02122026 items 8-9) is changed by that department (and a Super Admin).
        if (! $this->portal() && ! \App\Services\Survey\GisAreas::canUse(Auth::user(), $area = \App\Services\Survey\GisAreas::areaOfLayer($l))) {
            abort(403, "{$l->name} is in the " . \App\Services\Survey\GisAreas::AREAS[$area]['label'] . ' dataset: only that department (or a Super Admin) changes it.');
        }
        abort_unless($this->privilegeAllows($l, $op), 403, "You have no {$op} privilege on {$l->name}: ask its maker or a Super Admin (Manage > Privileges).");
    }

    /** Editor tracking: the values with created_* / last_edited_* filled when the layer has it on. */
    protected function tracked(Layer $l, array $values, ?array $old): array
    {
        return $this->manage()?->stamp($l, $values, $old, Auth::user()) ?? $values;
    }

    /** A layer registered as versioned is edited only in a version (the maps send those edits to the version routes). */
    protected function abortIfVersioned(Layer $l): void
    {
        if ($this->versions()?->isRegistered((int) $l->id)) {
            // A Super Admin works on DEFAULT itself (user, 2026-11-30): the writes below (quietly) are kept in DEFAULT's history.
            if (\App\Services\Survey\Gdb\DefaultEdits::allowed(Auth::user(), (bool) $this->portal())) {
                $this->onDefault = "Super Admin edit on DEFAULT in {$l->name}";

                return;
            }
            throw ValidationException::withMessages(['layer' => "{$l->name} is registered as versioned: Change Version to your own version to edit it (a Super Admin posts it to DEFAULT)."]);
        }
    }

    public function store(Request $r)
    {
        $data = $this->validatedLayer($r);
        $place = $data['place'];
        unset($data['place']);
        if (in_array($data['geometry_type'], Layer::KINDS, true)) {
            $p = $this->quietly(fn () => $this->plotting->create($data['name'], $data['alias'], $data['color'], Auth::user(), $data['parts_fields'], $this->ownerStamp(true) + $place, $this->byName(), $data['geometry_type']));

            return response()->json(['layer' => $this->layerJson($p, Auth::user(), collect()),
                'parts' => $p->parts()->get()->map(fn (Layer $l) => $this->layerJson($l, Auth::user(), collect()))->values()], 201);
        }
        unset($data['parts_fields']);
        $l = $this->quietly(fn () => Layer::create($data + $this->ownerStamp(true) + $place + ['created_by_name' => $this->byName()]));
        Log::info('Survey feature layer created', ['layer' => $l->id, 'name' => $l->name, 'by' => Auth::id(), 'portal' => $this->portal()?->id] + $place);
        // Made in a feature dataset registered as versioned: registered with it (Kunle, 2026-11-28).
        if (! $this->portal()) {
            $this->versions()?->autoRegister($l, Auth::user());
        }

        return response()->json(['layer' => $this->layerJson($l, Auth::user(), collect())], 201);
    }

    /**
     * Data Catalog > KLAES > Import > Feature Class (2026-11-27, ArcCatalog's Import / Export To Geodatabase): a layer
     * read on the map (a Shapefile, File Geodatabase class, GeoJSON, KML or a Database Connection class) is made into a
     * new KLAES feature class with its shapes. The layer is made as Create Feature makes it; each shape's values are
     * checked against the fields (a value that does not fit is left blank and counted). Multi-part shapes are split.
     */
    public function import(Request $r)
    {
        abort_if($this->portal(), 404);
        $r->validate(['features' => 'present|array|max:' . self::IMPORT_MAX, 'features.*.geometry' => 'required|array', 'features.*.properties' => 'nullable|array']);
        abort_if(in_array($r->input('geometry_type'), [Layer::PLOTTING, Layer::TABLE], true), 422, 'Import makes a point, line or polygon feature class.');
        $made = $this->store($r)->getData(true)['layer'] ?? null;
        $layer = Layer::findOrFail((int) $made['id']);
        $fields = collect((array) $layer->fields)->keyBy('name');
        $blank = 0;
        $skipped = 0;
        $rows = [];
        foreach ((array) $r->input('features', []) as $f) {
            $parts = $this->singleParts($f['geometry'] ?? null, $layer->geometry_type);
            if (! $parts) { $skipped++; continue; }
            $vals = [];
            foreach ($fields as $name => $fd) {
                if ($fd['type'] === 'image') continue;
                [$v, $err] = $this->plotting->value($fd, ($f['properties'] ?? [])[$name] ?? null);
                if ($err) $blank++;
                $vals[$name] = $err ? null : $v;
            }
            foreach ($parts as $g) $rows[] = [$g, $this->tracked($layer, $vals, null)];
        }
        // In chunks (SQL Server takes 2,100 parameters a statement): thousands of shapes in seconds, not minutes.
        $by = $this->byName();
        $now = now();
        DB::connection('sqlsrv')->transaction(function () use ($rows, $layer, $by, $now) {
            foreach (array_chunk($rows, 200) as $ch) {
                // Their OBJECTIDs: the layer's next numbers (2026-11-30).
                $oids = Feature::oidInstalled() ? Feature::nextOids($layer->id, count($ch)) : [];
                DB::connection('sqlsrv')->table('survey_layer_features')->insert(array_map(fn ($x, $i) => ['survey_feature_layer_id' => $layer->id,
                    'geometry' => json_encode($x[0]), 'attribute_values' => json_encode($x[1]), 'created_by_name' => $by,
                    'created_by' => Auth::id(), 'updated_by' => Auth::id(), 'created_at' => $now, 'updated_at' => $now] + ($oids ? ['oid' => $oids[$i]] : []), $ch, array_keys($ch)));
            }
        });
        Log::info('Survey feature class imported', ['layer' => $layer->id, 'name' => $layer->name, 'shapes' => count($rows), 'skipped' => $skipped, 'blank_values' => $blank, 'by' => Auth::id()]);

        return response()->json(['layer' => $this->layerJson($layer->fresh(), Auth::user(), $this->featuresFor($layer)),
            'imported' => count($rows), 'skipped' => $skipped, 'blank_values' => $blank], 201);
    }

    public const IMPORT_MAX = 20000;

    /** A shape as single-part geometries of the layer's type (a MultiPolygon's polygons, ...), each checked. */
    protected function singleParts($g, string $type): array
    {
        if (! is_array($g)) return [];
        $multi = ['point' => 'MultiPoint', 'line' => 'MultiLineString', 'polygon' => 'MultiPolygon'][$type] ?? null;
        $one = ['point' => 'Point', 'line' => 'LineString', 'polygon' => 'Polygon'][$type] ?? null;
        $list = ($g['type'] ?? null) === $multi ? array_map(fn ($c) => ['type' => $one, 'coordinates' => $c], (array) ($g['coordinates'] ?? [])) : [$g];

        return array_values(array_filter(array_map(fn ($x) => $this->plotting->geometry($x, $type), $list)));
    }

    public function update(Request $r, Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can change it.');
        $data = $this->validatedLayer($r, $layer);
        unset($data['place']);   // where a layer is kept is set when it is made
        if ($layer->isPlotting()) {
            $this->quietly(fn () => $this->plotting->rename($layer, $data['name'], $data['alias'], $data['color'], $data['parts_fields']));
            if ($r->has('is_general') && ! $this->portal() && optional(Auth::user())->isSuperAdmin()) {
                $this->plotting->setGeneral($layer, $r->boolean('is_general'));
            }
            Log::info('Survey plotting layer changed', ['layer' => $layer->id, 'by' => Auth::id(), 'after' => $data]);
            $layer = $layer->fresh();

            return response()->json(['layer' => $this->layerJson($layer, Auth::user(), collect()),
                'parts' => $layer->parts()->get()->map(fn (Layer $l) => $this->layerJson($l, Auth::user(), $this->featuresFor($l)))->values()]);
        }
        if ($data['geometry_type'] !== $layer->geometry_type && $layer->features()->exists()) {
            throw ValidationException::withMessages(['geometry_type' => 'The layer already has shapes, so its type cannot change.']);
        }
        unset($data['parts_fields']);
        $before = $layer->only(['name', 'alias', 'geometry_type', 'fields', 'color']);
        $this->quietly(fn () => $layer->update($data));
        Log::info('Survey feature layer changed', ['layer' => $layer->id, 'by' => Auth::id(), 'portal' => $this->portal()?->id, 'before' => $before, 'after' => $data]);

        return response()->json(['layer' => $this->layerJson($layer->fresh(), Auth::user(), $this->featuresFor($layer))]);
    }

    /**
     * Create Feature > Save to this computer (Kunle, 2026-11-23): a layer kept on this computer, sent by the map, comes
     * back as a zipped Shapefile or a layer inside a zipped File Geodatabase. Nothing is stored in KLAES.
     */
    public function export(Request $r, \App\Services\Survey\FeatureLayerExport $export)
    {
        return $this->exportLayer($r, $export, null);
    }

    /** The export, with the KLAES lists whose values may go into the file (null = any; the portal passes its own). */
    public function exportLayer(Request $r, \App\Services\Survey\FeatureLayerExport $export, ?array $lists)
    {
        // The feature datasets of a .gdb chosen on the computer (Save to › Existing .gdb…).
        if ($r->input('as') === 'datasets') {
            $d = $r->validate(['into' => ['required', 'array', 'max:2000'], 'into.*.path' => ['required', 'string', 'max:120'], 'into.*.b64' => ['present', 'string']]);
            try {
                return response()->json($export->datasets($d['into']));
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (\RuntimeException $e) {
                report($e);

                return response()->json(['message' => $e->getMessage()], 500);
            }
        }
        // A plotting layer kept on this computer (Kunle, 2026-11-23): its Points, Lines and Polygon in one file, as
        // three Shapefiles in the zip or three layers inside one File Geodatabase (the portal too, with its own lists).
        if (in_array($r->input('geometry_type'), Layer::KINDS, true)) {
            return $this->exportPlotting($r, $export, $lists);
        }
        if ($r->input('kind') === 'geodatabase') {
            return $this->exportGeodatabase($r, $export, $lists);
        }
        $data = $r->validate([
            'format'          => ['required', Rule::in(array_keys(\App\Services\Survey\FeatureLayerExport::FORMATS))],
            'epsg'            => ['required', 'string', 'max:10'],
            'name'            => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'gdb'             => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'geometry_type'   => ['required', Rule::in(array_merge(array_keys(Layer::GEOMETRY_TYPES), [Layer::TABLE]))],
            'fields'          => ['present', 'array', 'max:100'],
            'fields.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'fields.*.type'   => ['required', Rule::in(array_keys(Layer::FIELD_TYPES))],
            'fields.*.alias'  => ['nullable', 'string', 'max:60'],
            'fields.*.domain' => ['nullable', 'array'],
            'subtypes'        => ['nullable', 'array'],
            'features'        => ['nullable', 'array'],
            'into'            => ['nullable', 'array', 'max:2000'],
            'feature_dataset' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'into.*.path'     => ['required', 'string', 'max:120'],
            'into.*.b64'      => ['present', 'string'],
            'as'              => ['nullable', Rule::in(['zip', 'files'])],
        ], [
            'name.regex'          => 'The layer name starts with a letter and has letters, numbers, spaces, _ or - only.',
            'gdb.regex'           => 'The Geodatabase name starts with a letter and has letters, numbers, spaces, _ or - only.',
            'fields.*.name.regex' => 'A field name starts with a letter and has letters, numbers or _ only (no spaces).',
        ]);
        $data['fields'] = array_map(fn ($f) => ['name' => $f['name'], 'type' => $f['type'], 'alias' => $f['alias'] ?? null, 'domain' => $f['domain'] ?? null, 'default' => $f['default'] ?? null], $data['fields']);
        try {
            $zip = $export->make($data, $lists);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 500);
        }
        $file = Str::slug($data['format'] === 'gdb' ? ($data['gdb'] ?: $data['name']) : $data['name'], '_') . ($data['format'] === 'gdb' ? '-geodatabase.zip' : '-shapefile.zip');

        return $this->exportResponse($zip, $file, $data['as'] ?? 'zip');
    }

    /** A plotting layer kept on this computer: its three layers written into one zip. */
    private function exportPlotting(Request $r, \App\Services\Survey\FeatureLayerExport $export, ?array $lists)
    {
        $data = $r->validate([
            'format'                   => ['required', Rule::in(array_keys(\App\Services\Survey\FeatureLayerExport::FORMATS))],
            'epsg'                     => ['required', 'string', 'max:10'],
            'name'                     => ['required', 'string', 'max:52', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'gdb'                      => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'layers'                   => ['required', 'array', 'min:3', 'max:4'],   // + an e-Charting layer's Plan table
            'layers.*.name'            => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'layers.*.geometry_type'   => ['required', Rule::in([...array_keys(Layer::GEOMETRY_TYPES), Layer::TABLE])],
            'layers.*.fields'          => ['present', 'array', 'max:100'],
            'layers.*.fields.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'layers.*.fields.*.type'   => ['required', Rule::in(array_keys(Layer::FIELD_TYPES))],
            'layers.*.fields.*.alias'  => ['nullable', 'string', 'max:60'],
            'layers.*.fields.*.domain' => ['nullable', 'array'],
            'layers.*.features'        => ['nullable', 'array'],
            // A plotting / e-Charting part (2026-11-29): its role and group give the .gdb its relationship classes.
            'layers.*.role'            => ['nullable', Rule::in(['points', 'lines', 'polygon', Layer::PLAN_ROLE])],
            'layers.*.group'           => ['nullable', 'string', 'max:60'],
            'into'                     => ['nullable', 'array', 'max:2000'],
            'feature_dataset'          => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'into.*.path'              => ['required', 'string', 'max:120'],
            'into.*.b64'               => ['present', 'string'],
            'as'                       => ['nullable', Rule::in(['zip', 'files'])],
        ], [
            'name.regex'                 => 'The layer name starts with a letter and has letters, numbers, spaces, _ or - only.',
            'gdb.regex'                  => 'The Geodatabase name starts with a letter and has letters, numbers, spaces, _ or - only.',
            'layers.*.fields.*.name.regex' => 'A field name starts with a letter and has letters, numbers or _ only (no spaces).',
        ]);
        $shapes = collect($data['layers'])->reject(fn ($l) => ($l['role'] ?? null) === Layer::PLAN_ROLE && $l['geometry_type'] === Layer::TABLE);
        if ($shapes->pluck('geometry_type')->sort()->values()->all() !== ['line', 'point', 'polygon'] || count($data['layers']) - $shapes->count() > 1) {
            return response()->json(['message' => 'A plotting layer is one Points, one Lines and one Polygon layer (and an e-Charting layer its Plan table).'], 422);
        }
        $layers = array_map(fn ($l) => $l + ['fields' => array_map(fn ($f) => ['name' => $f['name'], 'type' => $f['type'], 'alias' => $f['alias'] ?? null, 'domain' => $f['domain'] ?? null, 'default' => $f['default'] ?? null], $l['fields'])],
            $data['layers']);
        try {
            $zip = $export->makeMany($data, $layers, $lists);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 500);
        }
        $file = Str::slug($data['format'] === 'gdb' ? ($data['gdb'] ?: $data['name']) : $data['name'], '_') . ($data['format'] === 'gdb' ? '-geodatabase.zip' : '-shapefiles.zip');

        return $this->exportResponse($zip, $file, $data['as'] ?? 'zip');
    }

    /**
     * A geodatabase on the KLAES server (Data Catalog › Download geodatabase, user 2026-11-24): its layers, each in its
     * feature dataset, written into one zipped File Geodatabase. The map sends them as it shows them (X / Y in the
     * card's system), so the file matches the map.
     */
    private function exportGeodatabase(Request $r, \App\Services\Survey\FeatureLayerExport $export, ?array $lists)
    {
        $data = $r->validate([
            'epsg'                     => ['required', 'string', 'max:10'],
            'gdb'                      => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'layers'                   => ['required', 'array', 'min:1', 'max:200'],
            'layers.*.name'            => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'layers.*.geometry_type'   => ['required', Rule::in(array_merge(array_keys(Layer::GEOMETRY_TYPES), [Layer::TABLE]))],
            'layers.*.feature_dataset' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'layers.*.fields'          => ['present', 'array', 'max:100'],
            'layers.*.fields.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'layers.*.fields.*.type'   => ['required', Rule::in(array_keys(Layer::FIELD_TYPES))],
            'layers.*.fields.*.alias'  => ['nullable', 'string', 'max:60'],
            'layers.*.fields.*.domain' => ['nullable', 'array'],
            'layers.*.subtypes'        => ['nullable', 'array'],
            'layers.*.features'        => ['nullable', 'array'],
            // A plotting / e-Charting part (2026-11-29): its role and group give the .gdb its relationship classes.
            'layers.*.role'            => ['nullable', Rule::in(['points', 'lines', 'polygon'])],
            'layers.*.group'           => ['nullable', 'string', 'max:60'],
        ]);
        $names = array_map(fn ($l) => mb_strtolower($l['name']), $data['layers']);
        if (count($names) !== count(array_unique($names))) {
            return response()->json(['message' => 'Two layers in the geodatabase have the same name.'], 422);
        }
        $layers = array_map(fn ($l) => $l + ['fields' => array_map(fn ($f) => ['name' => $f['name'], 'type' => $f['type'], 'alias' => $f['alias'] ?? null, 'domain' => $f['domain'] ?? null, 'default' => $f['default'] ?? null], $l['fields'])],
            $data['layers']);
        try {
            $zip = $export->makeMany(['format' => 'gdb', 'epsg' => $data['epsg'], 'name' => $data['gdb'], 'gdb' => $data['gdb']], $layers, $lists);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 500);
        }

        // A replica (2026-11-27) may be written straight into the folder chosen on the computer (as=files).
        return $this->exportResponse($zip, Str::slug($data['gdb'], '_') . '-geodatabase.zip', $r->input('as') === 'files' ? 'files' : 'zip');
    }

    /**
     * The file made: a zip to download, or (as=files) its files one by one for the map to write straight into the
     * folder or .gdb chosen on the computer (Kunle, 2026-11-23: the path, not only a name).
     */
    private function exportResponse(string $zip, string $file, string $as)
    {
        if ($as !== 'files') {
            return response()->download($zip, $file, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
        }
        try {
            return response()->json(['files' => \App\Services\Survey\FeatureLayerExport::files($zip)]);
        } finally {
            @unlink($zip);
        }
    }

    /**
     * The layer's default Layer Properties for everyone (2026-11-24), as an ArcGIS layer file: set by its maker or a
     * Super Admin; each person's own settings (MapLayerSettingsController) come on top. Null removes it.
     */
    public function saveDisplay(Request $r, Layer $layer)
    {
        abort_unless(Layer::displayInstalled(), 404);
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can set its default for everyone.');
        $d = $r->input('display');
        $json = is_array($d) && $d ? json_encode($d, JSON_UNESCAPED_UNICODE) : null;
        abort_if($json && strlen($json) > 20000, 422, 'These layer settings are too large to keep.');
        $this->quietly(fn () => $layer->update(['display' => $json ? $d : null]));
        Log::info('Survey feature layer default display saved', ['layer' => $layer->id, 'by' => Auth::id(), 'portal' => $this->portal()?->id]);

        return response()->json(['display' => $layer->fresh()->display]);
    }

    /* ---------------------------------------------------------- representations (Kunle, 2026-11-23) */

    public const REP_TYPES = ['fill', 'line', 'marker', 'text'];

    /**
     * A layer's representation, as in ArcGIS: rules (each with its symbol layers) kept with the layer; each feature's
     * RuleID field names its rule, its Override field holds its own changes. Saving one adds the RuleID and Override
     * fields when missing and gives features without a rule the default rule. Null / an empty rules list removes it.
     */
    public function saveRepresentation(Request $r, Layer $layer)
    {
        abort_unless(Layer::representationInstalled(), 404);
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can change its representation.');
        abort_if($layer->isPlotting(), 422, 'Give each of the plotting layer\'s three layers its own representation.');
        $rep = $this->cleanRepresentation($r->input('representation'));
        DB::connection('sqlsrv')->transaction(function () use ($layer, $rep) {
            if ($rep) {
                $fields = (array) $layer->fields;
                $names = array_map('strtolower', array_column($fields, 'name'));
                if (! in_array('ruleid', $names, true)) $fields[] = ['name' => 'RuleID', 'alias' => 'Representation rule', 'type' => 'integer', 'length' => 10];
                if (! in_array('override', $names, true)) $fields[] = ['name' => 'Override', 'alias' => 'Representation override', 'type' => 'text', 'length' => 4000];
                $this->quietly(fn () => $layer->update(['representation' => $rep, 'fields' => $fields]));
                foreach ($layer->features()->get() as $f) {
                    $v = (array) $f->attribute_values;
                    if (! isset($v['RuleID']) || ! in_array((int) $v['RuleID'], array_column($rep['rules'], 'id'), true)) {
                        $v['RuleID'] = $rep['default'];
                        $f->attribute_values = $v;
                        $this->quietly(fn () => $f->save());
                    }
                }
            } else {
                $this->quietly(fn () => $layer->update(['representation' => null]));
            }
        });
        Log::info('Survey feature layer representation saved', ['layer' => $layer->id, 'by' => Auth::id(), 'portal' => $this->portal()?->id, 'rules' => $rep ? count($rep['rules']) : 0]);
        $layer = $layer->fresh();

        return response()->json(['layer' => $this->layerJson($layer, Auth::user(), $this->featuresFor($layer))]);
    }

    /** Give features a rule (all, a list of ids, or those whose field equals a value). */
    public function assignRule(Request $r, Layer $layer)
    {
        abort_unless(Layer::representationInstalled(), 404);
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can change its representation.');
        $d = $r->validate(['rule' => 'required|integer|min:1|max:999', 'ids' => 'nullable|array|max:20000', 'ids.*' => 'integer', 'field' => 'nullable|string|max:30', 'value' => 'nullable|string|max:400']);
        $rules = array_column((array) ($layer->representation['rules'] ?? []), 'id');
        if (! in_array((int) $d['rule'], $rules, true)) throw ValidationException::withMessages(['rule' => 'That rule is not in the layer\'s representation.']);
        $n = 0;
        DB::connection('sqlsrv')->transaction(function () use ($layer, $d, &$n) {
            $q = $layer->features();
            if (! empty($d['ids'])) $q->whereIn('id', $d['ids']);
            foreach ($q->get() as $f) {
                $v = (array) $f->attribute_values;
                if (! empty($d['field']) && mb_strtolower(trim((string) ($v[$d['field']] ?? ''))) !== mb_strtolower(trim((string) ($d['value'] ?? '')))) continue;
                $v['RuleID'] = (int) $d['rule'];
                $f->attribute_values = $v;
                $this->quietly(fn () => $f->save());
                $n++;
            }
        });

        return response()->json(['changed' => $n, 'layer' => $this->layerJson($layer->fresh(), Auth::user(), $this->featuresFor($layer))]);
    }

    /** The representation checked: known symbol layer types, numbers in range, colours as #rrggbb. */
    protected function cleanRepresentation($in): ?array
    {
        if (! is_array($in) || empty($in['rules']) || ! is_array($in['rules'])) return null;
        $col = fn ($v, $d) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : $d;
        $num = fn ($v, $lo, $hi, $d) => is_numeric($v) && $v >= $lo && $v <= $hi ? round((float) $v, 3) : $d;
        $rules = [];
        foreach (array_slice($in['rules'], 0, 50) as $i => $rule) {
            $id = (int) ($rule['id'] ?? $i + 1);
            if ($id < 1 || $id > 999 || isset($rules[$id])) continue;
            $layers = [];
            foreach (array_slice((array) ($rule['layers'] ?? []), 0, 10) as $sl) {
                $t = $sl['type'] ?? '';
                if (! in_array($t, self::REP_TYPES, true)) continue;
                $layers[] = match ($t) {
                    'fill' => ['type' => 'fill', 'color' => $col($sl['color'] ?? null, '#94a3b8'), 'opacity' => $num($sl['opacity'] ?? null, 0, 100, 35)],
                    'line' => ['type' => 'line', 'color' => $col($sl['color'] ?? null, '#111827'), 'width' => $num($sl['width'] ?? null, 0.25, 20, 1.5),
                        'gap' => $num($sl['gap'] ?? null, 0, 200, 0), 'offset' => $num($sl['offset'] ?? null, -200, 200, 0), 'dash' => in_array($sl['dash'] ?? '', ['solid', 'dash', 'dot'], true) ? $sl['dash'] : 'solid'],
                    'marker' => ['type' => 'marker', 'color' => $col($sl['color'] ?? null, '#111827'), 'size' => $num($sl['size'] ?? null, 1, 30, 6)],
                    'text' => ['type' => 'text', 'text' => mb_substr(trim((string) ($sl['text'] ?? '')), 0, 120), 'field' => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,29}$/', (string) ($sl['field'] ?? '')) ? $sl['field'] : null,
                        'color' => $col($sl['color'] ?? null, '#111827'), 'size' => $num($sl['size'] ?? null, 6, 40, 11), 'pos' => in_array($sl['pos'] ?? '', ['centre', 'above', 'below'], true) ? $sl['pos'] : 'centre',
                        'offset' => $num($sl['offset'] ?? null, 0, 200, 0)],
                };
            }
            if (! $layers) continue;
            $rules[$id] = ['id' => $id, 'name' => mb_substr(trim((string) ($rule['name'] ?? '')), 0, 80) ?: 'Rule ' . $id, 'layers' => $layers];
        }
        if (! $rules) return null;
        $default = (int) ($in['default'] ?? 0);

        return ['name' => mb_substr(trim((string) ($in['name'] ?? '')), 0, 80) ?: 'Representation', 'rules' => array_values($rules), 'default' => isset($rules[$default]) ? $default : array_key_first($rules)];
    }

    public function destroy(Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can delete it.');
        if ($layer->plotting_role) {
            throw ValidationException::withMessages(['layer' => 'This layer is part of a plotting layer: delete the plotting layer instead.']);
        }
        if ($layer->isPlotting()) {
            $this->plotting->destroy($layer);
            Log::info('Survey plotting layer deleted (soft)', ['layer' => $layer->id, 'name' => $layer->name, 'by' => Auth::id()]);

            return response()->json(['ok' => true]);
        }
        DB::connection('sqlsrv')->transaction(function () use ($layer) {
            $layer->features()->delete();
            $layer->delete();
        });
        Log::info('Survey feature layer deleted (soft)', ['layer' => $layer->id, 'name' => $layer->name, 'by' => Auth::id(), 'portal' => $this->portal()?->id]);

        return response()->json(['ok' => true]);
    }

    /** A shape drawn into a layer, with its attribute values (multipart when an image field has a file). */
    public function storeFeature(Request $r, Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_if($layer->isPlotting(), 422, 'Draw into its Points, Lines or Polygon layer.');
        $this->abortIfVersioned($layer);
        $this->abortUnlessPrivilege($layer, 'insert');
        $geometry = $this->validatedGeometry($r, $layer);
        $values = $this->measured($layer, $geometry, $this->tracked($layer, $this->validatedValues($r, $layer, []), null), $r);
        if (self::hasAgency($layer)) $values['Agency'] = $this->agencyHere() ?? ($values['Agency'] ?? null);   // the map's agency, never typed
        $plan = $r->filled('plan') && ctype_digit((string) $r->input('plan')) && Plan::whereKey((int) $r->input('plan'))->exists() ? (int) $r->input('plan') : null;
        if ($this->portal()) $plan = null;   // a portal shape is not tied to a KLAES plan from here
        $f = $this->quietly(fn () => Feature::create([
            'survey_feature_layer_id' => $layer->id, 'geometry' => $geometry, 'attribute_values' => $values,
            'survey_plan_upload_id' => $plan, 'created_by_name' => $this->byName(),
        ] + $this->ownerStamp(false)));

        return response()->json(['feature' => $this->featureJson($f, $layer)], 201);
    }

    /**
     * The card's plotting saved into a plotting layer: each beacon into Points, each line into Lines and the closed
     * plot into Polygon, with their values filled in. Returns the three layers to redraw.
     */
    public function plot(Request $r, Layer $layer)
    {
        abort_unless($layer->isPlotting(), 404);
        $this->abortUnlessVisible($layer);
        // A charting desk's map (Change Request 02122026 items 6-7) charts into its own stage only: 1st Charting into
        // Preliminary e-Charting, 2nd / Final Charting into Final e-Charting.
        $stage = in_array($r->input('cht_stage'), ['preliminary', 'final'], true) ? $r->input('cht_stage') : null;
        if ($stage && $layer->geometry_type === 'charting' && $layer->chartingStage() !== $stage) {
            abort(422, 'This charting desk charts into ' . ucfirst($stage) . ' e-Charting only.');
        }
        $v = $this->plotting->validated($layer, $r->input('plotting'));
        // Original / Current Allottee from the MLS file (Change Request 02122026 item 3): filled by KLAES, never typed.
        if ($layer->geometry_type === Layer::CHARTING) {
            $al = app(\App\Services\Survey\PlotAllottees::class);
            if ($v['polygon']) $v['polygon']['values'] = $al->withAllottees($v['parts']['polygon'], $v['polygon']['values']);
            foreach ($v['points'] as $i => $row) $v['points'][$i]['values'] = $al->withAllottees($v['parts']['points'], $row['values']);
        }
        // Editor Tracking on (2026-11-29, e-Charting): each new point, line and plot carries who made it and when.
        foreach (['points', 'lines'] as $role) foreach ($v[$role] as $i => $row) $v[$role][$i]['values'] = $this->tracked($v['parts'][$role], $row['values'], null);
        if ($v['polygon']) $v['polygon']['values'] = $this->tracked($v['parts']['polygon'], $v['polygon']['values'], null);
        // On the portal the plotting is linked to a plan when it is submitted, not from here.
        $plan = ! $this->portal() && $r->filled('plan') && ctype_digit((string) $r->input('plan')) && Plan::whereKey((int) $r->input('plan'))->exists() ? (int) $r->input('plan') : null;
        $this->abortUnlessPrivilege($layer, 'insert');
        // A plotting layer registered as versioned (2026-11-27) is plotted into the version chosen on the map.
        $res = $this->quietly(fn () => $this->plotting->saveAny($v, $plan, Auth::user(), $r->input('version'), $this->ownerStamp(false), $this->byName()));
        $vs = $this->versions();
        $ver = $vs && $vs->isRegistered((int) $layer->id) && ctype_digit((string) $r->input('version')) ? $vs->find((int) $r->input('version')) : null;

        return response()->json(['result' => $res, 'parts' => $layer->parts()->get()
            ->map(function (Layer $l) use ($ver) {
                $j = $this->layerJson($l, Auth::user(), $this->featuresFor($l));
                if ($ver) $j['features']['features'] = $this->versionFeatures($ver, $l);

                return $j;
            })->values()] + $this->overlapsOf($v['polygon'] ? ($v['parts']['polygon'] ?? null) : null, $v['polygon']['geometry'] ?? null,
                $ver ? $this->postedPlotId($res, $v) : ($res['plot_id'] ?? null), $v['polygon']['values'] ?? []));
    }

    /**
     * A plot saved in a version and posted to DEFAULT by the automatic post (2026-12-01, Overlap Report): its DEFAULT
     * row, found by its shape (the post does not hand the new id back), so the report card can keep a report for it.
     * Null when the post was held (a conflict) or failed: the plot is still only in the version.
     */
    protected function postedPlotId(array $res, array $v): ?int
    {
        $ap = $res['auto_post'] ?? null;
        if (! $v['polygon'] || ! $ap || empty($ap['posted']) || ! empty($ap['held']) || ! empty($ap['error']) || ! Feature::bboxInstalled()) return null;
        $g = $v['polygon']['geometry'];
        $box = Feature::bboxOf($g);
        if (! $box) return null;
        $e = 0.0000001;
        $ring = $g['coordinates'][0] ?? [];
        $same = function ($f) use ($ring, $e) {
            $r = ((array) $f->geometry)['coordinates'][0] ?? [];
            if (count($r) !== count($ring)) return false;
            foreach ($ring as $i => $c) if (abs($c[0] - $r[$i][0]) > $e || abs($c[1] - $r[$i][1]) > $e) return false;

            return true;
        };
        $hit = Feature::where('survey_feature_layer_id', $v['parts']['polygon']->id)
            ->whereBetween('bbox_w', [$box[0] - $e, $box[0] + $e])->whereBetween('bbox_s', [$box[1] - $e, $box[1] + $e])
            ->whereBetween('bbox_e', [$box[2] - $e, $box[2] + $e])->whereBetween('bbox_n', [$box[3] - $e, $box[3] + $e])
            ->orderByDesc('id')->get(['id', 'geometry'])->first($same);

        return $hit ? (int) $hit->id : null;
    }

    /** Change a shape's attribute values (and, when sent, its geometry). */
    public function updateFeature(Request $r, Feature $feature)
    {
        $layer = $feature->layer()->firstOrFail();
        $this->abortUnlessVisible($layer);
        $this->abortIfVersioned($layer);
        $this->abortUnlessPrivilege($layer, 'update');
        $this->abortUnlessMine($feature, $layer);
        $this->abortUnlessAgency($feature, $layer);
        $values = $this->tracked($layer, $this->validatedValues($r, $layer, (array) $feature->attribute_values), (array) $feature->attribute_values);
        if (self::hasAgency($layer)) $values['Agency'] = ((array) $feature->attribute_values)['Agency'] ?? $this->agencyHere();   // kept as drawn
        $values = app(\App\Services\Survey\PlotAllottees::class)->withAllottees($layer, $values);   // CR 02122026 item 3
        $before = $feature->attribute_values;
        // A point of a plotting / e-Charting layer moved (2026-11-29): its copies, lines and plots follow.
        $fabric = $r->has('geometry') ? app(\App\Services\Survey\PlotFabricEdits::class)->partsOf($feature) : null;
        if ($fabric) {
            $g = $this->validatedGeometry($r, $layer);
            $at = fn ($c) => round((float) ($c[0] ?? 0), 7) . ',' . round((float) ($c[1] ?? 0), 7);
            if ($at($g['coordinates'] ?? []) !== $at(((array) $feature->geometry)['coordinates'] ?? [])) $this->abortIfSharedCorner($feature, $fabric);
            $this->quietly(fn () => app(\App\Services\Survey\PlotFabricEdits::class)->move($feature, $g, $values));
        } else {
            $g = $r->has('geometry') ? $this->validatedGeometry($r, $layer) : null;
            $values = $this->measured($layer, $g, $values, $r);   // a new shape: worked out again; values only: kept
            if ($g) $feature->geometry = $g;
            $feature->attribute_values = $values;
            $this->quietly(fn () => $feature->save());
        }
        Log::info('Survey layer feature changed', ['feature' => $feature->id, 'by' => Auth::id(), 'before' => $before, 'after' => $values]);

        return response()->json(['feature' => $this->featureJson($feature->fresh(), $layer)] + ($fabric ? ['parts' => $this->fabricPartsJson($fabric)] : []));
    }

    /**
     * Edit Sketch on a plot (user, 2026-11-30): its corners moved, never added. Each corner's point
     * moves as Move Point does (PlotFabricEdits::move), so its copies, lines and the neighbouring plots follow.
     * Delete Vertex (Change Request 02122026 item 5): `deletes` lists corners (as they were) to remove; each goes as
     * a point delete does (PlotFabricEdits::delete: the two lines there become one, refused below three corners).
     */
    public function reshapePlot(Request $r, Feature $feature)
    {
        $layer = $feature->layer()->firstOrFail();
        $this->abortUnlessVisible($layer);
        $this->abortIfVersioned($layer);
        $this->abortUnlessPrivilege($layer, 'update');
        $this->abortUnlessMine($feature, $layer);
        $fabric = app(\App\Services\Survey\PlotFabricEdits::class);
        $parts = $fabric->plotPartsOf($feature);
        abort_unless($parts, 422, 'Edit Sketch saves corner moves of a plot only.');
        $this->abortUnlessPrivilege($parts['points'], 'update');
        $data = $r->validate([
            'moves'        => 'nullable|array|max:500',
            'deletes'      => 'nullable|array|max:500',
            'deletes.*'    => 'required|array|size:2',
            'deletes.*.*'  => 'required|numeric',
            'moves.*.from' => 'required|array|size:2',
            'moves.*.to'   => 'required|array|size:2',
            'moves.*.from.*' => 'required|numeric',
            'moves.*.to.*'   => 'required|numeric',
            'moves.*.x'    => 'nullable|numeric',
            'moves.*.y'    => 'nullable|numeric',
        ]);
        $place = fn ($c) => round((float) $c[0], 7) . ',' . round((float) $c[1], 7);
        $corners = array_map($place, (array) (((array) $feature->geometry)['coordinates'][0] ?? []));
        $points = Feature::where('survey_feature_layer_id', $parts['points']->id)->get()
            ->filter(fn ($p) => (int) (((array) $p->attribute_values)['PlotID'] ?? 0) === (int) $feature->id)
            ->keyBy(fn ($p) => $place(((array) $p->geometry)['coordinates'] ?? [0, 0]));
        $data['moves'] = $data['moves'] ?? [];
        $data['deletes'] = $data['deletes'] ?? [];
        if (! $data['moves'] && ! $data['deletes']) {
            throw ValidationException::withMessages(['moves' => 'Nothing changed in the sketch.']);
        }
        $deletes = [];
        foreach ($data['deletes'] as $d) {
            $key = $place($d);
            $pt = in_array($key, $corners, true) ? $points->get($key) : null;
            if (! $pt) {
                throw ValidationException::withMessages(['deletes' => 'A corner deleted is not a corner of this plot any more: reload the map and try again.']);
            }
            $this->abortIfSharedCorner($pt, $parts);
            $deletes[$key] = $pt;
        }
        if (count($corners) - 1 - count($deletes) < 3) {
            throw ValidationException::withMessages(['deletes' => 'A plot keeps at least three corners: delete the plot instead.']);
        }
        $from = array_map(fn ($m) => $place($m['from']), $data['moves']);
        $moves = [];
        foreach ($data['moves'] as $i => $m) {
            if (! in_array($from[$i], $corners, true)) {
                throw ValidationException::withMessages(['moves' => 'A corner moved is not a corner of this plot any more: reload the map and try again.']);
            }
            if (in_array($place($m['to']), $from, true) && $place($m['to']) !== $from[$i]) {
                throw ValidationException::withMessages(['moves' => 'A corner cannot be moved onto another corner of the plot.']);
            }
            $pt = $points->get($from[$i]);
            if (! $pt) {
                throw ValidationException::withMessages(['moves' => 'Corner ' . ($i + 1) . ' has no corner point in ' . $parts['points']->name . '.']);
            }
            if ($place($m['to']) !== $from[$i]) $this->abortIfSharedCorner($pt, $parts);
            $moves[] = [$pt, $m];
        }
        $this->quietly(fn () => DB::connection('sqlsrv')->transaction(function () use ($moves, $deletes, $fabric, $parts) {
            foreach ($deletes as $pt) {
                $fabric->delete($pt->fresh());
            }
            foreach ($moves as [$pt, $m]) {
                $values = array_merge((array) $pt->attribute_values, array_filter(['x' => $m['x'] ?? null, 'y' => $m['y'] ?? null], fn ($v) => $v !== null));
                $fabric->move($pt, ['type' => 'Point', 'coordinates' => [(float) $m['to'][0], (float) $m['to'][1]]], $this->tracked($parts['points'], $values, (array) $pt->attribute_values));
            }
        }));
        Log::info('Plot reshaped (Edit Sketch)', ['plot' => $feature->id, 'by' => Auth::id(), 'moves' => array_map(fn ($x) => ['point' => $x[0]->id, 'from' => $x[1]['from'], 'to' => $x[1]['to']], $moves),
            'deleted_points' => array_values(array_map(fn ($p) => $p->id, $deletes))]);

        $fresh = $feature->fresh();

        return response()->json(['feature' => $this->featureJson($fresh, $layer), 'parts' => $this->fabricPartsJson($parts)]
            + $this->overlapsOf($layer, (array) $fresh->geometry, (int) $fresh->id, (array) $fresh->attribute_values));
    }

    /**
     * Overlap Report (user, 2026-12-01): a plot saved over another plot opens the report card on the map by itself.
     * Sent as 'overlaps' only when there is one with a different plot (not the same file, not the same shape). KLAES only;
     * a failed check never stops the save.
     */
    protected function overlapsOf(?Layer $layer, ?array $geometry, $plotId, array $values): array
    {
        if ($this->portal() || ! $layer || ! $geometry || ! \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plot_overlap_reports')) return [];
        try {
            $r = app(\App\Services\Survey\PlotOverlaps::class)->check($geometry, (int) $layer->id, $plotId ? (int) $plotId : null, $values);
        } catch (\Throwable $e) {
            Log::warning('Plot overlap check failed', ['layer' => $layer->id, 'plot' => $plotId, 'error' => $e->getMessage()]);

            return [];
        }
        if (! $r['alert']) return [];
        $r['plot']['id'] = $plotId ? (int) $plotId : null;

        return ['overlaps' => $r];
    }

    /**
     * Field Calculator / Calculate Geometry (attribute table, phase 3, 2026-11-27): several features' values at once.
     * Only the fields sent change; each is checked against its type, length and domain as a single edit is.
     */
    public function bulkFeatures(Request $r, Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_if($layer->isPlotting(), 422, 'Calculate in its Points, Lines or Polygon layer.');
        $this->abortIfVersioned($layer);
        $this->abortUnlessPrivilege($layer, 'update');
        $updates = $this->bulkInput($r);
        $rows = Feature::where('survey_feature_layer_id', $layer->id)->whereIn('id', array_map(fn ($u) => (int) $u['fid'], $updates))->get()->keyBy('id');
        // Site Plan_Sketch: only this map's agency's shapes (2026-12-04).
        if (($ag = $this->agencyHere()) && self::hasAgency($layer)) $rows = $rows->filter(fn ($f) => (((array) $f->attribute_values)['Agency'] ?? $ag) === $ag);
        $out = [];
        DB::connection('sqlsrv')->transaction(function () use ($updates, $rows, $layer, &$out) {
            foreach ($updates as $u) {
                $f = $rows[(int) $u['fid']] ?? null;
                if (! $f) throw ValidationException::withMessages(['feature' => "Feature {$u['fid']} is not in {$layer->name}."]);
                if (! $this->isMine($f, $layer)) throw ValidationException::withMessages(['feature' => "Feature {$u['fid']}: Only the person who drew this shape or a Super Admin can change it."]);
                $old = (array) ($f->attribute_values ?: []);
                $f->attribute_values = $this->tracked($layer, $this->checkedValues($layer, (array) $u['values'], $old), $old);
                $this->quietly(fn () => $f->save());
                $out[] = $this->featureJson($f, $layer);
            }
        });
        Log::info('Survey layer features calculated', ['layer' => $layer->id, 'count' => count($out), 'fields' => array_keys((array) ($updates[0]['values'] ?? [])), 'by' => Auth::id()]);

        return response()->json(['features' => $out]);
    }

    /**
     * Attribute table > column > Delete Field (phase 3): the field leaves the layer; its values stay in the records, as
     * when a field is removed in Properties > Fields. The plotting layers' own fields, the subtype field and the editor
     * tracking fields (while tracking is on) cannot go.
     */
    public function deleteField(Layer $layer, string $field)
    {
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can delete its fields.');
        abort_if($layer->isPlotting(), 422, 'Delete the field in its Points, Lines or Polygon layer.');
        $fields = (array) ($layer->fields ?: []);
        $i = collect($fields)->search(fn ($f) => strcasecmp($f['name'], $field) === 0);
        if ($i === false) throw ValidationException::withMessages(['field' => "{$layer->name} has no field {$field}."]);
        $name = $fields[$i]['name'];
        // The plotting layer's own fields and the default fields set in Configurable Entries are locked (2026-11-27).
        $locked = $layer->plotting_role ? app(\App\Services\Survey\PlottingFieldDefaults::class)->lockedNames($layer->plotting_role) : [];
        if (in_array($name, $locked, true)) throw ValidationException::withMessages(['field' => "{$name} is one of the plotting layer's default fields (set in Configurable Entries): it cannot be deleted here."]);
        if ((((array) ($layer->subtypes ?: []))['field'] ?? null) === $name) throw ValidationException::withMessages(['field' => "{$name} holds the subtypes: remove the subtypes first."]);
        if ($this->manage()?->tracking((int) $layer->id) && in_array($name, array_column(\App\Services\Survey\Gdb\LayerManage::TRACKING_FIELDS, 'name'), true)) {
            throw ValidationException::withMessages(['field' => "{$name} is an editor tracking field: disable editor tracking first."]);
        }
        array_splice($fields, $i, 1);
        $layer->fields = array_values($fields);
        $this->quietly(fn () => $layer->save());
        Log::info('Survey feature layer field deleted', ['layer' => $layer->id, 'field' => $name, 'by' => Auth::id()]);

        return response()->json(['layer' => $this->layerJson($layer->fresh(), Auth::user(), $this->featuresFor($layer))]);
    }

    protected function bulkInput(Request $r): array
    {
        $r->validate(['updates' => 'required|array|min:1|max:2000', 'updates.*.fid' => 'required|integer', 'updates.*.values' => 'present|array']);

        return array_values((array) $r->input('updates'));
    }

    /** The old values with only the fields sent changed, each checked (pictures cannot be calculated). */
    protected function checkedValues(Layer $layer, array $in, array $old): array
    {
        $out = $old;
        $errors = [];
        $fields = collect($this->effectiveFields($layer, $in + $old, false))->keyBy('name');
        foreach ($in as $name => $raw) {
            $f = $fields[$name] ?? null;
            if (! $f) { $errors["values.$name"] = "$name is not a field of {$layer->name}."; continue; }
            if ($f['type'] === 'image') { $errors["values.$name"] = "$name is a picture field: it cannot be calculated."; continue; }
            [$val, $err] = $this->plotting->value($f, $raw);
            if ($err) $errors["values.$name"] = $err;
            else $out[$name] = $val;
        }
        if ($errors) throw ValidationException::withMessages($errors);

        return $out;
    }

    public function destroyFeature(Feature $feature)
    {
        $layer = $feature->layer()->firstOrFail();
        $this->abortUnlessVisible($layer);
        $this->abortIfVersioned($layer);
        $this->abortUnlessPrivilege($layer, 'delete');
        abort_unless($this->isMine($feature, $layer), 403, 'Only the person who drew this shape or a Super Admin can delete it.');
        $this->abortUnlessAgency($feature, $layer);
        // A corner of a plotting / e-Charting layer (2026-11-29): it leaves every plot that has it; the two lines there
        // become one; refused below three corners.
        $edits = app(\App\Services\Survey\PlotFabricEdits::class);
        $fabric = $edits->partsOf($feature);
        // A plot (2026-11-29): its own corner points and lines go with it.
        $plotParts = $fabric ? null : $edits->plotPartsOf($feature);
        $gone = null;
        if ($fabric) $this->quietly(fn () => $edits->delete($feature));
        elseif ($plotParts) { $gone = $this->quietly(fn () => $edits->deletePlot($feature)); $fabric = $plotParts; }
        else $this->quietly(fn () => $feature->delete());
        Log::info('Survey layer feature deleted (soft)', ['feature' => $feature->id, 'layer' => $layer->id, 'by' => Auth::id()]);

        return response()->json(['ok' => true] + ($fabric ? ['parts' => $this->fabricPartsJson($fabric)] : []) + ($gone ? ['with' => $gone] : []));
    }

    /** A plotting layer's Points, Lines and Polygon with their shapes, for the map to redraw after a point changed. */
    protected function fabricPartsJson(array $parts): array
    {
        return array_values(array_map(fn (Layer $l) => $this->layerJson($l, Auth::user(), $this->featuresFor($l)), $parts));
    }

    /** An image attribute's file. */
    public function attachment(Feature $feature, string $field)
    {
        $this->abortUnlessVisible($feature->layer()->firstOrFail());
        $path = ((array) $feature->attribute_values)[$field] ?? null;
        abort_unless(is_string($path) && str_starts_with($path, 'app/survey/feature-attachments/') && Storage::disk(Plan::DISK)->exists($path), 404);

        return Storage::disk(Plan::DISK)->response($path, basename($path), ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /* ----------------------------------------------------------------- checks */

    protected function validatedLayer(Request $r, ?Layer $layer = null): array
    {
        $types = array_keys(Layer::FIELD_TYPES);
        $data = $r->validate([
            'name'            => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'alias'           => 'nullable|string|max:120',
            'geometry_type'   => ['required', Rule::in(array_merge(array_keys(Layer::GEOMETRY_TYPES), [Layer::PLOTTING, Layer::CHARTING, Layer::TABLE], Layer::TEMPLATE_KINDS))],
            'color'           => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'made_by'         => ['nullable', Rule::in([Layer::BUFFER])],   // a polygon layer made by the Buffer tool (2026-11-30)
            'fields'          => 'present|array|max:60',
            'fields.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'fields.*.alias'  => 'nullable|string|max:60',
            'fields.*.type'   => ['required', Rule::in($types)],
            'fields.*.length' => 'nullable|integer|min:1|max:4000',
            'fields.*.domain' => 'nullable|array',
            'fields.*.default' => 'nullable|max:400',
            'fields.*.domain.name' => 'nullable|string|max:120',
            'fields.*.domain.kind' => 'nullable|string|max:20',
            'fields.*.domain.source' => 'nullable|string|max:30',
            'fields.*.domain.id' => 'nullable|integer',
            'fields.*.domain.values' => 'nullable|array|max:5000',
            'fields.*.domain.values.*' => 'nullable|string|max:400',
            // Subtypes, as in ArcGIS (2026-11-23): checked in cleanSubtypes().
            'subtypes'        => 'nullable|array',
            // Save to › KLAES server: layer inside a Geodatabase (user, 2026-11-24), optionally in a feature dataset.
            'geodatabase'     => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'feature_dataset' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            // A plotting layer: the attribute table of each of its three layers (points, lines, polygon).
            'parts_fields'            => 'nullable|array',
            'parts_fields.*'          => 'array|max:60',
            'parts_fields.*.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'parts_fields.*.*.alias'  => 'nullable|string|max:60',
            'parts_fields.*.*.type'   => ['required', Rule::in($types)],
            'parts_fields.*.*.length' => 'nullable|integer|min:1|max:4000',
            'parts_fields.*.*.domain' => 'nullable|array',
            'parts_fields.*.*.default' => 'nullable|max:400',
            'parts_fields.*.*.domain.name' => 'nullable|string|max:120',
            'parts_fields.*.*.domain.kind' => 'nullable|string|max:20',
            'parts_fields.*.*.domain.source' => 'nullable|string|max:30',
            'parts_fields.*.*.domain.id' => 'nullable|integer',
            'parts_fields.*.*.domain.values' => 'nullable|array|max:5000',
            'parts_fields.*.*.domain.values.*' => 'nullable|string|max:400',
        ], [
            'parts_fields.*.*.name.regex' => 'A field name starts with a letter and has letters, numbers or _ only (no spaces).',
            'parts_fields.*.*.name.required' => 'Every field needs a name.',
            'name.regex'          => 'The layer name starts with a letter and has letters, numbers, spaces, _ or - only.',
            'fields.*.name.regex' => 'A field name starts with a letter and has letters, numbers or _ only (no spaces).',
            'fields.*.name.required' => 'Every field needs a name.',
            'geometry_type.in'    => 'Choose Point, Line, Polygon, Plotting layer, e-Charting layer, Charting layer (Physical Planning), Building layer (KADCA) or Table.',
            'geodatabase.regex'   => 'The Geodatabase name starts with a letter and has letters, numbers, spaces, _ or - only.',
            'feature_dataset.regex' => 'A feature dataset name starts with a letter and has letters, numbers or _ only (no spaces).',
        ]);
        // The geodatabase on the KLAES server it goes into (a new layer only); spelled as the first layer in it was.
        $place = [];
        if (! $layer && Layer::geodatabaseInstalled() && trim((string) ($data['geodatabase'] ?? '')) !== '') {
            $gdb = trim(preg_replace('/\s+/', ' ', $data['geodatabase']));
            $fd = trim((string) ($data['feature_dataset'] ?? '')) ?: null;
            $same = fn ($col, $v) => $this->visible(Layer::query())->whereRaw("LOWER($col) = ?", [mb_strtolower($v)])->value($col);
            $gdb = $same('geodatabase', $gdb) ?: $gdb;
            if ($fd) $fd = $this->visible(Layer::query())->where('geodatabase', $gdb)->whereRaw('LOWER(feature_dataset) = ?', [mb_strtolower($fd)])->value('feature_dataset') ?: $fd;
            $place = ['geodatabase' => $gdb, 'feature_dataset' => $fd];
        } elseif (! $layer && trim((string) ($data['feature_dataset'] ?? '')) !== '') {
            throw ValidationException::withMessages(['feature_dataset' => 'A feature dataset is inside a geodatabase: choose the geodatabase too.']);
        }
        // A new layer made on a department's map goes into that department's dataset of the KLAES geodatabase (Change
        // Request 02122026 items 8-9), unless another place was chosen; a department's dataset takes its own staff only.
        if (! $layer && ! $this->portal() && Layer::geodatabaseInstalled()) {
            $area = \App\Services\Survey\GisAreas::fromRequest($r);
            if (! $place && $area) $place = ['geodatabase' => \App\Services\Survey\GisAreas::GEODATABASE, 'feature_dataset' => \App\Services\Survey\GisAreas::datasetFor($area)];
            $in = $place ? \App\Services\Survey\GisAreas::areaOf($place['geodatabase'] ?? null, $place['feature_dataset'] ?? null) : null;
            if ($in && ! \App\Services\Survey\GisAreas::canUse(Auth::user(), $in)) {
                throw ValidationException::withMessages(['feature_dataset' => 'The ' . \App\Services\Survey\GisAreas::AREAS[$in]['label'] . ' dataset takes that department\'s layers only.']);
            }
        }
        // A plotting layer's own layers keep their name and type; their default fields are checked in cleanFields().
        if ($layer && $layer->plotting_role) {
            $data['name'] = $layer->name;
            $data['geometry_type'] = $layer->geometry_type;
        }
        $kinds = Layer::KINDS;
        if ($layer && ! $layer->isPlotting() && in_array($data['geometry_type'], $kinds, true)) {
            throw ValidationException::withMessages(['geometry_type' => 'A layer cannot become a plotting layer.']);
        }
        // e-Charting (Kunle, 2026-11-28): one general layer for the departments, KLAES staff only; greyed out on the portal.
        if (! $layer && $data['geometry_type'] === Layer::CHARTING) {
            if ($this->portal()) throw ValidationException::withMessages(['geometry_type' => 'e-Charting is done in KLAES only.']);
            if (! \App\Services\Survey\PlottingFieldDefaults::kindsInstalled()) throw ValidationException::withMessages(['geometry_type' => 'e-Charting layers are not installed yet.']);
        }
        // Charting layer (Physical Planning) (2026-11-29): a polygon layer with its own field template, KLAES only.
        // Building layer (KADCA) (2026-11-29): the same, with the PlotID of the plot each outline sits in.
        $tkName = fn ($k) => $k === Layer::BUILDING ? 'Building layer (KADCA)' : 'Site Plan (Sketch) layer';   // PP does not chart (Kunle, 2026-12-04)
        $tk = $layer ? $layer->templateKind() : (in_array($data['geometry_type'], Layer::TEMPLATE_KINDS, true) ? $data['geometry_type'] : null);
        if (! $layer && $tk) {
            if ($this->portal()) throw ValidationException::withMessages(['geometry_type' => 'A ' . $tkName($tk) . ' is made in KLAES only.']);
            if (! $this->planningFields($tk)) throw ValidationException::withMessages(['geometry_type' => $tkName($tk) . 's are not installed yet.']);
        }
        if ($layer && in_array($data['geometry_type'], Layer::TEMPLATE_KINDS, true) && $data['geometry_type'] !== $tk) {
            throw ValidationException::withMessages(['geometry_type' => 'A layer cannot become a ' . $tkName($data['geometry_type']) . '.']);
        }
        if ($tk) $data['geometry_type'] = 'polygon';
        // A table stays a table, and a feature class never becomes one (New > Table makes them).
        if ($layer && ($layer->isTable() !== ($data['geometry_type'] === Layer::TABLE))) {
            throw ValidationException::withMessages(['geometry_type' => $layer->isTable() ? 'A table stays a table.' : 'A feature class cannot become a table.']);
        }
        if ($layer ? $layer->isPlotting() : in_array($data['geometry_type'], $kinds, true)) {
            // A plotting (or e-Charting) layer has no fields of its own: its Points, Lines and Polygon layers do.
            $data['geometry_type'] = $layer ? $layer->geometry_type : $data['geometry_type'];
            $data['fields'] = [];
            if (mb_strlen(trim($data['name'])) > 52) throw ValidationException::withMessages(['name' => 'A plotting layer name has at most 52 characters.']);
        }
        $name = trim(preg_replace('/\s+/', ' ', $data['name']));
        $taken = $this->sameOwner(Layer::query())->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($layer, fn ($q) => $q->whereKeyNot($layer->id))->exists();
        if ($taken) throw ValidationException::withMessages(['name' => "There is already a layer called {$name}."]);
        if (in_array($data['geometry_type'], $kinds, true)) {
            // Its three layers are called "<name> Points", "<name> Lines" and "<name> Polygon".
            $own = $layer ? $layer->parts()->pluck('id')->all() : [];
            foreach (Layer::PLOTTING_ROLES as $def) {
                $n = $name . ' ' . $def['suffix'];
                if ($this->sameOwner(Layer::query())->whereRaw('LOWER(name) = ?', [mb_strtolower($n)])->whereNotIn('id', $own)->exists()) throw ValidationException::withMessages(['name' => "There is already a layer called {$n}."]);
            }
        }

        if ($this->portal()) {
            // The portal: no pictures; drop-downs from the safe KLAES lists only. Plotting layers too (user, 2026-11-23:
            // "should the portal get plotting layers? Yes ... their company and also KLAES staff"): each of the three tables checked.
            $tables = ['fields' => $data['fields']];
            foreach ((array) ($data['parts_fields'] ?? []) as $role => $list) $tables["parts_fields.$role"] = (array) $list;
            foreach ($tables as $key => $list) {
                foreach ($list as $i => $f) {
                    if ($f['type'] === 'image') throw ValidationException::withMessages(["$key.$i.type" => 'A picture (Image) field is not available here: choose another type.']);
                    $dm = $f['domain'] ?? null;
                    if (is_array($dm) && ($dm['kind'] ?? null) !== null && ! (($dm['kind'] ?? null) === 'table' && in_array($dm['source'] ?? '', FeatureDomainSources::PORTAL, true))) {
                        throw ValidationException::withMessages(["$key.$i.domain" => 'Choose one of the KLAES lists offered.']);
                    }
                }
            }
        }
        $fields = $this->cleanFields($data['fields'], 'fields', $tk ? 'polygon' : $layer?->plotting_role, (array) ($layer?->fields ?: []), $tk ?: ($layer?->plotting_role ? $layer->kind() : null));
        // A plotting layer: each of its three attribute tables (on create, a table not sent is its defaults; on change,
        // a table not sent stays as it is).
        $parts = null;
        if (in_array($data['geometry_type'], $kinds, true)) {
            $parts = [];
            // An e-Charting layer's Plan table too (Kunle: "if they want to add an attribute to that plan table, where will they see it?").
            $roles = array_keys(Layer::PLOTTING_ROLES);
            if ($data['geometry_type'] === Layer::CHARTING) array_unshift($roles, Layer::PLAN_ROLE);
            foreach ($roles as $role) {
                $given = $data['parts_fields'][$role] ?? null;
                if ($given !== null) $parts[$role] = $this->cleanFields($given, "parts_fields.$role", $role, (array) ($layer?->part($role)?->fields ?: []), $data['geometry_type']);
                elseif (! $layer) $parts[$role] = app(\App\Services\Survey\PlottingFieldDefaults::class)->forNewLayer($role, $data['geometry_type']);   // Configurable Entries (2026-11-27)
            }
        }

        $out = ['name' => $name, 'alias' => trim((string) ($data['alias'] ?? '')) ?: null, 'geometry_type' => $data['geometry_type'],
            'fields' => $fields, 'color' => $data['color'] ?? ($layer->color ?? '#7c3aed'), 'parts_fields' => $parts, 'place' => $place]
            + (! $layer && $tk ? ['layer_kind' => $tk] : [])
            + (! $layer && ! $tk && ($data['made_by'] ?? null) === Layer::BUFFER && $data['geometry_type'] === 'polygon' && Layer::layerKindInstalled() ? ['layer_kind' => Layer::BUFFER] : []);
        if (Layer::subtypesInstalled() && ! in_array($data['geometry_type'], $kinds, true) && ! $layer?->plotting_role) {
            $out['subtypes'] = $this->cleanSubtypes($r->input('subtypes'), $fields);
        }

        return $out;
    }

    /**
     * Subtypes, as in ArcGIS (user, 2026-11-23): an Integer field holds the subtype code; each subtype has a description
     * and, per field, its own default value and domain. The default subtype is the one a new shape starts with.
     * Returns null when the layer has none.
     */
    protected function cleanSubtypes($in, array $fields): ?array
    {
        if (! is_array($in) || trim((string) ($in['field'] ?? '')) === '') return null;
        $byName = [];
        foreach ($fields as $f) $byName[$f['name']] = $f;
        $field = (string) $in['field'];
        if (! isset($byName[$field]) || $byName[$field]['type'] !== 'integer') {
            throw ValidationException::withMessages(['subtypes.field' => 'The subtype field must be one of the layer\'s Integer fields.']);
        }
        if ($byName[$field]['domain'] ?? null) {
            throw ValidationException::withMessages(['subtypes.field' => "The subtype field ({$field}) cannot also have a domain: its values are the subtype codes."]);
        }
        $items = [];
        $seen = [];
        foreach (array_values((array) ($in['items'] ?? [])) as $i => $it) {
            $code = trim((string) ($it['code'] ?? ''));
            $desc = trim(preg_replace('/\s+/u', ' ', (string) ($it['description'] ?? '')));
            if ($code === '' && $desc === '') continue;
            if (! preg_match('/^-?\d{1,9}$/', $code)) throw ValidationException::withMessages(["subtypes.items.$i.code" => "Subtype code {$code}: a whole number."]);
            if ($desc === '') throw ValidationException::withMessages(["subtypes.items.$i.description" => "Subtype {$code}: give it a description."]);
            if (isset($seen[(int) $code])) throw ValidationException::withMessages(["subtypes.items.$i.code" => "Subtype code {$code} is used twice."]);
            $seen[(int) $code] = true;
            $defaults = [];
            $domains = [];
            foreach ($fields as $f) {
                $n = $f['name'];
                if ($n === $field || $f['type'] === 'image') continue;
                $dm = $it['domains'][$n] ?? null;
                if (is_array($dm) && ($dm['kind'] ?? null)) {
                    if ($this->portal() && ! (($dm['kind'] ?? null) === 'table' && in_array($dm['source'] ?? '', FeatureDomainSources::PORTAL, true))) {
                        throw ValidationException::withMessages(["subtypes.items.$i.domains.$n" => 'Choose one of the KLAES lists offered.']);
                    }
                    $clean = $this->cleanDomain($dm);
                    if ($clean) {
                        $this->checkDomainFitsType($clean, $f, "subtypes.items.$i.domains.$n");
                        $domains[$n] = $clean;
                    }
                }
                $dv = $it['defaults'][$n] ?? null;
                if ($dv !== null && $dv !== '') {
                    [$val, $err] = $this->plotting->value(['domain' => $domains[$n] ?? $f['domain'] ?? null] + $f, $dv);
                    if ($err) throw ValidationException::withMessages(["subtypes.items.$i.defaults.$n" => "Subtype {$desc}: {$err}"]);
                    $defaults[$n] = $val;
                }
            }
            $items[] = ['code' => (int) $code, 'description' => mb_substr($desc, 0, 120), 'defaults' => $defaults, 'domains' => $domains];
            if (count($items) > 255) throw ValidationException::withMessages(['subtypes.items' => 'At most 255 subtypes.']);
        }
        if (! $items) throw ValidationException::withMessages(['subtypes.items' => 'Add at least one subtype (code and description), or set the subtype field to None.']);
        $default = (int) ($in['default'] ?? $items[0]['code']);
        if (! isset($seen[$default])) $default = $items[0]['code'];

        return ['field' => $field, 'default' => $default, 'items' => $items];
    }

    /**
     * An attribute table definition, tidied: each name once, alias defaulting to the name, length within the type's
     * limit. For a plotting layer's Points / Lines / Polygon, the fields the plotting fills in must stay, with their type.
     */
    private function cleanFields(array $list, string $key, ?string $role, array $current = [], ?string $kind = null): array
    {
        $fields = [];
        $seen = [];
        foreach (array_values($list) as $i => $f) {
            $k = mb_strtolower($f['name']);
            if (isset($seen[$k])) throw ValidationException::withMessages(["$key.$i.name" => "The field name {$f['name']} is used twice."]);
            $seen[$k] = $f;
            $len = Layer::FIELD_TYPES[$f['type']]['length'];
            $domain = $this->cleanDomain($f['domain'] ?? null);
            if ($domain) $this->checkDomainFitsType($domain, $f, "$key.$i.domain");
            $field = [
                'name' => $f['name'],
                'alias' => trim((string) ($f['alias'] ?? '')) ?: $f['name'],
                'type' => $f['type'],
                'length' => $len ? max(1, min($len[1], (int) ($f['length'] ?? $len[0]) ?: $len[0])) : null,
                'domain' => $domain,
            ];
            // Default Value (Kunle, 2026-11-23): filled in on every new shape; checked like a value (type, length, domain).
            $dv = $f['default'] ?? null;
            if (is_array($dv)) throw ValidationException::withMessages(["$key.$i.default" => "{$field['alias']}: the default value is one value."]);
            if ($dv !== null && $dv !== '' && $f['type'] !== 'image') {
                [$val, $err] = $this->plotting->value($field, $dv);
                if ($err) throw ValidationException::withMessages(["$key.$i.default" => "Default value · $err"]);
                if ($val !== null) $field['default'] = $val;
            }
            $fields[] = $field;
        }
        // A plotting layer's part (2026-11-27): the fields the plotting fills in and the default fields set in Configurable
        // Entries are locked: they are put back as configured whatever was sent; the person's own fields follow.
        if ($role) {
            return app(\App\Services\Survey\PlottingFieldDefaults::class)->enforce($role, $fields, $current, $kind);
        }

        return $fields;
    }

    /**
     * A drop-down must suit its field: a KLAES list needs a Text field; a number field takes a domain of numbers only;
     * a date, Yes / No or image field takes none.
     */
    protected function checkDomainFitsType(array $domain, array $f, string $key): void
    {
        $label = ($f['alias'] ?? '') ?: $f['name'];
        if (in_array($f['type'], ['date', 'boolean', 'image'], true)) {
            throw ValidationException::withMessages([$key => "$label: a " . Layer::FIELD_TYPES[$f['type']]['label'] . ' field cannot have a drop-down.']);
        }
        if ($domain['kind'] === 'table' && $f['type'] !== 'text') {
            throw ValidationException::withMessages([$key => "$label: a list from KLAES ({$domain['name']}) needs a Text field."]);
        }
        if (in_array($f['type'], ['integer', 'decimal'], true)) {
            foreach (FeatureDomainSources::valuesFor($domain) as $v) {
                if (! is_numeric(str_replace(',', '', (string) $v))) {
                    throw ValidationException::withMessages([$key => "$label: {$domain['name']} has values that are not numbers (e.g. {$v}), so the field must be Text."]);
                }
            }
        }
    }

    protected function cleanDomain($domain): ?array
    {
        if (! is_array($domain)) return null;
        $name = trim((string) ($domain['name'] ?? ''));
        // A domain saved on the maps (Domains tool): kept as a link, so a change to it reaches every field.
        if (($domain['kind'] ?? null) === 'saved') {
            $d = \App\Models\Survey\SurveyFeatureDomain::installed() ? \App\Models\Survey\SurveyFeatureDomain::find((int) ($domain['id'] ?? 0)) : null;
            if (! $d) throw ValidationException::withMessages(['domain' => 'That domain no longer exists: choose another.']);

            return ['name' => $d->name, 'kind' => 'saved', 'id' => $d->id];
        }
        // A list already in KLAES: kept as a link to its table, read each time (FeatureDomainSources).
        if (($domain['kind'] ?? null) === 'table') {
            $source = (string) ($domain['source'] ?? '');
            if (! FeatureDomainSources::exists($source)) throw ValidationException::withMessages(['domain' => 'Choose one of the lists in KLAES.']);

            return ['name' => mb_substr($name ?: FeatureDomainSources::label($source), 0, 120), 'kind' => 'table', 'source' => $source];
        }
        $values = $domain['values'] ?? [];
        if (is_string($values)) $values = preg_split('/\r\n|\r|\n/', $values) ?: [];
        $clean = [];
        $seen = [];
        foreach (array_values($values) as $value) {
            $value = trim(is_string($value) ? $value : (string) $value);
            if ($value === '') continue;
            $key = mb_strtolower($value);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $clean[] = mb_substr($value, 0, 400);
            if (count($clean) >= 5000) break;
        }
        if ($name === '' && ! $clean) return null;
        if (! $clean) throw ValidationException::withMessages(['domain' => 'A domain or subtype needs at least one value.']);

        return ['name' => $name ?: 'Drop-down values', 'kind' => 'coded', 'values' => $clean];
    }

    protected function validatedGeometry(Request $r, Layer $layer): array
    {
        if ($layer->isTable()) return Layer::EMPTY_GEOMETRY;   // a table's row has no shape
        $g = $this->plotting->geometry($r->input('geometry'), $layer->geometry_type);
        if (! $g) throw ValidationException::withMessages(['geometry' => 'The shape is not a ' . strtolower(Layer::GEOMETRY_TYPES[$layer->geometry_type] ?? 'shape') . '.']);

        return $g;
    }

    /** Each field's value checked against its type and length; a blank stays blank. Images are stored on disk. */
    protected function validatedValues(Request $r, Layer $layer, array $old): array
    {
        $in = $r->input('values', []);
        if (is_string($in)) $in = json_decode($in, true) ?: [];
        $out = [];
        $errors = [];
        foreach ($this->effectiveFields($layer, $in, ! $old) as $f) {
            $name = $f['name'];
            $label = $f['alias'] ?: $name;
            if ($f['type'] === 'image') {
                $file = $r->file('files.' . $name);
                if ($file) {
                    $ext = strtolower($file->getClientOriginalExtension());
                    if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || $file->getSize() > 10 * 1024 * 1024 || ! str_starts_with((string) $file->getMimeType(), 'image/')) {
                        $errors["values.$name"] = "$label: a JPG, PNG or WEBP picture of at most 10 MB.";
                        continue;
                    }
                    $out[$name] = Storage::disk(Plan::DISK)->putFileAs('app/survey/feature-attachments/' . now()->format('Y/m'), $file, Str::uuid() . '.' . $ext);
                } elseif (! empty($in[$name . '__clear'])) {
                    $out[$name] = null;
                } else {
                    $out[$name] = $old[$name] ?? null;
                }
                continue;
            }
            // A Plot Fabric key (2026-11-28) is filled by KLAES: whatever is sent, it keeps what it had.
            if (! empty($f['key'])) { $out[$name] = $old[$name] ?? null; continue; }
            [$val, $err] = $this->plotting->value($f, $in[$name] ?? null);
            if ($err) $errors["values.$name"] = $err;
            else $out[$name] = $val;
        }
        if ($errors) throw ValidationException::withMessages($errors);
        // A new shape: a blank field takes its subtype's default value.
        if (! $old && ($st = $this->subtypeOf($layer, $in))) {
            $sf = ((array) $layer->subtypes)['field'] ?? null;
            if ($sf && array_key_exists($sf, $out) && ($out[$sf] === null || $out[$sf] === '')) $out[$sf] = (int) $st['code'];
            foreach ($st['defaults'] ?? [] as $n => $v) {
                if (array_key_exists($n, $out) && ($out[$n] === null || $out[$n] === '')) $out[$n] = $v;
            }
        }
        // Then each field's own Default Value.
        if (! $old) {
            foreach ((array) $layer->fields as $f) {
                $n = $f['name'];
                if (array_key_exists('default', $f) && $f['default'] !== null && array_key_exists($n, $out) && ($out[$n] === null || $out[$n] === '')) $out[$n] = $f['default'];
            }
        }

        return $out;
    }

    /** The subtype a shape's values pick (its code in the subtype field), else the layer's default subtype. */
    protected function subtypeOf(Layer $layer, array $in): ?array
    {
        $st = Layer::subtypesInstalled() ? (array) ($layer->subtypes ?: []) : [];
        if (empty($st['field'])) return null;
        $code = $in[$st['field']] ?? null;
        $code = ($code === null || $code === '') ? $st['default'] : (int) $code;
        foreach ($st['items'] as $it) if ((int) $it['code'] === (int) $code) return $it;

        return null;
    }

    /**
     * The fields as they apply to a shape: the subtype field takes the subtype codes as its drop-down, and each other
     * field the domain its subtype gives it (else its own).
     */
    protected function effectiveFields(Layer $layer, array $in, bool $isNew): array
    {
        $fields = (array) $layer->fields;
        $st = Layer::subtypesInstalled() ? (array) ($layer->subtypes ?: []) : [];
        if (empty($st['field'])) return $fields;
        $sub = $this->subtypeOf($layer, $in);

        return array_map(function ($f) use ($st, $sub) {
            if ($f['name'] === $st['field']) {
                $f['domain'] = ['name' => 'Subtypes', 'kind' => 'coded', 'values' => array_map(fn ($it) => (string) $it['code'], $st['items'])];
            } elseif ($sub && ! empty($sub['domains'][$f['name']])) {
                $f['domain'] = $sub['domains'][$f['name']];
            }

            return $f;
        }, $fields);
    }

    /* ----------------------------------------------------------------- JSON */

    protected function layerJson(Layer $l, $u, $features): array
    {
        return [
            'portal' => ($l->portal_account_id ?? null) ? true : false,
            'id' => $l->id, 'name' => $l->name, 'alias' => $l->alias, 'geometry_type' => $l->geometry_type, 'color' => $l->color,
            'parent_id' => $l->parent_id, 'plotting_role' => $l->plotting_role,
            'layer_kind' => $l->templateKind(),   // 'planning': Charting layer (Physical Planning)
            // Preliminary / Final e-Charting (Change Request 02122026 items 6-7): the charting desks' map shows one stage.
            'charting_stage' => $l->geometry_type === 'charting' ? $l->chartingStage() : null,
            'is_buffer' => $l->isBuffer(),   // made by the Buffer tool: listed under My saved buffers (2026-11-30)
            'gis_plots' => Layer::layerKindInstalled() && ($l->layer_kind ?? null) === Layer::GIS_PLOTS,   // the Kano GIS plots' own layer (2026-11-30)
            // Read by area (2026-11-29): no shapes here; the map asks area() for those in its view.
            'by_area' => $this->isByArea($l), 'feature_count' => $this->featureCount($l),
            // The general plotting / e-Charting layer (Kunle, 2026-11-29); a Super Admin on KLAES sets it.
            'is_general' => (bool) ($l->is_general ?? false),
            // Made by the signed-in user: the web map shows only these and the general layers (Kunle, 2026-11-29).
            'mine' => ! ($l->portal_account_id ?? null) && (int) $l->created_by === (int) Auth::id(),
            'can_set_general' => ! $this->portal() && $l->isPlotting() && Layer::generalInstalled() && (bool) optional(Auth::user())->isSuperAdmin(),
            'geodatabase' => $l->geodatabase ?? null, 'feature_dataset' => $l->feature_dataset ?? null,
            'fields' => $this->fieldsJson((array) ($l->fields ?: [])), 'created_by_name' => $l->created_by_name, 'can_manage' => $this->canManageLayer($l),
            'subtypes' => $this->subtypesJson($l),
            'representation' => Layer::representationInstalled() ? ($l->representation ?: null) : null,
            'display' => Layer::displayInstalled() ? ($l->display ?: null) : null,
            'versioned' => $this->versions()?->isRegistered((int) $l->id) ?? false,   // Register As Versioned (2026-11-27)
            // Manage (2026-11-27): editor tracking fields are filled by KLAES; privileges restrict the class.
            'editor_tracking' => $this->manage()?->tracking((int) $l->id) ?? false,
            'restricted' => $this->manage()?->restricted(\App\Services\Survey\Gdb\LayerManage::ownerId($l)) ?? false,
            'can_insert' => $this->privilegeAllows($l, 'insert'), 'can_update' => $this->privilegeAllows($l, 'update'), 'can_delete' => $this->privilegeAllows($l, 'delete'),
            'features' => ['type' => 'FeatureCollection', 'features' => $features->take(self::MAX_FEATURES)->map(fn ($f) => $this->featureJson($f, $l))->values()],
        ];
    }

    /** The layer's subtypes, each subtype's domains with their values (as fieldsJson()). */
    protected function subtypesJson(Layer $l): ?array
    {
        $st = Layer::subtypesInstalled() ? (array) ($l->subtypes ?: []) : [];
        if (empty($st['field'])) return null;
        $st['items'] = array_map(function ($it) {
            $doms = [];
            foreach ((array) ($it['domains'] ?? []) as $n => $dm) {
                $doms[$n] = $this->fieldsJson([['name' => $n, 'domain' => $dm]])[0]['domain'];
            }
            $it['domains'] = (object) $doms;
            $it['defaults'] = (object) ($it['defaults'] ?? []);

            return $it;
        }, $st['items']);

        return $st;
    }

    /** A field linked to a list in KLAES gets the list's current values for its drop-down. */
    protected function fieldsJson(array $fields): array
    {
        return array_map(function ($f) {
            if (($f['domain']['kind'] ?? null) === 'table' && FeatureDomainSources::isLarge($f['domain']['source'] ?? null)) {
                // Too long to send: the drop-down searches it (feature-domains.values?list=&q=).
                $f['domain']['values'] = [];
                $f['domain']['remote'] = true;
            } elseif (in_array($f['domain']['kind'] ?? null, ['table', 'saved'], true)) {
                $f['domain']['values'] = FeatureDomainSources::valuesFor($f['domain']);
                // A saved domain's coded values carry descriptions: the drop-down shows them, the field stores the code.
                if ($f['domain']['kind'] === 'saved') $f['domain']['descriptions'] = FeatureDomainSources::descriptionsFor($f['domain']);
            }

            return $f;
        }, $fields);
    }

    private function featureJson(Feature $f, Layer $l): array
    {
        $vals = (array) ($f->attribute_values ?: []);
        foreach ((array) $l->fields as $fd) {
            if ($fd['type'] === 'image' && ! empty($vals[$fd['name']])) {
                $vals[$fd['name']] = route($this->attachmentRoute(), [$f->id, $fd['name']]);
            }
        }

        return ['type' => 'Feature', 'id' => $f->id, 'geometry' => $l->isTable() ? null : $f->geometry,
            'properties' => $vals + ['_fid' => $f->id, '_oid' => $f->oid ?? null, '_layer' => $l->id, '_by' => $f->created_by_name, '_at' => $f->created_at?->format('d M Y H:i'),
                '_mine' => $this->isMine($f, $l)] + (($ko = $this->keyOids($l, (array) ($f->attribute_values ?: []))) ? ['_ko' => $ko] : [])];
    }
}
