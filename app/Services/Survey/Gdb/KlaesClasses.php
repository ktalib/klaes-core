<?php

namespace App\Services\Survey\Gdb;

use PDO;

/**
 * Feature classes and feature datasets KLAES makes inside an ArcGIS geodatabase (SectionalTitlingDB; user, 2026-11-27:
 * "we have to be able to [make] these two in our system").
 *
 * A feature class is a real SQL Server spatial table in the database (OBJECTID identity key, the fields asked for, a
 * `Shape` geometry column in the class's coordinate system, a spatial index), so ArcGIS users can open it as a plain
 * spatial table. ArcGIS's own catalog tables (sde.GDB_ITEMS ...) are never written: the class is not registered as
 * versioned, and is edited directly. KLAES knows its classes by an extended property on the table, and its feature
 * datasets (a grouping only KLAES shows) by one on the database, so both travel with the database itself.
 */
class KlaesClasses
{
    public const CLASS_PROP = 'KLAES_feature_class';
    public const DATASETS_PROP = 'KLAES_feature_datasets';
    public const PATH_PREFIX = '\\KLAES:';

    /** Field types offered, and their SQL Server columns. */
    public const TYPES = ['text' => 'nvarchar', 'integer' => 'int', 'double' => 'float', 'date' => 'datetime2(0)'];

    /** Shape types, as ArcGIS names them. */
    public const GEOMETRIES = ['Point', 'Polyline', 'Polygon'];

    /** Where Kano lies in Minna / UTM 32N, with room around it: the spatial index's box. */
    private const BOX_26332 = [150000, 1000000, 850000, 1550000];

    public function __construct(private SqlServerGeodatabase $g)
    {
    }

    /** The feature datasets KLAES keeps in this database. */
    public function datasets(): array
    {
        $v = $this->g->pdo()->query("SELECT CAST(value AS nvarchar(max)) FROM sys.extended_properties WHERE class = 0 AND name = N'" . self::DATASETS_PROP . "'")->fetchColumn();
        $list = $v ? json_decode($v, true) : [];

        return is_array($list) ? array_values(array_unique(array_filter($list, 'is_string'))) : [];
    }

