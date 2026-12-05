<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * KLAESGISDB › Special_Assignment (Kunle via the user, 2026-12-04: "Add a Dataset for Special Assignment · Contravention ·
 * Point · Polygon"): one feature dataset with Contravention as two feature classes, Contravention_Point and
 * Contravention_Polygon. General layers. The fields are a first set (property details in the KLAES order: Plot No.,
 * District, LGA, Location) until Kunle sends his list. Additive: made once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::generalInstalled()) return;
        $f = fn ($name, $alias, $type, $length = null) => ['name' => $name, 'alias' => $alias, 'type' => $type, 'length' => $length, 'domain' => null];
        $fields = [
            $f('ContraventionType', 'Contravention Type', 'text', 100),
            $f('FileNo', 'File No.', 'text', 100),
            $f('PlotNo', 'Plot No.', 'text', 100),
            $f('District', 'District', 'text', 100),
            $f('LGA', 'LGA', 'text', 100),
            $f('Location', 'Location', 'text', 250),
            $f('Description', 'Description', 'text', 1000),
            $f('DateObserved', 'Date Observed', 'date'),
            $f('Status', 'Status', 'text', 50),
            $f('Remarks', 'Remarks', 'text', 1000),
        ];
        $common = ['geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'Special_Assignment', 'is_general' => 1, 'fields' => $fields,
            'created_by' => \App\Models\User::find(1)?->id, 'created_by_name' => 'KLAES (Special Assignment)'];
        DB::connection('sqlsrv')->transaction(function () use ($common) {
            foreach ([['Contravention_Point', 'point', '#dc2626'], ['Contravention_Polygon', 'polygon', '#b91c1c']] as [$name, $geom, $color]) {
                if (Layer::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) continue;
                Layer::create($common + ['name' => $name, 'alias' => $name, 'geometry_type' => $geom, 'color' => $color]);
            }
        });
        Log::info('Special_Assignment dataset made (Contravention point + polygon)');
    }

    public function down(): void
    {
        // Left in place: contraventions may have been recorded.
    }
};
