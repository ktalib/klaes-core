{{-- Capture / Edit a pre-KLAES file request: a wizard in a pop-up (Slip & File, Request, Requested By,
     Destination, Signatures & Remarks, Review). Fields follow the paper KLAES File Request Sheet and the
     File Issuance / Exit Slip. The file number comes only from the global file number selector. --}}
<div class="pk-ovl" x-show="form.open" x-cloak @keydown.escape.window="if (form.open && !pickerOpen()) closeForm()">
  <div class="pk-dlg" @click.stop>
    <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200">
      <div>
        <h3 class="text-lg font-bold text-gray-900" x-text="form.id ? 'Edit File Request · ' + form.reference : 'Capture Pre-KLAES File Request'"></h3>
        <p class="text-xs text-gray-500">From the paper file request, as written.</p>
      </div>
      <button type="button" aria-label="Close" class="p-1.5 rounded-md hover:bg-gray-100" @click="closeForm()"><i data-lucide="x" class="h-5 w-5 text-gray-500"></i></button>
    </div>

    <div class="pk-steps">
      <template x-for="(s, i) in steps" :key="i">
        <button type="button" class="pk-step" :class="{ on: step === i, done: i < step }" @click="goto(i)">
          <span class="n" x-text="i + 1"></span><span x-text="s"></span>
        </button>
      </template>
    </div>

    <div class="px-5 py-4" style="overflow-y:auto;flex:1">
      {{-- 1. File --}}
      <div x-show="step === 0" class="pk-grid two">
        <div>
          <label class="pk-label">File Number <span class="req">*</span></label>
          <div class="flex gap-2">
            <input type="text" class="pk-input" :value="f.file_number" disabled placeholder="Select with the file number selector">
            <button type="button" class="px-3 rounded-lg text-white text-sm font-semibold whitespace-nowrap" style="background:#0d9488" @click="pickFile()">
              <i data-lucide="search" class="h-4 w-4 inline"></i> Select
            </button>
            {{-- + : another file number on the paper, from the same selector; shown only once added (user, 2026-12-03) --}}
            <button type="button" class="px-3 rounded-lg text-sm font-semibold border" style="border-color:#0d9488;color:#0f766e;background:#fff"
                    :disabled="!f.file_number" :class="{ 'opacity-50 cursor-not-allowed': !f.file_number }"
                    title="Add another file number" aria-label="Add another file number" @click="pickOther()">
              <i data-lucide="plus" class="h-4 w-4"></i>
            </button>
          </div>
          <p class="text-xs mt-1" :class="file.known ? 'text-green-700' : 'text-yellow-700'" x-show="f.file_number && !file.busy" x-text="file.known ? 'Found in KLAES: title filled from its records.' : 'Not in KLAES records: type the title as written on the slip.'"></p>
          <p class="text-xs mt-1 text-gray-500" x-show="file.busy">Looking up the file…</p>
          <p class="pk-err" x-text="err.file_number"></p>
        </div>
        <div>
          <label class="pk-label">File Title / Name</label>
          {{-- Backfilled from KLAES = disabled and greyed (user, 2026-12-03); open only when KLAES has no title for the file --}}
          <input type="text" class="pk-input" x-model="f.file_title" :disabled="file.known || file.busy" maxlength="255"
                 :placeholder="file.busy ? 'Looking up the file…' : ''">
          <p class="pk-err" x-text="err.file_title"></p>
        </div>
        <div class="pk-span2" x-show="f.other_file_numbers.length" x-cloak>
          <label class="pk-label">Other file numbers</label>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <template x-for="(o, i) in f.other_file_numbers" :key="o">
              <div class="flex gap-2">
                <input type="text" class="pk-input" :value="o" disabled>
                <button type="button" class="px-2.5 rounded-lg border border-gray-300 bg-white hover:bg-red-50" :aria-label="'Remove ' + o" title="Remove" @click="f.other_file_numbers.splice(i, 1)">
                  <i data-lucide="x" class="h-4 w-4 text-red-600"></i>
                </button>
              </div>
            </template>
          </div>
          <p class="pk-err" x-text="err.other_file_numbers"></p>
        </div>
        <div>
          <label class="pk-label">Request Date <span class="req">*</span></label>
          <input type="date" class="pk-input" x-model="f.request_date" :max="today">
          <p class="pk-err" x-text="err.request_date"></p>
        </div>

        {{-- The file's File Tracker history (user, 2026-12-03, as the PRA card): status banner first,
             then every tracker log of the file, oldest first. This request joins it on save. --}}
        <div class="pk-span2" x-show="f.file_number" x-cloak>
          <div class="flex items-center justify-between mb-1.5">
            <label class="pk-label" style="margin:0">File Tracker history</label>
            <span class="text-xs text-gray-500" x-show="hist.loaded && !hist.busy" x-text="hist.entries.length + (hist.entries.length === 1 ? ' log' : ' logs') + (hist.trackers ? ' · ' + hist.trackers + (hist.trackers === 1 ? ' tracker' : ' trackers') : '')"></span>
          </div>
          <p class="text-xs text-gray-500" x-show="hist.busy">Loading the file's tracker logs…</p>
          <p class="pk-err" x-show="hist.error" x-text="hist.error"></p>
          <template x-if="hist.loaded && !hist.busy && hist.banner">
            <div class="pk-banner" :class="'pk-tone-' + hist.banner.tone">
              <i :data-lucide="hist.banner.icon || 'info'" class="h-4 w-4" style="flex:none;margin-top:1px"></i>
              <div style="min-width:0">
                <div class="font-semibold text-sm" x-text="hist.banner.label"></div>
                <div class="text-xs" x-show="hist.banner.detail" x-text="hist.banner.detail"></div>
                <div class="text-xs" style="opacity:.8" x-show="hist.banner.tracking_id" x-text="'Tracking ID ' + hist.banner.tracking_id"></div>
              </div>
            </div>
          </template>
          <div class="pk-tl" x-show="hist.loaded && !hist.busy">
            <template x-for="(e, i) in hist.entries" :key="i">
              <div class="pk-tl-row" :class="{ 'pk-tl-pre': e.pre_klaes, 'pk-tl-own': e.this_record }">
                <span class="pk-tl-dot"></span>
                <div style="min-width:0;flex:1">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm font-semibold text-gray-900" x-text="fmtDate(e.date) + (e.time ? ' · ' + e.time : '')"></span>
                    <span class="pk-chip" :class="e.pre_klaes ? 'pk-chip-pre' : ''" x-text="e.status || '—'"></span>
                    <span class="pk-chip pk-chip-own" x-show="e.this_record">This request</span>
                  </div>
                  <div class="text-xs text-gray-700" x-show="e.from || e.to" x-text="[e.from, e.to].filter(Boolean).join(' → ')"></div>
                  <div class="text-xs text-gray-500" x-show="e.officer || e.by" x-text="[e.officer ? 'Officer: ' + e.officer : '', e.by ? 'By ' + e.by : ''].filter(Boolean).join(' · ')"></div>
                  <div class="text-xs text-gray-500 pk-tl-notes" x-show="e.notes" x-text="e.notes"></div>
                  <div class="text-xs text-gray-400" x-text="e.tracking_id"></div>
                </div>
              </div>
            </template>
            <p class="text-xs text-gray-500" x-show="!hist.entries.length">No File Tracker logs for this file yet. This request will start its tracker on save.</p>
          </div>
        </div>
      </div>

      {{-- 2. Request --}}
      <div x-show="step === 1" class="pk-grid two">
        <div>
          <label class="pk-label">File Request Purpose <span class="req">*</span></label>
          <select class="pk-input" x-model="f.request_purpose_id">
            <option value="">Choose…</option>
            @foreach($purposes as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach
            <option value="other">Other</option>
          </select>
          <p class="pk-err" x-text="err.request_purpose_id"></p>
        </div>
        <div x-show="f.request_purpose_id === 'other'">
          <label class="pk-label">Specify the purpose <span class="req">*</span></label>
          <input type="text" class="pk-input" x-model="f.request_purpose_other" maxlength="255" :disabled="f.request_purpose_id !== 'other'">
          <p class="pk-err" x-text="err.request_purpose_other"></p>
        </div>
        <div>
          <label class="pk-label">File Request Timeline</label>
          <input type="text" class="pk-input" x-model="f.request_timeline" maxlength="100" placeholder="e.g. 2 weeks">
        </div>
        <div>
          <label class="pk-label">File Request Priority</label>
          <div class="flex gap-4 pt-2">
            @foreach($priorities as $k => $v)
            <label class="inline-flex items-center gap-1.5 text-sm"><input type="radio" value="{{ $k }}" x-model="f.priority"> {{ $v }}</label>
            @endforeach
          </div>
        </div>
        <div class="pk-span2">
          <label class="pk-label">Registry (Origin)</label>
          <select class="pk-input" x-model="f.origin_registry_id">
            <option value="">Choose…</option>
            @foreach($registries as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach
          </select>
        </div>
      </div>

      {{-- 3. Requested By --}}
      <div x-show="step === 2" class="pk-grid two">
        <div class="pk-span2">
          <label class="pk-label">Requested By <span class="req">*</span></label>
          <input type="text" class="pk-input" x-model="f.requested_by" maxlength="200" placeholder="Name as written on the slip">
          <p class="pk-err" x-text="err.requested_by"></p>
        </div>
        <div>
          <label class="pk-label">Rank / Designation</label>
          <select class="pk-input" x-model="f.requester_rank">
            <option value="">Choose…</option>
            @foreach($ranks as $rk)<option value="{{ $rk }}">{{ $rk }}</option>@endforeach
            <option value="Other">Other</option>
          </select>
        </div>
        <div x-show="f.requester_rank === 'Other'">
          <label class="pk-label">Specify the rank <span class="req">*</span></label>
          <input type="text" class="pk-input" x-model="f.requester_rank_other" maxlength="120" :disabled="f.requester_rank !== 'Other'">
          <p class="pk-err" x-text="err.requester_rank_other"></p>
        </div>
        <div>
          <label class="pk-label">Department</label>
          <select class="pk-input" x-model="f.requester_department">
            <option value="">Choose…</option>
            @foreach($departments as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
            <option value="Other">Other</option>
          </select>
        </div>
        <div x-show="f.requester_department === 'Other'">
          <label class="pk-label">Specify the department <span class="req">*</span></label>
          <input type="text" class="pk-input" x-model="f.requester_department_other" maxlength="150" :disabled="f.requester_department !== 'Other'">
          <p class="pk-err" x-text="err.requester_department_other"></p>
        </div>
      </div>

      {{-- 4. Destination --}}
      <div x-show="step === 3" class="pk-grid two">
        <div>
          <label class="pk-label">Destination Department</label>
          <select class="pk-input" x-model="f.destination_department" @change="f.receiving_office_id = ''">
            <option value="">Choose…</option>
            @foreach($departments as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
          </select>
        </div>
        <div>
          <label class="pk-label">Receiving Office</label>
          <select class="pk-input" x-model="f.receiving_office_id" :disabled="!f.destination_department">
            <option value="" x-text="f.destination_department ? 'Choose…' : 'Choose the department first'"></option>
            <template x-for="o in officesOf(f.destination_department)" :key="o.id">
              <option :value="String(o.id)" x-text="o.name" :selected="String(o.id) === String(f.receiving_office_id)"></option>
            </template>
          </select>
        </div>
        <div>
          <label class="pk-label">Receiving Officer</label>
          <input type="text" class="pk-input" x-model="f.receiving_officer" maxlength="200">
        </div>
        <div>
          <label class="pk-label">Officer's Rank</label>
          <select class="pk-input" x-model="f.receiving_officer_rank">
            <option value="">Choose…</option>
            @foreach($ranks as $rk)<option value="{{ $rk }}">{{ $rk }}</option>@endforeach
            <option value="Other">Other</option>
          </select>
        </div>
        <div class="pk-span2" x-show="f.receiving_officer_rank === 'Other'">
          <label class="pk-label">Specify the officer's rank <span class="req">*</span></label>
          <input type="text" class="pk-input" x-model="f.receiving_officer_rank_other" maxlength="120" :disabled="f.receiving_officer_rank !== 'Other'">
          <p class="pk-err" x-text="err.receiving_officer_rank_other"></p>
        </div>
      </div>

      {{-- 5. Review (the Signatures & Remarks step was removed, user 2026-12-03) --}}
      <div x-show="step === 4">
        <dl class="pk-rv grid grid-cols-1 sm:grid-cols-2 gap-x-6">
          <template x-for="row in review()" :key="row[0]">
            <div><dt x-text="row[0]"></dt><dd x-text="row[1] || '—'"></dd></div>
          </template>
        </dl>
      </div>
    </div>

    <div class="flex items-center justify-between px-5 py-3 border-t border-gray-200">
      <button type="button" class="px-4 py-2 text-sm rounded-lg border border-gray-300 bg-white text-gray-700" @click="closeForm()">Cancel</button>
      <div class="flex gap-2">
        <button type="button" class="px-4 py-2 text-sm rounded-lg border border-gray-300 bg-white text-gray-700" x-show="step > 0" @click="step--"><i data-lucide="arrow-left" class="h-4 w-4 inline"></i> Back</button>
        <button type="button" class="px-4 py-2 text-sm rounded-lg text-white font-semibold" style="background:#334155" x-show="step < steps.length - 1" @click="next()">Next <i data-lucide="arrow-right" class="h-4 w-4 inline"></i></button>
        <button type="button" class="px-4 py-2 text-sm rounded-lg text-white font-semibold" style="background:#0d9488" x-show="step === steps.length - 1" :disabled="saving" @click="save()">
          <i data-lucide="check" class="h-4 w-4 inline"></i> <span x-text="saving ? 'Saving…' : (form.id ? 'Save changes' : 'Save')"></span>
        </button>
      </div>
    </div>
  </div>
</div>
