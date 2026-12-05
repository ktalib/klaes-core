@extends('survey_module.layouts.klaes')

@section('page-title', (['registrations' => 'Registrations', 'maps' => 'Map Requests'][$tab] ?? 'Beacon Requests') . ' — KLAES')

@php
  // Items of KSSGOF Admin on the sidebar (user, 2026-11-06), no tabs here.
  $PageTitle = ['registrations' => 'Registrations', 'maps' => 'Map Requests'][$tab] ?? 'Beacon Requests';
  $PageDescription = [
      'registrations' => 'Surveyor registrations waiting for the Surveyor General.',
      'maps' => 'Maps surveyors asked for on the portal. The Production Unit works them.',
  ][$tab] ?? 'Beacon requests for the Surveyor General, from the portal and from Cadastral I to S.';
@endphp

@section('survey-content')
@php
    $item = 'flex items-center gap-2 w-full px-3 py-2 text-sm text-left text-gray-700 hover:bg-gray-50';
    $tabUrl = fn ($t) => route('survey-module.beacon-requests.index', $t === 'requests' ? [] : ['tab' => $t]);
    $registrationUrl = fn ($t) => route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => $t]);
    $badge = fn ($s) => match (strtolower((string) $s)) {
        'submitted', 'pending' => 'pending',
        'issued', 'active', 'approved' => 'review',
        'accepted'             => 'completed',
        default                => 'cancelled',
    };
    $filtered = request()->hasAny(['q', 'status']);
@endphp

@include('survey_module.partials._flash')

<div class="kpi-grid">
    @if ($tab === 'maps')
        <div class="kpi-card"><div class="kpi-label">Waiting (Pending)</div><div class="kpi-value">{{ number_format((int) ($mapCounts['pending'] ?? 0)) }}</div></div>
        <div class="kpi-card"><div class="kpi-label">In Production</div><div class="kpi-value">{{ number_format((int) ($mapCounts['in_progress'] ?? 0)) }}</div></div>
        <div class="kpi-card"><div class="kpi-label">Fulfilled</div><div class="kpi-value">{{ number_format((int) ($mapCounts['fulfilled'] ?? 0)) }}</div></div>
        <div class="kpi-card"><div class="kpi-label">Rejected</div><div class="kpi-value">{{ number_format((int) ($mapCounts['rejected'] ?? 0)) }}</div></div>
    @else
    <div class="kpi-card"><div class="kpi-label">Requests Waiting</div><div class="kpi-value">{{ number_format($stats['waiting']) }}</div></div>
    <div class="kpi-card"><div class="kpi-label">Issued, Not Yet Accepted</div><div class="kpi-value">{{ number_format($stats['issued']) }}</div></div>
    <div class="kpi-card"><div class="kpi-label">Accepted</div><div class="kpi-value">{{ number_format($stats['accepted']) }}</div></div>
    <div class="kpi-card"><div class="kpi-label">Registrations Waiting</div><div class="kpi-value">{{ number_format($stats['pending']) }}</div></div>
    @endif
</div>

@if ($tab === 'registrations')
<nav class="flex flex-wrap gap-2 mb-4" aria-label="Registration categories">
    <a class="btn {{ $registrationTab === 'companies' ? 'btn-primary' : 'btn-outline' }}"
       href="{{ $registrationUrl('companies') }}" @if ($registrationTab === 'companies') aria-current="page" @endif>
        Company Registrations <span class="ml-1">({{ number_format(($approvalCounts['companies']->awaiting ?? 0) + ($approvalCounts['companies']->decided ?? 0)) }})</span>
    </a>
    <a class="btn {{ $registrationTab === 'surveyors' ? 'btn-primary' : 'btn-outline' }}"
       href="{{ $registrationUrl('surveyors') }}" @if ($registrationTab === 'surveyors') aria-current="page" @endif>
        Surveyor Registrations <span class="ml-1">({{ number_format(($approvalCounts['surveyors']->awaiting ?? 0) + ($approvalCounts['surveyors']->decided ?? 0)) }})</span>
    </a>
</nav>
{{-- Awaiting Approval / Approved under Companies and under Surveyors (user, 2026-11-22). --}}
@php
    $apC = $approvalCounts[$registrationTab] ?? null;
    $apTab = 'display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:999px;font-size:13px;font-weight:700;text-decoration:none;border:1.5px solid ';
    $apUrl = fn ($t) => route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => $registrationTab] + ($t === 'approved' ? ['approval' => 'approved'] : []));
@endphp
<div style="display:flex;gap:8px;margin:0 0 12px;">
    <a href="{{ $apUrl('awaiting') }}" style="{{ $apTab }}{{ $approvalTab === 'awaiting' ? '#2563eb;background:#2563eb;color:#fff;' : '#cbd5e1;background:#fff;color:#334155;' }}">Awaiting Approval <span style="opacity:.85;">({{ number_format($apC->awaiting ?? 0) }})</span></a>
    <a href="{{ $apUrl('approved') }}" style="{{ $apTab }}{{ $approvalTab === 'approved' ? '#2563eb;background:#2563eb;color:#fff;' : '#cbd5e1;background:#fff;color:#334155;' }}">Approved <span style="opacity:.85;">({{ number_format($apC->decided ?? 0) }})</span></a>
</div>
@endif

