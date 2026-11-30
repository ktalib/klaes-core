<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The e-Charting Plan table back (Kunle, 2026-11-29, after migration 2026_11_29_235900 took it out: "why did you remove
 * ... the plan section ... where you can add extra fields to the plan"), WITHOUT PlanID: the plot stays linked to its UTM
 * sheet only (SheetID). Undoes only the Plan part of 235900:
 *  - the e-Charting layers' Plan tables soft-deleted by it come back (their plans stay deleted: they were tests);
 *  - the Plan's default fields (Configurable Entries > e-Charting > Plan) are put back, as migration 240000 made them.
 * Rows touched are written to storage/app/backups first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        if (! $s->hasColumn('survey_feature_layers', 'plotting_role') || ! $s->hasColumn('survey_plotting_fields', 'kind')) return;

        $charting = $db->table('survey_feature_layers')->where('geometry_type', Layer::CHARTING)->whereNull('deleted_at')->pluck('id');
        $plans = $db->table('survey_feature_layers')->whereIn('parent_id', $charting)->where('plotting_role', Layer::PLAN_ROLE)->whereNotNull('deleted_at')->get(['id', 'parent_id', 'deleted_at']);
        @mkdir(storage_path('app/backups'), 0775, true);
        file_put_contents(storage_path('app/backups/echarting_plan_table_back_' . now()->format('Ymd_His') . '.json'), json_encode([
            'plan_parts' => $plans,
            'plan_fields' => $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', Layer::PLAN_ROLE)->get(),
        ], JSON_PRETTY_PRINT));

        $db->transaction(function () use ($db, $plans) {
            foreach ($plans as $p) {
                // one Plan table per e-Charting layer: only when the layer has no live one
                if ($db->table('survey_feature_layers')->where('parent_id', $p->parent_id)->where('plotting_role', Layer::PLAN_ROLE)->whereNull('deleted_at')->exists()) continue;
                $db->table('survey_feature_layers')->where('id', $p->id)->update(['deleted_at' => null, 'updated_at' => now()]);
            }
            $have = $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', Layer::PLAN_ROLE)->pluck('name')->map(fn ($n) => strtolower($n))->all();
            $rows = [];
            foreach (Layer::CHARTING_PLAN_FIELDS as $i => $f) {
                if (in_array(strtolower($f['name']), $have, true)) continue;
                $fixed = in_array($f['name'], Layer::PLAN_FIXED, true);
                $d = $f['default'] ?? null;
                $rows[] = ['kind' => Layer::CHARTING, 'role' => Layer::PLAN_ROLE, 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'],
                    'default_value' => $d === null ? null : (is_bool($d) ? ($d ? '1' : '0') : (string) $d), 'is_fixed' => $fixed, 'is_active' => true,
                    'sort' => $fixed ? $i : 100 + $i, 'created_at' => now(), 'updated_at' => now()];
            }
            if ($rows) $db->table('survey_plotting_fields')->insert($rows);
        });
    }

    public function down(): void
    {
        // Restore from the backup file written by up().
    }
};
