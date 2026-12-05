<?php

namespace App\Services\Survey\Gdb;

use PDO;

/**
 * Reads a SQL Server database opened from Data Catalog > Database Connections (2026-11-27):
 *  - an ArcGIS enterprise geodatabase ("esri_sde": sde.GDB_ITEMS, sde.SDE_layers, sde.SDE_versions), e.g.
 *    SectionalTitlingDB on the KLAES server (ArcGIS 10.7) or KANGISMAIN on GISMAC (10.8);
 *  - or plain SQL Server tables with a geometry / geography column ("sql_spatial").
 * Table names come from the database's own catalog and are bracket-quoted.
 *
 * Writes (user, 2026-11-27: "let read and write, there should be version"): an ArcGIS geodatabase's versions are
 * made and deleted through ArcGIS's own SQL functions (sde.create_version / sde.delete_version), and a class is read
 * in the chosen version (sde.set_current_version before reading its versioned view). Registering, reconciling and
 * posting have no SQL route in ArcGIS: they stay in ArcGIS (ArcCatalog / ArcGIS Pro).
 */
class SqlServerGeodatabase
{
    public const KIND_ESRI = 'esri_sde';
    public const KIND_SQL = 'sql_spatial';

    private ?string $kind = null;
    private ?array $catalog = null;

    public function __construct(private PDO $pdo)
    {
    }

    /** The open session, for ArcReconcile (same connection, same current version). */
    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** A bracket-quoted SQL Server name. */
    public function quote(string $name): string
    {
        return $this->q($name);
    }

    /** A table's or view's columns: name, type, length. */
    public function columnsOf(string $schema, string $table): array
    {
        return $this->columns($schema, $table);
    }

    public function kind(): string
    {
        if ($this->kind === null) {
            $esri = $this->pdo->query("SELECT CASE WHEN OBJECT_ID('sde.GDB_ITEMS') IS NOT NULL AND OBJECT_ID('sde.SDE_layers') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn();
            $this->kind = (int) $esri === 1 ? self::KIND_ESRI : self::KIND_SQL;
        }

        return $this->kind;
    }

    /** About the geodatabase (Properties: General). */
    public function info(): array
    {
        $out = ['kind' => $this->kind(), 'database' => $this->pdo->query('SELECT DB_NAME()')->fetchColumn(), 'release' => null];
        if ($this->kind() === self::KIND_ESRI) {
            $r = $this->pdo->query('SELECT TOP 1 major, minor, bugfix, description FROM sde.SDE_version')->fetch(PDO::FETCH_ASSOC);
            $out['release'] = $r ? trim($r['description'] ?: "{$r['major']}.{$r['minor']}.{$r['bugfix']} Geodatabase") : null;
        }

        return $out;
    }

    /**
     * Feature datasets, feature classes, tables and domains, as ArcCatalog lists them. Each item has a `path`
     * (its key for features()), `name`, `type`, and for classes `geometry`, `count`, `srtext`, `versioned`.
     */
    public function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        return $this->catalog = $this->kind() === self::KIND_ESRI ? $this->esriCatalog() : $this->sqlCatalog();
    }

    /** ArcGIS versions (Geodatabase Connection Properties > Transactional version). */
    public function versions(): array
    {
        if ($this->kind() !== self::KIND_ESRI) {
            return [['name' => 'DEFAULT', 'owner' => 'dbo', 'parent' => null, 'access' => 'public', 'description' => 'Not an enterprise geodatabase: the tables as they are.', 'created' => null]];
        }
        $access = [0 => 'private', 1 => 'public', 2 => 'protected'];

        return array_map(fn ($v) => [
            'name' => $v['name'],
            'owner' => $v['owner'],
            'full_name' => $v['owner'] . '.' . $v['name'],
            'parent' => $v['parent_name'] ? $v['parent_owner'] . '.' . $v['parent_name'] : null,
            'access' => $access[((int) $v['status']) & 3] ?? 'public',
            'description' => $v['description'],
            'created' => $v['creation_time'],
        ], $this->pdo->query('SELECT name, owner, status, description, parent_name, parent_owner, creation_time FROM sde.SDE_versions ORDER BY CASE WHEN name = \'DEFAULT\' THEN 0 ELSE 1 END, owner, name')->fetchAll(PDO::FETCH_ASSOC));
    }

