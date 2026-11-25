<?php

namespace App\Models\Survey;

/**
 * A domain (drop-down list) created or imported on the survey maps (2026-11-23), reusable by any feature layer field.
 * Laid out as ArcGIS's Domains (Kunle's sample): Domain Name, Description, Domain Properties (Field Type, Domain Type =
 * Coded Values, Split / Merge policy) and the Coded Values, each a Code with its Description. A field stores the code;
 * its drop-down shows the description. Shared by everyone who uses the maps; only its creator (or a Super Admin)
 * changes or deletes it.
 */
class SurveyFeatureDomain extends SurveyModel
{
    protected $table = 'survey_feature_domains';

    protected $casts = ['coded_values' => 'array'];

    public const MAX_VALUES = 20000;

    public const FIELD_TYPES = ['text' => 'Text', 'integer' => 'Integer', 'decimal' => 'Decimal'];

    public const SPLIT_POLICIES = ['Default Value', 'Duplicate', 'Geometry Ratio'];

    public const MERGE_POLICIES = ['Default Value', 'Sum Values', 'Geometry Weighted'];

    public static function installed(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_feature_domains');
    }

    /** The coded values as [{code, description}] (a plain string, from before descriptions, is its own code). */
    public function items(): array
    {
        return array_values(array_filter(array_map(function ($x) {
            if (is_array($x)) return ['code' => (string) ($x['code'] ?? ''), 'description' => (string) ($x['description'] ?? '')];

            return ['code' => (string) $x, 'description' => ''];
        }, (array) $this->coded_values), fn ($x) => $x['code'] !== ''));
    }

    /** The codes only: what a field stores. */
    public function codes(): array
    {
        return array_column($this->items(), 'code');
    }

    public function canManage(?\App\Models\User $u): bool
    {
        return $u && ($u->isSuperAdmin() || (int) $this->created_by === (int) $u->id);
    }
}
