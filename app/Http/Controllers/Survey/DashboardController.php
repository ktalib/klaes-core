<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Survey\SurveyBeneficiary;
use App\Models\Survey\SurveyCaseTree;
use App\Models\Survey\SurveyCompCase;
use App\Models\Survey\SurveyExamination;
use App\Models\Survey\SurveyFileMovement;
use App\Models\Survey\SurveyGknRecord;
use App\Models\Survey\SurveyLpkn;
use App\Models\Survey\SurveyOpRecord;
use App\Models\Survey\SurveyPlotAllocation;
use App\Models\Survey\SurveyProject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Live dashboards. Every figure here is a query — the prototype's literals
 * (1,247 cases, N45.2M, 2,340 plots) are all derived now.
 */
class DashboardController extends Controller
{
    /**
     * Survey Department overview (user, 2026-11-20: "this dashboard is ONLY about Compensation"). The whole
     * department now: what is waiting for action, beacons, the KN-MLPP-SG portal, survey plans by stage, survey
     * jobs, registers and layouts, with Compensation as one area among them. Every figure is a live count.
     */
    public function index(Request $r)
    {
        $db = DB::connection('sqlsrv');
        $live = fn (string $table) => $db->table($table)->whereNull("{$table}.deleted_at");

        // Beacons: issued numbers, and Used once a beacon carries coordinates (as the Coordinate Register reads it).
        $numbers = $db->table('survey_beacon_numbers as n')->join('survey_beacon_register as r', 'r.id', '=', 'n.survey_beacon_register_id')
            ->whereNull('n.deleted_at')->whereNull('r.deleted_at')
            ->selectRaw("SUM(CASE WHEN r.layout_type = 'Government' THEN 1 ELSE 0 END) AS public_no,
                         SUM(CASE WHEN r.layout_type = 'Private' THEN 1 ELSE 0 END) AS private_no,
                         SUM(CASE WHEN n.used = 1 OR (n.coord_x IS NOT NULL AND n.coord_y IS NOT NULL)
                                   OR (r.total_issued = 1 AND r.coord_x IS NOT NULL AND r.coord_y IS NOT NULL) THEN 1 ELSE 0 END) AS used_no,
                         COUNT(*) AS total_no")->first();
        $requests = $live('survey_beacon_requests')->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $beacons = [
            'waiting'  => (int) ($requests['Submitted'] ?? 0),
            'issued'   => (int) ($requests['Issued'] ?? 0),
            'accepted' => (int) ($requests['Accepted'] ?? 0),
            'public'   => (int) $numbers->public_no,
            'private'  => (int) $numbers->private_no,
            'used'     => (int) $numbers->used_no,
            'pending'  => (int) $numbers->total_no - (int) $numbers->used_no,
        ];

        // KN-MLPP-SG portal.
        $accounts = $db->table('surveyor_portal_accounts')->selectRaw("status, CASE WHEN surveyor_type = 'Company' THEN 'company' ELSE 'surveyor' END AS kind, COUNT(*) AS n")
            ->groupBy('status', DB::raw("CASE WHEN surveyor_type = 'Company' THEN 'company' ELSE 'surveyor' END"))->get();
        $acc = fn ($status, $kind) => (int) $accounts->where('status', $status)->where('kind', $kind)->sum('n');
        $mapOpen = $live('sdi_map_requests')->whereNotNull('surveyor_portal_account_id')->whereIn('status', ['pending', 'in_progress'])->count();
        $portal = [
            'surveyors'     => $acc('active', 'surveyor'),
            'companies'     => $acc('active', 'company'),
            'registrations' => $acc('pending', 'surveyor') + $acc('pending', 'company'),
            'map_open'      => $mapOpen,
            'plans'         => $live('survey_plan_uploads')->where('source', 'portal')->count(),
        ];

        // Survey plans by stage: 1 uploaded (awaiting check), 2 checked (awaiting the final plan), 3 awaiting signature, 4 signed.
        $stages = $live('survey_plan_uploads')->selectRaw('stage, COUNT(*) AS n')->groupBy('stage')->pluck('n', 'stage');
        $plans = [
            'check'  => (int) ($stages[1] ?? 0),
            'final'  => (int) ($stages[2] ?? 0),
            'sign'   => (int) ($stages[3] ?? 0),
            'signed' => (int) ($stages[4] ?? 0),
        ];
        $plans['total'] = array_sum($plans);

        // Survey jobs: Instruction to Survey (Public) and the Cadastral Job Book (Private), with the surveyors' reports.
        $itsOpen = $live('survey_its')->whereIn('status', ['Draft', 'Issued', 'Report Submitted'])->count();
        $jobsOpen = $live('cadastral_survey_jobs')->whereNotIn('status', ['Accepted', 'Rejected', 'Cancelled'])->count();
        $jobs = [
            'its_open'  => $itsOpen,
            'its_done'  => $live('survey_its')->where('status', 'Completed')->count(),
            'book_open' => $jobsOpen,
            'book_done' => $live('cadastral_survey_jobs')->where('status', 'Accepted')->count(),
            'reports'   => $live('survey_change_reports')->count(),
        ];

        $records = [
            'public_layouts'  => \App\Services\Survey\LayoutPlanNumbers::public()->count(),
            'private_layouts' => \App\Services\Survey\LayoutPlanNumbers::private()->count(),
            'control_points'  => $live('survey_control_point_register')->count(),
            'showings'        => $live('survey_op_showings')->count(),
            'ground_checks'   => $live('survey_plot_checks')->count(),
        ];

        $compensation = [
            'projects'      => SurveyProject::count(),
            'farmers'       => $live('survey_farmers')->count(),
            'beneficiaries' => SurveyBeneficiary::count(),
            'records'       => SurveyCompCase::count(),
            'ops_issued'    => SurveyOpRecord::where('status', 'Issued')->count(),
        ];

        // What is waiting for someone, first on the page.
        $actions = [
            'beacons'       => $beacons['waiting'],
            'registrations' => $portal['registrations'],
            'check'         => $plans['check'],
            'sign'          => $plans['sign'],
            'maps'          => $portal['map_open'],
            'jobs'          => $itsOpen + $jobsOpen,
        ];

        return view('survey_module.dashboard', compact('actions', 'beacons', 'portal', 'plans', 'jobs', 'records', 'compensation') + [
            'activities' => $this->recentActivity(),
        ]);
    }

    /** Compensation overview: scheme totals and the monthly trend. */
    public function compensation(Request $r)
    {
        $kpis = [
            'total'     => SurveyCompCase::count(),
            'pending'   => SurveyCompCase::whereIn('status', ['Pending', 'Review'])->count(),
            'approved'  => SurveyCompCase::whereIn('status', ['Active', 'Completed'])->count(),
            'ops'       => SurveyOpRecord::count(),
        ];

        // Monetary Compensation cases pay monetary compensation; land cases carve plots. Never both,
        // so the two totals are counted from disjoint sets of cases.
        $monetaryCash = (float) SurveyCaseTree::whereHas('case', fn ($q) =>
                            $q->where('scheme_type', SurveyProject::SCHEME_MONETARY))
                            ->sum('line_total');

        $landCaseIds = SurveyCompCase::where('scheme_type', SurveyProject::SCHEME_LAND)->pluck('id');
        $plotRows    = SurveyPlotAllocation::whereIn('survey_comp_case_id', $landCaseIds)->count();
        $declared    = (int) SurveyCompCase::whereIn('id', $landCaseIds)
                            ->whereDoesntHave('plots')->sum('num_plots');

        $summary = [
            'monetary_cash' => $monetaryCash,
            'land_plots'    => $plotRows + $declared,
            'beneficiaries' => SurveyBeneficiary::count(),
        ];

        return view('survey_module.compensation.dashboard', [
            'kpis'    => $kpis,
            'summary' => $summary,
            'chart'   => $this->monthlyCases(),
        ]);
    }

    /** Government lands overview. */
    public function gkn(Request $r)
    {
        $kpis = [
            'total'      => SurveyGknRecord::count(),
            'pending'    => SurveyGknRecord::where('status', 'Pending')->count(),
            'review'     => SurveyGknRecord::where('status', 'Review')->count(),
            'in_transit' => SurveyFileMovement::where('status', 'In Transit')->count(),
        ];

        $byLandUse = SurveyGknRecord::query()
            ->select('land_use', DB::raw('COUNT(*) as total'))
            ->whereNotNull('land_use')
            ->groupBy('land_use')
            ->orderByDesc('total')
            ->get();

        $recent = SurveyGknRecord::orderByDesc('id')->limit(6)->get();

        return view('survey_module.gkn.dashboard', compact('kpis', 'byLandUse', 'recent'));
    }

    /** Spatial tools. Counts of what actually carries coordinates. */
    public function gis(Request $r)
    {
        $hasCoords = fn ($q) => $q->whereNotNull('coordinates')->where('coordinates', '!=', '');

        $gisStats = [
            'gkn_total'   => SurveyGknRecord::count(),
            'gkn_mapped'  => SurveyGknRecord::where($hasCoords)->count(),
            'case_total'  => SurveyCompCase::count(),
            'case_mapped' => SurveyCompCase::where($hasCoords)->count(),
            'lpkn_total'  => SurveyLpkn::count(),
            'plot_total'  => SurveyPlotAllocation::count(),
        ];

        $gisQuery   = trim((string) $r->query('q', ''));
        $gisResults = collect();

        if ($gisQuery !== '') {
            $gisResults = $this->searchSpatial($gisQuery);
        }

        return view('survey_module.tools.gis', compact('gisStats', 'gisResults', 'gisQuery'));
    }

    /* ---------------------------------------------------------------- */

    /** GKN parcels and cases matching a free-text term. */
    private function searchSpatial(string $term)
    {
        $like = '%' . $term . '%';

        $gkn = SurveyGknRecord::where(fn ($q) => $q
                ->where('gkn_number', 'like', $like)
                ->orWhere('title', 'like', $like)
                ->orWhere('prop_district', 'like', $like)
                ->orWhere('coordinates', 'like', $like))
            ->limit(20)->get()
            ->map(fn ($g) => [
                'type'        => 'GKN',
                'ref'         => $g->gkn_number,
                'label'       => $g->title,
                'location'    => $g->property_location,
                'coordinates' => $g->coordinates,
                'url'         => route('survey-module.gkn.edit', $g),
            ]);

        $cases = SurveyCompCase::where(fn ($q) => $q
                ->where('case_ref', 'like', $like)
                ->orWhere('prop_district', 'like', $like)
                ->orWhere('coordinates', 'like', $like))
            ->limit(20)->get()
            ->map(fn ($c) => [
                'type'        => 'Case',
                'ref'         => $c->case_ref,
                'label'       => $c->project->name ?? '—',
                'location'    => $c->property_location,
                'coordinates' => $c->coordinates,
                'url'         => route('survey-module.compensation.cases.show', $c),
            ]);

        return $gkn->concat($cases);
    }

    /** Cases per month for the last six months, for the bar chart. */
    private function monthlyCases(): array
    {
        $out = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = now()->startOfMonth()->subMonths($i);
            $end   = (clone $start)->endOfMonth();
            $out[] = [
                'label' => $start->format('M'),
                'count' => SurveyCompCase::whereBetween('created_at', [$start, $end])->count(),
            ];
        }
        return $out;
    }

