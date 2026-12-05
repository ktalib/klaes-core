{{-- Survey settings (CR 30102026, user 2026-10-31), saved by SystemAdmin\SurveySettingsController and read
     back by App\Services\Survey\SurveySettings:
       Sharing Ratios  - item 11: the general ratio is the default (50:50); a project picks one when it is set up.
       Classmark       - item 8: turns the part plot of the creatable plots into full / half / quarter plots.
       Land Rates      - item 5: the rate per hectare / m2 that fills a land line in the Monetary Compensation calculator.
       Beacon Prefixes - Issue Beacon No on the Beacon Register. --}}
@php
    use App\Http\Controllers\SystemAdmin\SurveySettingsController as SS;
    use App\Services\Survey\SurveySettings as Settings;

    $fmtFrac = fn ($v) => (float) $v >= 1 ? '1.00' : '.' . str_pad((string) round((float) $v * 100), 2, '0', STR_PAD_LEFT);
    $cards = [
        'ratios' => ['title' => 'Sharing Ratios', 'icon' => 'scale', 'tone' => 'blue', 'rows' => $svRatios,
            'sub' => 'Farmer : Government plots on Land to Land. The default is the general ratio; a project picks one when it is set up, and only its own cases use it.',
            'cols' => ['Ratio', 'Farmer', 'Government', 'Default', 'Status']],
        'classmarks' => ['title' => 'Classmark', 'icon' => 'ruler', 'tone' => 'green', 'rows' => $svClassmarks,
            'sub' => 'Reads the part plot of the creatable plots (e.g. 1.49 → 1½). Our first ranges until Survey gives theirs; replace them here.',
            'cols' => ['Part plot from', 'to', 'Gives', 'Status']],
        'land-rates' => ['title' => 'Land Rates', 'icon' => 'map', 'tone' => 'yellow', 'rows' => $svLandRates,
            'sub' => 'Fills each land line in the Monetary Compensation calculator (rate × land size); the officer can still change it on the line.',
            'cols' => ['Name', 'Rate', 'Unit', 'Default', 'Status']],
        'beacon-prefixes' => ['title' => 'Beacon Prefix', 'icon' => 'map-pin', 'tone' => 'red', 'rows' => $svPrefixes,
            'sub' => 'Offered when a beacon number is issued on the Beacon Register, for its beacon type.',
            'cols' => ['Prefix', 'Beacon Type', 'Description', 'Status']],
        'survey-types' => ['title' => 'Survey Types', 'icon' => 'compass', 'tone' => 'blue', 'rows' => $svTypes ?? collect(),
            'sub' => 'Offered on the Instruction to Survey, in Survey and Cadastral.',
            'cols' => ['Survey Type', 'Status']],
        // 2026-12-01 (user): the survey maps' plot colours, dynamic instead of fixed in the map.
        'plot-colours' => ['title' => 'Plot Colours by Application Type', 'icon' => 'palette', 'tone' => 'green', 'rows' => $svPlotColours ?? collect(),
            'sub' => 'Colours the plots on the survey maps by their file number. Rules are tried in order; the first that matches gives the colour, and any other plot keeps its layer\'s colour (red on Final e-Charting).',
            'cols' => ['Order', 'Application Type', 'File number', 'Colour', 'Status']],
    ];
    // Hidden for now (user, 2026-11-01): the Monetary calculator values land by each crop's / tree's cost of
    // production per hectare (Kano schedule), so this list is unused. Rows, routes and saving are kept.
    unset($cards['land-rates']);
@endphp

@unless($svInstalled)
    <div class="iw-card" style="padding:18px 22px">The Survey settings tables have not been created yet.</div>
