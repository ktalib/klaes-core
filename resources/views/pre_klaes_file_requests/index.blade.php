@extends('layouts.app')

@section('page-title', 'Pre-KLAES File Requests')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/global-fileno-modal.css') }}">
<style>
  .pk-card { background:#fff; border:1px solid #e2e8f0; border-radius:14px; box-shadow:0 1px 2px rgba(15,23,42,.04); }
  .pk-label { display:block; font-size:12px; font-weight:600; color:#334155; margin-bottom:4px; }
  .pk-label .req { color:#e11d48; }
  .pk-input { width:100%; border:1px solid #cbd5e1; border-radius:8px; padding:8px 10px; font-size:13px; background:#fff; }
  .pk-input:focus { outline:none; border-color:#0d9488; box-shadow:0 0 0 3px rgba(13,148,136,.15); }
  .pk-input[disabled], .pk-input[readonly].pk-locked { background:#f1f5f9; color:#475569; cursor:not-allowed; }
  .pk-err { color:#e11d48; font-size:11.5px; margin-top:3px; }
  .pk-th { font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:#64748b; font-weight:700; padding:10px 12px; text-align:left; white-space:nowrap; background:#f8fafc; border-bottom:1px solid #e2e8f0; }
  .pk-td { padding:10px 12px; font-size:13px; color:#1e293b; border-bottom:1px solid #f1f5f9; vertical-align:top; }
  .pk-badge { display:inline-block; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; }
  .pk-HIGH { background:#ffe4e6; color:#be123c; } .pk-MEDIUM { background:#fef3c7; color:#b45309; } .pk-LOW { background:#dcfce7; color:#15803d; }
  .pk-ovl { position:fixed; inset:0; background:rgba(15,23,42,.55); z-index:1050; display:flex; align-items:center; justify-content:center; padding:16px; }
  .pk-dlg { background:#fff; border-radius:16px; width:100%; max-width:760px; max-height:92vh; display:flex; flex-direction:column; box-shadow:0 20px 50px rgba(15,23,42,.35); }
  .pk-steps { display:flex; gap:6px; padding:12px 20px; border-bottom:1px solid #e2e8f0; overflow-x:auto; }
  .pk-step { display:flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#94a3b8; white-space:nowrap; padding:4px 8px; border-radius:8px; cursor:pointer; background:none; border:0; }
  .pk-step .n { width:22px; height:22px; border-radius:999px; display:inline-flex; align-items:center; justify-content:center; background:#e2e8f0; color:#475569; font-size:11px; }
  .pk-step.on { color:#0f766e; background:#f0fdfa; } .pk-step.on .n { background:#0d9488; color:#fff; }
  .pk-step.done .n { background:#99f6e4; color:#115e59; }
  .pk-menu { position:fixed; z-index:1040; background:#fff; border:1px solid #e2e8f0; border-radius:10px; box-shadow:0 10px 30px rgba(15,23,42,.18); min-width:170px; padding:4px; }
  .pk-menu button { display:flex; align-items:center; gap:8px; width:100%; text-align:left; font-size:13px; padding:7px 10px; border-radius:7px; color:#334155; background:none; border:0; }
  .pk-menu button:hover { background:#f1f5f9; } .pk-menu button.danger { color:#be123c; } .pk-menu button.danger:hover { background:#fff1f2; }
  .pk-rv dt { font-size:11px; color:#64748b; text-transform:uppercase; letter-spacing:.03em; }
  .pk-rv dd { font-size:13px; color:#0f172a; font-weight:600; margin:1px 0 10px; word-break:break-word; }
  .pk-grid { display:grid; grid-template-columns:1fr; gap:14px; }
  @media (min-width:640px) { .pk-grid.two { grid-template-columns:1fr 1fr; } }
  .pk-span2 { grid-column:1 / -1; }
  .pk-banner { display:flex; gap:10px; align-items:flex-start; padding:10px 12px; border-radius:10px; border:1px solid; margin-bottom:8px; }
  .pk-tone-green { background:#ecfdf5; border-color:#a7f3d0; color:#065f46; }
  .pk-tone-amber { background:#fffbeb; border-color:#fde68a; color:#92400e; }
  .pk-tone-red { background:#fff1f2; border-color:#fecdd3; color:#9f1239; }
  .pk-tone-blue { background:#eff6ff; border-color:#bfdbfe; color:#1e40af; }
  .pk-tone-gray { background:#f8fafc; border-color:#e2e8f0; color:#334155; }
  .pk-tone-slate { background:#f1f5f9; border-color:#94a3b8; border-style:dashed; color:#1e293b; }   /* Not Tracked */
  .pk-tl { max-height:260px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:10px; padding:8px 10px; }
  .pk-tl-row { display:flex; gap:10px; padding:7px 0; border-bottom:1px dashed #e2e8f0; position:relative; }
  .pk-tl-row:last-child { border-bottom:0; }
  .pk-tl-dot { width:9px; height:9px; border-radius:999px; background:#0d9488; margin-top:6px; flex:none; }
  .pk-tl-pre .pk-tl-dot { background:#d97706; }
  .pk-tl-own { background:#fffbeb; border-radius:8px; padding-left:6px; padding-right:6px; }
  .pk-tl-notes { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
  .pk-chip { font-size:10.5px; font-weight:700; padding:1px 7px; border-radius:999px; background:#e2e8f0; color:#334155; }
  .pk-chip-pre { background:#fef3c7; color:#92400e; }
  .pk-chip-own { background:#0d9488; color:#fff; }
</style>
@endpush

@section('content')
@php
  $canCreate = auth()->user()->canDo('Pre-KLAES File Requests', 'create');
  $canEdit = auth()->user()->canDo('Pre-KLAES File Requests', 'edit');
  $canDelete = auth()->user()->canDo('Pre-KLAES File Requests', 'delete');
@endphp
<div class="flex-1 overflow-auto bg-gray-50" x-data="preKlaesFr()" x-init="init()">
  @include('admin.header', ['PageTitle' => $PageTitle, 'PageDescription' => $PageDescription])

  <div class="p-6 space-y-5" style="max-width:1400px;margin:0 auto">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold text-gray-900">Pre-KLAES File Requests</h1>
        <p class="text-sm text-gray-500">Capture the paper file requests made before KLAES.</p>
      </div>
      @if($canCreate)
      <button type="button" @click="openNew()" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-white text-sm font-semibold shadow-sm" style="background:#0d9488">
        <i data-lucide="plus" class="h-4 w-4"></i> Capture File Request
      </button>
      @endif
    </div>

    {{-- Stats --}}
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      @foreach([['Total captured', $stats['total'], 'database', '#0d9488'], ['This month', $stats['this_month'], 'calendar', '#2563eb'], ['High priority', $stats['high'], 'alert-triangle', '#e11d48'], ['File not in KLAES', $stats['not_in_klaes'], 'file-question', '#d97706']] as [$lbl, $val, $ic, $col])
      <div class="pk-card p-4 flex items-center gap-3">
        <div class="rounded-xl p-2.5" style="background:{{ $col }}1a"><i data-lucide="{{ $ic }}" class="h-5 w-5" style="color:{{ $col }}"></i></div>
        <div><p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">{{ $lbl }}</p><p class="text-2xl font-bold text-gray-900">{{ number_format($val) }}</p></div>
      </div>
      @endforeach
    </div>

    {{-- Filters --}}
    <form method="GET" class="pk-card p-4 grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
      <div class="md:col-span-2">
        <label class="pk-label">Search</label>
        <input type="text" name="search" value="{{ $filters['search'] ?? '' }}" class="pk-input" placeholder="Reference, file no., title, requester, purpose…">
      </div>
      <div>
        <label class="pk-label">Priority</label>
        <select name="priority" class="pk-input"><option value="">All</option>
          @foreach($priorities as $k => $v)<option value="{{ $k }}" @selected(($filters['priority'] ?? '') === $k)>{{ $v }}</option>@endforeach
        </select>
      </div>
      <div>
        <label class="pk-label">Date from</label>
        <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="pk-input">
      </div>
      <div>
        <label class="pk-label">Date to</label>
        <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="pk-input">
      </div>
      <div class="md:col-span-5 flex gap-2 justify-end">
        <a href="{{ route('pre-klaes-file-requests.index') }}" class="px-4 py-2 text-sm rounded-lg border border-gray-300 text-gray-700 bg-white">Clear</a>
        <button class="px-4 py-2 text-sm rounded-lg text-white font-semibold" style="background:#334155"><i data-lucide="filter" class="h-4 w-4 inline"></i> Filter</button>
      </div>
    </form>

    {{-- Records --}}
    <div class="pk-card" style="overflow:hidden">
      <div style="overflow-x:auto">
        <table class="w-full">
          <thead><tr>
            <th class="pk-th" style="width:56px">S/N</th>
            <th class="pk-th">Reference</th>
            <th class="pk-th">Date</th>
            <th class="pk-th">File Number / Title</th>
            <th class="pk-th">Purpose</th>
            <th class="pk-th">Requested By</th>
            <th class="pk-th">Destination</th>
            <th class="pk-th">Priority</th>
            <th class="pk-th" style="width:56px"></th>
          </tr></thead>
          <tbody>
            @forelse($records as $r)
            <tr class="hover:bg-gray-50">
              <td class="pk-td text-gray-500">{{ $records->firstItem() + $loop->index }}</td>
              <td class="pk-td font-semibold" style="white-space:nowrap">{{ $r->reference }}</td>
              <td class="pk-td" style="white-space:nowrap">{{ optional($r->request_date)->format('d M Y') }}</td>
              <td class="pk-td">
                <div class="font-semibold" style="white-space:nowrap">{{ $r->file_number }}</div>
                <div class="text-xs text-gray-500">{{ $r->file_title ?: '—' }}</div>
                @if(!empty($r->other_file_numbers))<div class="text-xs text-gray-400">Also: {{ implode(', ', $r->other_file_numbers) }}</div>@endif
                @unless($r->file_in_klaes)<span class="pk-badge" style="background:#fef3c7;color:#92400e">Not in KLAES</span>@endunless
              </td>
              <td class="pk-td">{{ $r->purpose_label ?: '—' }}@if($r->request_timeline)<div class="text-xs text-gray-500">{{ $r->request_timeline }}</div>@endif</td>
              <td class="pk-td">{{ $r->requested_by }}<div class="text-xs text-gray-500">{{ collect([$r->requester_rank, $r->requester_department])->filter()->implode(' · ') }}</div></td>
              <td class="pk-td">{{ $r->destination_department ?: '—' }}<div class="text-xs text-gray-500">{{ collect([$r->receiving_office_name, $r->receiving_officer])->filter()->implode(' · ') }}</div></td>
              <td class="pk-td">@if($r->priority)<span class="pk-badge pk-{{ $r->priority }}">{{ $priorities[$r->priority] ?? $r->priority }}</span>@else — @endif</td>
              <td class="pk-td text-right">
                <button type="button" aria-label="Actions" class="p-1.5 rounded-md hover:bg-gray-100" @click.stop="menuFor($event, {{ $r->id }})">
                  <i data-lucide="more-vertical" class="h-4 w-4 text-gray-600"></i>
                </button>
              </td>
            </tr>
            @empty
            <tr><td colspan="9" class="pk-td text-center text-gray-500" style="padding:40px">No pre-KLAES file requests captured yet.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      @if($records->hasPages())<div class="p-4 border-t border-gray-100">{{ $records->links() }}</div>@endif
    </div>
  </div>

  {{-- Row action menu (fixed, so the table's overflow never clips it) --}}
  <div class="pk-menu" x-show="menu.open" x-cloak :style="`top:${menu.y}px;left:${menu.x}px`" @click.outside="menu.open = false" @keydown.escape.window="menu.open = false">
    <button type="button" @click="view(menu.id)"><i data-lucide="eye" class="h-4 w-4"></i> View</button>
    @if($canEdit)<button type="button" @click="edit(menu.id)"><i data-lucide="pencil" class="h-4 w-4"></i> Edit</button>@endif
    @if($canDelete)<button type="button" class="danger" @click="remove(menu.id)"><i data-lucide="trash-2" class="h-4 w-4"></i> Delete</button>@endif
  </div>

  @include('pre_klaes_file_requests.partials.form_modal')
  @include('pre_klaes_file_requests.partials.view_modal')
</div>

@include('components.global-fileno-modal')
@endsection

@push('scripts')
<script>
  window.PKFR = {
    urls: { base: @json(url('pre-klaes-file-requests')), store: @json(route('pre-klaes-file-requests.store')), history: @json(route('pre-klaes-file-requests.history')), lookup: @json(url('api/file-numbers/lookup')) },
    offices: @json($offices),
    purposes: @json($purposes),
    registries: @json($registries),
    priorities: @json($priorities),
    ranks: @json($ranks),
    departments: @json($departments),
  };
</script>
<script src="{{ asset('js/global-fileno-modal.js') }}"></script>
<script src="{{ asset('js/pre-klaes-file-requests.js') }}?v={{ filemtime(public_path('js/pre-klaes-file-requests.js')) }}"></script>
@endpush
