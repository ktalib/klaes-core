@extends('survey_module.layouts.klaes')

@section('page-title', 'Send File — KLAES')

@php
  use App\Models\Survey\SurveyGknRegisterFile as RF;
  $PageTitle = 'Send File';
  $PageDescription = 'Files received into the Survey Department at GKN, and the unit each one is sent to.';
  $svItem = 'flex items-center gap-2 w-full px-3 py-2 text-sm text-left text-gray-700 hover:bg-gray-50';
  $chip = fn ($u) => '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-' . (RF::UNIT_COLOURS[$u] ?? 'gray') . '-100 text-' . (RF::UNIT_COLOURS[$u] ?? 'gray') . '-800">' . e(RF::UNITS[$u] ?? $u) . '</span>';
  $open = $errors->any() && old('_form') === 'register';
@endphp

@section('survey-content')
{{-- GKN > Register File (user, 2026-11-21): accept the file into the department, then choose the unit it goes to.
     Named "Send File" (Kunle, 2026-11-25). --}}
@include('survey_module.partials._flash')

<div class="kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));">
    <a href="{{ route('survey-module.gkn.register-file.index', array_filter(['q' => $term])) }}" class="kpi-card" style="{{ $unit ? '' : 'outline:2px solid var(--primary, #2563eb);' }}">
        <div class="kpi-label">All files</div><div class="kpi-value">{{ number_format($stats['total']) }}</div></a>
    @foreach (RF::UNITS as $k => $label)
        <a href="{{ route('survey-module.gkn.register-file.index', array_filter(['unit' => $k, 'q' => $term])) }}" class="kpi-card" style="{{ $unit === $k ? 'outline:2px solid var(--primary, #2563eb);' : '' }}">
            <div class="kpi-label">Sent to {{ $label }}</div><div class="kpi-value">{{ number_format($stats[$k]) }}</div></a>
    @endforeach
</div>

<div class="page-header">
    <form method="GET" action="{{ route('survey-module.gkn.register-file.index') }}" style="display:flex;gap:8px;flex-wrap:wrap;">
        @if ($unit)<input type="hidden" name="unit" value="{{ $unit }}">@endif
        <input type="search" name="q" value="{{ $term }}" placeholder="Search file no., title, plot, received from…" style="min-width:280px;padding:8px 14px;border:1.5px solid var(--gray-300);border-radius:var(--radius-sm);">
        <button class="btn btn-secondary" type="submit"><i class="fas fa-search"></i> Search</button>
    </form>
    <button type="button" class="btn btn-primary" onclick="document.getElementById('grfForm').classList.add('open')"><i class="fas fa-plus"></i> Send File</button>
</div>

