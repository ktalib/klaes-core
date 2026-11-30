<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Plot Fabric keys (Kunle, 2026-11-28): Plot → Line → Point (plotting) and Sheet → Plot → Line → Point (e-Charting).
 *  - survey_plotting_fields gets a kind (plotting | charting); the key fields (PointID, PlotID, LineID, Sequence,
 *    FromPointID, ToPointID; SheetID on a charting plot) are seeded as fixed fields, first; the e-Charting layer's
 *    fields (his "Charting Layer Fields.xlsx") are seeded for kind charting.
 *  - survey_layer_features gets persisted computed columns over the JSON keys ("computed column", his words), indexed,
 *    so plots, lines and points can be joined in SQL.
 * Additive: new column/rows/computed columns; the one existing plotting layer has no features.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');

        // Each step checks for itself, so a run stopped half-way can be run again.
        $index = fn (string $n) => (bool) $db->selectOne("SELECT 1 AS x FROM sys.indexes WHERE object_id = OBJECT_ID('survey_plotting_fields') AND name = ?", [$n]);
        if ($s->hasTable('survey_plotting_fields')) {
            if (! $s->hasColumn('survey_plotting_fields', 'kind')) {
                $s->table('survey_plotting_fields', function (Blueprint $t) {
                    $t->string('kind', 10)->default('plotting');
                });
            }
            if ($index('survey_plotting_fields_role_name_unique')) {
                $db->statement('DROP INDEX survey_plotting_fields_role_name_unique ON survey_plotting_fields');   // a unique index, not a constraint
            }
            if (! $index('survey_plotting_fields_kind_role_name_unique')) {
                $s->table('survey_plotting_fields', function (Blueprint $t) {
                    $t->unique(['kind', 'role', 'name']);
                });
            }
        }

        if ($s->hasTable('survey_plotting_fields')) {
            $now = now();
            foreach (Layer::KINDS as $kind) {
                foreach (array_keys(Layer::PLOTTING_ROLES) as $role) {
                    $have = $db->table('survey_plotting_fields')->where('kind', $kind)->where('role', $role)->pluck('name')->map(fn ($n) => strtolower($n))->all();
                    // The fixed fields, keys first: existing fixed rows move down so the keys lead.
                    $fixed = Layer::fixedFields($kind, $role);
                    $rows = [];
                    foreach ($fixed as $i => $f) {
                        if (in_array(strtolower($f['name']), $have, true)) {
                            $db->table('survey_plotting_fields')->where('kind', $kind)->where('role', $role)->where('name', $f['name'])->update(['sort' => $i]);
                            continue;
                        }
                        $rows[] = ['kind' => $kind, 'role' => $role, 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                            'default_value' => null, 'is_fixed' => true, 'is_active' => true, 'sort' => $i, 'created_at' => $now, 'updated_at' => $now];
                    }
                    $extra = $kind === Layer::CHARTING ? (Layer::CHARTING_EXTRA[$role] ?? []) : [];   // charting has no beacons: no beacon_type
                    foreach ($extra as $i => $f) {
                        if (in_array(strtolower($f['name']), $have, true)) continue;
                        $rows[] = ['kind' => $kind, 'role' => $role, 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                            'default_value' => $f['default'] ?? null, 'is_fixed' => false, 'is_active' => true, 'sort' => 100 + $i, 'created_at' => $now, 'updated_at' => $now];
                    }
                    foreach (array_chunk($rows, 50) as $chunk) {
                        $db->table('survey_plotting_fields')->insert($chunk);
                    }
                }
            }
        }

        if ($s->hasTable('survey_layer_features')) {
            foreach (['rel_plot_id' => 'PlotID', 'rel_from_point_id' => 'FromPointID', 'rel_to_point_id' => 'ToPointID', 'rel_sheet_id' => 'SheetID'] as $col => $key) {
                if (! $s->hasColumn('survey_layer_features', $col)) {
                    $db->statement("ALTER TABLE survey_layer_features ADD {$col} AS (CASE WHEN ISJSON(attribute_values) = 1 THEN TRY_CAST(JSON_VALUE(attribute_values, '$.{$key}') AS bigint) END) PERSISTED");
                }
                if (! $db->selectOne("SELECT 1 AS x FROM sys.indexes WHERE object_id = OBJECT_ID('survey_layer_features') AND name = ?", ["survey_layer_features_{$col}_index"])) {
                    $db->statement("CREATE INDEX survey_layer_features_{$col}_index ON survey_layer_features ({$col})");
                }
            }
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        foreach (['rel_plot_id', 'rel_from_point_id', 'rel_to_point_id', 'rel_sheet_id'] as $col) {
            if ($s->hasColumn('survey_layer_features', $col)) {
                $db->statement("DROP INDEX survey_layer_features_{$col}_index ON survey_layer_features");
                $db->statement("ALTER TABLE survey_layer_features DROP COLUMN {$col}");
            }
        }
        if ($s->hasColumn('survey_plotting_fields', 'kind')) {
            $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->delete();
            $db->table('survey_plotting_fields')->whereIn('name', ['PointID', 'PlotID', 'LineID', 'Sequence', 'FromPointID', 'ToPointID', 'SheetID'])->delete();
            $s->table('survey_plotting_fields', fn (Blueprint $t) => $t->dropUnique(['kind', 'role', 'name']));
            $s->table('survey_plotting_fields', fn (Blueprint $t) => $t->dropColumn('kind'));
            $s->table('survey_plotting_fields', fn (Blueprint $t) => $t->unique(['role', 'name']));
        }
    }
};
