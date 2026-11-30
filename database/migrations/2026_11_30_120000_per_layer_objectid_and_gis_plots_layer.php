<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Per-layer OBJECTIDs and the Kano GIS plots in a layer of their own (user, 2026-11-30: the boss "thought it will be 3
 * or 4 ... not up to that number, we just started"; every shape of every layer is a row of one table, so the shared
 * identity was past 1,034,000).
 *  - survey_layer_features.oid: the shape's OBJECTID within its layer (1, 2, 3 ... as ArcGIS), unique per layer. The
 *    row id stays the internal key (PlotID / FromPointID / ToPointID, versions, attachments); the maps show oid.
 *  - The 41,264 plots imported from the Kano GIS (ImportGisPlots, created_by_name "Kano GIS import") leave the general
 *    e-Charting Plots for their own polygon layer "Kano GIS Plots" (layer_kind gis_plots), so the plots charted in
 *    KLAES start at 1. BuildingPlots still reads them.
 *  - Live rows are numbered by id; soft-deleted rows keep no number (one restored is numbered then).
 * Additive: nothing is deleted. The moved rows' ids and layer are written to storage/app/backups first.
 */
return new class extends Migration
{
    private const BY = 'Kano GIS import';

    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        if (! $s->hasTable('survey_layer_features')) return;

        if (! $s->hasColumn('survey_layer_features', 'oid')) {
            $s->table('survey_layer_features', fn ($t) => $t->unsignedInteger('oid')->nullable());
        }

        // The general e-Charting layer's Plots.
        $parent = $db->table('survey_feature_layers')->where('geometry_type', 'charting')->where('is_general', 1)->whereNull('parent_id')->whereNull('deleted_at')->orderBy('id')->first();
        $plots = $parent ? $db->table('survey_feature_layers')->where('parent_id', $parent->id)->where('plotting_role', 'polygon')->first() : null;
        if ($plots) {
            $ids = $db->table('survey_layer_features')->where('survey_feature_layer_id', $plots->id)->where('created_by_name', self::BY)->orderBy('id')->pluck('id')->all();
            if ($ids) {
                @mkdir(storage_path('app/backups'), 0775, true);
                file_put_contents(storage_path('app/backups/gis_plots_moved_' . now()->format('Ymd_His') . '.json'), json_encode([
                    'from_layer' => (int) $plots->id, 'count' => count($ids), 'ids' => $ids,
                ]));

                $gis = $db->table('survey_feature_layers')->where('layer_kind', 'gis_plots')->whereNull('deleted_at')->value('id');
                if (! $gis) {
                    // The Plots' fields without the keys (SheetID: the imported plots have none).
                    $fields = array_values(array_filter((array) json_decode((string) $plots->fields, true), fn ($f) => empty($f['key'])));
                    $gis = $db->table('survey_feature_layers')->insertGetId([
                        'name' => 'Kano GIS Plots', 'alias' => 'Kano GIS Plots', 'geometry_type' => 'polygon', 'fields' => json_encode($fields),
                        'color' => '#64748b', 'created_by' => $plots->created_by, 'created_by_name' => self::BY, 'updated_by' => $plots->created_by,
                        'created_at' => now(), 'updated_at' => now(), 'is_general' => 0, 'layer_kind' => 'gis_plots',
                    ]);
                }
                // In slices, so the table is never held for long (klas has no snapshot isolation).
                foreach (array_chunk($ids, 2000) as $chunk) {
                    $db->table('survey_layer_features')->whereIn('id', $chunk)->update(['survey_feature_layer_id' => $gis]);
                }
            }
        }

        // Every layer's live shapes numbered 1, 2, 3 ... by id.
        foreach ($db->table('survey_layer_features')->whereNull('deleted_at')->whereNull('oid')->distinct()->pluck('survey_feature_layer_id') as $layer) {
            $db->statement('WITH n AS (SELECT oid, ROW_NUMBER() OVER (ORDER BY id) + ISNULL((SELECT MAX(oid) FROM survey_layer_features WHERE survey_feature_layer_id = ?), 0) AS k
                FROM survey_layer_features WHERE survey_feature_layer_id = ? AND deleted_at IS NULL AND oid IS NULL) UPDATE n SET oid = k', [$layer, $layer]);
        }

        if (! collect($db->select("SELECT name FROM sys.indexes WHERE object_id = OBJECT_ID('survey_layer_features') AND name = 'ux_survey_layer_features_layer_oid'"))->count()) {
            $db->statement('CREATE UNIQUE INDEX ux_survey_layer_features_layer_oid ON survey_layer_features (survey_feature_layer_id, oid) WHERE oid IS NOT NULL');
        }
    }

    public function down(): void
    {
        // Additive; the move is put back by hand from the backup if ever needed.
    }
};