@else
{{-- Public Beacon Pool (user, 2026-12-01): the serial Issue Beacon No starts the Public numbers from, editable. --}}
@php
    $bpInstalled = \App\Services\Survey\BeaconPool::installed();
    $bpPrefixes = $bpInstalled ? \App\Services\Survey\BeaconPool::prefixes() : [];
    $bpStart = \App\Services\Survey\BeaconPool::start();
    $bpStatus = $bpInstalled ? \App\Services\Survey\BeaconPool::status() : ['prefix' => null, 'available' => 0];
    $bpPrefix = $bpStart['prefix'] ?: ($bpPrefixes[0]->prefix ?? null);
    $bpNext = $bpInstalled ? (\App\Services\Survey\BeaconPool::peek(1)['numbers'][0] ?? null) : null;
    // The boxes show the next Public number, not the start as last saved: once issuing passes it, the two differ (user, 2026-12-01: "why the difference").
    $bpAt = $bpNext ? \App\Models\Survey\SurveyBeaconRegister::parseBeacon($bpNext) : null;
    $bpBoxPrefix = $bpAt['prefix'] ?? ($bpInstalled ? \App\Services\Survey\BeaconPool::nextInChain() : $bpPrefix);
    $bpBoxSeq = $bpAt['n'] ?? 1;
    // Free from the start only; the free numbers below it are named apart (user, 2026-12-02: "what is that label").
    $bpFree = $bpInstalled ? \App\Services\Survey\BeaconPool::freeFromStart() : [];
@endphp
@if($bpInstalled && $bpPrefixes)
<div class="iw-card mb-5">
    <div class="iw-card-head" style="align-items:center">
        <div>
            <div class="iw-card-title"><span class="iw-icon-tile red"><i data-lucide="map-pin" class="h-5 w-5"></i></span> Public Beacon Pool</div>
            <div class="iw-card-sub">Issue Beacon No gives Public numbers from here on. Numbers below the start are not offered but stay in the pool (a lower start brings them back); numbers already issued are not touched.</div>
        </div>
    </div>
    <form method="POST" action="{{ route('configurable-entries.survey.beacon-start') }}" class="flex flex-wrap items-end gap-4" style="padding:0 22px 18px">
        @csrf
        <div class="iw-field" style="min-width:140px">
            <label class="iw-label">Prefix <span class="req">*</span></label>
            {{-- Typed, not picked (user, 2026-12-01: "the prefix should be editable"); one not in the pool yet is loaded on Save. --}}
            <input type="text" name="prefix" list="bp-prefixes" value="{{ $bpBoxPrefix }}" required maxlength="4" pattern="[A-Za-z]{1,4}"
                title="Letters only, one to four (e.g. KDL)" autocomplete="off" class="iw-input" style="text-transform:uppercase"
                oninput="this.value=this.value.toUpperCase().replace(/[^A-Z]/g,'')">
            <datalist id="bp-prefixes">
                @foreach($bpPrefixes as $p)<option value="{{ $p->prefix }}">{{ number_format($bpFree[$p->prefix] ?? 0) }} free from the start</option>@endforeach
            </datalist>
        </div>
        <div class="iw-field" style="min-width:140px">
            <label class="iw-label">Start Serial <span class="req">*</span></label>
            <input type="number" name="seq" min="1" max="{{ \App\Services\Survey\BeaconPool::MAX_SEQ }}" value="{{ $bpBoxSeq }}" required class="iw-input">
        </div>
        <button class="iw-btn iw-btn-success iw-btn-sm" style="height:42px">Save</button>
        <div class="ce-muted" style="flex-basis:100%">
            In the pool, free from the start: @foreach($bpPrefixes as $p){{ $p->prefix }} ({{ number_format($bpFree[$p->prefix] ?? 0) }} free{{ ((int) $p->available - ($bpFree[$p->prefix] ?? 0)) > 0 ? ' · ' . number_format((int) $p->available - ($bpFree[$p->prefix] ?? 0)) . ' below the start, not offered' : '' }})@if(! $loop->last), @endif @endforeach. A prefix not in the pool is added when you save; the next ones follow on automatically.<br>
            @if($bpNext)
                Next Public number: <strong>{{ $bpNext }}</strong> · {{ number_format($bpStatus['available']) }} free from the start.
            @else
                Next Public number: <strong>{{ \App\Models\Survey\SurveyBeaconRegister::display(\App\Services\Survey\BeaconPool::number(\App\Services\Survey\BeaconPool::nextInChain(), 1)) }}</strong> · {{ \App\Services\Survey\BeaconPool::nextInChain() }} is added to the pool when the next Public beacons are issued.
            @endif
            The boxes show that next number. Type another prefix or serial and Save to move it.
        </div>
    </form>
