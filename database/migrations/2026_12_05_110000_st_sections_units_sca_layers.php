<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * KLAESGISDB › ST, from Kunle's "The GIS Layers for ST" (2nd copy, 2026-12-05) and his call with the user:
 *  - Sections: the Section (Floor), a standalone polygon.
 *  - Units: the Unit (Shop / Flat), the e-Charting type (Plan, Polygon, Lines, Points), as Final e-Charting, so a unit
 *    drawn on the ST map gets its corner points and sides. Its Parcel Fabric "PlanID" is e-Charting's SheetID (the link
 *    to the Plan the code keys on); Points / Lines / Plan carry Final e-Charting's fields.
 *  - SCA: the Shared / Common Areas (Communal), a polygon.
 * The Scheme (Parcel) is NOT made here: Kunle will bring it in from the Kano GIS plots and has not said how. The
 * placeholder one-polygon "ST" layer (#990146, my 2026-12-03 choice, no shapes) is retired: these replace it.
 * Field types are not in the document: counts and IDs integer, heights / sizes / coordinates decimal, dates date,
 * Joined / Compiled / Historical yes-no, the passport a picture, the rest text. A name listed twice is kept once, and
 * kangisFileNo goes before Plot No. (KLAES order: Plot No., District, LGA). Additive; backup in storage/backups.
 */
return new class extends Migration
{
    private const PLACEHOLDER = 990146;

    public function up(): void
    {
        if (! Layer::layerKindInstalled() || ! Layer::generalInstalled() || ! Layer::geodatabaseInstalled()) return;
        if (Layer::query()->whereNull('parent_id')->where('feature_dataset', 'ST')->whereIn('name', ['Sections', 'Units', 'SCA'])->exists()) return;
        $final = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_final')->first();
        if (! $final) throw new RuntimeException('Final e-Charting not found: its Points / Lines / Plan fields are copied.');
        $finalPart = fn ($role) => array_values((array) ($final->part($role)?->fields ?: []));
        $sheet = collect($finalPart('polygon'))->firstWhere('name', 'SheetID');
        $planGeom = $final->part(Layer::PLAN_ROLE)?->geometry_type;
        if (! $planGeom) throw new RuntimeException('Final e-Charting has no Plan part to copy.');
        $old = Layer::find(self::PLACEHOLDER);
        $oldShapes = $old ? DB::connection('sqlsrv')->table('survey_layer_features')->where('survey_feature_layer_id', $old->id)->whereNull('deleted_at')->count() : 0;
        if ($old) Storage::disk('local')->put('backups/st_placeholder_layer_' . date('Ymd_His') . '.json', json_encode($old->getAttributes(), JSON_PRETTY_PRINT));

        $f = fn ($name, $alias, $type = 'text', $length = null) => ['name' => $name, 'alias' => $alias, 'type' => $type, 'length' => $length ?? ($type === 'text' ? 100 : ($type === 'integer' || $type === 'decimal' ? 18 : null)), 'domain' => null];
        $appId = $f('AppID', 'App ID (Unit Application)');

        $sections = [
            $f('height', 'Height', 'decimal'),
            $appId,
            $f('NoOfUnits', 'No. of Units', 'integer'),
            $f('SchemeID', 'Scheme ID', 'integer'),
            $f('SchemeNo', 'Scheme No.'),
            $f('SectionNo', 'Section No.'),
            $f('blockNo', 'Block No.'),
        ];

        $units = [
            $f('SchemeID', 'Scheme ID', 'integer'),
            $f('SectionID', 'Section ID', 'integer'),
            // Parcel Fabric
            $f('Joined', 'Joined', 'boolean'),
            $sheet ?: $f('SheetID', 'Plan (Sheet)', 'integer'),
            $f('Name', 'Name'),
            $f('Type', 'Type'),
            $f('StatedArea', 'Stated Area', 'decimal'),
            $f('Compiled', 'Compiled', 'boolean'),
            $f('Historical', 'Historical', 'boolean'),
            $f('SystemStartDate', 'System Start Date', 'date'),
            $f('SystemEndDate', 'System End Date', 'date'),
            $f('LegalStartDate', 'Legal Start Date', 'date'),
            $f('LegalEndDate', 'Legal End Date', 'date'),
            $f('GroupID', 'Group ID', 'integer'),
            $f('Accuracy', 'Accuracy', 'integer'),
            $f('Rotation', 'Rotation', 'decimal'),
            $f('Scale', 'Scale', 'text', 20),
            // New
            $f('height', 'Height', 'decimal'),
            $f('UnitUse', 'Unit Use'),
            $appId,
            $f('UnitID', 'Unit ID', 'integer'),
            $f('SegmentID', 'Segment ID', 'integer'),
            $f('SchemeNo', 'Scheme No.'),
            $f('SectionNo', 'Section No.'),
            $f('blockNo', 'Block No.'),
            $f('UnitNo', 'Unit No.'),
            $f('SegmentNo', 'Segment No.'),
            $f('SegmentType', 'Segment Type'),
            $f('SurveyorGeneralSignatureDate', 'Surveyor General Signature Date', 'date'),
            $f('Passportphotograph_1', 'Passport Photograph', 'image'),
            $f('StateName', 'State'),
            $f('CofOSerialNo', 'CofO Serial No.'),
            $f('CompanyRCNo', 'Company RC No.'),
            $f('SurveyPlanPage', 'Survey Plan Page'),
            $f('NewKANGISFileno', 'New KANGIS File No.'),
            $f('Floor', 'Floor'),
            $f('SectionAttribute', 'Section Attribute', 'text', 255),
            $f('UnitID2', 'Unit ID 2'),
            $f('UnitDetails', 'Unit Details', 'text', 400),
            $f('Position', 'Position'),
            $f('Z', 'Z (Height)', 'decimal'),
            $f('UnitOwnerName', 'Unit Owner Name', 'text', 255),
            $f('UnitType', 'Unit Type'),
            $f('kangisFileNo', 'KANGIS File No.'),
            $f('PlotNo', 'Plot No.'),
            $f('districtName', 'District'),
            $f('lgaName', 'LGA'),
            $f('UnitDetail', 'Unit Detail', 'text', 400),
            $f('NameofAllottee', 'Name of Allottee', 'text', 255),
            $f('approvedPlanNo', 'Approved Plan No.'),
            $f('tpPlanNo', 'TP Plan No.'),
            $f('surveyedBy', 'Surveyed By', 'text', 150),
            $f('drawnBy', 'Drawn By', 'text', 150),
            $f('checkedBy', 'Checked By', 'text', 150),
            $f('passedBy', 'Passed By', 'text', 150),
            $f('ComputationNo', 'Computation No.'),
            $f('UnitbeaconControlName', 'Unit Beacon Control Name'),
            $f('UnitbeaconControlX', 'Unit Beacon Control X', 'decimal'),
            $f('UnitbeaconControlY', 'Unit Beacon Control Y', 'decimal'),
            $f('metricSheetIndex', 'Metric Sheet Index'),
            $f('metricSheetNo', 'Metric Sheet No.'),
            $f('imperialSheet', 'Imperial Sheet'),
            $f('imperialSheetNo', 'Imperial Sheet No.'),
            $f('layoutName', 'Layout Name', 'text', 150),
            $f('oldTitleSerialNo', 'Old Title Serial No.'),
            $f('oldTitlePageNo', 'Old Title Page No.'),
            $f('oldTitleVolumeNo', 'Old Title Volume No.'),
            $f('deedsDate', 'Deeds Date', 'date'),
            $f('deedsTime', 'Deeds Time', 'text', 20),
            $f('certificateDate', 'Certificate Date', 'date'),
            $f('UnitSize', 'Unit Size', 'decimal'),
        ];

        $sca = [
            $f('SchemeID', 'Scheme ID', 'integer'),
            $f('SectionID', 'Section ID', 'integer'),
            $f('height', 'Height', 'decimal'),
            $f('landUse', 'Land Use'),
            $f('base', 'Base'),
            $appId,
            $f('UnitID', 'Unit ID', 'integer'),
            $f('SegmentID', 'Segment ID', 'integer'),
            $f('SchemeNo', 'Scheme No.'),
            $f('SectionNo', 'Section No.'),
            $f('blockNo', 'Block No.'),
            $f('Floor', 'Floor'),
            $f('UnitID2', 'Unit ID 2'),
            $f('Position', 'Position'),
            $f('Z', 'Z (Height)', 'decimal'),
            $f('UnitType', 'Unit Type'),
            $f('kangisFileNo', 'KANGIS File No.'),
            $f('PlotNo', 'Plot No.'),
            $f('districtName', 'District'),
            $f('lgaName', 'LGA'),
        ];

        $common = ['geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'ST', 'is_general' => 1,
            'created_by' => \App\Models\User::find(1)?->id, 'created_by_name' => 'KLAES (ST map)'];

        DB::connection('sqlsrv')->transaction(function () use ($common, $sections, $units, $sca, $finalPart, $planGeom, $old, $oldShapes) {
            Layer::create($common + ['name' => 'Sections', 'alias' => 'Sections', 'geometry_type' => 'polygon', 'color' => '#2563eb', 'fields' => $sections]);
            $parent = Layer::create($common + ['name' => 'Units', 'alias' => 'Units', 'geometry_type' => Layer::CHARTING, 'layer_kind' => 'st_units', 'color' => '#7c3aed', 'fields' => []]);
            foreach (['points' => 'point', 'lines' => 'line', 'polygon' => 'polygon', Layer::PLAN_ROLE => null] as $role => $geom) {
                $plan = $role === Layer::PLAN_ROLE;
                Layer::create($common + ['color' => '#7c3aed', 'parent_id' => $parent->id, 'plotting_role' => $role,
                    'name' => 'Units ' . ($plan ? 'Plan' : Layer::PLOTTING_ROLES[$role]['suffix']),
                    'geometry_type' => $plan ? $planGeom : $geom,
                    'fields' => $role === 'polygon' ? $units : $finalPart($role)]);
            }
            Layer::create($common + ['name' => 'SCA', 'alias' => 'SCA', 'geometry_type' => 'polygon', 'color' => '#0891b2', 'fields' => $sca]);
            if ($old && $oldShapes === 0) {
                DB::connection('sqlsrv')->table('survey_feature_layers')->where('id', $old->id)
                    ->update(['name' => 'ST (placeholder, retired)', 'alias' => null, 'is_general' => 0, 'deleted_at' => now(), 'updated_at' => now()]);
            }
        });
        Log::info('ST layers made: Sections, Units (Plan, Polygon, Lines, Points), SCA (2026-12-05)', ['placeholder_retired' => $old && $oldShapes === 0]);
    }

    public function down(): void
    {
        // Left in place: units may have been drawn. The retired placeholder layer is in the backup.
    }
};
