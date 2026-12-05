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
        'kadca'     => ['dataset' => 'KADCA', 'label' => 'KADCA (Building Plans)', 'modules' => ['KADCA - Digital Map']],
        // KANGIS › GIS (user's recording, 2026-12-04): the digitizers' map, on its own KANGIS dataset.
        'kangis'    => ['dataset' => 'KANGIS', 'label' => 'KANGIS', 'modules' => ['KANGIS - GIS']],
        // GIS › GIS (user, 2026-12-04: its own map, apart from KANGIS's).
        'gis'       => ['dataset' => 'GIS', 'label' => 'GIS', 'modules' => ['GIS Interface']],
        // JSI (Physical Planning): everyone who sees the Physical Planning sidebar (its ten modules, 2026-11-17).
        'pp'        => ['dataset' => 'JSI_PP_KAMMA', 'label' => 'JSI (Physical Planning)', 'modules' => ['PP - Title Status Update', 'Shadow File Commissioning',
            'Conversion Applications', 'ST One Stop Shop', 'SLTR Applications', 'Parcel/Title Management', 'Bills & Payments',
            'PP Director - Master JSI Approval', 'PP Director - Conversion', 'PP Director - Sectional Titling', 'PP Director - SLTR',
            'PP - Digital Archive', 'PP Reports']],
        // KAMMA shares JSI_PP_KAMMA with Physical Planning (user, 2026-12-04: one dataset, renamed from JSI_PP; the
        // KAMMA dataset removed). Listed after 'pp' so the dataset's layers count as PP's (areaOf: first match).
        'kamma'     => ['dataset' => 'JSI_PP_KAMMA', 'label' => 'KAMMA', 'modules' => ['KAMMA - Digital Map']],
        // Special Assignment › GIS (user, 2026-12-04): the plots by land use, and its Special_Assignment dataset.
        // Everyone who sees the Special Assignment sidebar (its seven modules); no module of its own.
        'sp'        => ['dataset' => 'Special_Assignment', 'label' => 'Special Assignment', 'modules' => ['Special Assignment - Land Records',
            'Special Assignment - Field Data', 'Special Assignment - Bills & Payments', 'Special Assignment - Notice',
            'Special Assignment - Other Departments', 'Special Assignment - Certificate', 'Special Assignment - Report']],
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
     * A dataset shown on other areas' maps too (user, 2026-12-04): Site Plan_Sketch (JSI_PP) is one layer for Physical
     * Planning and KAMMA. KAMMA changes it as PP does (canUse). Cadastral does not see it (user, 2026-12-04: "it not
     * supposed to display there" on GIS › e-Charting).
     */
    public const SHARED = ['JSI_PP_KAMMA' => ['kamma']];

    /**
     * A layer listed on this area's map: in no department's dataset, in this area's own, or the general Plotting layer
     * (Survey; with its parts), which every department map shows (user, 2026-12-03). The Cadastral map keeps it off,
     * as before (survey-plan-check.js flShown).
     */
    public static function shownIn(Layer $l, ?string $area): bool
    {
        if ($area === null) return true;
        // The Kano GIS plots ("Plots", KANGIS's since 2026-12-04) stay a reference layer on the other maps (user's
        // choice), except GIS › GIS Interface.
        if (self::isReference($l)) return $area !== 'gis';
        $own = self::areaOfLayer($l);
        $ds = ($l->parent_id ? (Layer::find($l->parent_id) ?? $l) : $l)->feature_dataset ?? null;
        if ($ds && in_array($area, self::SHARED[$ds] ?? [], true)) return true;
        // In no department's dataset: on a department map only the reference layers (Kano GIS plots) show (user,
        // 2026-12-04, JSI map: "all layers that are not JSI layers except for reference layers ... not just for JSI,
        // for other too"). Survey's Digital Map keeps them, so a layer like Dump.gdb is still reachable there.
        // GIS › GIS Interface leaves out KANGIS's own Kano GIS plots (user, 2026-12-04: "its gis role, let it not display kangis own").
        if ($own === null) return $area === 'survey' || ($area !== 'gis' && self::isReference($l));

        // The general Plotting layer is Survey's own again (user, 2026-12-04: on a module's map "the plot should not
        // display, should be the layer per module"); it was on every department map since 2026-12-03.
        return $own === $area;
    }

    /** A reference layer every map shows: the Kano GIS plots' own layer (with its parts). */
    public static function isReference(Layer $l): bool
    {
        $top = $l->parent_id ? (Layer::find($l->parent_id) ?? $l) : $l;

        return Layer::layerKindInstalled() && ($top->layer_kind ?? null) === Layer::GIS_PLOTS;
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
        // The KAMMA / KADCA app's own map, through the GIS bridge: the app vouches for its signed-in user (2026-12-03).
        if (request()->attributes->get('gis_bridge') === $area) return true;
        // Site Plan_Sketch (JSI_PP) is KAMMA's too: its map (bridge) and its module change it.
        if ($area === 'pp' && request()->attributes->get('gis_bridge') === 'kamma') return true;
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) return true;
        $mods = self::AREAS[$area]['modules'];
        if ($area === 'pp') $mods = array_merge($mods, self::AREAS['kamma']['modules']);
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
