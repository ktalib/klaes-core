<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * Curved sides (Kunle, 2026-12-04, ArcMap Parcel Details' Radius / Chord): every plotting / e-Charting Lines part gets
 * Radius (m), Arc Length (m) and Chord (m) after its Distance, as new layers do (Layer::PLOTTING_ROLES). Additive: a
 * field already there is left; empty for the straight lines saved so far. The fields before are kept in storage/backups.
 */
return new class extends Migration
{
    private const ADD = [
        ['name' => 'radius', 'alias' => 'Radius (m)', 'type' => 'decimal', 'length' => 18],
        ['name' => 'arc_length', 'alias' => 'Arc Length (m)', 'type' => 'decimal', 'length' => 18],
        ['name' => 'chord', 'alias' => 'Chord (m)', 'type' => 'decimal', 'length' => 18],
    ];

    public function up(): void
    {
        $tops = Layer::query()->whereNull('parent_id')->whereIn('geometry_type', [Layer::PLOTTING, Layer::CHARTING])->pluck('id');
        $parts = Layer::query()->whereIn('parent_id', $tops)->where('plotting_role', 'lines')->get();
        $backup = [];
        DB::connection('sqlsrv')->transaction(function () use ($parts, &$backup) {
            foreach ($parts as $part) {
                $fields = $part->fields ?: [];
                $names = array_column($fields, 'name');
                $add = array_values(array_filter(self::ADD, fn ($f) => ! in_array($f['name'], $names, true)));
                if (! $add) continue;
                $backup[$part->id] = $fields;
                $at = array_search('distance', $names, true);
                array_splice($fields, $at === false ? count($fields) : $at + 1, 0, $add);
                $part->fields = $fields; $part->save();
            }
        });
        if ($backup) Storage::disk('local')->put('backups/lines_curve_fields_' . date('Ymd_His') . '.json', json_encode($backup, JSON_PRETTY_PRINT));
        Log::info('Curve fields added to Lines parts', ['parts' => array_keys($backup)]);
    }

    public function down(): void
    {
        // Left in place: curves may have been saved into them. The backup holds the fields before.
    }
};
