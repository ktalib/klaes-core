@extends('layouts.app')

@section('content')
@php
  $cfcType = $types[$type];
  $cfcSheet = $cfcType['sheet'];
  // Re-open the card after a refused save, with what was typed (keyed on check_type: an Out of Design entry may
  // have no file number).
  $cfcOld = old('check_type') !== null ? [
      'id' => old('_check_id'), 'tp_no' => old('tp_no'), 'tp_no_other' => old('tp_no_other'),
      'utm_sheet' => old('utm_sheet'), 'utm_sheet_other' => old('utm_sheet_other'),
      'layout_name' => old('layout_name'), 'layout_name_other' => old('layout_name_other'),
      'file_number' => old('file_number'), 'file_indexing_id' => old('file_indexing_id'),
      'land_use' => old('land_use'), 'land_use_other' => old('land_use_other'), 'plot_no' => old('plot_no'), 'layout_plot_no' => old('layout_plot_no'), 'file_title' => old('file_title'),
      'entry_mode' => old('entry_mode'), 'design_status' => old('design_status'),
  ] : null;
@endphp
<div class="flex-1 overflow-auto bg-gray-50">
  @include('admin.header', ['PageTitle' => '1st Charting Check', 'PageDescription' => 'Cadastral Information: plots already charted, entered once per file.'])

  <div class="p-6 space-y-5" x-data="cfcPage(@js([
        'type' => $type, 'sheet' => $cfcSheet, 'tpNos' => $tpNos, 'layoutNames' => $layoutNames, 'landUses' => $landUses,
        'modes' => ! empty($cfcType['modes']), 'start' => request()->boolean('start'),
        'sheets' => collect($sheets)->pluck('label')->all(),
        'lookupUrl' => route('cadastral-dept.first-charting-check.lookup'),
        'filesUrl' => route('cadastral-dept.first-charting-check.files'),
        'sharedPlanUrl' => route('cadastral-dept.first-charting-check.shared-plan'),
        'storeUrl' => route('cadastral-dept.first-charting-check.store'),
        'updateUrl' => route('cadastral-dept.first-charting-check.update', ['check' => '__ID']),
        'old' => $cfcOld,
      ]))">
    @include('cadastral_dept.partials._nav')

    @if (! $installed)
      <div class="rounded-lg border border-yellow-200 bg-yellow-50 px-4 py-3 text-sm text-yellow-900">
        The 1st Charting Check table has not been created yet, so entries cannot be saved.
      </div>
    @endif

    {{-- Direct Allocation (Composite Plan) / Conversion (?type=) --}}
    <div class="flex flex-wrap items-center gap-2">
      @foreach ($types as $tKey => $t)
        <a href="{{ route('cadastral-dept.first-charting-check.index', ['type' => $tKey] + (! empty($t['modes']) ? ['start' => 1] : [])) }}"
           class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-semibold border {{ $type === $tKey ? 'bg-rose-600 text-white border-rose-600' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50' }}">
          {{ $t['label'] }}
          <span class="text-xs px-2 rounded-full {{ $type === $tKey ? 'bg-white text-rose-700' : 'bg-gray-100 text-gray-600' }}">{{ (int) ($counts[$tKey] ?? 0) }}</span>
        </a>
      @endforeach
    </div>

    <div class="rounded-xl border border-gray-200 bg-white">
      <div class="flex flex-wrap items-center justify-between gap-3 p-4 border-b border-gray-100">
        <form method="GET" class="flex items-center gap-2">
          <input type="hidden" name="type" value="{{ $type }}">
          <input type="text" name="q" value="{{ $search }}" placeholder="Search file no., title, plot, layout…" class="w-72 rounded-lg border border-gray-300 px-3 py-2 text-sm">
          <button class="px-3 py-2 rounded-lg border border-gray-300 bg-white text-sm font-semibold text-gray-700 hover:bg-gray-50"><i data-lucide="search" class="w-4 h-4 inline"></i></button>
          @if ($search !== '')<a href="{{ route('cadastral-dept.first-charting-check.index', ['type' => $type]) }}" class="text-sm text-gray-500 hover:underline">Clear</a>@endif
        </form>
        @if ($installed)
          <button type="button" @click="openNew()" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-green-700 text-white text-sm font-bold">
            <i data-lucide="plus" class="w-4 h-4"></i> New {{ $cfcType['label'] }} entry
          </button>
        @endif
      </div>

      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50 text-xs uppercase text-gray-500">
            <tr>
              <th class="px-3 py-2 text-left">S/N</th>
              <th class="px-3 py-2 text-left">{{ $cfcSheet ? 'UTM / Topo Sheet' : 'TP No.' }}</th>
              <th class="px-3 py-2 text-left">Layout Name</th>
              <th class="px-3 py-2 text-left">File No.</th>
              <th class="px-3 py-2 text-left">File Title</th>
              <th class="px-3 py-2 text-left">Land Use</th>
              <th class="px-3 py-2 text-left">Plot No. <span class="normal-case font-normal">(Layout)</span></th>
              <th class="px-3 py-2 text-left">Plot No. <span class="normal-case font-normal">(records)</span></th>
              <th class="px-3 py-2 text-left">Entered</th>
              <th class="px-3 py-2"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            @forelse ($rows ?? [] as $row)
              <tr class="hover:bg-gray-50">
                <td class="px-3 py-2 text-gray-500">{{ $rows->firstItem() + $loop->index }}</td>
                <td class="px-3 py-2">{{ $cfcSheet ? $row->utm_sheet : $row->tp_no }}</td>
                <td class="px-3 py-2">{{ $row->layout_name }}</td>
                <td class="px-3 py-2 font-mono font-semibold whitespace-nowrap">{{ $row->file_number ?: '—' }}
                  @if ($row->entry_mode)
                    <div class="font-sans font-normal text-[11px] text-gray-500">{{ \App\Models\CadastralDept\CadastralFirstChartingCheck::ENTRY_MODES[$row->entry_mode] ?? $row->entry_mode }}{{ $row->design_status ? ' · ' . (\App\Models\CadastralDept\CadastralFirstChartingCheck::DESIGN[$row->design_status] ?? $row->design_status) : '' }}</div>
                  @endif
                </td>
                <td class="px-3 py-2">{{ $row->file_title }}</td>
                <td class="px-3 py-2">{{ $row->land_use }}</td>
                <td class="px-3 py-2">{{ $row->layout_plot_no }}</td>
                <td class="px-3 py-2">{{ $row->plot_no }}</td>
                <td class="px-3 py-2 text-xs text-gray-500 whitespace-nowrap">{{ optional($row->created_at)->format('d/m/Y H:i') }}<br>{{ $row->creator?->name }}</td>
                <td class="px-3 py-2 text-right">
                  <div class="relative inline-block text-left" x-data="{ open: false }" @click.outside="open = false">
                    <button type="button" @click.stop="open = !open" aria-label="Actions" class="inline-flex items-center justify-center w-8 h-8 rounded-full text-gray-600 hover:bg-gray-100"><i data-lucide="more-vertical" class="w-5 h-5"></i></button>
                    <div x-show="open" x-cloak class="absolute right-0 z-20 mt-1 w-40 rounded-lg border border-gray-200 bg-white shadow-lg py-1 text-left">
                      <button type="button" @click="open = false; openEdit(@js($row->only(['id', 'tp_no', 'utm_sheet', 'layout_name', 'file_number', 'file_indexing_id', 'land_use', 'plot_no', 'layout_plot_no', 'file_title', 'entry_mode', 'design_status']) + ['plan_url' => optional($plans->get($row->id))->url, 'plan_name' => optional($plans->get($row->id))->original_name, 'plan_mime' => optional($plans->get($row->id))->mime, 'plan_shared' => (bool) optional($plans->get($row->id))->shared, 'plan_from' => optional($plans->get($row->id))->from]))"
                              class="w-full flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50"><i data-lucide="pencil" class="w-4 h-4"></i> Edit</button>
                      @if ($plans->get($row->id)?->url)
                        <a href="{{ $plans->get($row->id)->url }}" target="_blank" rel="noopener" @click="open = false"
                           class="w-full flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50"><i data-lucide="file-image" class="w-4 h-4"></i> View plan</a>
                      @endif
                      <form method="POST" action="{{ route('cadastral-dept.first-charting-check.destroy', $row->id) }}"
                            data-confirm-title="Delete this entry?" data-confirm="The 1st Charting Check for {{ $row->fileLabel() }} is deleted.">
                        @csrf @method('DELETE')
                        <button class="w-full flex items-center gap-2 px-3 py-2 text-sm text-red-700 hover:bg-red-50"><i data-lucide="trash-2" class="w-4 h-4"></i> Delete</button>
                      </form>
                    </div>
                  </div>
                </td>
              </tr>
            @empty
              <tr><td colspan="10" class="px-3 py-8 text-center text-gray-500">No {{ $cfcType['label'] }} entries{{ $search !== '' ? ' match the search' : ' yet' }}.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      @if ($rows && $rows->hasPages())
        <div class="p-4 border-t border-gray-100">{{ $rows->links() }}</div>
      @endif
    </div>

    {{-- Composite Plan (user, 2026-12-01): NEW CHECKING or CAPTURE EXISTING first. --}}
    <div x-show="ask" x-cloak class="fixed inset-0 z-40 flex items-center justify-center bg-black bg-opacity-40 p-4" @click.self="ask = false" @keydown.escape.window="ask = false">
      <div class="w-full max-w-md rounded-xl bg-white shadow-xl" @click.stop>
        <div class="flex items-center justify-between px-5 py-3 border-b border-gray-100">
          <div>
            <div class="text-base font-bold text-gray-800">1st Charting Check</div>
            <div class="text-xs text-gray-500">{{ $cfcType['label'] }} · what are you entering?</div>
          </div>
          <button type="button" @click="ask = false" aria-label="Close" class="text-gray-400 hover:text-gray-600 text-2xl leading-none">&times;</button>
        </div>
        <div class="p-5 grid grid-cols-2 gap-3">
          <button type="button" @click="startCard('new')" class="rounded-lg border-2 border-emerald-600 bg-emerald-50 px-3 py-4 text-left hover:bg-emerald-100">
            <div class="font-bold text-emerald-800">NEW CHECKING</div>
            <div class="mt-1 text-xs text-emerald-900">A plot checked now: say whether it is on the Layout Plan.</div>
          </button>
          <button type="button" @click="startCard('existing')" class="rounded-lg border-2 border-sky-600 bg-sky-50 px-3 py-4 text-left hover:bg-sky-100">
            <div class="font-bold text-sky-800">CAPTURE EXISTING</div>
            <div class="mt-1 text-xs text-sky-900">A plot already checked: enter its details.</div>
          </button>
        </div>
      </div>
    </div>

    {{-- The data entry card --}}
    <div x-show="show" x-cloak class="fixed inset-0 z-40 flex items-center justify-center bg-black bg-opacity-40 p-4" @click.self="show = false" @keydown.escape.window="show = false">
      <form method="POST" enctype="multipart/form-data" :action="form.id ? updateUrl.replace('__ID', form.id) : storeUrl" @click.stop @submit="checkSubmit($event)"
            class="w-full max-w-lg rounded-xl bg-white shadow-xl max-h-full overflow-y-auto">
        @csrf
        <input type="hidden" name="_method" :value="form.id ? 'PUT' : 'POST'">
        <input type="hidden" name="_check_id" :value="form.id || ''">
        <input type="hidden" name="check_type" value="{{ $type }}">
        <input type="hidden" name="file_indexing_id" :value="form.file_indexing_id || ''">
        <input type="hidden" name="entry_mode" :value="form.entry_mode || ''">

        <div class="flex items-center justify-between px-5 py-3 border-b border-gray-100">
          <div>
            <div class="text-base font-bold text-gray-800">1st Charting Check</div>
            <div class="text-xs text-gray-500">{{ $cfcType['label'] }} · <span x-text="form.id ? 'Edit entry' : 'New entry'"></span><span x-show="form.entry_mode" x-text="' · ' + (form.entry_mode === 'new' ? 'New Checking' : 'Capture Existing')" class="font-semibold text-gray-700"></span></div>
          </div>
          <button type="button" @click="show = false" aria-label="Close" class="text-gray-400 hover:text-gray-600 text-2xl leading-none">&times;</button>
        </div>

        <div class="p-5 space-y-3 text-sm">
          @if (! empty($cfcType['modes']))
            <fieldset x-show="form.entry_mode === 'new'" :disabled="form.entry_mode !== 'new'" class="rounded-lg border border-emerald-200 bg-emerald-50 p-3">
              <legend class="px-1 text-xs font-semibold uppercase text-emerald-800">The plot <span class="text-red-600">*</span></legend>
              <div class="grid grid-cols-2 gap-2">
                <label class="flex items-start gap-2 rounded-md bg-white border border-gray-200 px-2 py-2 cursor-pointer">
                  <input type="radio" name="design_status" value="on" x-model="form.design_status" :required="form.entry_mode === 'new'" class="mt-0.5">
                  <span><span class="font-semibold">On the Design</span><span class="block text-xs text-gray-500">On the Layout Plan</span></span>
                </label>
                <label class="flex items-start gap-2 rounded-md bg-white border border-gray-200 px-2 py-2 cursor-pointer">
                  <input type="radio" name="design_status" value="out" x-model="form.design_status" class="mt-0.5">
                  <span><span class="font-semibold">Out of Design</span><span class="block text-xs text-gray-500">Not on the Layout Sheet / Plan</span></span>
                </label>
              </div>
              {{-- Out of Design = not on the sheet (user, 2026-12-01): nothing below is required then. --}}
              <p x-show="outOfDesign" class="mt-2 text-xs text-emerald-900">Not on the sheet: every field below is optional. Fill in what is known.</p>
            </fieldset>
          @endif
          @if ($cfcSheet)
            <label class="block">
              <span class="text-xs font-semibold uppercase text-gray-500">UTM / Topo Sheet <span class="text-red-600">*</span></span>
              @include('cadastral_dept.first_charting_check._combo', ['field' => 'utm_sheet', 'name' => 'utm_sheet', 'items' => 'sheetOpts', 'placeholder' => 'Select the sheet', 'onPick' => 'planFor()'])
              <input x-show="form.utm_sheet === '__other'" :disabled="form.utm_sheet !== '__other'" :required="form.utm_sheet === '__other'"
                     type="text" name="utm_sheet_other" x-model="form.utm_sheet_other" @change="planFor()" placeholder="Specify the sheet" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
          @else
            <label class="block">
              <span class="text-xs font-semibold uppercase text-gray-500">TP No. <span x-show="!outOfDesign" class="text-red-600">*</span></span>
              @include('cadastral_dept.first_charting_check._combo', ['field' => 'tp_no', 'name' => 'tp_no', 'items' => 'tpOpts', 'placeholder' => 'Select the TP No.', 'onPick' => 'tpPicked(); planFor()'])
              <input x-show="form.tp_no === '__other'" :disabled="form.tp_no !== '__other'" :required="form.tp_no === '__other' && !outOfDesign"
                     type="text" name="tp_no_other" x-model="form.tp_no_other" @change="planFor()" placeholder="Specify the TP No." class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
          @endif

          <label class="block">
            <span class="text-xs font-semibold uppercase text-gray-500">Layout Name <span x-show="!outOfDesign" class="text-red-600">*</span></span>
            {{-- Filled from the TP No. register when the TP No. carries a name; locked then. --}}
            <input x-show="layoutLocked" type="text" :value="form.layout_name" readonly class="mt-1 w-full rounded-lg border border-gray-200 bg-gray-100 px-3 py-2">
            <input x-show="layoutLocked" type="hidden" name="layout_name" :value="form.layout_name" :disabled="!layoutLocked">
            <div x-show="!layoutLocked">
              @include('cadastral_dept.first_charting_check._combo', ['field' => 'layout_name', 'name' => 'layout_name', 'items' => 'layoutOpts', 'placeholder' => 'Select the layout', 'hiddenAttrs' => ':disabled="layoutLocked"'])
            </div>
            <input x-show="!layoutLocked && form.layout_name === '__other'" :disabled="layoutLocked || form.layout_name !== '__other'" :required="!layoutLocked && form.layout_name === '__other' && !outOfDesign"
                   type="text" name="layout_name_other" x-model="form.layout_name_other" placeholder="Specify the layout name" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2">
          </label>

          <div>
            <span class="text-xs font-semibold uppercase text-gray-500">File No.{{ $cfcSheet ? ' (CON / SLTR)' : '' }} <span x-show="!outOfDesign" class="text-red-600">*</span></span>
            <input type="hidden" name="file_number" :value="form.file_number">
            @if ($cfcSheet)
              {{-- Conversion (user, 2026-12-01): a drop-down of CON- and SLTR- files only, searched as typed (first 50). --}}
              <div x-data="{ open: false, q: '', items: [], busy: false, t: null,
                             async load() { this.busy = true; try { const u = new URL(filesUrl, window.location.origin); u.searchParams.set('type', type); u.searchParams.set('q', this.q.trim());
                               this.items = await (await fetch(u, { headers: { Accept: 'application/json' } })).json(); } catch (e) { this.items = []; } this.busy = false; },
                             typed() { clearTimeout(this.t); this.t = setTimeout(() => this.load(), 250); } }"
                   @keydown.escape.stop="open = false" @click.outside="open = false" class="mt-1">
                <button type="button" @click="open = !open; if (open) { q = ''; load(); $nextTick(() => $refs.fq.focus()); }"
                        class="w-full flex items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-left hover:bg-gray-50">
                  <span class="font-mono font-semibold truncate" :class="form.file_number ? 'text-gray-800' : 'text-gray-400'" x-text="form.file_number || 'Select file number'"></span>
                  <i data-lucide="chevron-down" class="w-4 h-4 text-gray-500 flex-none"></i>
                </button>
                <div x-show="open" style="display:none" class="mt-1 rounded-lg border border-gray-300 bg-white shadow-sm">
                  <div class="p-2 border-b border-gray-100">
                    <input x-ref="fq" x-model="q" @input="typed()" @keydown.enter.prevent="if (items.length) { open = false; picked(items[0].v, '') }" type="text" autocomplete="off"
                           placeholder="Search CON- / SLTR- file number or title…" class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm">
                  </div>
                  <ul class="max-h-56 overflow-y-auto py-1 text-sm">
                    <li x-show="busy" class="px-3 py-1.5 text-gray-500">Searching…</li>
                    <template x-for="o in items" :key="o.v">
                      <li><button type="button" @click="open = false; picked(o.v, '')" class="w-full text-left px-3 py-1.5 hover:bg-gray-100"
                                  :class="o.v === form.file_number ? 'bg-gray-100 font-semibold' : ''" x-text="o.t"></button></li>
                    </template>
                    <li x-show="!busy && !items.length" class="px-3 py-1.5 text-gray-500">No CON- or SLTR- file matches.</li>
                    {{-- No check on the file number (user, 2026-12-01): one that is in neither list can be typed in. --}}
                    <li x-show="!busy && q.trim() && !items.some(o => o.v.toUpperCase() === q.trim().toUpperCase())">
                      <button type="button" @click="open = false; picked(q.trim(), '')" class="w-full text-left px-3 py-1.5 font-semibold text-emerald-700 hover:bg-emerald-50"
                              x-text="'Use ' + q.trim() + ' as typed'"></button>
                    </li>
                    <li x-show="!busy && items.length === 50" class="px-3 py-1.5 text-xs text-gray-400">First 50 shown: type more to narrow.</li>
                  </ul>
                </div>
              </div>
            @else
              <button type="button" @click="pickFile()" class="mt-1 w-full flex items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-left hover:bg-gray-50">
                <span class="font-mono font-semibold" :class="form.file_number ? 'text-gray-800' : 'text-gray-400'" x-text="form.file_number || 'Select file number'"></span>
                <i data-lucide="search" class="w-4 h-4 text-gray-500"></i>
              </button>
            @endif
            <div x-show="loading" class="mt-1 text-xs text-gray-500">Looking up the file…</div>
            <div x-show="note" class="mt-1 text-xs" :class="noteBad ? 'text-red-700' : 'text-amber-700'" x-text="note"></div>
          </div>

          {{-- File Title follows the File No. (user, 2026-12-01). --}}
          <label class="block">
            <span class="text-xs font-semibold uppercase text-gray-500">File Title</span>
            <input type="text" name="file_title" x-model="form.file_title" :readonly="filled.file_title" :class="filled.file_title ? 'bg-gray-100 border-gray-200' : 'border-gray-300'" class="mt-1 w-full rounded-lg border px-3 py-2">
          </label>
          <label class="block">
            <span class="text-xs font-semibold uppercase text-gray-500">Land Use</span>
            {{-- A drop-down (user, 2026-12-01), filled and locked when the records hold the land use. --}}
            <input x-show="filled.land_use" type="text" :value="form.land_use" readonly class="mt-1 w-full rounded-lg border border-gray-200 bg-gray-100 px-3 py-2">
            <input x-show="filled.land_use" type="hidden" name="land_use" :value="form.land_use" :disabled="!filled.land_use">
            <div x-show="!filled.land_use">
              @include('cadastral_dept.first_charting_check._combo', ['field' => 'land_use', 'name' => 'land_use', 'items' => 'landUseOpts', 'placeholder' => 'Select the land use', 'hiddenAttrs' => ':disabled="filled.land_use"'])
            </div>
            <input x-show="!filled.land_use && form.land_use === '__other'" :disabled="filled.land_use || form.land_use !== '__other'" :required="!filled.land_use && form.land_use === '__other'"
                   type="text" name="land_use_other" x-model="form.land_use_other" placeholder="Specify the land use" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2">
          </label>
          {{-- Two plot numbers (user, 2026-12-01): as seen on the Layout, typed and required; then the one backfilled from
               the records, as before, which may be blank. Side by side, one row (user, 2026-12-01). --}}
          <div class="grid grid-cols-2 gap-3">
            <label class="block">
              <span class="text-xs font-semibold uppercase text-gray-500">Plot No. <span class="normal-case font-normal">(as seen on the Layout)</span> <span x-show="!outOfDesign" class="text-red-600">*</span></span>
              <input type="text" name="layout_plot_no" x-model="form.layout_plot_no" :required="!outOfDesign" maxlength="100" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="block">
              <span class="text-xs font-semibold uppercase text-gray-500">Plot No. <span class="normal-case font-normal">(backfilled from the records)</span></span>
              <input type="text" name="plot_no" x-model="form.plot_no" :readonly="filled.plot_no" :class="filled.plot_no ? 'bg-gray-100 border-gray-200' : 'border-gray-300'" :placeholder="filled.plot_no ? '' : 'Not in the records'" class="mt-1 w-full rounded-lg border px-3 py-2">
            </label>
          </div>
          {{-- The plan (user, 2026-12-01): filed into the file's EDMS folder (Cadastral Registry) as a scan. --}}
          <div>
            <span class="text-xs font-semibold uppercase text-gray-500">Plan <span class="normal-case font-normal text-gray-400">(PDF, JPG or PNG, up to 10 MB)</span></span>
            @if ($canUploadPlan)
              {{-- One plan per TP No. / sheet (user, 2026-12-01): a plan already uploaded on it is used, with a preview; no new upload needed. --}}
              <div x-show="!form.plan_url && form.shared_plan" class="mt-1 rounded-lg border border-emerald-200 bg-emerald-50 p-2 text-xs text-emerald-900">
                Plan already on this <span x-text="sheet ? 'sheet' : 'TP No.'"></span>: <a :href="form.shared_plan && form.shared_plan.url" target="_blank" rel="noopener" class="font-semibold underline" x-text="form.shared_plan && (form.shared_plan.name || 'View plan')"></a>
                <span x-text="form.shared_plan && form.shared_plan.from ? '(uploaded with ' + form.shared_plan.from + ')' : ''"></span>. <span x-text="form.pick_url ? 'The plan you chose below is used for this entry instead.' : 'It is used for this entry; upload only if this plot needs a different plan.'"></span>
              </div>
              <template x-if="previewUrl()">
                <div class="mt-2 rounded-lg border border-gray-200 bg-gray-50 overflow-hidden">
                  <div class="px-2 py-1 text-[11px] font-semibold uppercase text-gray-500" x-text="form.pick_url ? 'Preview: the plan you chose' : 'Preview'"></div>
                  <template x-if="previewIsImage()"><img :src="previewUrl()" alt="Plan preview" class="w-full max-h-80 object-contain bg-white"></template>
                  <template x-if="!previewIsImage()"><iframe :src="previewUrl()" title="Plan preview" class="w-full h-80 bg-white"></iframe></template>
                </div>
              </template>
              <div x-show="form.plan_url" class="mt-1 text-xs text-gray-600">Current plan: <a :href="form.plan_url" target="_blank" rel="noopener" class="font-semibold text-emerald-700 underline" x-text="form.plan_name || 'View plan'"></a>. A new upload replaces it (the old one stays in EDMS).</div>
              <input type="file" name="plan" x-ref="planInput" @change="previewPick($event)" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                     class="mt-1 block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-emerald-50 file:px-3 file:py-2 file:font-semibold file:text-emerald-700 hover:file:bg-emerald-100 rounded-lg border border-gray-300">
              <p class="mt-1 text-xs text-gray-500">Filed into the file's EDMS folder (Cadastral Registry). An indexed file's plan shows in Scan Upload and Page Typing; a file not indexed yet keeps it with this entry.</p>
            @else
              <p class="mt-1 text-xs text-amber-700">Plan upload is not installed yet.</p>
            @endif
          </div>
        </div>

        <div x-show="missing" class="px-5 pb-2 text-xs text-red-700" x-text="missing"></div>
        <div class="flex justify-end gap-2 px-5 py-3 border-t border-gray-100">
          <button type="button" @click="show = false" class="px-4 py-2 rounded-lg border border-gray-300 bg-white text-sm font-semibold text-gray-700">Cancel</button>
          <button :disabled="(!form.file_number && !outOfDesign) || noteBad || loading" class="px-5 py-2 rounded-lg bg-green-700 text-white text-sm font-bold disabled:opacity-50">Save</button>
        </div>
      </form>
    </div>
  </div>
  @include('admin.footer')
</div>

@include('components.global-fileno-modal')
@endsection

@push('scripts')
<script src="{{ asset('js/global-fileno-modal.js') }}"></script>
<script>
  function cfcPage(cfg) {
    const blank = () => ({ id: null, tp_no: '', tp_no_other: '', utm_sheet: '', utm_sheet_other: '', layout_name: '', layout_name_other: '',
                           file_number: '', file_indexing_id: null, land_use: '', land_use_other: '', plot_no: '', layout_plot_no: '', file_title: '', plan_url: '', plan_name: '', plan_mime: '', plan_shared: false, plan_from: '', shared_plan: null, pick_url: '', pick_mime: '',
                           entry_mode: '', design_status: '' });
    return {
      ...cfg, show: false, loading: false, note: '', noteBad: false, missing: '',
      // Out of Design = not on the sheet (user, 2026-12-01): no field is required then.
      get outOfDesign() { return this.modes && this.form.entry_mode === 'new' && this.form.design_status === 'out'; },
      form: blank(), filled: { land_use: false, plot_no: false, file_title: false }, layoutLocked: false,
      // The searchable lists ({v, t}), made once.
      tpOpts: (cfg.tpNos || []).map(t => ({ v: t.no, t: t.no + (t.name ? ' — ' + t.name : '') })),
      sheetOpts: (cfg.sheets || []).map(x => ({ v: x, t: x })),
      layoutOpts: (cfg.layoutNames || []).map(x => ({ v: x, t: x })),
      landUseOpts: (cfg.landUses || []).map(x => ({ v: x, t: x })), ask: false,
      init() {
        if (cfg.old) { this.form = Object.assign(blank(), cfg.old); this.syncLayoutLock(); this.show = true; }
        else if (cfg.start) this.openNew();   // the Composite Plan tab asks first
      },
      // Composite Plan asks NEW CHECKING / CAPTURE EXISTING first (user, 2026-12-01).
      openNew() { if (this.modes) { this.ask = true; return; } this.startCard(''); },
      startCard(mode) {
        this.ask = false; this.form = Object.assign(blank(), { entry_mode: mode }); this.filled = { land_use: false, plot_no: false, file_title: false };
        this.layoutLocked = false; this.note = ''; this.noteBad = false; this.missing = ''; this.show = true;
      },
      openEdit(row) {
        const f = Object.assign(blank(), row);
        // A plan borrowed from the TP No. / sheet shows as the shared plan, not as this entry's own.
        if (f.plan_shared && f.plan_url) { f.shared_plan = { url: f.plan_url, name: f.plan_name, mime: f.plan_mime, from: f.plan_from }; f.plan_url = ''; }
        // A stored value not in the lists comes back as "Other (specify)".
        if (!this.sheet && f.tp_no && !this.tpNos.some(t => t.no === f.tp_no)) { f.tp_no_other = f.tp_no; f.tp_no = '__other'; }
        if (this.sheet && f.utm_sheet && !this.sheets.includes(f.utm_sheet)) { f.utm_sheet_other = f.utm_sheet; f.utm_sheet = '__other'; }
        if (this.modes && !f.entry_mode) f.entry_mode = 'existing';   // entries made before the question
        this.form = f; this.note = ''; this.noteBad = false; this.missing = '';
        this.filled = { land_use: !!f.land_use, plot_no: !!f.plot_no, file_title: !!f.file_title };
        this.syncLayoutLock();
        if (!this.layoutLocked && f.layout_name && !this.layoutNames.includes(f.layout_name)) { this.form.layout_name_other = f.layout_name; this.form.layout_name = '__other'; }
        this.show = true;
      },
      // The searchable drop-downs post hidden fields, which the browser does not check: they are checked here.
      // A missing pick does not lock Save: the message clears on the next try.
      checkSubmit(e) {
        this.missing = '';
        if (this.outOfDesign) return;
        const miss = [];
        if (this.sheet ? !this.form.utm_sheet : !this.form.tp_no) miss.push(this.sheet ? 'UTM / Topo Sheet' : 'TP No.');
        if (!this.layoutLocked && !this.form.layout_name) miss.push('Layout Name');
        if (!this.form.file_number) miss.push('File No.');
        if (!String(this.form.layout_plot_no || '').trim()) miss.push('Plot No. (as seen on the Layout)');
        if (miss.length) { e.preventDefault(); this.missing = 'Choose: ' + miss.join(', ') + '.'; }
      },
      tpName() { const t = this.tpNos.find(t => t.no === this.form.tp_no); return t && t.name ? t.name : ''; },
      syncLayoutLock() { this.layoutLocked = !this.sheet && !!this.tpName(); if (this.layoutLocked) this.form.layout_name = this.tpName(); },
      tpPicked() { const was = this.layoutLocked; this.syncLayoutLock(); if (was && !this.layoutLocked) this.form.layout_name = ''; },
      // The plan already uploaded on the picked TP No. / sheet (shared-plan), shown and used when no file is chosen.
      async planFor() {
        const v = this.sheet ? (this.form.utm_sheet === '__other' ? this.form.utm_sheet_other : this.form.utm_sheet)
                             : (this.form.tp_no === '__other' ? this.form.tp_no_other : this.form.tp_no);
        this.form.shared_plan = null;
        if (!(v || '').trim()) return;
        try {
          const u = new URL(this.sharedPlanUrl, window.location.origin);
          u.search = new URLSearchParams({ type: this.type, key: v, except: this.form.id || '' }).toString();
          const r = await (await fetch(u, { headers: { Accept: 'application/json' } })).json();
          this.form.shared_plan = r.plan || null;
        } catch (e) { this.form.shared_plan = null; }
      },
      previewPick(e) {
        if (this.form.pick_url) URL.revokeObjectURL(this.form.pick_url);
        const f = e.target.files && e.target.files[0];
        this.form.pick_url = f ? URL.createObjectURL(f) : ''; this.form.pick_mime = f ? f.type : '';
      },
      previewUrl() { return this.form.pick_url || this.form.plan_url || (this.form.shared_plan && this.form.shared_plan.url) || ''; },
      previewIsImage() {
        const m = this.form.pick_url ? this.form.pick_mime : (this.form.plan_url ? this.form.plan_mime : (this.form.shared_plan && this.form.shared_plan.mime));
        return /^image\//.test(m || '');
      },
      pickFile() {
        GlobalFileNoModal.open({ callback: (d) => this.picked((d.fileNumber || '').trim(), d.tab || '') });
      },
      async picked(number, tab) {
        // A new pick clears the previous file's details.
        Object.assign(this.form, { file_number: number, file_indexing_id: null, land_use: '', plot_no: '', file_title: '' });
        this.filled = { land_use: false, plot_no: false, file_title: false };
        this.note = ''; this.noteBad = false;
        if (!number) return;
        this.loading = true;
        try {
          const u = new URL(this.lookupUrl, window.location.origin);
          u.search = new URLSearchParams({ type: this.type, file_number: number, tab }).toString();
          const r = await (await fetch(u, { headers: { Accept: 'application/json' } })).json();
          if (!r.ok) { this.note = r.message; this.noteBad = true; return; }
          this.form.file_number = r.file_number || number;
          this.form.file_indexing_id = r.file_indexing_id;
          this.form.land_use = r.land_use || ''; this.form.file_title = r.file_title || ''; this.form.plot_no = r.plot_no || '';
          this.filled = { land_use: !!r.land_use, plot_no: !!r.plot_no, file_title: !!r.file_title };
          if (r.duplicate && !(this.form.id)) { this.note = r.duplicate; this.noteBad = true; }
          else if (r.message) { this.note = r.message; }
        } catch (e) {
          this.note = 'The lookup failed; type the details.';
        } finally {
          this.loading = false;
        }
      },
    };
  }
</script>
@endpush
