<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Charting layer (Physical Planning) (Kunle, first Plot Fabric recording: "for physical planning and KAMMA ... you just
 * draw the polygon and then come with the dimension like you did before ... give it a name ... once they finish the
 * geometry, this thing should come out where they will enter the attributes"; user 2026-11-29: Physical Planning first,
 * the suggested fields).
 *  - survey_feature_layers.layer_kind: 'planning' marks such a layer (a polygon layer; null for every other layer).
 *  - survey_plotting_fields kind 'planning', role polygon: Area / Perimeter (filled by KLAES) and the default fields,
 *    editable in Configurable Entries.
 * Additive: a new nullable column and new rows; no existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'layer_kind')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->string('layer_kind', 20)->nullable();
            });
        }
        if ($s->hasTable('survey_plotting_fields') && $s->hasColumn('survey_plotting_fields', 'kind')) {
            $have = $db->table('survey_plotting_fields')->where('kind', Layer::PLANNING)->where('role', 'polygon')->pluck('name')->map(fn ($n) => strtolower($n))->all();
            $now = now();
            $rows = [];
            foreach (Layer::PLANNING_FIELDS as $i => $f) {
                if (! in_array(strtolower($f['name']), $have, true)) {
                    $rows[] = ['kind' => Layer::PLANNING, 'role' => 'polygon', 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                        'default_value' => null, 'is_fixed' => true, 'is_active' => true, 'sort' => $i, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (Layer::PLANNING_EXTRA as $i => $f) {
                if (! in_array(strtolower($f['name']), $have, true)) {
                    $rows[] = ['kind' => Layer::PLANNING, 'role' => 'polygon', 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                        'default_value' => null, 'is_fixed' => false, 'is_active' => true, 'sort' => 100 + $i, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($rows) $db->table('survey_plotting_fields')->insert($rows);
        }
    }

    public function down(): void
    {
        // Left in place: layers made as Physical Planning charting layers keep their kind and fields.
    }
};