    /** A version's full name ("OWNER.NAME") from what a connection stored: a bare name is looked up. Null = DEFAULT. */
    public function resolveVersion(?string $stored): ?string
    {
        $stored = trim((string) $stored);
        if ($this->kind() !== self::KIND_ESRI || $stored === '' || in_array(strtoupper($stored), ['DEFAULT', 'SDE.DEFAULT'], true)) {
            return null;
        }
        foreach ($this->versions() as $v) {
            if (strcasecmp($v['full_name'], $stored) === 0 || strcasecmp($v['name'], $stored) === 0) {
                return strcasecmp($v['full_name'], 'sde.DEFAULT') === 0 ? null : $v['full_name'];
            }
        }
        throw new \InvalidArgumentException("The version {$stored} is not in this geodatabase any more: choose another in Geodatabase Connection Properties.");
    }

    /** Read the versioned views in this version from now on (this session only). Null = DEFAULT. */
    public function useVersion(?string $fullName): void
    {
        if ($fullName !== null && $this->kind() === self::KIND_ESRI) {
            $this->pdo->prepare('EXEC sde.set_current_version ?')->execute([$fullName]);
        }
    }

    /**
     * New version under a parent, with ArcGIS's own sde.create_version. Access: private / public / protected, as
     * ArcGIS. Returns the full name ArcGIS gave it (owner = this login).
     */
    public function createVersion(string $name, string $parent, string $access, string $description = ''): string
    {
        if ($this->kind() !== self::KIND_ESRI) {
            throw new \InvalidArgumentException('Versions exist only in an enterprise geodatabase.');
        }
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,61}$/', $name)) {
            throw new \InvalidArgumentException('A version name starts with a letter and has only letters, digits and _ (at most 62).');
        }
        $parentFull = collect($this->versions())->first(fn ($v) => strcasecmp($v['full_name'], $parent) === 0)['full_name'] ?? null;
        if ($parentFull === null) {
            throw new \InvalidArgumentException("The parent version {$parent} is not in this geodatabase.");
        }
        $codes = ['private' => 0, 'public' => 1, 'protected' => 2];
        if (! isset($codes[$access])) {
            throw new \InvalidArgumentException('Access is private, public or protected.');
        }
        // @name is an OUTPUT parameter: ArcGIS returns the name it stored (name rule 1 = keep the name as given).
        $out = $name;
        $stmt = $this->pdo->prepare('EXEC sde.create_version @parent_name = ?, @name = ?, @name_rule = 1, @access = ?, @description = ?');
        $stmt->bindValue(1, $parentFull);
        $stmt->bindParam(2, $out, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 128);
        $stmt->bindValue(3, $codes[$access], PDO::PARAM_INT);
        $stmt->bindValue(4, mb_substr($description, 0, 128));
        $stmt->execute();
        while ($stmt->nextRowset()) {
        }
        $made = collect($this->versions())->first(fn ($v) => strcasecmp($v['name'], $out ?: $name) === 0 && strcasecmp($v['parent'] ?? '', $parentFull) === 0);
        if (! $made) {
            throw new \RuntimeException('The geodatabase did not record the new version.');
        }

        return $made['full_name'];
    }

    /** Delete a version with sde.delete_version. DEFAULT, and a version that has child versions, are refused. */
    public function deleteVersion(string $fullName): void
    {
        $all = collect($this->versions());
        $v = $all->first(fn ($x) => strcasecmp($x['full_name'], $fullName) === 0);
        if (! $v) {
            throw new \InvalidArgumentException("The version {$fullName} is not in this geodatabase.");
        }
        if (strcasecmp($v['name'], 'DEFAULT') === 0) {
            throw new \InvalidArgumentException('DEFAULT is never deleted.');
        }
        if ($all->contains(fn ($x) => strcasecmp($x['parent'] ?? '', $v['full_name']) === 0)) {
            throw new \InvalidArgumentException("{$v['full_name']} has child versions: delete those first.");
        }
        $stmt = $this->pdo->prepare('EXEC sde.delete_version ?');
        $stmt->execute([$v['full_name']]);
        while ($stmt->nextRowset()) {
        }
    }

    /**
     * The records of one feature class or table, geometry as GeoJSON in the class's own coordinates.
     * ArcGIS classes are read through their versioned view when ArcGIS made one (in the version useVersion() set,
     * else DEFAULT), else the base table.
     */
    public function features(string $path, ?int $limit = null, ?array $bbox = null): array
    {
        $item = collect($this->catalog()['items'])->firstWhere('path', $path);
        if (! $item || ! in_array($item['type'], ['Feature Class', 'Table'], true)) {
            throw new \InvalidArgumentException('That item is not a feature class or table in this database.');
        }
        $limit = max(1, min($limit ?? (int) config('survey_gdb.max_features', 20000), (int) config('survey_gdb.max_features', 20000)));
        $from = $this->q($item['schema']) . '.' . $this->q($item['read_from']);

        $cols = $this->columns($item['schema'], $item['read_from']);
        $geom = $item['geometry_column'] ?? null;
        $attrs = array_values(array_filter($cols, fn ($c) => $c['name'] !== $geom && ! in_array($c['type'], ['varbinary', 'image', 'binary', 'geometry', 'geography', 'timestamp', 'hierarchyid', 'xml'], true)));
        $select = array_map(fn ($c) => $this->q($c['name']), $attrs);
        if ($geom) {
            $select[] = $this->q($geom) . '.STAsBinary() AS [__wkb]';
        }
        $oid = isset($item['oid_field']) && collect($cols)->contains(fn ($c) => strcasecmp($c['name'], $item['oid_field']) === 0)
            ? $item['oid_field']
            : (collect($cols)->first(fn ($c) => strtoupper($c['name']) === 'OBJECTID')['name'] ?? null);
        $order = $oid ? ' ORDER BY ' . $this->q($oid) : '';

        // Only the shapes in a box (the map on screen, in the class's own coordinates): how a class too big to load
        // whole (Building_Outlines: 648,147) is drawn. The class's spatial index answers it.
        $where = '';
        $bind = [];
        if ($bbox !== null && $geom) {
            [$x0, $y0, $x1, $y1] = array_map('floatval', $bbox);
            $srid = (int) $this->pdo->query('SELECT TOP 1 ' . $this->q($geom) . ".STSrid FROM {$from} WHERE " . $this->q($geom) . ' IS NOT NULL')->fetchColumn();
            $where = ' WHERE ' . $this->q($geom) . '.STIntersects(geometry::STGeomFromText(?, ?)) = 1';
            $bind = [sprintf('POLYGON((%1$.3F %2$.3F, %3$.3F %2$.3F, %3$.3F %4$.3F, %1$.3F %4$.3F, %1$.3F %2$.3F))', min($x0, $x1), min($y0, $y1), max($x0, $x1), max($y0, $y1)), $srid];
        }
        $count = $this->pdo->prepare("SELECT COUNT_BIG(*) FROM {$from}{$where}");
        $count->execute($bind);
        $total = (int) $count->fetchColumn();
        $stmt = $this->pdo->prepare('SELECT TOP (' . $limit . ') ' . implode(', ', $select) . " FROM {$from}{$where}{$order}");
        $stmt->execute($bind);

        $features = [];
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $wkb = $r['__wkb'] ?? null;
            unset($r['__wkb']);
            foreach ($r as $k => $v) {
                if (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                    $r[$k] = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
                }
            }
            $features[] = ['type' => 'Feature', 'id' => $oid ? $r[$oid] : null, 'properties' => $r, 'geometry' => $geom ? Wkb::toGeoJson($wkb) : null];
        }

        return [
            'name' => $item['name'],
            'path' => $item['path'],
            'type' => $item['type'],
            'geometry' => $item['geometry'] ?? null,
            'srid' => $item['srid'] ?? null,
            'srtext' => $item['srtext'] ?? null,
            'read_from' => $item['read_from'],
            'oid_field' => $oid,
            'editable' => ! empty($item['editable']),
            'direct' => ! empty($item['direct']),
            'fields' => array_map(fn ($c) => ['name' => $c['name'], 'type' => $c['type']], $attrs),
            'total' => $total,
            'truncated' => $total > count($features),
            'fc' => ['type' => 'FeatureCollection', 'features' => $features],
        ];
    }

    /**
     * Edit one feature class inside a version, the way ArcGIS allows from SQL (user, 2026-11-27: "let read and write"):
     * sde.set_current_version + sde.edit_version (open), INSERT / UPDATE / DELETE on the class's versioned view, whose
     * ArcGIS triggers write the version's own delta tables, then sde.edit_version (close). New rows take their id from
     * sde.next_rowid (and a GlobalID from sde.next_globalid when the class has one). DEFAULT is never edited here:
     * edits go in a version and reach DEFAULT by Post.
     *
     * $ops: [['op' => 'insert', 'properties' => [...], 'geometry' => GeoJSON], ['op' => 'update', 'id' => n,
     * 'properties' => [...], 'geometry' => GeoJSON|null], ['op' => 'delete', 'id' => n]]. Geometry is in the class's
     * own coordinates. All or nothing: one failing op rolls every op back.
     */
    public function edit(string $path, string $versionFull, array $ops): array
    {
        $item = collect($this->catalog()['items'])->firstWhere('path', $path);
        if (! $item || ! in_array($item['type'], ['Feature Class', 'Table'], true)) {
            throw new \InvalidArgumentException('That item is not a feature class or table in this database.');
        }
        if (empty($item['editable'])) {
            throw new \InvalidArgumentException($item['short_name'] . ' is view only: it is a parcel fabric class, or not registered as versioned.');
        }
        if (! empty($item['direct'])) {
            return $this->editDirect($item, $ops);
        }
        $v = collect($this->versions())->first(fn ($x) => strcasecmp($x['full_name'], $versionFull) === 0);
        if (! $v || strcasecmp($v['name'], 'DEFAULT') === 0) {
            throw new \InvalidArgumentException('Edits go in a version, not DEFAULT: choose or create one in Geodatabase Connection Properties.');
        }
        if (! $ops || count($ops) > 500) {
            throw new \InvalidArgumentException('Between 1 and 500 edits at a time.');
        }

        $schema = $item['schema'];
        $view = $this->q($schema) . '.' . $this->q($item['read_from']);
        $oid = $item['oid_field'];
        $geom = $item['geometry_column'] ?? null;
        $cols = collect($this->columns($schema, $item['read_from']))->keyBy(fn ($c) => strtoupper($c['name']));
        $srid = $geom ? (int) ($this->pdo->query('SELECT TOP 1 ' . $this->q($geom) . ".STSrid FROM {$view} WHERE " . $this->q($geom) . ' IS NOT NULL')->fetchColumn() ?: ($item['srid'] ?? 0)) : 0;
        $globalId = $cols->first(fn ($c) => $c['type'] === 'uniqueidentifier' && strcasecmp($c['name'], 'GlobalID') === 0)['name'] ?? null;
        $system = ['SDE_STATE_ID', 'GDB_GEOMATTR_DATA', strtoupper($oid), strtoupper((string) $geom), strtoupper((string) $globalId)];

        // Attribute values a column can take, by its SQL type; unknown names and system columns are refused.
        $values = function (array $props) use ($cols, $system): array {
            $out = [];
            foreach ($props as $name => $val) {
                $c = $cols->get(strtoupper((string) $name));
                if (! $c || in_array(strtoupper($c['name']), $system, true) || str_starts_with((string) $name, '_')) {
                    continue;
                }
                if ($val === '' || $val === null) {
                    $out[$c['name']] = null;
                } elseif (in_array($c['type'], ['int', 'smallint', 'bigint', 'tinyint'], true)) {
                    if (! is_numeric($val) || (string) (int) $val !== (string) (0 + $val)) {
                        throw new \InvalidArgumentException("{$c['name']}: a whole number.");
                    }
                    $out[$c['name']] = (int) $val;
                } elseif (in_array($c['type'], ['numeric', 'decimal', 'float', 'real', 'money'], true)) {
                    if (! is_numeric($val)) {
                        throw new \InvalidArgumentException("{$c['name']}: a number.");
                    }
                    $out[$c['name']] = 0 + $val;
                } else {
                    $val = (string) $val;
                    if (! empty($c['length']) && $c['length'] > 0 && mb_strlen($val) > $c['length']) {
                        throw new \InvalidArgumentException("{$c['name']}: at most {$c['length']} characters.");
                    }
                    $out[$c['name']] = $val;
                }
            }

            return $out;
        };
        $wkt = function ($g) use ($geom, $item): ?string {
            if ($g === null) {
                return null;
            }
            if (! $geom) {
                throw new \InvalidArgumentException('This table has no shapes.');
            }
            $w = Wkb::geoJsonToWkt($g);
            $want = ['Polygon' => ['POLYGON', 'MULTIPOLYGON'], 'Polyline' => ['LINESTRING', 'MULTILINESTRING'], 'Point' => ['POINT'], 'Multipoint' => ['MULTIPOINT', 'POINT']][$item['geometry'] ?? ''] ?? null;
            if ($want && ! in_array(strtok($w, ' ('), $want, true)) {
                throw new \InvalidArgumentException('That shape does not fit a ' . strtolower($item['geometry']) . ' class.');
            }

            return $w;
        };
        $shapeSql = fn () => "geometry::STGeomFromText(?, {$srid})";

        $this->pdo->prepare('EXEC sde.set_current_version ?')->execute([$v['full_name']]);
        $this->pdo->prepare('EXEC sde.edit_version ?, 1')->execute([$v['full_name']]);
        $done = [];
        try {
            $this->pdo->beginTransaction();
            foreach ($ops as $i => $op) {
                $kind = $op['op'] ?? '';
                if ($kind === 'insert') {
                    $vals = $values((array) ($op['properties'] ?? []));
                    $shape = $wkt($op['geometry'] ?? null);
                    $id = 0;
                    $st = $this->pdo->prepare('EXEC sde.next_rowid ?, ?, ?');
                    $st->bindValue(1, $schema);
                    $st->bindValue(2, $this->baseTable($item));
                    $st->bindParam(3, $id, PDO::PARAM_INT | PDO::PARAM_INPUT_OUTPUT, 4);
                    $st->execute();
                    while ($st->nextRowset()) {
                    }
                    if (! $id) {
                        throw new \RuntimeException('The geodatabase gave no new row id.');
                    }
                    $names = [$this->q($oid)];
                    $marks = ['?'];
                    $bind = [$id];
                    if ($globalId) {
                        $gid = str_repeat(' ', 38);
                        $g = $this->pdo->prepare('EXEC sde.next_globalid ?');
                        $g->bindParam(1, $gid, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 38);
                        $g->execute();
                        $names[] = $this->q($globalId);
                        $marks[] = '?';
                        $bind[] = trim($gid);
                    }
                    foreach ($vals as $n => $x) {
                        $names[] = $this->q($n);
                        $marks[] = '?';
                        $bind[] = $x;
                    }
                    if ($shape !== null) {
                        $names[] = $this->q($geom);
                        $marks[] = $shapeSql();
                        $bind[] = $shape;
                    }
                    $this->pdo->prepare("INSERT INTO {$view} (" . implode(', ', $names) . ') VALUES (' . implode(', ', $marks) . ')')->execute($bind);
                    $done[] = ['op' => 'insert', 'id' => $id];
                } elseif ($kind === 'update' || $kind === 'delete') {
                    $id = (int) ($op['id'] ?? 0);
                    $hit = $this->pdo->prepare("SELECT COUNT(*) FROM {$view} WHERE " . $this->q($oid) . ' = ?');
                    $hit->execute([$id]);
                    if (! (int) $hit->fetchColumn()) {
                        throw new \InvalidArgumentException("Edit " . ($i + 1) . ": no feature {$id} in this version.");
                    }
                    if ($kind === 'delete') {
                        $this->pdo->prepare("DELETE FROM {$view} WHERE " . $this->q($oid) . ' = ?')->execute([$id]);
                    } else {
                        $vals = $values((array) ($op['properties'] ?? []));
                        $shape = array_key_exists('geometry', $op) ? $wkt($op['geometry']) : null;
                        $sets = [];
                        $bind = [];
                        foreach ($vals as $n => $x) {
                            $sets[] = $this->q($n) . ' = ?';
                            $bind[] = $x;
                        }
                        if ($shape !== null) {
                            $sets[] = $this->q($geom) . ' = ' . $shapeSql();
                            $bind[] = $shape;
                        }
                        if ($sets) {
                            $bind[] = $id;
                            $this->pdo->prepare("UPDATE {$view} SET " . implode(', ', $sets) . ' WHERE ' . $this->q($oid) . ' = ?')->execute($bind);
                        }
                    }
                    $done[] = ['op' => $kind, 'id' => $id];
                } else {
                    throw new \InvalidArgumentException('Edit ' . ($i + 1) . ': op is insert, update or delete.');
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            // Always close the edit session, saved or not.
            $this->pdo->prepare('EXEC sde.edit_version ?, 2')->execute([$v['full_name']]);
        }

        return $done;
    }

    /**
     * Edits to a feature class KLAES made (KlaesClasses): straight in its table, no versions. OBJECTID is the table's
     * own identity. Values and shapes are checked as for a versioned class. All or nothing.
     */
    private function editDirect(array $item, array $ops): array
    {
        if (! $ops || count($ops) > 500) {
            throw new \InvalidArgumentException('Between 1 and 500 edits at a time.');
        }
        $table = $this->q($item['schema']) . '.' . $this->q($item['read_from']);
        $cols = collect($this->columns($item['schema'], $item['read_from']))->keyBy(fn ($c) => strtoupper($c['name']));
        $srid = (int) ($item['srid'] ?? 0);
        $values = function (array $props) use ($cols): array {
            $out = [];
            foreach ($props as $name => $val) {
                $c = $cols->get(strtoupper((string) $name));
                if (! $c || in_array(strtoupper($c['name']), ['OBJECTID', 'SHAPE'], true)) {
                    continue;
                }
                if ($val === '' || $val === null) {
                    $out[$c['name']] = null;
                } elseif (in_array($c['type'], ['int', 'smallint', 'bigint'], true)) {
                    if (! is_numeric($val) || (string) (int) $val !== (string) (0 + $val)) {
                        throw new \InvalidArgumentException("{$c['name']}: a whole number.");
                    }
                    $out[$c['name']] = (int) $val;
                } elseif (in_array($c['type'], ['float', 'real', 'numeric', 'decimal'], true)) {
                    if (! is_numeric($val)) {
                        throw new \InvalidArgumentException("{$c['name']}: a number.");
                    }
                    $out[$c['name']] = 0 + $val;
                } elseif ($c['type'] === 'datetime2' && strtotime((string) $val) === false) {
                    throw new \InvalidArgumentException("{$c['name']}: a date.");
                } else {
                    $val = (string) $val;
                    if (! empty($c['length']) && $c['length'] > 0 && mb_strlen($val) > $c['length']) {
                        throw new \InvalidArgumentException("{$c['name']}: at most {$c['length']} characters.");
                    }
                    $out[$c['name']] = $val;
                }
            }

            return $out;
        };
        $shape = function ($g) use ($item): ?string {
            if ($g === null) {
                return null;
            }
            $w = Wkb::geoJsonToWkt($g);
            $want = ['Polygon' => ['POLYGON', 'MULTIPOLYGON'], 'Polyline' => ['LINESTRING', 'MULTILINESTRING'], 'Point' => ['POINT']][$item['geometry'] ?? ''] ?? null;
            if ($want && ! in_array(strtok($w, ' ('), $want, true)) {
                throw new \InvalidArgumentException('That shape does not fit a ' . strtolower($item['geometry']) . ' class.');
            }

            return $w;
        };
        $done = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($ops as $i => $op) {
                $kind = $op['op'] ?? '';
                if ($kind === 'insert') {
                    $vals = $values((array) ($op['properties'] ?? []));
                    $names = array_map(fn ($n) => $this->q($n), array_keys($vals));
                    $marks = array_fill(0, count($vals), '?');
                    $bind = array_values($vals);
                    if (($w = $shape($op['geometry'] ?? null)) !== null) {
                        $names[] = '[Shape]';
                        $marks[] = "geometry::STGeomFromText(?, {$srid})";
                        $bind[] = $w;
                    }
                    $sql = $names ? "INSERT INTO {$table} (" . implode(', ', $names) . ') OUTPUT INSERTED.[OBJECTID] VALUES (' . implode(', ', $marks) . ')'
                        : "INSERT INTO {$table} OUTPUT INSERTED.[OBJECTID] DEFAULT VALUES";
                    $st = $this->pdo->prepare($sql);
                    $st->execute($bind);
                    $done[] = ['op' => 'insert', 'id' => (int) $st->fetchColumn()];
                } elseif ($kind === 'update' || $kind === 'delete') {
                    $id = (int) ($op['id'] ?? 0);
                    $hit = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE [OBJECTID] = ?");
                    $hit->execute([$id]);
                    if (! (int) $hit->fetchColumn()) {
                        throw new \InvalidArgumentException('Edit ' . ($i + 1) . ": no feature {$id}.");
                    }
                    if ($kind === 'delete') {
                        $this->pdo->prepare("DELETE FROM {$table} WHERE [OBJECTID] = ?")->execute([$id]);
                    } else {
                        $vals = $values((array) ($op['properties'] ?? []));
                        $sets = array_map(fn ($n) => $this->q($n) . ' = ?', array_keys($vals));
                        $bind = array_values($vals);
                        if (array_key_exists('geometry', $op) && ($w = $shape($op['geometry'])) !== null) {
                            $sets[] = "[Shape] = geometry::STGeomFromText(?, {$srid})";
                            $bind[] = $w;
                        }
                        if ($sets) {
                            $bind[] = $id;
                            $this->pdo->prepare("UPDATE {$table} SET " . implode(', ', $sets) . ' WHERE [OBJECTID] = ?')->execute($bind);
                        }
                    }
                    $done[] = ['op' => $kind, 'id' => $id];
                } else {
                    throw new \InvalidArgumentException('Edit ' . ($i + 1) . ': op is insert, update or delete.');
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $done;
    }

    /** The class's base table name ("Building_Outlines"), as ArcGIS's registry knows it. */
    private function baseTable(array $item): string
    {
        return $item['short_name'];
    }

    /**
     * Administer Geodatabase on an ArcGIS geodatabase, read only (2026-11-27): who is connected
     * (sde.SDE_process_information) and the locks ArcGIS holds (state, table and object locks). Plain SQL Server
     * databases have none of these.
     */
    public function admin(): array
    {
        if ($this->kind() !== self::KIND_ESRI) {
            return ['connections' => [], 'locks' => []];
        }
        $safe = function (string $sql) {
            try {
                return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                return [];   // a table this release does not have, or no SELECT on it
            }
        };
        $conns = array_map(fn ($p) => ['sde_id' => (int) $p['sde_id'], 'user' => $p['owner'], 'machine' => $p['nodename'] ?? null,
            'direct' => isset($p['direct_connect']) ? $p['direct_connect'] === 'Y' : null, 'start' => $p['start_time'] ?? null],
            $safe('SELECT sde_id, owner, nodename, direct_connect, start_time FROM sde.SDE_process_information ORDER BY start_time DESC'));
        $locks = [];
        foreach ($safe('SELECT sde_id, state_id, lock_type FROM sde.SDE_state_locks') as $l) {
            $locks[] = ['sde_id' => (int) $l['sde_id'], 'kind' => 'State', 'on' => 'state ' . $l['state_id'], 'type' => $l['lock_type']];
        }
        foreach ($safe('SELECT sde_id, registration_id, lock_type FROM sde.SDE_table_locks') as $l) {
            $locks[] = ['sde_id' => (int) $l['sde_id'], 'kind' => 'Table', 'on' => 'registration ' . $l['registration_id'], 'type' => $l['lock_type']];
        }
        foreach ($safe('SELECT sde_id, object_id, object_type, lock_type FROM sde.SDE_object_locks') as $l) {
            $locks[] = ['sde_id' => (int) $l['sde_id'], 'kind' => 'Object', 'on' => 'object ' . $l['object_id'] . ' (type ' . $l['object_type'] . ')', 'type' => $l['lock_type']];
        }
        $who = collect($conns)->keyBy('sde_id');

        return ['connections' => $conns, 'locks' => array_map(fn ($l) => $l + ['user' => $who[$l['sde_id']]['user'] ?? null], $locks)];
    }

    // ----------------------------------------------------------------------------------------------------------

    private function esriCatalog(): array
    {
        $rows = $this->pdo->query("SELECT i.Path, i.Name, t.Name AS type FROM sde.GDB_ITEMS i JOIN sde.GDB_ITEMTYPES t ON t.UUID = i.Type
            WHERE t.Name IN ('Feature Dataset', 'Feature Class', 'Table', 'Coded Value Domain', 'Range Domain') ORDER BY i.Path, i.Name")->fetchAll(PDO::FETCH_ASSOC);

        $layers = [];
        foreach ($this->pdo->query("SELECT l.owner, l.table_name, l.spatial_column, s.auth_srid, s.srtext FROM sde.SDE_layers l LEFT JOIN sde.SDE_spatial_references s ON s.srid = l.srid")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $layers[strtoupper($l['owner'] . '.' . $l['table_name'])] = $l;
        }
        $registry = [];
        $rowids = [];
        foreach ($this->pdo->query('SELECT owner, table_name, registration_id, rowid_column FROM sde.SDE_table_registry')->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $registry[strtoupper($t['owner'] . '.' . $t['table_name'])] = (int) $t['registration_id'];
            $rowids[strtoupper($t['owner'] . '.' . $t['table_name'])] = $t['rowid_column'];
        }
        $tables = array_change_key_case(array_flip($this->pdo->query("SELECT s.name + '.' + o.name FROM sys.objects o JOIN sys.schemas s ON s.schema_id = o.schema_id WHERE o.type IN ('U', 'V')")->fetchAll(PDO::FETCH_COLUMN)), CASE_UPPER);
        $counts = $this->rowCounts();

        $items = [];
        foreach ($rows as $r) {
            if (in_array($r['type'], ['Coded Value Domain', 'Range Domain'], true)) {
                $items[] = ['path' => 'domain:' . $r['Name'], 'name' => $r['Name'], 'type' => $r['type'], 'dataset' => null];
                continue;
            }
            $segments = array_values(array_filter(explode('\\', (string) $r['Path'])));
            $full = end($segments) ?: $r['Name'];                       // DB.OWNER.Name
            $parts = explode('.', $full);
            $short = end($parts);
            $owner = count($parts) >= 2 ? $parts[count($parts) - 2] : 'dbo';
            $dataset = $r['type'] !== 'Feature Dataset' && count($segments) > 1 ? $segments[count($segments) - 2] : null;

            $item = ['path' => $r['Path'], 'name' => $full, 'short_name' => $short, 'type' => $r['type'], 'dataset' => $dataset, 'schema' => $owner];
            if ($r['type'] !== 'Feature Dataset') {
                $key = strtoupper($owner . '.' . $short);
                $reg = $registry[$key] ?? null;
                $view = $short . '_evw';
                $item['versioned'] = $reg !== null && isset($tables[strtoupper("{$owner}.a{$reg}")]);
                $item['read_from'] = isset($tables[strtoupper("{$owner}.{$view}")]) ? $view : $short;
                $item['oid_field'] = $rowids[$key] ?? null;
                // Editable from KLAES only through ArcGIS's own editing view (versioned, with its triggers). The
                // KANGISFabric parcel fabric has none, so it stays view-only: a plain edit would break its links.
                $item['editable'] = $item['versioned'] && $item['read_from'] === $view && $item['oid_field'] !== null;
                $item['count'] = $counts[$key] ?? null;
                if ($r['type'] === 'Feature Class' && isset($layers[$key])) {
                    $l = $layers[$key];
                    $item['geometry_column'] = $l['spatial_column'];
                    $item['srid'] = $l['auth_srid'] ? (int) $l['auth_srid'] : null;
                    $item['srtext'] = $l['srtext'];
                    $item['geometry'] = $this->geometryType($owner, $short, $l['spatial_column']);
                }
                if (! isset($tables[$key])) {
                    $item['missing'] = true;
                }
            }
            $items[] = $item;
        }

        $items = array_values(array_filter($items, fn ($i) => empty($i['missing'])));
        // Feature datasets and classes KLAES made in this geodatabase (KlaesClasses): listed with ArcGIS's own.
        try {
            $items = array_merge($items, (new KlaesClasses($this))->items($counts));
        } catch (\Throwable $e) {
            // A login that cannot read extended properties simply sees no KLAES classes.
        }

        return ['kind' => self::KIND_ESRI, 'items' => $items];
    }

    private function sqlCatalog(): array
    {
        $rows = $this->pdo->query("SELECT c.TABLE_SCHEMA s, c.TABLE_NAME t, c.COLUMN_NAME col, c.DATA_TYPE dt FROM INFORMATION_SCHEMA.COLUMNS c
            JOIN INFORMATION_SCHEMA.TABLES tb ON tb.TABLE_SCHEMA = c.TABLE_SCHEMA AND tb.TABLE_NAME = c.TABLE_NAME AND tb.TABLE_TYPE = 'BASE TABLE'
            WHERE c.DATA_TYPE IN ('geometry', 'geography') ORDER BY c.TABLE_SCHEMA, c.TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
        $counts = $this->rowCounts();
        $items = [];
        foreach ($rows as $r) {
            $key = $r['s'] . '.' . $r['t'];
            if (isset($items[$key])) {
                continue;
            }
            $srid = $this->pdo->query('SELECT TOP 1 ' . $this->q($r['col']) . '.STSrid FROM ' . $this->q($r['s']) . '.' . $this->q($r['t']) . ' WHERE ' . $this->q($r['col']) . ' IS NOT NULL')->fetchColumn();
            $items[$key] = ['path' => $key, 'name' => $key, 'short_name' => $r['t'], 'type' => 'Feature Class', 'dataset' => null, 'schema' => $r['s'],
                'read_from' => $r['t'], 'geometry_column' => $r['col'], 'srid' => $srid !== false ? (int) $srid : null,
                'srtext' => $srid ? 'EPSG:' . (int) $srid : null, 'versioned' => false, 'count' => $counts[strtoupper($key)] ?? null,
                'geometry' => $this->geometryType($r['s'], $r['t'], $r['col'])];
        }

        return ['kind' => self::KIND_SQL, 'items' => array_values($items)];
    }

    private function geometryType(string $schema, string $table, string $col): ?string
    {
        try {
            $t = $this->pdo->query('SELECT TOP 1 ' . $this->q($col) . '.STGeometryType() FROM ' . $this->q($schema) . '.' . $this->q($table) . ' WHERE ' . $this->q($col) . ' IS NOT NULL')->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }

        return $t ? (str_contains($t, 'Polygon') ? 'Polygon' : (str_contains($t, 'Line') ? 'Polyline' : (str_contains($t, 'Point') ? 'Point' : $t))) : null;
    }

    private function rowCounts(): array
    {
        $out = [];
        foreach ($this->pdo->query("SELECT s.name + '.' + t.name n, SUM(p.rows) c FROM sys.tables t JOIN sys.schemas s ON s.schema_id = t.schema_id
            JOIN sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0, 1) GROUP BY s.name, t.name")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[strtoupper($r['n'])] = (int) $r['c'];
        }

        return $out;
    }

    private function columns(string $schema, string $table): array
    {
        $st = $this->pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $st->execute([$schema, $table]);

        return array_map(fn ($r) => ['name' => $r['COLUMN_NAME'], 'type' => strtolower($r['DATA_TYPE']), 'length' => $r['CHARACTER_MAXIMUM_LENGTH'] !== null ? (int) $r['CHARACTER_MAXIMUM_LENGTH'] : null], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private function q(string $name): string
    {
        return '[' . str_replace(']', ']]', $name) . ']';
    }
}
