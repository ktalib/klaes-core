<?php

namespace App\Models\Survey;

/**
 * A feature layer made with Create Feature on the survey maps (2026-11-22): a point, line or polygon layer with its own
 * attribute table definition. Shared by everyone who uses the maps; only its creator (or a Super Admin) changes it.
 */
class SurveyFeatureLayer extends SurveyModel
{
    protected $table = 'survey_feature_layers';

    protected $casts = ['fields' => 'array', 'subtypes' => 'array', 'representation' => 'array', 'display' => 'array'];

    public const GEOMETRY_TYPES = ['point' => 'Point', 'line' => 'Line (polyline)', 'polygon' => 'Polygon'];

    /**
     * A table (New > Table, as ArcCatalog's, 2026-11-27): rows with fields and no shapes. Its rows sit in
     * survey_layer_features like shapes do, with an empty geometry (the column is NOT NULL); the maps get geometry null.
     */
    public const TABLE = 'table';
    public const EMPTY_GEOMETRY = ['type' => 'GeometryCollection', 'geometries' => []];

    public function isTable(): bool
    {
        return $this->geometry_type === self::TABLE;
    }

    /** Field types: label, and whether a length applies (and its default and maximum). */
    public const FIELD_TYPES = [
        'integer' => ['label' => 'Integer', 'length' => [10, 18]],
        'decimal' => ['label' => 'Decimal', 'length' => [18, 30]],
        'text'    => ['label' => 'Text (string)', 'length' => [255, 4000]],
        'date'    => ['label' => 'Date', 'length' => null],
        'boolean' => ['label' => 'Yes / No', 'length' => null],
        'image'   => ['label' => 'Image (attachment)', 'length' => null],
    ];

    /**
     * A plotting layer (Daniel via the user, 2026-11-22) is one named layer made of three: the beacons as Points (the
     * beacon number is the name), the legs between them as Lines (from, to, bearing, distance) and the plot as a
     * Polygon (plot no., area). These are each one's own fields; more can be added to any of the three.
     */
    public const PLOTTING = 'plotting';

    public const PLOTTING_ROLES = [
        'points' => ['geometry' => 'point', 'suffix' => 'Points', 'fields' => [
            ['name' => 'beacon_no', 'alias' => 'Beacon No.', 'type' => 'text', 'length' => 40],
            ['name' => 'x', 'alias' => 'X (Easting)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'y', 'alias' => 'Y (Northing)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'z', 'alias' => 'Z (Height)', 'type' => 'decimal', 'length' => 18],
        ]],
        'lines' => ['geometry' => 'line', 'suffix' => 'Lines', 'fields' => [
            ['name' => 'from_beacon', 'alias' => 'From', 'type' => 'text', 'length' => 40],
            ['name' => 'to_beacon', 'alias' => 'To', 'type' => 'text', 'length' => 40],
            ['name' => 'bearing', 'alias' => 'Bearing', 'type' => 'text', 'length' => 20],
            ['name' => 'distance', 'alias' => 'Distance (m)', 'type' => 'decimal', 'length' => 18],
            // A curved side (Kunle, 2026-12-04): Radius + right / - left; Distance is then the chord's, Arc Length the curve's.
            ['name' => 'radius', 'alias' => 'Radius (m)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'arc_length', 'alias' => 'Arc Length (m)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'chord', 'alias' => 'Chord (m)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'from_x', 'alias' => 'From X (Easting)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'from_y', 'alias' => 'From Y (Northing)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'from_z', 'alias' => 'From Z (Height)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'to_x', 'alias' => 'To X (Easting)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'to_y', 'alias' => 'To Y (Northing)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'to_z', 'alias' => 'To Z (Height)', 'type' => 'decimal', 'length' => 18],
        ]],
        'polygon' => ['geometry' => 'polygon', 'suffix' => 'Polygon', 'fields' => [
            ['name' => 'plot_no', 'alias' => 'Plot No.', 'type' => 'text', 'length' => 100],
            ['name' => 'area_sqm', 'alias' => 'Area (m²)', 'type' => 'decimal', 'length' => 18],
            ['name' => 'area_ha', 'alias' => 'Area (ha)', 'type' => 'decimal', 'length' => 18],
        ]],
    ];

