<?php

namespace App\Http\Controllers\SystemAdmin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\InstrumentWorkflow\Concerns\RunsWorkflowActions;
use App\Services\InstrumentWorkflow\WorkflowGuardException;
use App\Services\Survey\SurveySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Configurable Entities > Survey (CR 30102026, user 2026-10-31): the sharing ratios
 * (item 11), the Classmark (item 8), the land rates (item 5) and the beacon prefixes
 * (Issue Beacon No). Saves only; the tab itself is drawn by ConfigurableEntriesController.
 */
class SurveySettingsController extends Controller
{
    use RunsWorkflowActions;

    /** URL list name => table. */
    private const LISTS = [
        'ratios'          => 'survey_sharing_ratios',
        'classmarks'      => 'survey_classmarks',
        'land-rates'      => 'survey_land_rates',
        'beacon-prefixes' => 'survey_beacon_prefixes',
        'survey-types'    => 'survey_types',
        'plot-colours'    => 'survey_plot_type_colours',   // 2026-12-01: the survey maps' plot colours by application type
    ];

    /** Plots a Classmark range may give: nothing, quarter, half, three-quarter, one. */
    public const CLASSMARK_PLOTS = ['0' => 'Nothing', '0.25' => '¼ plot', '0.5' => '½ plot', '0.75' => '¾ plot', '1' => '1 full plot'];

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    /**
     * Configurable Entries > Plotting Layer Fields (2026-11-27): one part's default fields (Points, Lines or Polygon).
     * Every plotting layer is brought in line at once (aliases, lengths, defaults, extra fields added); see
     * App\Services\Survey\PlottingFieldDefaults for what reaches existing layers and what only new ones.
     */
    public function savePlottingFields(Request $r, string $role)
    {
        $this->authorizeAdmin();
        $r->validate(['rows' => 'present|array|max:80', 'kind' => 'nullable|in:plotting,charting,planning,building']);
        $kind = in_array($r->input('kind'), ['charting', 'planning', 'building'], true) ? $r->input('kind') : 'plotting';
        $part = $kind === 'building' ? 'Building layer (KADCA)' : ($kind === 'planning' ? 'Charting layer (Physical Planning)' : ($kind === 'charting' ? 'e-Charting ' : '') . ucfirst($role));

        return $this->attempt(function () use ($r, $role, $part, $kind) {
            try {
                $n = app(\App\Services\Survey\PlottingFieldDefaults::class)->save($role, (array) $r->input('rows', []), Auth::id(), $kind);
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw WorkflowGuardException::because(collect($e->errors())->flatten()->first() ?: 'The fields could not be saved.');
            }
            return "{$part} fields saved. " . ($n ? "{$n} plotting layer part(s) brought in line." : 'No existing plotting layer needed a change.');
        }, "{$part} fields saved.", route('configurable-entries.index', ['tab' => 'plotting-fields', 'kind' => $kind]));
    }

    /**
     * Configurable Entries > Survey > Public Beacon Pool (user, 2026-12-01: "the starting serial number should be
     * configurable"): the prefix and serial the Public pool issues from. Numbers already issued are not touched.
     */
    public function saveBeaconStart(Request $r)
    {
        $this->authorizeAdmin();
        // The prefix is typed (user, 2026-12-01: "the prefix should be editable"); one not in the pool yet is loaded on save.
        $r->merge(['prefix' => strtoupper(trim((string) $r->input('prefix')))]);
        $r->validate([
            'prefix' => ['required', 'regex:/^[A-Z]{1,4}$/'],
            'seq'    => 'required|integer|min:1|max:' . \App\Services\Survey\BeaconPool::MAX_SEQ,
        ], ['prefix.regex' => 'The prefix is letters only, one to four (e.g. KDL).', 'seq.max' => 'A serial runs from 1 to ' . \App\Services\Survey\BeaconPool::MAX_SEQ . '.']);

        return $this->attempt(function () use ($r) {
            $before = \App\Services\Survey\BeaconPool::start();
            $prefix = (string) $r->input('prefix');
            $seq = (int) $r->input('seq');
            $loaded = in_array($prefix, array_map(fn ($p) => $p->prefix, \App\Services\Survey\BeaconPool::prefixes()), true);
            $fill = $loaded ? null : \App\Services\Survey\BeaconPool::load($prefix);   // outside any transaction: ~10,000 rows
            \App\Services\Survey\BeaconPool::saveStart($prefix, $seq, Auth::id());
            Log::info('Public beacon pool start set', ['before' => $before, 'after' => ['prefix' => $prefix, 'seq' => $seq], 'loaded' => $fill, 'by' => Auth::id()]);
            $st = \App\Services\Survey\BeaconPool::status();

            return 'Public beacon numbers now start from ' . \App\Models\Survey\SurveyBeaconRegister::display(\App\Services\Survey\BeaconPool::number($prefix, $seq)) . ' (' . number_format($st['available']) . ' free from there).'
                . ($fill ? " {$prefix} was added to the pool" . ($fill['already_issued'] ? " ({$fill['already_issued']} of its numbers already in the register, kept as issued)" : '') . '.' : '');
        }, 'Saved.', route('configurable-entries.index', ['tab' => 'survey-settings']));
    }