<div class="page-header">
    <div>
        {{-- Each registration tab adds its own kind in a pop-up form here, not on the portal (user, 2026-11-10). --}}
    </div>
    {{-- Add sits on the right, above Export Records (user, 2026-11-30). The forms come after the button: their script binds it on load. --}}
    <div style="display:flex;flex-direction:column;align-items:flex-end;gap:8px;">
        @if ($tab === 'registrations')
            <button type="button" class="btn btn-primary" data-br-open>
                <i class="fas fa-plus"></i> {{ $registrationTab === 'surveyors' ? 'Add Surveyor' : 'Add Company' }}
            </button>
            @include('survey_module.beacon_requests._add_forms')
            {{-- A row's Edit (user, 2026-11-12): the same form, filled in, opened with ?edit=<id>. --}}
            @if ($brEdit)
                @include('survey_module.beacon_requests._add_forms', ['brMode' => 'edit', 'brEdit' => $brEdit])
            @endif
        @endif
        @include('survey_module.partials._records_export', ['endpoint' => route('survey-module.beacon-requests.export'), 'title' => $tab === 'registrations' ? ($registrationTab === 'companies' ? 'Company Registrations' : 'Surveyor Registrations') : ($tab === 'maps' ? 'KN-MLPP-SG Map Requests' : 'Beacon Requests')])
    </div>
</div>

@if ($tab === 'requests')
    {{-- Not issued / Issued (user, 2026-11-19): an issued request moves to its own tab instead of dropping down the list. --}}
    @php
        $brqState = \App\Http\Controllers\Survey\BeaconRequestController::requestState(request());
        $brqWaiting = \App\Models\Survey\SurveyBeaconRequest::where('status', \App\Models\Survey\SurveyBeaconRequest::SUBMITTED)->count();
        $brqIssued = \App\Models\Survey\SurveyBeaconRequest::where('status', '<>', \App\Models\Survey\SurveyBeaconRequest::SUBMITTED)->count();
        $brqTab = 'display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:999px;font-size:13px;font-weight:700;text-decoration:none;border:1.5px solid ';
    @endphp
    <div style="display:flex;gap:8px;margin:4px 0 12px;">
        <a href="{{ request()->fullUrlWithQuery(['state' => null, 'page' => null]) }}" style="{{ $brqTab }}{{ $brqState === 'waiting' ? '#2563eb;background:#2563eb;color:#fff;' : '#cbd5e1;background:#fff;color:#334155;' }}">Not issued <span style="opacity:.85;">({{ number_format($brqWaiting) }})</span></a>
        <a href="{{ request()->fullUrlWithQuery(['state' => 'issued', 'page' => null]) }}" style="{{ $brqTab }}{{ $brqState === 'issued' ? '#2563eb;background:#2563eb;color:#fff;' : '#cbd5e1;background:#fff;color:#334155;' }}">Issued <span style="opacity:.85;">({{ number_format($brqIssued) }})</span></a>
    </div>
@endif
<form method="GET" class="table-toolbar">
    @if ($tab !== 'requests')<input type="hidden" name="tab" value="{{ $tab }}" />@endif
    @if ($tab === 'registrations')
        <input type="hidden" name="registration_tab" value="{{ $registrationTab }}" />
        @if ($approvalTab === 'approved')<input type="hidden" name="approval" value="approved" />@endif
    @endif
    @if ($tab === 'requests' && request('state') === 'issued')<input type="hidden" name="state" value="issued" />@endif
    <div class="left" style="flex-wrap:wrap;gap:8px;">
        @php $fs = 'padding:8px 14px;border:1.5px solid var(--gray-300);border-radius:var(--radius-sm);font-family:var(--font);font-size:14px;background:#fff;'; @endphp
        <input type="text" name="q" value="{{ request('q') }}" placeholder="Name, company, number…" style="{{ $fs }}width:240px;" />
        @if (! ($tab === 'registrations' && $approvalTab === 'awaiting'))
        <select name="status" style="{{ $fs }}">
            <option value="">All Status</option>
            @foreach ($tab === 'maps' ? \App\Models\Sdi\SdiMapRequest::STATUS_LABELS : ($tab === 'requests' ? ['Submitted', 'Issued', 'Accepted', 'Rejected'] : ['active' => 'Approved', 'rejected' => 'Not approved', 'suspended' => 'Suspended']) as $v => $l)
                @php $val = is_int($v) ? $l : $v; @endphp
                <option value="{{ $val }}" @selected($status === $val)>{{ $l }}</option>
            @endforeach
        </select>
        @endif
        <button class="btn btn-secondary" type="submit"><i class="fas fa-filter"></i> Filter</button>
        @if ($filtered)<a class="btn btn-outline btn-sm" href="{{ $tab === 'registrations' ? $apUrl($approvalTab) : $tabUrl($tab) }}">Clear</a>@endif
    </div>
</form>

@if ($tab === 'maps')
@include('survey_module.beacon_requests._map_requests')
@elseif ($tab === 'requests')
<div class="table-wrapper">
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>S/N</th><th>Request No.</th><th>Date</th><th>From</th><th>Beacon Type</th><th>Request Type</th><th>Amount Paid (₦)</th><th>Payment Date</th><th>Company</th><th>Surveyor's Name</th><th>Job No.</th><th>Job</th>
                    <th>Beacons</th><th>Plot No.</th><th>TP No.</th><th>District</th><th>LGA</th><th>Location</th><th>Status</th><th>Issued Numbers</th><th style="width:48px;"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($requests as $q)
                    <tr>
                        <td>{{ $requests->firstItem() + $loop->index }}</td>
                        <td style="white-space:nowrap;"><strong>{{ $q->request_no }}</strong></td>
                        <td style="white-space:nowrap;">{{ optional($q->created_at)->format('d/m/Y') }}</td>
                        <td style="white-space:nowrap;">{{ $q->source_label }}</td>
                        <td>{{ $q->type_label }}</td>
                        <td>{{ $q->request_type ? ucfirst($q->request_type) : '—' }}</td>
                        <td>{{ $q->amount_paid !== null ? number_format((float) $q->amount_paid, 2) : '—' }}</td>
                        <td style="white-space:nowrap;">{{ optional($q->payment_date)->format('d/m/Y') ?: '—' }}</td>
                        <td>{{ $q->company_name ?: '—' }}</td>
                        <td>{{ $q->surveyor_name }}</td>
                        <td style="white-space:nowrap;font-family:monospace;">{{ $q->job_no ?: '—' }}</td>
                        <td>{{ $q->job_name ?: '—' }}</td>
                        <td>{{ number_format($q->quantity) }}</td>
                        <td>{{ $q->plot_no ?: '—' }}</td>
                        <td style="white-space:nowrap;">{{ $q->tp_no ?: '—' }}</td>
                        <td>{{ $q->district ?: '—' }}</td>
                        <td>{{ $q->lga ? mb_strtoupper($q->lga) : '—' }}</td>
                        <td>{{ $q->location ?: '—' }}</td>
                        <td style="white-space:nowrap;">
                            <span class="status-badge {{ $badge($q->status) }}"><span class="dot"></span>{{ $q->status === 'Rejected' ? 'Not issued' : $q->status }}</span>
                            @if ($q->review_note)<div class="helper-text" style="margin:2px 0 0;white-space:normal;">{{ $q->review_note }}</div>@endif
                        </td>
                        <td>{{ $q->issued_numbers ?: '—' }}</td>
                        <td>
                            <div class="inline-block text-left" x-data="{ open: false, top: 0, left: 0 }" @keydown.escape.window="open = false">
                                <button type="button" x-ref="btn" title="Actions" aria-label="Actions"
                                        @click.stop="const r = $refs.btn.getBoundingClientRect(); top = r.bottom + 4; left = Math.max(8, r.right - 224); open = !open"
                                        class="inline-flex items-center justify-center w-8 h-8 rounded-full text-gray-600 hover:bg-gray-100">
                                    <i data-lucide="more-vertical" class="w-5 h-5"></i>
                                </button>
                                <div x-show="open" x-cloak @click.outside="open = false" @scroll.window="open = false"
                                     :style="'top:' + top + 'px; left:' + left + 'px'"
                                     class="fixed z-50 w-56 rounded-lg border border-gray-200 bg-white shadow-lg py-1">
                                    @if ($q->latitude !== null)
                                        <a href="https://www.google.com/maps?q={{ $q->latitude }},{{ $q->longitude }}" target="_blank" rel="noopener" class="{{ $item }}" @click="open = false"><i data-lucide="map-pin" class="w-4 h-4 text-gray-500"></i> Open in Maps</a>
                                    @endif
                                    @if ($q->payment_evidence_path)
                                        <a href="{{ route('survey-module.beacon-requests.payment-evidence', $q) }}" target="_blank" rel="noopener" class="{{ $item }}" @click="open = false"><i data-lucide="receipt" class="w-4 h-4 text-gray-500"></i> View Payment Evidence</a>
                                    @endif
                                    @if ($q->status === 'Submitted')
                                        <button type="button" class="{{ $item }}" @click="open = false"
                                                data-brq-issue data-url="{{ route('survey-module.beacon-requests.issue', $q) }}" data-preview="{{ route('survey-module.beacon-requests.issue-preview', $q) }}"
                                                data-no="{{ $q->request_no }}" data-qty="{{ $q->quantity }}" data-type="{{ $q->layout_type }}"
                                                data-company="{{ $q->company_id }}" data-company-name="{{ $q->company_name }}"
                                                data-portal="{{ $q->surveyor_portal_account_id ? '1' : '' }}" data-email="{{ $q->account?->email }}" data-surveyor="{{ $q->account?->name ?: $q->surveyor_name }}">
                                            <i data-lucide="hash" class="w-4 h-4 text-gray-500"></i> Issue Beacons
                                        </button>
                                        <button type="button" class="{{ $item }} text-red-600" @click="open = false"
                                                data-brq-reject data-url="{{ route('survey-module.beacon-requests.reject', $q) }}" data-no="{{ $q->request_no }}">
                                            <i data-lucide="x-circle" class="w-4 h-4 text-red-500"></i> Do Not Issue
                                        </button>
                                    @elseif (in_array($q->status, ['Issued', 'Accepted'], true))
                                        <a href="{{ route('survey-module.beacon-requests.slip', $q) }}" target="_blank" class="{{ $item }}">
                                            <i data-lucide="printer" class="w-4 h-4 text-gray-500"></i> Print Slip
                                        </a>
                                    @endif
                                    @if (in_array($q->status, ['Submitted', 'Rejected'], true))
                                        <button type="button" class="{{ $item }} text-red-600" @click="open = false"
                                                data-brq-delete data-url="{{ route('survey-module.beacon-requests.destroy', $q) }}" data-no="{{ $q->request_no }}">
                                            <i data-lucide="trash-2" class="w-4 h-4 text-red-500"></i> Delete
                                        </button>
                                    @endif
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="20" style="text-align:center;padding:28px;color:var(--gray-500);">No beacon requests{{ $filtered ? ' for this selection' : ' yet' }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-footer">
        <span>Showing {{ $requests->firstItem() ?? 0 }}–{{ $requests->lastItem() ?? 0 }} of {{ number_format($requests->total()) }} requests</span>
        <div class="pagination">{{ $requests->links() }}</div>
    </div>
</div>

{{-- Issue: Public takes the next numbers from the pool; Private is the company's letters + serial (B0001), as on Issue Beacon No. --}}
<form method="POST" id="brqIssue" action="" class="farmer-entry-form" data-sv-modal="Issue Beacons" data-sv-modal-size="sm" data-sv-modal-static>
    @csrf
    <p id="brqIssueHead" style="font-weight:600;margin:0 0 12px;"></p>
    <div class="form-grid" style="grid-template-columns:1fr;">
        <div class="form-group">
            <label>Issue Date <span class="required">*</span></label>
            <input type="date" name="issue_date" value="{{ now()->format('Y-m-d') }}" max="{{ now()->format('Y-m-d') }}" required />
        </div>
        <div id="brqPublic" style="display:none;">
            <p class="helper-text" style="margin:0;">
                @if ($pool['prefix'])
                    The next numbers come from the pool, now at {{ $pool['prefix'] }} with {{ number_format($pool['available']) }} free.
                @else
                    The public beacon pool has no free numbers.
                @endif
            </p>
        </div>
        <div id="brqPrivate" style="display:none;">
            <div class="form-group">
                <label>Company <span class="required">*</span></label>
                <select name="company_choice" id="brqCompany">
                    <option value="">Select company…</option>
                    @foreach ($companies as $c)<option value="{{ $c->id }}" data-letters="{{ $c->beacon_letters }}">{{ $c->name }}{{ $c->beacon_letters ? ' · ' . $c->beacon_letters : '' }}</option>@endforeach
                    <option value="other">Other (specify)</option>
                </select>
                <input type="text" name="company_other" id="brqCompanyOther" maxlength="255" placeholder="Specify company *" aria-label="Specify company" style="display:none;margin-top:6px;" />
            </div>
            <div class="form-group">
                {{-- Not typed (user, 2026-12-04): a registered company's own prefix, locked; for Other (specify) or a
                     company with no prefix yet, a drop-down of the unused prefixes (survey_company_beacon_prefixes). --}}
                @php
                  $brqFree = app(\App\Services\Survey\SurveyCompanyRegistry::class)->freePrefixes();
                  $brqFree1 = array_values(array_filter($brqFree, fn ($p) => strlen($p) === 1));
                  $brqFree2 = array_values(array_filter($brqFree, fn ($p) => strlen($p) > 1));
                @endphp
                <label>Letters <span class="required">*</span></label>
                <input type="text" name="letters" id="brqLetters" maxlength="3" readonly tabindex="-1" aria-label="Letters (the company's prefix)" style="text-transform:uppercase;width:90px;background:var(--gray-100);cursor:not-allowed;" />
                <span id="brqLettersPickWrap" style="display:none;"><select id="brqLettersPick" aria-label="Pick a prefix" style="width:220px;">
                    <option value="">Select a prefix…</option>
                    @if ($brqFree1)<optgroup label="Missing single letters">@foreach ($brqFree1 as $l)<option value="{{ $l }}">{{ $l }}</option>@endforeach</optgroup>@endif
                    @if ($brqFree2)<optgroup label="Two letters">@foreach ($brqFree2 as $l)<option value="{{ $l }}">{{ $l }}</option>@endforeach</optgroup>@endif
                </select></span>
                <p class="helper-text" id="brqLettersHint"></p>
                <p class="helper-text" id="brqNextNote"></p>
            </div>
            <div class="form-group">
                {{-- Taken from the last issued, never typed (Kunle, 2026-12-02); the save checks it again. --}}
                <label>Start Serial <span class="helper-text" style="font-weight:400;">(from the last issued)</span></label>
                <input type="number" name="start" id="brqStart" min="1" max="9999" readonly tabindex="-1" style="width:120px;background:var(--gray-100);cursor:not-allowed;" />
                <p class="helper-text" id="brqPreview" style="font-weight:600;"></p>
            </div>
        </div>
    </div>
    {{-- No email on the surveyor's account (user, 2026-11-20): type one to send the Beacon Issue Slip, or leave it blank.
         It is kept on the account. The slip is on the portal either way. --}}
    <div id="brqEmailBox" class="form-group" style="display:none;margin-top:6px;border:1px solid #fde68a;background:#fffbeb;border-radius:8px;padding:10px 12px;">
        <label for="brqSlipEmail" style="font-weight:700;">Surveyor's email <span style="font-weight:400;color:var(--gray-500);">(optional)</span></label>
        <p class="helper-text" id="brqEmailNote" style="margin:2px 0 6px;"></p>
        <input type="email" name="slip_email" id="brqSlipEmail" maxlength="150" placeholder="e.g. surveyor@example.com" disabled />
    </div>
    {{-- The ranges this issue will give, Public and Private (user, 2026-11-19). --}}
    <div id="brqRangesBox" style="margin-top:6px;border:1px solid #c7d2fe;background:#eef2ff;border-radius:8px;padding:10px 12px;">
        <div style="font-size:12px;font-weight:800;color:#3730a3;text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px;">Beacons to be issued</div>
        <div id="brqRanges" style="font-size:13px;color:#1e293b;">—</div>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('brqIssue').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-success" type="submit"><i class="fas fa-check"></i> Issue</button></div>
    </div>
</form>

<form method="POST" id="brqReject" action="" class="farmer-entry-form" data-sv-modal="Do Not Issue" data-sv-modal-size="sm">
    @csrf
    <p id="brqRejectHead" style="font-weight:600;margin:0 0 12px;"></p>
    <div class="form-group">
        <label>Reason <span class="required">*</span></label>
        <textarea name="review_note" rows="3" maxlength="1000" required></textarea>
        <p class="helper-text">The requester sees this.</p>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('brqReject').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-danger" type="submit">Do Not Issue</button></div>
    </div>
</form>

{{-- Delete a request that has no numbers (a duplicate, a test; user 2026-11-29). --}}
<form method="POST" id="brqDelete" action="" class="farmer-entry-form" data-sv-modal="Delete Request" data-sv-modal-size="sm">
    @csrf @method('DELETE')
    <p id="brqDeleteHead" style="font-weight:600;margin:0 0 12px;"></p>
    <div class="form-group">
        <label>Reason <span class="required">*</span></label>
        <textarea name="reason" rows="3" maxlength="1000" required placeholder="e.g. Sent twice; duplicate of BRQ-…"></textarea>
        <p class="helper-text">The request leaves this list and the surveyor's portal. Requests with issued numbers cannot be deleted.</p>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('brqDelete').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-danger" type="submit">Delete</button></div>
    </div>
</form>

<script>
(function () {
    var el = function (id) { return document.getElementById(id); };
    var nextUrl = @json(route('survey-module.workflow.beacon-register.next-serial'));
    var qty = 0, previewUrl = '', lastRanges = [], previewTimer = null;
    function pad(n) { n = String(n); while (n.length < 4) n = '0' + n; return n; }
    function escHtml(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    // Ask the server what this issue would give: one row per register line, both types (user, 2026-11-19).
    function loadRanges() {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(function () {
            var box = el('brqRanges');
            if (!previewUrl) return;
            var p = new URLSearchParams({ letters: el('brqLetters').value || '', start: el('brqStart').value || '', company_choice: el('brqCompany').value || '', company_other: el('brqCompanyOther').value || '' });
            box.textContent = 'Working out the numbers…';
            fetch(previewUrl + '?' + p.toString(), { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    lastRanges = d.ranges || [];
                    if (!lastRanges.length) { box.textContent = d.message || 'Enter the letters and start serial to see the numbers.'; return; }
                    box.innerHTML = '<table style="width:100%;border-collapse:collapse;">' + lastRanges.map(function (r, i) {
                        return '<tr><td style="padding:2px 6px 2px 0;color:#64748b;">' + (i + 1) + '.</td><td style="padding:2px 0;font-weight:700;font-family:monospace;">' + escHtml(r.range) + '</td><td style="padding:2px 0;text-align:right;">' + Number(r.count).toLocaleString() + '</td></tr>';
                    }).join('') + '</table><div style="margin-top:6px;font-weight:700;">Total: ' + Number(d.total).toLocaleString() + '</div>'
                        + (d.short > 0 ? '<div style="margin-top:4px;color:#b91c1c;font-weight:700;">' + Number(d.short).toLocaleString() + ' short: the pool does not have enough free numbers.</div>' : '');
                }).catch(function () { box.textContent = 'The numbers could not be worked out; they are set when you issue.'; });
        }, 250);
    }
    // Issue asks once more, with the ranges in front of the SG.
    el('brqIssue').addEventListener('submit', function (e) {
        if (el('brqIssue').dataset.confirmed === '1') return;
        e.preventDefault();
        var html = lastRanges.length ? lastRanges.map(function (r) { return '<div style="font-family:monospace;font-weight:700;">' + escHtml(r.range) + ' (' + Number(r.count).toLocaleString() + ')</div>'; }).join('') : 'The numbers are set when you issue.';
        var go = function () { el('brqIssue').dataset.confirmed = '1'; el('brqIssue').requestSubmit ? el('brqIssue').requestSubmit() : el('brqIssue').submit(); };
        if (window.Swal) {
            Swal.fire({ title: 'Issue these beacons?', html: '<div style="text-align:left;">' + el('brqIssueHead').textContent + '<div style="margin-top:8px;">' + html + '</div></div>', icon: 'question',
                showCancelButton: true, confirmButtonText: 'Yes, issue', cancelButtonText: 'Back', confirmButtonColor: '#16a34a' })
                .then(function (res) { if (res.isConfirmed) go(); });
        } else if (window.confirm('Issue these beacons?')) { go(); }
    });
    function preview() {
        var letters = el('brqLetters').value.replace(/[^a-z]/gi, '').toUpperCase(), start = parseInt(el('brqStart').value, 10);
        el('brqPreview').textContent = letters && start > 0 ? letters + pad(start) + (qty > 1 ? ' to ' + letters + pad(start + qty - 1) : '') + ' (' + qty + ')' : '';
        loadRanges();
    }
    function next() {
        var letters = el('brqLetters').value.replace(/[^a-z]/gi, '').toUpperCase();
        el('brqNextNote').textContent = '';
        if (!letters) { preview(); return; }
        fetch(nextUrl + '?prefix=' + encodeURIComponent(letters), { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                el('brqStart').value = d.next;
                el('brqNextNote').textContent = d.last ? 'Last issued: ' + letters + pad(d.last) + '.' : 'None issued yet with ' + letters + '.';
                preview();
            }).catch(function () { el('brqStart').value = ''; el('brqNextNote').textContent = 'The last serial could not be checked; close and open Issue again.'; });
    }
    function companyChanged() {
        var s = el('brqCompany'), o = s.options[s.selectedIndex], other = s.value === 'other';
        el('brqCompanyOther').style.display = other ? '' : 'none';
        el('brqCompanyOther').required = other;
        // A registered company's own prefix, locked; otherwise one picked from the unused prefixes (user, 2026-12-04).
        var own = o && o.dataset.letters ? o.dataset.letters : '', pick = el('brqLettersPick');
        var picking = !own && !!s.value;
        el('brqLetters').style.display = picking ? 'none' : '';
        el('brqLettersPickWrap').style.display = picking ? '' : 'none';   // the wrapper: a styled drop-down sits beside the select
        pick.required = picking;
        if (!picking && pick.value) { pick.value = ''; if (window.jQuery) jQuery(pick).trigger('change.select2'); }
        el('brqLetters').value = own || (picking ? pick.value : '');
        el('brqLettersHint').textContent = own ? "The company's prefix." : (picking ? (other ? 'Pick a prefix for this company.' : 'This company has no prefix yet: pick one, or give it one with Assign beacon prefix.') : '');
        next();
    }
    el('brqCompany').addEventListener('change', companyChanged);
    var pickChanged = function () { el('brqLetters').value = el('brqLettersPick').value; next(); };
    el('brqLettersPick').addEventListener('change', pickChanged);
    // The page's styled drop-downs (select2) send jQuery change events, which a plain listener does not hear.
    if (window.jQuery) {
        jQuery(el('brqLettersPick')).on('select2:select select2:clear', pickChanged);
        jQuery(el('brqCompany')).on('select2:select select2:clear', companyChanged);
    }
    el('brqStart').addEventListener('input', preview);

    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-brq-issue]');
        if (b) {
            var isPublic = b.dataset.type === 'Government';
            qty = parseInt(b.dataset.qty, 10);
            el('brqIssue').action = b.dataset.url;
            el('brqIssue').dataset.confirmed = '';
            previewUrl = b.dataset.preview || ''; lastRanges = [];
            el('brqIssueHead').textContent = b.dataset.no + ': ' + qty + ' beacon' + (qty === 1 ? '' : 's');
            el('brqPublic').style.display = isPublic ? '' : 'none';
            el('brqPrivate').style.display = isPublic ? 'none' : '';
            el('brqLetters').required = el('brqStart').required = el('brqCompany').required = !isPublic;
            if (!isPublic) {
                var s = el('brqCompany'), has = Array.prototype.some.call(s.options, function (o) { return o.value === b.dataset.company; });
                s.value = has ? b.dataset.company : (b.dataset.companyName ? 'other' : '');
                companyChanged();
                el('brqCompanyOther').value = s.value === 'other' ? (b.dataset.companyName || '') : '';
            }
            // Ask for an email only when the portal account has none.
            var needEmail = b.dataset.portal === '1' && !(b.dataset.email || '').trim();
            el('brqEmailBox').style.display = needEmail ? '' : 'none';
            el('brqSlipEmail').disabled = !needEmail;
            el('brqSlipEmail').value = '';
            el('brqEmailNote').textContent = needEmail ? (b.dataset.surveyor || 'This surveyor') + ' has no email on the portal. Type one to email the Beacon Issue Slip, or leave it blank: the slip is on the portal either way.' : '';
            loadRanges();
            el('brqIssue').classList.add('open');
            return;
        }
        var x = e.target.closest('[data-brq-reject]');
        if (x) {
            el('brqReject').action = x.dataset.url;
            el('brqRejectHead').textContent = x.dataset.no;
            el('brqReject').classList.add('open');
            return;
        }
        var d = e.target.closest('[data-brq-delete]');
        if (d) {
            el('brqDelete').action = d.dataset.url;
            el('brqDelete').reset();
            el('brqDeleteHead').textContent = d.dataset.no;
            el('brqDelete').classList.add('open');
        }
    });
})();
</script>
@else
@if ($registrationTab === 'companies')
@include('survey_module.beacon_requests._prefix_assign')
<section class="mb-6">
    <div class="flex items-center justify-between mb-3">
        <h2 class="text-lg font-semibold">Company Registrations · {{ $approvalTab === 'approved' ? 'Approved' : 'Awaiting Approval' }}</h2>
        <span class="text-sm text-gray-500">{{ number_format($companyApplications->total()) }} companies</span>
    </div>
    <div class="table-wrapper">
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th style="white-space:nowrap;"><input type="checkbox" class="sv-batch-all" style="margin-right:6px;vertical-align:middle;" aria-label="Select all companies on this page">S/N</th><th>Prefix</th><th>Company</th><th>RC No.</th><th>Phone</th><th>Email</th><th>Address</th><th>Submitted</th><th>Status</th><th style="width:48px;"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($companyApplications as $c)
                        @php $companyStatus = \App\Services\Survey\SurveyCompanyAdmin::statusOf($c); @endphp
                        <tr>
                            <td style="white-space:nowrap;"><input type="checkbox" class="sv-batch-check" style="margin-right:6px;vertical-align:middle;" value="{{ $c->id }}" data-name="{{ $c->name }}" data-can-approve="{{ $c->status === 'pending' ? 1 : 0 }}" aria-label="Select {{ $c->name }}">{{ $companyApplications->firstItem() + $loop->index }}</td>
                            <td style="font-family:monospace;font-weight:700;">{{ $c->beacon_letters ?: '—' }}</td>
                            <td>{{ $c->name }}</td>
                            <td>{{ $c->company_rc_no ?: '—' }}</td>
                            <td>{{ $c->phone ?: '—' }}</td>
                            <td>{{ $c->email ?: '—' }}</td>
                            <td style="min-width:180px;">{{ \App\Services\Cadastral\CadastralAddress::personAddress($c, 'addr_') ?: '—' }}</td>
                            <td style="white-space:nowrap;">{{ $c->created_at ? \Illuminate\Support\Carbon::parse($c->created_at)->format('d/m/Y H:i') : '—' }}</td>
                            <td style="white-space:nowrap;">
                                <span class="status-badge {{ $badge($companyStatus) }}"><span class="dot"></span>{{ ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Not approved', 'suspended' => 'Suspended'][$companyStatus] ?? $companyStatus }}</span>
                                @if ($c->review_note)<div class="helper-text" style="margin:2px 0 0;white-space:normal;">{{ $c->review_note }}</div>@endif
                            </td>
                            <td>
                                <div class="inline-block text-left" x-data="{ open: false, top: 0, left: 0 }" @keydown.escape.window="open = false">
                                    <button type="button" x-ref="btn" title="Actions" aria-label="Actions"
                                            @click.stop="const r = $refs.btn.getBoundingClientRect(); top = r.bottom + 4; left = Math.max(8, r.right - 224); open = !open"
                                            class="inline-flex items-center justify-center w-8 h-8 rounded-full text-gray-600 hover:bg-gray-100">
                                        <i data-lucide="more-vertical" class="w-5 h-5"></i>
                                    </button>
                                    <div x-show="open" x-cloak @click.outside="open = false" @scroll.window="open = false"
                                         :style="'top:' + top + 'px; left:' + left + 'px'"
                                         class="fixed z-50 w-56 rounded-lg border border-gray-200 bg-white shadow-lg py-1">
                                        {{-- Row menu as on Surveyor Registrations, without Transfer (user, 2026-11-30). --}}
                                        <button type="button" class="{{ $item }}" @click="open = false" data-acc-profile data-modal="coProfile" data-url="{{ route('survey-module.beacon-requests.companies.profile', $c->id) }}"><i data-lucide="building-2" class="w-4 h-4 text-gray-500"></i> View profile</button>
                                        <a href="{{ request()->fullUrlWithQuery(['edit' => $c->id]) }}" class="{{ $item }}"><i data-lucide="pencil" class="w-4 h-4 text-gray-500"></i> Edit company</a>
                                        <button type="button" class="{{ $item }}" @click="open = false" data-acc-contact data-company="1" data-url="{{ route('survey-module.beacon-requests.companies.contact', $c->id) }}" data-name="{{ $c->name }}" data-phone="{{ $c->phone }}" data-email="{{ $c->email }}"><i data-lucide="phone" class="w-4 h-4 text-gray-500"></i> Update contact</button>
                                        {{-- Manual Assign Beacon Prefix (user, 2026-12-02): a missing prefix (F, J, L ...) or a typed one, duplicate-checked. --}}
                                        @if ($c->status === 'approved')
                                            <button type="button" class="{{ $item }}" @click="open = false; svPrefixAssign({ id: {{ (int) $c->id }}, name: @js($c->name), letters: @js((string) $c->beacon_letters) })"><i data-lucide="map-pin" class="w-4 h-4 text-gray-500"></i> Assign beacon prefix…</button>
                                        @endif
                                        @if ($companyStatus === 'approved')
                                            <form method="POST" action="{{ route('survey-module.beacon-requests.companies.slip', $c->id) }}" target="_blank" data-co-slip data-name="{{ $c->name }}">
                                                @csrf
                                                <button type="submit" class="{{ $item }}"><i data-lucide="printer" class="w-4 h-4 text-gray-500"></i> Issue sign-in slip</button>
                                            </form>
                                        @endif
                                        @if (in_array($companyStatus, ['approved', 'suspended'], true))
                                            <form method="POST" action="{{ route('survey-module.beacon-requests.companies.toggle', $c->id) }}" data-co-toggle data-name="{{ $c->name }}" data-suspend="{{ $companyStatus === 'approved' ? 1 : 0 }}">
                                                @csrf
                                                <button type="submit" class="{{ $item }}"><i data-lucide="{{ $companyStatus === 'approved' ? 'pause-circle' : 'play-circle' }}" class="w-4 h-4 text-gray-500"></i> {{ $companyStatus === 'approved' ? 'Suspend' : 'Restore' }}</button>
                                            </form>
                                        @endif
                                        @if ($c->status === 'pending')
                                            <form method="POST" action="{{ route('survey-module.beacon-requests.companies.approve', $c->id) }}" data-company-approve data-name="{{ $c->name }}">
                                                @csrf
                                                <button type="submit" class="{{ $item }}"><i data-lucide="check" class="w-4 h-4 text-gray-500"></i> Approve company</button>
                                            </form>
                                            <button type="button" class="{{ $item }} text-red-600" @click="open = false"
                                                    data-company-reject data-url="{{ route('survey-module.beacon-requests.companies.reject', $c->id) }}" data-name="{{ $c->name }}">
                                                <i data-lucide="x-circle" class="w-4 h-4 text-red-500"></i> Do Not Approve
                                            </button>
                                        @endif
                                        @if (empty($companyWork[$c->id]))
                                            <form method="POST" action="{{ route('survey-module.beacon-requests.companies.destroy', $c->id) }}" data-co-delete data-name="{{ $c->name }}">
                                                @csrf @method('DELETE')
                                                <button type="submit" class="{{ $item }} text-red-600"><i data-lucide="trash-2" class="w-4 h-4 text-red-500"></i> Delete</button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="11" style="text-align:center;padding:28px;color:var(--gray-500);">{{ $approvalTab === 'approved' ? 'No approved companies' : 'No companies awaiting approval' }}{{ $filtered ? ' for this selection' : '' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="table-footer">
            <span>Showing {{ $companyApplications->firstItem() ?? 0 }}–{{ $companyApplications->lastItem() ?? 0 }} of {{ number_format($companyApplications->total()) }} companies</span>
            <div class="pagination">{{ $companyApplications->links() }}</div>
        </div>
    </div>
</section>
@include('survey_module.beacon_requests._batch_approve', ['batchRoute' => route('survey-module.beacon-requests.companies.approve', '__ID__'), 'batchLabel' => 'companies'])
@endif

@if ($registrationTab === 'surveyors')
<div class="table-wrapper">
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th style="white-space:nowrap;"><input type="checkbox" class="sv-batch-all" style="margin-right:6px;vertical-align:middle;" aria-label="Select all surveyors on this page">S/N</th><th>Passport</th><th>Registration ID</th><th>Surveyor ID</th><th>Date</th><th>Type</th><th>Company</th><th>RC No.</th><th>Surveyor's Name</th><th>SURCON No.</th>
                    <th>Phone</th><th>Email</th><th>Address</th><th>Status</th><th style="width:48px;"></th>
                </tr>
            </thead>
            <tbody>
                @php $prevCompanyKey = null; @endphp
                @forelse ($accounts as $a)
                    {{-- Grouped by company (user, 2026-11-24): a header row opens each company. --}}
                    @php $companyKey = \App\Http\Controllers\Survey\BeaconRequestController::accountCompanyKey($a); @endphp
                    @if ($companyKey !== $prevCompanyKey)
                        @php $companyTotal = $companyCounts[$companyKey] ?? 0; @endphp
                        <tr style="background:#f1f5f9;">
                            <td colspan="15" style="padding:8px 12px;border-top:2px solid #cbd5e1;">
                                <i data-lucide="building-2" class="w-4 h-4" style="display:inline-block;vertical-align:-3px;color:#475569;"></i>
                                <strong style="color:#0f172a;">{{ $a->company_name ?: 'No company' }}</strong>
                                @if ($a->company_rc_no)<span style="color:#64748b;margin-left:8px;">{{ $a->company_rc_no }}</span>@endif
                                <span style="margin-left:8px;display:inline-block;padding:1px 8px;border-radius:9999px;background:#e0e7ff;color:#3730a3;font-size:11px;font-weight:700;">{{ $companyTotal }} {{ $companyTotal === 1 ? 'surveyor' : 'surveyors' }}</span>                            </td>
                        </tr>
                        @php $prevCompanyKey = $companyKey; @endphp
                    @endif
                    <tr>
                        <td style="white-space:nowrap;"><input type="checkbox" class="sv-batch-check" style="margin-right:6px;vertical-align:middle;" value="{{ $a->id }}" data-name="{{ $a->name }}" data-can-approve="{{ $a->status === 'pending' ? 1 : 0 }}" aria-label="Select {{ $a->name }}">{{ $accounts->firstItem() + $loop->index }}</td>
                        <td>
                            {{-- Passport photograph given at registration (2026-11-05); opens full size. --}}
                            @if ($a->passport_path)
                                <a href="{{ route('survey-module.beacon-requests.accounts.passport', $a) }}" target="_blank" rel="noopener" title="Open {{ $a->name }}'s passport photograph">
                                    <img src="{{ route('survey-module.beacon-requests.accounts.passport', $a) }}" alt="Passport of {{ $a->name }}" loading="lazy"
                                         style="width:40px;height:50px;object-fit:cover;border-radius:4px;border:1px solid var(--gray-300, #d1d5db);display:block;">
                                </a>
                            @else
                                <span style="color:var(--gray-500);">—</span>
                            @endif
                        </td>
                        <td style="white-space:nowrap;"><strong>{{ $a->registration_id }}</strong></td>
                        <td style="white-space:nowrap;">{{ $a->surveyor_id_no ?: '—' }}</td>
                        <td style="white-space:nowrap;">{{ optional($a->created_at)->format('d/m/Y') }}</td>
                        <td>{{ $a->type_label }}</td>
                        <td>{{ $a->company_name ?: '—' }}</td>
                        <td>{{ $a->company_rc_no ?: '—' }}</td>
                        <td>{{ $a->name }}</td>
                        <td>{{ $a->surcon_number ?: '—' }}</td>
                        <td style="white-space:nowrap;">{{ $a->phone }}</td>
                        <td>{{ $a->email }}</td>
                        <td style="min-width:180px;">{{ $a->person_address ?: '—' }}</td>
                        <td style="white-space:nowrap;">
                            <span class="status-badge {{ $badge($a->status) }}"><span class="dot"></span>{{ ['pending' => 'Waiting', 'active' => 'Approved', 'rejected' => 'Not approved', 'suspended' => 'Suspended'][$a->status] ?? $a->status }}</span>
                            @if ($a->review_note)<div class="helper-text" style="margin:2px 0 0;white-space:normal;">{{ $a->review_note }}</div>@endif
                        </td>
                        <td>
                            <div class="inline-block text-left" x-data="{ open: false, top: 0, left: 0 }" @keydown.escape.window="open = false">
                                <button type="button" x-ref="btn" title="Actions" aria-label="Actions"
                                        @click.stop="const r = $refs.btn.getBoundingClientRect(); top = r.bottom + 4; left = Math.max(8, r.right - 224); open = !open"
                                        class="inline-flex items-center justify-center w-8 h-8 rounded-full text-gray-600 hover:bg-gray-100">
                                    <i data-lucide="more-vertical" class="w-5 h-5"></i>
                                </button>
                                <div x-show="open" x-cloak @click.outside="open = false" @scroll.window="open = false"
                                     :style="'top:' + top + 'px; left:' + left + 'px'"
                                     class="fixed z-50 w-56 rounded-lg border border-gray-200 bg-white shadow-lg py-1">
                                    {{-- Row menu as on LAAS Portal Accounts, without Merge; Transfer instead (user, 2026-11-16). --}}
                                    @php $work = $accountWork[$a->id] ?? []; @endphp
                                    <button type="button" class="{{ $item }}" @click="open = false" data-acc-profile data-url="{{ route('survey-module.beacon-requests.accounts.profile', $a->id) }}"><i data-lucide="user" class="w-4 h-4 text-gray-500"></i> View profile</button>
                                    <a href="{{ request()->fullUrlWithQuery(['edit' => $a->id]) }}" class="{{ $item }}"><i data-lucide="pencil" class="w-4 h-4 text-gray-500"></i> Edit account</a>
                                    <button type="button" class="{{ $item }}" @click="open = false" data-acc-contact data-url="{{ route('survey-module.beacon-requests.accounts.contact', $a->id) }}" data-name="{{ $a->name }}" data-phone="{{ $a->phone }}" data-email="{{ $a->email }}"><i data-lucide="phone" class="w-4 h-4 text-gray-500"></i> Update contact</button>
                                    @if ($a->status === 'active' && $a->username)
                                        <form method="POST" action="{{ route('survey-module.beacon-requests.accounts.slip', $a->id) }}" target="_blank" data-acc-slip data-name="{{ $a->name }}">
                                            @csrf
                                            <button type="submit" class="{{ $item }}"><i data-lucide="printer" class="w-4 h-4 text-gray-500"></i> Issue sign-in slip</button>
                                        </form>
                                    @endif
                                    @if ($a->status !== 'rejected')
                                        <button type="button" class="{{ $item }}" @click="open = false" data-acc-transfer data-url="{{ route('survey-module.beacon-requests.accounts.transfer', $a->id) }}" data-name="{{ $a->name }}" data-company="{{ $a->company_id }}" data-company-name="{{ $a->company_name }}"><i data-lucide="arrow-left-right" class="w-4 h-4 text-gray-500"></i> Transfer to another company</button>
                                    @endif
                                    @if (in_array($a->status, ['active', 'suspended'], true))
                                        <form method="POST" action="{{ route('survey-module.beacon-requests.accounts.toggle', $a->id) }}" data-acc-toggle data-name="{{ $a->name }}" data-suspend="{{ $a->status === 'active' ? 1 : 0 }}">
                                            @csrf
                                            <button type="submit" class="{{ $item }}"><i data-lucide="{{ $a->status === 'active' ? 'pause-circle' : 'play-circle' }}" class="w-4 h-4 text-gray-500"></i> {{ $a->status === 'active' ? 'Suspend' : 'Restore' }}</button>
                                        </form>
                                    @endif
                                    @if ($a->status === 'pending')
                                        <form method="POST" action="{{ route('survey-module.beacon-requests.accounts.approve', $a) }}" onsubmit="return confirm('Approve {{ addslashes($a->name) }}? They will be able to sign in.');">
                                            @csrf
                                            <button type="submit" class="{{ $item }}"><i data-lucide="check" class="w-4 h-4 text-gray-500"></i> Approve</button>
                                        </form>
                                        <button type="button" class="{{ $item }} text-red-600" @click="open = false"
                                                data-acc-reject data-url="{{ route('survey-module.beacon-requests.accounts.reject', $a) }}" data-name="{{ $a->name }}">
                                            <i data-lucide="x-circle" class="w-4 h-4 text-red-500"></i> Do Not Approve
                                        </button>
                                    @endif
                                    @if (! $work)
                                        <form method="POST" action="{{ route('survey-module.beacon-requests.accounts.destroy', $a->id) }}" data-acc-delete data-name="{{ $a->name }}">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="{{ $item }} text-red-600"><i data-lucide="trash-2" class="w-4 h-4 text-red-500"></i> Delete</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="15" style="text-align:center;padding:28px;color:var(--gray-500);">{{ $approvalTab === 'approved' ? 'No approved surveyors' : 'No surveyors awaiting approval' }}{{ $filtered ? ' for this selection' : '' }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-footer">
        <span>Showing {{ $accounts->firstItem() ?? 0 }}–{{ $accounts->lastItem() ?? 0 }} of {{ number_format($accounts->total()) }} registrations</span>
        <div class="pagination">{{ $accounts->links() }}</div>
    </div>
</div>
@include('survey_module.beacon_requests._batch_approve', ['batchRoute' => route('survey-module.beacon-requests.accounts.approve', '__ID__'), 'batchLabel' => 'surveyors'])
@endif

{{-- The row menus' pop-ups, for both Companies and Surveyors (2026-11-30: they were drawn on Surveyors only, so a
     company's Do Not Approve had no form to open). --}}
<form method="POST" id="accReject" action="" class="farmer-entry-form" data-sv-modal="Do Not Approve" data-sv-modal-size="sm">
    @csrf
    <p id="accRejectHead" style="font-weight:600;margin:0 0 12px;"></p>
    <div class="form-group">
        <label>Reason <span class="required">*</span></label>
        <textarea name="review_note" rows="3" maxlength="1000" required></textarea>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('accReject').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-danger" type="submit">Do Not Approve</button></div>
    </div>
</form>
<script>
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (f.matches('[data-company-approve]') && !window.confirm('Approve ' + f.dataset.name + '?')) e.preventDefault();
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-company-reject]');
        if (!b) return;
        var f = document.getElementById('companyReject');
        f.action = b.dataset.url;
        document.getElementById('companyRejectHead').textContent = b.dataset.name;
        f.classList.add('open');
    });

    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-acc-reject]');
        if (!b) return;
        var f = document.getElementById('accReject');
        f.action = b.dataset.url;
        document.getElementById('accRejectHead').textContent = b.dataset.name;
        f.classList.add('open');
    });
</script>
{{-- Surveyor row menu pop-ups (2026-11-16) --}}
<div id="accProfile" class="farmer-entry-form" data-sv-modal="Surveyor Profile" data-sv-modal-size="md">
    <div id="accProfileBody"><p class="helper-text">Loading…</p></div>
    <div class="form-actions"><div class="right"><button type="button" class="btn btn-secondary" onclick="document.getElementById('accProfile').classList.remove('open')">Close</button></div></div>
</div>
<div id="coProfile" class="farmer-entry-form" data-sv-modal="Company Profile" data-sv-modal-size="md">
    <div id="coProfileBody"><p class="helper-text">Loading…</p></div>
    <div class="form-actions"><div class="right"><button type="button" class="btn btn-secondary" onclick="document.getElementById('coProfile').classList.remove('open')">Close</button></div></div>
</div>
<form method="POST" id="accContact" action="" class="farmer-entry-form" data-sv-modal="Update Contact" data-sv-modal-size="sm">
    @csrf
    <p id="accContactHead" style="font-weight:600;margin:0 0 12px;"></p>
    <div class="form-group">
        <label>Phone <span class="required">*</span></label>
        <input type="tel" name="phone" maxlength="30" required placeholder="08031234567">
    </div>
    <div class="form-group">
        <label>Email <span class="required" id="accContactEmailReq" hidden>*</span></label>
        <input type="email" name="email" maxlength="150">
        <p class="helper-text">Sign-in codes go to this phone and email.</p>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('accContact').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-primary" type="submit">Save Contact</button></div>
    </div>
</form>
<form method="POST" id="accTransfer" action="" class="farmer-entry-form" data-sv-modal="Transfer to Another Company" data-sv-modal-size="sm">
    @csrf
    <p id="accTransferHead" style="font-weight:600;margin:0 0 4px;"></p>
    <p id="accTransferFrom" class="helper-text" style="margin:0 0 12px;"></p>
    <div class="form-group">
        <label>Move to <span class="required">*</span></label>
        <select name="company_id" required>
            <option value="">Choose the company…</option>
            @foreach ($companies as $co)
                <option value="{{ $co->id }}">{{ $co->name }}{{ !empty($co->beacon_letters) ? ' (' . $co->beacon_letters . ')' : '' }}</option>
            @endforeach
        </select>
    </div>
    <div class="form-group">
        <label>Reason <span class="required">*</span></label>
        <textarea name="reason" rows="2" maxlength="500" required placeholder="e.g. Wrong company chosen at registration"></textarea>
        <p class="helper-text">Beacon requests already made stay with the old company, because their numbers carry its prefix.</p>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('accTransfer').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-primary" type="submit">Transfer</button></div>
    </div>
</form>
<script>
    (function () {
        var ask = function (opts, go) {
            if (!window.Swal) { if (window.confirm(opts.title)) go(); return; }
            Swal.fire(Object.assign({ icon: 'warning', showCancelButton: true, cancelButtonText: 'Cancel', reverseButtons: true }, opts)).then(function (r) { if (r.isConfirmed) go(); });
        };
        var esc = function (v) { var d = document.createElement('div'); d.textContent = v == null ? '' : v; return d.innerHTML; };
        document.addEventListener('submit', function (e) {
            var f = e.target;
            if (f.dataset.ok === '1') { f.dataset.ok = ''; return; }
            var opts = null;
            if (f.matches('[data-acc-slip]')) opts = { title: 'Issue a sign-in slip?', html: 'This gives <b>' + esc(f.dataset.name) + '</b> a new temporary password and opens a slip to print. Their current password stops working.', confirmButtonText: 'Issue slip' };
            else if (f.matches('[data-acc-toggle]')) opts = f.dataset.suspend === '1'
                ? { title: 'Suspend ' + f.dataset.name + '?', text: 'They are signed out and cannot sign in until restored.', confirmButtonText: 'Suspend', confirmButtonColor: '#dc2626' }
                : { title: 'Restore ' + f.dataset.name + '?', text: 'They can sign in again.', icon: 'question', confirmButtonText: 'Restore' };
            else if (f.matches('[data-acc-delete]')) opts = { title: 'Delete ' + f.dataset.name + '?', text: 'The portal account is deleted. Its SURCON register entry stays. This cannot be undone.', confirmButtonText: 'Delete', confirmButtonColor: '#dc2626' };
            else if (f.matches('[data-co-slip]')) opts = { title: 'Issue a sign-in slip?', html: 'This gives <b>' + esc(f.dataset.name) + '</b> a new temporary password for its company login (or makes the login if it has none) and opens a slip to print. Its current password stops working.', confirmButtonText: 'Issue slip' };
            else if (f.matches('[data-co-toggle]')) opts = f.dataset.suspend === '1'
                ? { title: 'Suspend ' + f.dataset.name + '?', text: 'The company leaves the company lists and its login is signed out until restored. Its surveyors\' own accounts are not changed.', confirmButtonText: 'Suspend', confirmButtonColor: '#dc2626' }
                : { title: 'Restore ' + f.dataset.name + '?', text: 'The company is back in the company lists and its login can sign in again.', icon: 'question', confirmButtonText: 'Restore' };
            else if (f.matches('[data-co-delete]')) opts = { title: 'Delete ' + f.dataset.name + '?', text: 'The company and its portal login are deleted. This cannot be undone.', confirmButtonText: 'Delete', confirmButtonColor: '#dc2626' };
            if (!opts) return;
            e.preventDefault();
            ask(opts, function () { f.dataset.ok = '1'; if (f.requestSubmit) f.requestSubmit(); else f.submit(); });
        });
        document.addEventListener('click', function (e) {
            var b = e.target.closest('[data-acc-profile], [data-acc-contact], [data-acc-transfer]');
            if (!b) return;
            if (b.matches('[data-acc-profile]')) {
                var mid = b.dataset.modal || 'accProfile', m = document.getElementById(mid), body = document.getElementById(mid + 'Body');
                body.innerHTML = '<p class="helper-text">Loading…</p>';
                m.classList.add('open');
                fetch(b.dataset.url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } })
                    .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
                    .then(function (h) { body.innerHTML = h; if (window.lucide) lucide.createIcons(); })
                    .catch(function () { body.innerHTML = '<p class="helper-text" style="color:#dc2626">The profile could not be loaded. Try again.</p>'; });
                return;
            }
            if (b.matches('[data-acc-contact]')) {
                var f = document.getElementById('accContact');
                f.action = b.dataset.url;
                document.getElementById('accContactHead').textContent = b.dataset.name;
                f.phone.value = b.dataset.phone || ''; f.email.value = b.dataset.email || '';
                // A company's email is required, as on its Edit form.
                f.email.required = b.dataset.company === '1'; document.getElementById('accContactEmailReq').hidden = !f.email.required;
                f.classList.add('open');
                return;
            }
            var t = document.getElementById('accTransfer');
            t.action = b.dataset.url;
            document.getElementById('accTransferHead').textContent = b.dataset.name;
            document.getElementById('accTransferFrom').textContent = 'Now under: ' + (b.dataset.companyName || '—');
            t.reset();
            Array.prototype.forEach.call(t.company_id.options, function (o) { o.disabled = o.value !== '' && o.value === b.dataset.company; });
            if (window.jQuery && jQuery(t.company_id).data('select2')) jQuery(t.company_id).val('').trigger('change');
            t.classList.add('open');
        });
    })();
</script>
<form method="POST" id="companyReject" action="" class="farmer-entry-form" data-sv-modal="Do Not Approve Company" data-sv-modal-size="sm">
    @csrf
    <p id="companyRejectHead" style="font-weight:600;margin:0 0 12px;"></p>
    <div class="form-group">
        <label>Reason <span class="required">*</span></label>
        <textarea name="review_note" rows="3" maxlength="1000" required></textarea>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('companyReject').classList.remove('open')">Cancel</button></div>
        <div class="right"><button class="btn btn-danger" type="submit">Do Not Approve</button></div>
    </div>
</form>
@endif
@endsection
