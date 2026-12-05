{{-- View one pre-KLAES file request (read only). --}}
<div class="pk-ovl" x-show="shown.open" x-cloak @click.self="shown.open = false" @keydown.escape.window="shown.open = false">
  <div class="pk-dlg" @click.stop>
    <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200">
      <div>
        <h3 class="text-lg font-bold text-gray-900" x-text="'File Request · ' + (shown.d.reference || '')"></h3>
        <p class="text-xs text-gray-500" x-text="shown.d.file_number || ''"></p>
      </div>
      <button type="button" aria-label="Close" class="p-1.5 rounded-md hover:bg-gray-100" @click="shown.open = false"><i data-lucide="x" class="h-5 w-5 text-gray-500"></i></button>
    </div>
    <div class="px-5 py-4" style="overflow-y:auto">
      <dl class="pk-rv grid grid-cols-1 sm:grid-cols-2 gap-x-6">
        <template x-for="row in viewRows()" :key="row[0]">
          <div><dt x-text="row[0]"></dt><dd x-text="row[1] || '—'"></dd></div>
        </template>
      </dl>
    </div>
    <div class="flex justify-end px-5 py-3 border-t border-gray-200">
      <button type="button" class="px-4 py-2 text-sm rounded-lg border border-gray-300 bg-white text-gray-700" @click="shown.open = false">Close</button>
    </div>
  </div>
</div>
