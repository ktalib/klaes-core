{{-- Survey Department overview (user, 2026-11-20): the whole department, not only Compensation. What is waiting
     first, then one card per area (Beacons, KN-MLPP-SG Portal, Survey Plans, Survey Jobs, Registers and Layouts,
     Compensation), then the latest activity. Every figure is a live count (DashboardController::index). --}}
@include('survey_module.partials._flash')

@php
    $br = fn (array $q = []) => route('survey-module.workflow.beacon-register.index', $q);
    $cr = fn (array $q = []) => route('survey-module.workflow.coordinate-register.index', $q);
    $areas = [
        ['Beacons', 'fa-map-pin', 'blue', route('survey-module.beacon-requests.index', ['from' => 'sgdsg']), [
            ['Requests waiting to be issued', $beacons['waiting'], route('survey-module.beacon-requests.index', ['from' => 'sgdsg'])],
            ['Issued, awaiting acceptance', $beacons['issued'], route('survey-module.beacon-requests.index', ['from' => 'sgdsg', 'state' => 'issued'])],
            ['Accepted by the surveyor', $beacons['accepted'], route('survey-module.beacon-requests.index', ['from' => 'sgdsg', 'state' => 'issued'])],
            ['Public beacons issued', $beacons['public'], $br(['layout' => 'Government'])],
            ['Private beacons issued', $beacons['private'], $br(['layout' => 'Private'])],
            ['Pending (not used yet)', $beacons['pending'], $cr(['state' => 'issued'])],
            ['Used (with coordinates)', $beacons['used'], $cr(['state' => 'used'])],
        ]],
        ['KN-MLPP-SG Portal', 'fa-globe-africa', 'teal', route('survey-module.beacon-requests.index', ['tab' => 'registrations']), [
            ['Registrations awaiting approval', $portal['registrations'], route('survey-module.beacon-requests.index', ['tab' => 'registrations'])],
            ['Active surveyors', $portal['surveyors'], route('survey-module.beacon-requests.index', ['tab' => 'registrations'])],
            ['Active companies', $portal['companies'], route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies'])],
            ['Uploaded survey plans', $portal['plans'], route('survey-module.survey-plans.portal')],
            ['Map requests open', $portal['map_open'], route('survey-module.beacon-requests.index', ['tab' => 'maps'])],
        ]],
        ['Survey Plans', 'fa-file-signature', 'violet', route('survey-module.survey-plans.index'), [
            ['Stage 1 · Uploaded, awaiting check', $plans['check'], route('survey-module.survey-plans.index')],
            ['Stage 2 · Checked, awaiting final plan', $plans['final'], route('survey-module.survey-plans.index')],
            ['Stage 3 · Awaiting signature (SG/DSG)', $plans['sign'], route('survey-module.survey-plans.signing')],
            ['Stage 4 · Signed', $plans['signed'], route('survey-module.survey-plans.index')],
            ['All survey plans', $plans['total'], route('survey-module.survey-plans.index')],
        ]],
        ['Survey Jobs', 'fa-briefcase', 'amber', route('survey-module.gkn.its.index'), [
            ['Instruction to Survey · open', $jobs['its_open'], route('survey-module.gkn.its.index')],
            ['Instruction to Survey · completed', $jobs['its_done'], route('survey-module.gkn.its.index')],
            ['Job Book (Private) · open', $jobs['book_open'], route('cadastral-module.survey-jobs.index')],
            ['Job Book (Private) · accepted', $jobs['book_done'], route('cadastral-module.survey-jobs.index')],
            ["Surveyors' reports", $jobs['reports'], route('survey-module.gkn.reports.index')],
        ]],
        ['Registers and Layouts', 'fa-layer-group', 'indigo', $br(), [
            ['Public layout plans', $records['public_layouts'], route('survey-module.records.tp-numbers')],
            ['Private layouts', $records['private_layouts'], route('survey-module.records.private-layouts')],
            ['Control points', $records['control_points'], route('survey-module.workflow.control-points.index')],
            ['Plot showings', $records['showings'], route('survey-module.gkn.plot-showing')],
            ['Ground checks', $records['ground_checks'], route('survey-module.gkn.plot-showing', ['tab' => 'checks'])],
        ]],
        ['Compensation', 'fa-coins', 'green', route('survey-module.compensation.dashboard'), [
            ['Projects', $compensation['projects'], route('survey-module.compensation.dashboard')],
            ['Farmers', $compensation['farmers'], route('survey-module.compensation.dashboard')],
            ['Beneficiaries', $compensation['beneficiaries'], route('survey-module.compensation.dashboard')],
            ['Compensation records', $compensation['records'], route('survey-module.compensation.dashboard')],
            ['Occupancy Permits issued', $compensation['ops_issued'], route('survey-module.compensation.op')],
        ]],
    ];
    $tones = ['blue' => ['#1d4ed8', '#eff6ff'], 'teal' => ['#0f766e', '#f0fdfa'], 'violet' => ['#6d28d9', '#f5f3ff'],
              'amber' => ['#b45309', '#fffbeb'], 'indigo' => ['#4338ca', '#eef2ff'], 'green' => ['#15803d', '#f0fdf4'],
              'rose' => ['#be123c', '#fff1f2']];
    $workloads = [
        ['Beacon requests', 'fa-map-pin', $actions['beacons'], route('survey-module.beacon-requests.index', ['from' => 'sgdsg']), 'blue'],
        ['Portal approvals', 'fa-user-check', $actions['registrations'], route('survey-module.beacon-requests.index', ['tab' => 'registrations']), 'teal'],
        ['Plans to check', 'fa-search-location', $actions['check'], route('survey-module.survey-plans.index'), 'violet'],
        ['Plans to sign', 'fa-signature', $actions['sign'], route('survey-module.survey-plans.signing'), 'rose'],
        ['Map requests', 'fa-map', $actions['maps'], route('survey-module.beacon-requests.index', ['tab' => 'maps']), 'indigo'],
        ['Survey jobs', 'fa-briefcase', $actions['jobs'], route('survey-module.gkn.its.index'), 'amber'],
    ];
    $workloadMax = max(1, max(array_column($workloads, 2)));
@endphp

<section class="sd-dashboard-intro">
    <div>
        <span class="sd-dashboard-eyebrow"><i class="fas fa-compass"></i> Survey Department</span>
        <h2>Operational overview</h2>
        <p>Live workload, key records and recent activity across Survey.</p>
    </div>
    <a class="sd-dashboard-action" href="{{ route('survey-module.compensation.op') }}">
        <i class="fas fa-project-diagram"></i> View OP workflow
    </a>
</section>

<h3 class="sd-heading"><i class="fas fa-inbox"></i> Waiting for action</h3>
<div class="kpi-grid sd-action-grid">
    @foreach ([
        ['fa-map-pin',          'Beacon requests to issue',      $actions['beacons'],       route('survey-module.beacon-requests.index', ['from' => 'sgdsg']), 'blue'],
        ['fa-user-check',       'Portal registrations to approve', $actions['registrations'], route('survey-module.beacon-requests.index', ['tab' => 'registrations']), 'teal'],
        ['fa-search-location',  'Survey plans to check',         $actions['check'],         route('survey-module.survey-plans.index'), 'violet'],
        ['fa-signature',        'Survey plans to sign',          $actions['sign'],          route('survey-module.survey-plans.signing'), 'rose'],
        ['fa-map',              'Map requests open',             $actions['maps'],          route('survey-module.beacon-requests.index', ['tab' => 'maps']), 'indigo'],
        ['fa-briefcase',        'Survey jobs open',              $actions['jobs'],          route('survey-module.gkn.its.index'), 'amber'],
    ] as [$icon, $label, $value, $href, $tone])
        <a class="kpi-card sd-kpi" href="{{ $href }}" style="--sd-c:{{ $tones[$tone][0] }};--sd-bg:{{ $tones[$tone][1] }};">
            <i class="fas {{ $icon }} kpi-icon"></i>
            <div class="kpi-label">{{ $label }}</div>
            <div class="kpi-value">{{ number_format($value) }}</div>
        </a>
    @endforeach
</div>

<div class="sd-areas" aria-label="Survey work areas">
    @foreach ($areas as [$title, $icon, $tone, $href, $rows])
        <div class="dash-card sd-area" style="--sd-c:{{ $tones[$tone][0] }};--sd-bg:{{ $tones[$tone][1] }};">
            <div class="card-header">
                <h3><span class="sd-area-icon"><i class="fas {{ $icon }}"></i></span>{{ $title }}</h3>
                <a href="{{ $href }}">Open &rarr;</a>
            </div>
            <div class="sd-rows">
                @foreach ($rows as [$label, $value, $rowHref])
                    <a class="sd-row" href="{{ $rowHref }}"><span>{{ $label }}</span><strong>{{ number_format($value) }}</strong></a>
                @endforeach
            </div>
        </div>
    @endforeach
</div>

<div class="sd-dashboard-panels">
    <section class="dash-card sd-panel sd-workload-panel">
        <div class="card-header">
            <div>
                <span class="sd-panel-eyebrow">Live queues</span>
                <h3><i class="fas fa-chart-bar"></i> Work waiting across Survey</h3>
            </div>
            <span class="sd-live-indicator">Live counts</span>
        </div>
        <p class="sd-panel-description">Compare current items waiting for the next action.</p>
        <div class="sd-workload-chart" role="list" aria-label="Survey workload counts">
            @foreach ($workloads as [$label, $icon, $value, $href, $tone])
                <a class="sd-workload-row" href="{{ $href }}" role="listitem" style="--sd-c:{{ $tones[$tone][0] }};">
                    <span class="sd-workload-label"><i class="fas {{ $icon }}"></i>{{ $label }}</span>
                    <span class="sd-workload-track" role="meter" aria-label="{{ $label }}" aria-valuemin="0" aria-valuemax="{{ $workloadMax }}" aria-valuenow="{{ $value }}">
                        <span class="sd-workload-fill" style="width:{{ ($value / $workloadMax) * 100 }}%;"></span>
                    </span>
                    <strong>{{ number_format($value) }}</strong>
                </a>
            @endforeach
        </div>
        <p class="sd-chart-footnote"><i class="fas fa-info-circle"></i> Bar lengths compare the current counts; each opens its queue.</p>
    </section>

    <section class="dash-card sd-panel sd-activity-panel">
        <div class="card-header">
            <div>
                <span class="sd-panel-eyebrow">Across the module</span>
                <h3><i class="fas fa-bolt"></i> Recent activity</h3>
            </div>
        </div>
        <div class="activity-feed">
            @forelse ($activities as $a)
                <div class="activity-item">
                    <div class="activity-icon">
                        <i class="fas {{ $a['icon'] }}" @if ($a['colour']) style="color:{{ $a['colour'] }};" @endif></i>
                    </div>
                    <div class="activity-content">
                        <div class="text">{!! $a['text'] !!}</div>
                        <div class="time">{{ $a['when'] ? $a['when']->diffForHumans() : '—' }}</div>
                    </div>
                </div>
            @empty
                <div class="sd-panel-empty">
                    <span><i class="fas fa-inbox"></i></span>
                    <strong>No recent activity</strong>
                    <p>New Survey records will appear here.</p>
                </div>
            @endforelse
        </div>
    </section>
</div>

<style>
    .survey-proto .sd-dashboard-intro { display:flex; align-items:flex-end; justify-content:space-between; gap:20px; margin-bottom:22px; }
    .survey-proto .sd-dashboard-intro h2 { margin:4px 0 3px; color:var(--gray-900); font-size:24px; font-weight:700; }
    .survey-proto .sd-dashboard-intro p, .survey-proto .sd-panel-description { margin:0; color:var(--gray-500); font-size:13px; }
    .survey-proto .sd-dashboard-eyebrow, .survey-proto .sd-panel-eyebrow { color:var(--gray-500); font-size:10px; font-weight:700; letter-spacing:.09em; text-transform:uppercase; }
    .survey-proto .sd-dashboard-eyebrow i { margin-right:5px; color:var(--primary); }
    .survey-proto .sd-dashboard-action { display:inline-flex; align-items:center; gap:8px; padding:10px 14px; border:1px solid var(--gray-200); border-radius:9px; background:#fff; color:var(--gray-700); font-size:12px; font-weight:600; text-decoration:none; white-space:nowrap; }
    .survey-proto .sd-dashboard-action:hover { border-color:var(--primary); color:var(--primary); }
    .survey-proto .sd-heading { margin:0 0 10px; font-size:14px; font-weight:700; color:var(--gray-700, #374151); display:flex; align-items:center; gap:8px; }
    .survey-proto .sd-heading i { color:var(--primary, #1d4ed8); }
    .survey-proto .sd-action-grid { grid-template-columns:repeat(6, minmax(0, 1fr)); gap:12px; margin-bottom:18px; }
    .survey-proto a.sd-kpi { min-width:0; padding:16px; text-decoration:none; color:inherit; background:var(--sd-bg); border-top:4px solid var(--sd-c); transition:border-color .15s, box-shadow .15s, transform .15s; }
    .survey-proto a.sd-kpi:hover { border-color:var(--sd-c); box-shadow:0 4px 14px rgba(15,23,42,.08); transform:translateY(-2px); }
    .survey-proto a.sd-kpi .kpi-icon { color:var(--sd-c); opacity:.85; }
    .survey-proto a.sd-kpi .kpi-label { min-height:30px; color:var(--sd-c); font-size:10px; font-weight:700; line-height:1.4; }
    .survey-proto a.sd-kpi .kpi-value { color:var(--sd-c); font-size:25px; }
    .survey-proto .sd-areas { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:14px; margin:0 0 18px; }
    .survey-proto .sd-area { min-width:0; overflow:hidden; border-top:4px solid var(--sd-c); }
    .survey-proto .sd-area .card-header { background:var(--sd-bg); margin:-20px -24px 8px; padding:12px 18px; }
    .survey-proto .sd-area .card-header h3 { display:flex; align-items:center; gap:9px; color:var(--sd-c); font-size:13px; }
    .survey-proto .sd-area .sd-area-icon { display:inline-flex; align-items:center; justify-content:center; width:30px; height:30px; border-radius:8px; background:#fff; color:var(--sd-c); font-size:14px; }
    .survey-proto .sd-area .card-header a { color:var(--sd-c); font-size:11px; }
    .survey-proto .sd-rows { display:grid; }
    .survey-proto .sd-row { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:8px 4px; border-bottom:1px solid var(--gray-100, #f3f4f6); color:var(--gray-700, #374151); font-size:11px; line-height:1.4; text-decoration:none; }
    .survey-proto .sd-row:last-child { border-bottom:0; }
    .survey-proto .sd-row:hover { background:var(--sd-bg); }
    .survey-proto .sd-row strong { flex:none; color:var(--gray-900, #111827); font-size:13px; }
    .survey-proto .sd-dashboard-panels { display:grid; grid-template-columns:1.15fr 1fr; align-items:stretch; gap:14px; margin-bottom:24px; }
    .survey-proto .sd-panel { min-width:0; padding:18px; }
    .survey-proto .sd-panel .card-header { align-items:flex-start; margin-bottom:8px; }
    .survey-proto .sd-panel .card-header h3 { margin:3px 0 0; color:var(--gray-900); font-size:14px; }
    .survey-proto .sd-panel .card-header h3 i { margin-right:6px; color:var(--primary); }
    .survey-proto .sd-live-indicator { display:inline-flex; align-items:center; gap:5px; color:#15803d; font-size:10px; font-weight:600; white-space:nowrap; }
    .survey-proto .sd-live-indicator:before { width:6px; height:6px; border-radius:50%; background:#22c55e; content:""; }
    .survey-proto .sd-panel-description { margin:0 0 16px; font-size:11px; }
    .survey-proto .sd-workload-chart { display:flex; flex-direction:column; gap:13px; margin-top:16px; }
    .survey-proto .sd-workload-row { display:grid; grid-template-columns:minmax(105px, 1.1fr) minmax(45px, 1fr) 38px; align-items:center; gap:9px; color:var(--gray-700); text-decoration:none; }
    .survey-proto .sd-workload-label { overflow:hidden; color:var(--gray-600); font-size:11px; text-overflow:ellipsis; white-space:nowrap; }
    .survey-proto .sd-workload-label i { width:17px; color:var(--sd-c); }
    .survey-proto .sd-workload-track { display:block; overflow:hidden; height:8px; border-radius:8px; background:var(--gray-100); }
    .survey-proto .sd-workload-fill { display:block; min-width:2px; height:100%; border-radius:inherit; background:var(--sd-c); }
    .survey-proto .sd-workload-row strong { color:var(--gray-900); font-size:11px; text-align:right; }
    .survey-proto .sd-workload-row:hover .sd-workload-label, .survey-proto .sd-workload-row:hover strong { color:var(--sd-c); }
    .survey-proto .sd-chart-footnote { margin:16px 0 0; padding-top:9px; border-top:1px solid var(--gray-100); color:var(--gray-500); font-size:10px; }
    .survey-proto .sd-chart-footnote i { margin-right:4px; }
    .survey-proto .sd-activity-panel .activity-feed { gap:10px; }
    .survey-proto .sd-activity-panel .activity-item { gap:8px; padding-bottom:10px; }
    .survey-proto .sd-activity-panel .activity-item .activity-icon { width:28px; height:28px; font-size:11px; }
    .survey-proto .sd-activity-panel .activity-item .activity-content .text { font-size:11px; line-height:1.45; }
    .survey-proto .sd-activity-panel .activity-item .activity-content .time { font-size:9px; }
    .survey-proto .sd-panel-empty { display:flex; min-height:180px; flex-direction:column; align-items:center; justify-content:center; gap:7px; color:var(--gray-500); font-size:11px; text-align:center; }
    .survey-proto .sd-panel-empty > span { display:grid; width:38px; height:38px; place-items:center; border-radius:50%; background:var(--gray-100); color:var(--primary); font-size:15px; }
    .survey-proto .sd-panel-empty strong { color:var(--gray-700); font-size:12px; }
    .survey-proto .sd-panel-empty p { margin:0; }
    @media (max-width: 1200px) { .survey-proto .sd-action-grid { grid-template-columns:repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 900px) { .survey-proto .sd-areas { grid-template-columns:repeat(2, minmax(0, 1fr)); } .survey-proto .sd-dashboard-panels { grid-template-columns:1fr; } }
    @media (max-width: 600px) {
        .survey-proto .sd-dashboard-intro { align-items:flex-start; flex-direction:column; }
        .survey-proto .sd-action-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); }
        .survey-proto .sd-areas { grid-template-columns:1fr; }
        .survey-proto .sd-workload-row { grid-template-columns:minmax(100px, 1fr) minmax(50px, 1fr) 32px; }
    }
</style>
