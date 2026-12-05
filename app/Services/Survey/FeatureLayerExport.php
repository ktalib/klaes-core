<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyPlanUpload as Plan;
use Symfony\Component\Process\Process;

/**
 * Create Feature > Save to this computer (Kunle, 2026-11-23: "you save directly on the server, or on your local machine
 * as a shapefile, or as a layer inside a geodatabase"). A layer kept on this computer is not stored in KLAES: the map
 * sends its definition and shapes (already X / Y in the chosen system) and GDAL writes a zipped Shapefile or a layer
 * inside a zipped File Geodatabase, with the layer's own fields even before it has shapes. Nothing is kept here.
 * Same GDAL environment as PlanCheckGdb; the converter is resources/gis/layer_export.py.
 */
class FeatureLayerExport
{
    public const FORMATS = ['shp' => 'Shapefile', 'gdb' => 'File Geodatabase'];

    public const MAX_FEATURES = 5000;

    /**
     * @param ?array $lists the KLAES lists whose values may go into the file (the portal: FeatureDomainSources::PORTAL;
     *                      null = any, and domains saved on the maps too)
     * @return string the zip's path (the caller deletes it after sending)
     */
    public function make(array $data, ?array $lists = null): string
    {
        if (! PlanCheckGdb::available()) {
            throw new \RuntimeException('The Shapefile / Geodatabase writer (GDAL) is not installed on this server.');
        }
        if (! array_key_exists((string) $data['epsg'], Plan::COORD_SYSTEMS)) {
            throw new \InvalidArgumentException('Unknown coordinate system.');
        }
        $one = $this->layer($data, $lists);

        return $this->run([
            'format' => $data['format'], 'epsg' => (int) $data['epsg'], 'name' => $data['name'], 'gdb' => $data['gdb'] ?? null,
            'geometry_type' => $data['geometry_type'], 'fields' => $one['fields'], 'subtypes' => $one['subtypes'], 'features' => $one['features'],
            'into' => $data['into'] ?? null, 'feature_dataset' => $data['feature_dataset'] ?? null,
        ]);
    }

    /**
     * A plotting layer kept on this computer (Kunle, 2026-11-23): its Points, Lines and Polygon written together, as
     * three Shapefiles in the zip or three layers inside one File Geodatabase.
     *
     * @param array $layers [{name, geometry_type, fields, subtypes, features}] × 3
     */
    public function makeMany(array $data, array $layers, ?array $lists = null): string
    {
        if (! PlanCheckGdb::available()) {
            throw new \RuntimeException('The Shapefile / Geodatabase writer (GDAL) is not installed on this server.');
        }
        if (! array_key_exists((string) $data['epsg'], Plan::COORD_SYSTEMS)) {
            throw new \InvalidArgumentException('Unknown coordinate system.');
        }

        return $this->run([
            'format' => $data['format'], 'epsg' => (int) $data['epsg'], 'name' => $data['name'], 'gdb' => $data['gdb'] ?? null,
            // Each layer may name its own feature dataset (a KLAES server geodatabase, 2026-11-24).
            'layers' => array_map(fn ($l) => ['name' => $l['name'], 'geometry_type' => $l['geometry_type'], 'feature_dataset' => $l['feature_dataset'] ?? null]
                + $this->fabricRole($l) + $this->layer($l, $lists), array_values($this->withSheets($layers))),
            'into' => $data['into'] ?? null, 'feature_dataset' => $data['feature_dataset'] ?? null,
        ]);
    }

    /**
     * A plotting / e-Charting layer's part (2026-11-29): its role (points, lines, polygon, sheets) and its group (the
     * plotting layer's name), so the .gdb gets its relationship classes. The parts carry KLAES_OID, the shape's own KLAES
     * id, which PlotID / FromPointID / ToPointID hold (the .gdb numbers its OBJECTIDs afresh).
     */
    private function fabricRole(array $l): array
    {
        $role = $l['role'] ?? null;

        return in_array($role, ['points', 'lines', 'polygon', 'sheets', 'plan'], true) && is_string($l['group'] ?? null) && $l['group'] !== ''
            ? ['role' => $role, 'group' => mb_substr($l['group'], 0, 52)] : [];
    }

