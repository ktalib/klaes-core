<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * Site Plan_Sketch: Land Use brings the Purpose (Kunle, 2026-12-05: "is it not land use that will bring the purpose?"),
 * so Land Use moves up to just before Purpose, on the layer (#990149) and in the Configurable Entries template (kind
 * planning). Order only; no field added or removed. The layer's fields and the template rows before are in storage/backups.
 */
return new class extends Migration
{
    private const LAYER = 990149;

    public function up(): void
    {
        $db = DB::connection('sqlsrv');
        $tpl = $db->table('survey_plotting_fields')->where('kind', 'planning')->whereIn('name', ['purpose', 'land_use'])->get();
        $layer = Layer::find(self::LAYER);
        Storage::disk('local')->put('backups/site_plan_sketch_land_use_order_' . date('Ymd_His') . '.json',
            json_encode(['template' => $tpl, 'layer_fields' => $layer ? $layer->fields : null], JSON_PRETTY_PRINT));

        $db->transaction(function () use ($db, $tpl, $layer) {
            $sort = $tpl->keyBy('name');
            if ($sort->has('purpose') && $sort->has('land_use') && $sort['land_use']->sort > $sort['purpose']->sort) {
                $db->table('survey_plotting_fields')->where('id', $sort['land_use']->id)->update(['sort' => $sort['purpose']->sort, 'updated_at' => now()]);
                $db->table('survey_plotting_fields')->where('id', $sort['purpose']->id)->update(['sort' => $sort['land_use']->sort, 'updated_at' => now()]);
            }
            if (! $layer) return;
            $fields = $layer->fields ?: [];
            $names = array_column($fields, 'name');
            $u = array_search('land_use', $names, true);
            $p = array_search('purpose', $names, true);
            if ($u === false || $p === false || $u < $p) return;
            $use = $fields[$u];
            array_splice($fields, $u, 1);
            array_splice($fields, $p, 0, [$use]);
            $layer->fields = array_values($fields);
            $layer->save();
        });
        Log::info('Site Plan_Sketch: Land Use moved before Purpose', ['layer' => self::LAYER]);
    }

    public function down(): void
    {
        // Order only; the backup in storage/backups holds the order before.
    }
};
