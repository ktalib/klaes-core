<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * KLAESGISDB › ST has four layers (Kunle via the user, 2026-12-05): Scheme_Geometry, Section_Geometry, Unit_Geometry,
 * SCA_Geometry. Sections / Units / SCA (mig 2026_12_05_110000, no shapes yet) are renamed, the Units parts as
 * SLTR_Geometry's ("Unit_Geometry Points" ...). Scheme_Geometry is new: "The Parcel (Scheme) – Polygon" with the
 * Scheme fields of "The GIS Layers for ST" (2nd copy). Landuse is listed twice there and kept once; kangisFileNo goes
 * before Plot No. as on the units; types are my guess as before (counts integer, area decimal, the rest text). It is
 * not filled from the Kano GIS plots: how is still Kunle's to say. Backup of the renamed rows in storage/backups.
 */
return new class extends Migration
{
    private const RENAMES = ['Sections' => 'Section_Geometry', 'Units' => 'Unit_Geometry', 'SCA' => 'SCA_Geometry'];

    public function up(): void
    {
        if (! Layer::layerKindInstalled() || ! Layer::generalInstalled() || ! Layer::geodatabaseInstalled()) return;
        $db = DB::connection('sqlsrv');
        $st = fn () => $db->table('survey_feature_layers')->where('feature_dataset', 'ST')->whereNull('deleted_at');
        $tops = $st()->whereNull('parent_id')->whereIn('name', array_keys(self::RENAMES))->get();
        $parts = $st()->whereIn('parent_id', $tops->pluck('id'))->get();
        if ($tops->isNotEmpty()) {
            Storage::disk('local')->put('backups/st_geometry_rename_' . date('Ymd_His') . '.json', json_encode(['layers' => $tops, 'parts' => $parts], JSON_PRETTY_PRINT));
        }

        $f = fn ($name, $alias, $type = 'text', $length = null) => ['name' => $name, 'alias' => $alias, 'type' => $type, 'length' => $length ?? ($type === 'text' ? 100 : ($type === 'integer' || $type === 'decimal' ? 18 : null)), 'domain' => null];
        $scheme = [
            $f('landUse', 'Land Use'),
            $f('AppID', 'App ID (Unit Application)'),
            $f('SchemeNo', 'Scheme No.'),
            $f('NoOfSections', 'No. of Sections', 'integer'),
            $f('blockNo', 'Block No.'),
            $f('NoOfUnits', 'No. of Units', 'integer'),
            $f('Scale2', 'Scale 2', 'text', 20),
            $f('StateName', 'State'),
            $f('SurveyPlanPage', 'Survey Plan Page'),
            $f('NewKANGISFileno', 'New KANGIS File No.'),
            $f('kangisFileNo', 'KANGIS File No.'),
            $f('PlotNo', 'Plot No.'),
            $f('districtName', 'District'),
            $f('lgaName', 'LGA'),
            $f('NameofAllottee', 'Name of Allottee', 'text', 255),
            $f('areaInHectares', 'Area (ha)', 'decimal'),
        ];
        $makeScheme = ! $st()->whereNull('parent_id')->where('name', 'Scheme_Geometry')->exists();

        $db->transaction(function () use ($db, $tops, $parts, $scheme, $makeScheme) {
            foreach ($tops as $t) {
                $new = self::RENAMES[$t->name];
                $db->table('survey_feature_layers')->where('id', $t->id)->update(['name' => $new, 'alias' => $new, 'updated_at' => now()]);
                foreach ($parts->where('parent_id', $t->id) as $p) {
                    $db->table('survey_feature_layers')->where('id', $p->id)
                        ->update(['name' => $new . substr($p->name, strlen($t->name)), 'updated_at' => now()]);
                }
            }
            if ($makeScheme) {
                Layer::create(['geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'ST', 'is_general' => 1,
                    'created_by' => \App\Models\User::find(1)?->id, 'created_by_name' => 'KLAES (ST map)',
                    'name' => 'Scheme_Geometry', 'alias' => 'Scheme_Geometry', 'geometry_type' => 'polygon', 'color' => '#d97706', 'fields' => $scheme]);
            }
        });
        Log::info('ST layers renamed *_Geometry; Scheme_Geometry made (2026-12-05)', ['renamed' => $tops->pluck('name'), 'scheme_made' => $makeScheme]);
    }

    public function down(): void
    {
        // Left in place: shapes may have been drawn. The old names are in the backup.
    }
};