    /** An e-Charting layer's Plots carry SheetID: the sheets they name go with them as a table (SheetID, Sheet). */
    private function withSheets(array $layers): array
    {
        foreach ($layers as $l) {
            if (($l['role'] ?? null) !== 'polygon' || ! in_array('SheetID', array_column($l['fields'] ?? [], 'name'), true)) continue;
            $ids = collect($l['features'] ?? [])->map(fn ($f) => $f['properties']['SheetID'] ?? null)->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v)->unique()->values()->all();
            $rows = $ids && \App\Services\CadastralDept\MetricSheets::installed()
                ? \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('metric_sheets')->whereIn('id', $ids)->orderBy('id')->get(['id', 'label']) : collect();
            $layers[] = ['name' => mb_substr(($l['group'] ?? 'Plots') . ' Sheets', 0, 60), 'geometry_type' => \App\Models\Survey\SurveyFeatureLayer::TABLE, 'role' => 'sheets', 'group' => $l['group'] ?? null,
                'fields' => [['name' => 'SheetID', 'type' => 'integer', 'alias' => 'Sheet ID'], ['name' => 'Sheet', 'type' => 'text', 'alias' => 'UTM / Intelligent Sheet']],
                'features' => $rows->map(fn ($r) => ['geometry' => null, 'properties' => ['SheetID' => (int) $r->id, 'Sheet' => $r->label]])->all()];
        }

