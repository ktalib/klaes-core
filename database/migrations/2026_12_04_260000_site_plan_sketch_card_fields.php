<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * The Recommended Site Plan card's details are the Site Plan_Sketch attributes (Kunle, 2026-12-04: "transpose those
 * details in that card and put it under the attribute, so that once they finish sketching they fill the attribute"):
 * File No., File Title, Plot No., District, LGA, Location, Map Sheet, Layout / TP No., Purpose, in the card's order.
 * Added to the layer (#990149, no shapes yet) and to the Configurable Entries template (kind planning) so a new
 * Site Plan (Sketch) layer gets them too. Land Use, Zoning, Remarks and Agency stay, after them. Additive; the layer's
 * fields and the template rows before are in storage/backups.
 */
return new class extends Migration
{
    private const LAYER = 990149;

    /** name => [alias, length, sort] in the card's order (Plot No., District, LGA, Location: KLAES rule). */
    private const ORDER = [
        'file_no'     => ['File No.', 100, 100],
        'file_title'  => ['File Title', 255, 101],
        'plot_no'     => ['Plot No.', 100, 102],
        'district'    => ['District', 100, 103],
        'lga'         => ['LGA', 100, 104],
        'location'    => ['Location', 255, 105],
        'utm_sheet'   => ['Map Sheet', 100, 106],
        'layout_name' => ['Layout / TP No.', 150, 107],
        'purpose'     => ['Purpose', 255, 108],
        'land_use'    => ['Land Use', 100, 109],
        'zoning'      => ['Zoning', 100, 110],
        'remarks'     => ['Remarks', 400, 111],
    ];

    public function up(): void
    {
        $db = DB::connection('sqlsrv');
        $tpl = $db->table('survey_plotting_fields')->where('kind', 'planning')->orderBy('sort')->get();
        $layer = Layer::find(self::LAYER);
        Storage::disk('local')->put('backups/site_plan_sketch_card_fields_' . date('Ymd_His') . '.json',
            json_encode(['template' => $tpl, 'layer_fields' => $layer ? $layer->fields : null], JSON_PRETTY_PRINT));

        $db->transaction(function () use ($db, $tpl, $layer) {
            // The template (Configurable Entries › e-Charting fields, kind planning).
            $have = $tpl->keyBy('name');
            foreach (self::ORDER as $name => [$alias, $len, $sort]) {
                if ($row = $have->get($name)) {
                    $db->table('survey_plotting_fields')->where('id', $row->id)->update(['alias' => $alias, 'sort' => $sort, 'updated_at' => now()]);
                } else {
                    $db->table('survey_plotting_fields')->insert(['kind' => 'planning', 'role' => 'polygon', 'name' => $name, 'alias' => $alias,
                        'type' => 'text', 'length' => $len, 'is_fixed' => 0, 'is_active' => 1, 'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            // The layer: its keys first, then the card's fields, then any other field it has (Agency).
            if (! $layer) return;
            $fields = collect($layer->fields ?: [])->keyBy('name');
            $out = $fields->filter(fn ($f) => ! empty($f['key']))->values()->all();
            foreach (self::ORDER as $name => [$alias, $len]) {
                $f = $fields->get($name) ?? ['name' => $name, 'type' => 'text', 'length' => $len];
                $out[] = ['alias' => $alias] + $f;
            }
            foreach ($fields as $name => $f) {
                if (empty($f['key']) && ! isset(self::ORDER[$name])) $out[] = $f;
            }
            $layer->fields = array_values(array_map(fn ($f) => array_merge($f, ['alias' => $f['alias']]), $out));
            $layer->save();
        });
        Log::info('Site Plan_Sketch: Recommended Site Plan fields added', ['layer' => self::LAYER]);
    }

    public function down(): void
    {
        // Left in place: values may have been typed. The backup holds the fields and template rows before.
    }
};
