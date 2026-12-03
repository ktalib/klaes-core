<?php

namespace App\Http\Controllers\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\Gdb\Versions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Versioning on the KLAES survey maps (Kunle, 2026-11-27; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 2): the
 * Version Manager / Geodatabase Administration, Create New Version, Change Version, edits made in a version,
 * Reconcile, Post (Super Admin), Conflicts, Version Changes, Register As Versioned. Extends the feature layer
 * controller so a version's edits are checked against the layer's fields exactly as direct edits are.
 */
class GdbVersionController extends FeatureLayerController
{
    protected function vs(): Versions
    {
        return app(Versions::class);
    }

    private function version(int $id): object
    {
        $v = $this->vs()->findOrFail($id);
        abort_unless($this->vs()->canSee($v, Auth::user()), 404, 'That version is private.');

        return $v;
    }

    private function versionJson(object $v): array
    {
        $u = Auth::user();
        $vs = $this->vs();

        return ['id' => (int) $v->id, 'name' => $v->name, 'owner' => $v->owner_name, 'full_name' => $vs->fullName($v),
            'parent_id' => $v->parent_id ? (int) $v->parent_id : null, 'access' => $v->access, 'description' => $v->description,
            'created' => $v->created_at, 'modified' => $v->updated_at, 'is_locked' => (bool) $v->is_locked,
            'is_default' => (int) $v->id === Versions::DEFAULT_ID, 'can_edit' => $vs->canEdit($v, $u), 'can_manage' => $vs->canManage($v, $u),
            'is_mine' => (int) $v->id !== Versions::DEFAULT_ID && $vs->isOwner($v, $u),
            'base_state' => (int) $v->base_state_id, 'state' => (int) $v->state_id,
            'plan_id' => ! empty($v->survey_plan_upload_id) ? (int) $v->survey_plan_upload_id : null, 'plan_ref' => $this->planRef($v->survey_plan_upload_id ?? null)];
    }

    /** The SPU-… reference of a version's survey plan (One version per survey plan), looked up once per request. */
    private function planRef($id): ?string
    {
        static $refs = [];
        if (! $id) {
            return null;
        }

        return $refs[$id] ??= \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('survey_plan_uploads')->where('id', $id)->value('upload_ref');
    }

    /** Who did it, for the logs: a KLAES user, or a portal account (their ids are not the same kind). */
    private function who(): array
    {
        return $this->portal() ? ['portal' => $this->portal()->id] : ['by' => Auth::id()];
    }

    // ---------------------------------------------------------------------------------------------- versions

    public function list(): JsonResponse
    {
        $u = Auth::user();
        $vs = $this->vs();
        $all = $vs->visible($u);
        $byParent = collect($all)->groupBy('parent_id');
        $out = array_map(function ($v) use ($byParent) {
            $j = $this->versionJson($v);
            $j['children'] = $byParent->get($v->id, collect())->count();

            return $j;
        }, $all);

        return response()->json(['versions' => $out, 'registered' => $vs->registered(), 'super_admin' => $vs->isSuperAdmin($u),
            'create_mode' => app(\App\Services\Survey\Gdb\VersionPolicy::class)->mode()]);
    }

    public function create(Request $r): JsonResponse
    {
        // A Super Admin may make the version for a KLAES user (it is then theirs, and their map works in it).
        $for = null;
        if ($r->filled('for_user') && ! $this->portal()) {
            $for = \App\Models\User::query()->where('id', (int) $r->input('for_user'))->where('is_active', 1)->first();
            if (! $for) {
                throw ValidationException::withMessages(['for_user' => 'Choose an active KLAES user.']);
            }
        }
        $v = $this->vs()->create((int) $r->input('parent_id', Versions::DEFAULT_ID), (string) $r->input('name', ''), $r->input('description'), (string) $r->input('access', 'private'), Auth::user(),
            $r->filled('plan') ? (string) $r->input('plan') : null, false, $for);
        Log::info('Survey gdb version created', ['version' => $v->id, 'name' => $v->name, 'parent' => $v->parent_id, ] + ($for ? ['for' => $for->id] : []) + $this->who());

        return response()->json(['version' => $this->versionJson($v)], 201);
    }

