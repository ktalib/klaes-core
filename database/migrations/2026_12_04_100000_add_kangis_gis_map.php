<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * KANGIS › GIS › Digital Map, and GIS › GIS (user's recording, 2026-12-04: "KANGIS LIS ... rename it to just KANGIS,
 * everything under it under LIS ... then we'll have GIS, and put that digital map under it"; the GIS module's GIS entry
 * opens the same map). The map works on its own KANGIS dataset of the KLAES geodatabase, as SLTR and ST do (user: "Yes").
 *  - The module "KANGIS - GIS" (user_roles, KANGIS department), granted in the permission grid. "GIS - GIS" opens the
 *    same map (GisAreas::AREAS['kangis']).
 *  - One general Charting layer, KANGIS, in the KANGIS dataset, and the dataset listed in KLAES_GDB.gdb_datasets.
 * Additive only: each row is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('sqlsrv');
        $admin = \App\Models\User::find(1);

        if (Schema::connection('sqlsrv')->hasTable('user_roles') && ! $db->table('user_roles')->where('name', 'KANGIS - GIS')->exists()) {
            $db->table('user_roles')->insert([
                'name' => 'KANGIS - GIS', 'guard_name' => 'web', 'description' => 'KANGIS - GIS: the Digital Map on the KANGIS dataset (reference layers + digitizing)',
                'department_id' => 6, 'level' => 'High', 'user_type' => 'Operations', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled()) return;
        $g = GisAreas::GEODATABASE;
        if (! Layer::query()->whereRaw('LOWER(name) = ?', ['kangis'])->exists()) {
            Layer::create([
                'name' => 'KANGIS', 'alias' => 'KANGIS', 'geometry_type' => 'polygon', 'layer_kind' => Layer::PLANNING, 'color' => '#ca8a04',
                'fields' => app(\App\Services\Survey\PlottingFieldDefaults::class)->forNewLayer('polygon', Layer::PLANNING),
                'geodatabase' => $g, 'feature_dataset' => 'KANGIS',
                'is_general' => 1, 'created_by' => $admin?->id, 'created_by_name' => 'KLAES (KANGIS GIS)',
            ]);
        }

        if (! Schema::connection('gdb')->hasTable('gdb_datasets')) return;
        $t = DB::connection('gdb')->table('gdb_datasets');
        if (! (clone $t)->whereRaw('LOWER(geodatabase) = ? AND LOWER(name) = ?', [strtolower($g), 'kangis'])->exists()) {
            (clone $t)->insert(['geodatabase' => $g, 'name' => 'KANGIS', 'created_by' => $admin?->id, 'created_by_name' => 'KLAES (KANGIS GIS)', 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        // Left in place: a granted module and a layer with plots on it are not removed.
    }
};