    /**
     * Configurable Entries > Survey > SLTR_Geometry Plot ID (2026-12-04): the start the PlotIDs count from. Only up:
     * a start that would give a Plot ID already given is refused, so none repeats.
     */
    public function savePlotIdStart(Request $r)
    {
        $this->authorizeAdmin();
        $r->validate(['start' => 'required|integer|min:1|max:999999999']);

        return $this->attempt(function () use ($r) {
            $start = (int) $r->input('start');
            foreach (\App\Services\Survey\SltrPlotIds::status() as $st) {
                $next = \App\Services\Survey\SltrPlotIds::forOid($st['plots'] + 1, $start);
                if ($st['last'] !== null && $next <= $st['last']) {
                    throw WorkflowGuardException::because("{$st['layer']} has already given Plot ID {$st['last']}: with a start of {$start} the next plot would get {$next}. Choose a higher start.");
                }
            }
            $before = \App\Services\Survey\SltrPlotIds::start();
            \App\Services\Survey\SltrPlotIds::saveStart($start, Auth::id());
            Log::info('SLTR_Geometry Plot ID start set', ['before' => $before, 'after' => $start, 'by' => Auth::id()]);
            $st = \App\Services\Survey\SltrPlotIds::status()[0] ?? null;

            return 'Saved: Plot IDs start from ' . $start . ($st ? '. Next Plot ID on ' . $st['layer'] . ': ' . $st['next'] . '.' : '.');
        }, 'Saved.', route('configurable-entries.index', ['tab' => 'survey-settings']));
    }

    /** Configurable Entries > Survey Versions (2026-11-27): who may create survey map versions. */
    public function saveVersionPolicy(Request $r)
    {
        $this->authorizeAdmin();
        $r->validate(['mode' => ['required', Rule::in(array_keys(\App\Services\Survey\Gdb\VersionPolicy::MODES))]]);

        return $this->attempt(function () use ($r) {
            try {
                app(\App\Services\Survey\Gdb\VersionPolicy::class)->save((string) $r->input('mode'), Auth::id());
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw WorkflowGuardException::because(collect($e->errors())->flatten()->first() ?: 'The setting could not be saved.');
            }
            Log::info('Survey version create mode set', ['mode' => $r->input('mode'), 'by' => Auth::id()]);

            return 'Saved: ' . \App\Services\Survey\Gdb\VersionPolicy::MODES[$r->input('mode')] . '.';
        }, 'Saved.', route('configurable-entries.index', ['tab' => 'survey-versions']));
    }

    public function save(Request $r, string $list, ?int $id = null)
    {
        $this->authorizeAdmin();
        $table = self::LISTS[$list] ?? abort(404);
        $values = match ($list) {
            'ratios'          => $this->ratioValues($r, $id),
            'classmarks'      => $this->classmarkValues($r, $id),
            'land-rates'      => $this->landRateValues($r, $id),
            'beacon-prefixes' => $this->prefixValues($r, $id),
            'survey-types'    => $this->surveyTypeValues($r, $id),
            'plot-colours'    => $this->plotColourValues($r, $id),
        };

        return $this->attempt(function () use ($table, $id, $values, $list) {
            $row = $id ? $this->db()->table($table)->where('id', $id)->first() : null;
            if ($id && ! $row) throw WorkflowGuardException::because('That entry no longer exists. Reload the page.');

            $values += ['updated_by' => Auth::id(), 'updated_at' => now()];
            $this->db()->transaction(function () use ($table, $id, $values) {
                // One default at a time (sharing ratio, land rate).
                if (! empty($values['is_default'])) {
                    $this->db()->table($table)->when($id, fn ($q) => $q->where('id', '<>', $id))->update(['is_default' => 0]);
                }
                $id ? $this->db()->table($table)->where('id', $id)->update($values)
                    : $this->db()->table($table)->insert($values + ['is_active' => 1, 'created_at' => now()]);
            });
            Log::info('Configurable Entries: Survey setting saved', ['list' => $list, 'id' => $id, 'before' => $row ? (array) $row : null, 'after' => $values, 'by' => Auth::id()]);

            return 'Saved.';
        }, 'Saved.');
    }

