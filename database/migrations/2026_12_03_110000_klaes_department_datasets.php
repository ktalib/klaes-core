<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * Change Request 02122026 item 8: one geodatabase, KLAES, with a feature dataset per department (Cadastral, Survey,
 * SLTR, ST, KAMMA, KADCA, JSI_PP).
 *  - The general layers move in: Final + Preliminary e-Charting (and their parts) -> Cadastral; Plotting -> Survey.
 *    Kano GIS Plots and the older "Dump" layers stay where they are.
 *  - Each dataset is listed (KLAES_GDB.gdb_datasets) even while empty; Cadastral is registered as versioned (its
 *    e-Charting layers already are), so a layer made in it later is versioned with it.
 *  - Each new department gets one general layer to work in (item 9): SLTR, ST, KAMMA and JSI (PP) a Charting layer
 *    (the Physical Planning template: polygon + its sides / area + file details), KADCA a Building layer.
 * Data only (no columns). Back up first (storage/app/backups/klaes_department_datasets_before_*.json).
 */
return new class extends Migration
{
    private const MOVE = ['Cadastral' => ['charting_final', 'charting_preliminary'], 'Survey' => [990059]];

    private const NEW_LAYERS = [
        'SLTR'   => ['SLTR', 'SLTR', Layer::PLANNING, '#16a34a'],
        'ST'     => ['ST', 'ST', Layer::PLANNING, '#7c3aed'],
        'KAMMA'  => ['KAMMA', 'KAMMA', Layer::PLANNING, '#ea580c'],
        'KADCA'  => ['KADCA', 'KADCA', Layer::BUILDING, '#0f766e'],
        'JSI_PP' => ['JSI PP', 'JSI PP', Layer::PLANNING, '#dc2626'],
    ];

    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled()) return;
        $g = GisAreas::GEODATABASE;
        $admin = \App\Models\User::find(1);

        DB::connection('sqlsrv')->transaction(function () use ($g, $admin) {
            // 1. The general layers into their departments' datasets (parent and parts).
            foreach (self::MOVE as $ds => $which) {
                $ids = Layer::query()->whereNull('parent_id')->where(fn ($q) => $q->whereIn('layer_kind', array_filter($which, 'is_string'))
                    ->orWhereIn('id', array_filter($which, 'is_int')))->pluck('id');
                Layer::query()->whereIn('id', $ids)->orWhereIn('parent_id', $ids)->update(['geodatabase' => $g, 'feature_dataset' => $ds]);
            }
            // 2. One general layer per new department.
            $defaults = app(\App\Services\Survey\PlottingFieldDefaults::class);
            foreach (self::NEW_LAYERS as $ds => [$name, $alias, $kind, $color]) {
                if (Layer::query()->whereRaw('LOWER(name) = ?', [strtolower($name)])->exists()) continue;
                Layer::create([
                    'name' => $name, 'alias' => $alias, 'geometry_type' => 'polygon', 'layer_kind' => $kind, 'color' => $color,
                    'fields' => $defaults->forNewLayer('polygon', $kind),
                    'geodatabase' => $g, 'feature_dataset' => $ds,
                    'is_general' => 1, 'created_by' => $admin?->id, 'created_by_name' => 'KLAES (CR 02122026)',
                ]);
            }
        });

        // 3. The datasets listed in the KLAES geodatabase; Cadastral registered as versioned.
        if (! Schema::connection('gdb')->hasTable('gdb_datasets')) return;
        $t = DB::connection('gdb')->table('gdb_datasets');
        foreach (GisAreas::AREAS as $a) {
            $have = (clone $t)->whereRaw('LOWER(geodatabase) = ? AND LOWER(name) = ?', [strtolower($g), strtolower($a['dataset'])])->exists();
            if (! $have) (clone $t)->insert(['geodatabase' => $g, 'name' => $a['dataset'], 'created_by' => $admin?->id, 'created_by_name' => 'KLAES (CR 02122026)', 'created_at' => now()]);
        }
        if ($admin) app(\App\Services\Survey\Gdb\Versions::class)->registerDataset($g, 'Cadastral', true, $admin);
        Log::info('KLAES department datasets made (CR 02122026 item 8)');
    }

    public function down(): void
    {
        // Data: put back from the backup file if ever needed.
    }
};
