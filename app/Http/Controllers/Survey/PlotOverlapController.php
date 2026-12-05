<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Survey\SurveyLayerFeature as Feature;
use App\Services\AuditService;
use App\Services\Survey\PlotOverlaps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Overlap Report on the e-Charting map (user, 2026-12-01). Right-click a plot: "Does this plot overlap another plot?
 * Yes / No", with the overlaps the system finds (PlotOverlaps) shown first; the answer is kept as an Overlap Report
 * Sheet. A plot saved over another plot opens the same card by itself (FeatureLayerController::plot / reshapePlot
 * send 'overlaps'). KLAES staff only (survey-module.survey-plans.* permissions); the portal has no route to it.
 */
class PlotOverlapController extends Controller
{
    public function __construct(private PlotOverlaps $overlaps)
    {
    }

    /** The plot's overlaps now (with their shapes, for Zoom To), and its earlier reports. READ ONLY. */
    public function show(Feature $feature)
    {
        $layer = $feature->layer()->firstOrFail();
        abort_unless($this->overlaps->isPlotLayer($layer), 422, 'The Overlap Report is for plots.');

        return response()->json($this->overlaps->forFeature($feature) + ['reports' => $this->reports($feature->id)]);
    }

    public function store(Request $r, Feature $feature, AuditService $audit)
    {
        $layer = $feature->layer()->firstOrFail();
        abort_unless($this->overlaps->isPlotLayer($layer), 422, 'The Overlap Report is for plots.');
        $data = $r->validate([
            'answer' => 'required|in:yes,no',
            'source' => 'nullable|in:manual,auto',
            'remarks' => 'nullable|string|max:2000',
        ], ['answer.required' => 'Answer Yes or No.']);

        // Shapes are kept with the report for the sheet's snapshot (user, 2026-12-01): as they were at report time.
        $found = $this->overlaps->forFeature($feature);
        $remarks = trim(preg_replace('/[ \t]+/u', ' ', (string) ($data['remarks'] ?? '')));
        $row = [
            'survey_layer_feature_id' => $feature->id,
            'survey_feature_layer_id' => $layer->id,
            'layer_name' => mb_substr((string) ($layer->alias ?: $layer->name), 0, 255),
            'file_number' => $found['plot']['file_number'] ? mb_substr($found['plot']['file_number'], 0, 100) : null,
            'plot_no' => $found['plot']['plot_no'] ? mb_substr($found['plot']['plot_no'], 0, 100) : null,
            'area_sqm' => $found['plot']['area_sqm'],
            'answer' => $data['answer'],
            'source' => $data['source'] ?? 'manual',
            'detected_count' => count($found['overlaps']),
            'overlaps' => json_encode($found['overlaps']),
            'remarks' => $remarks === '' ? null : $remarks,
        ];
        if (Schema::connection('sqlsrv')->hasColumn('survey_plot_overlap_reports', 'plot_geometry')) {
            $row['plot_geometry'] = json_encode($feature->geometry);
        }
        $row += [
            'created_by' => Auth::id(),
            'created_by_name' => mb_substr((string) optional(Auth::user())->name, 0, 255),
            'created_at' => now(), 'updated_at' => now(),
        ];
        $id = DB::connection('sqlsrv')->table('survey_plot_overlap_reports')->insertGetId($row);
        $audit->logAction('Plot Overlap Report', 'SurveyPlotOverlapReport', $id, null, array_diff_key($row, ['overlaps' => 1, 'plot_geometry' => 1]),
            'Overlap Report (' . strtoupper($data['answer']) . ') for plot ' . ($row['file_number'] ?: $row['plot_no'] ?: '#' . $feature->id));

        return response()->json(['id' => $id, 'sheet_url' => route('survey-module.survey-plans.overlap-reports.sheet', $id),
            'reports' => $this->reports($feature->id)], 201);
    }

