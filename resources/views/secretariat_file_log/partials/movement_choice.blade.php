{{--
    The card on a row's or a file's Send / Receive button, Files and Mails tabs (user, 2026-11-04):
    Internal (Department, or In-Unit with a unit of the user's own department) or External (2026-11-26).
    The receiving officer is automatic: whoever receives the file.
--}}
<div x-show="movementAsk.open" x-transition.opacity class="fixed inset-0 z-50 bg-black bg-opacity-50 flex items-center justify-center p-4"
     @keydown.window.escape="movementAsk.open = false" x-cloak>
    <div class="bg-white rounded-xl shadow-xl w-full max-w-lg" role="dialog" aria-modal="true" aria-labelledby="movement-title">
        <div class="px-5 py-4 border-b border-gray-100 flex items-start justify-between gap-3">
            <div>
                <h3 id="movement-title" class="text-base font-bold text-gray-900" x-text="(movementAsk.mode === 'in' ? 'Receive' : 'Send') + (movementAsk.many ? ' files' : ' a file')"></h3>
                <p class="text-xs text-gray-500" x-text="(movementAsk.label ? movementAsk.label + ': ' : '') + movementPrompt()"></p>
            </div>
            <button type="button" class="p-1 text-gray-400 hover:text-gray-600" aria-label="Close" @click="movementAsk.open = false"><i data-lucide="x" class="w-5 h-5"></i></button>
        </div>

        {{-- First choice (user, 2026-11-26): Internal (the Ministry) or External (KAMMA, KADCA, other MDAs). --}}
        <div x-show="movementAsk.step === 'choose' && showExternalChoice()" class="p-5 grid grid-cols-1 sm:grid-cols-2 gap-3">
            <button type="button" class="text-left rounded-xl border p-4 hover:bg-indigo-50" style="border-color:#a5b4fc" @click="movementAsk.step = 'internal'">
                <span class="block text-sm font-bold" style="color:#4338ca">Internal</span>
                <span class="block mt-1 text-xs text-gray-500">Ministry of Land and Physical Planning (MLPP): Department or In-Unit.</span>
            </button>
            <button type="button" class="text-left rounded-xl border p-4 hover:bg-teal-50" style="border-color:#5eead4" @click="chooseExternal()">
                <span class="block text-sm font-bold" style="color:#0f766e">External</span>
                <span class="block mt-1 text-xs text-gray-500" x-text="movementAsk.mode === 'in' ? 'Came back from KAMMA, KADCA or another MDA.' : 'KAMMA (KNUPDA), KADCA (KNUPDA) or another MDA.'"></span>
            </button>
        </div>

        {{-- Internal: Department or In-Unit, as before. Batch has no External, so it starts here. --}}
        <div x-show="movementAsk.step === 'internal' || (movementAsk.step === 'choose' && !showExternalChoice())" class="p-5 space-y-3">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <button type="button" class="text-left rounded-xl border border-gray-300 hover:border-orange-400 hover:bg-orange-50 p-4" @click="chooseDepartment()">
                    <span class="block text-sm font-bold text-gray-900">Department</span>
                    <span class="block mt-1 text-xs text-gray-500">The usual movement, office to office.</span>
                </button>
                <button type="button" class="text-left rounded-xl border p-4 hover:bg-purple-50" style="border-color:#d8b4fe" @click="chooseInUnit()">
                    <span class="block text-sm font-bold" style="color:#6b21a8">In-Unit</span>
                    <span class="block mt-1 text-xs text-gray-500">A unit inside your department.</span>
                </button>
            </div>
            <div x-show="showExternalChoice()" class="flex justify-end"><button type="button" class="px-3 py-2 text-sm text-gray-600" @click="movementAsk.step = 'choose'">Back</button></div>
        </div>

        <div x-show="movementAsk.step === 'external'" class="p-5 space-y-3">
            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1" x-text="movementAsk.mode === 'in' ? 'Came from (External body) *' : 'External body *'"></label>
                <select x-model="movementAsk.ext_body" @change="movementAsk.ext_department = ''; movementAsk.ext_office = ''"
                        class="w-full border border-gray-300 rounded-lg text-sm px-2 py-2 bg-white">
                    <option value="">— Select —</option>
                    <template x-for="b in externalBodies()" :key="'xb-' + b"><option :value="b" x-text="b"></option></template>
                </select>
            </div>
            <div x-show="movementAsk.ext_body && externalDepartments(movementAsk.ext_body).length">
                <label class="block text-xs font-semibold text-gray-600 mb-1">Department *</label>
                <select x-model="movementAsk.ext_department" @change="movementAsk.ext_office = ''"
                        class="w-full border border-gray-300 rounded-lg text-sm px-2 py-2 bg-white">
                    <option value="">— Select the department —</option>
                    <template x-for="d in externalDepartments(movementAsk.ext_body)" :key="'xd-' + d"><option :value="d" x-text="d"></option></template>
                </select>
            </div>
            <div x-show="movementAsk.ext_body && (movementAsk.ext_department || !externalDepartments(movementAsk.ext_body).length)">
                <label class="block text-xs font-semibold text-gray-600 mb-1" x-text="externalDepartments(movementAsk.ext_body).length ? 'Unit *' : 'MDA *'"></label>
                <select x-model="movementAsk.ext_office" class="w-full border border-gray-300 rounded-lg text-sm px-2 py-2 bg-white">
                    <option value="">— Select —</option>
                    <template x-for="o in externalOffices(movementAsk.ext_body, movementAsk.ext_department)" :key="'xo-' + o.office_code">
                        <option :value="o.office_code" x-text="o.office_name.trim() + (externalParts(o).department && o.office_name.trim() === externalParts(o).department ? ' (the department)' : '')"></option>
                    </template>
                </select>
            </div>
            <div class="flex items-center justify-end gap-2 pt-1">
                <button type="button" class="px-3 py-2 text-sm text-gray-600" @click="movementAsk.step = 'choose'">Back</button>
                <button type="button" class="px-4 py-2 text-white text-sm font-semibold rounded-lg disabled:opacity-50" style="background:#0f766e"
                        :disabled="!externalValid()" @click="confirmExternal()">Continue</button>
            </div>
        </div>

        <div x-show="movementAsk.step === 'in_unit'" class="p-5 space-y-3">
            @include('secretariat_file_log.partials.unit_destination', ['state' => 'movementAsk', 'key' => 'ma', 'when' => "movementAsk.step === 'in_unit'"])
            <div class="flex items-center justify-end gap-2 pt-1">
                <button type="button" class="px-3 py-2 text-sm text-gray-600" @click="movementAsk.step = 'internal'">Back</button>
                <button type="button" class="px-4 py-2 text-white text-sm font-semibold rounded-lg disabled:opacity-50" style="background:#7e22ce"
                        :disabled="!movementValid()" @click="confirmInUnit()">Continue</button>
            </div>
        </div>
    </div>
</div>