    /** Active KLAES users a Super Admin can make a version for (Create New Version › Version for), by name, username or email. */
    public function people(Request $r): JsonResponse
    {
        abort_unless(! $this->portal() && $this->vs()->isSuperAdmin(Auth::user()), 403, 'Super Admin only.');
        $q = trim((string) $r->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['people' => []]);
        }
        $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q) . '%';
        $rows = \App\Models\User::query()->where('is_active', 1)
            ->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('username', 'like', $like)
                ->orWhere('email', 'like', $like)->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]))
            ->orderBy('first_name')->orderBy('last_name')->limit(20)->get(['id', 'first_name', 'last_name', 'username', 'email']);

        return response()->json(['people' => $rows->map(fn ($u) => ['id' => (int) $u->id, 'name' => trim("{$u->first_name} {$u->last_name}") ?: (string) $u->username,
            'username' => $u->username, 'email' => $u->email])->values()]);
    }

    public function updateVersion(Request $r, int $id): JsonResponse
    {
        $in = $r->only(['name', 'description', 'access']);
        if ($r->filled('for_user') && ! $this->portal()) {   // Version Manager › Owner (version for): Super Admin only (Versions::update)
            $in['for_user'] = \App\Models\User::query()->where('id', (int) $r->input('for_user'))->where('is_active', 1)->first();
            if (! $in['for_user']) {
                throw ValidationException::withMessages(['for_user' => 'Choose an active KLAES user.']);
            }
        }
        $before = $this->version((int) $id);
        $v = $this->vs()->update($before, $in, Auth::user());
        if (! empty($in['for_user'])) {
            Log::info('Survey gdb version given to a user', ['version' => $v->id, 'from' => $before->owner_name, 'to' => $v->owner_name, 'for' => $in['for_user']->id] + $this->who());
        }

        return response()->json(['version' => $this->versionJson($v)]);
    }

    public function remove(int $id): JsonResponse
    {
        $v = $this->version($id);
        $this->vs()->delete($v, Auth::user());
        Log::info('Survey gdb version deleted', ['version' => $v->id, 'name' => $v->name, ] + $this->who());

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------------------------------------- edits in a version

    public function storeVersionFeature(Request $r, int $id, Layer $layer): JsonResponse
    {
        $v = $this->version($id);
        abort_if($layer->isPlotting(), 422, 'Draw into its Points, Lines or Polygon layer.');
        $this->abortUnlessVisible($layer);
        $this->abortUnlessPrivilege($layer, 'insert');
        $geometry = $this->validatedGeometry($r, $layer);
        $values = $this->measured($layer, $geometry, $this->tracked($layer, $this->validatedValues($r, $layer, []), null), $r);
        $values = app(\App\Services\Survey\PlotAllottees::class)->withAllottees($layer, $values);   // CR 02122026 item 3
        $plan = $r->filled('plan') && ctype_digit((string) $r->input('plan')) ? (int) $r->input('plan') : null;
        [$key, $f] = $this->vs()->edit($v, $layer, 'insert', null, $geometry, $values, Auth::user(), $plan);
        $json = ['feature' => $this->versionFeatureJson($v, $layer, $key, $f, Auth::user())];

        return response()->json($json + $this->autoPosted($v), 201);
    }

    /** Change a feature in the version (its values, and its shape when sent). $fid: a row id, or negative for one made here. */
    public function updateVersionFeature(Request $r, int $id, int $fid): JsonResponse
    {
        $v = $this->version($id);
        [$layer, $key, $cur] = $this->locate($v, $r, $fid);
        $this->abortUnlessPrivilege($layer, 'update');
        abort_unless($this->versionShapeMine($layer, $cur), 403, 'Only the person who drew this shape or a Super Admin can change it.');
        $values = $this->tracked($layer, $this->validatedValues($r, $layer, (array) ($cur['v'] ?? [])), (array) ($cur['v'] ?? []));
        $geometry = $r->has('geometry') ? $this->validatedGeometry($r, $layer) : null;
        $this->abortIfPlotCorner($layer, $cur, $geometry, 'move');
        $values = $this->measured($layer, $geometry, $values, $r);   // Charting (Physical Planning) / Building (KADCA) layers
        $values = app(\App\Services\Survey\PlotAllottees::class)->withAllottees($layer, $values);   // CR 02122026 item 3
        [$key, $f] = $this->vs()->edit($v, $layer, 'update', $key, $geometry, $values, Auth::user());
        $json = ['feature' => $this->versionFeatureJson($v, $layer, $key, $f, Auth::user())];

        return response()->json($json + $this->autoPosted($v));
    }

    public function destroyVersionFeature(Request $r, int $id, int $fid): JsonResponse
    {
        $v = $this->version($id);
        [$layer, $key, $cur] = $this->locate($v, $r, $fid);
        $this->abortUnlessPrivilege($layer, 'delete');
        abort_unless($this->versionShapeMine($layer, $cur), 403, 'Only the person who drew this shape or a Super Admin can delete it.');
        $this->abortIfPlotCorner($layer, $cur, null, 'delete');
        $this->vs()->edit($v, $layer, 'delete', $key, null, null, Auth::user());

        return response()->json(['ok' => true] + $this->autoPosted($v));
    }

    /** A shape in a version: its drawer (the edit's uid) or a Super Admin (user, 2026-12-02); the portal keeps its rule. */
    private function versionShapeMine(Layer $layer, array $cur): bool
    {
        return (! $this->portal() && (int) ($cur['uid'] ?? 0) === (int) Auth::id()) || $this->changesAnyShape($layer);
    }

    /**
     * A plot corner (a Points feature of a plotting / e-Charting layer with a PlotID) is not moved or deleted inside a
     * version (2026-11-29): outside versions its lines and plots follow it (PlotFabricEdits), which a version does not do
     * yet, so a version could keep lines pointing at a corner that is gone or elsewhere. Its details can still change.
     */
    private function abortIfPlotCorner(Layer $layer, array $cur, ?array $geometry, string $op): void
    {
        if ($layer->plotting_role !== 'points' || ! $layer->parent_id) return;
        $pid = ((array) ($cur['v'] ?? []))['PlotID'] ?? null;
        if (! is_numeric($pid) || (int) $pid === 0) return;
        if ($op === 'move' && (! $geometry || json_encode($geometry['coordinates'] ?? null) === json_encode(((array) ($cur['g'] ?? []))['coordinates'] ?? null))) return;
        abort(422, 'A plot corner is not ' . ($op === 'move' ? 'moved' : 'deleted') . ' inside a version yet: its lines and plot would not follow. '
            . 'A Super Admin can unregister the layer to ' . ($op === 'move' ? 'move' : 'delete') . ' it; its details can still be changed here.');
    }

    /** The layer and current feature for an id seen on the map (the layer comes with the request, or is found). */
    private function locate(object $v, Request $r, int $fid): array
    {
        $key = Versions::idToKey($fid);
        $ids = $r->filled('layer') ? [(int) $r->input('layer')] : $this->vs()->registered();
        // Only the layers this person sees (a portal surveyor: their company's).
        $ids = $this->visible(Layer::query())->whereIn('id', $ids ?: [0])->pluck('id')->map(fn ($x) => (int) $x)->all();
        foreach ($ids as $lid) {
            $view = $this->vs()->read($v, $lid);
            if (isset($view[$key])) {
                return [Layer::findOrFail($lid), $key, $view[$key]];
            }
        }
        throw ValidationException::withMessages(['feature' => 'That feature is not in this version.']);
    }

    // ---------------------------------------------------------------------------------------------- reconcile / post

    public function reconcile(Request $r, int $id): JsonResponse
    {
        $v = $this->version($id);
        $res = $this->vs()->reconcile($v, (string) $r->input('policy', 'target'), $r->boolean('abort'), Auth::user(), $r->input('definition') === 'attribute' ? 'attribute' : 'object');
        Log::info('Survey gdb version reconciled', ['version' => $v->id, 'reconciled' => $res['reconciled'], 'conflicts' => count($res['conflicts']), ] + $this->who());

        return response()->json($this->presentConflicts($res) + ['version' => $this->versionJson($this->vs()->find($id))]);
    }

    /** The automatic post after a save (Versions::autoPost): ['auto_post' => …] for the map to read DEFAULT again. */
    private function autoPosted(object $v): array
    {
        $res = $this->vs()->autoPost($this->vs()->find((int) $v->id), Auth::user());

        return $res === null ? [] : ['auto_post' => $res];
    }

    public function post(int $id): JsonResponse
    {
        $v = $this->version($id);
        $res = $this->vs()->post($v, Auth::user());
        Log::info('Survey gdb version posted', ['version' => $v->id, 'result' => $res, ] + $this->who());

        return response()->json($res + ['version' => $this->versionJson($this->vs()->find($id))]);
    }

    public function conflicts(int $id): JsonResponse
    {
        $v = $this->version($id);
        $c = $this->vs()->conflicts($v);

        return response()->json(['reconcile' => $c['reconcile'], 'conflicts' => $this->layerNames($c['conflicts'])]);
    }

    public function resolve(Request $r, int $id, int $conflict): JsonResponse
    {
        $v = $this->version($id);

        return response()->json($this->vs()->resolve($v, $conflict, (string) $r->input('with'), Auth::user()));
    }

    public function changes(int $id): JsonResponse
    {
        return response()->json(['changes' => $this->layerNames($this->vs()->changes($this->version($id)))]);
    }

    // ---------------------------------------------------------------------------------------------- registration / admin

    public function register(Layer $layer): JsonResponse
    {
        $this->vs()->register($layer, Auth::user());
        Log::info('Survey layer registered as versioned', ['layer' => $layer->id, ] + $this->who());

        return response()->json(['versioned' => true]);
    }

    public function unregister(Layer $layer): JsonResponse
    {
        $this->vs()->unregister($layer, Auth::user());
        Log::info('Survey layer unregistered as versioned', ['layer' => $layer->id, ] + $this->who());

        return response()->json(['versioned' => false]);
    }

    /** Geodatabase Administration > Connections and Locks. */
    public function admin(): JsonResponse
    {
        $names = collect($this->vs()->visible(Auth::user()))->mapWithKeys(fn ($v) => [(int) $v->id => $this->vs()->fullName($v)]);
        $rows = $this->vs()->sessions();
        if ($this->portal()) {
            // A portal surveyor sees only portal connections to the versions they can see (never KLAES staff).
            $rows = array_values(array_filter($rows, fn ($s) => str_starts_with((string) $s->client, 'sg:') && isset($names[(int) $s->version_id])));
        }
        $sessions = array_map(fn ($s) => ['user' => $s->user_name, 'version' => $names[(int) $s->version_id] ?? '(private)', 'client' => $s->client,
            'machine' => $s->machine, 'editing' => (bool) $s->editing, 'last_seen' => $s->last_seen], $rows);

        return response()->json(['connections' => $sessions, 'locks' => array_values(array_filter($sessions, fn ($s) => $s['editing']))]);
    }

    /** A picture field of a feature as the version holds it (uploaded in the version, or the parent's). */
    public function versionAttachment(Request $r, int $id, int $fid, string $field)
    {
        $v = $this->version($id);
        [$layer, , $cur] = $this->locate($v, $r, $fid);
        $this->abortUnlessVisible($layer);
        $path = ((array) ($cur['v'] ?? []))[$field] ?? null;
        abort_unless(is_string($path) && str_starts_with($path, 'app/survey/feature-attachments/') && \Illuminate\Support\Facades\Storage::disk(\App\Models\Survey\SurveyPlanUpload::DISK)->exists($path), 404);

        return \Illuminate\Support\Facades\Storage::disk(\App\Models\Survey\SurveyPlanUpload::DISK)->response($path, basename($path), ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Field Calculator / Calculate Geometry in a version (phase 3): several features' values at once. Each feature is
     * checked as a single edit is (its fields, privileges, who may change it).
     */
    public function bulkVersionFeatures(Request $r, int $id, Layer $layer): JsonResponse
    {
        $v = $this->version($id);
        $this->abortUnlessVisible($layer);
        $this->abortUnlessPrivilege($layer, 'update');
        $updates = $this->bulkInput($r);
        $view = $this->vs()->read($v, (int) $layer->id);
        $out = [];
        foreach ($updates as $u) {
            $key = Versions::idToKey((int) $u['fid']);
            $cur = $view[$key] ?? null;
            if (! $cur) {
                throw ValidationException::withMessages(['feature' => "Feature {$u['fid']} is not in this version."]);
            }
            if (! $this->versionShapeMine($layer, $cur)) {
                throw ValidationException::withMessages(['feature' => "Feature {$u['fid']}: Only the person who drew this shape or a Super Admin can change it."]);
            }
            $values = $this->tracked($layer, $this->checkedValues($layer, (array) $u['values'], (array) $cur['v']), (array) $cur['v']);
            [$k, $f] = $this->vs()->edit($v, $layer, 'update', $key, null, $values, Auth::user());
            $out[] = $this->versionFeatureJson($v, $layer, $k, $f, Auth::user());
        }
        Log::info('Survey layer features calculated, in a version', ['layer' => $layer->id, 'version' => $v->id, 'count' => count($out), ] + $this->who());

        return response()->json(['features' => $out] + $this->autoPosted($v));
    }

    // ---------------------------------------------------------------------------------------------- historical / compress

    public function markers(): JsonResponse
    {
        return response()->json(['markers' => array_map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name, 'description' => $m->description,
            'moment' => (string) $m->moment, 'state' => (int) $m->state_id, 'by' => $m->created_by_name], $this->vs()->markers()),
            'super_admin' => $this->vs()->isSuperAdmin(Auth::user())]);
    }

    public function storeMarker(Request $r): JsonResponse
    {
        $r->validate(['name' => 'required|string|max:64', 'description' => 'nullable|string|max:255', 'moment' => 'nullable|date']);
        $m = $this->vs()->createMarker((string) $r->input('name'), $r->input('description'), $r->input('moment'), Auth::user());
        Log::info('Survey gdb historical marker created', ['marker' => $m->id, 'name' => $m->name, ] + $this->who());

        return response()->json(['marker' => ['id' => (int) $m->id, 'name' => $m->name, 'moment' => (string) $m->moment, 'state' => (int) $m->state_id]], 201);
    }

    public function destroyMarker(int $marker): JsonResponse
    {
        $this->vs()->deleteMarker($marker, Auth::user());

        return response()->json(['ok' => true]);
    }

    public function compress(): JsonResponse
    {
        $res = $this->vs()->compress(Auth::user());
        Log::info('Survey gdb compressed', ['result' => $res, ] + $this->who());

        return response()->json($res);
    }

    // ---------------------------------------------------------------------------------------------- replication (phase 4)

    protected function replicas(): \App\Services\Survey\Gdb\Replicas
    {
        return app(\App\Services\Survey\Gdb\Replicas::class);
    }

    private function replicaJson(object $r): array
    {
        $ids = json_decode((string) $r->layer_ids, true) ?: [];
        $byId = Layer::whereIn('id', $ids)->get()->keyBy('id');
        $names = $byId->map(fn ($l) => $l->name);
        $pics = $byId->map(fn ($l) => array_values(array_column(array_filter((array) $l->fields, fn ($f) => $f['type'] === 'image'), 'name')));
        $v = $this->vs()->find((int) $r->version_id);

        return ['id' => (int) $r->id, 'name' => $r->name, 'status' => $r->status, 'owner' => $r->owner_name, 'epsg' => (int) $r->epsg, 'client' => $r->client,
            'version_id' => (int) $r->version_id, 'version' => $v ? $this->vs()->fullName($v) : '(deleted)', 'parent_version_id' => (int) $r->parent_version_id,
            'layers' => array_map(fn ($id) => ['id' => (int) $id, 'name' => $names[$id] ?? ('#' . $id), 'pictures' => $pics[$id] ?? []], $ids),
            'created' => (string) $r->created_at, 'last_sync' => $r->last_sync_at ? (string) $r->last_sync_at : null];
    }

    public function replicaList(): JsonResponse
    {

        return response()->json(['replicas' => array_map(fn ($r) => $this->replicaJson($r), $this->replicas()->forUser(Auth::user())),
            'epsg' => \App\Models\Survey\SurveyPlanUpload::COORD_SYSTEMS]);
    }

    /**
     * Create Replica: the replica's version is made and its feature classes (and tables) come back for the computer's
     * .gdb. On the KN-MLPP-SG portal (2026-11-27) a surveyor replicates their company's versioned layers they can see.
     */
    public function createReplica(Request $r): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:41', 'parent_id' => 'nullable|integer', 'layers' => 'required|array|min:1|max:30', 'layers.*' => 'integer',
            'epsg' => ['required', \Illuminate\Validation\Rule::in(array_map('strval', array_keys(\App\Models\Survey\SurveyPlanUpload::COORD_SYSTEMS)))]]);
        foreach (Layer::whereIn('id', $d['layers'])->get() as $l) {
            $this->abortUnlessVisible($l);
            $this->abortUnlessPrivilege($l, 'select');
        }
        $rep = $this->replicas()->create($d['name'], (int) ($d['parent_id'] ?? Versions::DEFAULT_ID), $d['layers'], (int) $d['epsg'], $r->is('api/desktop/*') ? 'desktop' : 'web', Auth::user());
        Log::info('Survey gdb replica created', ['replica' => $rep->id, 'name' => $rep->name, 'layers' => $d['layers'], ] + $this->who());

        return response()->json(['replica' => $this->replicaJson($rep), 'layers' => $this->replicas()->data($rep), 'fid_field' => \App\Services\Survey\Gdb\Replicas::FID_FIELD], 201);
    }

    /** The replica as it now stands (to write the .gdb again, e.g. on another computer). Moves its checkout state on. */
    public function replicaData(int $id): JsonResponse
    {
        $rep = $this->replicas()->owned($id, Auth::user());
        $v = $this->vs()->findOrFail((int) $rep->version_id);
        \Illuminate\Support\Facades\DB::connection('gdb')->table('gdb_replicas')->where('id', $rep->id)->update(['checkout_state_id' => (int) $v->state_id, 'updated_at' => now()]);

        return response()->json(['replica' => $this->replicaJson($rep), 'layers' => $this->replicas()->data($rep), 'fid_field' => \App\Services\Survey\Gdb\Replicas::FID_FIELD]);
    }

    /** Synchronize Changes: the .gdb's records (WGS84) per feature class id. */
    public function synchronize(Request $r, int $id): JsonResponse
    {
        $rep = $this->replicas()->owned($id, Auth::user());
        $r->validate(['layers' => 'present|array', 'layers.*' => 'array|max:' . self::IMPORT_MAX, 'reconcile' => 'boolean', 'policy' => 'nullable|in:target,edit']);
        foreach (array_keys((array) $r->input('layers', [])) as $lid) {
            $l = Layer::find((int) $lid);
            if ($l) $this->abortUnlessPrivilege($l, 'update');
        }
        $res = $this->replicas()->synchronize($rep, (array) $r->input('layers', []), $r->boolean('reconcile'), (string) $r->input('policy', 'target'), Auth::user());
        Log::info('Survey gdb replica synchronized', ['replica' => $rep->id, 'changes' => $res['changes'], 'reconcile' => $res['reconcile'], ] + $this->who());
        $res['replica'] = $this->replicaJson($res['replica']);
        $res['fid_field'] = \App\Services\Survey\Gdb\Replicas::FID_FIELD;

        return response()->json($res);
    }

    /** A picture from the replica's pictures folder, sent back before Synchronize (2026-11-27): its stored path. */
    public function replicaPicture(Request $r, int $id): JsonResponse
    {
        $rep = $this->replicas()->owned($id, Auth::user());
        $r->validate(['file' => 'required|file|max:10240']);

        return response()->json(['path' => $this->replicas()->uploadPicture($rep, $r->file('file'))], 201);
    }

    /** The replica's pictures zipped as Replica_<name>_Pictures/… (a replica downloaded as a zip). 404: it has none. */
    public function replicaPictures(int $id)
    {
        $rep = $this->replicas()->owned($id, Auth::user());
        $zip = $this->replicas()->picturesZip($rep);
        abort_unless($zip, 404, 'This replica has no pictures.');

        return response()->download($zip, 'Replica_' . $rep->name . '_Pictures.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function unregisterReplica(int $id): JsonResponse
    {
        $rep = $this->replicas()->owned($id, Auth::user());
        $this->replicas()->unregister($rep);
        Log::info('Survey gdb replica unregistered', ['replica' => $rep->id, ] + $this->who());

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------------------------------------- manage

    /** Manage > Enable / Disable Editor Tracking: the layer's maker or a Super Admin. */
    public function tracking(Request $r, Layer $layer): JsonResponse
    {
        abort_unless($this->manage(), 404);
        abort_if($this->portal(), 404);
        abort_unless($this->canManageLayer($layer), 403, 'Only the layer\'s maker or a Super Admin can change editor tracking.');
        $this->manage()->setTracking($layer, $r->boolean('on'), Auth::user());
        Log::info('Survey layer editor tracking changed', ['layer' => $layer->id, 'on' => $r->boolean('on'), ] + $this->who());

        return response()->json(['editor_tracking' => $r->boolean('on'), 'layer' => $this->layerJson($layer->fresh(), Auth::user(), collect())]);
    }

    /** Manage > Privileges: the list (anyone who can see the layer), changed by its maker or a Super Admin. */
    public function privileges(Layer $layer): JsonResponse
    {
        abort_unless($this->manage(), 404);
        abort_if($this->portal(), 404);

        return response()->json(['privileges' => $this->manage()->list(\App\Services\Survey\Gdb\LayerManage::ownerId($layer)), 'can_manage' => $this->canManageLayer($layer)]);
    }

    public function setPrivileges(Request $r, Layer $layer): JsonResponse
    {
        abort_unless($this->manage(), 404);
        abort_if($this->portal(), 404);
        abort_unless($this->canManageLayer($layer), 403, 'Only the layer\'s maker or a Super Admin can change its privileges.');
        $r->validate(['privileges' => 'present|array|max:500', 'privileges.*.user_id' => 'required|integer']);
        $list = $this->manage()->setPrivileges($layer, (array) $r->input('privileges', []), Auth::user());
        Log::info('Survey layer privileges changed', ['layer' => $layer->id, 'count' => count($list), ] + $this->who());

        return response()->json(['privileges' => $list]);
    }

    /**
     * Permission on a feature class (2026-11-28, as a version's): public (everyone), protected (everyone reads, only
     * its maker and a Super Admin edit) or private (only its maker and a Super Admin). Set by Import to KLAES Server.
     */
    public function access(Request $r, Layer $layer): JsonResponse
    {
        abort_unless($this->manage(), 404);
        abort_if($this->portal(), 404);
        abort_unless($this->canManageLayer($layer), 403, 'Only the layer\'s maker or a Super Admin can change who may use it.');
        $level = (string) $r->validate(['access' => 'required|in:public,protected,private'])['access'];
        $list = $this->manage()->setLevel($layer, $level, Auth::user());
        Log::info('Survey layer permission set', ['layer' => $layer->id, 'access' => $level] + $this->who());

        return response()->json(['access' => $level, 'privileges' => $list]);
    }

    /** Manage > Register As Versioned / Unregister on a feature dataset: every feature class in it (Super Admin). */
    public function registerDataset(Request $r): JsonResponse
    {
        abort_if($this->portal(), 404);
        $d = $r->validate(['geodatabase' => 'required|string|max:60', 'name' => 'required|string|max:60']);
        $on = $r->isMethod('post');
        $n = $this->vs()->registerDataset($d['geodatabase'], $d['name'], $on, Auth::user());
        Log::info('Survey gdb feature dataset ' . ($on ? 'registered' : 'unregistered'), $d + ['classes' => $n] + $this->who());

        return response()->json(['versioned' => $on, 'classes' => $n, 'registered' => $this->vs()->registered()]);
    }

    /** People to grant privileges to: active KLAES staff by name or email. */
    public function users(Request $r): JsonResponse
    {
        abort_if($this->portal(), 404);
        $q = trim((string) $r->query('q', ''));
        abort_if(mb_strlen($q) < 2, 422, 'Type at least two letters.');
        $like = '%' . str_replace(['%', '_'], ['[%]', '[_]'], $q) . '%';
        $rows = \App\Models\User::query()->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('email', 'like', $like))
            ->orderBy('first_name')->limit(20)->get(['id', 'first_name', 'last_name', 'email']);

        return response()->json(['users' => $rows->map(fn ($u) => ['id' => (int) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name) ?: $u->email, 'email' => $u->email])->values()]);
    }

    private function presentConflicts(array $res): array
    {
        $res['conflicts'] = $this->layerNames(array_map(fn ($c) => $c + ['fid' => Versions::keyToId($c['feature_key'])], $res['conflicts']));

        return $res;
    }

    private function layerNames(array $rows): array
    {
        $names = Layer::whereIn('id', array_unique(array_column($rows, 'layer_id')))->get()->mapWithKeys(fn ($l) => [$l->id => $l->alias ?: $l->name]);

        return array_map(fn ($c) => $c + ['layer' => $names[$c['layer_id']] ?? ('#' . $c['layer_id'])], $rows);
    }
}
