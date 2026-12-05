@extends('layouts.app')

@section('page-title')
    {{ $PageTitle }}
@endsection

{{-- GIS › GIS Reports: the GIS dashboard (user, 2026-12-04: "nice gis dashboard, with map"). App\Services\Gis\GisDashboard;
     read-only. Reference plots (the Kano GIS import) are kept apart from the shapes drawn by hand. --}}
@push('styles')
<link rel="stylesheet" href="{{ asset('maps/vendor/maplibre-gl.css') }}">
<style>
  .gd-card { border: 1px solid #e5e7eb; border-radius: 14px; background: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
  .gd-kpi { position: relative; overflow: hidden; }
  .gd-kpi::after { content: ''; position: absolute; right: -28px; top: -28px; width: 96px; height: 96px; border-radius: 9999px; background: var(--tone); opacity: .08; }
  .gd-kpi .gd-ic { background: var(--tone-soft); color: var(--tone); }
  .gd-kpi .gd-val { color: var(--tone-dark); }
  #gd-map { height: 470px; border-radius: 12px; overflow: hidden; }
  .gd-legend { position: absolute; left: 12px; bottom: 12px; z-index: 2; background: rgba(255, 255, 255, .94); border: 1px solid #e5e7eb; border-radius: 10px; padding: 8px 10px; font-size: 12px; max-width: 240px; }
  .gd-legend .sw { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }
  .gd-mapbar { position: absolute; right: 52px; top: 10px; z-index: 2; display: flex; gap: 6px; }
  .gd-mapbar button { background: #fff; border: 1px solid #d1d5db; border-radius: 8px; padding: 5px 10px; font-size: 12px; font-weight: 600; color: #334155; }
  .gd-mapbar button.on { background: #0f172a; border-color: #0f172a; color: #fff; }
  .gd-busy { position: absolute; inset: 0; z-index: 3; display: flex; align-items: center; justify-content: center; background: rgba(255, 255, 255, .6); font-size: 13px; color: #475569; }
  .gd-tab { padding: 8px 14px; border-radius: 9999px; font-size: 13px; font-weight: 600; color: #475569; }
  .gd-tab.on { background: #0f172a; color: #fff; }
  .gd-table th { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #64748b; font-weight: 700; background: #f8fafc; padding: 10px 12px; text-align: left; white-space: nowrap; }
  .gd-table td { padding: 10px 12px; border-top: 1px solid #f1f5f9; font-size: 13px; color: #0f172a; vertical-align: middle; }
  .gd-table tr:hover td { background: #fafafa; }
  .gd-bar { height: 6px; border-radius: 9999px; background: #f1f5f9; overflow: hidden; }
  .gd-bar > span { display: block; height: 100%; border-radius: 9999px; }
  .gd-chip { display: inline-block; padding: 2px 8px; border-radius: 9999px; font-size: 11px; font-weight: 600; margin: 1px 2px 1px 0; }
  .maplibregl-popup-content { border-radius: 10px; padding: 10px 12px; font-size: 12px; }
  @media print {
    .gd-noprint, #sidebar, aside, [data-header-root] { display: none !important; }
    .gd-card { box-shadow: none; break-inside: avoid; }
  }
</style>
@endpush

@section('content')
@php
  $q = array_filter($f);
  $tones = [
      'teal' => ['#0f766e', '#ccfbf1', '#115e59'], 'blue' => ['#2563eb', '#dbeafe', '#1e40af'], 'purple' => ['#7c3aed', '#ede9fe', '#5b21b6'],
      'yellow' => ['#ca8a04', '#fef9c3', '#854d0e'], 'red' => ['#dc2626', '#fee2e2', '#991b1b'], 'slate' => ['#475569', '#e2e8f0', '#1e293b'],
  ];
  $rangeLabel = $f['from'] || $f['to']
      ? ($f['from'] ? \Carbon\Carbon::parse($f['from'])->format('d M Y') : 'the start') . ' – ' . ($f['to'] ? \Carbon\Carbon::parse($f['to'])->format('d M Y') : 'today')
      : 'all time';
  $kpis = [
      ['Shapes digitized', $cards['shapes'], 'pen-tool', 'teal', 'Drawn by hand, ' . $rangeLabel],
      ['This week', $cards['week'], 'calendar-range', 'blue', number_format($cards['today']) . ' today'],
      ['This month', $cards['month'], 'calendar', 'purple', 'Since ' . now()->startOfMonth()->format('d M')],
      ['Digitizers', $cards['digitizers'], 'users', 'yellow', number_format($cards['digitizers_month']) . ' active this month'],
      ['Layers', $cards['layers'], 'layers', 'slate', 'Top-level, reference excluded'],
      ['Reference plots', $cards['reference'], 'map', 'red', 'Kano GIS import (not counted above)'],
  ];
  $maxDig = max(1, collect($digitizers)->max('n') ?? 1);
  $deptChip = fn ($label) => collect($departments)->firstWhere('label', $label)['colour'] ?? '#64748b';
@endphp
<div class="flex-1 overflow-auto bg-gray-50">
  @include('admin.header', ['PageTitle' => $PageTitle, 'PageDescription' => $PageDescription])

  <div class="p-6 space-y-6" id="gd" data-map-url="{{ route('gis-dashboard.map', $q) }}">
    {{-- Filters --}}
    <form method="GET" action="{{ route('gis-dashboard.index') }}" class="gd-card gd-noprint p-4 flex flex-wrap items-end gap-3">
      <div>
        <label class="block text-xs font-semibold text-gray-500 mb-1" for="gd-from">From</label>
        <input type="date" id="gd-from" name="from" value="{{ $f['from'] }}" class="border border-gray-300 rounded-md px-3 py-2 text-sm">
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-500 mb-1" for="gd-to">To</label>
        <input type="date" id="gd-to" name="to" value="{{ $f['to'] }}" class="border border-gray-300 rounded-md px-3 py-2 text-sm">
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-500 mb-1" for="gd-dept">Department</label>
        <select id="gd-dept" name="dept" class="border border-gray-300 rounded-md px-3 py-2 text-sm min-w-[200px]" style="min-width:200px">
          <option value="">All departments</option>
          @foreach ($departments as $ds => $d)
            <option value="{{ $ds }}" @selected($f['dept'] === $ds)>{{ $d['label'] }}</option>
          @endforeach
        </select>
      </div>
      <div class="flex gap-2">
        <button type="submit" class="inline-flex items-center gap-2 bg-gray-900 text-white text-sm font-semibold rounded-md px-4 py-2 hover:bg-gray-800">
          <i data-lucide="filter" class="h-4 w-4"></i> Apply
        </button>
        @if ($q)
          <a href="{{ route('gis-dashboard.index') }}" class="inline-flex items-center gap-2 border border-gray-300 bg-white text-sm font-semibold rounded-md px-4 py-2 text-gray-700 hover:bg-gray-50">
            <i data-lucide="rotate-ccw" class="h-4 w-4"></i> Reset
          </a>
        @endif
      </div>
      <div class="flex gap-2 ml-auto">
        @foreach (['7' => '7 days', '30' => '30 days', '90' => '90 days'] as $n => $lbl)
          <a href="{{ route('gis-dashboard.index', array_filter(['from' => now()->subDays($n - 1)->toDateString(), 'to' => now()->toDateString(), 'dept' => $f['dept']])) }}"
             class="text-xs font-semibold rounded-full px-3 py-1.5 border {{ $f['from'] === now()->subDays($n - 1)->toDateString() && $f['to'] === now()->toDateString() ? 'bg-gray-900 text-white border-gray-900' : 'border-gray-300 text-gray-600 bg-white hover:bg-gray-50' }}">{{ $lbl }}</a>
        @endforeach
        <button type="button" onclick="window.print()" class="inline-flex items-center gap-1 text-xs font-semibold rounded-full px-3 py-1.5 border border-gray-300 text-gray-600 bg-white hover:bg-gray-50">
          <i data-lucide="printer" class="h-3.5 w-3.5"></i> Print
        </button>
      </div>
    </form>

    {{-- Cards --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-6">
      @foreach ($kpis as [$label, $value, $icon, $tone, $hint])
        @php [$c, $soft, $dark] = $tones[$tone]; @endphp
        <div class="gd-card gd-kpi p-5" style="--tone: {{ $c }}; --tone-soft: {{ $soft }}; --tone-dark: {{ $dark }}">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $label }}</div>
              <div class="gd-val mt-2 text-3xl font-bold">{{ number_format($value) }}</div>
            </div>
            <span class="gd-ic flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg"><i data-lucide="{{ $icon }}" class="h-5 w-5"></i></span>
          </div>
          <div class="mt-2 text-xs text-gray-500">{{ $hint }}</div>
        </div>
      @endforeach
    </div>

    {{-- Map + departments --}}
    <div class="grid gap-6 xl:grid-cols-3">
      <div class="gd-card p-4 xl:col-span-2">
        <div class="flex items-center justify-between mb-3">
          <div>
            <h2 class="text-base font-bold text-gray-900">Map of digitized work</h2>
            <p class="text-xs text-gray-500" id="gd-map-note">Shapes drawn on the KLAES maps, coloured by department. Grey dots: reference plots.</p>
          </div>
        </div>
        <div class="relative">
          <div id="gd-map"></div>
          <div class="gd-mapbar gd-noprint">
            <button type="button" data-base="light" class="on">Map</button>
            <button type="button" data-base="imagery">Imagery</button>
            <button type="button" data-ref class="on" title="Show or hide the Kano GIS reference plots">Reference</button>
          </div>
          <div class="gd-legend">
            @foreach ($departments as $ds => $d)
              @if (collect($byDept)->firstWhere('dataset', $ds))
                <div><span class="sw" style="background: {{ $d['colour'] }}"></span>{{ $d['label'] }}</div>
              @endif
            @endforeach
            <div><span class="sw" style="background:#94a3b8;border-radius:9999px"></span>Reference plots (Kano GIS)</div>
          </div>
          <div class="gd-busy" id="gd-busy">Loading the map…</div>
        </div>
      </div>

      <div class="gd-card p-4">
        <h2 class="text-base font-bold text-gray-900">By department</h2>
        <p class="text-xs text-gray-500 mb-2">Shapes drawn, {{ $rangeLabel }}</p>
        @if (count($byDept))
          <div id="gd-donut"></div>
          <div class="space-y-3 mt-2">
            @php $maxDept = max(1, collect($byDept)->max('n')); @endphp
            @foreach ($byDept as $d)
              <div>
                <div class="flex items-center justify-between text-sm">
                  <span class="font-semibold text-gray-800"><span class="inline-block w-2.5 h-2.5 rounded-sm mr-2" style="background: {{ $d['colour'] }}"></span>{{ $d['label'] }}</span>
                  <span class="font-bold text-gray-900">{{ number_format($d['n']) }}</span>
                </div>
                <div class="gd-bar mt-1"><span style="width: {{ round($d['n'] / $maxDept * 100) }}%; background: {{ $d['colour'] }}"></span></div>
                <div class="text-xs text-gray-500 mt-1">{{ number_format($d['polygon']) }} polygons · {{ number_format($d['line']) }} lines · {{ number_format($d['point']) }} points</div>
              </div>
            @endforeach
          </div>
        @else
          <div class="text-sm text-gray-500 py-10 text-center">Nothing drawn in this range.</div>
        @endif
      </div>
    </div>

    {{-- Trend --}}
    <div class="gd-card p-4">
      <div class="flex items-center justify-between">
        <div>
          <h2 class="text-base font-bold text-gray-900">Daily digitizing</h2>
          <p class="text-xs text-gray-500">Shapes drawn per day, {{ \Carbon\Carbon::parse($trend['days'][0])->format('d M Y') }} – {{ \Carbon\Carbon::parse(end($trend['days']))->format('d M Y') }}</p>
        </div>
      </div>
      <div id="gd-trend"></div>
    </div>

    {{-- Reports --}}
    <div class="gd-card p-4" x-data="{ tab: 'people' }">
      <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
        <div class="flex flex-wrap gap-1 gd-noprint">
          <button type="button" class="gd-tab" :class="tab === 'people' && 'on'" @click="tab = 'people'">Digitizing output ({{ count($digitizers) }})</button>
          <button type="button" class="gd-tab" :class="tab === 'layers' && 'on'" @click="tab = 'layers'">Layers ({{ count($layers) }})</button>
          <button type="button" class="gd-tab" :class="tab === 'overlaps' && 'on'" @click="tab = 'overlaps'">Overlap reports ({{ count($overlaps) }})</button>
        </div>
        <button type="button" class="gd-noprint inline-flex items-center gap-2 border border-gray-300 bg-white text-sm font-semibold rounded-md px-3 py-1.5 text-gray-700 hover:bg-gray-50" @click="window.gdExport(tab)">
          <i data-lucide="download" class="h-4 w-4"></i> Export to Excel (CSV)
        </button>
      </div>

      <div x-show="tab === 'people'" class="overflow-x-auto">
        <table class="gd-table w-full" id="gd-t-people">
          <thead><tr><th>S/N</th><th>Digitizer</th><th>Department</th><th>Shapes</th><th>Polygons</th><th>Lines</th><th>Points</th><th>Days active</th><th>Per day</th><th>First</th><th>Last</th></tr></thead>
          <tbody>
            @forelse ($digitizers as $i => $d)
              <tr>
                <td class="text-gray-500">{{ $i + 1 }}</td>
                <td>
                  <div class="font-semibold">{{ $d['who'] }}</div>
                  @if ($d['portal'])<div class="text-xs text-gray-500">Surveyor portal</div>@endif
                </td>
                <td>@foreach ($d['departments'] as $dep)<span class="gd-chip" style="background: {{ $deptChip($dep) }}1a; color: {{ $deptChip($dep) }}">{{ $dep }}</span>@endforeach</td>
                <td style="min-width:140px">
                  <div class="font-bold">{{ number_format($d['n']) }}</div>
                  <div class="gd-bar mt-1"><span style="width: {{ round($d['n'] / $maxDig * 100) }}%; background:#0f766e"></span></div>
                </td>
                <td>{{ number_format($d['polygons']) }}</td>
                <td>{{ number_format($d['lines']) }}</td>
                <td>{{ number_format($d['points']) }}</td>
                <td>{{ number_format($d['days']) }}</td>
                <td>{{ $d['per_day'] }}</td>
                <td class="whitespace-nowrap">{{ $d['first_at'] }}</td>
                <td class="whitespace-nowrap">{{ $d['last_at'] }}</td>
              </tr>
            @empty
              <tr><td colspan="11" class="text-center text-gray-500 py-8">Nobody drew a shape in this range.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>

      <div x-show="tab === 'layers'" x-cloak class="overflow-x-auto">
        <table class="gd-table w-full" id="gd-t-layers">
          <thead><tr><th>S/N</th><th>Layer</th><th>Department</th><th>Type</th><th>Shapes{{ $f['from'] || $f['to'] ? ' (in range)' : '' }}</th><th>Last drawn</th><th>Made by</th></tr></thead>
          <tbody>
            @forelse ($layers as $i => $l)
              <tr>
                <td class="text-gray-500">{{ $i + 1 }}</td>
                <td><span class="inline-block w-2.5 h-2.5 rounded-sm mr-2" style="background: {{ $l['colour'] }}"></span><span class="font-semibold">{{ $l['name'] }}</span>@if ($l['general'])<span class="gd-chip ml-1" style="background:#f1f5f9;color:#475569">General</span>@endif</td>
                <td>{{ $l['department'] }}</td>
                <td>{{ $l['type'] }}</td>
                <td class="font-bold">{{ number_format($l['n']) }}</td>
                <td class="whitespace-nowrap">{{ $l['last_at'] ?: '—' }}</td>
                <td>{{ $l['made_by'] }}</td>
              </tr>
            @empty
              <tr><td colspan="7" class="text-center text-gray-500 py-8">No layers.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>

      <div x-show="tab === 'overlaps'" x-cloak class="overflow-x-auto">
        <table class="gd-table w-full" id="gd-t-overlaps">
          <thead><tr><th>S/N</th><th>Date</th><th>File Number</th><th>Plot No.</th><th>Layer</th><th>Area (m²)</th><th>Overlaps found</th><th>Overlap?</th><th>Recorded by</th></tr></thead>
          <tbody>
            @forelse ($overlaps as $i => $o)
              <tr>
                <td class="text-gray-500">{{ $i + 1 }}</td>
                <td class="whitespace-nowrap">{{ $o['when'] }}</td>
                <td class="font-semibold">{{ $o['file_number'] }}</td>
                <td>{{ $o['plot_no'] }}</td>
                <td>{{ $o['layer_name'] }}</td>
                <td>{{ $o['area_sqm'] !== null ? number_format((float) $o['area_sqm'], 2) : '' }}</td>
                <td>{{ $o['detected_count'] }}</td>
                <td>
                  @php $yes = in_array(strtolower((string) $o['answer']), ['yes', 'y', '1'], true); @endphp
                  <span class="gd-chip" style="background: {{ $yes ? '#fee2e2' : '#dcfce7' }}; color: {{ $yes ? '#991b1b' : '#166534' }}">{{ $o['answer'] ?: '—' }}</span>
                </td>
                <td>{{ $o['created_by_name'] }}</td>
              </tr>
            @empty
              <tr><td colspan="9" class="text-center text-gray-500 py-8">No overlap reports yet. They are recorded when a plot saved on the map overlaps another.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('maps/vendor/maplibre-gl.js') }}"></script>
<script src="{{ asset('maps/vendor/pmtiles.js') }}"></script>
<script>
  window.GD = {
    trend: @json($trend),
    byDept: @json($byDept),
    exportName: @json('GIS-report-dashboard-' . ($f['from'] ?: 'all') . '-' . ($f['to'] ?: now()->toDateString())),
  };
</script>
<script src="{{ asset('js/gis-dashboard.js') }}?v={{ filemtime(public_path('js/gis-dashboard.js')) }}"></script>
@endpush
