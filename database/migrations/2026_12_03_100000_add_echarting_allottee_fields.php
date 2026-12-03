<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Change Request 02122026 item 3: Original Allottee and Current Allottee on the e-Charting plot. Two default fields in
 * Configurable Entries (Plotting Layer Fields › e-Charting › Plots), added to every existing e-Charting Plots part
 * (PlottingFieldDefaults::applyToExisting), and to the Preliminary e-Charting Points part, whose "Mark the plot (point)"
 * carries the plot's file details. Additive: rows and fields added, none overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasColumn('survey_plotting_fields', 'kind')) return;
        $db = DB::connection('sqlsrv');
        $have = $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', 'polygon')->pluck('name')->map(fn ($n) => strtolower($n))->all();
        $sort = (int) $db->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', 'polygon')->max('sort');
        $new = collect(Layer::CHARTING_EXTRA['polygon'])->whereIn('name', Layer::ALLOTTEE_FIELDS);
        $rows = [];
        foreach ($new as $f) {
            if (in_array(strtolower($f['name']), $have, true)) continue;
            $rows[] = ['kind' => Layer::CHARTING, 'role' => 'polygon', 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'],
                'default_value' => null, 'is_fixed' => false, 'is_active' => true, 'sort' => ++$sort, 'created_at' => now(), 'updated_at' => now()];
        }
        if ($rows) $db->table('survey_plotting_fields')->insert($rows);
        app(\App\Services\Survey\PlottingFieldDefaults::class)->applyToExisting();

        // Preliminary e-Charting Points: "Mark the plot (point)" saves the plot's file details on the point.
        if (! Layer::layerKindInstalled()) return;
        $prelim = Layer::query()->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_preliminary')->pluck('id');
        foreach (Layer::query()->whereIn('parent_id', $prelim)->where('plotting_role', 'points')->get() as $part) {
            $fields = array_values((array) $part->fields);
            $names = array_map(fn ($f) => strtolower($f['name'] ?? ''), $fields);
            foreach ($new as $f) if (! in_array(strtolower($f['name']), $names, true)) $fields[] = $f;
            if (count($fields) !== count($names)) { $part->fields = $fields; $part->saveQuietly(); }
        }
    }

    public function down(): void
    {
        // Additive: the fields stay on the layers (their values are data); the Configurable Entries rows go.
        DB::connection('sqlsrv')->table('survey_plotting_fields')->where('kind', Layer::CHARTING)->where('role', 'polygon')->whereIn('name', Layer::ALLOTTEE_FIELDS)->delete();
    }
};
