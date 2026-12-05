<?php

namespace App\Services\Survey\Gdb;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\PlottingLayers;
use App\Models\Survey\SurveyPlanUpload as Plan;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Replication (Kunle, Recording 107: "a copy on your own PC for the weekend"; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md
 * phase 4), as ArcGIS's check-out / two-way replica:
 *
 *  - Create Replica: a new private version (a child of the version chosen) is made for the replica and the feature
 *    classes picked (registered as versioned) are sent to the computer, which writes them into a File Geodatabase
 *    with a KLAES_FID field on every record. Nothing is locked: others keep working online.
 *  - Edit the .gdb anywhere (ArcMap, QGIS, the desktop app), offline.
 *  - Synchronize Changes: the .gdb's records are sent back. Against the replica as it was sent (its checkout state):
 *    a record whose KLAES_FID is gone was deleted; one without a KLAES_FID is new; one whose shape or values differ
 *    was changed. The changes become edits in the replica's version; optionally it is then reconciled with its parent
 *    (others' posted work comes in). The replica as it now stands is sent back to replace the .gdb.
 *  - A Super Admin posts the replica's version as any other. Unregister Replica ends it (the version stays).
 *  - Pictures (2026-11-27): a picture field goes into the .gdb as text, the picture's file name; the pictures sit in
 *    Replica_<name>_Pictures beside it. On Synchronize the name KLAES gave = unchanged, blank = removed, a new file name
 *    = a new picture, sent first with uploadPicture().
 */
class Replicas
{
    public const FID_FIELD = 'KLAES_FID';

    public function __construct(private Versions $vs, private PlottingLayers $plotting)
    {
    }

    private function db()
    {
        return DB::connection('gdb');
    }

    public function find(int $id): ?object
    {
        return $this->db()->table('gdb_replicas')->where('id', $id)->first();
    }

    /** A replica belongs to a KLAES user, or (2026-11-27) to a KN-MLPP-SG portal account (owner_user_id null). */
    public function isOwner(object $r, $user): bool
    {
        if (! $user) {
            return false;
        }

        return Versions::isPortal($user)
            ? (int) ($r->owner_portal_account_id ?? 0) === (int) $user->id
            : empty($r->owner_portal_account_id) && (int) $r->owner_user_id === (int) $user->id;
    }

    public function forUser($user): array
    {
        $q = $this->db()->table('gdb_replicas')->orderByDesc('id');
        if (Versions::isPortal($user)) {
            $q->where('owner_portal_account_id', $user->id);   // a surveyor sees only their own
        } elseif (! $this->vs->isSuperAdmin($user)) {
            $q->whereNull('owner_portal_account_id')->where('owner_user_id', optional($user)->id);
        }

        return $q->get()->all();
    }

    public function owned(int $id, $user): object
    {
        $r = $this->find($id);
        if (! $r || (! $this->isOwner($r, $user) && ! (! Versions::isPortal($user) && $this->vs->isSuperAdmin($user)))) {
            throw ValidationException::withMessages(['replica' => 'That replica is not yours (or does not exist).']);
        }

        return $r;
    }

    public function create(string $name, int $parentId, array $layerIds, int $epsg, string $client, $user): object
    {
        $name = trim($name);
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $name)) {
            throw ValidationException::withMessages(['name' => 'A replica name starts with a letter and has only letters, numbers and _ (up to 41).']);
        }
        $layerIds = array_values(array_unique(array_map('intval', $layerIds)));
        if (! $layerIds) {
            throw ValidationException::withMessages(['layers' => 'Tick at least one feature class.']);
        }
        $layers = Layer::whereIn('id', $layerIds)->get();
        foreach ($layers as $l) {
            if ($l->isPlotting()) {
                throw ValidationException::withMessages(['layers' => "{$l->name}: tick its Points, Lines and Polygon instead."]);
            }
            if (! $this->vs->isRegistered((int) $l->id)) {
                throw ValidationException::withMessages(['layers' => "{$l->name} is not registered as versioned: a replica copies versioned feature classes only."]);
            }
        }
        if ($layers->count() !== count($layerIds)) {
            throw ValidationException::withMessages(['layers' => 'A feature class picked no longer exists.']);
        }
        $portal = Versions::isPortal($user);
        if ($portal && ! $this->portalColumns()) {
            throw ValidationException::withMessages(['replica' => 'Portal replicas are not set up on the server yet.']);
        }
        $mine = $this->db()->table('gdb_replicas')->where('status', 'out')->whereRaw('LOWER(name) = ?', [strtolower($name)]);
        if ($portal) {
            $mine->where('owner_portal_account_id', $user->id);
        } else {
            $mine->where('owner_user_id', optional($user)->id);
            if ($this->portalColumns()) $mine->whereNull('owner_portal_account_id');
        }
        if ($mine->exists()) {
            throw ValidationException::withMessages(['name' => "You already have a replica named {$name}."]);
        }
        $v = $this->vs->create($parentId, 'R_' . $name, "Replica {$name}", 'private', $user, null, true);
        $id = $this->db()->table('gdb_replicas')->insertGetId([
            'name' => $name, 'version_id' => $v->id, 'parent_version_id' => $v->parent_id, 'layer_ids' => json_encode($layerIds), 'epsg' => $epsg,
            'checkout_state_id' => (int) $v->state_id, 'status' => 'out', 'owner_user_id' => $portal ? null : optional($user)->id, 'owner_name' => $v->owner_name,
            'client' => $client === 'desktop' ? 'desktop' : ($portal ? 'portal' : 'web'), 'created_at' => now(), 'updated_at' => now(),
        ] + ($portal ? ['owner_portal_account_id' => (int) $user->id, 'owner_portal_company_id' => $user->company_id ? (int) $user->company_id : null] : []));

        return $this->find($id);
    }

    /** A stored feature picture (on the survey disk). */
    public static function isPicture($path): bool
    {
        return is_string($path) && str_starts_with($path, 'app/survey/feature-attachments/') && ! str_contains($path, '..')
            && Storage::disk(Plan::DISK)->exists($path);
    }

    /** The picture's file name in Replica_<name>_Pictures: <layer>_<fid>_<field>.<ext>. */
    public static function pictureName(Layer $l, int $fid, string $field, string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'jpg';

        return preg_replace('/[^A-Za-z0-9_-]/', '_', $l->name) . '_' . $fid . '_' . $field . '.' . $ext;
    }

    /** Where pictures sent back for a replica are kept (Synchronize takes only these as new pictures). */
    public static function uploadDir(object $rep): string
    {
        return 'app/survey/feature-attachments/replica-' . (int) $rep->id;
    }

    /** A picture from the replica's pictures folder, sent back before Synchronize. Returns its stored path. */
    public function uploadPicture(object $rep, UploadedFile $file): string
    {
        if ($rep->status !== 'out') {
            throw ValidationException::withMessages(['replica' => 'This replica was unregistered: create a new one.']);
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || $file->getSize() > 10 * 1024 * 1024 || ! str_starts_with((string) $file->getMimeType(), 'image/')) {
            throw ValidationException::withMessages(['file' => $file->getClientOriginalName() . ': a JPG, PNG or WEBP picture of at most 10 MB.']);
        }

        return Storage::disk(Plan::DISK)->putFileAs(self::uploadDir($rep) . '/' . now()->format('Y/m'), $file, Str::uuid() . '.' . $ext);
    }

    /** The replica's pictures as they stand, zipped as Replica_<name>_Pictures/<file> (null when it has none). */
    public function picturesZip(object $rep): ?string
    {
        $disk = Storage::disk(Plan::DISK);
        $v = $this->vs->findOrFail((int) $rep->version_id);
        $zipPath = tempnam(sys_get_temp_dir(), 'rpic');
        $z = new \ZipArchive();
        $z->open($zipPath, \ZipArchive::OVERWRITE);
        $n = 0;
        $dir = 'Replica_' . $rep->name . '_Pictures/';
        foreach (Layer::whereIn('id', json_decode((string) $rep->layer_ids, true) ?: [])->get() as $l) {
            $pics = array_column(array_filter((array) $l->fields, fn ($f) => $f['type'] === 'image'), 'name');
            if (! $pics) continue;
            foreach ($this->vs->read($v, (int) $l->id) as $key => $f) {
                foreach ($pics as $p) {
                    $path = ((array) $f['v'])[$p] ?? null;
                    if (self::isPicture($path)) {
                        $z->addFile($disk->path($path), $dir . self::pictureName($l, Versions::keyToId($key), $p, $path));
                        $n++;
                    }
                }
            }
        }
        $z->close();
        if (! $n) {
            @unlink($zipPath);

            return null;
        }

        return $zipPath;
    }

    private function portalColumns(): bool
    {
        static $ok = null;

        return $ok ??= \Illuminate\Support\Facades\Schema::connection('gdb')->hasColumn('gdb_replicas', 'owner_portal_account_id');
    }

    /** The replica's feature classes as its version holds them now (or as at a state): definitions + features. */
    public function data(object $r, ?int $at = null): array
    {
        $v = $this->vs->findOrFail((int) $r->version_id);
        $out = [];
        foreach (Layer::whereIn('id', json_decode((string) $r->layer_ids, true) ?: [])->orderBy('name')->get() as $l) {
            $pics = array_column(array_filter((array) $l->fields, fn ($f) => $f['type'] === 'image'), 'name');
            $feats = [];
            $pictures = [];
            foreach ($this->vs->read($v, (int) $l->id, $at) as $key => $f) {
                $fid = Versions::keyToId($key);
                $props = (array) $f['v'];
                // A picture (2026-11-27) goes as its file name in Replica_<name>_Pictures beside the .gdb.
                foreach ($pics as $n) {
                    $path = $props[$n] ?? null;
                    $props[$n] = null;
                    if (self::isPicture($path)) {
                        $props[$n] = self::pictureName($l, $fid, $n, $path);
                        $pictures[] = ['fid' => $fid, 'field' => $n, 'name' => $props[$n]];
                    }
                }
                $feats[] = ['fid' => $fid, 'geometry' => $l->isTable() ? null : $f['g'], 'properties' => $props];   // a table's rows: no shape
            }
            $out[] = ['id' => (int) $l->id, 'name' => $l->name, 'alias' => $l->alias, 'geometry_type' => $l->geometry_type,
                'fields' => array_values(array_map(fn ($f) => $f['type'] === 'image'
                    ? ['name' => $f['name'], 'alias' => $f['alias'] ?? null, 'type' => 'text', 'length' => 255, 'picture' => true] : $f, (array) $l->fields)),
                'subtypes' => $l->subtypes ?: null, 'feature_dataset' => $l->feature_dataset ?? null, 'features' => $feats, 'pictures' => $pictures];
        }

        return $out;
    }

    /**
     * Synchronize Changes. $layers: [layer id => [{fid?, geometry, properties}]] read from the .gdb (WGS84). Returns
     * what changed, the reconcile summary, and the replica's data to write back to the computer.
     */
    public function synchronize(object $r, array $layers, bool $reconcile, string $policy, $user): array
    {
        if ($r->status !== 'out') {
            throw ValidationException::withMessages(['replica' => 'This replica was unregistered: create a new one.']);
        }
        $v = $this->vs->findOrFail((int) $r->version_id);
        $ids = json_decode((string) $r->layer_ids, true) ?: [];
        $plan = [];
        $errors = [];
        $count = ['inserted' => 0, 'updated' => 0, 'deleted' => 0];
        foreach ($ids as $lid) {
            if (! array_key_exists((string) $lid, $layers) && ! array_key_exists($lid, $layers)) {
                continue;   // a class not sent (not in the .gdb any more): left as it is, never read as all deleted
            }
            $l = Layer::find($lid);
            if (! $l) continue;
            $fields = (array) $l->fields;
            $sent = (array) ($layers[$lid] ?? $layers[(string) $lid]);
            $base = $this->vs->read($v, (int) $lid, (int) $r->checkout_state_id);
            $now = $this->vs->read($v, (int) $lid);
            $seen = [];
            foreach ($sent as $i => $f) {
                $parts = $l->isTable() ? [Layer::EMPTY_GEOMETRY] : $this->singleParts($f['geometry'] ?? null, $l->geometry_type);
                if (! $parts) { $errors[] = "{$l->name} record " . ($i + 1) . ': the shape is not a ' . $l->geometry_type . '.'; continue; }
                $fid = isset($f['fid']) && is_numeric($f['fid']) && (int) $f['fid'] !== 0 ? (int) $f['fid'] : null;
                $key = $fid !== null ? Versions::idToKey($fid) : null;
                $was = $key !== null && isset($base[$key]) ? (array) $base[$key]['v'] : [];
                [$vals, $err] = $this->values($fields, (array) ($f['properties'] ?? []), $l, $fid, $was, $r);
                foreach ($err as $e) $errors[] = "{$l->name} record " . ($i + 1) . ": {$e}";
                if ($key !== null && isset($base[$key]) && ! isset($seen[$key])) {
                    $seen[$key] = true;
                    $old = $base[$key];
                    $g = $parts[0];
                    $changed = ! self::sameShape($g, $old['g']) || ! self::sameValues($fields, $vals, (array) $old['v']);
                    if ($changed && isset($now[$key])) {
                        $plan[] = ['update', $l, $key, self::sameShape($g, $old['g']) ? null : $g, $vals + (array) $now[$key]['v'], (array) $now[$key]['v']];
                    }
                    foreach (array_slice($parts, 1) as $g2) $plan[] = ['insert', $l, null, $g2, $vals, null];   // a record made multi-part: the extra parts are new
                    continue;
                }
                foreach ($parts as $g) $plan[] = ['insert', $l, null, $g, $vals, null];
            }
            foreach ($base as $key => $_) {
                if (! isset($seen[$key]) && isset($now[$key])) $plan[] = ['delete', $l, $key, null, null, null];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['gdb' => array_slice($errors, 0, 25)]);
        }
        $manage = LayerManage::installed() ? app(LayerManage::class) : null;
        foreach ($plan as [$op, $l, $key, $g, $vals, $old]) {
            if ($vals !== null && $manage) $vals = $manage->stamp($l, $vals, $old, $user);
            $this->vs->edit($v, $l, $op, $key, $g, $vals, $user);
            $count[['insert' => 'inserted', 'update' => 'updated', 'delete' => 'deleted'][$op]]++;
        }
        $rec = null;
        if ($reconcile) {
            $rec = $this->vs->reconcile($this->vs->findOrFail((int) $v->id), $policy, false, $user);
        }
        $fresh = $this->vs->findOrFail((int) $v->id);
        $this->db()->table('gdb_replicas')->where('id', $r->id)->update(['checkout_state_id' => (int) $fresh->state_id, 'last_sync_at' => now(), 'updated_at' => now()]);

        return ['changes' => $count, 'reconcile' => $rec ? ['pulled' => $rec['pulled'], 'conflicts' => count($rec['conflicts'])] : null,
            'replica' => $this->find((int) $r->id), 'layers' => $this->data($this->find((int) $r->id))];
    }

    public function unregister(object $r): void
    {
        $this->db()->table('gdb_replicas')->where('id', $r->id)->update(['status' => 'unregistered', 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------------------------------------- comparing

    /**
     * A record's values from the .gdb. A picture field holds a file name: the name KLAES gave it = unchanged, blank =
     * removed, a picture sent back for this replica (uploadPicture) = the new one; anything else is refused.
     */
    private function values(array $fields, array $in, ?Layer $l = null, ?int $fid = null, array $was = [], ?object $rep = null): array
    {
        $out = [];
        $err = [];
        $byLower = [];
        foreach ($in as $k => $v) $byLower[strtolower((string) $k)] = $v;
        foreach ($fields as $f) {
            if (in_array($f['name'], array_column(LayerManage::TRACKING_FIELDS, 'name'), true)) continue;   // KLAES fills them
            $raw = $byLower[strtolower($f['name'])] ?? null;
            if ($f['type'] === 'image') {
                $raw = is_string($raw) ? trim($raw) : null;
                $old = $was[$f['name']] ?? null;
                if ($raw === null || $raw === '') {
                    $out[$f['name']] = null;
                } elseif ($l && $fid !== null && self::isPicture($old) && strcasecmp($raw, self::pictureName($l, $fid, $f['name'], $old)) === 0) {
                    $out[$f['name']] = $old;
                } elseif ($rep && str_starts_with($raw, self::uploadDir($rep) . '/') && self::isPicture($raw)) {
                    $out[$f['name']] = $raw;
                } else {
                    $err[] = (($f['alias'] ?? null) ?: $f['name']) . ": picture {$raw} is not in the replica's pictures folder.";
                    $out[$f['name']] = $old;
                }
                continue;
            }
            // A File Geodatabase gives dates with a time, and Yes / No as 0 / 1.
            if ($f['type'] === 'date' && is_string($raw) && preg_match('#^(\d{4})[-/](\d{2})[-/](\d{2})#', $raw, $m)) $raw = "{$m[1]}-{$m[2]}-{$m[3]}";
            [$val, $e] = $this->plotting->value($f, $raw);
            if ($e) $err[] = $e;
            $out[$f['name']] = $e ? null : $val;
        }

        return [$out, $err];
    }

    private function singleParts($g, string $type): array
    {
        if (! is_array($g)) return [];
        $multi = ['point' => 'MultiPoint', 'line' => 'MultiLineString', 'polygon' => 'MultiPolygon'][$type] ?? null;
        $one = ['point' => 'Point', 'line' => 'LineString', 'polygon' => 'Polygon'][$type] ?? null;
        $list = ($g['type'] ?? null) === $multi ? array_map(fn ($c) => ['type' => $one, 'coordinates' => $c], (array) ($g['coordinates'] ?? [])) : [$g];

        return array_values(array_filter(array_map(fn ($x) => $this->plotting->geometry($x, $type), $list)));
    }

    /** Values equal on the replica's fields (the tracking fields aside). */
    public static function sameValues(array $fields, array $a, array $b): bool
    {
        foreach ($fields as $f) {
            if (in_array($f['name'], array_column(LayerManage::TRACKING_FIELDS, 'name'), true)) continue;
            $x = $a[$f['name']] ?? null;
            $y = $b[$f['name']] ?? null;
            if (in_array($f['type'], ['integer', 'decimal'], true) && is_numeric($x) && is_numeric($y)) {
                if (abs((float) $x - (float) $y) > 1e-9 * max(1, abs((float) $x))) return false;
                continue;
            }
            if ($f['type'] === 'boolean') { if ((bool) $x !== (bool) $y) return false; continue; }
            if ((string) ($x ?? '') !== (string) ($y ?? '')) return false;
        }

        return true;
    }

    /**
     * Shapes equal to about a centimetre, whatever the ring's starting corner or direction (a File Geodatabase keeps
     * outer rings clockwise; the map draws them anticlockwise), and with the coordinates' round trip through the .gdb's
     * projected system.
     */
    public static function sameShape(?array $a, ?array $b): bool
    {
        return json_encode(self::norm($a)) === json_encode(self::norm($b));
    }

    private static function norm(?array $g)
    {
        if (! $g) return null;
        $pt = fn ($c) => [round((float) $c[0], 7), round((float) $c[1], 7)];
        $ring = function (array $r) use ($pt) {
            $r = array_map($pt, $r);
            if (count($r) > 1 && $r[0] === $r[count($r) - 1]) array_pop($r);
            $area = 0;
            foreach ($r as $i => $c) {
                $n = $r[($i + 1) % count($r)];
                $area += $c[0] * $n[1] - $n[0] * $c[1];
            }
            if ($area < 0) $r = array_reverse($r);
            $min = 0;
            foreach ($r as $i => $c) if ($c < $r[$min]) $min = $i;

            return array_merge(array_slice($r, $min), array_slice($r, 0, $min));
        };

        return match ($g['type'] ?? null) {
            'Point' => $pt($g['coordinates']),
            'LineString' => (function () use ($g, $pt) { $l = array_map($pt, $g['coordinates']); return $l[0] <= $l[count($l) - 1] ? $l : array_reverse($l); })(),
            'Polygon' => array_map($ring, $g['coordinates']),
            default => $g,
        };
    }
}
