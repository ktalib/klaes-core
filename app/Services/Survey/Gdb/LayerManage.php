<?php

namespace App\Services\Survey\Gdb;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Data Catalog > feature class > Manage (Kunle, "MS SQL Database SDE Connection.pdf", 2026-11-27): Enable Editor
 * Tracking and Privileges, kept in KLAES_GDB.
 *
 *  - Editor Tracking, as ArcGIS's: four fields added to the feature class (created_user, created_date,
 *    last_edited_user, last_edited_date) that KLAES fills on every save; nobody types them. Disabling stops the
 *    filling and keeps the fields and their values, as ArcGIS does.
 *  - Privileges: with none granted, a feature class works as it always has (everyone signed in). Once any are
 *    granted, only the people listed may read (select) it or insert / update / delete its features; the layer's
 *    maker and a Super Admin always may. A plotting layer's Points, Lines and Polygon follow the plotting layer.
 *  - Permission (2026-11-28, as a version's): Public (no list), Protected (everyone may read, only the maker and a
 *    Super Admin edit: an "Everyone" row, user 0, with select only) and Private (the maker's own row only). Anyone
 *    listed by name keeps their own row; "Everyone" is what the others get.
 */
class LayerManage
{
    public const TRACKING_FIELDS = [
        ['name' => 'created_user', 'alias' => 'Created by', 'type' => 'text', 'length' => 255],
        ['name' => 'created_date', 'alias' => 'Created on', 'type' => 'text', 'length' => 19],
        ['name' => 'last_edited_user', 'alias' => 'Last edited by', 'type' => 'text', 'length' => 255],
        ['name' => 'last_edited_date', 'alias' => 'Last edited on', 'type' => 'text', 'length' => 19],
    ];

    public const OPS = ['select', 'insert', 'update', 'delete'];

    /** The user_id of the "Everyone" row: what anyone not listed by name may do. */
    public const EVERYONE = 0;

    public const LEVELS = ['public', 'protected', 'private'];

    private ?array $tracking = null;
    private ?array $privs = null;

    public static function installed(): bool
    {
        static $ok = null;
        try {
            $ok ??= \Illuminate\Support\Facades\Schema::connection('gdb')->hasTable('gdb_privileges');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return $ok;
    }

    private function db()
    {
        return DB::connection('gdb');
    }

    /** The layer privileges and tracking follow: a plotting part follows its plotting layer. */
    public static function ownerId(Layer $l): int
    {
        return (int) ($l->plotting_role && $l->parent_id ? $l->parent_id : $l->id);
    }

    // ---------------------------------------------------------------------------------------------- editor tracking

    public function tracking(int $layerId): bool
    {
        $this->tracking ??= $this->db()->table('gdb_layer_settings')->where('editor_tracking', true)->pluck('layer_id')->map(fn ($x) => (int) $x)->all();

        return in_array($layerId, $this->tracking, true);
    }

    /** Enable / disable; enabling adds the four fields to the layer (each plotting part) when missing. */
    public function setTracking(Layer $l, bool $on, $user): void
    {
        if ($l->plotting_role) {
            throw ValidationException::withMessages(['layer' => 'Set editor tracking on the plotting layer itself.']);
        }
        $targets = $l->isPlotting() ? $l->parts()->get()->all() : [$l];
        DB::connection('sqlsrv')->transaction(function () use ($targets, $on) {
            if (! $on) return;
            foreach ($targets as $t) {
                $fields = (array) ($t->fields ?: []);
                $have = array_map('strtolower', array_column($fields, 'name'));
                foreach (self::TRACKING_FIELDS as $f) {
                    if (! in_array($f['name'], $have, true)) $fields[] = $f;
                }
                $t->fields = array_values($fields);
                $t->save();
            }
        });
        foreach (array_merge([$l], $targets) as $t) {
            $this->db()->table('gdb_layer_settings')->updateOrInsert(['layer_id' => $t->id], ['editor_tracking' => $on, 'updated_by' => optional($user)->id, 'updated_at' => now()]);
        }
        $this->tracking = null;
    }

    /** The values with the tracking fields filled (a new feature: created_* too; an edit keeps created_* as they were). */
    public function stamp(Layer $l, array $values, ?array $old, $user): array
    {
        if (! $this->tracking((int) $l->id)) {
            return $values;
        }
        $who = mb_substr((string) ($user->username ?? $user->name ?? ($user ? 'user' . $user->id : 'KLAES')), 0, 255);
        $now = now()->format('Y-m-d H:i:s');
        if ($old === null) {
            $values['created_user'] = $who;
            $values['created_date'] = $now;
        } else {
            $values['created_user'] = $old['created_user'] ?? null;
            $values['created_date'] = $old['created_date'] ?? null;
        }
        $values['last_edited_user'] = $who;
        $values['last_edited_date'] = $now;

        return $values;
    }

    // ---------------------------------------------------------------------------------------------- privileges

    private function all(): array
    {
        return $this->privs ??= $this->db()->table('gdb_privileges')->get()->groupBy('layer_id')->map(fn ($g) => $g->keyBy('user_id'))->all();
    }

    public function restricted(int $layerId): bool
    {
        return isset($this->all()[$layerId]);
    }

    public function has(int $layerId, ?int $userId, string $op): bool
    {
        $rows = $this->all()[$layerId] ?? [];
        $row = $rows[$userId] ?? $rows[self::EVERYONE] ?? null;

        return $row && (bool) $row->{'can_' . $op};
    }

    public function list(int $layerId): array
    {
        return $this->db()->table('gdb_privileges')->where('layer_id', $layerId)->orderBy('user_name')->get()
            ->map(fn ($p) => ['user_id' => (int) $p->user_id, 'user_name' => (int) $p->user_id === self::EVERYONE ? 'Everyone' : $p->user_name, 'select' => (bool) $p->can_select,
                'insert' => (bool) $p->can_insert, 'update' => (bool) $p->can_update, 'delete' => (bool) $p->can_delete])->all();
    }

    /** Public / Protected / Private, as the list stands now (named rows besides those make it "custom"). */
    public function level(int $layerId): string
    {
        $rows = $this->all()[$layerId] ?? [];
        if (! $rows) return 'public';
        if (count($rows) === 1 && isset($rows[self::EVERYONE])) return 'protected';

        return isset($rows[self::EVERYONE]) ? 'custom' : (count($rows) === 1 ? 'private' : 'custom');
    }

    /** Set Public / Protected / Private on a feature class (Import, Create Feature): the list is replaced. */
    public function setLevel(Layer $l, string $level, $user): array
    {
        if (! in_array($level, self::LEVELS, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['access' => 'Permission is public, protected or private.']);
        }

        return $this->setPrivileges($l, match ($level) {
            'public' => [],
            'protected' => [['user_id' => self::EVERYONE, 'select' => true]],
            'private' => [['user_id' => (int) optional($user)->id, 'select' => true, 'insert' => true, 'update' => true, 'delete' => true]],
        }, $user);
    }

    /** Replace the layer's list. $rows: [{user_id, select, insert, update, delete}]. An empty list opens it to all again. */
    public function setPrivileges(Layer $l, array $rows, $user): array
    {
        $id = self::ownerId($l);
        $users = \App\Models\User::whereIn('id', array_filter(array_map(fn ($r) => (int) ($r['user_id'] ?? 0), $rows)))->get()->keyBy('id');
        $this->db()->transaction(function () use ($id, $rows, $users, $user) {
            $this->db()->table('gdb_privileges')->where('layer_id', $id)->delete();
            foreach ($rows as $r) {
                if ((int) ($r['user_id'] ?? -1) === self::EVERYONE) {
                    // Everyone not listed by name: read only, or nothing at all, never editing (that stays by name).
                    if (! empty($r['select'])) {
                        $this->db()->table('gdb_privileges')->insert(['layer_id' => $id, 'user_id' => self::EVERYONE, 'user_name' => 'Everyone', 'can_select' => true,
                            'can_insert' => false, 'can_update' => false, 'can_delete' => false, 'granted_by' => optional($user)->id, 'granted_at' => now()]);
                    }
                    continue;
                }
                $u = $users[(int) ($r['user_id'] ?? 0)] ?? null;
                if (! $u) continue;
                $ins = ! empty($r['insert']);
                $upd = ! empty($r['update']);
                $del = ! empty($r['delete']);
                // Editing needs reading, as ArcGIS (a grant of insert / update / delete also grants select).
                $this->db()->table('gdb_privileges')->insert(['layer_id' => $id, 'user_id' => $u->id, 'user_name' => mb_substr(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: (string) ($u->name ?? $u->username ?? $u->email), 0, 128),
                    'can_select' => ! empty($r['select']) || $ins || $upd || $del, 'can_insert' => $ins, 'can_update' => $upd, 'can_delete' => $del,
                    'granted_by' => optional($user)->id, 'granted_at' => now()]);
            }
        });
        $this->privs = null;

        return $this->list($id);
    }
}