        return $layers;
    }

    /** One layer's fields (with their domains' values), subtypes and shapes, as the converter takes them. */
    private function layer(array $data, ?array $lists): array
    {
        // A table (New > Table, 2026-11-27) has rows, no shapes.
        $table = $data['geometry_type'] === \App\Models\Survey\SurveyFeatureLayer::TABLE;
        $type = $table ? null : ['point' => 'Point', 'line' => 'LineString', 'polygon' => 'Polygon'][$data['geometry_type']];
        // Each field's drop-down with its values, so the file carries it (user, 2026-11-23): a Geodatabase as domains,
        // a Shapefile as <layer>_domains.csv. The subtypes go with their own defaults and domains.
        $data['fields'] = array_map(fn ($f) => ['name' => $f['name'], 'type' => $f['type'], 'alias' => mb_substr(trim((string) ($f['alias'] ?? '')), 0, 60) ?: null,
            'domain' => $this->codes($f['domain'] ?? null, $lists),
            'default' => is_scalar($f['default'] ?? null) && (string) $f['default'] !== '' ? mb_substr((string) $f['default'], 0, 400) : null], $data['fields']);
        $data['subtypes'] = $this->subtypes($data['subtypes'] ?? null, array_column($data['fields'], 'name'), $lists);
        // A plotting / e-Charting part: KLAES_OID first (the shape's KLAES id, which the keys hold).
        $oid = in_array($this->fabricRole($data)['role'] ?? null, ['points', 'lines', 'polygon', 'plan'], true) && ! in_array('KLAES_OID', array_column($data['fields'], 'name'), true);
        if ($oid) array_unshift($data['fields'], ['name' => 'KLAES_OID', 'type' => 'integer', 'alias' => 'KLAES OBJECTID', 'domain' => null, 'default' => null]);
        $names = array_column($data['fields'], 'name');
        $features = [];
        foreach ((array) ($data['features'] ?? []) as $f) {
            $g = $f['geometry'] ?? null;
            if (! $table && (! is_array($g) || ($g['type'] ?? null) !== $type || ! is_array($g['coordinates'] ?? null))) {
                continue;
            }
            $props = [];
            foreach ($names as $n) {
                $v = $f['properties'][$n] ?? null;
                $props[$n] = is_scalar($v) ? (is_string($v) ? mb_substr($v, 0, 4000) : $v) : null;
            }
            if ($oid) $props['KLAES_OID'] = is_numeric($f['oid'] ?? null) ? (int) $f['oid'] : null;
            $features[] = ['geometry' => $table ? null : ['type' => $type, 'coordinates' => $g['coordinates']], 'properties' => $props];
            if (count($features) > self::MAX_FEATURES) {
                throw new \InvalidArgumentException('Too many shapes for one file (limit ' . self::MAX_FEATURES . ').');
            }
        }

        // KLAES_OID and the keys that name another shape are written as the layer's own OBJECTIDs (1, 2, 3 ...), as the
        // map shows them since 2026-11-30, not KLAES's row ids (Kunle, 2026-12-04: "thought you fixed this KLAES_OID").
        // Both sides change together, so the relationship classes still join.
        if ($oid) $features = self::withLayerOids($features);

        return ['fields' => array_values($data['fields']), 'subtypes' => $data['subtypes'], 'features' => $features];
    }

    /** Runs resources/gis/layer_export.py on the spec; returns the zip's path. */
    private function run(array $spec): string
    {
        $dir = storage_path('app/tmp/feature-layer-export');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $old) {   // anything a failed send left behind
            if (filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $base = $dir . DIRECTORY_SEPARATOR . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $in = $base . '.json';
        $out = $base . '.zip';
        // Into an existing File Geodatabase (Kunle, 2026-11-23: "how can you say geodatabase name instead of the
        // path?"): the map sends the .gdb chosen on the computer; the layer is added to it (one of the same name is
        // replaced) and the whole .gdb comes back. Its files sit flat inside the .gdb folder.
        $existing = null;
        if (! empty($spec['into'])) {
            if ($spec['format'] !== 'gdb') throw new \InvalidArgumentException('Only a File Geodatabase can be added to.');
            $existing = $base . '-in' . DIRECTORY_SEPARATOR . 'existing.gdb';
            mkdir($existing, 0775, true);
            foreach ($spec['into'] as $f) {
                $name = (string) ($f['path'] ?? '');
                if (! preg_match('/^[A-Za-z0-9 _.\-]{1,120}$/', $name) || $name === '.' || $name === '..') throw new \InvalidArgumentException('The geodatabase has a file that cannot be read: ' . mb_substr($name, 0, 60));
                $bytes = base64_decode((string) ($f['b64'] ?? ''), true);
                if ($bytes === false) throw new \InvalidArgumentException('The geodatabase could not be read.');
                file_put_contents($existing . DIRECTORY_SEPARATOR . $name, $bytes);
            }
            $spec['existing_gdb'] = $existing;
        }
        unset($spec['into']);
        file_put_contents($in, json_encode($spec));

        try {
            $p = new Process([PlanCheckGdb::PYTHON, '-I', resource_path('gis/layer_export.py'), $in, $out]);
            $p->setTimeout(90);
            $p->run();
            if (! $p->isSuccessful() || ! is_file($out)) {
                throw new \RuntimeException('GDAL could not write the file: ' . trim(mb_substr($p->getErrorOutput() ?: $p->getOutput(), -400)));
            }
        } finally {
            @unlink($in);
            if ($existing) {
                array_map('unlink', glob($existing . DIRECTORY_SEPARATOR . '*') ?: []);
                @rmdir($existing);
                @rmdir(dirname($existing));
            }
        }

        return $out;
    }

    /**
     * The feature datasets of a .gdb chosen on the computer, and the feature classes in each (Kunle, 2026-11-23: "if
     * you are saving inside a feature dataset ... you have to browse to that feature dataset").
     *
     * @return array{datasets: string[], classes: array<array{name: string, dataset: ?string}>}
     */
    public function datasets(array $into): array
    {
        if (! PlanCheckGdb::available()) {
            throw new \RuntimeException('The Geodatabase reader (GDAL) is not installed on this server.');
        }
        $dir = storage_path('app/tmp/feature-layer-export') . DIRECTORY_SEPARATOR . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '-ds';
        $gdb = $dir . DIRECTORY_SEPARATOR . 'chosen.gdb';
        mkdir($gdb, 0775, true);
        try {
            foreach ($into as $f) {
                $name = (string) ($f['path'] ?? '');
                if (! preg_match('/^[A-Za-z0-9 _.\-]{1,120}$/', $name) || $name === '.' || $name === '..') throw new \InvalidArgumentException('The geodatabase has a file that cannot be read: ' . mb_substr($name, 0, 60));
                $bytes = base64_decode((string) ($f['b64'] ?? ''), true);
                if ($bytes === false) throw new \InvalidArgumentException('The geodatabase could not be read.');
                file_put_contents($gdb . DIRECTORY_SEPARATOR . $name, $bytes);
            }
            $p = new Process([PlanCheckGdb::PYTHON, '-I', resource_path('gis/layer_export.py'), '--datasets', $gdb]);
            $p->setTimeout(60);
            $p->run();
            $j = json_decode(trim($p->getOutput()), true);
            if (! $p->isSuccessful() || ! is_array($j)) {
                throw new \InvalidArgumentException('That folder could not be read as a File Geodatabase.');
            }

            return ['datasets' => array_values(array_map('strval', $j['datasets'] ?? [])), 'classes' => array_values($j['classes'] ?? [])];
        } finally {
            array_map('unlink', glob($gdb . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($gdb);
            @rmdir($dir);
        }
    }

    /** The zip's files, for the map to write straight into the folder / .gdb chosen on the computer. */
    public static function files(string $zip): array
    {
        $z = new \ZipArchive();
        if ($z->open($zip) !== true) throw new \RuntimeException('The file made could not be read back.');
        $out = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = str_replace('\\', '/', $z->getNameIndex($i));
            if (str_ends_with($n, '/')) continue;
            $out[] = ['path' => $n, 'b64' => base64_encode((string) $z->getFromIndex($i))];
        }
        $z->close();

        return $out;
    }

    public const MAX_CODES = 20000;

    /** A field's domain (as the map links it) with its values: [name, codes [[code, description]], note]; null = none. */
    private function codes($dm, ?array $lists): ?array
    {
        if (! is_array($dm) || empty($dm['kind'])) return null;
        $kind = $dm['kind'];
        if ($kind === 'table') {
            $key = (string) ($dm['source'] ?? '');
            if (! FeatureDomainSources::exists($key) || ($lists !== null && ! in_array($key, $lists, true))) return null;
            $name = FeatureDomainSources::label($key);
            if (FeatureDomainSources::isLarge($key)) return ['name' => $name, 'codes' => [], 'note' => 'KLAES list ' . $name . ': too long to include (look it up in KLAES)'];
            $vals = array_slice(FeatureDomainSources::values($key), 0, self::MAX_CODES);

            return ['name' => $name, 'codes' => array_map(fn ($v) => [$v, $v], $vals), 'note' => 'KLAES list ' . $name];
        }
        if ($kind === 'saved') {
            if ($lists !== null) return null;
            $link = ['kind' => 'saved', 'id' => (int) ($dm['id'] ?? 0)];
            $vals = FeatureDomainSources::valuesFor($link);
            if (! $vals) return null;
            $desc = FeatureDomainSources::descriptionsFor($link);
            $d = \App\Models\Survey\SurveyFeatureDomain::find($link['id']);

            return ['name' => mb_substr((string) ($d->name ?? $dm['name'] ?? 'Domain'), 0, 120),
                'codes' => array_map(fn ($v, $k) => [$v, ($desc[$k] ?? '') !== '' ? $desc[$k] : $v], $vals, array_keys($vals)),
                'note' => (string) ($d->description ?? '')];
        }
        $vals = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($dm['values'] ?? [])), 'strlen'));

        return $vals ? ['name' => mb_substr((string) ($dm['name'] ?? 'Drop-down values'), 0, 120), 'codes' => array_map(fn ($v) => [$v, $v], array_slice($vals, 0, self::MAX_CODES)), 'note' => ''] : null;
    }

    /** The layer's subtypes for the file: codes, descriptions, default values and domains (with their values). */
    private function subtypes($st, array $names, ?array $lists): ?array
    {
        if (! is_array($st) || ! in_array($st['field'] ?? null, $names, true)) return null;
        $items = [];
        foreach (array_slice((array) ($st['items'] ?? []), 0, 255) as $it) {
            if (! is_array($it) || ! preg_match('/^-?\d{1,9}$/', (string) ($it['code'] ?? ''))) continue;
            $defaults = [];
            foreach ((array) ($it['defaults'] ?? []) as $n => $v) {
                if (in_array($n, $names, true) && is_scalar($v)) $defaults[$n] = mb_substr((string) $v, 0, 400);
            }
            $domains = [];
            foreach ((array) ($it['domains'] ?? []) as $n => $dm) {
                if (in_array($n, $names, true) && ($c = $this->codes($dm, $lists))) $domains[$n] = $c;
            }
            $items[] = ['code' => (int) $it['code'], 'description' => mb_substr(trim((string) ($it['description'] ?? '')), 0, 120), 'defaults' => (object) $defaults, 'domains' => (object) $domains];
        }

        return $items ? ['field' => $st['field'], 'default' => (int) ($st['default'] ?? $items[0]['code']), 'items' => $items] : null;
    }

    /** The fields of a plotting / e-Charting part that hold another shape's KLAES row id. */
    public const KEY_FIELDS = ['KLAES_OID', 'PlotID', 'FromPointID', 'ToPointID', 'PlanID'];

    /**
     * Row ids in KLAES_OID / PlotID / FromPointID / ToPointID / PlanID -> the shapes' per-layer OBJECTIDs
     * (survey_layer_features.oid). A value that is no saved shape (a layer kept on this computer) stays as it is.
     */
    public static function withLayerOids(array $features): array
    {
        $ids = [];
        foreach ($features as $f) foreach (self::KEY_FIELDS as $k) {
            $v = $f['properties'][$k] ?? null;
            if (is_numeric($v) && (int) $v > 0) $ids[(int) $v] = true;
        }
        if (! $ids || ! \App\Models\Survey\SurveyLayerFeature::oidInstalled()) return $features;
        $map = [];
        foreach (array_chunk(array_keys($ids), 1000) as $chunk) {
            foreach (\Illuminate\Support\Facades\DB::connection('sqlsrv')->table(\Illuminate\Support\Facades\DB::raw('survey_layer_features WITH (NOLOCK)'))
                ->whereIn('id', $chunk)->whereNotNull('oid')->get(['id', 'oid']) as $r) $map[(int) $r->id] = (int) $r->oid;
        }
        foreach ($features as $i => $f) foreach (self::KEY_FIELDS as $k) {
            $v = $f['properties'][$k] ?? null;
            if (is_numeric($v) && isset($map[(int) $v])) $features[$i]['properties'][$k] = $map[(int) $v];
        }

        return $features;
    }
}
