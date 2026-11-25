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

    public function isPlotting(): bool
    {
        return $this->geometry_type === self::PLOTTING;
    }

    public function parts()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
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
