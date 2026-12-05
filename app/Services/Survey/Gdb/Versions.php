<?php

namespace App\Services\Survey\Gdb;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Models\Survey\SurveyLayerFeature as Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Versioning of the KLAES survey feature layers, as ArcGIS's traditional versioning (Kunle, Recordings 107 / 112 and
 * "MS SQL Database SDE Connection.pdf", 2026-11-27; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 2).
 *
 *  - DEFAULT is the layer's own rows (survey_layer_features). A layer registered as versioned is edited only in a
 *    version; Post (Super Admin) writes into DEFAULT and keeps each feature as it was before (gdb_edits rows of
 *    DEFAULT), so DEFAULT can be read as it stood at any state.
 *  - A version is a child of another. When made it is identical to its parent; nothing is copied: it remembers the
 *    parent's state (its base) and keeps its own changes in gdb_edits (the updates table). Reading a version = its
 *    parent as at its base, with its own changes on top.
 *  - Reconcile pulls the parent's changes since the base into the version. A feature changed on both sides since the
 *    base is a conflict (by object, ArcGIS's default); it is resolved in favour of the target or the edit version and
 *    can be changed afterwards in the Conflicts window. Post needs a reconcile with nothing new on the parent.
 * Features are keyed "f<id>" (a row of survey_layer_features) or "n<edit id>" (made in a version, not yet in DEFAULT).
 * The maps see them as id <id> and -<edit id>.
 */
class Versions
{
    public const DEFAULT_ID = 1;
    public const ACCESS = ['private', 'protected', 'public'];

    private array $memo = [];

    /** False until KLAES_GDB has the versioning tables (or when it cannot be reached). */
    public static function installed(): bool
    {
        static $ok = null;
        try {
            $ok ??= \Illuminate\Support\Facades\Schema::connection('gdb')->hasTable('gdb_registered');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return $ok;
    }

    private function db()
    {
        return DB::connection('gdb');
    }

    // ---------------------------------------------------------------------------------------------- versions

    public function find(int $id): ?object
    {
        return $this->db()->table('gdb_versions')->whereNull('deleted_at')->where('id', $id)->first();
    }

    public function findOrFail(int $id): object
    {
        $v = $this->find($id);
        if (! $v) {
            throw ValidationException::withMessages(['version' => 'That version does not exist (it may have been deleted).']);
        }

        return $v;
    }

    public function fullName(object $v): string
    {
        return $v->owner_name . '.' . $v->name;
    }

    /** Versions this person may see (ArcGIS: private ones only to their owner), DEFAULT first. */
    public function visible($user): array
    {
        return $this->db()->table('gdb_versions')->whereNull('deleted_at')->orderBy('id')->get()
            ->filter(fn ($v) => $this->canSee($v, $user))->values()->all();
    }

    public function isSuperAdmin($user): bool
    {
        return (bool) ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin());
    }

    /**
     * A KN-MLPP-SG portal surveyor (user 2026-11-27: portal layers are versioned too). Their account ids are not KLAES
     * user ids, so their versions carry owner_portal_account_id / owner_portal_company_id and the user_id columns stay null.
     */
    public static function isPortal($user): bool
    {
        return $user instanceof \App\Models\Survey\SurveyorPortalAccount;
    }

    /** The KLAES user id to record (null for a portal surveyor). */
    private function staffId($user): ?int
    {
        return $user && ! self::isPortal($user) ? (int) $user->id : null;
    }

    public function isOwner(object $v, $user): bool
    {
        if (! $user) {
            return false;
        }
        if (self::isPortal($user)) {
            return (int) ($v->owner_portal_account_id ?? 0) === (int) $user->id;
        }

        return empty($v->owner_portal_account_id) && (int) $v->owner_user_id === (int) $user->id;
    }

    /** A portal version of the surveyor's own company (a surveyor with no company: only their own). */
    private function sameCompany(object $v, $user): bool
    {
        return self::isPortal($user) && $user->company_id && (int) ($v->owner_portal_company_id ?? 0) === (int) $user->company_id;
    }

    /**
     * A version KLAES made for its owner (AutoVersions) whose owner has since lost the map role, or whose portal account
     * is no longer active: it stays, with its edits, but they cannot use it (user 2026-12-03). A Super Admin still can.
     */
    private function autoRetired(object $v, $user): bool
    {
        return ! empty($v->auto_made_at ?? null) && ! $this->isSuperAdmin($user) && $this->isOwner($v, $user)
            && ! AutoVersions::qualifies($user);
    }

    public function canSee(object $v, $user): bool
    {
        if ($this->autoRetired($v, $user)) {
            return false;
        }
        // A portal surveyor sees DEFAULT and their company's versions, never KLAES staff versions.
        if (self::isPortal($user)) {
            return (int) $v->id === self::DEFAULT_ID || $this->isOwner($v, $user) || ($v->access !== 'private' && $this->sameCompany($v, $user));
        }

        return $v->access !== 'private' || $this->isSuperAdmin($user) || $this->isOwner($v, $user);
    }

    public function canEdit(object $v, $user): bool
    {
        if ((int) $v->id === self::DEFAULT_ID) {
            return false;   // DEFAULT changes only by Post (decision 3, 2026-11-27)
        }
        if ($this->autoRetired($v, $user)) {
            return false;
        }
        if (self::isPortal($user)) {
            return $this->isOwner($v, $user) || ($v->access === 'public' && $this->sameCompany($v, $user));
        }

        return $this->isSuperAdmin($user) || $this->isOwner($v, $user) || $v->access === 'public';
    }

    public function canManage(object $v, $user): bool
    {
        return (int) $v->id !== self::DEFAULT_ID && ($this->isSuperAdmin($user) || ($this->isOwner($v, $user) && ! $this->autoRetired($v, $user)));
    }

    private static function portalColumns(): bool
    {
        static $ok = null;
        try {
            $ok ??= \Illuminate\Support\Facades\Schema::connection('gdb')->hasColumn('gdb_versions', 'owner_portal_account_id');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return $ok;
    }

    /**
     * $plan: the survey plan (id or SPU-… reference) under "One version per survey plan"; $replica: made by Create
     * Replica (not counted by the Configurable Entries setting, see VersionPolicy).
     * $for: a KLAES user the version is made for (Kunle, first Plot Fabric recording: "the admin person would have created
     * the versions for that person"; user 2026-11-29). Super Admin only: the version is theirs, the log keeps who made it.
     */
    public function create(int $parentId, string $name, ?string $description, string $access, $user, $plan = null, bool $replica = false, $for = null): object
    {
        if ($for !== null && (! $this->isSuperAdmin($user) || self::isPortal($user) || ! $for instanceof \App\Models\User)) {
            throw ValidationException::withMessages(['for_user' => 'Only a Super Admin makes a version for another KLAES user.']);
        }
        if (self::isPortal($user) && ! self::portalColumns()) {
            throw ValidationException::withMessages(['version' => 'Portal versions are not set up on the server yet.']);
        }
        $parent = $this->findOrFail($parentId);
        if (! $this->canSee($parent, $user)) {
            throw ValidationException::withMessages(['parent' => 'You cannot see that version.']);
        }
        $planRow = app(VersionPolicy::class)->check($user, $this, $plan, $replica);
        $name = trim($name);
        if ($name === '' && $planRow) {
            $name = VersionPolicy::nameFor($planRow[1]);
        }
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name)) {
            throw ValidationException::withMessages(['name' => 'A version name starts with a letter and has only letters, numbers and _ (up to 64).']);
        }
        if (! in_array($access, self::ACCESS, true)) {
            $access = 'private';
        }
        $holder = $for ?? $user;   // whose version it is
        $owner = $this->ownerName($holder);
        if ($this->db()->table('gdb_versions')->whereNull('deleted_at')->where('owner_name', $owner)->whereRaw('LOWER(name) = ?', [strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => ($for ? "{$owner} already has" : 'You already have') . " a version named {$name}."]);
        }

        return $this->db()->transaction(function () use ($parent, $name, $description, $access, $user, $owner, $planRow, $holder, $for) {
            $id = $this->db()->table('gdb_versions')->insertGetId([
                'name' => $name, 'owner_user_id' => $this->staffId($holder), 'owner_name' => $owner, 'parent_id' => $parent->id,
                'access' => $access, 'description' => $description !== null ? mb_substr($description, 0, 255) : null,
                'created_at' => now(), 'updated_at' => now(),
            ] + (self::isPortal($user)
                ? ['owner_portal_account_id' => (int) $user->id, 'owner_portal_company_id' => $user->company_id ? (int) $user->company_id : null] : [])
              + ($planRow ? ['survey_plan_upload_id' => $planRow[0]] : []));
            $s = $this->state($id, 'create', $user, "Child of {$this->fullName($parent)}" . ($for ? ", made for {$owner}" : ''), true);
            $this->db()->table('gdb_versions')->where('id', $id)->update(['base_state_id' => $s, 'state_id' => $s]);

            return $this->find($id);
        });
    }

    /**
     * A version KLAES makes by itself for a map user (AutoVersions; CR 02122026 item 11, user 2026-12-03): a private
     * child of DEFAULT, theirs, marked auto_made_at. No Super Admin and no Configurable Entries setting is involved; the
     * log says KLAES made it.
     */
    public function createAuto($holder, string $name): object
    {
        $portal = self::isPortal($holder);
        if ($portal && ! self::portalColumns()) {
            throw ValidationException::withMessages(['version' => 'Portal versions are not set up on the server yet.']);
        }
        $owner = $this->ownerName($holder);
        $parent = $this->findOrFail(self::DEFAULT_ID);

        return $this->db()->transaction(function () use ($holder, $name, $owner, $portal, $parent) {
            $id = $this->db()->table('gdb_versions')->insertGetId([
                'name' => $name, 'owner_user_id' => $this->staffId($holder), 'owner_name' => $owner, 'parent_id' => $parent->id,
                'access' => 'private', 'description' => mb_substr("Made by KLAES for {$owner} (map user)", 0, 255),
                'created_at' => now(), 'updated_at' => now(), 'auto_made_at' => now(),
            ] + ($portal ? ['owner_portal_account_id' => (int) $holder->id, 'owner_portal_company_id' => $holder->company_id ? (int) $holder->company_id : null] : []));
            $s = $this->state($id, 'create', null, "Child of {$this->fullName($parent)}, made by KLAES for {$owner}", true);
            $this->db()->table('gdb_versions')->where('id', $id)->update(['base_state_id' => $s, 'state_id' => $s]);

            return $this->find($id);
        });
    }

    public function update(object $v, array $in, $user): object
    {
        if (! $this->canManage($v, $user)) {
            throw ValidationException::withMessages(['version' => 'Only the version\'s owner or a Super Admin can change it.']);
        }
        $row = ['updated_at' => now()];
        if (array_key_exists('description', $in)) {
            $row['description'] = $in['description'] !== null ? mb_substr((string) $in['description'], 0, 255) : null;
        }
        if (isset($in['access']) && in_array($in['access'], self::ACCESS, true)) {
            $row['access'] = $in['access'];
        }
        if (isset($in['name']) && $in['name'] !== $v->name) {
            if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $in['name'])) {
                throw ValidationException::withMessages(['name' => 'A version name starts with a letter and has only letters, numbers and _ (up to 64).']);
            }
            $row['name'] = $in['name'];
        }
        // A Super Admin gives the version to a KLAES user (user, 2026-11-30: a version meant for Nasir went to its maker):
        // it is then theirs, and their map opens in it. Never DEFAULT or a portal surveyor's version.
        if (($in['for_user'] ?? null) instanceof \App\Models\User) {
            if (! $this->isSuperAdmin($user) || self::isPortal($user) || (int) $v->id === self::DEFAULT_ID || ! empty($v->owner_portal_account_id)) {
                throw ValidationException::withMessages(['for_user' => 'Only a Super Admin gives a KLAES version to another KLAES user.']);
            }
            $owner = $this->ownerName($in['for_user']);
            $name = $row['name'] ?? $v->name;
            if ($this->db()->table('gdb_versions')->whereNull('deleted_at')->where('id', '<>', $v->id)->where('owner_name', $owner)->whereRaw('LOWER(name) = ?', [strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => "{$owner} already has a version named {$name}."]);
            }
            $row['owner_user_id'] = $this->staffId($in['for_user']);
            $row['owner_name'] = $owner;
        }
        $this->db()->table('gdb_versions')->where('id', $v->id)->update($row);

        return $this->find((int) $v->id);
    }

    public function delete(object $v, $user): void
    {
        if (! $this->canManage($v, $user)) {
            throw ValidationException::withMessages(['version' => (int) $v->id === self::DEFAULT_ID ? 'DEFAULT cannot be deleted.' : 'Only the version\'s owner or a Super Admin can delete it.']);
        }
        if ($this->db()->table('gdb_versions')->whereNull('deleted_at')->where('parent_id', $v->id)->exists()) {
            throw ValidationException::withMessages(['version' => 'This version has child versions: delete them first.']);
        }
        $this->db()->table('gdb_versions')->where('id', $v->id)->update(['deleted_at' => now()]);
        $this->db()->table('gdb_sessions')->where('version_id', $v->id)->delete();
    }

    // ---------------------------------------------------------------------------------------------- registration

    public function registered(): array
    {
        return $this->memo['registered'] ??= $this->db()->table('gdb_registered')->pluck('layer_id')->map(fn ($x) => (int) $x)->all();
    }

    public function isRegistered(int $layerId): bool
    {
        return in_array($layerId, $this->registered(), true);
    }

    public function register(Layer $l, $user): void
    {
        if (! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['layer' => 'Only a Super Admin can register a layer as versioned.']);
        }
        if ($l->plotting_role) {
            throw ValidationException::withMessages(['layer' => 'Register the plotting layer itself: its Points, Lines and Polygon go together.']);
        }
        // A plotting layer goes with its three parts (2026-11-27): they are drawn into together.
        foreach (array_merge([$l], $l->isPlotting() ? $l->parts()->get()->all() : []) as $one) {
            $this->db()->table('gdb_registered')->updateOrInsert(['layer_id' => $one->id], [
                'registered_by' => $this->staffId($user), 'registered_by_name' => $this->ownerName($user), 'registered_at' => now()]);
        }
        unset($this->memo['registered']);
    }

    /**
     * A feature dataset registered as versioned (Kunle, 2026-11-28), as ArcGIS: every feature class in it is
     * registered with it, and one made in it later is registered too (autoRegister). Unregistering does each class,
     * and is refused while a version still holds edits to one of them.
     */
    public function registerDataset(string $g, string $fd, bool $on, $user): int
    {
        if (! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['dataset' => 'Only a Super Admin can register a feature dataset as versioned.']);
        }
        $classes = Layer::where('geodatabase', $g)->where('feature_dataset', $fd)->whereNull('parent_id')->whereNull('portal_account_id')->get();
        foreach ($classes as $l) {
            $on ? ($this->isRegistered((int) $l->id) ?: $this->register($l, $user)) : (! $this->isRegistered((int) $l->id) ?: $this->unregister($l, $user));
        }
        $t = $this->db()->table('gdb_datasets');
        $row = (clone $t)->whereRaw('LOWER(geodatabase) = ? AND LOWER(name) = ?', [strtolower($g), strtolower($fd)])->first();
        $vals = ['versioned' => $on, 'registered_at' => $on ? now() : null, 'registered_by_name' => $on ? $this->ownerName($user) : null];
        if ($row) {
            (clone $t)->where('id', $row->id)->update($vals);
        } else {
            (clone $t)->insert(['geodatabase' => $g, 'name' => $fd, 'created_by' => $this->staffId($user), 'created_by_name' => $this->ownerName($user), 'created_at' => now()] + $vals);
        }

        return $classes->count();
    }

    /** Whether a feature dataset is registered as versioned. */
    public function datasetRegistered(?string $g, ?string $fd): bool
    {
        if (! $g || ! $fd || ! \Illuminate\Support\Facades\Schema::connection('gdb')->hasColumn('gdb_datasets', 'versioned')) {
            return false;
        }

        return (bool) $this->db()->table('gdb_datasets')->whereRaw('LOWER(geodatabase) = ? AND LOWER(name) = ?', [strtolower($g), strtolower($fd)])->value('versioned');
    }

    /** A class made in a registered feature dataset is registered with it (whoever makes it, as ArcGIS). */
    public function autoRegister(Layer $l, $user): bool
    {
        if ($l->parent_id || ! $this->datasetRegistered($l->geodatabase ?? null, $l->feature_dataset ?? null) || $this->isRegistered((int) $l->id)) {
            return false;
        }
        foreach (array_merge([$l], $l->isPlotting() ? $l->parts()->get()->all() : []) as $one) {
            $this->db()->table('gdb_registered')->updateOrInsert(['layer_id' => $one->id], [
                'registered_by' => $this->staffId($user), 'registered_by_name' => $this->ownerName($user), 'registered_at' => now()]);
        }
        unset($this->memo['registered']);

        return true;
    }

    /** ArcGIS refuses while a version still holds edits to the layer: post or delete them first. */
    public function unregister(Layer $l, $user): void
    {
        if (! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['layer' => 'Only a Super Admin can unregister a layer.']);
        }
        if ($l->plotting_role) {
            throw ValidationException::withMessages(['layer' => 'Unregister the plotting layer itself: its Points, Lines and Polygon go together.']);
        }
        $ids = array_merge([(int) $l->id], $l->isPlotting() ? $l->parts()->pluck('id')->map(fn ($x) => (int) $x)->all() : []);
        foreach ($this->db()->table('gdb_versions')->whereNull('deleted_at')->where('id', '<>', self::DEFAULT_ID)->get() as $v) {
            foreach ($ids as $id) {
                if ($this->overrides($v, $id)) {
                    throw ValidationException::withMessages(['layer' => "Version {$this->fullName($v)} still has edits to this layer: post or delete them first."]);
                }
            }
        }
        $this->db()->table('gdb_registered')->whereIn('layer_id', $ids)->delete();
        unset($this->memo['registered']);
    }

    // ---------------------------------------------------------------------------------------------- reading

    /**
     * The layer as the version sees it (now, or as at state $at): [key => feature] where a feature is
     * ['g' => geometry, 'v' => values, 'by' => name, 'uid' => user id, 'at' => when, 'plan' => plan id].
     */
    public function read(object $v, int $layerId, ?int $at = null): array
    {
        if ((int) $v->id === self::DEFAULT_ID) {
            return $this->readDefault($layerId, $at);
        }
        $parent = $this->findOrFail((int) $v->parent_id);
        $base = $at === null ? (int) $v->base_state_id : $this->baseAt($v, $at);
        $view = $this->read($parent, $layerId, $base);
        foreach ($this->latestRows((int) $v->id, $layerId, $at) as $key => $row) {
            if ($row->op === 'clear') {
                continue;                                   // no change of its own: the parent's feature
            }
            if ($row->op === 'delete') {
                unset($view[$key]);
            } else {
                $view[$key] = $this->rowFeature($row);
            }
        }

        return $view;
    }

    /** DEFAULT now (the rows), or as at a state: each change posted after it put back as it was before. */
    public function readDefault(int $layerId, ?int $at = null): array
    {
        $view = [];
        foreach (Feature::where('survey_feature_layer_id', $layerId)->orderBy('id')->get() as $f) {
            $view['f' . $f->id] = ['g' => $f->geometry, 'v' => (array) ($f->attribute_values ?: []), 'by' => $f->created_by_name,
                'uid' => $f->created_by ?? null, 'at' => optional($f->created_at)->format('d M Y H:i'), 'plan' => $f->survey_plan_upload_id];
        }
        if ($at === null) {
            return $view;
        }
        $seen = [];
        foreach ($this->db()->table('gdb_edits')->where('version_id', self::DEFAULT_ID)->where('layer_id', $layerId)->where('state_id', '>', $at)
                     ->orderBy('state_id')->orderBy('id')->get() as $row) {
            if (isset($seen[$row->feature_key])) {
                continue;
            }
            $seen[$row->feature_key] = true;
            if ($row->before_exists) {
                $view[$row->feature_key] = ['g' => json_decode((string) $row->before_geometry, true), 'v' => (array) json_decode((string) $row->before_values, true),
                    'by' => $view[$row->feature_key]['by'] ?? null, 'uid' => $view[$row->feature_key]['uid'] ?? null, 'at' => $view[$row->feature_key]['at'] ?? null, 'plan' => null];
            } else {
                unset($view[$row->feature_key]);
            }
        }

        return $view;
    }

    /** The version's own changes still standing (latest per feature, "clear" dropped): [key => feature|null (deleted)]. */
    public function overrides(object $v, int $layerId): array
    {
        $out = [];
        foreach ($this->latestRows((int) $v->id, $layerId, null) as $key => $row) {
            if ($row->op !== 'clear') {
                $out[$key] = $row->op === 'delete' ? null : $this->rowFeature($row);
            }
        }

        return $out;
    }

    /** The version's base as at a state: set when it was made and at each reconcile / post. */
    public function baseAt(object $v, int $at): int
    {
        $b = $this->db()->table('gdb_states')->where('version_id', $v->id)->whereNotNull('base_state_id')->where('id', '<=', $at)->max('base_state_id');

        return (int) ($b ?? $v->base_state_id);
    }

    private function latestRows(int $versionId, int $layerId, ?int $at): array
    {
        $q = $this->db()->table('gdb_edits')->where('version_id', $versionId)->where('layer_id', $layerId);
        if ($at !== null) {
            $q->where('state_id', '<=', $at);
        }
        $out = [];
        foreach ($q->orderBy('state_id')->orderBy('id')->get() as $row) {
            $out[$row->feature_key] = $row;
        }

        return $out;
    }

    private function rowFeature(object $row): array
    {
        return ['g' => json_decode((string) $row->geometry, true), 'v' => (array) json_decode((string) $row->attribute_values, true),
            'by' => $row->user_name, 'uid' => $row->user_id, 'at' => $row->created_at ? date('d M Y H:i', strtotime((string) $row->created_at)) : null,
            'plan' => $row->survey_plan_upload_id];
    }

    public static function same(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return json_encode($a['g']) === json_encode($b['g']) && json_encode(self::sortKeys($a['v'])) === json_encode(self::sortKeys($b['v']));
    }

    private static function sortKeys(array $v): array
    {
        ksort($v);

        return $v;
    }

    public static function keyToId(string $key): int
    {
        return $key[0] === 'n' ? -(int) substr($key, 1) : (int) substr($key, 1);
    }

    public static function idToKey(int $id): string
    {
        return $id < 0 ? 'n' . (-$id) : 'f' . $id;
    }

    // ---------------------------------------------------------------------------------------------- editing

    /** One change made in a version: insert (no key), update or delete. Returns [key, feature|null]. */
    public function edit(object $v, Layer $l, string $op, ?string $key, ?array $geometry, ?array $values, $user, ?int $plan = null): array
    {
        $this->assertEditable($v, $l, $user);
        $view = $op === 'insert' ? [] : $this->read($v, (int) $l->id);
        if ($op !== 'insert' && ! isset($view[$key])) {
            throw ValidationException::withMessages(['feature' => 'That feature is not in this version (it may have been deleted).']);
        }
        if ($op === 'update') {
            $geometry ??= $view[$key]['g'];
            $values ??= $view[$key]['v'];
        }

        return $this->db()->transaction(function () use ($v, $l, $op, $key, $geometry, $values, $user, $plan) {
            $s = $this->state((int) $v->id, 'edit', $user, "{$op} in layer {$l->id}");
            $id = $this->db()->table('gdb_edits')->insertGetId([
                'version_id' => $v->id, 'state_id' => $s, 'layer_id' => $l->id, 'feature_key' => $key ?? 'pending', 'op' => $op,
                'geometry' => $op === 'delete' ? null : json_encode($geometry), 'attribute_values' => $op === 'delete' ? null : json_encode($values ?? []),
                'survey_plan_upload_id' => $plan, 'user_id' => $this->staffId($user), 'user_name' => $this->ownerName($user), 'created_at' => now(),
            ]);
            if ($key === null) {
                $key = 'n' . $id;
                $this->db()->table('gdb_edits')->where('id', $id)->update(['feature_key' => $key]);
            }
            $this->db()->table('gdb_versions')->where('id', $v->id)->update(['state_id' => $s, 'updated_at' => now()]);

            return [$key, $op === 'delete' ? null : $this->rowFeature($this->db()->table('gdb_edits')->where('id', $id)->first())];
        });
    }

    private function assertEditable(object $v, Layer $l, $user): void
    {
        if (! $this->isRegistered((int) $l->id)) {
            throw ValidationException::withMessages(['layer' => 'This layer is not registered as versioned: it is edited directly.']);
        }
        if ((int) $v->id === self::DEFAULT_ID) {
            throw ValidationException::withMessages(['version' => 'DEFAULT is protected: Change Version to your own version to edit; a Super Admin posts it to DEFAULT.']);
        }
        if (! $this->canEdit($v, $user)) {
            throw ValidationException::withMessages(['version' => "You cannot edit {$this->fullName($v)} (its access is {$v->access})."]);
        }
        if ($v->is_locked) {
            throw ValidationException::withMessages(['version' => 'This version is being reconciled or posted: try again in a moment.']);
        }
    }

    // ---------------------------------------------------------------------------------------------- reconcile / post

    /**
     * Reconcile the version with its parent (the target). $policy: 'target' or 'edit' (who wins a conflict).
     * With $abortOnConflict nothing changes when there is a conflict. Returns a summary with the conflicts.
     */
    /** gdb_settings: post every save in a version straight to DEFAULT (on unless switched off). */
    public const AUTO_POST_KEY = 'versions.auto_post';

    public static function autoPostOn(): bool
    {
        try {
            $v = DB::connection('gdb')->table('gdb_settings')->where('key', self::AUTO_POST_KEY)->value('value');
        } catch (\Throwable $e) {
            return false;
        }

        return $v === null || $v === '1' || $v === 'on';
    }

    /**
     * After every save in a version (Kunle and the user, 2026-11-30: "whatever they do, let it sync automatically in case
     * they don't click that reconcile button"; DEFAULT sees what everybody is doing): Reconcile with DEFAULT, stopping on
     * a conflict, then Post. A conflict (the same shape changed in DEFAULT meanwhile) holds the version for a manual
     * Reconcile; nothing is lost. Only versions made from DEFAULT. Returns what happened, or null when not tried.
     */
    public function autoPost(object $v, $user): ?array
    {
        if (! self::autoPostOn() || (int) $v->id === self::DEFAULT_ID || (int) $v->parent_id !== self::DEFAULT_ID) {
            return null;
        }
        try {
            $r = $this->reconcile($v, 'target', true, $user);
            if (! empty($r['aborted'])) {
                \Illuminate\Support\Facades\Log::info('Survey gdb auto post held: conflicts', ['version' => $v->id, 'conflicts' => count($r['conflicts'] ?? [])]);

                return ['posted' => 0, 'held' => count($r['conflicts'] ?? [])];
            }
            $p = $this->post($this->findOrFail((int) $v->id), $user, true);
            \Illuminate\Support\Facades\Log::info('Survey gdb auto post', ['version' => $v->id, 'result' => $p]);

            return $p + ['held' => 0];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Survey gdb auto post failed', ['version' => $v->id, 'error' => $e->getMessage()]);

            return ['posted' => 0, 'error' => $e->getMessage()];
        }
    }

    public function reconcile(object $v, string $policy, bool $abortOnConflict, $user, string $definition = 'object'): array
    {
        if ((int) $v->id === self::DEFAULT_ID) {
            throw ValidationException::withMessages(['version' => 'DEFAULT has no parent to reconcile with.']);
        }
        if (! $this->canManage($v, $user) && ! $this->canEdit($v, $user)) {
            throw ValidationException::withMessages(['version' => 'Only the version\'s owner or a Super Admin can reconcile it.']);
        }
        $policy = $policy === 'edit' ? 'edit' : 'target';
        $byAttribute = $definition === 'attribute';
        $target = $this->findOrFail((int) $v->parent_id);
        $conflicts = [];
        $merged = [];                                             // By Attribute: both sides' changes to different fields
        $pulled = 0;
        foreach ($this->registered() as $layerId) {
            $mine = $this->overrides($v, $layerId);
            $ancestor = $this->read($target, $layerId, (int) $v->base_state_id);
            $now = $this->read($target, $layerId);
            foreach (array_unique(array_merge(array_keys($ancestor), array_keys($now))) as $key) {
                $a = $ancestor[$key] ?? null;
                $t = $now[$key] ?? null;
                if (self::same($a, $t)) {
                    continue;                                     // the target did not change it
                }
                $pulled++;
                if (! array_key_exists($key, $mine)) {
                    continue;                                     // only the target changed it: it comes in
                }
                $e = $mine[$key];
                if (self::same($e, $a) || self::same($e, $t)) {
                    continue;                                     // the same change on both sides, or no change here
                }
                // By Attribute (by column, as ArcGIS): an update on both sides is a conflict only when both changed the
                // same field (the shape counts as a field). Otherwise the two sets of changes are merged.
                if ($byAttribute && $e !== null && $t !== null && $a !== null && ($m = self::mergeByAttribute($a, $e, $t)) !== null) {
                    $merged[] = [$layerId, $key, $m];
                    continue;
                }
                $conflicts[] = ['layer_id' => $layerId, 'feature_key' => $key,
                    'kind' => $e === null ? 'delete-update' : ($t === null ? 'update-delete' : 'update-update'), 'edit' => $e, 'target' => $t, 'ancestor' => $a];
            }
        }

        $rec = ['version_id' => $v->id, 'target_id' => $target->id, 'from_state_id' => $v->base_state_id, 'policy' => $policy,
            'conflicts' => count($conflicts), 'user_id' => $this->staffId($user), 'user_name' => $this->ownerName($user), 'created_at' => now()];
        if ($conflicts && $abortOnConflict) {
            $this->db()->table('gdb_reconciles')->insert($rec + ['aborted' => true]);

            return ['reconciled' => false, 'aborted' => true, 'conflicts' => $conflicts, 'pulled' => $pulled, 'merged' => count($merged)];
        }

        return $this->locked($v, function () use ($v, $policy, $conflicts, $merged, $rec, $user, $pulled, $byAttribute) {
            return $this->db()->transaction(function () use ($v, $policy, $conflicts, $merged, $rec, $user, $pulled, $byAttribute) {
                $s = $this->state((int) $v->id, 'reconcile', $user, "Reconcile with {$rec['target_id']} ({$policy}" . ($byAttribute ? ', by attribute' : '') . ')', true);
                $recId = $this->db()->table('gdb_reconciles')->insertGetId($rec + ['to_state_id' => $s]);
                foreach ($merged as [$layerId, $key, $m]) {
                    $this->writeRow($v, $s, $layerId, $key, 'update', $m, $user);
                }
                foreach ($conflicts as $c) {
                    if ($policy === 'target') {
                        $this->writeRow($v, $s, $c['layer_id'], $c['feature_key'], 'clear', null, $user);
                    }
                    $this->db()->table('gdb_conflicts')->insert(['reconcile_id' => $recId, 'version_id' => $v->id, 'layer_id' => $c['layer_id'],
                        'feature_key' => $c['feature_key'], 'kind' => $c['kind'], 'edit_json' => json_encode($c['edit']), 'target_json' => json_encode($c['target']),
                        'ancestor_json' => json_encode($c['ancestor']), 'resolution' => $policy]);
                }
                $this->db()->table('gdb_versions')->where('id', $v->id)->update(['base_state_id' => $s, 'state_id' => $s, 'updated_at' => now()]);

                return ['reconciled' => true, 'aborted' => false, 'reconcile_id' => $recId, 'conflicts' => $conflicts, 'pulled' => $pulled, 'merged' => count($merged)];
            });
        });
    }

    /**
     * By Attribute: the ancestor with the edit version's changed fields and the target's changed fields, or null when
     * both changed the same field (or both the shape). Fields are compared as stored (JSON).
     */
    public static function mergeByAttribute(array $a, array $e, array $t): ?array
    {
        $enc = fn ($x) => json_encode($x);
        $av = (array) ($a['v'] ?? []);
        $ev = (array) ($e['v'] ?? []);
        $tv = (array) ($t['v'] ?? []);
        $eShape = $enc($e['g'] ?? null) !== $enc($a['g'] ?? null);
        $tShape = $enc($t['g'] ?? null) !== $enc($a['g'] ?? null);
        if ($eShape && $tShape) {
            return null;
        }
        $keys = array_unique(array_merge(array_keys($av), array_keys($ev), array_keys($tv)));
        $out = $av;
        foreach ($keys as $k) {
            $eCh = $enc($ev[$k] ?? null) !== $enc($av[$k] ?? null);
            $tCh = $enc($tv[$k] ?? null) !== $enc($av[$k] ?? null);
            if ($eCh && $tCh && $enc($ev[$k] ?? null) !== $enc($tv[$k] ?? null)) {
                return null;
            }
            if ($eCh) {
                $out[$k] = $ev[$k] ?? null;
            } elseif ($tCh) {
                $out[$k] = $tv[$k] ?? null;
            }
        }

        return ['g' => $eShape ? $e['g'] : $t['g'], 'v' => $out, 'by' => $e['by'] ?? null, 'uid' => $e['uid'] ?? null, 'at' => $e['at'] ?? null, 'plan' => $e['plan'] ?? null];
    }

    /**
     * Post: the version's changes into its parent. Needs a reconcile with nothing new on the parent since.
     * A Super Admin, or the version's owner (Kunle, 2026-11-30: "it's not only the admin"); $auto: the automatic post
     * after a save (autoPost), for whoever may edit the version.
     */
    public function post(object $v, $user, bool $auto = false): array
    {
        if (! $auto && ! $this->isSuperAdmin($user) && ! $this->isOwner($v, $user)) {
            throw ValidationException::withMessages(['version' => 'Only the version\'s owner or a Super Admin can post it.']);
        }
        if ((int) $v->id === self::DEFAULT_ID) {
            throw ValidationException::withMessages(['version' => 'DEFAULT has no parent to post to.']);
        }
        $target = $this->findOrFail((int) $v->parent_id);
        if ((int) $v->base_state_id < (int) $target->state_id) {
            throw ValidationException::withMessages(['version' => "{$this->fullName($target)} has changed since this version was last reconciled: Reconcile first."]);
        }
        $changes = [];
        foreach ($this->registered() as $layerId) {
            $parentView = $this->read($target, $layerId, (int) $v->base_state_id);
            foreach ($this->overrides($v, $layerId) as $key => $f) {
                if (! self::same($f, $parentView[$key] ?? null)) {
                    $changes[] = [$layerId, $key, $f];
                }
            }
        }

        return $this->locked($v, fn () => $this->db()->transaction(function () use ($v, $target, $changes, $user) {
            $s = $this->state((int) $target->id, 'post', $user, "Post from {$this->fullName($v)}");
            $done = ['inserted' => 0, 'updated' => 0, 'deleted' => 0];
            if ((int) $target->id === self::DEFAULT_ID) {
                DB::connection('sqlsrv')->transaction(function () use ($changes, $s, $user, &$done) {
                    $ids = []; $rows = [];
                    foreach ($changes as [$layerId, $key, $f]) {
                        $this->postToDefault($s, $layerId, $key, $f, $user, $done, $ids, $rows);
                    }
                    $this->resolveKeys($ids, $rows);
                });
            } else {
                foreach ($changes as [$layerId, $key, $f]) {
                    $this->writeRow($target, $s, $layerId, $key, $f === null ? 'delete' : 'update', $f, $user);
                    $done[$f === null ? 'deleted' : 'updated']++;
                }
            }
            $this->db()->table('gdb_versions')->where('id', $target->id)->update(['state_id' => $s, 'updated_at' => now()]);
            // The version now matches its parent: its own changes are cleared and its base is the post.
            foreach ($changes as [$layerId, $key]) {
                $this->writeRow($v, $s, $layerId, $key, 'clear', null, $user);
            }
            $this->db()->table('gdb_states')->where('id', $s)->update(['base_state_id' => null]);
            $vs = $this->state((int) $v->id, 'post', $user, "Posted to {$this->fullName($target)}", true);
            $this->db()->table('gdb_versions')->where('id', $v->id)->update(['base_state_id' => $vs, 'state_id' => $vs, 'updated_at' => now()]);

            return ['posted' => count($changes)] + $done;
        }));
    }

    /**
     * A Super Admin's edit made straight on DEFAULT (DefaultEdits, 2026-11-30), kept as a Post keeps it: one DEFAULT
     * state, and per change the feature as it was before. Versions then need a Reconcile before they Post. Changes to
     * layers not registered as versioned are left out. Returns how many were kept.
     *
     * @param array<int, array{layer:int, id:int, op:string, before:?array, after:?array}> $rows
     */
    /** $system: KLAES itself made the change (the nightly allottee refresh, 2026-12-03), recorded as "KLAES", no person. */
    public function logDefaultEdit($user, string $note, array $rows, bool $system = false): int
    {
        $rows = array_values(array_filter($rows, fn ($r) => $this->isRegistered((int) $r['layer'])));
        if (! $rows) {
            return 0;
        }
        if (! $system && ! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['version' => 'DEFAULT is protected: only a Super Admin edits it directly.']);
        }

        return $this->db()->transaction(function () use ($user, $note, $rows) {
            $s = $this->state(self::DEFAULT_ID, 'edit', $user, $note);
            $now = now();
            $out = array_map(fn ($r) => ['version_id' => self::DEFAULT_ID, 'state_id' => $s, 'layer_id' => $r['layer'], 'feature_key' => 'f' . $r['id'], 'op' => $r['op'],
                'geometry' => $r['after'] ? json_encode($r['after']['g']) : null, 'attribute_values' => $r['after'] ? json_encode($r['after']['v']) : null,
                'before_exists' => $r['before'] !== null, 'before_geometry' => $r['before'] ? json_encode($r['before']['g']) : null,
                'before_values' => $r['before'] ? json_encode($r['before']['v']) : null, 'from_key' => null, 'survey_plan_upload_id' => null,
                'user_id' => $this->staffId($user), 'user_name' => $this->ownerName($user), 'created_at' => $now], $rows);
            foreach (array_chunk($out, 100) as $ch) {
                $this->db()->table('gdb_edits')->insert($ch);
            }
            $this->db()->table('gdb_versions')->where('id', self::DEFAULT_ID)->update(['state_id' => $s, 'updated_at' => $now]);

            return count($out);
        });
    }

    /**
     * Plot Fabric keys (2026-11-28): a plot, point or line made in a version carries the others' keys as negative
     * version ids ("n12" = -12) until it reaches DEFAULT. Once every change is posted, those become the real OBJECTIDs.
     *
     * @param array<string,int> $ids  version key ("n12") => the OBJECTID it got
     * @param array<int,Feature> $rows the rows this post wrote
     */
    private function resolveKeys(array $ids, array $rows): void
    {
        if (! $ids) return;
        foreach ($rows as $row) {
            $vals = (array) ($row->attribute_values ?: []);
            $changed = false;
            foreach (Layer::REF_KEYS as $k) {
                $x = $vals[$k] ?? null;
                if (is_numeric($x) && (int) $x < 0 && isset($ids['n' . (-(int) $x)])) { $vals[$k] = $ids['n' . (-(int) $x)]; $changed = true; }
            }
            if ($changed) { $row->attribute_values = $vals; $row->save(); }
        }
    }

    private function postToDefault(int $s, int $layerId, string $key, ?array $f, $user, array &$done, array &$ids = [], array &$rows = []): void
    {
        $row = $key[0] === 'f' ? Feature::withTrashed()->where('survey_feature_layer_id', $layerId)->whereKey((int) substr($key, 1))->first() : null;
        $before = $row && ! $row->trashed() ? ['g' => $row->geometry, 'v' => (array) ($row->attribute_values ?: [])] : null;
        $log = ['version_id' => self::DEFAULT_ID, 'state_id' => $s, 'layer_id' => $layerId, 'before_exists' => $before !== null,
            'before_geometry' => $before ? json_encode($before['g']) : null, 'before_values' => $before ? json_encode($before['v']) : null,
            'user_id' => $this->staffId($user), 'user_name' => $this->ownerName($user), 'created_at' => now()];
        if ($f === null) {
            if ($row && ! $row->trashed()) {
                $row->delete();
                $this->db()->table('gdb_edits')->insert($log + ['feature_key' => $key, 'op' => 'delete']);
                $done['deleted']++;
            }

            return;
        }
        if ($row) {
            if ($row->trashed()) {
                $row->restore();
            }
            $row->geometry = $f['g'];
            $row->attribute_values = $f['v'];
            $row->save();
            $rows[] = $row;
            $this->db()->table('gdb_edits')->insert($log + ['feature_key' => $key, 'op' => 'update', 'geometry' => json_encode($f['g']), 'attribute_values' => json_encode($f['v'])]);
            $done['updated']++;

            return;
        }
        $new = Feature::create(['survey_feature_layer_id' => $layerId, 'geometry' => $f['g'], 'attribute_values' => $f['v'],
            'survey_plan_upload_id' => $f['plan'] ?? null, 'created_by_name' => mb_substr((string) ($f['by'] ?? $this->ownerName($user)), 0, 255),
            // The KLAES user who drew it in the version (null for a portal surveyor), so it stays theirs on DEFAULT (2026-12-01).
            'created_by' => $f['uid'] ?? null]);
        $ids[$key] = (int) $new->id;
        $rows[] = $new;
        $this->db()->table('gdb_edits')->insert(array_merge($log, ['feature_key' => 'f' . $new->id, 'op' => 'insert', 'before_exists' => false,
            'geometry' => json_encode($f['g']), 'attribute_values' => json_encode($f['v']), 'from_key' => $key]));
        $done['inserted']++;
    }

    // ---------------------------------------------------------------------------------------------- conflicts / changes

    public function conflicts(object $v): array
    {
        $rec = $this->db()->table('gdb_reconciles')->where('version_id', $v->id)->where('aborted', false)->orderByDesc('id')->first();
        if (! $rec) {
            return ['reconcile' => null, 'conflicts' => []];
        }

        return ['reconcile' => $rec, 'conflicts' => $this->db()->table('gdb_conflicts')->where('reconcile_id', $rec->id)->orderBy('layer_id')->orderBy('id')->get()
            ->map(fn ($c) => ['id' => (int) $c->id, 'layer_id' => (int) $c->layer_id, 'feature_key' => $c->feature_key, 'fid' => self::keyToId($c->feature_key),
                'kind' => $c->kind, 'edit' => json_decode((string) $c->edit_json, true), 'target' => json_decode((string) $c->target_json, true),
                'ancestor' => json_decode((string) $c->ancestor_json, true), 'resolution' => $c->resolution])->all()];
    }

    /** Conflicts window > Replace With: the edit version's, the target's or the common ancestor's feature. */
    public function resolve(object $v, int $conflictId, string $with, $user): array
    {
        $c = $this->db()->table('gdb_conflicts')->where('version_id', $v->id)->where('id', $conflictId)->first();
        if (! $c) {
            throw ValidationException::withMessages(['conflict' => 'That conflict is not in this version.']);
        }
        if (! in_array($with, ['edit', 'target', 'ancestor'], true)) {
            throw ValidationException::withMessages(['with' => 'Choose edit, target or ancestor.']);
        }
        $layer = Layer::findOrFail((int) $c->layer_id);
        $this->assertEditable($v, $layer, $user);

        return $this->db()->transaction(function () use ($v, $c, $with, $user) {
            $s = $this->state((int) $v->id, 'edit', $user, "Conflict {$c->id}: replace with {$with}");
            if ($with === 'target') {
                $this->writeRow($v, $s, (int) $c->layer_id, $c->feature_key, 'clear', null, $user);
            } else {
                $f = json_decode((string) ($with === 'edit' ? $c->edit_json : $c->ancestor_json), true);
                $this->writeRow($v, $s, (int) $c->layer_id, $c->feature_key, $f === null ? 'delete' : 'update', $f, $user);
            }
            $this->db()->table('gdb_conflicts')->where('id', $c->id)->update(['resolution' => $with, 'resolved_by' => $this->staffId($user), 'resolved_at' => now()]);
            $this->db()->table('gdb_versions')->where('id', $v->id)->update(['state_id' => $s, 'updated_at' => now()]);

            return ['resolution' => $with];
        });
    }

    /** Version Changes: the version against its parent as at its base (inserted / updated / deleted, per layer). */
    public function changes(object $v): array
    {
        if ((int) $v->id === self::DEFAULT_ID) {
            return [];
        }
        $target = $this->findOrFail((int) $v->parent_id);
        $out = [];
        foreach ($this->registered() as $layerId) {
            $parentView = $this->read($target, $layerId, (int) $v->base_state_id);
            foreach ($this->overrides($v, $layerId) as $key => $f) {
                $p = $parentView[$key] ?? null;
                if (self::same($f, $p)) {
                    continue;
                }
                $out[] = ['layer_id' => $layerId, 'feature_key' => $key, 'fid' => self::keyToId($key),
                    'change' => $f === null ? 'deleted' : ($p === null ? 'inserted' : 'updated'), 'feature' => $f, 'before' => $p];
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------------- sessions

    public function touch(object $v, $user, string $client = 'web', ?string $machine = null, bool $editing = false): void
    {
        if (! $user) {
            return;
        }
        try {
            // A portal surveyor has no KLAES user id: kept as user 0 with their account in the client ("sg:<id>").
            $key = self::isPortal($user) ? ['user_id' => 0, 'client' => mb_substr('sg:' . $user->id, 0, 20)] : ['user_id' => $user->id, 'client' => $client];
            $this->db()->table('gdb_sessions')->updateOrInsert($key + ['version_id' => $v->id],
                ['user_name' => $this->ownerName($user), 'machine' => $machine ? mb_substr($machine, 0, 128) : null, 'editing' => $editing, 'last_seen' => now()]);
        } catch (\Throwable $e) {
            // who is connected is a nicety: never fail a read for it
        }
    }

    /** Geodatabase Administration > Connections: seen in the last 30 minutes. Locks: those editing. */
    public function sessions(): array
    {
        return $this->db()->table('gdb_sessions')->where('last_seen', '>=', now()->subMinutes(30))->orderByDesc('last_seen')->get()->all();
    }

    // ---------------------------------------------------------------------------------------------- historical versions

    /**
     * Historical versions (ArcGIS): DEFAULT as it stood at a moment, read only. A historical marker is a named moment;
     * any date and time can be read too. DEFAULT's history starts when a layer was registered: posts keep each feature
     * as it was before (gdb_edits rows of DEFAULT).
     */
    public function markers(): array
    {
        return $this->db()->table('gdb_historical_markers')->orderByDesc('moment')->get()->all();
    }

    public function createMarker(string $name, ?string $description, ?string $moment, $user): object
    {
        if (! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['marker' => 'Only a Super Admin makes historical markers.']);
        }
        $name = trim($name);
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_ -]{0,63}$/', $name)) {
            throw ValidationException::withMessages(['name' => 'A marker name starts with a letter and has letters, numbers, spaces, _ or - (up to 64).']);
        }
        if ($this->db()->table('gdb_historical_markers')->whereRaw('LOWER(name) = ?', [strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => "There is already a marker named {$name}."]);
        }
        $at = $moment ? \Carbon\Carbon::parse($moment) : now();
        if ($at->isFuture()) {
            throw ValidationException::withMessages(['moment' => 'A historical marker is a moment that has passed.']);
        }
        $id = $this->db()->table('gdb_historical_markers')->insertGetId(['name' => $name, 'description' => $description !== null ? mb_substr($description, 0, 255) : null,
            'state_id' => $this->stateAt($at), 'moment' => $at, 'created_by' => $this->staffId($user), 'created_by_name' => $this->ownerName($user), 'created_at' => now()]);

        return $this->db()->table('gdb_historical_markers')->where('id', $id)->first();
    }

    public function deleteMarker(int $id, $user): void
    {
        if (! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['marker' => 'Only a Super Admin deletes historical markers.']);
        }
        $this->db()->table('gdb_historical_markers')->where('id', $id)->delete();
    }

    /** The last state at or before a moment (0 = before any state). */
    public function stateAt(\DateTimeInterface $at): int
    {
        return (int) ($this->db()->table('gdb_states')->where('created_at', '<=', $at)->max('id') ?? 0);
    }

    /** DEFAULT as at a historical marker or a moment: the state read, and a label. */
    public function historical(?int $markerId, ?string $moment): array
    {
        if ($markerId) {
            $m = $this->db()->table('gdb_historical_markers')->where('id', $markerId)->first();
            if (! $m) {
                throw ValidationException::withMessages(['historical' => 'That historical marker does not exist.']);
            }

            return ['state' => (int) $m->state_id, 'label' => 'Historical: ' . $m->name, 'moment' => (string) $m->moment];
        }
        $at = \Carbon\Carbon::parse((string) $moment);

        return ['state' => $this->stateAt($at), 'label' => 'Historical: ' . $at->format('d M Y H:i'), 'moment' => $at->toDateTimeString()];
    }

    // ---------------------------------------------------------------------------------------------- compress

    /**
     * Compress (Super Admin), as ArcGIS's: removes the rows no version needs any more, never a version's current view.
     *  - DEFAULT's before-images older than every child base and every historical marker (read only after those).
     *  - A version's change superseded by a later change to the same feature, both before every child's base.
     *  - States nothing refers to (no edit, no version, reconcile or marker; not a base marker).
     * Returns what was removed.
     */
    public function compress($user): array
    {
        if (! $this->isSuperAdmin($user)) {
            throw ValidationException::withMessages(['compress' => 'Only a Super Admin compresses the geodatabase.']);
        }
        $db = $this->db();
        $versions = $db->table('gdb_versions')->whereNull('deleted_at')->get();
        $out = ['edits' => 0, 'default_history' => 0, 'states' => 0];

        return $db->transaction(function () use ($db, $versions, &$out) {
            foreach ($versions as $v) {
                // The oldest state anyone still reads this version at: a child's base (and, for DEFAULT, a marker).
                $refs = $versions->where('parent_id', $v->id)->pluck('base_state_id')->map(fn ($x) => (int) $x)->all();
                // A replica is compared with its version as last sent to the computer.
                $refs = array_merge($refs, $db->table('gdb_replicas')->where('version_id', $v->id)->where('status', 'out')->pluck('checkout_state_id')->map(fn ($x) => (int) $x)->all());
                if ((int) $v->id === self::DEFAULT_ID) {
                    $refs = array_merge($refs, $db->table('gdb_historical_markers')->pluck('state_id')->map(fn ($x) => (int) $x)->all());
                    $floor = $refs ? min($refs) : (int) $v->state_id;
                    $out['default_history'] += $db->table('gdb_edits')->where('version_id', self::DEFAULT_ID)->where('state_id', '<=', $floor)->delete();
                    continue;
                }
                $floor = $refs ? min($refs) : PHP_INT_MAX;
                // Latest row per feature at or before the floor; older ones before it are not read by anyone.
                $rows = $db->table('gdb_edits')->where('version_id', $v->id)->where('state_id', '<=', min($floor, (int) $v->state_id))
                    ->orderBy('state_id')->orderBy('id')->get(['id', 'layer_id', 'feature_key']);
                $last = [];
                foreach ($rows as $r) {
                    $last[$r->layer_id . '|' . $r->feature_key] = (int) $r->id;
                }
                $drop = $rows->filter(fn ($r) => $last[$r->layer_id . '|' . $r->feature_key] !== (int) $r->id)->pluck('id')->all();
                foreach (array_chunk($drop, 1000) as $ch) {
                    $out['edits'] += $db->table('gdb_edits')->whereIn('id', $ch)->delete();
                }
            }
            // A deleted version's rows are not read by anyone.
            $gone = $db->table('gdb_versions')->whereNotNull('deleted_at')->pluck('id')->all();
            foreach (array_chunk($gone, 500) as $ch) {
                $out['edits'] += $db->table('gdb_edits')->whereIn('version_id', $ch)->delete();
            }
            $keep = $db->table('gdb_versions')->whereNull('deleted_at')->get(['base_state_id', 'state_id'])
                ->flatMap(fn ($v) => [(int) $v->base_state_id, (int) $v->state_id])
                ->merge($db->table('gdb_historical_markers')->pluck('state_id'))
                ->merge($db->table('gdb_reconciles')->pluck('from_state_id'))->merge($db->table('gdb_reconciles')->whereNotNull('to_state_id')->pluck('to_state_id'))
                ->merge($db->table('gdb_replicas')->pluck('checkout_state_id'))
                ->map(fn ($x) => (int) $x)->unique()->values()->all();
            $used = $db->table('gdb_edits')->distinct()->pluck('state_id')->map(fn ($x) => (int) $x)->all();
            $cands = $db->table('gdb_states')->whereNull('base_state_id')->pluck('id')->map(fn ($x) => (int) $x)->all();
            $drop = array_values(array_diff($cands, $keep, $used));
            foreach (array_chunk($drop, 1000) as $ch) {
                $out['states'] += $db->table('gdb_states')->whereIn('id', $ch)->delete();
            }

            return $out;
        });
    }

    // ---------------------------------------------------------------------------------------------- internals

    private function state(int $versionId, string $kind, $user, ?string $note = null, bool $isBase = false): int
    {
        $id = $this->db()->table('gdb_states')->insertGetId(['version_id' => $versionId, 'kind' => $kind, 'user_id' => $this->staffId($user),
            'user_name' => $this->ownerName($user), 'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'created_at' => now()]);
        if ($isBase) {
            $this->db()->table('gdb_states')->where('id', $id)->update(['base_state_id' => $id]);
        }

        return (int) $id;
    }

    private function writeRow(object $v, int $s, int $layerId, string $key, string $op, ?array $f, $user): void
    {
        $this->db()->table('gdb_edits')->insert(['version_id' => $v->id, 'state_id' => $s, 'layer_id' => $layerId, 'feature_key' => $key, 'op' => $op,
            'geometry' => $f ? json_encode($f['g']) : null, 'attribute_values' => $f ? json_encode($f['v']) : null,
            'survey_plan_upload_id' => $f['plan'] ?? null, 'user_id' => $this->staffId($user), 'user_name' => $this->ownerName($user), 'created_at' => now()]);
    }

    private function locked(object $v, callable $fn)
    {
        $this->db()->table('gdb_versions')->where('id', $v->id)->update(['is_locked' => true]);
        try {
            return $fn();
        } finally {
            $this->db()->table('gdb_versions')->where('id', $v->id)->update(['is_locked' => false]);
        }
    }

    private function ownerName($user): string
    {
        if (! $user) {
            return 'KLAES';
        }
        // Short, as AutoVersions names it (user, 2026-12-04: 11 characters); an e-mail login keeps the part before the @.
        $key = (self::isPortal($user) ? 'p' : 'u') . $user->id;

        return $this->memo['owner'][$key] ??= (self::isPortal($user) ? 'SG_' : '') . AutoVersions::shortName($user);   // SG_: never shares an owner name with a KLAES user's
    }
}