    /**
     * Fields a new plotting layer starts with that are not locked (Kunle, 2026-11-23): Points' beacon type, Default
     * Value "Reference Beacon" (Kunle, 2026-11-23; was Beacon); the plotting fills X1 in as Reference (X1). The card's FL_PLT_EXTRA matches.
     */
    public const PLOTTING_EXTRA = [
        'points' => [['name' => 'beacon_type', 'alias' => 'Beacon type', 'type' => 'text', 'length' => 40, 'domain' => null, 'default' => 'Reference Beacon']],
    ];

    /**
     * Plot Fabric keys (Kunle, 2026-11-28; "Charting Layer Fields.xlsx" + his recap; user 2026-11-29: "the ObjectID is
     * ok"): Plot → Line → Point, and for e-Charting Sheet → Plot → Line → Point. Each part's own ID is its OBJECTID;
     * only the keys that point at another part are fields, filled by KLAES on save and never typed: Points and Lines
     * carry the OBJECTID of their plot as PlotID, Lines the OBJECTIDs of their two end points (FromPointID, ToPointID)
     * and their order round the plot (Sequence). A boundary or corner two plots share is kept once per plot (each with
     * its own PlotID). The Sheet is a metric_sheets row (UTM / Intelligent Sheet): the charting Plot carries its SheetID.
     */
    public const KEY_FIELDS = [
        'points' => [
            ['name' => 'PlotID', 'alias' => 'Plot ID', 'type' => 'integer', 'length' => 18],
        ],
        'lines' => [
            ['name' => 'PlotID', 'alias' => 'Plot ID', 'type' => 'integer', 'length' => 18],
            ['name' => 'Sequence', 'alias' => 'Sequence', 'type' => 'integer', 'length' => 10],
            ['name' => 'FromPointID', 'alias' => 'From Point ID', 'type' => 'integer', 'length' => 18],
            ['name' => 'ToPointID', 'alias' => 'To Point ID', 'type' => 'integer', 'length' => 18],
        ],
        'polygon' => [],
    ];
    /** The own-ID fields made on 2026-11-28 and dropped the next day: the OBJECTID is each part's own ID. */
    public const DROPPED_OWN_KEYS = ['points' => 'PointID', 'lines' => 'LineID', 'polygon' => 'PlotID'];
    /** Key fields that hold another feature's OBJECTID (resolved when a version is posted). SheetID points at metric_sheets. */
    public const REF_KEYS = ['PlotID', 'FromPointID', 'ToPointID'];

    /**
     * An e-Charting layer (Kunle, 2026-11-28): one general layer for all departments, KLAES staff only (greyed out on
     * the portal). Its Points / Lines / Polygon are a plotting layer's, plus the plot's SheetID and the fields of his
     * "Charting Layer Fields.xlsx" as extra default fields. Charting has no beacons: the plot is drawn and KLAES puts a
     * point on each corner.
     */
    public const CHARTING = 'charting';
    public const KINDS = [self::PLOTTING, self::CHARTING];
    public const CHARTING_KEY_EXTRA = ['polygon' => [
        ['name' => 'SheetID', 'alias' => 'Sheet ID (UTM / Intelligent Sheet)', 'type' => 'integer', 'length' => 18],
    ]];