    /** Switch an entry on or off. The general sharing ratio cannot be switched off. */
    public function toggle(string $list, int $id)
    {
        $this->authorizeAdmin();
        $table = self::LISTS[$list] ?? abort(404);

        return $this->attempt(function () use ($table, $id, $list) {
            $row = $this->db()->table($table)->where('id', $id)->first();
            if (! $row) throw WorkflowGuardException::because('That entry no longer exists. Reload the page.');
            if ($row->is_active && ! empty($row->is_default)) {
                throw WorkflowGuardException::because('This is the default. Make another entry the default first.');
            }
            $this->db()->table($table)->where('id', $id)->update(['is_active' => $row->is_active ? 0 : 1, 'updated_by' => Auth::id(), 'updated_at' => now()]);
            Log::info('Configurable Entries: Survey setting switched', ['list' => $list, 'id' => $id, 'is_active' => ! $row->is_active, 'by' => Auth::id()]);

            return $row->is_active ? 'Switched off. It is no longer offered; records that use it keep it.' : 'Switched back on.';
        }, 'Updated.');
    }

    /** Delete an entry nothing uses; one in use can only be switched off. */
    public function delete(string $list, int $id)
    {
        $this->authorizeAdmin();
        $table = self::LISTS[$list] ?? abort(404);

        return $this->attempt(function () use ($table, $id, $list) {
            $row = $this->db()->table($table)->where('id', $id)->first();
            if (! $row) throw WorkflowGuardException::because('That entry no longer exists. Reload the page.');
            if (! empty($row->is_default)) throw WorkflowGuardException::because('This is the default. Make another entry the default first.');

            $uses = match ($list) {
                'ratios' => $this->db()->table('survey_projects')->where('farmer_share_pct', $row->farmer_pct)->whereNull('deleted_at')->count(),
                'beacon-prefixes' => $this->db()->table('survey_beacon_register')->where('beacon_series', 'like', $row->prefix . '|%')->whereNull('deleted_at')->count(),
                'survey-types' => $this->db()->table('survey_its')->where('survey_type', $row->name)->count()
                    + $this->db()->table('cadastral_survey_jobs')->where('survey_type', $row->name)->count(),
                default => 0,
            };
            if ($uses) throw WorkflowGuardException::because("In use on {$uses} record(s). Switch it off instead.");

            $this->db()->table($table)->where('id', $id)->delete();
            Log::info('Configurable Entries: Survey setting deleted', ['list' => $list, 'row' => (array) $row, 'by' => Auth::id()]);

            return 'Deleted.';
        }, 'Deleted.');
    }

    private function ratioValues(Request $r, ?int $id): array
    {
        $d = $r->validate([
            'farmer_pct' => ['required', 'integer', 'min:1', 'max:99',
                Rule::unique('sqlsrv.survey_sharing_ratios', 'farmer_pct')->ignore($id)],
            'is_default' => 'nullable|boolean',
        ], [
            'farmer_pct.required' => 'Enter the farmer\'s share in per cent.',
            'farmer_pct.unique'   => 'That ratio is already in the list.',
        ]);

        return ['farmer_pct' => (int) $d['farmer_pct'], 'govt_pct' => 100 - (int) $d['farmer_pct'], 'is_default' => (int) (bool) ($d['is_default'] ?? false)]
            + (! empty($d['is_default']) ? ['is_active' => 1] : []);
    }

    private function classmarkValues(Request $r, ?int $id): array
    {
        $d = $r->validate([
            // Up to 1.00: Survey's last range is 0.60 to 1.00 (user, 2026-11-03).
            'from_fraction' => 'required|numeric|min:0|max:1',
            'to_fraction'   => 'required|numeric|min:0|max:1|gte:from_fraction',
            'plots'         => ['required', Rule::in(array_keys(self::CLASSMARK_PLOTS))],
        ], [
            'to_fraction.gte' => 'The range must end at or after where it starts.',
        ]);
        $from = round((float) $d['from_fraction'], 2);
        $to = round((float) $d['to_fraction'], 2);

        // Ranges may not overlap, or a part plot would have two readings.
        $clash = SurveySettings::classmarks()->first(fn ($c) => (int) $c->id !== (int) $id
            && $from <= (float) $c->to_fraction + 1e-9 && $to >= (float) $c->from_fraction - 1e-9);
        if ($clash) {
            throw \Illuminate\Validation\ValidationException::withMessages(['from_fraction' => sprintf('That range overlaps .%02d–.%02d. Change or switch that one off first.', round($clash->from_fraction * 100), round($clash->to_fraction * 100))]);
        }

        return ['from_fraction' => $from, 'to_fraction' => $to, 'plots' => (float) $d['plots']];
    }

