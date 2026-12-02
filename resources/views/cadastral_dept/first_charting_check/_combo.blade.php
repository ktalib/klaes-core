{{-- A searchable drop-down with one "Other (specify)" for the 1st Charting Check card (user, 2026-12-01: "there
     should be search or other specify"; hundreds of TP Nos., sheets and layouts). The value is form[$field]; "Other"
     sets it to '__other' and the card's own specify box takes the typed value. The list opens in the card (not over it)
     so the card's scroll never clips it.
     $field: form key · $name: posted name · $items: JS expression of [{v, t}] · $placeholder · $onPick: JS run after a pick --}}
<div x-data="{ open: false, q: '' }" @keydown.escape.stop="open = false" @click.outside="open = false" class="mt-1">
  <input type="hidden" name="{{ $name }}" :value="form.{{ $field }}" {!! $hiddenAttrs ?? '' !!}>
  <button type="button" @click="open = !open; q = ''; if (open) $nextTick(() => $refs.q.focus())"
          class="w-full flex items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-left hover:bg-gray-50">
    <span class="truncate" :class="form.{{ $field }} ? 'text-gray-800' : 'text-gray-400'"
          x-text="form.{{ $field }} === '__other' ? 'Other (specify)' : ((({{ $items }}).find(o => o.v === form.{{ $field }}) || {}).t || form.{{ $field }} || @js($placeholder))"></span>
    <i data-lucide="chevron-down" class="w-4 h-4 text-gray-500 flex-none"></i>
  </button>
  <div x-show="open" style="display:none" class="mt-1 rounded-lg border border-gray-300 bg-white shadow-sm">
    <div class="p-2 border-b border-gray-100">
      <input x-ref="q" x-model="q" type="text" placeholder="Search…" autocomplete="off"
             @keydown.enter.prevent="const m = ({{ $items }}).filter(o => o.t.toLowerCase().includes(q.trim().toLowerCase())); if (m.length) { form.{{ $field }} = m[0].v; open = false; {{ $onPick ?? '' }} }"
             class="w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm">
    </div>
    <ul class="max-h-56 overflow-y-auto py-1 text-sm">
      <li><button type="button" @click="form.{{ $field }} = '__other'; open = false; {{ $onPick ?? '' }}"
                  class="w-full text-left px-3 py-1.5 font-semibold text-emerald-700 hover:bg-emerald-50">Other (specify)</button></li>
      <template x-for="o in ({{ $items }}).filter(o => !q.trim() || o.t.toLowerCase().includes(q.trim().toLowerCase())).slice(0, 300)" :key="o.v">
        <li><button type="button" @click="form.{{ $field }} = o.v; open = false; {{ $onPick ?? '' }}"
                    class="w-full text-left px-3 py-1.5 hover:bg-gray-100" :class="o.v === form.{{ $field }} ? 'bg-gray-100 font-semibold' : ''" x-text="o.t"></button></li>
      </template>
      <li x-show="q.trim() && !({{ $items }}).some(o => o.t.toLowerCase().includes(q.trim().toLowerCase()))" class="px-3 py-1.5 text-gray-500">No match: use Other (specify).</li>
    </ul>
  </div>
</div>
