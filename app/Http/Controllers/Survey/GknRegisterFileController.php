<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Survey\SurveyGknRegisterFile as RF;
use App\Services\CadastralDept\Normalise;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * GKN > Register File (user, 2026-11-21): "just to accept the file into the department", then choose the unit it goes
 * to: Compensation, GKN (stays), Examination/Verification or Geo-informatics. Not the Examination/Verification register.
 */
class GknRegisterFileController extends Controller
{
    public function index(Request $r)
    {
        abort_unless(RF::installed(), 404);
        $unit = array_key_exists((string) $r->query('unit'), RF::UNITS) ? (string) $r->query('unit') : null;
        $term = trim((string) $r->query('q', ''));

        $stats = ['total' => RF::query()->count()];
        foreach (array_keys(RF::UNITS) as $u) $stats[$u] = RF::query()->where('sent_to', $u)->count();

        $files = RF::query()
            ->when($unit, fn ($q) => $q->where('sent_to', $unit))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('file_number', 'like', "%{$term}%")
                ->orWhere('file_title', 'like', "%{$term}%")->orWhere('plot_no', 'like', "%{$term}%")
                ->orWhere('received_from', 'like', "%{$term}%")))
            ->orderByDesc('id')->paginate(20)->withQueryString();
        $names = \App\Models\User::query()->whereIn('id', $files->pluck('created_by')->filter()->unique())->get()
            ->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name . ' ' . $u->last_name) ?: $u->name]);

        return view('survey_module.gkn.register_file', [
            'files' => $files, 'stats' => $stats, 'unit' => $unit, 'term' => $term, 'names' => $names,
            'sources' => RF::sourceChoices(),
        ]);
    }

    public function store(Request $r)
    {
        abort_unless(RF::installed(), 404);
        $sources = RF::sourceChoices();
        $d = $r->validate([
            'file_number'         => 'required|string|max:100',
            'file_title'          => 'nullable|string|max:300',
            'plot_no'             => 'nullable|string|max:100',
            'district'            => 'nullable|string|max:120',
            'district_other'      => 'nullable|required_if:district,' . RF::OTHER . '|string|max:120',
            'lga'                 => 'nullable|string|max:120',
            'lga_other'           => 'nullable|required_if:lga,' . RF::OTHER . '|string|max:120',
            'received_from'       => ['required', Rule::in([...$sources, RF::OTHER])],
            'received_from_other' => 'nullable|required_if:received_from,' . RF::OTHER . '|string|max:120',
            'received_at'         => 'required|date|before_or_equal:today',
            'sent_to'             => ['required', Rule::in(array_keys(RF::UNITS))],
            'remarks'             => 'nullable|string|max:1000',
        ], [
            'file_number.required'         => 'Pick the file with Select File Number.',
            'received_from.required'       => 'Choose where the file came from.',
            'received_from.in'             => 'Choose where the file came from, or Other.',
            'received_from_other.required_if' => 'Specify where the file came from.',
            'district_other.required_if'   => 'Specify the district.',
            'lga_other.required_if'        => 'Specify the LGA.',
            'received_at.required'         => 'Give the date the file was received.',
            'received_at.before_or_equal'  => 'The date received cannot be in the future.',
            'sent_to.required'             => 'Choose the unit the file goes to.',
        ]);
        $from = $d['received_from'] === RF::OTHER
            ? \App\Models\Survey\SurveyApplicationPlan::matchChoice(Normalise::name(Normalise::text($d['received_from_other'])), $sources)
            : $d['received_from'];

        $row = RF::create([
            'file_number'   => trim($d['file_number']),
            'file_title'    => Normalise::text($d['file_title'] ?? null) ?: null,
            'plot_no'       => Normalise::text($d['plot_no'] ?? null) ?: null,
            // A typed (Other) district / LGA is a place name: capitalised as a name; a picked one stays as listed.
            'district'      => (($d['district'] ?? null) === RF::OTHER ? Normalise::name(Normalise::text($d['district_other'])) : Normalise::text($d['district'] ?? null)) ?: null,
            'lga'           => (($d['lga'] ?? null) === RF::OTHER ? Normalise::name(Normalise::text($d['lga_other'])) : Normalise::text($d['lga'] ?? null)) ?: null,
            'received_from' => $from,
            'received_at'   => $d['received_at'],
            'sent_to'       => $d['sent_to'],
            'sent_at'       => now(),
            'moves'         => [['to' => $d['sent_to'], 'at' => now()->toDateTimeString(), 'by' => Auth::id()]],
            'remarks'       => Normalise::text($d['remarks'] ?? null) ?: null,
            'created_by'    => Auth::id(),
        ]);

        return redirect()->route('survey-module.gkn.register-file.index')
            ->with('success', "{$row->file_number} received and sent to {$row->unitLabel()}.");
    }

    /** Send a registered file on to another unit; every send is kept in `moves`. */
    public function send(Request $r, RF $file)
    {
        $d = $r->validate(['sent_to' => ['required', Rule::in(array_keys(RF::UNITS))]], ['sent_to.required' => 'Choose the unit the file goes to.']);
        if ($d['sent_to'] === $file->sent_to) {
            return back()->with('error', "{$file->file_number} is already with {$file->unitLabel()}.");
        }
        $moves = (array) $file->moves;
        $moves[] = ['to' => $d['sent_to'], 'at' => now()->toDateTimeString(), 'by' => Auth::id()];
        $file->fill(['sent_to' => $d['sent_to'], 'sent_at' => now(), 'moves' => $moves, 'updated_by' => Auth::id()])->save();

        return back()->with('success', "{$file->file_number} sent to {$file->unitLabel()}.");
    }
}
