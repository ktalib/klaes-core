<?php

namespace App\Services\Survey\Gdb;

use PDO;

/**
 * KLAES's own Reconcile and Post for an ArcGIS enterprise geodatabase (SectionalTitlingDB), without ArcGIS or an
 * Esri licence (user, 2026-11-27: "we are not really full esri ... that's why we are building ours").
 *
 * Reading: ArcGIS keeps a versioned class's edits in its adds (a<reg>) and deletes (D<reg>) tables, each row tagged
 * with the state that made it; a version points at a state, and a state's lineage (sde.SDE_state_lineages) is its
 * history. The states on the version's lineage and not on the target's are the version's own edits since they
 * parted, and the other way round. Only these tables are read; nothing of ArcGIS's internals is ever written.
 *
 * Writing: every change goes through the class's ArcGIS editing view, as in SqlServerGeodatabase::edit() (a named
 * version inside sde.edit_version; DEFAULT directly), so ArcGIS's own triggers record it.
 *
 * Changes are compared by their current values: a feature changed on both sides into the same thing is not a
 * conflict, and running Reconcile or Post twice changes nothing more. Conflicts are by object (ArcGIS's default):
 * the same feature changed in the version and in the target; each one is settled by the caller, version or target.
 *
 * Only classes KLAES can edit are reconciled (an ArcGIS editing view; never the KANGISFabric parcel fabric, which
 * stays with ArcGIS). Every other class is listed as skipped.
 */
class ArcReconcile
{
    private const SYSTEM = ['SDE_STATE_ID', 'GDB_GEOMATTR_DATA'];

    public function __construct(private SqlServerGeodatabase $g)
    {
    }

    /**
     * What Reconcile would do between a version and its target (its parent unless named): per class, the features
     * changed only in the version (Post sends them), only in the target (Reconcile brings them) and in both
     * (conflicts, with the fields that differ).
     */
    public function compare(string $versionFull, ?string $targetFull = null): array
    {
        [$v, $t] = $this->pair($versionFull, $targetFull);
        $lv = $this->lineage((int) $v['state_id']);
        $lt = $this->lineage((int) $t['state_id']);
        $vOnly = array_values(array_diff($lv, $lt));
        $tOnly = array_values(array_diff($lt, $lv));

        $classes = [];
        $skipped = [];
        foreach ($this->g->catalog()['items'] as $item) {
            if (! in_array($item['type'], ['Feature Class', 'Table'], true) || empty($item['versioned'])) {
                continue;
            }
            $reg = $this->registration($item);
            $cv = $reg ? $this->changedIds($item, $reg, $vOnly) : [];
            $ct = $reg ? $this->changedIds($item, $reg, $tOnly) : [];
            if (empty($item['editable'])) {
                if ($cv || $ct) {
                    $skipped[] = ['name' => $item['short_name'], 'version_changes' => count($cv), 'target_changes' => count($ct)];
                }
                continue;
            }
            if (! $cv && ! $ct) {
                continue;
            }
            $ids = array_values(array_unique(array_merge($cv, $ct)));
            $rv = $this->rows($item, $v['full_name'], $ids);
            $rt = $this->rows($item, $t['full_name'], $ids);
            $post = $pull = $conflicts = [];
            foreach ($ids as $id) {
                $a = $rv[$id] ?? null;
                $b = $rt[$id] ?? null;
                if ($this->same($a, $b)) {
                    continue;
                }
                $inV = in_array($id, $cv, true);
                $inT = in_array($id, $ct, true);
                if ($inV && $inT) {
                    $conflicts[] = ['id' => $id, 'version' => $this->kind($a, $b), 'target' => $this->kind($b, $a), 'fields' => $this->differing($a, $b)];
                } elseif ($inV) {
                    $post[] = ['id' => $id, 'change' => $this->kind($a, $b)];
                } else {
                    $pull[] = ['id' => $id, 'change' => $this->kind($b, $a)];
                }
            }
            if ($post || $pull || $conflicts) {
                $classes[] = ['path' => $item['path'], 'name' => $item['short_name'], 'post' => $post, 'pull' => $pull, 'conflicts' => $conflicts];
            }
        }

        return ['version' => $v['full_name'], 'target' => $t['full_name'], 'classes' => $classes, 'skipped' => $skipped];
    }