    /**
     * Newest records across the module, merged into one feed.
     * Cheap enough at this scale: six small ordered reads, no joins.
     */
    /** The latest from across the department: beacons, portal, survey plans, jobs and map requests. */
    private function recentActivity(): array
    {
        $db = DB::connection('sqlsrv');
        $live = fn (string $table) => $db->table($table)->whereNull('deleted_at');
        $at = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v) : null;
        $e = fn ($v) => e((string) $v);
        $feed = [];

        foreach ($live('survey_beacon_requests')->orderByDesc('updated_at')->limit(5)->get() as $q) {
            $who = $q->company_name ?: $q->surveyor_name;
            $feed[] = match ($q->status) {
                'Issued'   => ['icon' => 'fa-hashtag', 'colour' => 'var(--success, #16a34a)', 'when' => $at($q->updated_at), 'text' => "Beacon request <strong>{$e($q->request_no)}</strong> issued: " . number_format((int) $q->quantity) . ' beacons to ' . $e($who)],
                'Accepted' => ['icon' => 'fa-check', 'colour' => 'var(--success, #16a34a)', 'when' => $at($q->accepted_at ?: $q->updated_at), 'text' => "Beacons for <strong>{$e($q->request_no)}</strong> accepted by " . $e($who)],
                'Rejected' => ['icon' => 'fa-times', 'colour' => 'var(--danger)', 'when' => $at($q->updated_at), 'text' => "Beacon request <strong>{$e($q->request_no)}</strong> not issued"],
                default    => ['icon' => 'fa-map-pin', 'colour' => null, 'when' => $at($q->created_at), 'text' => "Beacon request <strong>{$e($q->request_no)}</strong> from " . $e($who) . ': ' . number_format((int) $q->quantity) . ' beacons'],
            };
        }
        foreach ($live('survey_plan_uploads')->orderByDesc('updated_at')->limit(4)->get() as $p) {
            $stage = \App\Models\Survey\SurveyPlanUpload::STAGE_STATUS[(int) $p->stage] ?? $p->status;
            $feed[] = ['icon' => 'fa-file-upload', 'colour' => null, 'when' => $at($p->updated_at),
                'text' => "Survey plan <strong>{$e($p->upload_ref)}</strong>" . ($p->uploaded_by_name ? ' by ' . $e($p->uploaded_by_name) : '') . ': ' . $e($stage)];
        }
        foreach ($db->table('surveyor_portal_accounts')->orderByDesc('created_at')->limit(3)->get() as $a) {
            $feed[] = ['icon' => 'fa-user-check', 'colour' => null, 'when' => $at($a->created_at),
                'text' => ($a->surveyor_type === 'Company' ? "Company <strong>{$e($a->company_name ?: $a->name)}</strong>" : "Surveyor <strong>{$e($a->name)}</strong>" . ($a->company_name ? ' (' . $e($a->company_name) . ')' : '')) . ' registered on the portal' . ($a->status === 'pending' ? ', awaiting approval' : '')];
        }
        foreach ($live('survey_its')->orderByDesc('updated_at')->limit(3)->get() as $i) {
            $feed[] = ['icon' => 'fa-clipboard-list', 'colour' => null, 'when' => $at($i->updated_at),
                'text' => "Instruction to Survey <strong>{$e($i->its_number ?: $i->job_ref)}</strong>" . ($i->surveyor_name ? ' to ' . $e($i->surveyor_name) : '') . ': ' . $e($i->status)];
        }
        foreach ($live('cadastral_survey_jobs')->orderByDesc('updated_at')->limit(3)->get() as $j) {
            $feed[] = ['icon' => 'fa-briefcase', 'colour' => null, 'when' => $at($j->updated_at),
                'text' => "Survey job <strong>{$e($j->job_number ?: 'Draft')}</strong>" . ($j->file_number ? ' · ' . $e($j->file_number) : '') . ': ' . $e($j->status)];
        }
        foreach ($live('sdi_map_requests')->orderByDesc('updated_at')->limit(3)->get() as $m) {
            $feed[] = ['icon' => 'fa-map', 'colour' => null, 'when' => $at($m->updated_at),
                'text' => "Map request <strong>{$e($m->request_ref)}</strong>" . ($m->map_name ? ' · ' . $e($m->map_name) : '') . ': ' . $e(\App\Models\Sdi\SdiMapRequest::STATUS_LABELS[$m->status] ?? $m->status)];
        }

        usort($feed, fn ($a, $b) => ($b['when']?->timestamp ?? 0) <=> ($a['when']?->timestamp ?? 0));

        return array_slice($feed, 0, 10);
    }
}
