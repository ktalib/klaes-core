<?php

namespace App\Http\Controllers\Gis;

use App\Http\Controllers\Controller;
use App\Http\Controllers\FileNumberApiController;
use App\Services\Gis\RecommendedSitePlan;
use App\Services\Survey\GisAreas;
use Illuminate\Http\Request;

/**
 * Recommended Site Plan, Physical Planning (user, 2026-12-03). The template first (sample from the KNUPDA sketch of
 * LKN/RES/RC/82/1504); then (user, 2026-12-04: "it will display here, in that format, and the same for KAMMA") the
 * Digital Map's Layout View makes it from the plot selected on the PP and KAMMA maps: render() draws the sheet, file()
 * backfills its details from the file number.
 */
class RecommendedSitePlanController extends Controller
{
    /** The maps that make the sheet, and the department line under the Ministry on each. */
    public const AREAS = [
        'pp' => 'PHYSICAL PLANNING DEPARTMENT',
        'kamma' => 'KANO STATE METROPOLITAN AREA MANAGEMENT AGENCY (KAMMA)',
    ];

    public const DETAILS = ['file_number', 'file_title', 'plot_no', 'district', 'lga', 'location', 'utm_sheet', 'layout', 'purpose'];

    public function template()
    {
        $sample = RecommendedSitePlan::sample();
        $plan = $sample['plan'];
        if (in_array((int) request('scale'), RecommendedSitePlan::SCALES, true)) {
            $plan['scale'] = (int) request('scale');
        }

        return view('gis.site_plan.print', [
            'd' => $sample['details'],
            'sp' => RecommendedSitePlan::build($plan),
            'isTemplate' => true,
        ]);
    }

    /** The map area (X-GIS-Area, or ?area=), refused unless it is PP or KAMMA and this person may use its map. */
    private function area(Request $r): string
    {
        $area = GisAreas::fromRequest($r) ?? strtolower((string) $r->input('area'));
        abort_unless(isset(self::AREAS[$area]), 422, 'The Recommended Site Plan is made on the Physical Planning and KAMMA maps.');
        abort_unless(GisAreas::canUse(auth()->user(), $area), 403, 'This is the ' . GisAreas::AREAS[$area]['label'] . ' map: ask for access to it.');

        return $area;
    }

    /** The sheet for a plot on the map: its beacons (Minna / UTM 32N metres), the parts drawn inside it, the details. */
    public function render(Request $r)
    {
        // The map asks for the sheet as HTML; a mistake comes back as JSON (422), not as a redirect.
        $r->headers->set('Accept', 'application/json');
        $area = $this->area($r);
        $v = $r->validate([
            'beacons' => 'required|array|min:3|max:100',
            'beacons.*.no' => 'nullable|string|max:30',
            'beacons.*.e' => 'required|numeric|between:100000,900000',
            'beacons.*.n' => 'required|numeric|between:1000000,1600000',
            'parts' => 'nullable|array|max:12',
            'parts.*.label' => 'nullable|string|max:10',
            'parts.*.ring' => 'required_with:parts|array|min:3|max:100',
            'parts.*.ring.*' => 'array|size:2',
            'parts.*.ring.*.*' => 'numeric',
            'details' => 'nullable|array',
            'details.*' => 'nullable|string|max:200',
            'scale' => 'nullable|integer',
        ]);
        $details = [];
        foreach (self::DETAILS as $k) {
            $details[$k] = preg_replace('/\s+/', ' ', trim((string) ($v['details'][$k] ?? '')));
        }
        $details['location'] = mb_strtoupper($details['location']);   // full caps on the sheet (user, 2026-12-04)
        $scale = in_array((int) ($v['scale'] ?? 0), RecommendedSitePlan::SCALES, true) ? (int) $v['scale'] : 0;
        $sp = RecommendedSitePlan::build([
            'beacons' => array_map(fn ($b) => ['no' => trim((string) ($b['no'] ?? '')), 'e' => (float) $b['e'], 'n' => (float) $b['n']], $v['beacons']),
            'parts' => array_map(fn ($p) => ['label' => (string) ($p['label'] ?? ''), 'ring' => array_map(fn ($c) => [(float) $c[0], (float) $c[1]], $p['ring'])], $v['parts'] ?? []),
            'scale' => $scale,
        ]);

        return view('gis.site_plan.print', ['d' => $details, 'sp' => $sp, 'isTemplate' => false, 'embedded' => true, 'deptLine' => self::AREAS[$area]]);
    }

    /** Details KLAES holds for a file number (the global selector's lookup). Location = district, LGA, state (no plot). */
    public function file(Request $r)
    {
        $this->area($r);
        $no = trim((string) $r->query('file_number', ''));
        if ($no === '') return response()->json(['found' => false]);
        try {
            $j = app(FileNumberApiController::class)->lookup(Request::create('/api/file-numbers/lookup', 'GET', ['file_number' => $no]))->getData(true);
        } catch (\Throwable $e) {
            return response()->json(['found' => false]);
        }
        $d = (! empty($j['success']) && ! empty($j['data'])) ? $j['data'] : null;
        if (! $d) return response()->json(['found' => false]);
        $place = collect([$d['district'] ?? null, $d['lga'] ?? null])->map(fn ($x) => trim((string) $x))->filter()->values();
        // The file's land use as Physical Planning's list spells it (RESIDENTIAL -> Residential); blank when not in it.
        $use = mb_strtolower(trim((string) ($d['land_use'] ?? '')));
        $landUse = $use === '' ? '' : (collect(\App\Services\Survey\FeatureDomainSources::values('detailed_land_use'))->first(fn ($x) => mb_strtolower($x) === $use) ?? '');

        return response()->json(['found' => true, 'details' => [
            'file_title' => trim((string) ($d['file_name'] ?? $d['file_title'] ?? '')),
            'plot_no' => trim((string) ($d['plot_no'] ?? '')),
            'district' => trim((string) ($d['district'] ?? '')),
            'lga' => trim((string) ($d['lga'] ?? '')),
            'location' => $place->isNotEmpty() ? mb_strtoupper($place->push('Kano State')->implode(', ')) : '',   // full caps (user, 2026-12-04)
            'layout' => trim((string) ($d['tp_no'] ?? '')),
            'land_use' => $landUse,
        ]]);
    }
}
