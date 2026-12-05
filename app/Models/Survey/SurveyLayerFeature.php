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

    /**
     * The shape's box is kept with it (2026-11-29, migration 2026_11_29_190000), so large layers are read by area. Shapes
     * written in bulk (query builder inserts) have no box until saved again; readers by area take those too.
     */
    protected static function booted(): void
    {
        // OBJECTID within the layer (2026-11-30, migration 2026_11_30_120000): the next number of its layer.
        static::creating(function (self $f) {
            if (self::oidInstalled() && $f->oid === null && $f->survey_feature_layer_id) $f->oid = self::nextOids((int) $f->survey_feature_layer_id)[0];
            // SLTR_Geometry's PlotID (2026-12-04): start - 1 + OBJECTID, filled here so every way a plot is saved gets it.
            if ($f->oid && $f->survey_feature_layer_id && ($pf = \App\Services\Survey\SltrPlotIds::fieldOf((int) $f->survey_feature_layer_id))) {
                $v = (array) ($f->attribute_values ?: []);
                $v[$pf] = \App\Services\Survey\SltrPlotIds::forOid((int) $f->oid);
                $f->attribute_values = $v;
            }
        });
        static::restoring(function (self $f) {
            if (self::oidInstalled() && $f->oid === null) $f->oid = self::nextOids((int) $f->survey_feature_layer_id)[0];
        });
        static::saving(function (self $f) {
            if (! self::bboxInstalled() || ! $f->isDirty('geometry')) return;
            [$f->bbox_w, $f->bbox_s, $f->bbox_e, $f->bbox_n] = self::bboxOf((array) $f->geometry) ?: [null, null, null, null];
        });
        // A Super Admin's edit on DEFAULT of a versioned layer (2026-11-30): each change noted for DEFAULT's history
        // (Gdb\DefaultEdits; nothing happens unless one is running).
        $gv = fn ($g, $v) => ['g' => $g, 'v' => (array) ($v ?: [])];
        static::created(function (self $f) use ($gv) {
            if (\App\Services\Survey\Gdb\DefaultEdits::recording()) \App\Services\Survey\Gdb\DefaultEdits::note('insert', $f, null, $gv($f->geometry, $f->attribute_values));
        });
        static::updating(function (self $f) use ($gv) {
            if (! \App\Services\Survey\Gdb\DefaultEdits::recording() || ! $f->isDirty(['geometry', 'attribute_values'])) return;
            \App\Services\Survey\Gdb\DefaultEdits::note('update', $f, $gv($f->getOriginal('geometry'), $f->getOriginal('attribute_values')), $gv($f->geometry, $f->attribute_values));
        });
        static::deleting(function (self $f) use ($gv) {
            if (\App\Services\Survey\Gdb\DefaultEdits::recording()) \App\Services\Survey\Gdb\DefaultEdits::note('delete', $f, $gv($f->getOriginal('geometry'), $f->getOriginal('attribute_values')), null);
        });
    }

    public static function oidInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_layer_features', 'oid');
    }

    /**
     * The next $n OBJECTIDs of a layer (after its highest, deleted shapes too, so a number is never given twice). Read with
     * UPDLOCK / HOLDLOCK: inside a transaction a second save into the layer waits; the unique index (layer, oid) refuses
     * any duplicate.
     */
    public static function nextOids(int $layerId, int $n = 1): array
    {
        $max = (int) \Illuminate\Support\Facades\DB::connection('sqlsrv')
            ->selectOne('SELECT ISNULL(MAX(oid), 0) AS m FROM survey_layer_features WITH (UPDLOCK, HOLDLOCK) WHERE survey_feature_layer_id = ?', [$layerId])->m;

        return range($max + 1, $max + max(1, $n));
    }

    public static function bboxInstalled(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_layer_features', 'bbox_w');
    }

    /** [west, south, east, north] of a GeoJSON geometry, or null (no coordinates). */
    public static function bboxOf(array $g): ?array
    {
        $xs = $ys = [];
        $walk = function ($c) use (&$walk, &$xs, &$ys) {
            if (is_array($c) && count($c) >= 2 && is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null)) { $xs[] = (float) $c[0]; $ys[] = (float) $c[1]; return; }
            if (is_array($c)) foreach ($c as $x) $walk($x);
        };
        $walk($g['coordinates'] ?? array_map(fn ($x) => $x['coordinates'] ?? [], $g['geometries'] ?? []));

        return $xs ? [round(min($xs), 8), round(min($ys), 8), round(max($xs), 8), round(max($ys), 8)] : null;
    }
}
