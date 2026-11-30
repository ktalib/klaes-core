<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Building layer (KADCA) (Kunle, first Plot Fabric recording; user 2026-11-29): survey_plotting_fields kind 'building',
 * role polygon: PlotID, Footprint Area, the site plan picture and its corners (filled by KLAES), then BP File No.,
 * Building Use, Floors, Remarks (editable in Configurable Entries). The layer itself is marked by
 * survey_feature_layers.layer_kind = 'building' (column from 2026_11_29_150000). Additive: new rows only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        if (! $s->hasTable('survey_plotting_fields') || ! $s->hasColumn('survey_plotting_fields', 'kind')) return;
        $have = $db->table('survey_plotting_fields')->where('kind', Layer::BUILDING)->where('role', 'polygon')->pluck('name')->map(fn ($n) => strtolower($n))->all();
        $now = now();
        $rows = [];
        foreach ([[Layer::BUILDING_FIELDS, true, 0], [Layer::BUILDING_EXTRA, false, 100]] as [$list, $fixed, $at]) {
            foreach ($list as $i => $f) {
                if (in_array(strtolower($f['name']), $have, true)) continue;
                $rows[] = ['kind' => Layer::BUILDING, 'role' => 'polygon', 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                    'default_value' => null, 'is_fixed' => $fixed, 'is_active' => true, 'sort' => $at + $i, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        if ($rows) $db->table('survey_plotting_fields')->insert($rows);
    }

    public function down(): void
    {
        // Left in place: Building layers (KADCA) keep their fields.
    }
};
