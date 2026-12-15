{{-- A survey plan's stage tracker, details, reference beacons and file history (CR 11112026-2), shared by the
     KLAES plan page and the KN-MLPP-SG portal. Self-styled. $plan; $originalUrl (the first upload);
     $fileUrl: fn (SurveyPlanFile) => url. $plotUrl: a Digital Plotting's beacons on the map (KLAES only), or null. --}}
@php
  use App\Models\Survey\SurveyPlanUpload as SpPlan;
  // Stage done = `stage`; the step open now is the next one (Kunle, 2026-11-18). Signed: all four done.
  $spDone = $plan->stage_no;
  // Stages reset on their own are open again while the later ones stay done (user, 2026-11-22).
  $spReopened = $plan->reopenedStages();
  $spSigned = $spDone === SpPlan::STAGE_SIGNED;
  $spOpen = $plan->step_no;
  // Plotted Beacons tab (user, 2026-11-18): the traverse from beacon to beacon, X / Y with the bearing and distance.
  $spLines = $traverse ?? app(\App\Services\Survey\PlanTraverseSheet::class)->lines($plan);
  // KLAES plan page shows Details / Reference Beacons / Files as tabs (user, 2026-11-12); the portal keeps cards.
  $spTabs = $spTabs ?? false;
  $spDigital = $plan->isDigital();
  // The checking unit's marked pages that are pictures: they open in the viewer (CR 201102026 items 1d-1f).
  $spMarked = $plan->files->where('kind', \App\Models\Survey\SurveyPlanFile::KIND_CORRECTION)
      ->filter(fn ($f) => str_starts_with((string) $f->file_mime, 'image/') || preg_match('/\.(jpe?g|png|gif|webp)$/i', (string) $f->file_name))->values();
  $plotUrl = $plotUrl ?? null;
  $spSize = fn ($b) => $b ? ($b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB') : '';
@endphp
<style>
  .sp-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 16px; }
  .sp-track { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
  @media (max-width: 700px) { .sp-track { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  .sptrk-box { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; background: #f9fafb; }
  .sptrk-box .k, .sptrk-box .t { display: block; }
  .sptrk-box .sptrk-list { margin: 6px 0 0; padding-left: 0; list-style: none; font-size: 12px; color: #4b5563; line-height: 1.6; }
  .sptrk-box .sptrk-n { font-weight: 700; color: var(--sp-c); }
  .sptrk-box.skipped { opacity: .6; border-style: dashed; }
  .sptrk-tag { display: inline-block; margin-left: 4px; padding: 0 6px; border-radius: 999px; background: #f1f5f9; color: #475569; font-size: 10.5px; font-weight: 700; vertical-align: middle; }
  /* The flow between the stages (user's whiteboard, 2026-12-15). */
  .sp-flowline { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 12px; color: #475569; margin-top: -2px; }
  .sp-flowline span { display: inline-flex; align-items: center; gap: 5px; }
  .sp-flowline .b { color: #9a3412; } .sp-flowline .g { color: #047857; }
  .sptrk-box .k { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; }
  .sptrk-box .t { font-weight: 700; margin-top: 2px; color: #374151; }
  /* Each stage its own colour (user, 2026-11-20): 1 blue, 2 amber, 3 teal, 4 purple. */
  .sptrk-box { border-top: 4px solid var(--sp-c); background: var(--sp-bg); }
  .sptrk-box .k, .sptrk-box .t { color: var(--sp-c); }
  .sptrk-box-1 { --sp-c: #1d4ed8; --sp-bg: #eff6ff; }
  .sptrk-box-2 { --sp-c: #b45309; --sp-bg: #fffbeb; }
  .sptrk-box-3 { --sp-c: #0f766e; --sp-bg: #f0fdfa; }
  .sptrk-box-4 { --sp-c: #6d28d9; --sp-bg: #f5f3ff; }
  .sptrk-box .t .fa-check { color: #059669; }
  .sptrk-box.now { border-color: var(--sp-c); box-shadow: 0 0 0 2px var(--sp-c); }
  .sp-reset { position: relative; display: flex; justify-content: flex-end; }
  .sp-reset > button { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px; border: 1px solid #dc2626; background: #fff; color: #b91c1c; font-size: 13px; font-weight: 700; cursor: pointer; }
  .sp-reset > button:disabled { border-color: #d1d5db; color: #9ca3af; cursor: not-allowed; }
  .sp-reset-menu { position: absolute; right: 0; top: calc(100% + 4px); z-index: 30; min-width: 280px; background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; box-shadow: 0 10px 24px rgba(0,0,0,.12); padding: 4px 0; }
  .sp-reset-menu button { display: block; width: 100%; text-align: left; padding: 8px 12px; font-size: 13px; color: #374151; background: none; border: 0; cursor: pointer; }
  .sp-reset-menu button:hover:not(:disabled) { background: #fef2f2; color: #b91c1c; }
  .sp-reset-menu button:disabled { color: #9ca3af; cursor: not-allowed; }
  .sp-reset-menu small { display: block; color: #9ca3af; font-size: 11px; }
  .sp-reset-card { position: fixed; inset: 0; z-index: 2000; background: rgba(15,23,42,.45); display: flex; align-items: center; justify-content: center; padding: 16px; }
  .sp-reset-card[hidden] { display: none; }
  .sp-reset-dlg { background: #fff; border-radius: 12px; width: 100%; max-width: 460px; padding: 18px 20px; box-shadow: 0 20px 50px rgba(0,0,0,.25); text-align: left; }
  .sp-reset-dlg h4 { margin: 0 0 6px; font-size: 17px; font-weight: 800; color: #111827; }
  .sp-reset-dlg p { margin: 0 0 12px; font-size: 13px; color: #4b5563; }
  .sp-reset-dlg label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 4px; color: #374151; }
  .sp-reset-dlg textarea { width: 100%; border: 1.5px solid #d1d5db; border-radius: 8px; padding: 8px 10px; font: inherit; font-size: 14px; }
  .sp-reset-err { color: #b91c1c; font-size: 12px; margin-top: 4px; }
  .sp-reset-act { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; }
  .sp-reset-act button { padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 14px; cursor: pointer; border: 1px solid #d1d5db; background: #fff; color: #374151; }
  .sp-reset-act button.ok { background: #dc2626; border-color: #dc2626; color: #fff; }
  .sptrk-box .sptrk-mark { margin-top: 8px; display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 6px; border: 1px solid var(--sp-c); background: #fff; color: var(--sp-c); font-size: 12px; font-weight: 700; cursor: pointer; }
  .sp-kv { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px 16px; }
  .sp-kv div span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; }
  .sp-kv div strong { font-weight: 600; color: #111827; word-break: break-word; }
  .sp-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
  .sp-tbl th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; padding: 8px; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
  .sp-tbl td { padding: 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
  .sp-mono { font-family: ui-monospace, Consolas, monospace; font-size: 12px; }
  .sp-h { font-size: 15px; font-weight: 700; margin: 0 0 10px; color: #111827; }
  .sp-link { color: #1d4ed8; font-weight: 600; text-decoration: none; }
  .sp-link:hover { text-decoration: underline; }
  .sp-tabin { position: absolute; opacity: 0; pointer-events: none; }
  .sp-tabbar { display: flex; gap: 4px; border-bottom: 2px solid #e5e7eb; flex-wrap: wrap; }
  .sp-tabbar label { display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px; margin-bottom: -2px; border-bottom: 2px solid transparent; font-weight: 700; font-size: 13px; color: #64748b; cursor: pointer; border-radius: 8px 8px 0 0; }
  .sp-tabbar label:hover { color: #1d4ed8; background: #f8fafc; }
  .sp-tabbar .c { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 999px; background: #e2e8f0; color: #334155; }
  .sp-pane { display: none; }
  #spTab1:checked ~ .sp-pane-1, #spTab2:checked ~ .sp-pane-2, #spTab3:checked ~ .sp-pane-3 { display: grid; gap: 12px; }
  #spTab1:checked ~ .sp-tabbar label[for=spTab1], #spTab2:checked ~ .sp-tabbar label[for=spTab2], #spTab3:checked ~ .sp-tabbar label[for=spTab3] { color: #1d4ed8; border-bottom-color: #1d4ed8; background: #eff6ff; }
  #spTab1:checked ~ .sp-tabbar label[for=spTab1] .c, #spTab2:checked ~ .sp-tabbar label[for=spTab2] .c, #spTab3:checked ~ .sp-tabbar label[for=spTab3] .c { background: #1d4ed8; color: #fff; }
  #spTab1:focus-visible ~ .sp-tabbar label[for=spTab1], #spTab2:focus-visible ~ .sp-tabbar label[for=spTab2], #spTab3:focus-visible ~ .sp-tabbar label[for=spTab3] { outline: 2px solid #93c5fd; }
</style>

<div class="sp-card" style="display:grid;gap:14px;">
  @if ($spTabs)
    {{-- ?tab=beacons opens Plotted Beacons (the Readings link on Surveyor's Report (Private)). --}}
    <input type="radio" name="sp_tab" id="spTab1" class="sp-tabin" @checked(request('tab') !== 'beacons')>
    <input type="radio" name="sp_tab" id="spTab2" class="sp-tabin" @checked(request('tab') === 'beacons')>
    <input type="radio" name="sp_tab" id="spTab3" class="sp-tabin">
  @endif
  {{-- One Reset above the tracker (user, 2026-11-22), not on the cards: it drops down the stages; a stage not done
       yet is disabled, and the whole button is when only the upload is done. Reopens the stage picked and undoes the
       ones after it. KLAES only, for the SG/DSG, the unit's head or a Super Admin. --}}
  @if ($spCanReset ?? false)
    <form method="POST" action="{{ route('survey-module.survey-plans.reset-stage', $plan) }}" class="sp-reset" id="spReset">
      @csrf
      <input type="hidden" name="stage" value="">
      <input type="hidden" name="reason" value="">
      <input type="hidden" name="what" value="stage">
      @php
        // Reset signatures (user, 2026-12-15): stage 2's Checked By / Passed By and stage 4's SG, on their own.
        $spSigNow = [];
        if (\App\Models\Survey\SurveyPlanSignature::installed()) {
          foreach ([2, 4] as $n) {
            $spSigNow[$n] = $plan->signatures->whereIn('slot', \App\Models\Survey\SurveyPlanSignature::slotsOf($n))
              ->map(fn ($g) => \App\Models\Survey\SurveyPlanSignature::ALL_SLOTS[$g->slot] . ' (' . $g->signer_name . ')')->values()->all();
          }
        }
        $spAnyDone = collect([2, 3, 4])->contains(fn ($n) => $plan->isStageDone($n)) || collect($spSigNow)->flatten()->isNotEmpty();
      @endphp
      <button type="button" id="spResetBtn" aria-haspopup="true" aria-expanded="false" @disabled(! $spAnyDone)
              title="{{ $spAnyDone ? 'Reset one stage; the others stay as they are' : 'Nothing to reset: only the upload is done.' }}"><i class="fas fa-undo"></i> Reset <i class="fas fa-caret-down"></i></button>
      <div class="sp-reset-menu" id="spResetMenu" hidden>
        @foreach (SpPlan::STAGES as $n => $label)
          @continue($n < 2)
          @php $spCan = $plan->isStageDone($n); @endphp
          <button type="button" data-stage="{{ $n }}" data-name="{{ $label }}" data-what="stage" @disabled(! $spCan)>
            Reset stage {{ $n }} · {{ $label }}
            <small>{{ in_array($n, $spReopened, true) ? 'Already reset, waiting to be redone' : (! $spCan ? ($n === 3 && $plan->passedCheck() ? 'Skipped: no corrections' : 'Not done yet') : ($n < $spDone ? 'This stage only; the later stages stay done' : 'This stage only')) }}</small>
          </button>
        @endforeach
        @if (\App\Models\Survey\SurveyPlanSignature::installed())
          <div style="border-top:1px solid #f1f5f9;margin:4px 0;"></div>
          @foreach ([2 => 'Checked By, Passed By', 4 => 'Surveyor-General'] as $n => $who)
            @php $spHas = ! empty($spSigNow[$n]); @endphp
            <button type="button" data-stage="{{ $n }}" data-name="{{ $who }}" data-what="signatures" data-done="{{ $plan->isStageDone($n) ? 1 : 0 }}" data-signed="{{ implode(', ', $spSigNow[$n] ?? []) }}" @disabled(! $spHas)>
              <i class="fas fa-signature" style="width:14px;"></i> Reset signatures · stage {{ $n }}
              <small>{{ $spHas ? implode(', ', $spSigNow[$n]) . ($plan->isStageDone($n) ? '; stage ' . $n . ' opens again' : '') : 'Not signed: ' . $who }}</small>
            </button>
          @endforeach
        @endif
      </div>
      {{-- The reason, on a card in the page rather than the browser's own box (user, 2026-11-22). --}}
      <div class="sp-reset-card" id="spResetCard" hidden role="dialog" aria-modal="true" aria-labelledby="spResetTitle">
        <div class="sp-reset-dlg">
          <h4 id="spResetTitle">Reset stage</h4>
          <p id="spResetText"></p>
          <label for="spResetWhy">Reason <span style="color:#dc2626;">*</span></label>
          <textarea id="spResetWhy" rows="3" maxlength="1000" placeholder="Why is this stage being reset?"></textarea>
          <div class="sp-reset-err" id="spResetErr" hidden>Give the reason for the reset.</div>
          <div class="sp-reset-act">
            <button type="button" class="c" id="spResetCancel">Cancel</button>
            <button type="button" class="ok" id="spResetOk"><i class="fas fa-undo"></i> Reset</button>
          </div>
        </div>
      </div>
    </form>
    <script>
    (function () {
      var f = document.getElementById('spReset'), btn = document.getElementById('spResetBtn'), menu = document.getElementById('spResetMenu');
      var show = function (on) { menu.hidden = !on; btn.setAttribute('aria-expanded', on ? 'true' : 'false'); };
      btn.addEventListener('click', function (e) { e.stopPropagation(); show(menu.hidden); });
      document.addEventListener('click', function (e) { if (!f.contains(e.target)) show(false); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') show(false); });
      var card = document.getElementById('spResetCard'), why = document.getElementById('spResetWhy'), err = document.getElementById('spResetErr');
      var close = function () { card.hidden = true; };
      menu.querySelectorAll('button[data-stage]').forEach(function (b) {
        b.addEventListener('click', function () {
          show(false);
          var n = +b.dataset.stage, sig = b.dataset.what === 'signatures';
          f.querySelector('[name=stage]').value = n;
          f.querySelector('[name=what]').value = sig ? 'signatures' : 'stage';
          if (sig) {
            document.getElementById('spResetTitle').textContent = 'Reset signatures · stage ' + n;
            document.getElementById('spResetText').textContent = 'Takes off ' + b.dataset.signed + ' on {{ $plan->upload_ref }} so they can sign again. '
              + (b.dataset.done === '1' ? 'Stage ' + n + ' is done, so it opens again too. ' : '') + 'The signatures are kept but set aside.';
          } else {
            document.getElementById('spResetTitle').textContent = 'Reset stage ' + n + ' · ' + b.dataset.name;
            document.getElementById('spResetText').textContent = 'Stage ' + n + ' of {{ $plan->upload_ref }} opens again to be redone. '
              + (n < {{ $spDone }} ? 'The later stages stay done. ' : '') + 'Its files and signatures are kept but set aside.';
          }
          why.value = ''; err.hidden = true; card.hidden = false; why.focus();
        });
      });
      document.getElementById('spResetCancel').addEventListener('click', close);
      card.addEventListener('click', function (e) { if (e.target === card) close(); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !card.hidden) close(); });
      document.getElementById('spResetOk').addEventListener('click', function () {
        if (why.value.trim() === '') { err.hidden = false; why.focus(); return; }
        f.querySelector('[name=reason]').value = why.value.trim();
        this.disabled = true; f.submit();
      });
    })();
    </script>
  @endif
  <div class="sp-track" aria-label="Stages">
    @foreach (SpPlan::STAGES as $n => $label)
      @php
        $spIsDone = $plan->isStageDone($n); $spIsNow = ! $spIsDone && $plan->isStageOpen($n); $spWasReset = in_array($n, $spReopened, true);
        // Stage 3 (Correction) only runs when stage 2 finds corrections (user's whiteboard, 2026-12-15).
        $spSkipped = $n === 3 && ! $spIsNow && $plan->correctionSkipped();
        $spRounds = $n === 3 ? $plan->correctionRounds() : 0;
      @endphp
      <div class="sptrk-box sptrk-box-{{ $n }} {{ $spIsDone ? 'done' : ($spIsNow ? 'now' : '') }} {{ $spSkipped ? 'skipped' : '' }}" @if ($spIsNow) aria-current="step" @endif>
        <div class="k">Stage {{ $n }} · {{ SpPlan::STAGE_OWNERS[$n] }}</div>
        <div class="t">@if ($spIsDone)<i class="fas fa-check"></i> @endif{{ $label }}@if ($spWasReset) <span style="font-size:11px;font-weight:700;color:#b91c1c;">· reset, to redo</span>@endif
          @if ($spSkipped)<span class="sptrk-tag">skipped · no corrections</span>@elseif ($spRounds)<span class="sptrk-tag">{{ $spRounds }} round{{ $spRounds > 1 ? 's' : '' }}</span>@endif
          @if ($n === 3 && ! $spSkipped && ! $spIsDone && ! $spIsNow && ! $spRounds)<span class="sptrk-tag">only if corrections</span>@endif</div>
        {{-- The plan's own steps (user's whiteboard, 2026-12-15): stage 1 by method (manual Upload; digital Plot, Upload);
             stage 2 has two step 3s, one for each answer to "Any corrections?". --}}
        @if (! empty($plan->stageSteps($n)))
          <ol class="sptrk-list">
            {{-- "Step 1", "Step 2" … rather than bare numbers (user, 2026-11-20). --}}
            @foreach ($plan->stageSteps($n) as [$spStepNo, $spStep])<li><span class="sptrk-n">Step {{ $spStepNo }}:</span> {{ $spStep }}
              {{-- The marked plan sits under Stage 3, Step 1 (Correct), not on Stage 1 (user, 2026-11-21). --}}
              @if ($n === 3 && $loop->first && $spMarked->isNotEmpty())<br><button type="button" class="sptrk-mark" style="margin-top:4px" data-mi-open="marked" data-mi-src="{{ $fileUrl($spMarked->first()) }}"><i class="fas fa-image"></i> View marked plan ({{ $spMarked->count() }})</button>@endif</li>@endforeach
          </ol>
        @endif
      </div>
    @endforeach
  </div>
  <div class="sp-flowline" aria-label="How a plan moves">
    <span class="b"><i class="fas fa-arrow-rotate-left"></i> Stage 2 corrections → Stage 3 Correction → back to Stage 2</span>
    <span class="g"><i class="fas fa-arrow-right"></i> Stage 2 no corrections → Stage 4 SG Signature</span>
  </div>
  <div style="font-size:13px;color:#374151;"><strong>Now:</strong> {{ $plan->stage_status }}@if ($plan->signing_method) · signed {{ $plan->signing_method === SpPlan::SIGN_DIGITAL ? 'digitally' : 'by hand' }}@endif</div>
  @php $spLastReset = \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasTable('survey_plan_stage_resets') ? $plan->stageResets()->first() : null; @endphp
  @if ($spLastReset)
    <div style="font-size:13px;color:#b91c1c;"><strong>Reset:</strong> stage {{ $spLastReset->reset_stage }} ({{ SpPlan::STAGES[$spLastReset->reset_stage] ?? '' }}) · {{ $spLastReset->reason }}
      <span style="color:#6b7280;">({{ $spLastReset->reset_by_name }}, {{ $spLastReset->created_at?->format('d M Y H:i') }})</span></div>
  @endif
  @if ($plan->check_result)
    <div style="font-size:13px;color:#374151;"><strong>Check:</strong> {{ $plan->check_location_label }} · {{ $plan->check_result_label }}@if ($plan->check_note) · {{ $plan->check_note }}@endif
      <span style="color:#6b7280;">({{ $plan->checked_by_name }}, {{ $plan->checked_at?->format('d M Y H:i') }})</span></div>
  @endif
  @if ($spTabs)
    <div class="sp-tabbar" role="tablist">
      <label for="spTab1" role="tab"><i class="fas fa-circle-info"></i> Details</label>
      <label for="spTab2" role="tab"><i class="fas fa-location-crosshairs"></i> {{ $spDigital ? 'Plotted Beacons' : 'Reference Coordinate' }} <span class="c">{{ $plan->referenceBeacons->count() }}</span></label>
      <label for="spTab3" role="tab"><i class="fas fa-folder-open"></i> Files <span class="c">{{ $plan->files->count() + 1 }}</span></label>
    </div>
    <div class="sp-pane sp-pane-1">
  @endif
  <div class="sp-kv">
    <div><span>Upload Ref</span><strong class="sp-mono">{{ $plan->upload_ref }}</strong></div>
    <div><span>Type</span><strong>{{ $plan->plan_type }}</strong></div>
    <div><span>Method</span><strong>{{ $plan->method_label }}</strong></div>
    <div><span>Sent To</span><strong>{{ $plan->unit }}</strong></div>
    <div><span>Plot No.</span><strong>{{ $plan->plot_no ?: '—' }}</strong></div>
    <div><span>TP No.</span><strong>{{ $plan->tp_no ?: '—' }}</strong></div>
    <div><span>District</span><strong>{{ $plan->district ?: '—' }}</strong></div>
    <div><span>LGA</span><strong>{{ $plan->lga ?: '—' }}</strong></div>
    <div><span>Location</span><strong>{{ $plan->location ?: '—' }}</strong></div>
    <div><span>Map Sheet</span><strong>{{ collect([$plan->map_sheet_metric ? 'Metric ' . $plan->map_sheet_metric : null, $plan->map_sheet_imperial ? 'Imperial ' . $plan->map_sheet_imperial . ' (' . (\App\Services\Survey\MapSheets::IMPERIAL[$plan->map_sheet_imperial] ?? '') . ')' : null])->filter()->implode(' · ') ?: '—' }}</strong></div>
    <div><span>Drawn By</span><strong>{{ $plan->drawn_by }}</strong></div>
    <div><span>Coordinate System</span><strong>{{ $plan->coord_system_label ?: '—' }}</strong></div>
    <div><span>Uploaded</span><strong>{{ $plan->created_at?->format('d M Y H:i') }} · {{ $plan->uploaded_by_name }} ({{ $plan->source_label }})</strong></div>
  </div>
  @if ($spDigital && is_array($plan->plot_data))
    @php $pd = $plan->plot_data; @endphp
    <div style="font-size:13px;color:#374151;"><strong>Plotting:</strong> {{ $pd['beacons'] ?? $plan->referenceBeacons->count() }} beacons by {{ ($pd['mode'] ?? '') === 'brg' ? 'bearing and distance (' . count($pd['lines'] ?? []) . ' lines)' : 'X / Y' }}{{ ! empty($pd['closed']) ? ', closed' : '' }}{{ isset($pd['closing_error_m']) ? ' · closing error ' . number_format($pd['closing_error_m'], 3) . ' m' : '' }}{{ isset($pd['area_m2']) ? ' · area ' . number_format($pd['area_m2'], 2) . ' m²' : '' }}
      @if ($plotUrl) · <a class="sp-link" href="{{ $plotUrl }}">Open on the map</a>@endif</div>
  @endif
  @if ($plan->remarks)<div style="font-size:13px;color:#374151;"><strong>Remarks:</strong> {{ $plan->remarks }}</div>@endif
@if ($spTabs)
  </div>
@else
</div>
@endif

<div class="{{ $spTabs ? 'sp-pane sp-pane-2' : 'sp-card' }}">
  @unless ($spTabs)<h3 class="sp-h">{{ $spDigital ? 'Plotted Beacons' : 'Reference Coordinate' }}</h3>@endunless
  @if ($spDigital)
    @include('survey_module.survey_plans._traverse_table', ['tvPlan' => $plan, 'tvLines' => $spLines])
  @else
  <div style="overflow-x:auto;">
    <table class="sp-tbl">
      <thead><tr><th>S/N</th><th>Beacon No.</th><th>X (Easting)</th><th>Y (Northing)</th><th>Z (Height)</th></tr></thead>
      <tbody>
        @forelse ($plan->referenceBeacons as $b)
          <tr>
            <td>{{ $loop->iteration }}</td>
            <td class="sp-mono">{{ $b->beacon_no }}</td>
            <td class="sp-mono">{{ $b->coord_x }}</td>
            <td class="sp-mono">{{ $b->coord_y }}</td>
            <td class="sp-mono">{{ $b->coord_z ?? '—' }}</td>
          </tr>
        @empty
          <tr><td colspan="5" style="color:#6b7280;">No reference beacons: this plan was uploaded before they were asked for.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  @endif
</div>

<div class="{{ $spTabs ? 'sp-pane sp-pane-3' : 'sp-card' }}">
  @unless ($spTabs)<h3 class="sp-h">Files</h3>@endunless
  <div style="overflow-x:auto;">
    <table class="sp-tbl">
      <thead><tr><th>S/N</th><th>Stage</th><th>File</th><th>Note</th><th>By</th><th>Date</th><th></th></tr></thead>
      <tbody>
        <tr>
          <td>1</td><td>1 · Upload</td>
          @if ($spDigital)
            <td>@if ($plan->file_path){{ $plan->file_name ?: 'Plan' }} <span style="color:#6b7280;">{{ $spSize($plan->file_size) }}</span> · digital plotting @else Digital plotting (no file)@endif</td>
            <td>—</td><td>{{ $plan->uploaded_by_name }}</td><td style="white-space:nowrap;">{{ $plan->created_at?->format('d M Y H:i') }}</td>
            <td style="white-space:nowrap;">@if ($plotUrl)<a class="sp-link" href="{{ $plotUrl }}">Open on the map</a>@endif
              @if ($plan->file_path)@if ($plotUrl) · @endif<a class="sp-link" href="{{ $planFileUrl ?? $originalUrl }}" target="_blank" rel="noopener">Download</a>@endif</td>
          @else
          <td>{{ $plan->file_name ?: 'Plan' }} <span style="color:#6b7280;">{{ $spSize($plan->file_size) }}</span></td>
          <td>—</td><td>{{ $plan->uploaded_by_name }}</td><td style="white-space:nowrap;">{{ $plan->created_at?->format('d M Y H:i') }}</td>
          <td><a class="sp-link" href="{{ $originalUrl }}" target="_blank" rel="noopener">Download</a></td>
          @endif
        </tr>
        @foreach ($plan->files as $f)
          {{-- A correction sent as a picture has its own line, marked as such, and opens in the viewer (CR 201102026 item 1f). --}}
          @php $spIsMark = $spMarked->contains('id', $f->id); @endphp
          <tr>
            <td>{{ $loop->iteration + 1 }}</td>
            <td style="white-space:nowrap;">{{ $f->stage }} · {{ $f->kind_label }}@if ($spIsMark) <span style="display:inline-block;margin-left:4px;padding:1px 7px;border-radius:999px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;font-size:11px;font-weight:700;">Marked image</span>@endif</td>
            <td>{{ $f->file_name ?: 'File' }} <span style="color:#6b7280;">{{ $spSize($f->file_size) }}</span></td>
            <td style="max-width:360px;">{{ $f->note ?: '—' }}</td>
            <td>{{ $f->by_name }}</td>
            <td style="white-space:nowrap;">{{ $f->created_at?->format('d M Y H:i') }}</td>
            <td style="white-space:nowrap;">@if ($spIsMark)<a class="sp-link" href="{{ $fileUrl($f) }}" data-mi-open="marked" data-mi-src="{{ $fileUrl($f) }}">View</a> · @endif<a class="sp-link" href="{{ $fileUrl($f) }}" target="_blank" rel="noopener">Download</a></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</div>
@if ($spTabs)
</div>
@endif
{{-- The viewer the marked-plan links open; its pages are listed (hidden) here so it works on every page that shows this summary. --}}
<div hidden>@foreach ($spMarked as $f)<span data-mi-src="{{ $fileUrl($f) }}" data-mi-group="marked" data-mi-name="{{ $f->file_name ?: 'Marked page ' . $loop->iteration }}"></span>@endforeach</div>
@include('survey_module.survey_plans._marked_images', ['miFiles' => []])