    /** The Overlap Report Sheet, printable. */
    public function sheet(int $report)
    {
        $rep = DB::connection('sqlsrv')->table('survey_plot_overlap_reports')->where('id', $report)->first();
        abort_unless($rep, 404);
        $plot = Feature::withTrashed()->find($rep->survey_layer_feature_id);
        $overlaps = json_decode((string) $rep->overlaps, true) ?: [];
        $features = Feature::withTrashed()->whereIn('id', array_filter(array_column($overlaps, 'id')))->get()->keyBy('id');

        // One page (user, 2026-12-01, with Kunle: "Most of the fields are not necessary"; "that table @ the center shld be
        // a comparison of the basic details of both applications"): the new charting beside each plot it overlaps.
        $new = $this->basics($plot ? (array) $plot->attribute_values : [], (string) ($rep->file_number ?? ''), $rep->area_sqm);
        $new['plot_no'] = $new['plot_no'] ?? $rep->plot_no;
        $existing = array_map(function ($o) use ($features) {
            $f = $features->get($o['id'] ?? 0);

            return $this->basics($f ? (array) $f->attribute_values : [], (string) ($o['file_number'] ?? ''), $o['area_sqm'] ?? null) + [
                'overlap_sqm' => $o['overlap_sqm'] ?? 0, 'pct_this' => $o['pct_this'] ?? 0, 'pct_other' => $o['pct_other'] ?? 0,
                'same_file' => ! empty($o['same_file']), 'same_shape' => ! empty($o['same_shape']), 'deleted' => $f && $f->trashed(),
                'feature' => $f,
            ];
        }, $overlaps);

        // The snapshot, labelled (user: "add labels to the snapshot"): the shapes kept with the report; a report made
        // before they were kept draws the plots as they are now.
        $plotGeom = json_decode((string) ($rep->plot_geometry ?? ''), true) ?: ($plot ? (array) $plot->geometry : []);
        $label = fn (array $b) => trim(($b['file_number'] ?: 'No file no.') . ($b['plot_no'] ? ' · Plot ' . $b['plot_no'] : ''));
        $snapshot = app(\App\Services\Survey\OverlapSnapshot::class)->svg($plotGeom, array_map(fn ($o, $e) => [
            'geometry' => $o['geometry'] ?? ($e['feature'] ? (array) $e['feature']->geometry : []),
            'label' => $label($e),
            'overlap' => number_format((float) $e['overlap_sqm'], 2) . ' m²',
        ], $overlaps, $existing), $label($new));

        return view('survey_module.overlap_reports.sheet', [
            'rep' => $rep,
            'new' => $new,
            'existing' => $existing,
            'snapshot' => $snapshot,
            'snapshotNow' => empty($rep->plot_geometry ?? null),
            'colours' => \App\Services\Survey\OverlapSnapshot::COLOURS,
            'plotDeleted' => $plot && $plot->trashed(),
        ]);
    }

    /**
     * The basic details of a plot for the comparison: the map first, the file records (IntakeLookup, the Cadastral
     * lookup) for the file title and for whatever the map lacks. Every file number the plot carries is tried (MLS, New
     * KANGIS, KANGIS) until one has a record. READ ONLY.
     */
    private function basics(array $v, string $fileNumber, $area): array
    {
        $pick = fn (string ...$keys) => collect($keys)->map(fn ($k) => trim((string) ($v[$k] ?? '')))->first(fn ($x) => $x !== '') ?: null;
        $numbers = array_values(array_unique(array_filter([trim($fileNumber), $pick('mlsfNo'), $pick('NewKANGISFileno'), $pick('kangisFileNo')])));
        $record = null;
        foreach ($numbers as $number) {
            try {
                $file = app(\App\Services\CadastralDept\IntakeLookup::class)->resolve(['file_number' => $number, 'tab' => '', 'workflow' => 'verification'])['file'] ?? null;
            } catch (\Throwable $e) {
                report($e);
                $file = null;
            }
            if ($file) {
                $record = $file + ['land_use' => ! empty($file['file_indexing_id'])
                    ? trim((string) DB::connection('sqlsrv')->table('file_indexings')->where('id', $file['file_indexing_id'])->value('land_use_type')) ?: null
                    : null];
                break;
            }
        }

        return [
            'file_number' => $numbers[0] ?? null,
            'title' => $record['title'] ?? null,
            'plot_no' => $pick('plot_no', 'plotNo') ?? ($record['plot'] ?? null),
            'district' => $pick('districtName') ?? ($record['district'] ?? null),
            'lga' => $pick('lgaName') ?? ($record['lga'] ?? null),
            'location' => $pick('streetName', 'LayoutName') ?? ($record['location'] ?? null),
            'land_use' => $pick('landUse') ?? ($record['land_use'] ?? null),
            'tp_plan' => $pick('TPPlanNo', 'approvedPlanNo'),
            'area_sqm' => $area !== null ? (float) $area : null,
            'in_records' => $record !== null,
        ];
    }

    private function reports(int $featureId): array
    {
        return DB::connection('sqlsrv')->table('survey_plot_overlap_reports')->where('survey_layer_feature_id', $featureId)
            ->orderByDesc('id')->limit(10)->get(['id', 'answer', 'source', 'detected_count', 'remarks', 'created_by_name', 'created_at'])
            ->map(fn ($x) => (array) $x + ['sheet_url' => route('survey-module.survey-plans.overlap-reports.sheet', $x->id)])->all();
    }
}
