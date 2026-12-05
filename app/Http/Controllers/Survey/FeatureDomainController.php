<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Survey\SurveyFeatureDomain as Domain;
use App\Models\Survey\SurveyFeatureLayer as Layer;
use App\Services\Survey\FeatureDomainSources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Domains on the survey maps (user, 2026-11-23): the Domains tool on the map toolbar and each field's Domain button.
 * Three ways to a domain: use a lookup list KLAES already holds (FeatureDomainSources), create one by typing its
 * values, or import one from a TXT / CSV file. Created and imported domains are saved for everyone and reused on any
 * layer; only the creator or a Super Admin changes or deletes one. JSON only; used by public/js/survey-plan-check.js.
 */
class FeatureDomainController extends Controller
{
    /** Every domain: the KLAES lookup lists (by group) and the saved domains. */
    public function index()
    {
        $u = Auth::user();
        $domains = Domain::installed() ? Domain::orderBy('name')->get() : collect();

        return response()->json([
            'lists' => FeatureDomainSources::catalog(),
            'domains' => $domains->map(fn (Domain $d) => $this->json($d, $u))->values(),
        ]);
    }

    /**
     * One domain's values: a KLAES list (?list=key) or a saved domain (?domain=id). A large list (indexed file numbers)
     * is searched instead (?q=, up to 200 matches) and says so (remote, total).
     */
    public function values(Request $r)
    {
        if ($r->filled('list')) {
            $key = (string) $r->query('list');
            abort_unless(FeatureDomainSources::exists($key), 404);
            // The purposes of the land use chosen beside it (?of=Commercial): Land Use brings the Purpose.
            if ($key === 'jsi_purpose' && $r->has('of')) {
                return response()->json(['name' => FeatureDomainSources::label($key), 'values' => FeatureDomainSources::purposesOfUse(mb_substr((string) $r->query('of', ''), 0, 100))]);
            }
            if (FeatureDomainSources::isLarge($key)) {
                $limit = max(1, min(200, (int) $r->query('limit', 200)));

                return response()->json(['name' => FeatureDomainSources::label($key), 'remote' => true, 'total' => FeatureDomainSources::count($key),
                    'values' => FeatureDomainSources::search($key, mb_substr((string) $r->query('q', ''), 0, 100), $limit)]);
            }

            return response()->json(['name' => FeatureDomainSources::label($key), 'values' => FeatureDomainSources::values($key)]);
        }
        $d = Domain::findOrFail((int) $r->query('domain'));
        $items = $d->items();

        return response()->json(['name' => $d->name, 'values' => array_column($items, 'code'), 'descriptions' => array_column($items, 'description'),
            'domain' => $this->json($d, Auth::user())]);
    }

    public function store(Request $r)
    {
        abort_unless(Domain::installed(), 503, 'Domains are not set up yet.');
        $data = $this->validated($r);
        $d = Domain::create($data + ['created_by_name' => mb_substr((string) Auth::user()->name, 0, 255)]);
        Log::info('Survey feature domain created', ['domain' => $d->id, 'name' => $d->name, 'coded_values' => count($data['coded_values']), 'source' => $d->source, 'by' => Auth::id()]);

        return response()->json(['domain' => $this->json($d, Auth::user(), true)], 201);
    }

    public function update(Request $r, Domain $domain)
    {
        abort_unless($domain->canManage(Auth::user()), 403, 'Only the person who made this domain (or a Super Admin) can change it.');
        $data = $this->validated($r, $domain);
        $before = ['name' => $domain->name, 'coded_values' => count($domain->items())];
        $domain->update($data);
        FeatureDomainSources::forget();
        Log::info('Survey feature domain changed', ['domain' => $domain->id, 'by' => Auth::id(), 'before' => $before, 'after' => ['name' => $domain->name, 'coded_values' => count($data['coded_values'])]]);

        return response()->json(['domain' => $this->json($domain->fresh(), Auth::user(), true)]);
    }

    public function destroy(Domain $domain)
    {
        abort_unless($domain->canManage(Auth::user()), 403, 'Only the person who made this domain (or a Super Admin) can delete it.');
        $used = $this->usedBy($domain);
        if ($used) {
            throw ValidationException::withMessages(['domain' => "{$domain->name} is used by " . implode(', ', array_slice($used, 0, 6)) . (count($used) > 6 ? ' …' : '') . '. Take it off those fields first.']);
        }
        $domain->delete();
        Log::info('Survey feature domain deleted (soft)', ['domain' => $domain->id, 'name' => $domain->name, 'by' => Auth::id()]);

        return response()->json(['ok' => true]);
    }

    /* ----------------------------------------------------------------- */

