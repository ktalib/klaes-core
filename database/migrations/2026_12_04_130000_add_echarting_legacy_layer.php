<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\GisAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * KLAES GIS › e-Charting_Legacy (user's layer list, 2026-12-04: "Under our own GIS it will be e-Charting ... e-Charting_Legacy
 * ... so that those people can start practising"). One general e-Charting layer (Plan, Points, Lines, Polygon) in the GIS
 * dataset, on the GIS › GIS map (?url=gis) only. Its tables are Preliminary e-Charting's as they are today (same fields,
 * allottee fields included). Additive only: made once, never when a layer of that name exists.
 */
return new class extends Migration
{
    private const NAME = 'e-Charting_Legacy';
    private const KIND = 'charting_legacy';
    private const COLOR = '#9a3412';

    public function up(): void
    {
        if (! Layer::geodatabaseInstalled() || ! Layer::layerKindInstalled() || ! Layer::generalInstalled()) return;
        if (Layer::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(self::NAME)])->exists()) return;
        $src = Layer::query()->whereNull('parent_id')->where('geometry_type', Layer::CHARTING)->where('layer_kind', 'charting_preliminary')->orderBy('id')->first();
        if (! $src) return;
        $admin = \App\Models\User::find(1);
        $common = ['color' => self::COLOR, 'geodatabase' => GisAreas::GEODATABASE, 'feature_dataset' => 'GIS', 'is_general' => 1,
            'created_by' => $admin?->id, 'created_by_name' => 'KLAES (GIS map)'];

        DB::connection('sqlsrv')->transaction(function () use ($src, $common) {
            $parent = Layer::create($common + ['name' => self::NAME, 'geometry_type' => Layer::CHARTING, 'layer_kind' => self::KIND, 'fields' => []]);
            foreach ($src->parts()->orderBy('id')->get() as $part) {
                $suffix = trim(substr($part->name, strlen($src->name)));
                Layer::create($common + ['name' => self::NAME . ' ' . $suffix, 'geometry_type' => $part->geometry_type, 'parent_id' => $parent->id,
                    'plotting_role' => $part->plotting_role, 'fields' => $part->fields ?: []]);
            }
        });
        Log::info('e-Charting_Legacy layer made (GIS dataset)');
    }

    public function down(): void
    {
        // Left in place: a layer with plots on it is not removed.
    }
};