    private function landRateValues(Request $r, ?int $id): array
    {
        $d = $r->validate([
            'name'       => 'required|string|max:100',
            'rate'       => 'required|numeric|gt:0|max:9999999999999',
            'unit'       => ['required', Rule::in(array_keys(SurveySettings::LAND_UNITS))],
            'is_default' => 'nullable|boolean',
        ], [
            'name.required' => 'Name the rate, e.g. Farmland.',
            'rate.gt'       => 'The rate must be more than zero.',
        ]);
        // A label: spacing tidied, first letter capitalised, the rest as typed.
        $name = trim(preg_replace('/\s+/u', ' ', $d['name']));
        $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        $clash = $this->db()->table('survey_land_rates')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->where('unit', $d['unit'])
            ->when($id, fn ($q) => $q->where('id', '<>', $id))->exists();
        if ($clash) throw \Illuminate\Validation\ValidationException::withMessages(['name' => "\"{$name}\" " . SurveySettings::LAND_UNITS[$d['unit']] . ' is already in the list.']);

        return ['name' => $name, 'rate' => round((float) $d['rate'], 2), 'unit' => $d['unit'], 'is_default' => (int) (bool) ($d['is_default'] ?? false)]
            + (! empty($d['is_default']) ? ['is_active' => 1] : []);
    }

    /** A survey type. "Other" is the form's own option, so it cannot be a list entry. */
    private function surveyTypeValues(Request $r, ?int $id): array
    {
        $d = $r->validate([
            'name' => ['required', 'string', 'max:100', 'not_in:Other,other,OTHER', Rule::unique('sqlsrv.survey_types', 'name')->ignore($id)],
        ], ['name.unique' => 'That survey type is already in the list.', 'name.not_in' => 'Other is already offered on the form.']);

        return ['name' => preg_replace('/\s+/', ' ', trim($d['name']))];
    }

    /**
     * A plot colour by application type (user, 2026-12-01): a name, the file-number rule (starts with / contains one
     * of the prefixes), the colour and the order the rules are tried in (the first that matches wins).
     */
    private function plotColourValues(Request $r, ?int $id): array
    {
        $d = $r->validate([
            'name'       => ['required', 'string', 'max:100', Rule::unique('sqlsrv.survey_plot_type_colours', 'name')->ignore($id)],
            'match'      => ['required', Rule::in(['starts', 'contains'])],
            'patterns'   => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9\/\-\s,]+$/'],
            'colour'     => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sort_order' => 'required|integer|min:1|max:9999',
        ], [
            'name.unique'    => 'That application type is already in the list.',
            'patterns.regex' => 'File-number parts are letters, digits, - and /, separated by commas (e.g. RES-, COM-).',
            'colour.regex'   => 'Choose a colour.',
        ]);
        // A label: spacing tidied, as typed otherwise. Patterns are file-number parts: upper case, no spaces, one each.
        $patterns = array_values(array_unique(array_filter(array_map(fn ($p) => mb_strtoupper(preg_replace('/\s+/', '', $p)), explode(',', $d['patterns'])), 'strlen')));
        if (! $patterns) throw \Illuminate\Validation\ValidationException::withMessages(['patterns' => 'Enter at least one file-number part, e.g. CON-.']);

        return ['name' => trim(preg_replace('/\s+/u', ' ', $d['name'])), 'match' => $d['match'], 'patterns' => implode(',', $patterns),
            'colour' => strtolower($d['colour']), 'sort_order' => (int) $d['sort_order']];
    }

    private function prefixValues(Request $r, ?int $id): array
    {
        $d = $r->validate([
            // Letters only: a beacon number is the prefix, then the serial digits (SurveyBeaconRegister::parseBeacon).
            'prefix'      => ['required', 'string', 'max:20', 'regex:/^[A-Za-z\/-]+$/'],
            'description' => 'nullable|string|max:255',
            // Government or Private (user, 2026-11-03); blank = offered for both.
            'beacon_type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Models\Survey\SurveyBeaconRegister::LAYOUT_TYPES))],
        ], [
            'prefix.regex' => 'A prefix is letters only, e.g. PBB: the serial number follows it.',
        ]);
        // An identifier: upper case, no spaces.
        $prefix = mb_strtoupper(trim($d['prefix']));
        $clash = $this->db()->table('survey_beacon_prefixes')->whereRaw('UPPER(prefix) = ?', [$prefix])
            ->when($id, fn ($q) => $q->where('id', '<>', $id))->exists();
        if ($clash) throw \Illuminate\Validation\ValidationException::withMessages(['prefix' => "{$prefix} is already in the list."]);

        return ['prefix' => $prefix, 'description' => trim((string) ($d['description'] ?? '')) ?: null, 'beacon_type' => $d['beacon_type'] ?? null];
    }

    /** As ConfigurableEntriesController: Super Admin or the System Settings role. */
    private function authorizeAdmin(): void
    {
        $user = Auth::user();
        $roles = array_map(fn ($r) => strtolower(trim((string) $r)), $user?->assignedRoleNames() ?? []);

        abort_unless($user && ($user->isSuperAdmin() || in_array('system settings', $roles, true)), 403, 'Configurable Entries needs the System Settings role.');
    }
}
