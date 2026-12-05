<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The e-Charting Plan's default fields in Configurable Entries (Plotting Layer Fields › e-Charting › Plan, 2026-11-29),
 * as the Plan table was made with (SurveyFeatureLayer::CHARTING_PLAN_FIELDS): Name and SheetID fixed (KLAES uses them),
 * the rest default fields admins may change or switch off. Additive: rows only, none overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasColumn('survey_plotting_fields', 'kind')) return;
        $db = DB::connection('sqlsrv');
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
    }

    public function down(): void
    {
        DB::connection('sqlsrv')->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', Layer::PLAN_ROLE)->delete();
    }
};