</div>
@endif
{{-- SLTR_Geometry PlotID start (Kunle's layer list, 2026-12-04): PlotID = start - 1 + OBJECTID, filled by KLAES. --}}
@php
    $spStatus = \App\Services\Survey\SltrPlotIds::installed() ? \App\Services\Survey\SltrPlotIds::status() : [];
    $spStart = \App\Services\Survey\SltrPlotIds::start();
@endphp
@if($spStatus)
<div class="iw-card mb-5">
    <div class="iw-card-head" style="align-items:center">
        <div>
            <div class="iw-card-title"><span class="iw-icon-tile green"><i data-lucide="hash" class="h-5 w-5"></i></span> SLTR_Geometry Plot ID</div>
            <div class="iw-card-sub">Each plot saved on SLTR_Geometry gets its Plot ID from here: the start, then one more for each plot (it follows the OBJECTID). Plot IDs already given are not changed, and the start can only move up, so no Plot ID repeats.</div>
        </div>
    </div>
    <form method="POST" action="{{ route('configurable-entries.survey.plot-id-start') }}" class="flex flex-wrap items-end gap-4" style="padding:0 22px 18px">
        @csrf
        <div class="iw-field" style="min-width:160px">
            <label class="iw-label">Start Plot ID <span class="req">*</span></label>
            <input type="number" name="start" min="1" max="999999999" value="{{ $spStart }}" required class="iw-input">
        </div>
        <button class="iw-btn iw-btn-success iw-btn-sm" style="height:42px">Save</button>
        <div class="ce-muted" style="flex-basis:100%">
            @foreach($spStatus as $st)
                {{ $st['layer'] }}: {{ number_format($st['plots']) }} plot{{ $st['plots'] === 1 ? '' : 's' }} so far{{ $st['last'] !== null ? ' · last Plot ID ' . $st['last'] : '' }} · next Plot ID <strong>{{ $st['next'] }}</strong>.@if(! $loop->last)<br>@endif
            @endforeach
        </div>
    </form>
</div>
@endif
{{-- Private Beacon Prefix (user, 2026-12-02): Manual Assign Beacon Prefix, as Land FC's missing serial numbers. The single
     letters left out of the list given to us (F, J, L ...) are offered by hand; a typed prefix is checked for duplicates
     too. The same pop-up is "Assign beacon prefix…" on the Companies row menu (MLPP-SG Registrations). SG / DSG only. --}}
@php
    $paUser = auth()->user();
    $paCan = $paUser && ($paUser->canDo(\App\Services\Survey\SurveyorPortalNotifier::SG_ROLE, 'view') || $paUser->canDo('Survey - DSG', 'view'));
    $paCompanies = $paCan && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_companies', 'status')
        ? \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('survey_companies')->where('status', 'approved')
            ->orderByRaw("CASE WHEN beacon_letters IS NULL OR LTRIM(RTRIM(beacon_letters)) = '' THEN 1 ELSE 0 END")
            ->orderByRaw('LEN(beacon_letters)')->orderBy('beacon_letters')->orderBy('name')->get(['id', 'name', 'beacon_letters', 'is_active'])
        : collect();
    $paReg = app(\App\Services\Survey\SurveyCompanyRegistry::class);
    $paIssued = $paCan ? $paReg->issuedByPrefix($paCompanies->pluck('beacon_letters')->all()) : [];
    $paMissingList = $paCan ? $paReg->missingLetters() : [];
@endphp
@if($paCan)
<div class="iw-card mb-5" x-data="{ menu: null, top: 0, left: 0 }" @keydown.escape.window="menu = null">
    <div class="iw-card-head" style="align-items:center">
        <div>
            <div class="iw-card-title"><span class="iw-icon-tile red"><i data-lucide="map-pin" class="h-5 w-5"></i></span> Private Beacon Prefix</div>
            <div class="iw-card-sub">Each approved company's prefix for its Private beacons. New companies get the next two-letter prefix (AA, AB …) when approved; the missing single letters are given only here, by hand.</div>
        </div>
        <button type="button" class="iw-btn iw-btn-primary iw-btn-sm" onclick="svPrefixAssign()"><i data-lucide="pencil-line" class="h-4 w-4"></i> Manual Assign Beacon Prefix</button>
    </div>
    <div style="padding:0 22px 12px" class="ce-muted">
        Missing prefixes (no company, issued beacon, pool or Beacon Prefix row holds them):
        @forelse($paMissingList as $l)<span class="ce-pill" style="font-family:ui-monospace,Consolas,monospace;font-weight:700">{{ $l }}</span> @empty <strong>none</strong> @endforelse
    </div>
    <div style="overflow-x:auto">
        <table class="ce-table">
            <thead><tr><th style="width:50px">S/N</th><th>Prefix</th><th>Company</th><th>Beacons issued</th><th>Status</th><th style="width:50px"></th></tr></thead>
            <tbody>
                @forelse($paCompanies as $c)
                    @php $paL = mb_strtoupper(trim((string) $c->beacon_letters)); @endphp
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td style="font-family:ui-monospace,Consolas,monospace;font-weight:700">{{ $paL !== '' ? $paL : '—' }}</td>
                        <td>{{ $c->name }}</td>
                        <td>{{ number_format($paIssued[$paL] ?? 0) }}</td>
                        <td>@if((int) $c->is_active === 1)<span class="ce-pill green">Active</span>@else<span class="ce-pill">Suspended</span>@endif</td>
                        <td class="text-right">
                            <button type="button" class="iw-btn iw-btn-light iw-btn-sm" aria-label="Actions" aria-haspopup="menu"
                                @click.stop="const r = $el.getBoundingClientRect(); top = r.bottom + 4; left = Math.max(8, r.right - 224); menu = menu === {{ (int) $c->id }} ? null : {{ (int) $c->id }}">
                                <i data-lucide="more-vertical" class="h-4 w-4"></i>
                            </button>
                            <div x-show="menu === {{ (int) $c->id }}" x-cloak @click.outside="menu = null" @scroll.window="menu = null" :style="'position:fixed;z-index:60;width:224px;top:' + top + 'px;left:' + left + 'px'"
                                class="rounded-lg border border-gray-200 bg-white shadow-lg py-1 text-left">
                                <button type="button" class="w-full flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50"
                                    @click="menu = null; svPrefixAssign({ id: {{ (int) $c->id }}, name: @js($c->name), letters: @js($paL) })"><i data-lucide="map-pin" class="h-4 w-4 text-gray-500"></i> Assign beacon prefix…</button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="ce-muted text-center" style="padding:20px">No approved companies yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@include('survey_module.beacon_requests._prefix_assign', ['paCompanies' => $paCompanies])
@endif
<div class="grid gap-5" style="grid-template-columns:repeat(auto-fit,minmax(520px,1fr))"
    x-data="{ editing: null, menu: null, menuTop: 0, menuLeft: 0,
        openMenu(id, el) { const r = el.getBoundingClientRect(); this.menuTop = r.bottom + 4; this.menuLeft = Math.max(8, r.right - 210); this.menu = this.menu === id ? null : id; } }"
    @keydown.escape.window="editing = null; menu = null" @scroll.window="menu = null" @resize.window="menu = null">

    @foreach($cards as $list => $card)
        <div class="iw-card">
            <div class="iw-card-head" style="align-items:center">
                <div>
                    <div class="iw-card-title"><span class="iw-icon-tile {{ $card['tone'] }}"><i data-lucide="{{ $card['icon'] }}" class="h-5 w-5"></i></span> {{ $card['title'] }}</div>
                    <div class="iw-card-sub">{{ $card['sub'] }}</div>
                </div>
                <button type="button" class="iw-btn iw-btn-primary iw-btn-sm" @click="editing = '{{ $list }}:new'"><i data-lucide="plus" class="h-4 w-4"></i> Add</button>
            </div>
            <div class="overflow-x-auto">
                <table class="ce-table">
                    <thead><tr><th style="width:50px">S/N</th>@foreach($card['cols'] as $c)<th>{{ $c }}</th>@endforeach<th style="width:50px"></th></tr></thead>
                    <tbody>
                        @forelse($card['rows'] as $row)
                            <tr>
                                <td class="ce-muted">{{ $loop->iteration }}</td>
                                @switch($list)
                                    @case('ratios')
                                        <td class="font-medium text-gray-900">{{ $row->label }}</td>
                                        <td>{{ $row->farmer_pct }}%</td>
                                        <td>{{ $row->govt_pct }}%</td>
                                        <td>@if($row->is_default)<span class="ce-pill blue">General</span>@endif</td>
                                        @break
                                    @case('classmarks')
                                        <td>{{ $fmtFrac($row->from_fraction) }}</td>
                                        <td>{{ $fmtFrac($row->to_fraction) }}</td>
                                        <td class="font-medium text-gray-900">{{ SS::CLASSMARK_PLOTS[rtrim(rtrim(number_format((float) $row->plots, 2, '.', ''), '0'), '.')] ?? $row->plots }}</td>
                                        @break
                                    @case('land-rates')
                                        <td class="font-medium text-gray-900">{{ $row->name }}</td>
                                        <td>₦{{ number_format((float) $row->rate, 2) }}</td>
                                        <td>{{ Settings::LAND_UNITS[$row->unit] ?? $row->unit }}</td>
                                        <td>@if($row->is_default)<span class="ce-pill blue">Default</span>@endif</td>
                                        @break
                                    @case('beacon-prefixes')
                                        <td class="font-medium text-gray-900" style="font-family:monospace">{{ $row->prefix }}</td>
                                        <td>{{ ($row->beacon_type ?? null) ?: 'Both' }}</td>
                                        <td>{{ $row->description ?: '—' }}</td>
                                        @break
                                    @case('survey-types')
                                        <td class="font-medium text-gray-900">{{ $row->name }}</td>
                                        @break
                                    @case('plot-colours')
                                        <td>{{ $row->sort_order }}</td>
                                        <td class="font-medium text-gray-900">{{ $row->name }}</td>
                                        <td><span class="ce-muted">{{ $row->match === 'contains' ? 'contains' : 'starts with' }}</span> <span style="font-family:monospace">{{ implode(', ', $row->pattern_list) }}</span></td>
                                        <td><span style="display:inline-flex;align-items:center;gap:6px"><i style="width:14px;height:14px;border-radius:3px;display:inline-block;background:{{ $row->colour }}"></i><span style="font-family:monospace">{{ $row->colour }}</span></span></td>
                                        @break
                                @endswitch
                                <td>@if($row->is_active)<span class="ce-pill green">Active</span>@else<span class="ce-pill">Off</span>@endif</td>
                                <td class="text-right">
                                    <button type="button" class="iw-btn iw-btn-light iw-btn-sm" aria-label="Actions" aria-haspopup="menu"
                                        @click.stop="openMenu('{{ $list }}:{{ $row->id }}', $el)">
                                        <i data-lucide="more-vertical" class="h-4 w-4"></i>
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($card['cols']) + 2 }}" class="ce-muted text-center" style="padding:20px">Nothing yet. Use Add.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach

    {{-- Row menus, fixed-positioned so the tables' overflow cannot clip them. --}}
    @foreach($cards as $list => $card)
        @foreach($card['rows'] as $row)
            <div x-show="menu === '{{ $list }}:{{ $row->id }}'" x-cloak role="menu" @click.outside="menu = null"
                :style="'position:fixed;z-index:60;top:' + menuTop + 'px;left:' + menuLeft + 'px;width:210px'"
                class="bg-white border border-gray-200 rounded-lg shadow-lg py-1 text-sm">
                <button type="button" role="menuitem" class="w-full flex items-center gap-2 px-3 py-2 text-left hover:bg-gray-50" @click="menu = null; editing = '{{ $list }}:{{ $row->id }}'">
                    <i data-lucide="pencil" class="h-4 w-4 text-gray-500"></i> Edit
                </button>
                @unless(!empty($row->is_default))
                    <form method="POST" action="{{ route('configurable-entries.survey.toggle', [$list, $row->id]) }}">
                        @csrf
                        <button role="menuitem" class="w-full flex items-center gap-2 px-3 py-2 text-left hover:bg-gray-50" @click="menu = null">
                            @if($row->is_active)<i data-lucide="toggle-left" class="h-4 w-4 text-gray-500"></i> Switch off
                            @else<i data-lucide="toggle-right" class="h-4 w-4 text-green-600"></i> Switch on @endif
                        </button>
                    </form>
                    <form method="POST" action="{{ route('configurable-entries.survey.delete', [$list, $row->id]) }}" onsubmit="return confirm('Delete this entry? It will no longer be offered anywhere.')">
                        @csrf
                        <button role="menuitem" class="w-full flex items-center gap-2 px-3 py-2 text-left text-red-700 hover:bg-red-50" @click="menu = null">
                            <i data-lucide="trash-2" class="h-4 w-4"></i> Delete
                        </button>
                    </form>
                @else
                    <div class="flex items-center gap-2 px-3 py-2 text-gray-400 cursor-not-allowed" title="Make another entry the default first">
                        <i data-lucide="lock" class="h-4 w-4"></i> Default: stays on
                    </div>
                @endunless
            </div>
        @endforeach
    @endforeach

    {{-- Add / edit forms, one per row plus one blank per list. --}}
    @foreach($cards as $list => $card)
        @foreach($card['rows']->concat([null]) as $row)
            @php $key = $list . ':' . ($row ? $row->id : 'new'); @endphp
            <div class="iwr-backdrop" x-show="editing === '{{ $key }}'" x-cloak x-transition.opacity @click.self="editing = null">
                <form method="POST" action="{{ $row ? route('configurable-entries.survey.update', [$list, $row->id]) : route('configurable-entries.survey.store', $list) }}" class="iwr-modal tone-{{ $card['tone'] }}">
                    @csrf
                    <div class="iwr-head"><span class="iw-icon-tile {{ $card['tone'] }}"><i data-lucide="{{ $card['icon'] }}" class="h-5 w-5"></i></span><div class="flex-1"><div class="iwt-now-label">Survey · {{ $card['title'] }}</div><div class="iwr-title">{{ $row ? 'Edit' : 'Add' }}</div></div><button type="button" class="iwr-close" @click="editing = null">✕</button></div>
                    <div class="iwr-body space-y-4">
                        @switch($list)
                            @case('ratios')
                                <div class="iw-field" x-data="{ f: {{ (int) ($row->farmer_pct ?? 50) }} }">
                                    <label class="iw-label">Farmer's share (%) <span class="req">*</span></label>
                                    <input type="number" name="farmer_pct" min="1" max="99" required class="iw-input" x-model.number="f">
                                    <p class="ce-muted mt-1">Government takes the rest: <strong x-text="(100 - (f || 0)) + '%'"></strong>. The ratio reads <strong x-text="(f || 0) + ':' + (100 - (f || 0))"></strong>.</p>
                                </div>
                                <label class="flex items-center gap-3 text-sm"><input type="hidden" name="is_default" value="0"><span class="ce-switch"><input type="checkbox" name="is_default" value="1" @checked($row?->is_default)><span></span></span> The general ratio (used when a project picks none)</label>
                                @break
                            @case('classmarks')
                                <div class="iw-grid" style="gap:12px">
                                    <div class="iw-field"><label class="iw-label">Part plot from <span class="req">*</span></label><input type="number" step="0.01" min="0" max="1" name="from_fraction" value="{{ $row ? number_format((float) $row->from_fraction, 2) : '' }}" required class="iw-input" placeholder="e.g. 0.10"></div>
                                    <div class="iw-field"><label class="iw-label">to <span class="req">*</span></label><input type="number" step="0.01" min="0" max="1" name="to_fraction" value="{{ $row ? number_format((float) $row->to_fraction, 2) : '' }}" required class="iw-input" placeholder="e.g. 0.24"></div>
                                </div>
                                <div class="iw-field"><label class="iw-label">Gives <span class="req">*</span></label>
                                    <select name="plots" required class="iw-input">
                                        @foreach(SS::CLASSMARK_PLOTS as $v => $label)
                                            <option value="{{ $v }}" @selected($row && abs((float) $row->plots - (float) $v) < 0.001)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <p class="ce-muted">The part plot is the decimal after the whole plots, read to two places: 1.49 has .49. Ranges may not overlap.</p>
                                @break
                            @case('land-rates')
                                <div class="iw-field"><label class="iw-label">Name <span class="req">*</span></label><input type="text" name="name" value="{{ $row?->name }}" maxlength="100" required class="iw-input" placeholder="e.g. Farmland"></div>
                                <div class="iw-grid" style="gap:12px">
                                    <div class="iw-field"><label class="iw-label">Rate (₦) <span class="req">*</span></label><input type="number" step="0.01" min="0.01" name="rate" value="{{ $row ? (float) $row->rate : '' }}" required class="iw-input" placeholder="e.g. 1000000"></div>
                                    <div class="iw-field"><label class="iw-label">Unit <span class="req">*</span></label>
                                        <select name="unit" required class="iw-input">
                                            @foreach(Settings::LAND_UNITS as $v => $label)<option value="{{ $v }}" @selected(($row->unit ?? 'hectare') === $v)>{{ $label }}</option>@endforeach
                                        </select>
                                    </div>
                                </div>
                                <label class="flex items-center gap-3 text-sm"><input type="hidden" name="is_default" value="0"><span class="ce-switch"><input type="checkbox" name="is_default" value="1" @checked($row?->is_default)><span></span></span> Fill new land lines with this rate</label>
                                @break
                            @case('beacon-prefixes')
                                <div class="iw-field"><label class="iw-label">Prefix <span class="req">*</span></label><input type="text" name="prefix" value="{{ $row?->prefix }}" maxlength="20" required class="iw-input" style="text-transform:uppercase" placeholder="e.g. PBB"></div>
                                <div class="iw-field"><label class="iw-label">Beacon Type</label>
                                    <select name="beacon_type" class="iw-input">
                                        <option value="">Both (Public and Private)</option>
                                        @foreach (\App\Models\Survey\SurveyBeaconRegister::LAYOUT_TYPES as $btKey => $btLabel)
                                            <option value="{{ $btKey }}" @selected(($row?->beacon_type ?? null) === $btKey)>{{ $btLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="iw-field"><label class="iw-label">Description</label><input type="text" name="description" value="{{ $row?->description }}" maxlength="255" class="iw-input" placeholder="Optional"></div>
                                @break
                            @case('survey-types')
                                <div class="iw-field"><label class="iw-label">Survey Type <span class="req">*</span></label><input type="text" name="name" value="{{ $row?->name }}" maxlength="100" required class="iw-input"></div>
                                @break
                            @case('plot-colours')
                                <div class="iw-field"><label class="iw-label">Application Type <span class="req">*</span></label><input type="text" name="name" value="{{ $row?->name }}" maxlength="100" required class="iw-input" placeholder="e.g. Conversion"></div>
                                <div class="iw-grid" style="gap:12px">
                                    <div class="iw-field"><label class="iw-label">File number <span class="req">*</span></label>
                                        <select name="match" required class="iw-input">
                                            <option value="starts" @selected(($row->match ?? 'starts') === 'starts')>starts with</option>
                                            <option value="contains" @selected(($row->match ?? '') === 'contains')>contains</option>
                                        </select>
                                    </div>
                                    <div class="iw-field"><label class="iw-label">Part(s) <span class="req">*</span></label><input type="text" name="patterns" value="{{ $row ? implode(', ', $row->pattern_list) : '' }}" maxlength="255" required class="iw-input" style="text-transform:uppercase" placeholder="e.g. RES-, COM-"></div>
                                </div>
                                <div class="iw-grid" style="gap:12px">
                                    <div class="iw-field"><label class="iw-label">Colour <span class="req">*</span></label><input type="color" name="colour" value="{{ $row->colour ?? '#2563eb' }}" required class="iw-input" style="height:42px;padding:4px"></div>
                                    <div class="iw-field"><label class="iw-label">Order <span class="req">*</span></label><input type="number" name="sort_order" min="1" max="9999" value="{{ $row->sort_order ?? (($card['rows']->max('sort_order') ?? 0) + 10) }}" required class="iw-input"></div>
                                </div>
                                <p class="ce-muted">Separate several parts with commas. Lower numbers are tried first: put a rule that "contains" (like -RC- for Recertification) before the ones it overlaps (CON-).</p>
                                @break
                        @endswitch
                    </div>
                    <div class="iwr-foot"><span class="ce-muted"></span><div class="flex gap-2"><button type="button" class="iw-btn iw-btn-light iw-btn-sm" @click="editing = null">Cancel</button><button class="iw-btn iw-btn-success iw-btn-sm">Save</button></div></div>
                </form>
            </div>
        @endforeach
    @endforeach
</div>
@endunless
