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
        return (! ($f->portal_account_id ?? null) && (int) $f->created_by === (int) Auth::id()) || $this->canManageLayer($l);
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
    protected function quietly(callable $fn)
    {
        return $fn();
    }

    protected function abortUnlessVisible(Layer $l): void
    {
    }

    protected function attachmentRoute(): string
    {
        return 'survey-module.survey-plans.feature-layers.attachment';
    }

    /** Every layer with its features, as GeoJSON. */
    public function index()
    {
        $u = Auth::user();
        $layers = $this->visible(Layer::query())->orderBy('name')->get();
        $feats = Feature::whereIn('survey_feature_layer_id', $layers->pluck('id'))->orderBy('id')->limit(self::MAX_FEATURES * 4)->get()->groupBy('survey_feature_layer_id');

        return response()->json(['layers' => $layers->map(fn (Layer $l) => $this->layerJson($l, $u, $feats->get($l->id, collect())))->values()]);
    }

    public function store(Request $r)
    {
        $data = $this->validatedLayer($r);
        $place = $data['place'];
        unset($data['place']);
        if ($data['geometry_type'] === Layer::PLOTTING) {
            $p = $this->quietly(fn () => $this->plotting->create($data['name'], $data['alias'], $data['color'], Auth::user(), $data['parts_fields'], $this->ownerStamp(true) + $place, $this->byName()));

            return response()->json(['layer' => $this->layerJson($p, Auth::user(), collect()),
                'parts' => $p->parts()->get()->map(fn (Layer $l) => $this->layerJson($l, Auth::user(), collect()))->values()], 201);
        }
        unset($data['parts_fields']);
        $l = $this->quietly(fn () => Layer::create($data + $this->ownerStamp(true) + $place + ['created_by_name' => $this->byName()]));
        Log::info('Survey feature layer created', ['layer' => $l->id, 'name' => $l->name, 'by' => Auth::id(), 'portal' => $this->portal()?->id] + $place);

        return response()->json(['layer' => $this->layerJson($l, Auth::user(), collect())], 201);
    }

    public function update(Request $r, Layer $layer)
    {
        $this->abortUnlessVisible($layer);
        abort_unless($this->canManageLayer($layer), 403, 'Only the person who made this layer (or a Super Admin) can change it.');
        $data = $this->validatedLayer($r, $layer);
        unset($data['place']);   // where a layer is kept is set when it is made
        if ($layer->isPlotting()) {
            $this->quietly(fn () => $this->plotting->rename($layer, $data['name'], $data['alias'], $data['color'], $data['parts_fields']));
            Log::info('Survey plotting layer changed', ['layer' => $layer->id, 'by' => Auth::id(), 'after' => $data]);
            $layer = $layer->fresh();

            return response()->json(['layer' => $this->layerJson($layer, Auth::user(), collect()),
                'parts' => $layer->parts()->get()->map(fn (Layer $l) => $this->layerJson($l, Auth::user(), $l->features()->orderBy('id')->get()))->values()]);
        }
        if ($data['geometry_type'] !== $layer->geometry_type && $layer->features()->exists()) {
            throw ValidationException::withMessages(['geometry_type' => 'The layer already has shapes, so its type cannot change.']);
        }
        unset($data['parts_fields']);
        $before = $layer->only(['name', 'alias', 'geometry_type', 'fields', 'color']);
        $this->quietly(fn () => $layer->update($data));
        Log::info('Survey feature layer changed', ['layer' => $layer->id, 'by' => Auth::id(), 'portal' => $this->portal()?->id, 'before' => $before, 'after' => $data]);

        return response()->json(['layer' => $this->layerJson($layer->fresh(), Auth::user(), $layer->features()->orderBy('id')->get())]);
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
        if ($r->input('geometry_type') === Layer::PLOTTING) {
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
            'geometry_type'   => ['required', Rule::in(array_keys(Layer::GEOMETRY_TYPES))],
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
            'layers'                   => ['required', 'array', 'size:3'],
            'layers.*.name'            => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'layers.*.geometry_type'   => ['required', Rule::in(array_keys(Layer::GEOMETRY_TYPES))],
            'layers.*.fields'          => ['present', 'array', 'max:100'],
            'layers.*.fields.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'layers.*.fields.*.type'   => ['required', Rule::in(array_keys(Layer::FIELD_TYPES))],
            'layers.*.fields.*.alias'  => ['nullable', 'string', 'max:60'],
            'layers.*.fields.*.domain' => ['nullable', 'array'],
            'layers.*.features'        => ['nullable', 'array'],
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
        if (collect($data['layers'])->pluck('geometry_type')->sort()->values()->all() !== ['line', 'point', 'polygon']) {
            return response()->json(['message' => 'A plotting layer is one Points, one Lines and one Polygon layer.'], 422);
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
            'layers.*.geometry_type'   => ['required', Rule::in(array_keys(Layer::GEOMETRY_TYPES))],
            'layers.*.feature_dataset' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'layers.*.fields'          => ['present', 'array', 'max:100'],
            'layers.*.fields.*.name'   => ['required', 'string', 'max:30', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'layers.*.fields.*.type'   => ['required', Rule::in(array_keys(Layer::FIELD_TYPES))],
            'layers.*.fields.*.alias'  => ['nullable', 'string', 'max:60'],
            'layers.*.fields.*.domain' => ['nullable', 'array'],
            'layers.*.subtypes'        => ['nullable', 'array'],
            'layers.*.features'        => ['nullable', 'array'],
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

        return $this->exportResponse($zip, Str::slug($data['gdb'], '_') . '-geodatabase.zip', 'zip');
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

        return response()->json(['layer' => $this->layerJson($layer, Auth::user(), $layer->features()->orderBy('id')->get())]);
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

        return response()->json(['changed' => $n, 'layer' => $this->layerJson($layer->fresh(), Auth::user(), $layer->features()->orderBy('id')->get())]);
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
        $geometry = $this->validatedGeometry($r, $layer);
        $values = $this->validatedValues($r, $layer, []);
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
        $v = $this->plotting->validated($layer, $r->input('plotting'));
        // On the portal the plotting is linked to a plan when it is submitted, not from here.
        $plan = ! $this->portal() && $r->filled('plan') && ctype_digit((string) $r->input('plan')) && Plan::whereKey((int) $r->input('plan'))->exists() ? (int) $r->input('plan') : null;
        $res = $this->quietly(fn () => $this->plotting->save($v, $plan, Auth::user(), $this->ownerStamp(false), $this->byName()));

        return response()->json(['result' => $res, 'parts' => $layer->parts()->get()
            ->map(fn (Layer $l) => $this->layerJson($l, Auth::user(), $l->features()->orderBy('id')->get()))->values()]);
    }

    /** Change a shape's attribute values (and, when sent, its geometry). */
    public function updateFeature(Request $r, Feature $feature)
    {
        $layer = $feature->layer()->firstOrFail();
        $this->abortUnlessVisible($layer);
        $values = $this->validatedValues($r, $layer, (array) $feature->attribute_values);
        $before = $feature->attribute_values;
        $feature->attribute_values = $values;
        if ($r->has('geometry')) $feature->geometry = $this->validatedGeometry($r, $layer);
        $this->quietly(fn () => $feature->save());
        Log::info('Survey layer feature changed', ['feature' => $feature->id, 'by' => Auth::id(), 'before' => $before, 'after' => $values]);

        return response()->json(['feature' => $this->featureJson($feature, $layer)]);
    }

    public function destroyFeature(Feature $feature)
    {
        $layer = $feature->layer()->firstOrFail();
        $this->abortUnlessVisible($layer);
        abort_unless($this->isMine($feature, $layer), 403, 'Only the person who drew this shape, the layer\'s owner or a Super Admin can delete it.');
        $this->quietly(fn () => $feature->delete());
        Log::info('Survey layer feature deleted (soft)', ['feature' => $feature->id, 'layer' => $layer->id, 'by' => Auth::id()]);

        return response()->json(['ok' => true]);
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
            'geometry_type'   => ['required', Rule::in(array_merge(array_keys(Layer::GEOMETRY_TYPES), [Layer::PLOTTING]))],
            'color'           => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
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
            'geometry_type.in'    => 'Choose Point, Line, Polygon or Plotting layer.',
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
        // A plotting layer's own layers keep their name and type; their default fields are checked in cleanFields().
        if ($layer && $layer->plotting_role) {
            $data['name'] = $layer->name;
            $data['geometry_type'] = $layer->geometry_type;
        }
        if ($layer && ! $layer->isPlotting() && $data['geometry_type'] === Layer::PLOTTING) {
            throw ValidationException::withMessages(['geometry_type' => 'A layer cannot become a plotting layer.']);
        }
        if ($layer ? $layer->isPlotting() : $data['geometry_type'] === Layer::PLOTTING) {
            // A plotting layer has no fields of its own: its Points, Lines and Polygon layers do.
            $data['geometry_type'] = Layer::PLOTTING;
            $data['fields'] = [];
            if (mb_strlen(trim($data['name'])) > 52) throw ValidationException::withMessages(['name' => 'A plotting layer name has at most 52 characters.']);
        }
        $name = trim(preg_replace('/\s+/', ' ', $data['name']));
        $taken = $this->sameOwner(Layer::query())->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($layer, fn ($q) => $q->whereKeyNot($layer->id))->exists();
        if ($taken) throw ValidationException::withMessages(['name' => "There is already a layer called {$name}."]);
        if ($data['geometry_type'] === Layer::PLOTTING) {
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
        $fields = $this->cleanFields($data['fields'], 'fields', $layer?->plotting_role);
        // A plotting layer: each of its three attribute tables (on create, a table not sent is its defaults; on change,
        // a table not sent stays as it is).
        $parts = null;
        if ($data['geometry_type'] === Layer::PLOTTING) {
            $parts = [];
            foreach (array_keys(Layer::PLOTTING_ROLES) as $role) {
                $given = $data['parts_fields'][$role] ?? null;
                if ($given !== null) $parts[$role] = $this->cleanFields($given, "parts_fields.$role", $role);
                elseif (! $layer) $parts[$role] = array_merge(Layer::PLOTTING_ROLES[$role]['fields'], Layer::PLOTTING_EXTRA[$role] ?? []);
            }
        }

        $out = ['name' => $name, 'alias' => trim((string) ($data['alias'] ?? '')) ?: null, 'geometry_type' => $data['geometry_type'],
            'fields' => $fields, 'color' => $data['color'] ?? ($layer->color ?? '#7c3aed'), 'parts_fields' => $parts, 'place' => $place];
        if (Layer::subtypesInstalled() && $data['geometry_type'] !== Layer::PLOTTING && ! $layer?->plotting_role) {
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
    private function cleanFields(array $list, string $key, ?string $role): array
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
        if ($role) {
            foreach (Layer::PLOTTING_ROLES[$role]['fields'] as $def) {
                $f = $seen[$def['name']] ?? null;
                if (! $f || $f['type'] !== $def['type']) {
                    throw ValidationException::withMessages([$key => Layer::PLOTTING_ROLES[$role]['suffix'] . ": {$def['alias']} ({$def['name']}) is filled in from the plotting, so it stays, as " . Layer::FIELD_TYPES[$def['type']]['label'] . '.']);
                }
            }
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

    private function validatedGeometry(Request $r, Layer $layer): array
    {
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
            'geodatabase' => $l->geodatabase ?? null, 'feature_dataset' => $l->feature_dataset ?? null,
            'fields' => $this->fieldsJson((array) ($l->fields ?: [])), 'created_by_name' => $l->created_by_name, 'can_manage' => $this->canManageLayer($l),
            'subtypes' => $this->subtypesJson($l),
            'representation' => Layer::representationInstalled() ? ($l->representation ?: null) : null,
            'display' => Layer::displayInstalled() ? ($l->display ?: null) : null,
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

        return ['type' => 'Feature', 'id' => $f->id, 'geometry' => $f->geometry,
            'properties' => $vals + ['_fid' => $f->id, '_layer' => $l->id, '_by' => $f->created_by_name, '_at' => $f->created_at?->format('d M Y H:i'),
                '_mine' => $this->isMine($f, $l)]];
    }
}
