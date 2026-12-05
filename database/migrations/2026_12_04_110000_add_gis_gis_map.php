<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * GIS › GIS on its own map (user, 2026-12-04, asked why it showed KANGIS: "2" = its own map, apart from KANGIS › GIS).
 * GisAreas 'gis' (module "GIS - GIS", which already exists): one general Charting layer, GIS, in a GIS dataset of the
 * KLAES geodatabase, and the dataset listed in KLAES_GDB.gdb_datasets. Additive only: each row only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled()) return;
        $g = GisAreas::GEODATABASE;
        $admin = \App\Models\User::find(1);
        if (! Layer::query()->whereRaw('LOWER(name) = ?', ['gis'])->exists()) {
            Layer::create([
                'name' => 'GIS', 'alias' => 'GIS', 'geometry_type' => 'polygon', 'layer_kind' => Layer::PLANNING, 'color' => '#2563eb',
                'fields' => app(\App\Services\Survey\PlottingFieldDefaults::class)->forNewLayer('polygon', Layer::PLANNING),
                'geodatabase' => $g, 'feature_dataset' => 'GIS',
                'is_general' => 1, 'created_by' => $admin?->id, 'created_by_name' => 'KLAES (GIS map)',
            ]);
        }

        if (! Schema::connection('gdb')->hasTable('gdb_datasets')) return;
        $t = DB::connection('gdb')->table('gdb_datasets');
        if (! (clone $t)->whereRaw('LOWER(geodatabase) = ? AND LOWER(name) = ?', [strtolower($g), 'gis'])->exists()) {
            (clone $t)->insert(['geodatabase' => $g, 'name' => 'GIS', 'created_by' => $admin?->id, 'created_by_name' => 'KLAES (GIS map)', 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        // Left in place: a layer with plots on it is not removed.
    }
};