    /**
     * Reconcile: bring the target's changes into the version, and settle each conflict ($resolve[path][id] =
     * 'version' | 'target'; unsettled = target, as ArcGIS's default). With $post, the version's changes (and the
     * conflicts settled for the version) then go into the target: Post. Returns what was written.
     */
    public function run(string $versionFull, ?string $targetFull, array $resolve, bool $post): array
    {
        $cmp = $this->compare($versionFull, $targetFull);
        $pulled = $posted = 0;
        $toVersion = [];
        $toTarget = [];
        foreach ($cmp['classes'] as $c) {
            $item = collect($this->g->catalog()['items'])->firstWhere('path', $c['path']);
            $pullIds = array_column($c['pull'], 'id');
            $postIds = array_column($c['post'], 'id');
            foreach ($c['conflicts'] as $x) {
                (($resolve[$c['path']][$x['id']] ?? 'target') === 'version' ? $postIds[] = $x['id'] : $pullIds[] = $x['id']);
            }
            if ($pullIds) {
                $toVersion[] = [$item, $pullIds];
            }
            if ($postIds) {
                $toTarget[] = [$item, $postIds];
            }
        }
        foreach ($toVersion as [$item, $ids]) {
            $pulled += $this->copy($item, $ids, $cmp['target'], $cmp['version']);
        }
        if ($post) {
            foreach ($toTarget as [$item, $ids]) {
                $posted += $this->copy($item, $ids, $cmp['version'], $cmp['target']);
            }
        }

        return ['version' => $cmp['version'], 'target' => $cmp['target'], 'reconciled' => $pulled, 'posted' => $post ? $posted : null,
            'still_to_post' => $post ? 0 : array_sum(array_map('count', array_column($toTarget, 1))), 'skipped' => $cmp['skipped']];
    }

    /** [version, target] rows of sde.SDE_versions (with state_id and full_name); the target is the version's parent. */
    private function pair(string $versionFull, ?string $targetFull): array
    {
        $all = $this->g->pdo()->query('SELECT name, owner, state_id, parent_name, parent_owner FROM sde.SDE_versions')->fetchAll(PDO::FETCH_ASSOC);
        $find = fn ($full) => collect($all)->first(fn ($r) => strcasecmp($r['owner'] . '.' . $r['name'], $full) === 0);
        $v = $find($versionFull);
        if (! $v || strcasecmp($v['name'], 'DEFAULT') === 0) {
            throw new \InvalidArgumentException('Choose a version other than DEFAULT to reconcile.');
        }
        $targetFull = $targetFull ?: ($v['parent_name'] ? $v['parent_owner'] . '.' . $v['parent_name'] : 'sde.DEFAULT');
        $t = $find($targetFull);
        if (! $t || strcasecmp($t['owner'] . '.' . $t['name'], $versionFull) === 0) {
            throw new \InvalidArgumentException("The target version {$targetFull} is not in this geodatabase.");
        }
        $v['full_name'] = $v['owner'] . '.' . $v['name'];
        $t['full_name'] = $t['owner'] . '.' . $t['name'];

        return [$v, $t];
    }

