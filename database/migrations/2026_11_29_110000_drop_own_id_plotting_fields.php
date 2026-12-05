<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Plot Fabric (user, 2026-11-29: "Remove PointID from the Point Layer, the ObjectID is ok"; the same for LineID on
 * Lines and PlotID on the Plot): each part's own ID is its OBJECTID, so the own-ID fields seeded by 2026_11_29_090000
 * go. The linking keys stay (PlotID on Points and Lines; Sequence, FromPointID, ToPointID on Lines; SheetID on an
 * e-Charting plot). Only rows made by that migration the day before; no layer had them in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasTable('survey_plotting_fields')) return;
        $db = DB::connection('sqlsrv');
        foreach (Layer::DROPPED_OWN_KEYS as $role => $name) {
            $db->table('survey_plotting_fields')->where('role', $role)->where('name', $name)->delete();
        }
    }

    public function down(): void
    {
        // Not put back: the OBJECTID is the own ID.
    }
};
