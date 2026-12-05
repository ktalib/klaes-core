<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;

/*
 * Cadastral > Preliminary e-Charting_Buffer (Kunle's layer list + the user's choice, 2026-12-04: "one shared layer"):
 * every buffer made on the Cadastral map goes into this one general polygon layer (layer_kind buffer) in the Cadastral
 * dataset, with the buffer's distance, the plot it came from and that plot's file details. Additive: made once.
 */
return new class extends Migration
{
    private const NAME = 'Preliminary e-Charting_Buffer';

    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled() || ! Layer::generalInstalled()) return;
        if (Layer::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(self::NAME)])->exists()) return;
        $f = fn ($name, $alias, $type, $length = null) => ['name' => $name, 'alias' => $alias, 'type' => $type, 'length' => $length, 'domain' => null];
        Layer::create([
            'name' => self::NAME, 'alias' => self::NAME, 'geometry_type' => 'polygon', 'layer_kind' => Layer::BUFFER, 'color' => '#d97706',
            'fields' => [
                $f('BUFF_DIST', 'Buffer distance (m)', 'decimal', 18),
                $f('ORIG_FID', 'Original FID', 'integer', 18),
                $f('mlsfNo', 'MLS File No.', 'text', 100),
                $f('kangisFileNo', 'KANGIS File No.', 'text', 100),
                $f('NewKANGISFileno', 'New KANGIS File No.', 'text', 100),
                $f('plotNo', 'Plot No.', 'text', 100),
                $f('districtName', 'District', 'text', 100),
                $f('lgaName', 'LGA', 'text', 100),
            ],
            'geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'Cadastral', 'is_general' => 1,
            'created_by' => \App\Models\User::find(1)?->id, 'created_by_name' => 'KLAES (Cadastral buffer)',
        ]);
    }

    public function down(): void
    {
        // Left in place: a layer with buffers on it is not removed.
    }
};