{{-- Register (accept) a file, as a modal (Survey entry forms are modals). --}}
<form method="POST" id="grfForm" action="{{ route('survey-module.gkn.register-file.store') }}"
      class="farmer-entry-form {{ $open ? 'open' : '' }}" data-sv-modal="Send File">
    @csrf
    <input type="hidden" name="_form" value="register">
    @if ($open && $errors->any())
        <div style="margin-bottom:12px;padding:8px 12px;border-radius:8px;background:#fef2f2;color:#991b1b;font-size:13px;">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
    @endif
    <div class="form-grid cols-3">
        <div class="sv-group"><i class="fas fa-folder-open"></i><span>File</span></div>
        @include('survey_module.partials._file_picker', ['id' => 'grf', 'name' => 'file_number', 'value' => null, 'label' => 'File Number', 'required' => true,
            'fill' => ['title' => 'grfTitle', 'plot' => 'grfPlot', 'district' => 'grfDistrict', 'lga' => 'grfLga']])
        <div class="form-group" style="grid-column: span 2;"><label>File Title</label><input type="text" name="file_title" id="grfTitle" maxlength="300" value="{{ old('file_title') }}"></div>
        <div class="form-group"><label>Plot No.</label><input type="text" name="plot_no" id="grfPlot" maxlength="100" value="{{ old('plot_no') }}"></div>
        {{-- Dropdowns from the District and LGA lookups (Kunle, 2026-11-25); Other reveals its required box. --}}
        <div class="form-group">
            <label for="grfDistrict">District</label>
            <select name="district" id="grfDistrict" data-no-search data-placeholder="Search district…" style="width:100%;">
                <option value=""></option>
                @if (old('district'))<option value="{{ old('district') }}" selected>{{ old('district') === RF::OTHER ? 'Other (specify)' : old('district') }}</option>@endif
            </select>
            <input type="text" name="district_other" id="grfDistrictOther" maxlength="120" value="{{ old('district_other') }}" placeholder="Specify the district *" aria-label="Specify the district"
                   style="margin-top:6px;{{ old('district') === RF::OTHER ? '' : 'display:none;' }}" @if (old('district') === RF::OTHER) required @else disabled @endif>
        </div>
        <div class="form-group">
            <label for="grfLga">LGA</label>
            <select name="lga" id="grfLga" data-no-search data-placeholder="Search LGA…" style="width:100%;">
                <option value=""></option>
                @if (old('lga'))<option value="{{ old('lga') }}" selected>{{ old('lga') === RF::OTHER ? 'Other (specify)' : old('lga') }}</option>@endif
            </select>
            <input type="text" name="lga_other" id="grfLgaOther" maxlength="120" value="{{ old('lga_other') }}" placeholder="Specify the LGA *" aria-label="Specify the LGA"
                   style="margin-top:6px;{{ old('lga') === RF::OTHER ? '' : 'display:none;' }}" @if (old('lga') === RF::OTHER) required @else disabled @endif>
        </div>

        <div class="sv-group"><i class="fas fa-inbox"></i><span>Received</span></div>
        <div class="form-group">
            <label>Received from <span class="required">*</span></label>
            <select name="received_from" id="grfFrom" required data-placeholder="Search department…">
                <option value="">— Select —</option>
                @foreach ($sources as $s)<option value="{{ $s }}" @selected(old('received_from') === $s)>{{ $s }}</option>@endforeach
                <option value="{{ RF::OTHER }}" @selected(old('received_from') === RF::OTHER)>Other</option>
            </select>
        </div>
        <div class="form-group" id="grfFromOther" style="{{ old('received_from') === RF::OTHER ? '' : 'display:none;' }}">
            <label>Specify <span class="required">*</span></label>
            <input type="text" name="received_from_other" maxlength="120" value="{{ old('received_from_other') }}" @disabled(old('received_from') !== RF::OTHER)>
        </div>
        <div class="form-group"><label>Date received <span class="required">*</span></label><input type="date" name="received_at" required max="{{ now()->toDateString() }}" value="{{ old('received_at', now()->toDateString()) }}"></div>

        <div class="sv-group"><i class="fas fa-share"></i><span>Send to</span></div>
        {{-- A dropdown, not choice buttons (user, 2026-11-21). --}}
        <div class="form-group">
            <label>Unit the file goes to <span class="required">*</span></label>
            <select name="sent_to" required data-no-search>
                <option value="">— Select unit —</option>
                @foreach (RF::UNITS as $k => $label)<option value="{{ $k }}" @selected(old('sent_to') === $k)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="form-group" style="grid-column: span 2;"><label>Remarks</label><input type="text" name="remarks" maxlength="1000" value="{{ old('remarks') }}"></div>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('grfForm').classList.remove('open')"><i class="fas fa-times"></i> Close</button></div>
        <div class="right"><button class="btn btn-success" type="submit"><i class="fas fa-check"></i> Receive &amp; Send</button></div>
    </div>
</form>

