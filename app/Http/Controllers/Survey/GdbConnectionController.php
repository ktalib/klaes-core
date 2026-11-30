<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Services\Survey\Gdb\DatabaseConnections;
use App\Services\Survey\Gdb\SqlServerGeodatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Data Catalog > Database Connections on the KLAES survey maps (Kunle, 2026-11-27; plan:
 * docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 1). Each user's saved connections; browsing them is read-only.
 */
class GdbConnectionController extends Controller
{
    public function __construct(protected DatabaseConnections $connections)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'connections' => $this->connections->forUser((int) Auth::id()),
            'klaes_versions' => $this->klaesVersionList(),
        ]);
    }

    /** Add Database Connection: the Database list, filled once the instance and login are typed. */
    public function databases(Request $request): JsonResponse
    {
        $existing = $request->filled('id') ? $this->owned((int) $request->input('id')) : null;
        $in = $request->only(['platform', 'instance', 'auth', 'username', 'password']);
        if ($existing && ($in['password'] ?? '') === '') {
            $in['password'] = (string) $this->connections->passwordFor($existing);
        }
        $clean = $this->connections->validated($in, $existing);

        return response()->json(['databases' => $this->connections->databases($clean)]);
    }

    public function store(Request $request): JsonResponse
    {
        $c = $this->connections->save((int) Auth::id(), $request->all());
        $this->probe($c);

        return response()->json(['connection' => $this->connections->present($this->owned((int) $c->id))], 201);
    }

    /** Connection Properties (all the settings again) or Rename (name only). */
    public function update(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        if ($request->keys() === ['name'] || $request->boolean('rename_only')) {
            $name = trim((string) $request->input('name'));
            if ($name === '') {
                throw ValidationException::withMessages(['name' => 'Type a name.']);
            }
            $this->connections->rename($c, $name);
        } else {
            $c = $this->connections->save((int) Auth::id(), $request->all() + ['name' => $c->name], $c);
            $this->probe($c);
        }

        return response()->json(['connection' => $this->connections->present($this->owned($id))]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->connections->delete($this->owned($id));

        return response()->json(['ok' => true]);
    }

    /** The geodatabase's contents: feature datasets, feature classes, tables, domains. */
    public function catalog(int $id): JsonResponse
    {
        $c = $this->owned($id);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        $info = $g->info();
        $this->connections->touch($c, $info['kind']);
        $items = array_map(fn ($i) => array_intersect_key($i, array_flip(['path', 'name', 'short_name', 'type', 'dataset', 'geometry', 'count', 'versioned', 'srid', 'read_from', 'editable', 'direct', 'klaes'])), $g->catalog()['items']);

        return response()->json(['info' => $info, 'version' => $c->version_name ?: 'DEFAULT', 'items' => $items]);
    }

    public function features(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $path = (string) $request->query('path', '');
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $g->useVersion($g->resolveVersion($c->version_name));
            // bbox = minx,miny,maxx,maxy in the class's own coordinates: only the shapes on screen.
            $bbox = $request->filled('bbox') ? array_map('floatval', explode(',', (string) $request->query('bbox'))) : null;
            if ($bbox !== null && count($bbox) !== 4) {
                return response()->json(['message' => 'bbox is minx,miny,maxx,maxy.'], 422);
            }
            $out = $g->features($path, $request->filled('limit') ? (int) $request->query('limit') : null, $bbox);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($out);
    }

    /** Geodatabase Connection Properties: the transactional versions to pick from. */
    public function versions(int $id): JsonResponse
    {
        $c = $this->owned($id);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));

        return response()->json(['kind' => $g->kind(), 'current' => $c->version_name ?: 'DEFAULT', 'versions' => $g->versions()]);
    }

    /** Choose the version a connection opens: its feature classes are read in that version from then on. */
    public function setVersion(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $full = $g->resolveVersion(trim((string) $request->input('version', 'DEFAULT')) ?: 'DEFAULT');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $name = $full ?? 'DEFAULT';
        $this->connections->setVersion($c, $name);

        return response()->json(['version' => $name, 'reads' => $name]);
    }

    /** New version in an ArcGIS geodatabase (sde.create_version), under DEFAULT or another version. */
    public function createVersion(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $in = $request->validate([
            'name' => ['required', 'string', 'max:62'],
            'parent' => ['nullable', 'string', 'max:194'],
            'access' => ['nullable', 'in:private,public,protected'],
            'description' => ['nullable', 'string', 'max:128'],
        ]);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $full = $g->createVersion(trim($in['name']), $in['parent'] ?: 'sde.DEFAULT', $in['access'] ?? 'public', (string) ($in['description'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\PDOException $e) {
            return response()->json(['message' => 'The geodatabase refused the new version: ' . $this->sqlMessage($e)], 422);
        }

        return response()->json(['version' => $full, 'versions' => $g->versions()], 201);
    }

    /** Delete a version of an ArcGIS geodatabase (sde.delete_version). A connection reading it goes back to DEFAULT. */
    public function deleteVersion(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $full = trim((string) $request->input('version', ''));
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $g->deleteVersion($full);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\PDOException $e) {
            return response()->json(['message' => 'The geodatabase refused to delete the version: ' . $this->sqlMessage($e)], 422);
        }
        if (strcasecmp((string) $c->version_name, $full) === 0) {
            $this->connections->setVersion($c, 'DEFAULT');
        }

        return response()->json(['deleted' => $full, 'versions' => $g->versions()]);
    }

    /**
     * Edits to one ArcGIS feature class in the connection's chosen version (insert / update / delete; geometry in the
     * class's own coordinates). All or nothing. DEFAULT is refused: edits reach it by Post.
     */
    public function edits(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $in = $request->validate([
            'path' => ['required', 'string', 'max:500'],
            'ops' => ['required', 'array', 'min:1', 'max:500'],
            'ops.*.op' => ['required', 'in:insert,update,delete'],
            'ops.*.id' => ['nullable', 'integer'],
            'ops.*.properties' => ['nullable', 'array'],
            'ops.*.geometry' => ['nullable', 'array'],
        ]);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $full = $g->resolveVersion($c->version_name);
            $done = $g->edit($in['path'], $full ?? 'sde.DEFAULT', $request->input('ops'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\PDOException $e) {
            return response()->json(['message' => 'The geodatabase refused the edit: ' . $this->sqlMessage($e)], 422);
        }
        \Illuminate\Support\Facades\Log::info('ArcGIS edits from KLAES', ['user' => \Illuminate\Support\Facades\Auth::id(), 'connection' => $c->id, 'version' => $full, 'path' => $in['path'], 'done' => $done]);

        return response()->json(['version' => $full, 'done' => $done]);
    }

    /**
     * Reconcile (dry run): what Reconcile and Post would do between the connection's version and its parent (or the
     * named target): changes to post, changes to bring in, conflicts. Reads only.
     */
    public function reconcilePreview(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $full = $g->resolveVersion($c->version_name);
            if ($full === null) {
                return response()->json(['message' => 'Choose a version other than DEFAULT first (Geodatabase Connection Properties).'], 422);
            }
            $out = (new \App\Services\Survey\Gdb\ArcReconcile($g))->compare($full, $request->query('target') ?: null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($out + ['can_post' => (bool) Auth::user()?->isSuperAdmin()]);
    }

    /**
     * Reconcile, and Post when asked (Super Admin only, as for the KLAES geodatabase). Conflicts are settled per
     * feature: resolve[path][id] = version | target (unsettled = target, ArcGIS's default).
     */
    public function reconcile(Request $request, int $id): JsonResponse
    {
        $c = $this->owned($id);
        $in = $request->validate(['target' => ['nullable', 'string', 'max:194'], 'resolve' => ['nullable', 'array'], 'post' => ['nullable', 'boolean']]);
        $post = (bool) ($in['post'] ?? false);
        if ($post && ! Auth::user()?->isSuperAdmin()) {
            return response()->json(['message' => 'Only a Super Admin posts to the target version.'], 403);
        }
        $resolve = [];
        foreach ((array) ($in['resolve'] ?? []) as $path => $ids) {
            foreach ((array) $ids as $fid => $side) {
                $resolve[(string) $path][(int) $fid] = $side === 'version' ? 'version' : 'target';
            }
        }
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        try {
            $full = $g->resolveVersion($c->version_name);
            if ($full === null) {
                return response()->json(['message' => 'Choose a version other than DEFAULT first (Geodatabase Connection Properties).'], 422);
            }
            $out = (new \App\Services\Survey\Gdb\ArcReconcile($g))->run($full, $in['target'] ?? null, $resolve, $post);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\PDOException $e) {
            return response()->json(['message' => 'The geodatabase refused the change: ' . $this->sqlMessage($e)], 422);
        }
        \Illuminate\Support\Facades\Log::info('ArcGIS reconcile from KLAES', ['user' => Auth::id(), 'connection' => $c->id, 'post' => $post, 'resolve' => $resolve] + $out);

        return response()->json($out);
    }

    /** New Feature Dataset on an ArcGIS connection: a KLAES grouping kept on the database (KlaesClasses). */
    public function storeKlaesDataset(Request $request, int $id): JsonResponse
    {
        $name = trim((string) $request->validate(['name' => ['required', 'string', 'max:60']])['name']);

        return $this->klaesClassesDo($id, fn (\App\Services\Survey\Gdb\KlaesClasses $k) => $k->createDataset($name), "Feature dataset {$name} made.");
    }

    public function destroyKlaesDataset(Request $request, int $id): JsonResponse
    {
        $name = trim((string) $request->input('name', ''));

        return $this->klaesClassesDo($id, fn (\App\Services\Survey\Gdb\KlaesClasses $k) => $k->deleteDataset($name), "Feature dataset {$name} deleted.");
    }

    /**
     * New Feature Class on an ArcGIS connection: a spatial table inside the database, in the coordinate system its
     * ArcGIS classes use (Minna / UTM 32N for SectionalTitlingDB). Not versioned; edited directly.
     */
    public function storeKlaesClass(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'geometry' => ['required', 'in:Point,Polyline,Polygon'],
            'dataset' => ['nullable', 'string', 'max:60'],
            'fields' => ['nullable', 'array', 'max:100'],
            'fields.*.name' => ['required', 'string', 'max:60'],
            'fields.*.type' => ['required', 'in:text,integer,double,date'],
            'fields.*.length' => ['nullable', 'integer', 'min:1', 'max:4000'],
        ]);
        $path = null;
        $resp = $this->klaesClassesDo($id, function (\App\Services\Survey\Gdb\KlaesClasses $k, SqlServerGeodatabase $g) use ($in, &$path) {
            $srids = array_filter(array_column(array_filter($g->catalog()['items'], fn ($i) => ($i['type'] ?? '') === 'Feature Class' && empty($i['klaes'])), 'srid'));
            $srid = $srids ? (int) collect($srids)->countBy()->sortDesc()->keys()->first() : 26332;
            $path = $k->createClass(trim($in['name']), $in['geometry'], $srid, $in['dataset'] ?? null, $in['fields'] ?? []);
        }, "Feature class {$in['name']} made.");

        return $path ? response()->json(['message' => "Feature class {$in['name']} made.", 'path' => $path], 201) : $resp;
    }

    public function destroyKlaesClass(Request $request, int $id): JsonResponse
    {
        $path = (string) $request->input('path', '');

        return $this->klaesClassesDo($id, function (\App\Services\Survey\Gdb\KlaesClasses $k, SqlServerGeodatabase $g) use ($path) {
            $item = collect($g->catalog()['items'])->firstWhere('path', $path);
            if (! $item || empty($item['klaes']) || ($item['type'] ?? '') !== 'Feature Class') {
                throw new \InvalidArgumentException('That feature class was not made by KLAES: it is not deleted from here.');
            }
            $k->deleteClass($item['schema'], $item['read_from']);
        }, 'Feature class deleted.');
    }

    /** Runs a KlaesClasses change on an owned ArcGIS connection, with the usual messages; logged. */
    private function klaesClassesDo(int $id, callable $fn, string $ok): JsonResponse
    {
        $c = $this->owned($id);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
        if ($g->kind() !== SqlServerGeodatabase::KIND_ESRI) {
            return response()->json(['message' => 'Not an enterprise geodatabase.'], 422);
        }
        try {
            $fn(new \App\Services\Survey\Gdb\KlaesClasses($g), $g);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\PDOException $e) {
            return response()->json(['message' => 'SQL Server refused it: ' . $this->sqlMessage($e)], 422);
        }
        \Illuminate\Support\Facades\Log::info('KLAES class/dataset change in ArcGIS geodatabase', ['user' => Auth::id(), 'connection' => $c->id, 'message' => $ok, 'input' => request()->except(['password'])]);

        return response()->json(['message' => $ok]);
    }

    /** The SQL Server message without the driver prefix. */
    private function sqlMessage(\PDOException $e): string
    {
        return preg_replace('/^SQLSTATE\[[^\]]+\]:\s*(\[[^\]]+\])*\s*/', '', $e->getMessage());
    }

    /** Administer Geodatabase on a connection (ArcGIS): its versions, connections and locks. */
    public function admin(int $id): JsonResponse
    {
        $c = $this->owned($id);
        $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));

        return response()->json(['kind' => $g->kind(), 'versions' => $g->versions()] + $g->admin());
    }

    /**
     * New > Feature Dataset in a KLAES server geodatabase (2026-11-27): kept so it is listed (and offered in Save to)
     * before any feature class is made in it.
     */
    public function datasets(): JsonResponse
    {
        $cols = ['id', 'geodatabase', 'name', 'created_by_name'];
        if (\Illuminate\Support\Facades\Schema::connection('gdb')->hasColumn('gdb_datasets', 'versioned')) {
            $cols[] = 'versioned';
        }

        return response()->json(['datasets' => DB::connection('gdb')->table('gdb_datasets')->orderBy('geodatabase')->orderBy('name')->get($cols)
            ->map(function ($d) { $d = (array) $d; $d['versioned'] = (bool) ($d['versioned'] ?? false); return $d; })]);
    }

    public function storeDataset(Request $request): JsonResponse
    {
        $d = $request->validate([
            'geodatabase' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9 _-]*$/'],
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
        ], ['name.regex' => 'A feature dataset name starts with a letter and has only letters, numbers and _.', 'geodatabase.regex' => 'A geodatabase name starts with a letter and has letters, numbers, spaces, _ or -.']);
        $t = DB::connection('gdb')->table('gdb_datasets');
        if ((clone $t)->whereRaw('LOWER(geodatabase) = ? AND LOWER(name) = ?', [strtolower($d['geodatabase']), strtolower($d['name'])])->exists()
            || \App\Models\Survey\SurveyFeatureLayer::whereRaw('LOWER(geodatabase) = ? AND LOWER(feature_dataset) = ?', [strtolower($d['geodatabase']), strtolower($d['name'])])->exists()) {
            return response()->json(['message' => "{$d['geodatabase']} already has a feature dataset named {$d['name']}."], 422);
        }
        $u = Auth::user();
        $id = $t->insertGetId(['geodatabase' => $d['geodatabase'], 'name' => $d['name'], 'created_by' => $u->id,
            'created_by_name' => mb_substr(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: (string) $u->email, 0, 128), 'created_at' => now()]);
        Log::info('Survey gdb feature dataset created', ['id' => $id, 'geodatabase' => $d['geodatabase'], 'name' => $d['name'], 'by' => $u->id]);

        return response()->json(['dataset' => ['id' => $id] + $d], 201);
    }

    /** The KLAES geodatabase's own versions (DEFAULT until phase 2). */
    public function klaesVersions(): JsonResponse
    {
        return response()->json(['versions' => $this->klaesVersionList()]);
    }

    // --------------------------------------------------------------------------------------------------------

    private function owned(int $id): object
    {
        $c = $this->connections->find((int) Auth::id(), $id);
        abort_unless($c, 404, 'That database connection is not one of yours.');

        return $c;
    }

    /** Records what the saved connection is (ArcGIS geodatabase or plain SQL Server); the save already connected. */
    private function probe(object $c): void
    {
        try {
            $g = new SqlServerGeodatabase($this->connections->connect($c, request()->header('X-GDB-Password')));
            $this->connections->touch($c, $g->kind());
        } catch (\Throwable $e) {
            Log::warning('GdbConnectionController: probe failed', ['id' => $c->id, 'error' => $e->getMessage()]);
        }
    }

    private function klaesVersionList(): array
    {
        try {
            return DB::connection('gdb')->table('gdb_versions')->whereNull('deleted_at')->orderBy('id')->get()
                ->map(fn ($v) => ['id' => (int) $v->id, 'name' => $v->name, 'owner' => $v->owner_name, 'full_name' => $v->owner_name . '.' . $v->name,
                    'parent_id' => $v->parent_id ? (int) $v->parent_id : null, 'access' => $v->access, 'description' => $v->description,
                    'created' => $v->created_at, 'modified' => $v->updated_at])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
