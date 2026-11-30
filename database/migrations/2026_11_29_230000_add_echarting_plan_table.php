<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\PlottingLayers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * e-Charting starts from the Plan (Kunle, recordings 142-145, 2026-11-29): a flat Plan table as the fourth part of every
 * e-Charting layer, and PlanID on the plot (filled by KLAES from the active plan). Additive:
 *  - survey_layer_features.rel_plan_id: PlanID as a persisted computed column, indexed (as rel_plot_id);
 *  - survey_plotting_fields: the PlanID key row for the e-Charting Polygon;
 *  - each e-Charting layer gets its Plan table, and its Polygon the PlanID field (first, with the keys).
 * The Polygon parts' fields before the change are written to storage/app/backups first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');

        if ($s->hasTable('survey_layer_features') && ! $s->hasColumn('survey_layer_features', 'rel_plan_id')) {
            $db->statement("ALTER TABLE survey_layer_features ADD rel_plan_id AS (CASE WHEN ISJSON(attribute_values) = 1 THEN TRY_CAST(JSON_VALUE(attribute_values, '$.PlanID') AS bigint) END) PERSISTED");
        }
        if ($s->hasColumn('survey_layer_features', 'rel_plan_id')
            && ! $db->selectOne("SELECT 1 AS x FROM sys.indexes WHERE object_id = OBJECT_ID('survey_layer_features') AND name = 'survey_layer_features_rel_plan_id_index'")) {
            $db->statement('CREATE INDEX survey_layer_features_rel_plan_id_index ON survey_layer_features (rel_plan_id)');
        }

        if ($s->hasColumn('survey_plotting_fields', 'kind')
            && ! $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', 'polygon')->where('name', 'PlanID')->exists()) {
            // The keys lead: PlanID first, the rows after it move down one.
            $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', 'polygon')->where('is_fixed', 1)->increment('sort');
            $db->table('survey_plotting_fields')->insert(['kind' => Layer::CHARTING, 'role' => 'polygon', 'name' => 'PlanID', 'alias' => 'Plan ID', 'type' => 'integer',
                'length' => 18, 'default_value' => null, 'is_fixed' => true, 'is_active' => true, 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        if (! $s->hasColumn('survey_feature_layers', 'plotting_role')) return;
        $charting = Layer::query()->where('geometry_type', Layer::CHARTING)->get();
        $polys = Layer::query()->whereIn('parent_id', $charting->pluck('id'))->where('plotting_role', 'polygon')->get();
        @mkdir(storage_path('app/backups'), 0775, true);
        file_put_contents(storage_path('app/backups/echarting_polygon_fields_before_plan_' . now()->format('Ymd_His') . '.json'),
            json_encode($polys->map(fn ($p) => ['id' => $p->id, 'parent_id' => $p->parent_id, 'fields' => $p->fields])->values(), JSON_PRETTY_PRINT));

        $db->transaction(function () use ($charting, $polys) {
            foreach ($charting as $c) app(PlottingLayers::class)->addPlanPart($c);
            foreach ($polys as $p) {
                $fields = (array) ($p->fields ?: []);
                if (collect($fields)->contains(fn ($f) => ($f['name'] ?? null) === 'PlanID')) continue;
                array_unshift($fields, ['name' => 'PlanID', 'alias' => 'Plan ID', 'type' => 'integer', 'length' => 18, 'domain' => null, 'key' => true]);
                $p->fields = $fields;
                $p->save();
            }
        });
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        // The Plan tables go only while they hold no plans.
        foreach (Layer::query()->where('plotting_role', Layer::PLAN_ROLE)->get() as $plan) {
            if (! $db->table('survey_layer_features')->where('survey_feature_layer_id', $plan->id)->exists()) $plan->forceDelete();
        }
        if ($s->hasColumn('survey_layer_features', 'rel_plan_id')) {
            $db->statement('DROP INDEX survey_layer_features_rel_plan_id_index ON survey_layer_features');
            $db->statement('ALTER TABLE survey_layer_features DROP COLUMN rel_plan_id');
        }
        $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', 'polygon')->where('name', 'PlanID')->delete();
    }
};