{{-- Send a registered file on to another unit. --}}
<form method="POST" id="grfSend" action="" class="farmer-entry-form" data-sv-modal="Send to another unit" data-sv-modal-size="sm">
    @csrf
    <p class="helper-text" style="margin:0 0 12px;"><b id="grfSendRef"></b> · now with <b id="grfSendNow"></b>.</p>
    <div class="form-group">
        <label>Send to <span class="required">*</span></label>
        <select name="sent_to" id="grfSendTo" required data-no-search>
            @foreach (RF::UNITS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="form-actions">
        <div class="left"><button type="button" class="btn btn-secondary" onclick="document.getElementById('grfSend').classList.remove('open')"><i class="fas fa-times"></i> Close</button></div>
        <div class="right"><button class="btn btn-success" type="submit"><i class="fas fa-share"></i> Send</button></div>
    </div>
</form>

<div class="table-wrapper">
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>S/N</th>
                    <th>File No.</th>
                    <th>File Title</th>
                    <th>Plot No.</th>
                    <th>District</th>
                    <th>LGA</th>
                    <th>Received From</th>
                    <th>Date Received</th>
                    <th>Sent To</th>
                    <th>Registered By</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($files as $row)
                    <tr>
                        <td>{{ $files->firstItem() + $loop->index }}</td>
                        <td style="font-family:monospace;white-space:nowrap;"><strong>{{ $row->file_number }}</strong></td>
                        <td>{{ $row->file_title ?: '—' }}</td>
                        <td>{{ $row->plot_no ?: '—' }}</td>
                        <td>{{ $row->district ?: '—' }}</td>
                        <td>{{ $row->lga ?: '—' }}</td>
                        <td>{{ $row->received_from ?: '—' }}</td>
                        <td style="white-space:nowrap;">{{ optional($row->received_at)->format('d M Y') ?: '—' }}</td>
                        <td style="white-space:nowrap;">{!! $chip($row->sent_to) !!}
                            @if (count((array) $row->moves) > 1)<div style="font-size:11px;color:var(--gray-500);margin-top:2px;">Moved {{ count((array) $row->moves) - 1 }}× · {{ optional($row->sent_at)->format('d M Y') }}</div>@endif
                        </td>
                        <td>{{ $names[$row->created_by] ?? '—' }}</td>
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
                                    <button type="button" class="{{ $svItem }}" @click="open = false; grfOpenSend($el)"
                                            data-url="{{ route('survey-module.gkn.register-file.send', $row) }}" data-ref="{{ $row->file_number }}"
                                            data-now="{{ $row->sent_to }}" data-now-label="{{ $row->unitLabel() }}">
                                        <i data-lucide="share" class="w-4 h-4 text-gray-500"></i> Send to another unit
                                    </button>
                                    <a href="{{ route('survey-module.file-status', ['by' => 'file', 'q' => $row->file_number]) }}" class="{{ $svItem }}">
                                        <i data-lucide="file-search" class="w-4 h-4 text-gray-500"></i> File Status
                                    </a>
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" style="text-align:center;padding:28px;color:var(--gray-500);">
                            <i class="fas fa-folder-open" style="font-size:24px;display:block;margin-bottom:8px;opacity:.4;"></i>
                            @if ($term !== '' || $unit) No file matches. @else No files yet. Use <strong>Send File</strong>. @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-footer">
        <span>Showing {{ $files->firstItem() ?? 0 }}–{{ $files->lastItem() ?? 0 }} of {{ number_format($files->total()) }}</span>
        <div class="pagination">{{ $files->links() }}</div>
    </div>
</div>

<script>
(function () {
    // Received from: Other reveals its required specify box (development standard 6).
    var from = document.getElementById('grfFrom'), box = document.getElementById('grfFromOther');
    var sync = function () {
        var on = from.value === @json(RF::OTHER), inp = box.querySelector('input');
        box.style.display = on ? '' : 'none'; inp.disabled = !on; inp.required = on;
    };
    from.addEventListener('change', sync);
    if (window.jQuery) jQuery(from).on('change', sync);
    // District and LGA: searched from the lookups; Other (specify) reveals its required box.
    [['grfDistrict', 'grfDistrictOther', @json(route('survey-module.lookup.districts'))], ['grfLga', 'grfLgaOther', @json(route('survey-module.lookup.lgas'))]].forEach(function (p) {
        var sel = document.getElementById(p[0]), other = document.getElementById(p[1]);
        var syncOther = function () {
            var on = sel.value === @json(RF::OTHER);
            other.style.display = on ? '' : 'none'; other.disabled = !on; other.required = on;
            if (!on) other.value = '';
        };
        sel.addEventListener('change', syncOther);
        window.addEventListener('load', function () {
            if (!(window.jQuery && jQuery.fn && jQuery.fn.select2)) return;
            var $s = jQuery(sel);
            $s.select2({
                width: '100%', allowClear: true, placeholder: $s.data('placeholder'), dropdownParent: jQuery(sel).closest('.farmer-entry-form, .sv-modal, form'),
                ajax: {
                    url: p[2], dataType: 'json', delay: 250, cache: true,
                    data: function (q) { return { q: q.term || '', page: q.page || 1 }; },
                    processResults: function (d) { return d; }
                }
            }).on('change', syncOther);
        });
    });
    window.grfOpenSend = function (btn) {
        var f = document.getElementById('grfSend');
        f.action = btn.getAttribute('data-url');
        document.getElementById('grfSendRef').textContent = btn.getAttribute('data-ref');
        document.getElementById('grfSendNow').textContent = btn.getAttribute('data-now-label');
        var sel = document.getElementById('grfSendTo'), now = btn.getAttribute('data-now');
        Array.prototype.forEach.call(sel.options, function (o) { o.disabled = o.value === now; });
        sel.value = Array.prototype.find.call(sel.options, function (o) { return !o.disabled; }).value;
        window.svModal ? window.svModal.open('grfSend') : f.classList.add('open');
    };
})();
</script>
@endsection
