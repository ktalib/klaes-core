<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SLTR_Geometry's PlotID (Kunle's layer list, 2026-12-04: "PlotID coded & auto increment based on OBJECTID"; the user
 * chose a plain number with a start that can be set): PlotID = start - 1 + OBJECTID, filled by KLAES when the plot is
 * saved and never typed. The start is set in Configurable Entries > Survey; it only moves up, so no PlotID repeats.
 *
 * A layer takes it by having a field with 'auto' => 'oid' (SLTR_Geometry's PlotID, migration 2026_12_04_160000).
 */
class SltrPlotIds
{
    public const KEY = 'sltr_plot_id_start';
    public const AUTO = 'oid';

    private static array $fieldOf = [];

    public static function installed(): bool
    {
        static $has = null;

        return $has ??= Schema::connection('sqlsrv')->hasTable('survey_beacon_settings');
    }

    public static function start(): int
    {
        if (! self::installed()) return 1;
        $v = DB::connection('sqlsrv')->table('survey_beacon_settings')->where('key', self::KEY)->value('value');

        return max(1, (int) ($v ?: 1));
    }

    public static function saveStart(int $start, ?int $by): void
    {
        $db = DB::connection('sqlsrv');
        $row = ['value' => (string) $start, 'updated_by' => $by, 'updated_at' => now()];
        $db->table('survey_beacon_settings')->where('key', self::KEY)->exists()
            ? $db->table('survey_beacon_settings')->where('key', self::KEY)->update($row)
            : $db->table('survey_beacon_settings')->insert($row + ['key' => self::KEY, 'created_at' => now()]);
    }

    /** The PlotID field of this layer (its name), or null when the layer has none. */
    public static function fieldOf(int $layerId): ?string
    {
        if (array_key_exists($layerId, self::$fieldOf)) return self::$fieldOf[$layerId];
        foreach ((array) (Layer::query()->find($layerId)?->fields ?: []) as $f) {
            if (($f['auto'] ?? null) === self::AUTO) return self::$fieldOf[$layerId] = (string) $f['name'];
        }

        return self::$fieldOf[$layerId] = null;
    }

    public static function forOid(int $oid, ?int $start = null): int
    {
        return ($start ?? self::start()) - 1 + $oid;
    }

    /** The layers that number their plots this way, with the highest PlotID given and the next one. */
    public static function status(): array
    {
        $out = [];
        $start = self::start();
        foreach (Layer::query()->where('fields', 'like', '%"auto":"oid"%')->get() as $l) {   // the layer, or a three-part layer's Polygon
            $name = self::fieldOf((int) $l->id);
            if (! $name) continue;
            $maxOid = (int) DB::connection('sqlsrv')->table('survey_layer_features')->where('survey_feature_layer_id', $l->id)->max('oid');
            $out[] = ['layer' => $l->alias ?: $l->name, 'field' => $name, 'plots' => $maxOid, 'last' => $maxOid ? self::highest((int) $l->id, $name) : null, 'next' => self::forOid($maxOid + 1, $start)];
        }

        return $out;
    }

    /** The highest PlotID already given in the layer (deleted plots too: a number is never reused). */
    public static function highest(int $layerId, string $field): ?int
    {
        $max = null;
        DB::connection('sqlsrv')->table('survey_layer_features')->where('survey_feature_layer_id', $layerId)->select(['id', 'attribute_values'])
            ->orderBy('id')->chunk(500, function ($rows) use (&$max, $field) {
                foreach ($rows as $r) {
                    $v = (json_decode((string) $r->attribute_values, true) ?: [])[$field] ?? null;
                    if (is_numeric($v)) $max = max($max ?? (int) $v, (int) $v);
                }
            });

        return $max;
    }
}
