<?php

namespace App\Models\Survey;

/** One shape digitised into a feature layer, with its attribute values (2026-11-22). */
class SurveyLayerFeature extends SurveyModel
{
    protected $table = 'survey_layer_features';

    protected $casts = ['geometry' => 'array', 'attribute_values' => 'array'];

    public function layer()
    {
        return $this->belongsTo(SurveyFeatureLayer::class, 'survey_feature_layer_id');
    }
}
