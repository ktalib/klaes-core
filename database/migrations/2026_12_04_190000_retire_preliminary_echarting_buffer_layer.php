<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Preliminary e-Charting_Buffer (made by 2026_12_04_170000) is retired (Kunle via the user, 2026-12-04: "the buffer is a
 * fixed layer both for the metropolitan kano and the Urban Centers ... it is the preliminary charting that they will
 * check to see if it falls within or outside and not doing the buffer all over again ... so remove the first layer").
 * Soft delete, only while it holds no shapes; the row is kept in storage/backups first.
 */
return new class extends Migration
{
    private const NAME = 'Preliminary e-Charting_Buffer';

    public function up(): void
    {
        if (! Layer::layerKindInstalled()) return;
        $l = Layer::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(self::NAME)])->where('layer_kind', Layer::BUFFER)->first();
        if (! $l) return;
        if (DB::connection('sqlsrv')->table('survey_layer_features')->where('survey_feature_layer_id', $l->id)->whereNull('deleted_at')->exists()) {
            throw new RuntimeException(self::NAME . ' #' . $l->id . ' holds buffers: not retired.');
        }
        Storage::disk('local')->put('backups/preliminary_echarting_buffer_' . $l->id . '_' . date('Ymd_His') . '.json', json_encode($l->getAttributes(), JSON_PRETTY_PRINT));
        DB::connection('sqlsrv')->table('survey_feature_layers')->where('id', $l->id)
            ->update(['name' => self::NAME . ' (retired)', 'alias' => null, 'is_general' => 0, 'deleted_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Left retired: the backup in storage/backups holds the row.
    }
};
