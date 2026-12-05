<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The fields a plotting layer's Points, Lines and Polygon carry by default (user, 2026-11-27: "put the control under the
 * Configurable Entries"), from survey_plotting_fields; the built-in SurveyFeatureLayer::PLOTTING_ROLES / PLOTTING_EXTRA
 * before that table exists.
 *
 *  - Fixed fields are the ones the plotting fills in (beacon_no, x, y ...): their names and types never change, so the
 *    plotting, exports and checks keep working; admins set their alias, length and default value.
 *  - Extra default fields (e.g. beacon_type "Reference Beacon") are added, changed or switched off by admins.
 *  - Both are locked on every plotting layer: nobody changes them in a layer's Properties; people add their own fields.
 *  - A change reaches every plotting layer (alias, length, default; an extra field added joins them empty). Switching an
 *    extra field off, or changing its data type, applies to new plotting layers only: data already typed never goes.
 */
class PlottingFieldDefaults
{
    public const ROLES = ['points', 'lines', 'polygon', 'plan'];   // plan: e-Charting's Plan table (2026-11-29)
    public const TYPES = ['integer', 'decimal', 'text', 'date', 'boolean'];

    private static ?bool $installed = null;
    private static ?bool $kinds = null;
    private array $memo = [];

    public static function installed(): bool
    {
        try {
            return self::$installed ??= Schema::connection('sqlsrv')->hasTable('survey_plotting_fields');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The kind column (migration 2026_11_29_090000: e-Charting layers + the Plot Fabric keys). */
    public static function kindsInstalled(): bool
    {
        try {
            return self::$kinds ??= self::installed() && Schema::connection('sqlsrv')->hasColumn('survey_plotting_fields', 'kind');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Charting layers (Physical Planning): the layer_kind column (migration 2026_11_29_150000). */
    public static function planningInstalled(): bool
    {
        try {
            return self::kindsInstalled() && Layer::layerKindInstalled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function kindOf(?string $kind): string
    {
        return in_array($kind, [Layer::CHARTING, ...Layer::TEMPLATE_KINDS], true) ? $kind : Layer::PLOTTING;
    }

    /**
     * role => [{name, alias, type, length, default, fixed, key}] (the active fields, fixed first), for the maps and the
     * desktop. $kind: plotting (default) or charting.
     */
    public function definitions(?string $kind = null): array
    {
        $kind = self::kindOf($kind);
        if (isset($this->memo[$kind])) {
            return $this->memo[$kind];
        }
        $out = [];
        if (self::installed() && ($kind === Layer::PLOTTING || self::kindsInstalled())) {
            $q = DB::connection('sqlsrv')->table('survey_plotting_fields')->where('is_active', 1);
            if (self::kindsInstalled()) $q->where('kind', $kind);
            foreach ($q->orderByDesc('is_fixed')->orderBy('sort')->orderBy('id')->get() as $r) {
                $out[$r->role][] = ['name' => $r->name, 'alias' => $r->alias ?: $r->name, 'type' => $r->type, 'length' => $r->length !== null ? (int) $r->length : null,
                    'default' => $r->default_value, 'fixed' => (bool) $r->is_fixed];
            }
        }
        foreach (self::ROLES as $role) {
            // Never without the keys and the fields the plotting fills in (a row deleted by hand, or no table yet).
            $have = array_column($out[$role] ?? [], 'name');
            $fixed = self::kindsInstalled() ? Layer::fixedFields($kind, $role) : Layer::PLOTTING_ROLES[$role]['fields'];
            foreach (array_reverse($fixed) as $f) {
                if (! in_array($f['name'], $have, true)) {
                    array_unshift($out[$role], ['name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null, 'default' => null, 'fixed' => true]);
                }
            }
            if (! self::installed() && $kind === Layer::PLOTTING) {
                foreach (Layer::PLOTTING_EXTRA[$role] ?? [] as $f) {
                    $out[$role][] = ['name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null, 'default' => $f['default'] ?? null, 'fixed' => false];
                }
            }
            $keys = self::kindsInstalled() ? Layer::keyNames($kind, $role) : [];
            $out[$role] = array_map(fn ($d) => $d + ['key' => in_array($d['name'], $keys, true)], array_values($out[$role] ?? []));
        }

        return $this->memo[$kind] = $out;
    }

    /** A field as a layer keeps it. */
    private static function asField(array $d, $domain = null): array
    {
        $f = ['name' => $d['name'], 'alias' => $d['alias'] ?: $d['name'], 'type' => $d['type'], 'length' => $d['length'], 'domain' => $domain];
        if (! empty($d['key'])) {
            $f['key'] = true;                                        // filled by KLAES (Plot Fabric key): read-only everywhere
            return $f;
        }
        if ($d['default'] !== null && $d['default'] !== '') {
            $f['default'] = in_array($d['type'], ['integer'], true) ? (int) $d['default'] : (in_array($d['type'], ['decimal'], true) ? (float) $d['default'] : $d['default']);
        }

        return $f;
    }

    /** The fields a new plotting (or e-Charting) layer's part starts with. */
    public function forNewLayer(string $role, ?string $kind = null): array
    {
        return array_map(fn ($d) => self::asField($d), $this->definitions($kind)[$role] ?? []);
    }

    /** The names locked on a part (fixed + the admins' extra default fields). */
    public function lockedNames(string $role, ?string $kind = null): array
    {
        return array_column($this->definitions($kind)[$role] ?? [], 'name');
    }

    /**
     * A part's fields as sent from a layer's Properties, with the locked ones put back as configured (whatever was sent
     * for them) and kept first, in the configured order; the person's own fields follow. A locked field's drop-down
     * (domain) stays as the layer had it.
     */
    public function enforce(string $role, array $fields, array $current = [], ?string $kind = null): array
    {
        $byName = [];
        foreach ($current as $f) $byName[$f['name']] = $f;
        $sent = [];
        foreach ($fields as $f) $sent[$f['name']] = $f;
        $out = [];
        foreach ($this->definitions($kind)[$role] ?? [] as $d) {
            // A key is filled by KLAES: never a drop-down of its own.
            $out[] = self::asField($d, $d['key'] ? null : (($byName[$d['name']] ?? $sent[$d['name']] ?? [])['domain'] ?? null));
        }
        $locked = $this->lockedNames($role, $kind);
        foreach ($fields as $f) {
            if (in_array($f['name'], $locked, true)) continue;
            // A field KLAES fills that the layer already has (SLTR_Geometry's PlotID, 2026-12-04) keeps its definition:
            // a Properties save never makes it typed.
            $cur = $byName[$f['name']] ?? null;
            $out[] = $cur && (! empty($cur['key']) || ! empty($cur['auto'])) ? $cur : $f;
        }

        return $out;
    }

    /**
     * Every plotting layer's parts brought in line (after a change in Configurable Entries): the locked fields' alias,
     * length and default as configured, an extra field added where missing (empty). A field switched off, or an extra
     * field whose data type changed, is left as the layer has it. Returns how many layers changed.
     */
    public function applyToExisting(): int
    {
        $this->memo = [];
        $defs = [Layer::PLOTTING => $this->definitions(Layer::PLOTTING), Layer::CHARTING => $this->definitions(Layer::CHARTING), Layer::PLANNING => $this->definitions(Layer::PLANNING), Layer::BUILDING => $this->definitions(Layer::BUILDING)];
        $kinds = Layer::query()->whereIn('geometry_type', Layer::KINDS)->pluck('geometry_type', 'id');
        $n = 0;
        // Plotting / e-Charting parts, and Charting layers (Physical Planning), which are one polygon layer.
        $layers = Layer::query()->whereNotNull('plotting_role')->get();
        if (Layer::layerKindInstalled()) $layers = $layers->concat(Layer::query()->whereIn('layer_kind', Layer::TEMPLATE_KINDS)->get());
        foreach ($layers as $part) {
            $tk = $part->templateKind();
            $role = $tk ? 'polygon' : $part->plotting_role;
            $kd = $defs[$tk ?: self::kindOf($kinds[$part->parent_id] ?? null)];
            if (! isset($kd[$role])) continue;
            $fields = array_values((array) $part->fields);
            $at = [];
            foreach ($fields as $i => $f) $at[$f['name']] = $i;
            $before = json_encode($fields);
            $keys = [];
            foreach ($kd[$role] as $d) {
                if (isset($at[$d['name']])) {
                    $i = $at[$d['name']];
                    if (! $d['key'] && $fields[$i]['type'] !== $d['type']) continue;   // a data type changed: new layers only
                    $fields[$i] = self::asField($d, $d['key'] ? null : ($fields[$i]['domain'] ?? null));
                } elseif ($d['key']) {
                    $keys[] = self::asField($d);                    // a key joins at the front, in key order
                } else {
                    $fields[] = self::asField($d);
                }
            }
            if ($keys) $fields = array_merge($keys, $fields);
            if (json_encode($fields) !== $before) {
                $part->fields = $fields;
                $part->saveQuietly();
                $n++;
            }
        }
        Log::info('Plotting layer fields applied to existing plotting layers', ['layers' => $n]);

        return $n;
    }

    // ------------------------------------------------------------------------------------------------ Configurable Entries

    /** The tab's rows, by role (every row, active or not). */
    public static function tabData(): array
    {
        $all = self::installed() ? DB::connection('sqlsrv')->table('survey_plotting_fields')->orderByDesc('is_fixed')->orderBy('sort')->orderBy('id')->get() : collect();
        $by = fn (string $kind) => $all->filter(fn ($r) => ($r->kind ?? Layer::PLOTTING) === $kind)->groupBy('role')->map(fn ($g) => $g->values()->all())->all();
        $keys = [];
        foreach ([...Layer::KINDS, ...Layer::TEMPLATE_KINDS] as $k) foreach (self::ROLES as $role) $keys[$k][$role] = self::kindsInstalled() ? Layer::keyNames($k, $role) : [];

        return ['plottingFields' => $by(Layer::PLOTTING), 'chartingFields' => $by(Layer::CHARTING), 'planningFields' => $by(Layer::PLANNING), 'buildingFields' => $by(Layer::BUILDING), 'planningInstalled' => self::planningInstalled(),
            'plottingKeys' => $keys, 'plottingKinds' => self::kindsInstalled(),
            'plottingInstalled' => self::installed(), 'plottingTypes' => array_intersect_key(Layer::FIELD_TYPES, array_flip(self::TYPES))];
    }

    /**
     * Saves one role's list. $rows: [{id?, name, alias, type, length, default, active, delete?}] (fixed rows: alias, length,
     * default only). Returns how many plotting layers were brought in line.
     */
    public function save(string $role, array $rows, ?int $by, ?string $kind = null): int
    {
        if (! in_array($role, self::ROLES, true)) throw ValidationException::withMessages(['role' => 'Unknown part.']);
        $kind = self::kindOf($kind);
        if ($kind === Layer::CHARTING && ! self::kindsInstalled()) throw ValidationException::withMessages(['kind' => 'The e-Charting fields are not installed yet.']);
        if ($role === Layer::PLAN_ROLE && $kind !== Layer::CHARTING) throw ValidationException::withMessages(['role' => 'Only an e-Charting layer has a Plan.']);
        if (in_array($kind, Layer::TEMPLATE_KINDS, true) && (! self::planningInstalled() || $role !== 'polygon')) throw ValidationException::withMessages(['kind' => ($kind === Layer::BUILDING ? 'A Building layer (KADCA)' : 'A Charting layer (Physical Planning)') . ' has polygon fields only.']);
        $keys = self::kindsInstalled() ? Layer::keyNames($kind, $role) : [];
        $db = DB::connection('sqlsrv');
        $q = $db->table('survey_plotting_fields')->where('role', $role);
        if (self::kindsInstalled()) $q->where('kind', $kind);
        $have = $q->get()->keyBy('id');
        $names = [];
        $plan = [];
        foreach (array_values($rows) as $i => $r) {
            $id = isset($r['id']) && ctype_digit((string) $r['id']) ? (int) $r['id'] : null;
            $row = $id ? ($have[$id] ?? null) : null;
            if ($id && ! $row) throw ValidationException::withMessages(["rows.$i" => 'A field no longer exists: reload the page.']);
            if (! empty($r['delete'])) {
                if ($row && $row->is_fixed) throw ValidationException::withMessages(["rows.$i" => "{$row->name} is filled in from the plotting: it cannot be removed."]);
                if ($row) $plan[] = ['delete', $row->id];
                continue;
            }
            $fixed = $row && $row->is_fixed;
            $name = $fixed ? $row->name : trim((string) ($r['name'] ?? ''));
            $type = $fixed ? $row->type : (string) ($r['type'] ?? 'text');
            if ($name === '' && ! $row) continue;                       // the empty "add a field" line
            if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,29}$/', $name)) throw ValidationException::withMessages(["rows.$i.name" => "{$name}: a field name starts with a letter and has letters, numbers or _ only (no spaces, up to 30)."]);
            if (! $fixed && ! in_array($type, self::TYPES, true)) throw ValidationException::withMessages(["rows.$i.type" => "{$name}: choose a data type."]);
            $k = strtolower($name);
            if (isset($names[$k])) throw ValidationException::withMessages(["rows.$i.name" => "The field name {$name} is used twice."]);
            $names[$k] = true;
            $len = Layer::FIELD_TYPES[$type]['length'];
            $length = $len ? max(1, min($len[1], (int) ($r['length'] ?? $len[0]) ?: $len[0])) : null;
            $default = trim((string) ($r['default'] ?? ''));
            if ($default !== '') {
                $bad = match ($type) {
                    'integer' => ! preg_match('/^-?\d+$/', $default),
                    'decimal' => ! is_numeric($default),
                    'boolean' => ! in_array(strtolower($default), ['1', '0', 'yes', 'no', 'true', 'false'], true),
                    'date' => strtotime($default) === false,
                    default => mb_strlen($default) > ($length ?: 400),
                };
                if ($bad) throw ValidationException::withMessages(["rows.$i.default" => "{$name}: the default value does not fit " . Layer::FIELD_TYPES[$type]['label'] . '.']);
            }
            $alias = mb_substr(trim((string) ($r['alias'] ?? '')), 0, 60) ?: $name;
            if (! $fixed && in_array(strtolower($name), array_map('strtolower', $keys), true)) throw ValidationException::withMessages(["rows.$i.name" => "{$name} is a key KLAES fills in: choose another name."]);
            if ($fixed && in_array($name, $keys, true)) {             // a key: only its alias changes
                $length = $row->length !== null ? (int) $row->length : null;
                $default = '';
            }
            $plan[] = [$row ? 'update' : 'insert', $row?->id, ['role' => $role, 'name' => $name, 'alias' => $alias, 'type' => $type, 'length' => $length,
                'default_value' => $default !== '' ? $default : null, 'is_active' => $fixed ? true : ! empty($r['active']), 'sort' => $fixed ? $row->sort : 100 + $i,
                'is_fixed' => $fixed, 'updated_by' => $by, 'updated_at' => now()] + (self::kindsInstalled() ? ['kind' => $kind] : [])];
        }
        $db->transaction(function () use ($db, $plan) {
            foreach ($plan as $p) {
                if ($p[0] === 'delete') $db->table('survey_plotting_fields')->where('id', $p[1])->delete();
                elseif ($p[0] === 'update') $db->table('survey_plotting_fields')->where('id', $p[1])->update($p[2]);
                else $db->table('survey_plotting_fields')->insert($p[2] + ['created_at' => now()]);
            }
        });
        Log::info('Plotting layer fields saved', ['kind' => $kind, 'role' => $role, 'by' => $by, 'rows' => count($plan)]);

        return $this->applyToExisting();
    }
}
