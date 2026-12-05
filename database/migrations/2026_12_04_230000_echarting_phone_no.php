<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\PlotAllottees;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * Phone No. on e-Charting plots (Kunle, 2026-12-04: "the attribute table needs to contain phone numbers ... both
 * Charting Layers ... backfill with FileNo if available"): every part that carries Original / Current Allottee gets
 * Phone No. after them (as new layers do, Layer charting fields). Filled by PlotAllottees from the plot's file numbers;
 * the plots already saved are filled by `php artisan echarting:refresh-allottees`. Additive; fields before in storage/backups.
 */
return new class extends Migration
{
    public function up(): void
    {
        $field = ['name' => PlotAllottees::PHONE, 'alias' => 'Phone No.', 'type' => 'text', 'length' => 40];
        $backup = [];
        DB::connection('sqlsrv')->transaction(function () use ($field, &$backup) {
            foreach (Layer::query()->whereIn('id', PlotAllottees::layerIds())->get() as $part) {
                $fields = $part->fields ?: [];
                $names = array_column($fields, 'name');
                if (in_array($field['name'], $names, true)) continue;
                $backup[$part->id] = $fields;
                $at = array_search('CurrentAllottee', $names, true);
                array_splice($fields, $at === false ? count($fields) : $at + 1, 0, [$field]);
                $part->fields = $fields; $part->save();
            }
        });
        if ($backup) Storage::disk('local')->put('backups/echarting_phone_no_' . date('Ymd_His') . '.json', json_encode($backup, JSON_PRETTY_PRINT));
        Log::info('Phone No. added to e-Charting parts', ['parts' => array_keys($backup)]);
    }

    public function down(): void
    {
        // Left in place: phone numbers may have been filled. The backup holds the fields before.
    }
};