    /** The states a state stands on (its lineage, up to and with itself), as ArcGIS reads them. */
    private function lineage(int $stateId): array
    {
        $st = $this->g->pdo()->prepare('SELECT l.lineage_id FROM sde.SDE_state_lineages l JOIN sde.SDE_states s ON s.lineage_name = l.lineage_name
            WHERE s.state_id = ? AND l.lineage_id <= ?');
        $st->execute([$stateId, $stateId]);

        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function registration(array $item): ?int
    {
        $st = $this->g->pdo()->prepare('SELECT registration_id FROM sde.SDE_table_registry WHERE UPPER(owner) = UPPER(?) AND UPPER(table_name) = UPPER(?)');
        $st->execute([$item['schema'], $item['short_name']]);
        $r = $st->fetchColumn();

        return $r !== false ? (int) $r : null;
    }

    /** Row ids added, changed or deleted in the given states (from the class's adds and deletes tables). */
    private function changedIds(array $item, int $reg, array $states): array
    {
        if (! $states) {
            return [];
        }
        $pdo = $this->g->pdo();
        $owner = $this->g->quote($item['schema']);
        $oid = $this->g->quote($item['oid_field'] ?? 'OBJECTID');
        $ids = [];
        foreach (array_chunk($states, 900) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $ids = array_merge($ids,
                $pdo->query("SELECT {$oid} FROM {$owner}.[a{$reg}] WHERE SDE_STATE_ID IN ({$in})")->fetchAll(PDO::FETCH_COLUMN),
                $pdo->query("SELECT SDE_DELETES_ROW_ID FROM {$owner}.[D{$reg}] WHERE DELETED_AT IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** The current rows of these ids in a version: id => [field => value, '__shape' => WKB hex]. */
    private function rows(array $item, string $versionFull, array $ids): array
    {
        $pdo = $this->g->pdo();
        $pdo->prepare('EXEC sde.set_current_version ?')->execute([$versionFull]);
        $view = $this->g->quote($item['schema']) . '.' . $this->g->quote($item['read_from']);
        $oid = $item['oid_field'];
        $geom = $item['geometry_column'] ?? null;
        $cols = $this->attrColumns($item);
        $select = array_map(fn ($c) => $this->g->quote($c['name']), $cols);
        array_unshift($select, $this->g->quote($oid) . ' AS [__id]');
        if ($geom) {
            $select[] = 'CONVERT(varchar(max), ' . $this->g->quote($geom) . '.STAsBinary(), 2) AS [__shape]';
        }
        $out = [];
        foreach (array_chunk($ids, 900) as $chunk) {
            $st = $pdo->query('SELECT ' . implode(', ', $select) . " FROM {$view} WHERE " . $this->g->quote($oid) . ' IN (' . implode(',', array_map('intval', $chunk)) . ')');
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $id = (int) $r['__id'];
                unset($r['__id']);
                $out[$id] = $r;
            }
        }

        return $out;
    }

    /** The attribute columns compared and copied: all but the row id, the shape and ArcGIS's own columns. */
    private function attrColumns(array $item): array
    {
        $skip = array_merge(self::SYSTEM, [strtoupper($item['oid_field']), strtoupper((string) ($item['geometry_column'] ?? ''))]);

        return array_values(array_filter($this->g->columnsOf($item['schema'], $item['read_from']),
            fn ($c) => ! in_array(strtoupper($c['name']), $skip, true) && ! in_array($c['type'], ['varbinary', 'image', 'timestamp'], true)));
    }

    private function same(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $this->differing($a, $b) === [];
    }

    /** The fields whose values differ (numbers compared as numbers; the shape as '(shape)'). */
    private function differing(?array $a, ?array $b): array
    {
        if ($a === null || $b === null) {
            return [];
        }
        $out = [];
        foreach ($a as $k => $x) {
            $y = $b[$k] ?? null;
            $eq = (is_numeric($x) && is_numeric($y)) ? (float) $x === (float) $y : (string) $x === (string) $y;
            if (! $eq) {
                $out[] = $k === '__shape' ? '(shape)' : $k;
            }
        }

        return $out;
    }

    /** What one side did to a feature, seen against the other: added, deleted or changed. */
    private function kind(?array $mine, ?array $other): string
    {
        return $mine === null ? 'deleted' : ($other === null ? 'added' : 'changed');
    }

    /**
     * Make these features in $to what they are in $from: insert (keeping the row id), update every attribute and the
     * shape, or delete. A named version is written inside sde.edit_version; DEFAULT directly. All or nothing.
     */
    private function copy(array $item, array $ids, string $from, string $to): int
    {
        $src = $this->rows($item, $from, $ids);
        $dst = $this->rows($item, $to, $ids);
        $pdo = $this->g->pdo();
        $view = $this->g->quote($item['schema']) . '.' . $this->g->quote($item['read_from']);
        $oid = $this->g->quote($item['oid_field']);
        $geom = $item['geometry_column'] ?? null;
        $srid = (int) ($item['srid'] ?? 0);
        if ($geom) {
            $s = $pdo->query('SELECT TOP 1 ' . $this->g->quote($geom) . ".STSrid FROM {$view} WHERE " . $this->g->quote($geom) . ' IS NOT NULL')->fetchColumn();
            $srid = (int) ($s ?: $srid);
        }
        $isDefault = (bool) preg_match('/^sde\.DEFAULT$/i', $to);
        $pdo->prepare('EXEC sde.set_current_version ?')->execute([$to]);
        if (! $isDefault) {
            $pdo->prepare('EXEC sde.edit_version ?, 1')->execute([$to]);
        }
        $n = 0;
        try {
            $pdo->beginTransaction();
            foreach ($ids as $id) {
                $a = $src[$id] ?? null;
                $b = $dst[$id] ?? null;
                if ($this->same($a, $b)) {
                    continue;
                }
                if ($a === null) {
                    $pdo->prepare("DELETE FROM {$view} WHERE {$oid} = ?")->execute([$id]);
                } else {
                    $shape = $a['__shape'] ?? null;
                    unset($a['__shape']);
                    $names = array_keys($a);
                    $vals = array_values($a);
                    $shapeSql = "geometry::STGeomFromWKB(CONVERT(varbinary(max), ?, 2), {$srid})";
                    if ($b === null) {
                        $cols = array_merge([$oid], array_map(fn ($c) => $this->g->quote($c), $names));
                        $marks = array_fill(0, count($cols), '?');
                        $bind = array_merge([$id], $vals);
                        if ($geom && $shape !== null) {
                            $cols[] = $this->g->quote($geom);
                            $marks[] = $shapeSql;
                            $bind[] = $shape;
                        }
                        $pdo->prepare("INSERT INTO {$view} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $marks) . ')')->execute($bind);
                    } else {
                        $sets = array_map(fn ($c) => $this->g->quote($c) . ' = ?', $names);
                        $bind = $vals;
                        if ($geom) {
                            $sets[] = $this->g->quote($geom) . ' = ' . ($shape !== null ? $shapeSql : 'NULL');
                            if ($shape !== null) {
                                $bind[] = $shape;
                            }
                        }
                        $bind[] = $id;
                        $pdo->prepare("UPDATE {$view} SET " . implode(', ', $sets) . " WHERE {$oid} = ?")->execute($bind);
                    }
                }
                $n++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            if (! $isDefault) {
                $pdo->prepare('EXEC sde.edit_version ?, 2')->execute([$to]);
            }
        }

        return $n;
    }
}
