<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Http\Request;

/**
 * The department maps (?url=...) of the KLAES Digital Map (Change Request 02122026).
 *
 * Items 8-9: one geodatabase, KLAES, with a feature dataset per department; each department's map shows and edits
 * only its own dataset's layers (as Cadastral and Survey are kept apart), plus layers that are in no department's
 * dataset (a person's own, the Kano GIS reference layers). A department's layers are changed only by someone who
 * holds that department's map (a Super Admin always).
 */
class GisAreas
{
    public const GEODATABASE = 'KLAES';

    /**
     * area (the map's ?url, 'survey' when none) => its dataset, the label, and the modules that open it (null = no
     * module needed: Cadastral and Survey keep the access they had).
     */
    public const AREAS = [
        'cadastral' => ['dataset' => 'Cadastral', 'label' => 'Cadastral', 'modules' => null],
        'survey'    => ['dataset' => 'Survey', 'label' => 'Survey', 'modules' => null],
        'sltr'      => ['dataset' => 'SLTR', 'label' => 'SLTR', 'modules' => ['SLTR - GIS']],
        'st'        => ['dataset' => 'ST', 'label' => 'Sectional Titling', 'modules' => ['ST - GIS']],
        'kamma'     => ['dataset' => 'KAMMA', 'label' => 'KAMMA', 'modules' => ['KAMMA - Digital Map']],
        'kadca'     => ['dataset' => 'KADCA', 'label' => 'KADCA (Building Plans)', 'modules' => ['KADCA - Digital Map']],
        // JSI (Physical Planning): everyone who sees the Physical Planning sidebar (its ten modules, 2026-11-17).
        'pp'        => ['dataset' => 'JSI_PP', 'label' => 'JSI (Physical Planning)', 'modules' => ['PP - Title Status Update', 'Shadow File Commissioning',
            'Conversion Applications', 'ST One Stop Shop', 'SLTR Applications', 'Parcel/Title Management', 'Bills & Payments',
            'PP Director - Master JSI Approval', 'PP Director - Conversion', 'PP Director - Sectional Titling', 'PP Director - SLTR',
            'PP - Digital Archive', 'PP Reports']],
    ];

    /** The map area from its ?url: cadastral / cadastral-charting are Cadastral; none (or another) is Survey. */
    public static function fromUrl(?string $url): string
    {
        $url = (string) $url;
        if (str_starts_with($url, 'cadastral')) return 'cadastral';

        return isset(self::AREAS[$url]) ? $url : 'survey';
    }

    /** The area the map sent with a request (header X-GIS-Area); null when none (the desktop app, older pages). */
    public static function fromRequest(Request $r): ?string
    {
        $a = strtolower(trim((string) $r->header('X-GIS-Area', '')));

        return isset(self::AREAS[$a]) ? $a : null;
    }

    public static function datasetFor(?string $area): ?string
    {
        return $area ? (self::AREAS[$area]['dataset'] ?? null) : null;
    }

    /** The department whose dataset holds the layer (its parts carry the parent's place); null = no department's. */
    public static function areaOfLayer(Layer $l): ?string
    {
        return self::areaOf($l->geodatabase ?? null, $l->feature_dataset ?? null);
    }

    public static function areaOf(?string $gdb, ?string $dataset): ?string
    {
        if (! $gdb || ! $dataset || strcasecmp($gdb, self::GEODATABASE) !== 0) return null;
        foreach (self::AREAS as $area => $a) {
            if (strcasecmp($a['dataset'], $dataset) === 0) return $area;
        }

        return null;
    }

    /**
     * A layer listed on this area's map: in no department's dataset, in this area's own, or the general Plotting layer
     * (Survey; with its parts), which every department map shows (user, 2026-12-03). The Cadastral map keeps it off,
     * as before (survey-plan-check.js flShown).
     */
    public static function shownIn(Layer $l, ?string $area): bool
    {
        if ($area === null) return true;
        $own = self::areaOfLayer($l);

        return $own === null || $own === $area || ($own === 'survey' && $area !== 'cadastral' && in_array((int) ($l->parent_id ?: $l->id), self::generalPlottingIds(), true));
    }

    /** The general Plotting layer(s): plotting type, general, top level. */
    public static function generalPlottingIds(): array
    {
        static $ids = null;

        return $ids ??= Layer::query()->whereNull('parent_id')->where('geometry_type', 'plotting')->where('is_general', 1)
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** May this person open / change this area's layers? */
    public static function canUse($user, ?string $area): bool
    {
        if ($area === null || ! isset(self::AREAS[$area])) return true;
        if (! $user) return false;
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) return true;
        $mods = self::AREAS[$area]['modules'];
        if ($mods === null) return true;
        foreach ($mods as $m) {
            if ($user->canDo($m, 'view')) return true;
        }

        return false;
    }

    /**
     * Items 6-7: the Cadastral charting desks' map tab charts into one e-Charting stage only. 1st Charting (Cadastral
     * Information, Direct Allocation; Cadastral Report, Conversion) into Preliminary; 2nd Charting (Cadastral Report)
     * and Final Charting (Drawing & Charting) into Final. GIS › e-Charting (?url=cadastral) keeps both.
     */
    public const CHARTING_QUEUE_STAGES = [
        'first_charting'  => 'preliminary',
        'charting_first'  => 'preliminary',
        'charting_second' => 'final',
        'final_charting'  => 'final',
    ];

    public static function chartingStage(?string $url, ?string $queue): ?string
    {
        return (string) $url === 'cadastral-charting' ? (self::CHARTING_QUEUE_STAGES[(string) $queue] ?? null) : null;
    }

    /** "Preliminary e-Charting" / "Final e-Charting" / "e-Charting". */
    public static function chartingLabel(?string $stage): string
    {
        return $stage ? ucfirst($stage) . ' e-Charting' : 'e-Charting';
    }
}