    /** The KLAES-made classes: [schema, table, dataset, geometry, srid]. */
    public function classes(): array
    {
        $rows = $this->g->pdo()->query("SELECT s.name AS sch, t.name AS tbl, CAST(p.value AS nvarchar(max)) AS meta FROM sys.extended_properties p
            JOIN sys.tables t ON t.object_id = p.major_id JOIN sys.schemas s ON s.schema_id = t.schema_id
            WHERE p.class = 1 AND p.minor_id = 0 AND p.name = N'" . self::CLASS_PROP . "'")->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function ($r) {
            $m = json_decode((string) $r['meta'], true) ?: [];

            return ['schema' => $r['sch'], 'table' => $r['tbl'], 'dataset' => $m['dataset'] ?? null, 'geometry' => $m['geometry'] ?? null, 'srid' => (int) ($m['srid'] ?? 0)];
        }, $rows);
    }

    /**
     * Catalog items for the KLAES datasets and classes, shaped as SqlServerGeodatabase's own: a class is `direct`
     * (edited straight in its table, no versions), keyed by OBJECTID, read from its table.
     */
    public function items(array $counts = []): array
    {
        $items = [];
        foreach ($this->datasets() as $ds) {
            $items[] = ['path' => self::PATH_PREFIX . $ds, 'name' => $ds, 'short_name' => $ds, 'type' => 'Feature Dataset', 'dataset' => null, 'klaes' => true];
        }
        foreach ($this->classes() as $c) {
            $items[] = [
                'path' => self::PATH_PREFIX . ($c['dataset'] ? $c['dataset'] . '\\' : '') . $c['schema'] . '.' . $c['table'],
                'name' => $c['table'], 'short_name' => $c['table'], 'type' => 'Feature Class', 'dataset' => $c['dataset'], 'schema' => $c['schema'],
                'read_from' => $c['table'], 'geometry_column' => 'Shape', 'geometry' => $c['geometry'], 'srid' => $c['srid'] ?: null,
                'srtext' => $c['srid'] ? 'EPSG:' . $c['srid'] : null, 'versioned' => false, 'editable' => true, 'direct' => true, 'klaes' => true,
                'oid_field' => 'OBJECTID', 'count' => $counts[strtoupper($c['schema'] . '.' . $c['table'])] ?? null,
            ];
        }

        return $items;
    }

    /** New feature dataset (a KLAES grouping kept on the database). */
    public function createDataset(string $name): void
    {
        $this->checkName($name, 'A feature dataset name');
        $list = $this->datasets();
        if (collect($list)->contains(fn ($x) => strcasecmp($x, $name) === 0)) {
            throw new \InvalidArgumentException("There is already a feature dataset {$name}.");
        }
        $this->saveDatasets(array_merge($list, [$name]));
    }

    /** Delete a KLAES feature dataset: only when no class is in it. */
    public function deleteDataset(string $name): void
    {
        if (collect($this->classes())->contains(fn ($c) => strcasecmp((string) $c['dataset'], $name) === 0)) {
            throw new \InvalidArgumentException("{$name} still holds feature classes: delete or move them first.");
        }
        $this->saveDatasets(array_values(array_filter($this->datasets(), fn ($x) => strcasecmp($x, $name) !== 0)));
    }

    /**
     * New feature class: CREATE TABLE in dbo with OBJECTID, the fields and Shape, the spatial index, and the KLAES
     * property. $fields: [['name' => , 'type' => text|integer|double|date, 'length' => n]]. All or nothing.
     */
    public function createClass(string $name, string $geometry, int $srid, ?string $dataset, array $fields): string
    {
        $this->checkName($name, 'A feature class name');
        if (! in_array($geometry, self::GEOMETRIES, true)) {
            throw new \InvalidArgumentException('The shape type is Point, Polyline or Polygon.');
        }
        if ($dataset !== null && $dataset !== '' && ! collect($this->datasets())->contains(fn ($x) => strcasecmp($x, $dataset) === 0)) {
            throw new \InvalidArgumentException("There is no KLAES feature dataset {$dataset}.");
        }
        $pdo = $this->g->pdo();
        $exists = $pdo->prepare("SELECT COUNT(*) FROM sys.objects WHERE schema_id = SCHEMA_ID('dbo') AND name = ?");
        $exists->execute([$name]);
        if ((int) $exists->fetchColumn()) {
            throw new \InvalidArgumentException("Something called {$name} is already in this database: choose another name.");
        }
        $cols = ['[OBJECTID] int IDENTITY(1,1) NOT NULL'];
        $seen = ['OBJECTID' => true, 'SHAPE' => true];
        foreach ($fields as $f) {
            $fn = trim((string) ($f['name'] ?? ''));
            $this->checkName($fn, 'A field name');
            if (isset($seen[strtoupper($fn)])) {
                throw new \InvalidArgumentException("The field {$fn} is there twice (or is OBJECTID / Shape, which every class has).");
            }
            $seen[strtoupper($fn)] = true;
            $type = self::TYPES[$f['type'] ?? ''] ?? throw new \InvalidArgumentException("{$fn}: the type is text, integer, double or date.");
            if ($type === 'nvarchar') {
                $len = max(1, min(4000, (int) ($f['length'] ?? 255)));
                $type = "nvarchar({$len})";
            }
            $cols[] = $this->g->quote($fn) . " {$type} NULL";
        }
        $cols[] = '[Shape] geometry NULL';
        $cols[] = 'CONSTRAINT ' . $this->g->quote('PK_' . $name) . ' PRIMARY KEY CLUSTERED ([OBJECTID])';
        [$x0, $y0, $x1, $y1] = $srid === 26332 ? self::BOX_26332 : [-180, -90, 180, 90];
        $meta = json_encode(['dataset' => $dataset ?: null, 'geometry' => $geometry, 'srid' => $srid, 'made' => now()->toDateTimeString()]);

        $pdo->beginTransaction();
        try {
            $pdo->exec('CREATE TABLE [dbo].' . $this->g->quote($name) . ' (' . implode(', ', $cols) . ')');
            $pdo->exec('ALTER TABLE [dbo].' . $this->g->quote($name) . ' ADD CONSTRAINT ' . $this->g->quote('CK_' . $name . '_srid') . " CHECK ([Shape] IS NULL OR [Shape].STSrid = {$srid})");
            $pdo->exec('CREATE SPATIAL INDEX ' . $this->g->quote('SIDX_' . $name) . ' ON [dbo].' . $this->g->quote($name)
                . " ([Shape]) USING GEOMETRY_AUTO_GRID WITH (BOUNDING_BOX = ({$x0}, {$y0}, {$x1}, {$y1}))");
            $st = $pdo->prepare("EXEC sp_addextendedproperty @name = N'" . self::CLASS_PROP . "', @value = ?, @level0type = N'SCHEMA', @level0name = N'dbo', @level1type = N'TABLE', @level1name = ?");
            $st->execute([$meta, $name]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::PATH_PREFIX . ($dataset ? $dataset . '\\' : '') . 'dbo.' . $name;
    }

    /** Delete a feature class KLAES made (its table and everything in it). Classes ArcGIS made are refused. */
    public function deleteClass(string $schema, string $table): void
    {
        if (! collect($this->classes())->contains(fn ($c) => strcasecmp($c['schema'], $schema) === 0 && strcasecmp($c['table'], $table) === 0)) {
            throw new \InvalidArgumentException("{$table} was not made by KLAES: it is not deleted from here.");
        }
        $this->g->pdo()->exec('DROP TABLE ' . $this->g->quote($schema) . '.' . $this->g->quote($table));
    }

    private function saveDatasets(array $list): void
    {
        $pdo = $this->g->pdo();
        $json = json_encode(array_values($list));
        $has = (int) $pdo->query("SELECT COUNT(*) FROM sys.extended_properties WHERE class = 0 AND name = N'" . self::DATASETS_PROP . "'")->fetchColumn();
        if (! $list) {
            // None left: the note goes, so the database is as it was.
            if ($has) {
                $pdo->exec("EXEC sp_dropextendedproperty @name = N'" . self::DATASETS_PROP . "'");
            }

            return;
        }
        $st = $pdo->prepare('EXEC ' . ($has ? 'sp_updateextendedproperty' : 'sp_addextendedproperty') . " @name = N'" . self::DATASETS_PROP . "', @value = ?");
        $st->execute([$json]);
    }

    private function checkName(string $name, string $what): void
    {
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,59}$/', $name)) {
            throw new \InvalidArgumentException("{$what} starts with a letter and has only letters, digits and _ (at most 60).");
        }
    }
}