    /**
     * The e-Charting Plan table (Kunle, 2026-11-29): a flat table (no shapes), the fourth part of the layer, whose fields
     * are set in Create Feature / Properties > Fields and Configurable Entries (Kunle: "the plan section ... where you can
     * add extra fields to the plan"). Taken out with PlanID that night (recording 148) and put back the same night on his
     * complaint, without PlanID: a plot is not linked to a plan and carries only its SheetID (the UTM sheet).
     */
    public const PLAN_ROLE = 'plan';
    public const PLAN_FIXED = ['Name', 'SheetID'];
    public const CHARTING_PLAN_FIELDS = [
        ['name' => 'Name', 'alias' => 'Name', 'type' => 'text', 'length' => 150],
        ['name' => 'Description', 'alias' => 'Description', 'type' => 'text', 'length' => 1000],
        ['name' => 'SheetID', 'alias' => 'Sheet (UTM / Intelligent Sheet)', 'type' => 'integer', 'length' => 18],
        ['name' => 'Surveyor', 'alias' => 'Surveyor', 'type' => 'text', 'length' => 150],
        ['name' => 'Company', 'alias' => 'Company', 'type' => 'text', 'length' => 150],
        ['name' => 'SurveyDate', 'alias' => 'Survey Date', 'type' => 'date', 'length' => null],
        ['name' => 'LegalDate', 'alias' => 'Legal Date', 'type' => 'date', 'length' => null],
        ['name' => 'AngleUnits', 'alias' => 'Direction and Angle Units', 'type' => 'text', 'length' => 40, 'default' => 'Degrees Minutes Seconds',
            'values' => ['Degrees Minutes Seconds', 'Decimal Degrees', 'Radians', 'Gradians']],
        ['name' => 'AreaUnits', 'alias' => 'Area Units', 'type' => 'text', 'length' => 40, 'default' => 'Square Meters',
            'values' => ['Square Meters', 'Hectares', 'Square Feet', 'Acres']],
        ['name' => 'DistanceUnits', 'alias' => 'Distance and Length Units', 'type' => 'text', 'length' => 40, 'default' => 'Meters',
            'values' => ['Meters', 'Feet', 'US Survey Feet', 'Chains', 'Links']],
        ['name' => 'DirectionFormat', 'alias' => 'Direction or Angle Type', 'type' => 'text', 'length' => 40, 'default' => 'North Azimuth',
            'values' => ['North Azimuth', 'South Azimuth', 'Quadrant Bearing', 'Polar']],
        ['name' => 'LineParameters', 'alias' => 'Circular Curve Parameters', 'type' => 'text', 'length' => 80, 'default' => 'Radius and Chord Length, Chord'],
        ['name' => 'DistanceAtGround', 'alias' => 'Distance At Ground', 'type' => 'boolean', 'length' => null, 'default' => true],
        ['name' => 'CombinedGridFactor', 'alias' => 'Combined Grid Factor', 'type' => 'decimal', 'length' => 18, 'default' => 1],
        ['name' => 'TrueMidBrg', 'alias' => 'Uses true mid-bearings', 'type' => 'boolean', 'length' => null, 'default' => false],
        ['name' => 'Accuracy', 'alias' => 'Accuracy', 'type' => 'integer', 'length' => 10],
    ];