    private function validated(Request $r, ?Domain $domain = null): array
    {
        $data = $r->validate([
            'name'        => 'required|string|max:120',
            'description' => 'nullable|string|max:255',
            'source'      => ['nullable', Rule::in(['typed', 'imported'])],
            'field_type'  => ['nullable', Rule::in(array_keys(Domain::FIELD_TYPES))],
            'split_policy' => ['nullable', Rule::in(Domain::SPLIT_POLICIES)],
            'merge_policy' => ['nullable', Rule::in(Domain::MERGE_POLICIES)],
            // Coded Values: one row each, a Code and its Description (ArcGIS layout, 2026-11-23).
            'items'       => 'required|array|min:1|max:' . Domain::MAX_VALUES,
            'items.*.code' => 'nullable|string|max:400',
            'items.*.description' => 'nullable|string|max:400',
        ], ['items.required' => 'Add at least one coded value.', 'items.min' => 'Add at least one coded value.',
            'items.max' => 'A domain holds at most ' . number_format(Domain::MAX_VALUES) . ' coded values.']);
        $name = trim(preg_replace('/\s+/u', ' ', $data['name']));
        if ($name === '') throw ValidationException::withMessages(['name' => 'Give the domain a name.']);
        $taken = Domain::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($domain, fn ($q) => $q->whereKeyNot($domain->id))->exists()
            || collect(FeatureDomainSources::SOURCES)->contains(fn ($s) => mb_strtolower($s[0]) === mb_strtolower($name));
        if ($taken) throw ValidationException::withMessages(['name' => "There is already a domain called {$name}."]);
        $type = $data['field_type'] ?? ($domain->field_type ?? 'text');
        $items = [];
        foreach ($data['items'] as $i => $row) {
            $code = trim(preg_replace('/\s+/u', ' ', (string) ($row['code'] ?? '')));
            $desc = trim(preg_replace('/\s+/u', ' ', (string) ($row['description'] ?? '')));
            if ($code === '' && $desc === '') continue;
            if ($code === '') throw ValidationException::withMessages(["items.$i.code" => 'Row ' . ($i + 1) . ': give the code (the description is ' . $desc . ').']);
            if ($type !== 'text' && ! is_numeric(str_replace(',', '', $code))) {
                throw ValidationException::withMessages(["items.$i.code" => 'Row ' . ($i + 1) . ": the Field Type is " . Domain::FIELD_TYPES[$type] . ", so the code must be a number (not {$code})."]);
            }
            if ($type === 'integer' && ! preg_match('/^-?\d+$/', str_replace(',', '', $code))) {
                throw ValidationException::withMessages(["items.$i.code" => 'Row ' . ($i + 1) . ": an Integer code has no decimals ({$code})."]);
            }
            $k = mb_strtolower($code);
            if (isset($items[$k])) throw ValidationException::withMessages(["items.$i.code" => 'Row ' . ($i + 1) . ": the code {$code} is used twice."]);
            $items[$k] = ['code' => $code, 'description' => $desc];
        }
        if (! $items) throw ValidationException::withMessages(['items' => 'Add at least one coded value.']);

        return ['name' => $name, 'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'source' => $data['source'] ?? ($domain->source ?? 'typed'), 'field_type' => $type,
            'split_policy' => $data['split_policy'] ?? ($domain->split_policy ?? 'Default Value'),
            'merge_policy' => $data['merge_policy'] ?? ($domain->merge_policy ?? 'Default Value'),
            'coded_values' => array_values($items)];
    }

    /** The layers (and fields) that use a saved domain. */
    private function usedBy(Domain $d): array
    {
        $out = [];
        foreach (Layer::where('fields', 'like', '%"saved"%')->get(['id', 'name', 'fields']) as $l) {
            foreach ((array) $l->fields as $f) {
                if (($f['domain']['kind'] ?? null) === 'saved' && (int) ($f['domain']['id'] ?? 0) === (int) $d->id) $out[] = "{$l->name} · " . ($f['alias'] ?? $f['name']);
            }
        }

        return $out;
    }

    private function json(Domain $d, $u, bool $withValues = false): array
    {
        $items = $d->items();

        return ['id' => $d->id, 'name' => $d->name, 'description' => $d->description, 'source' => $d->source, 'count' => count($items),
            'field_type' => $d->field_type ?: 'text', 'domain_type' => 'Coded Values',
            'split_policy' => $d->split_policy ?: 'Default Value', 'merge_policy' => $d->merge_policy ?: 'Default Value',
            'created_by_name' => $d->created_by_name, 'updated' => $d->updated_at?->format('d M Y'), 'can_manage' => $d->canManage($u),
            'sample' => array_slice(array_column($items, 'code'), 0, 5)] + ($withValues ? ['items' => $items] : []);
    }
}
