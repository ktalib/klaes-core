<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/*
 * Site Plan_Sketch: one layer, two agencies (user, 2026-12-04): Physical Planning sketches outside the buffer, KAMMA
 * inside it; each sees only its own. The JSI_PP dataset becomes JSI_PP_KAMMA and the KAMMA dataset goes ("that KAMMA,
 * maybe we should delete it and then change JSI_PP to JSI_PP_KAMMA"). The layer gets an Agency field (PP / KAMMA),
 * filled from the map that drew the sketch (FeatureLayerController::agencyHere). Rows before are kept in storage/backups.
 */
return new class extends Migration
{
    public function up(): void
    {
        $backup = ['layers' => Layer::query()->where('feature_dataset', 'JSI_PP')->get()->map->getAttributes()->all()];
        $gdb = Schema::connection('gdb')->hasTable('gdb_datasets') ? DB::connection('gdb')->table('gdb_datasets') : null;
        if ($gdb) $backup['gdb_datasets'] = DB::connection('gdb')->table('gdb_datasets')->whereIn('name', ['JSI_PP', 'KAMMA'])->get()->all();
        Storage::disk('local')->put('backups/jsi_pp_kamma_' . date('Ymd_His') . '.json', json_encode($backup, JSON_PRETTY_PRINT));

        DB::connection('sqlsrv')->transaction(function () {
            foreach (Layer::query()->where('feature_dataset', 'JSI_PP')->get() as $l) {
                $l->feature_dataset = 'JSI_PP_KAMMA';
                if (! $l->parent_id && $l->geometry_type === 'polygon' && ! in_array('Agency', array_column($l->fields ?: [], 'name'), true)) {
                    $l->fields = array_merge($l->fields ?: [], [['name' => 'Agency', 'alias' => 'Agency', 'type' => 'text', 'length' => 10, 'domain' => null]]);
                }
                $l->save();
            }
        });
        if ($gdb) {
            DB::connection('gdb')->table('gdb_datasets')->where('geodatabase', 'KLAES')->where('name', 'JSI_PP')->update(['name' => 'JSI_PP_KAMMA']);
            // The KAMMA dataset holds no live layer (its one, #990147, was retired the same day): removed.
            if (! Layer::query()->where('feature_dataset', 'KAMMA')->exists()) {
                DB::connection('gdb')->table('gdb_datasets')->where('geodatabase', 'KLAES')->where('name', 'KAMMA')->delete();
            }
        }
        Log::info('JSI_PP renamed JSI_PP_KAMMA; KAMMA dataset removed; Site Plan_Sketch split by Agency');
    }

    public function down(): void
    {
        // Left as is: the backup in storage/backups holds the rows before.
    }
};