    /** The Plan table's fields as a layer keeps them (drop-downs as coded domains, defaults as Default Values). */
    public static function chartingPlanFields(): array
    {
        return array_map(function (array $f) {
            $out = ['name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'],
                'domain' => isset($f['values']) ? ['name' => $f['alias'], 'kind' => 'coded', 'values' => $f['values']] : null];
            if (array_key_exists('default', $f)) $out['default'] = $f['default'];

            return $out;
        }, self::CHARTING_PLAN_FIELDS);
    }
    public const CHARTING_EXTRA = [
        'points' => [
            ['name' => 'Type', 'alias' => 'Type', 'type' => 'text', 'length' => 50],
            ['name' => 'Category', 'alias' => 'Category', 'type' => 'text', 'length' => 50],
            ['name' => 'Name', 'alias' => 'Name', 'type' => 'text', 'length' => 100],
            ['name' => 'Historical', 'alias' => 'Historical', 'type' => 'boolean', 'length' => null],
            ['name' => 'SystemStartDate', 'alias' => 'System Start Date', 'type' => 'date', 'length' => null],
            ['name' => 'SystemEndDate', 'alias' => 'System End Date', 'type' => 'date', 'length' => null],
            ['name' => 'LegalStartDate', 'alias' => 'Legal Start Date', 'type' => 'date', 'length' => null],
            ['name' => 'LegalEndDate', 'alias' => 'Legal End Date', 'type' => 'date', 'length' => null],
            ['name' => 'CenterPoint', 'alias' => 'Center Point', 'type' => 'boolean', 'length' => null],
            ['name' => 'MaxDN', 'alias' => 'Max DN', 'type' => 'decimal', 'length' => 18],
            ['name' => 'MaxDE', 'alias' => 'Max DE', 'type' => 'decimal', 'length' => 18],
        ],
        'lines' => [
            ['name' => 'Type', 'alias' => 'Type', 'type' => 'text', 'length' => 50],
            ['name' => 'Category', 'alias' => 'Category', 'type' => 'text', 'length' => 50],
        ],
        'polygon' => [
            ['name' => 'Joined', 'alias' => 'Joined', 'type' => 'boolean', 'length' => null],
            ['name' => 'Name', 'alias' => 'Name', 'type' => 'text', 'length' => 100],
            ['name' => 'Type', 'alias' => 'Type', 'type' => 'text', 'length' => 50],
            ['name' => 'StatedArea', 'alias' => 'Stated Area', 'type' => 'decimal', 'length' => 18],
            ['name' => 'Historical', 'alias' => 'Historical', 'type' => 'boolean', 'length' => null],
            ['name' => 'SystemStartDate', 'alias' => 'System Start Date', 'type' => 'date', 'length' => null],
            ['name' => 'SystemEndDate', 'alias' => 'System End Date', 'type' => 'date', 'length' => null],
            ['name' => 'LegalStartDate', 'alias' => 'Legal Start Date', 'type' => 'date', 'length' => null],
            ['name' => 'LegalEndDate', 'alias' => 'Legal End Date', 'type' => 'date', 'length' => null],
            ['name' => 'GroupID', 'alias' => 'Group ID', 'type' => 'integer', 'length' => 10],
            ['name' => 'Accuracy', 'alias' => 'Accuracy', 'type' => 'integer', 'length' => 10],
            ['name' => 'Scale', 'alias' => 'Scale', 'type' => 'text', 'length' => 20],
            ['name' => 'mlsfNo', 'alias' => 'MLS File No.', 'type' => 'text', 'length' => 100],
            ['name' => 'kangisFileNo', 'alias' => 'KANGIS File No.', 'type' => 'text', 'length' => 100],
            ['name' => 'plotNo', 'alias' => 'Plot No.', 'type' => 'text', 'length' => 100],
            ['name' => 'blockNo', 'alias' => 'Block No.', 'type' => 'text', 'length' => 100],
            ['name' => 'approvedPlanNo', 'alias' => 'Approved Plan No.', 'type' => 'text', 'length' => 100],
            ['name' => 'plotYearCreated', 'alias' => 'Plot Year Created', 'type' => 'text', 'length' => 10],
            ['name' => 'beaconControlName', 'alias' => 'Beacon Control Name', 'type' => 'text', 'length' => 100],
            ['name' => 'beaconControlX', 'alias' => 'Beacon Control X', 'type' => 'decimal', 'length' => 18],
            ['name' => 'beaconControlY', 'alias' => 'Beacon Control Y', 'type' => 'decimal', 'length' => 18],
            ['name' => 'townshipControlName', 'alias' => 'Township Control Name', 'type' => 'text', 'length' => 100],
            ['name' => 'townshipX', 'alias' => 'Township X', 'type' => 'decimal', 'length' => 18],
            ['name' => 'townshipY', 'alias' => 'Township Y', 'type' => 'decimal', 'length' => 18],
            ['name' => 'metricSheetIndex', 'alias' => 'Metric Sheet Index', 'type' => 'text', 'length' => 50],
            ['name' => 'metricSheetNo', 'alias' => 'Metric Sheet No.', 'type' => 'text', 'length' => 100],
            ['name' => 'imperialSheet', 'alias' => 'Imperial Sheet', 'type' => 'text', 'length' => 100],
            ['name' => 'imperialSheetNo', 'alias' => 'Imperial Sheet No.', 'type' => 'text', 'length' => 100],
            ['name' => 'districtName', 'alias' => 'District', 'type' => 'text', 'length' => 100],
            ['name' => 'lgaName', 'alias' => 'LGA', 'type' => 'text', 'length' => 100],
            ['name' => 'landUse', 'alias' => 'Land Use', 'type' => 'text', 'length' => 100],
            ['name' => 'streetName', 'alias' => 'Street Name', 'type' => 'text', 'length' => 150],
            ['name' => 'houseNo', 'alias' => 'House No.', 'type' => 'text', 'length' => 50],
            ['name' => 'NewKANGISFileno', 'alias' => 'New KANGIS File No.', 'type' => 'text', 'length' => 100],
            ['name' => 'TPPlanNo', 'alias' => 'TP Plan No.', 'type' => 'text', 'length' => 100],
            ['name' => 'SurveyedBy', 'alias' => 'Surveyed By', 'type' => 'text', 'length' => 150],
            // From the retired Plan (2026-11-29): Surveyed By is its Surveyor.
            ['name' => 'Company', 'alias' => 'Company', 'type' => 'text', 'length' => 150],
            ['name' => 'SurveyDate', 'alias' => 'Survey Date', 'type' => 'date', 'length' => null],
            ['name' => 'LegalDate', 'alias' => 'Legal Date', 'type' => 'date', 'length' => null],
            ['name' => 'DrawnBy', 'alias' => 'Drawn By', 'type' => 'text', 'length' => 150],
            ['name' => 'CheckedBy', 'alias' => 'Checked By', 'type' => 'text', 'length' => 150],
            ['name' => 'PassedBy', 'alias' => 'Passed By', 'type' => 'text', 'length' => 150],
            ['name' => 'LayoutName', 'alias' => 'Layout Name', 'type' => 'text', 'length' => 150],
            // Change Request 02122026 item 3: filled by KLAES from the MLS file's title holders (PlotAllottees).
            ['name' => 'OriginalAllottee', 'alias' => 'Original Allottee', 'type' => 'text', 'length' => 250],
            ['name' => 'CurrentAllottee', 'alias' => 'Current Allottee', 'type' => 'text', 'length' => 250],
            // Kunle, 2026-12-04: "the attribute table needs to contain phone numbers ... backfill with FileNo if available".
            ['name' => 'PhoneNo', 'alias' => 'Phone No.', 'type' => 'text', 'length' => 40],
        ],
    ];

    /** Plot fields KLAES fills from the land file's title holders (Change Request 02122026 item 3); never typed. */
    public const ALLOTTEE_FIELDS = ['OriginalAllottee', 'CurrentAllottee'];

    /**
     * Charting layer (Physical Planning) (Kunle, first Plot Fabric recording; user 2026-11-29: Physical Planning first): a
     * polygon layer the person names; the plot's sides and area show on the map, and the attribute form opens as soon as
     * the polygon is finished. layer_kind = 'planning'. Area and Perimeter are filled by KLAES from the shape (read-only);
     * the rest are default fields, set in Configurable Entries (kind planning, role polygon).
     */
    public const PLANNING = 'planning';
    public const PLANNING_FIELDS = [
        ['name' => 'area_sqm', 'alias' => 'Area (m²)', 'type' => 'decimal', 'length' => 18],
        ['name' => 'perimeter_m', 'alias' => 'Perimeter (m)', 'type' => 'decimal', 'length' => 18],
    ];
    public const PLANNING_EXTRA = [
        ['name' => 'file_no', 'alias' => 'File No.', 'type' => 'text', 'length' => 100],
        ['name' => 'plot_no', 'alias' => 'Plot No.', 'type' => 'text', 'length' => 100],
        ['name' => 'layout_name', 'alias' => 'Layout / Scheme', 'type' => 'text', 'length' => 150],
        ['name' => 'land_use', 'alias' => 'Land Use', 'type' => 'text', 'length' => 100],
        ['name' => 'zoning', 'alias' => 'Zoning', 'type' => 'text', 'length' => 100],
        ['name' => 'district', 'alias' => 'District', 'type' => 'text', 'length' => 100],
        ['name' => 'lga', 'alias' => 'LGA', 'type' => 'text', 'length' => 100],
        ['name' => 'remarks', 'alias' => 'Remarks', 'type' => 'text', 'length' => 400],
    ];
    /**
     * Building layer (KADCA) (Kunle, first Plot Fabric recording: "they are going to georeference the building site plan
     * ... chart within the parcel layer ... the building will carry the plot ID ... just the building outline"; user
     * 2026-11-29: suggested fields, refused outside a plot, the site plan saved with the building). layer_kind 'building'.
     * PlotID is the OBJECTID of the general plotting layer's plot the outline sits in; Footprint Area from the shape; the
     * site plan placed by control points is kept as a picture with its four corners (longitude / latitude).
     */
    public const BUILDING = 'building';
    public const BUILDING_FIELDS = [
        ['name' => 'PlotID', 'alias' => 'Plot ID', 'type' => 'integer', 'length' => 18],
        ['name' => 'footprint_sqm', 'alias' => 'Footprint Area (m²)', 'type' => 'decimal', 'length' => 18],
        ['name' => 'site_plan', 'alias' => 'Building Site Plan', 'type' => 'image', 'length' => null],
        ['name' => 'site_plan_corners', 'alias' => 'Site Plan Corners', 'type' => 'text', 'length' => 400],
    ];
    public const BUILDING_EXTRA = [
        ['name' => 'bp_file_no', 'alias' => 'BP File No.', 'type' => 'text', 'length' => 100],
        ['name' => 'building_use', 'alias' => 'Building Use', 'type' => 'text', 'length' => 100],
        ['name' => 'floors', 'alias' => 'Floors', 'type' => 'integer', 'length' => 10],
        ['name' => 'remarks', 'alias' => 'Remarks', 'type' => 'text', 'length' => 400],
    ];

    /** Layer kinds that are one polygon layer with a field template (not a plotting layer's parts). */
    public const TEMPLATE_KINDS = [self::PLANNING, self::BUILDING];

    /** The fixed fields of a part: its keys first, then what the plotting fills in. */
    public static function fixedFields(string $kind, string $role): array
    {
        if ($kind === self::PLANNING) return $role === 'polygon' ? self::PLANNING_FIELDS : [];
        if ($kind === self::BUILDING) return $role === 'polygon' ? self::BUILDING_FIELDS : [];
        // The Plan (e-Charting only): its Name and Sheet are fixed.
        if ($role === self::PLAN_ROLE) return $kind === self::CHARTING ? array_map(fn ($f) => array_intersect_key($f, array_flip(['name', 'alias', 'type', 'length'])),
            array_values(array_filter(self::CHARTING_PLAN_FIELDS, fn ($f) => in_array($f['name'], self::PLAN_FIXED, true)))) : [];

        return array_merge(self::KEY_FIELDS[$role] ?? [], $kind === self::CHARTING ? (self::CHARTING_KEY_EXTRA[$role] ?? []) : [], self::PLOTTING_ROLES[$role]['fields'] ?? []);
    }

    /** Fields KLAES fills and nobody types (read-only on the maps). */
    public static function keyNames(string $kind, string $role): array
    {
        if ($kind === self::PLANNING) return $role === 'polygon' ? array_column(self::PLANNING_FIELDS, 'name') : [];
        if ($kind === self::BUILDING) return $role === 'polygon' ? array_column(self::BUILDING_FIELDS, 'name') : [];

        return array_column(array_merge(self::KEY_FIELDS[$role] ?? [], $kind === self::CHARTING ? (self::CHARTING_KEY_EXTRA[$role] ?? []) : []), 'name');
    }

    /** The layer_kind column (migration 2026_11_29_150000). */
    public static function layerKindInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'layer_kind');
    }

    /** Made by the Buffer tool (user, 2026-11-30: "where will they go back to the ones that they saved before"):
     * layer_kind 'buffer', so the Buffer window lists them (My saved buffers). A plain polygon layer otherwise. */
    public const BUFFER = 'buffer';

    /** The plots imported from the Kano GIS, in a layer of their own (2026-11-30): not e-Charting, still read by BuildingPlots. */
    public const GIS_PLOTS = 'gis_plots';

    public function isBuffer(): bool
    {
        return self::layerKindInstalled() && ($this->layer_kind ?? null) === self::BUFFER;
    }

    /** The two general e-Charting layers (user, 2026-11-30): Preliminary (1st Charting) and Final (2nd / Final Charting). */
    public const CHARTING_STAGES = ['charting_preliminary' => 'preliminary', 'charting_final' => 'final'];

    /** 'preliminary' / 'final' for the e-Charting layer of that stage (its parts carry the parent's); null otherwise. */
    public function chartingStage(): ?string
    {
        if (! self::layerKindInstalled()) return null;
        $k = $this->layer_kind ?? null;
        if (! isset(self::CHARTING_STAGES[$k]) && $this->parent_id) {
            $k = optional(self::find($this->parent_id))->layer_kind;
        }

        return self::CHARTING_STAGES[$k] ?? null;
    }

    /** 'planning' for a Charting layer (Physical Planning); null otherwise. */
    public function templateKind(): ?string
    {
        $k = self::layerKindInstalled() ? ($this->layer_kind ?? null) : null;

        return in_array($k, self::TEMPLATE_KINDS, true) ? $k : null;
    }

    public function isPlotting(): bool
    {
        return in_array($this->geometry_type, self::KINDS, true);
    }

    /** The is_general column (migration 2026_11_29_120000): the general plotting / e-Charting layer. */
    public static function generalInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'is_general');
    }

    /**
     * The general plotting layer and its Points / Lines / Polygon (Kunle, 2026-11-29: everybody in the state plots into
     * it, KN-MLPP-SG surveyors too). Never the e-Charting one: charting is KLAES only.
     *
     * @return int[]
     */
    public static function generalPlottingIds(): array
    {
        if (! self::generalInstalled()) return [];
        $parents = self::query()->where('is_general', 1)->where('geometry_type', self::PLOTTING)->pluck('id')->map(fn ($x) => (int) $x)->all();

        return $parents ? array_merge($parents, self::query()->whereIn('parent_id', $parents)->pluck('id')->map(fn ($x) => (int) $x)->all()) : [];
    }

    public function isCharting(): bool
    {
        return $this->geometry_type === self::CHARTING;
    }

    /** plotting | charting for a plotting layer or one of its parts. */
    public function kind(): ?string
    {
        if ($this->isPlotting()) return $this->geometry_type;

        return $this->parent_id ? (string) (self::query()->whereKey($this->parent_id)->value('geometry_type') ?: self::PLOTTING) : null;
    }

    public function parts()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** An e-Charting layer's Plan table (null for a plotting layer, or one made without it). */
    public function planPart(): ?self
    {
        return $this->isCharting() ? $this->part(self::PLAN_ROLE) : null;
    }

    /** The plotting layer's own Points / Lines / Polygon layer. */
    public function part(string $role): ?self
    {
        return $this->parts()->where('plotting_role', $role)->first();
    }

    public static function plottingInstalled(): bool
    {
        return static::installed() && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'parent_id');
    }

    public function features()
    {
        return $this->hasMany(SurveyLayerFeature::class, 'survey_feature_layer_id');
    }

    public static function installed(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_feature_layers');
    }

    /** The subtypes column (migration 2026_11_23_180000). */
    /** The display column: the layer's default Layer Properties for everyone (migration 2026_11_24_120000). */
    public static function displayInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'display');
    }

    /** The representation column (migration 2026_11_24_090000). */
    public static function representationInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'representation');
    }

    public static function subtypesInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'subtypes');
    }

    /** Save to › KLAES server: layer inside a Geodatabase (migration 2026_11_24_150000): geodatabase, feature_dataset. */
    public static function geodatabaseInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'geodatabase');
    }

    /** The KN-MLPP-SG portal owner columns (migration 2026_11_23_170000). */
    public static function portalInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_feature_layers', 'portal_account_id');
    }

    public function canManage(?\App\Models\User $u): bool
    {
        return $u && ($u->isSuperAdmin() || (int) $this->created_by === (int) $u->id);
    }
}
