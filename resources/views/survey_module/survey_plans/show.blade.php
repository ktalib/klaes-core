@extends('survey_module.layouts.klaes')

@php
  use App\Models\Survey\SurveyPlanUpload as Plan;
  use App\Models\Survey\SurveyPlanFile as PlanFile;

  // A survey plan's page (CR 11112026-2, item 5): its four stages and the action open at each.
  $PageTitle = 'Survey Plan ' . $plan->upload_ref;
  $PageDescription = $plan->plan_type . ' · ' . $plan->unit . ' · ' . $plan->stage_status;
  $stage = $plan->stage_no;
  // A Digital Plotting has no file (Recording 5, 2026-11-16): its "plan" is the plotting, opened on the map.
  $isDigital = $plan->isDigital();
  $plotUrl = $isDigital ? route('survey-module.survey-plans.check-plan', $plan) : null;
  $original = $isDigital ? $plotUrl : route('survey-module.survey-plans.file', $plan);
  $fileUrl = fn ($f) => route('survey-module.survey-plans.stage-file', [$plan, $f]);
  // Which plan list this was opened from (user, 2026-11-19): keeps the sidebar and Back on that list.
  $spFrom = in_array(request('from'), ['gkn', 'ev', 'portal', 'signing'], true) ? request('from') : null;
  $spListUrl = $spFrom ? route(['gkn' => 'survey-module.gkn.uploaded-plans', 'ev' => 'survey-module.workflow.uploaded-plans',
      'portal' => 'survey-module.survey-plans.portal', 'signing' => 'survey-module.survey-plans.signing'][$spFrom]) : null;
  $spCheckMap = route('survey-module.survey-plans.check-plan', array_filter(['plan' => $plan->id, 'from' => $spFrom]));
  $final = $plan->latestFile(PlanFile::KIND_FINAL);
  $signed = $plan->latestFile(PlanFile::KIND_SIGNED);
  $corrections = $plan->files->where('kind', PlanFile::KIND_CORRECTION);
  // Digital Plotting: the plotting sent to the checker in the plotter's chosen format (2026-11-18).
  $plotted = $plan->latestFile(PlanFile::KIND_PLOTTED);
  $finalUrl = $final ? $fileUrl($final) : null;
  $ext = strtolower(pathinfo((string) $plan->file_name, PATHINFO_EXTENSION));
  $drawable = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true);
  // Sign steps (stage 2 Checked By / Passed By, 2026-12-02; stage 4 Surveyor-General, 2026-12-15): each slot's state for this viewer.
  $spSignCfg = ['result' => old('check_result', ''), 'hasImage' => ! empty($mySigner['path'] ?? null), 'urls' => [], 'slots' => []];
  foreach (\App\Models\Survey\SurveyPlanSignature::ALL_SLOTS as $slot => $slotLabel) {
      $sg = $plan->signatureIn($slot);
      $spSignCfg['urls'][$slot] = route('survey-module.survey-plans.signatures.sign', [$plan, $slot]);
      $spSignCfg['slots'][$slot] = ['signed' => (bool) $sg, 'name' => $sg->signer_name ?? '', 'image' => $sg ? $sg->image : '', 'at' => $sg?->signed_at?->format('d M Y H:i') ?? '', 'day' => $sg?->signed_at?->format('jS F') ?? '',
          'mine' => $sg && ((int) $sg->user_id === (int) auth()->id() || auth()->user()?->isSuperAdmin()), 'can' => (bool) (($canSlot ?? [])[$slot] ?? false)];
  }
@endphp

@section('page-title', $PageTitle . ' — KLAES')

@section('survey-content')
@include('survey_module.partials._flash')
@if ($errors->any())
  <div style="margin-bottom:12px;padding:10px 14px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b;border-radius:8px;font-size:13px;">
    @foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach
  </div>
@endif

<style>
  .sp-grid2 { display: grid; grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); grid-template-rows: auto auto; gap: 14px; }
  .sp-grid2 .sp-download { grid-row: span 2; }
  .sp-grid4 { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 14px; }
  @media (max-width: 1000px) { .sp-grid2, .sp-grid4 { grid-template-columns: minmax(0, 1fr); } .sp-grid2 .sp-download { grid-row: auto; } }
  .sp-box { border: 1px solid #e5e7eb; border-radius: 14px; padding: 16px; background: #fff; display: grid; gap: 12px; align-content: start; min-width: 0;
            box-shadow: 0 1px 2px rgba(16,24,40,.05), 0 4px 14px rgba(16,24,40,.05); position: relative; }
  .sp-box::before { content: ""; position: absolute; left: 0; top: 0; right: 0; height: 4px; border-radius: 14px 14px 0 0; background: linear-gradient(90deg, #1d4ed8, #0ea5e9); }
  .sp-box.tone-green::before { background: linear-gradient(90deg, #059669, #34d399); }
  .sp-box.tone-violet::before { background: linear-gradient(90deg, #7c3aed, #a78bfa); }
  .sp-box > .h { font-weight: 800; letter-spacing: .06em; text-transform: uppercase; font-size: 13px; color: #0f172a; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .sp-box > .h .n { display: inline-grid; place-items: center; width: 26px; height: 26px; border-radius: 8px; background: #1d4ed8; color: #fff; font-size: 12px; box-shadow: 0 2px 6px rgba(29,78,216,.35); }
  .sp-box.tone-green > .h .n { background: #059669; box-shadow: 0 2px 6px rgba(5,150,105,.35); }
  .sp-box.tone-violet > .h .n { background: #7c3aed; box-shadow: 0 2px 6px rgba(124,58,237,.35); }
  .sp-box > .h .sub { margin-left: auto; font-weight: 600; letter-spacing: 0; text-transform: none; font-size: 12px; color: #64748b; }
  .sp-box.done { border-color: #a7f3d0; background: #f0fdf4; }
  .sp-box.done > .h .n { background: #10b981; }
  /* Each step says which stage it belongs to and how far along it is (user, 2026-11-19). */
  .sp-step { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 999px; background: #eef2ff; color: #3730a3;
    border: 1px solid #c7d2fe; font-size: 10.5px; font-weight: 700; letter-spacing: .02em; text-transform: none; white-space: nowrap; }
  .sp-stepdesc { margin: -2px 0 4px; font-size: 12.5px; color: #475569; }
  .sp-box > .h .sp-step { padding: 1px 8px !important; border-radius: 999px !important; line-height: 1.5 !important; height: auto !important; min-height: 0 !important; box-shadow: none !important; }
  .sp-box.off { opacity: .55; }
  .sp-box p { margin: 0; font-size: 13px; color: #475569; line-height: 1.5; }
  .sp-box textarea, .sp-box input[type=file], .sp-box select { width: 100%; font-size: 13px; }
  .sp-box textarea { padding: 10px; border: 1.5px solid #d1d5db; border-radius: 10px; min-height: 90px; }
  .sp-box textarea:focus { outline: none; border-color: #1d4ed8; box-shadow: 0 0 0 3px #dbeafe; }
  .sp-drop { border: 2px dashed #cbd5e1; border-radius: 12px; padding: 14px; background: #f8fafc; text-align: center; font-size: 13px; color: #475569; }
  .sp-drop i { font-size: 22px; color: #64748b; display: block; margin-bottom: 6px; }

  /* Markup board (user, 2026-11-12: bigger, full screen, colour swatches, better tools). */
  .sp-work { display: grid; gap: 10px; }
  .sp-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 8px; border-radius: 12px; background: #0f172a; color: #e2e8f0; }
  .sp-grp { display: inline-flex; align-items: center; gap: 2px; padding: 3px; border-radius: 10px; background: rgba(255,255,255,.08); }
  .sp-grp[hidden] { display: none; }
  .sp-ib { width: 34px; height: 34px; display: inline-grid; place-items: center; border: 0; border-radius: 8px; background: transparent; color: #cbd5e1; cursor: pointer; font-size: 14px; }
  .sp-ib:hover { background: rgba(255,255,255,.14); color: #fff; }
  .sp-ib.on { background: #2563eb; color: #fff; box-shadow: 0 2px 8px rgba(37,99,235,.5); }
  .sp-ib[disabled] { opacity: .35; cursor: default; }
  .sp-ib .dot { display: block; border-radius: 50%; background: currentColor; }
  .sp-sw { width: 24px; height: 24px; border-radius: 50%; border: 2px solid rgba(255,255,255,.3); cursor: pointer; padding: 0; margin: 0 3px; transition: transform .1s; }
  .sp-sw:hover { transform: scale(1.12); }
  .sp-sw.on { border-color: #fff; box-shadow: 0 0 0 2px #60a5fa; transform: scale(1.15); }
  .sp-zoom { min-width: 46px; text-align: center; font-size: 12px; font-weight: 700; color: #e2e8f0; padding: 0 4px; }
  .sp-bar .sp-spacer { flex: 1; }
  .sp-full-btn { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 12px; border: 0; border-radius: 8px; background: #f8fafc; color: #0f172a; font-weight: 700; font-size: 12px; cursor: pointer; }
  .sp-full-btn:hover { background: #fff; }
  .sp-stage { position: relative; border-radius: 12px; overflow: auto; height: 70vh; min-height: 420px;
              background: #e2e8f0 radial-gradient(#cbd5e1 1px, transparent 1px) 0 0 / 16px 16px; box-shadow: inset 0 0 0 1px #cbd5e1; }
  .sp-stage .sp-canvas-wrap { position: relative; margin: 16px auto; box-shadow: 0 6px 24px rgba(15,23,42,.18); background: #fff; }
  .sp-stage canvas { display: block; max-width: none; }
  .sp-stage #spInk { position: absolute; left: 0; top: 0; cursor: crosshair; touch-action: none; }
  .sp-stage.erase #spInk { cursor: cell; }
  .sp-hint { font-size: 12px; color: #64748b; display: flex; gap: 14px; flex-wrap: wrap; }
  .sp-hint kbd { font: 11px ui-monospace, Consolas, monospace; padding: 1px 5px; border: 1px solid #cbd5e1; border-bottom-width: 2px; border-radius: 4px; background: #fff; color: #334155; }
  .sp-work.full { position: fixed; inset: 0; z-index: 2000; background: #0b1220; padding: 12px; grid-template-rows: auto 1fr auto; }
  .sp-work.full .sp-stage { height: auto; min-height: 0; }
  .sp-work.full .sp-hint { color: #94a3b8; }
  .sp-work .sp-full-only { display: none; }
  .sp-work.full .sp-full-only { display: inline-flex; }
  body.sp-noscroll { overflow: hidden; }

  .sp-thumbs { display: grid; grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); gap: 10px; }
  .sp-thumbs:empty { display: none; }
  .sp-thumbs figure { margin: 0; border: 1px solid #e2e8f0; border-radius: 10px; padding: 6px; background: #fff; font-size: 11px; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
  .sp-thumbs img { display: block; width: 100%; height: 90px; object-fit: contain; background: #f8fafc; border-radius: 6px; }
  .sp-empty { font-size: 12px; color: #94a3b8; padding: 12px; border: 1px dashed #e2e8f0; border-radius: 10px; text-align: center; }
  .sp-method { display: inline-flex; border: 1px solid #d1d5db; border-radius: 10px; overflow: hidden; }
  .sp-method label { padding: 8px 16px; cursor: pointer; font-weight: 600; font-size: 13px; }
  .sp-method input { position: absolute; opacity: 0; }
  .sp-method input:checked + span { color: #fff; }
  .sp-method label:has(input:checked) { background: #1d4ed8; color: #fff; }
  .sp-section { display: grid; gap: 14px; margin-top: 18px; }
  .sp-section > h3 { margin: 0; font-size: 17px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 10px; }
  .sp-section > h3 .ic { width: 34px; height: 34px; border-radius: 10px; display: inline-grid; place-items: center; background: linear-gradient(135deg, #1d4ed8, #0ea5e9); color: #fff; font-size: 15px; }
  .sp-section > h3 small { font-weight: 500; font-size: 13px; color: #64748b; }
  .sp-pass { border: 1.5px dashed #86efac; background: linear-gradient(135deg, #f0fdf4, #ffffff); }
  .sp-pass::before { display: none; }
  /* Stage 2 Sign (2026-12-02). */
  .sp-sig { border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px; display: grid; gap: 8px; background: #f8fafc; }
  .sp-sig-h { font-weight: 800; font-size: 13px; color: #0f172a; }
  .sp-sig-who { font-weight: 500; color: #64748b; font-size: 12px; margin-left: 4px; }
  .sp-sig-done { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .sp-sig-done img { height: 42px; max-width: 160px; object-fit: contain; background: #fff; border: 1px solid #a7f3d0; border-radius: 6px; padding: 2px 6px; }
  .sp-sig-done b { display: block; font-size: 13px; } .sp-sig-done small { color: #64748b; font-size: 12px; }
  .sp-sig-row { display: flex; gap: 16px; flex-wrap: wrap; }
  .sp-sig-form { display: grid; gap: 8px; }
  .sp-sig-form input[type=password], .sp-sig-form input[type=text] { padding: 8px 10px; border: 1.5px solid #d1d5db; border-radius: 8px; font-size: 14px; width: 100%; }
  .sp-sig-wait { font-size: 12.5px; color: #64748b; } .sp-sig-warn { font-size: 12.5px; color: #b45309; }
  .sp-sig-msg { font-size: 12.5px; color: #047857; margin: 0; } .sp-sig-err { font-size: 12.5px; color: #b91c1c; margin: 0; }
  /* Stage 1 Plot's parts, the flow notes and the stage 3 rounds (2026-12-15). */
  .sp-sub-list { display: grid; gap: 6px; font-size: 13px; color: #475569; }
  .sp-sub-list .ok { color: #047857; } .sp-sub-list i { width: 16px; }
  .sp-link { color: #1d4ed8; font-weight: 600; margin-left: 6px; }
  .sp-flow { display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-radius: 10px; font-size: 12.5px; font-weight: 600; }
  .sp-flow.back { background: #fff7ed; color: #9a3412; border: 1px solid #fed7aa; }
  .sp-flow.on { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
  .sp-round { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 999px; background: #fff7ed; color: #9a3412; border: 1px solid #fed7aa; font-size: 11px; font-weight: 700; }
  .sp-sgprev { border: 1px solid #e2e8f0; border-radius: 10px; background: #fff; padding: 10px; display: grid; justify-items: center; gap: 2px; font: 12px "Times New Roman", serif; color: #111; }
  .sp-sgprev .line { width: 190px; border-bottom: 1.5px dotted #111; height: 46px; display: flex; align-items: flex-end; justify-content: center; }
  .sp-sgprev .line img { max-height: 44px; max-width: 180px; object-fit: contain; }
  .sp-sgprev .date { margin-top: 4px; } .sp-sgprev .date span { display: inline-block; min-width: 120px; border-bottom: 1.5px dotted #111; font-style: italic; }
</style>

<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
  <a class="btn btn-secondary" href="{{ $spListUrl ?: (url()->previous() !== url()->current() ? url()->previous() : route('survey-module.survey-plans.index')) }}"><i class="fas fa-arrow-left"></i> Back</a>
</div>

{{-- Open Stages (Kunle, 2026-11-18): everything about the plan opens from here. Each stage belongs to one person:
     1 Upload and 3 Final Survey Plan the surveyor who drew it, 2 Check the checking unit, 4 Sign the SG/DSG only.
     A stage that is not open to the person viewing is shown greyed, with who has it. --}}
<div style="display:grid;gap:12px;">
  @include('survey_module.survey_plans._plan_summary', ['originalUrl' => $original, 'planFileUrl' => route('survey-module.survey-plans.file', $plan), 'plotUrl' => $plotUrl, 'spTabs' => true, 'traverse' => $traverse, 'spCanReset' => $canReset ?? false])

  {{-- ============ Stage 1 · Submission/Upload (user's whiteboard, 2026-12-15) ============
       Manual: Step 1 Upload, done on upload. Digital: Step 1 Plot (the plotting and its raw upload, then Generate Plan for
       the Application Plan), Step 2 Upload: only step 2 sends the plan to the checking unit. --}}
  @php
    $s1Held = ! $plan->isSubmitted();
    $s1App = $plan->latestFile(PlanFile::KIND_APPLICATION);
    $s1Generated = \App\Models\Survey\SurveyApplicationPlan::installed() && $plan->applicationPlan()->exists();
    $s1Beacons = is_array($plan->plot_data) ? ($plan->plot_data['beacons'] ?? $plan->referenceBeacons->count()) : $plan->referenceBeacons->count();
  @endphp
  @if ($s1Held && $canFinal)
    <div class="sp-section">
      <h3><span class="ic"><i class="fas fa-map-location-dot"></i></span> Stage 1 · Submission/Upload <small>Surveyor · Digital · with you until step 2</small></h3>
      <div class="sp-grid4">
        <div class="sp-box {{ $s1Generated ? 'done' : '' }}">
          <div class="h"><span class="n">@if ($s1Generated)<i class="fas fa-check"></i>@else 1 @endif</span> Plot <span class="sp-step">Stage 1 · Step 1 of 2</span> <span class="sub">Digital</span></div>
          <p class="sp-stepdesc">Plot the plan (COGO) with its raw upload, then generate the Application Plan from the plotting.</p>
          <div class="sp-sub-list">
            <div class="ok"><i class="fas fa-check-circle"></i> Plotted: {{ $s1Beacons }} beacons <a class="sp-link" href="{{ $plotUrl }}" target="_blank" rel="noopener">Preview on the map</a></div>
            @if ($plan->file_path)
              <div class="ok"><i class="fas fa-check-circle"></i> Raw upload: {{ $plan->file_name }} <a class="sp-link" href="{{ route('survey-module.survey-plans.file', $plan) }}" target="_blank" rel="noopener">Download</a></div>
            @else
              <div><i class="far fa-circle"></i> No raw file: plotted before the raw upload was asked for.</div>
            @endif
            <div class="{{ $s1Generated ? 'ok' : '' }}"><i class="{{ $s1Generated ? 'fas fa-check-circle' : 'far fa-circle' }}"></i> Application Plan {{ $s1Generated ? 'generated' : 'not generated yet' }}</div>
          </div>
          <div>@include('survey_module.survey_plans._generate_plan_button', ['gpPlan' => $plan, 'gpClass' => 'btn btn-primary btn-sm', 'gpLabel' => $s1Generated ? 'Open the Application Plan' : 'Generate Plan'])</div>
        </div>
        <form method="POST" action="{{ route('survey-module.survey-plans.submit', $plan) }}" enctype="multipart/form-data" class="sp-box tone-green {{ $s1Generated ? '' : 'off' }}">
          @csrf
          <div class="h"><span class="n">2</span> Upload <span class="sp-step">Stage 1 · Step 2 of 2</span> <span class="sub">Digital</span></div>
          <p>Upload the Application Plan. It then goes to {{ $plan->unit }} for checking (stage 2).</p>
          <input type="file" name="application_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" required @disabled(! $s1Generated)>
          <input type="text" name="note" maxlength="2000" placeholder="Remark (optional)" style="padding:8px;border:1.5px solid #d1d5db;border-radius:6px;" @disabled(! $s1Generated)>
          <div><button class="btn btn-success" type="submit" @disabled(! $s1Generated) @if (! $s1Generated) title="Generate the Application Plan first (step 1)" @endif><i class="fas fa-paper-plane"></i> Upload and send to {{ $plan->unit }}</button></div>
        </form>
      </div>
    </div>
  @elseif ($s1Held)
    <div class="sp-box off">
      <div class="h"><span class="n">1</span> Stage 1 · Submission/Upload <span class="sub">{{ $plan->uploaded_by_name }}</span></div>
      <p>With {{ $plan->uploaded_by_name }}: plotted; the Application Plan is still to be generated and uploaded (step 2) before it goes to {{ $plan->unit }}.</p>
    </div>
  @else
  <div class="sp-box done">
    <div class="h"><span class="n"><i class="fas fa-check"></i></span> Stage 1 · Submission/Upload <span class="sub">{{ $plan->uploaded_by_name }} · {{ ($plan->submitted_at ?? $plan->created_at)?->format('d M Y H:i') }}</span></div>
    <p>{{ $isDigital ? 'Step 1 Plot, step 2 Upload' : 'Step 1 Upload (manual)' }}: sent to {{ $plan->unit }}. Preview only.</p>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      @if ($plan->file_path)<a class="btn btn-secondary btn-sm" href="{{ route('survey-module.survey-plans.file', $plan) }}" target="_blank" rel="noopener"><i class="fas fa-eye"></i> {{ $isDigital ? 'Raw upload' : 'Preview plan' }}</a>@endif
      @if ($isDigital)<a class="btn btn-secondary btn-sm" href="{{ $plotUrl }}" target="_blank" rel="noopener"><i class="fas fa-map-location-dot"></i> Preview on the map</a>@endif
      @if ($s1App)<a class="btn btn-secondary btn-sm" href="{{ $fileUrl($s1App) }}" target="_blank" rel="noopener"><i class="fas fa-file-lines"></i> Application Plan</a>@endif
    </div>
    {{-- No marked plan on Stage 1 (user, 2026-11-22): it is under Stage 3, Step 1. --}}
  </div>
  @endif

  {{-- ============ Stage 2 · Checking and Passing: the checking unit (user's whiteboard, 2026-12-15) ============
       1 Download, 2 Check, then by the answer to "Any corrections?":
         corrections:    3 Mark for corrections, 4 Upload corrections -> back to the surveyor (stage 3, Correction);
         no corrections: 3 Sign (Checked By, Passed By), 4 Upload for final signing -> the SG/DSG (stage 4). --}}
  @php $spRounds = $plan->correctionRounds(); @endphp
  @if ($plan->isStageOpen(2) && $canCheck)
    <div class="sp-section" x-data="spStage2(@js($spSignCfg))">
      <h3><span class="ic"><i class="fas fa-ruler-combined"></i></span> Stage 2 · Checking and Passing <small>{{ $plan->unit }}</small>@if ($spRounds)<span class="sp-round" style="margin-left:8px;" title="The surveyor sent the corrected plan back"><i class="fas fa-rotate"></i> Corrected plan · check {{ $spRounds + 1 }}</span>@endif @if (\App\Services\Survey\SurveyPlanStages::isAdminOverride(auth()->user(), $plan))<span title="You uploaded this plan. Super Admins may still act on it." style="margin-left:8px;display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;font-size:11px;font-weight:700;vertical-align:middle;"><i class="fas fa-user-shield"></i> Admin override · own upload</span>@endif</h3>
      <form method="POST" action="{{ route('survey-module.survey-plans.corrections', $plan) }}" enctype="multipart/form-data" id="spCorrForm">
        @csrf
        @if ($spFrom)<input type="hidden" name="from" value="{{ $spFrom }}">@endif
        <div class="sp-grid2">
          <div class="sp-box sp-download" style="grid-row:span 3;align-self:start;">
            <div class="h"><span class="n">1</span> Download <span class="sp-step">Stage 2 · Step 1 of 4</span>
              <span class="sub">
                <a class="btn btn-primary btn-sm" href="{{ $spCheckMap }}" target="_blank" rel="noopener"><i class="fas fa-map-location-dot"></i> Check on the map</a>
                @if ($isDigital && $plotted && $plotted->file_path !== PlanFile::GENERATED_TRAVERSE) <a class="btn btn-secondary btn-sm" href="{{ $fileUrl($plotted) }}"><i class="fas fa-file-arrow-down"></i> Plotted data ({{ Plan::CHECK_FORMATS[$plotted->note] ?? 'file' }})</a>@endif
                @if ($plan->file_path) <a class="btn btn-secondary btn-sm" href="{{ route('survey-module.survey-plans.file', $plan) }}" target="_blank" rel="noopener"><i class="fas fa-download"></i> Download plan</a>@endif
              </span>
            </div>
            <p>Download the plan and open it on the map: the coordinate system and the reference coordinate come from the upload. Then check it (step 2).@if ($drawable) Corrections can be marked on the plan here (step 3); use <strong>Full screen</strong> to see the whole plan.@endif</p>
            @if ($spRounds && ($spCorrected = $plan->latestFile(PlanFile::KIND_CORRECTED)))
              <div class="sp-flow back"><i class="fas fa-rotate"></i> Corrected by {{ $spCorrected->by_name }} on {{ $spCorrected->created_at?->format('d M Y H:i') }}@if ($spCorrected->note) · {{ $spCorrected->note }}@endif
                <a class="sp-link" href="{{ $fileUrl($spCorrected) }}" target="_blank" rel="noopener"><i class="fas fa-download"></i> Corrected plan</a></div>
            @endif
            @if ($isDigital)
              {{-- Traverse + reference beacons as a card, not a download (user, 2026-11-18). --}}
              <div class="sp-box" style="box-shadow:none;">
                <div class="h"><i class="fas fa-route"></i> Traverse + reference beacons</div>
                @include('survey_module.survey_plans._traverse_table', ['tvPlan' => $plan, 'tvLines' => $traverse])
              </div>
            @endif
            @if ($drawable)
              <div class="sp-work" id="spWork">
                <div class="sp-bar" id="spTools" role="toolbar" aria-label="Markup tools">
                  <div class="sp-grp" aria-label="Tools">
                    <button type="button" class="sp-ib on" data-tool="pen" title="Pen (P)" aria-label="Pen"><i class="fas fa-pen"></i></button>
                    <button type="button" class="sp-ib" data-tool="hl" title="Highlighter (H)" aria-label="Highlighter"><i class="fas fa-highlighter"></i></button>
                    <button type="button" class="sp-ib" data-tool="line" title="Line (L) · hold Shift for straight angles" aria-label="Line"><i class="fas fa-minus"></i></button>
                    <button type="button" class="sp-ib" data-tool="arrow" title="Arrow (A)" aria-label="Arrow"><i class="fas fa-arrow-right-long"></i></button>
                    <button type="button" class="sp-ib" data-tool="box" title="Box (B)" aria-label="Box"><i class="far fa-square"></i></button>
                    <button type="button" class="sp-ib" data-tool="ellipse" title="Circle (C)" aria-label="Circle"><i class="far fa-circle"></i></button>
                    <button type="button" class="sp-ib" data-tool="text" title="Text (T)" aria-label="Text"><i class="fas fa-font"></i></button>
                    <button type="button" class="sp-ib" data-tool="erase" title="Eraser (E): click a mark to remove it" aria-label="Eraser"><i class="fas fa-eraser"></i></button>
                  </div>
                  <div class="sp-grp" role="radiogroup" aria-label="Colour" id="spColors">
                    @foreach (['#dc2626' => 'Red', '#2563eb' => 'Blue', '#16a34a' => 'Green', '#ea580c' => 'Orange', '#9333ea' => 'Purple', '#111827' => 'Black'] as $hex => $name)
                      <button type="button" class="sp-sw {{ $loop->first ? 'on' : '' }}" data-color="{{ $hex }}" style="background:{{ $hex }}" title="{{ $name }}" aria-label="{{ $name }}" role="radio" aria-checked="{{ $loop->first ? 'true' : 'false' }}"></button>
                    @endforeach
                  </div>
                  <div class="sp-grp" aria-label="Thickness" id="spWidths">
                    <button type="button" class="sp-ib" data-w="2" title="Thin" aria-label="Thin"><span class="dot" style="width:5px;height:5px"></span></button>
                    <button type="button" class="sp-ib on" data-w="4" title="Medium" aria-label="Medium"><span class="dot" style="width:9px;height:9px"></span></button>
                    <button type="button" class="sp-ib" data-w="8" title="Thick" aria-label="Thick"><span class="dot" style="width:14px;height:14px"></span></button>
                  </div>
                  <div class="sp-grp" aria-label="History">
                    <button type="button" class="sp-ib" id="spUndo" title="Undo (Ctrl+Z)" aria-label="Undo"><i class="fas fa-rotate-left"></i></button>
                    <button type="button" class="sp-ib" id="spRedo" title="Redo (Ctrl+Y)" aria-label="Redo"><i class="fas fa-rotate-right"></i></button>
                    <button type="button" class="sp-ib" id="spClearInk" title="Clear all marks on this page" aria-label="Clear marks"><i class="fas fa-trash-can"></i></button>
                  </div>
                  <div class="sp-grp" aria-label="Zoom">
                    <button type="button" class="sp-ib" id="spZoomOut" title="Zoom out (-)" aria-label="Zoom out"><i class="fas fa-magnifying-glass-minus"></i></button>
                    <span class="sp-zoom" id="spZoomPct">100%</span>
                    <button type="button" class="sp-ib" id="spZoomIn" title="Zoom in (+)" aria-label="Zoom in"><i class="fas fa-magnifying-glass-plus"></i></button>
                    <button type="button" class="sp-ib" id="spZoomFit" title="Fit the whole plan (0)" aria-label="Fit"><i class="fas fa-expand"></i></button>
                  </div>
                  <div class="sp-grp" id="spPageNav" hidden aria-label="Pages">
                    <button type="button" class="sp-ib" id="spPrev" aria-label="Previous page"><i class="fas fa-chevron-left"></i></button>
                    <span class="sp-zoom">Page <span id="spPageNo">1</span>/<span id="spPages">1</span></span>
                    <button type="button" class="sp-ib" id="spNext" aria-label="Next page"><i class="fas fa-chevron-right"></i></button>
                  </div>
                  <span class="sp-spacer"></span>
                  <button type="button" class="sp-full-btn sp-full-only" id="spAddPageFull" style="background:#2563eb;color:#fff;"><i class="fas fa-plus"></i> Add this marked page</button>
                  <button type="button" class="sp-full-btn" id="spFull" title="Full screen (F)"><i class="fas fa-up-right-and-down-left-from-center"></i> <span>Full screen</span></button>
                </div>
                <div class="sp-stage" id="spStage">
                  <div class="sp-canvas-wrap" id="spWrap"><canvas id="spBase"></canvas><canvas id="spInk"></canvas></div>
                  <p id="spLoading" style="padding:20px;position:absolute;inset:0;margin:0;">Loading the plan…</p>
                </div>
                <div class="sp-hint"><span><kbd>Ctrl</kbd>+<kbd>Z</kbd> undo</span><span><kbd>+</kbd> <kbd>-</kbd> zoom</span><span>Ctrl + mouse wheel zooms</span><span><kbd>F</kbd> full screen</span><span><kbd>Esc</kbd> close full screen</span></div>
              </div>
            @elseif (! $isDigital)
              <div class="sp-drop"><i class="fas fa-file-circle-exclamation"></i>This file type cannot be drawn on in the browser. Download it, mark it, and upload the marked copy with the corrections.</div>
            @endif
          </div>

          {{-- Step 2 Check (Kunle, 2026-12-02): on location or not, corrections or none. --}}
          <div class="sp-box tone-violet">
            <div class="h"><span class="n">2</span> Check <span class="spc-req" style="color:#dc2626;">*</span> <span class="sp-step">Stage 2 · Step 2 of 4</span></div>
            <p class="sp-stepdesc">Does the plan fall on its location on the map?</p>
            @foreach (Plan::CHECK_LOCATIONS as $k => $label)
              <label style="display:flex;gap:8px;align-items:center;font-size:13.5px;font-weight:600;cursor:pointer;">
                <input type="radio" name="check_location" value="{{ $k }}" required @checked(old('check_location') === $k)> {{ $label }}
              </label>
            @endforeach
            <p class="sp-stepdesc" style="margin-top:6px;">Any corrections?</p>
            @foreach (Plan::CHECK_RESULTS as $k => $label)
              <label style="display:flex;gap:8px;align-items:center;font-size:13.5px;font-weight:600;cursor:pointer;">
                <input type="radio" name="check_result" value="{{ $k }}" required x-model="result"> {{ $label }}
              </label>
            @endforeach
            <label style="font-size:13px;font-weight:600;" x-show="result !== ''" x-cloak>
              <span x-text="result === 'corrections' ? 'What has to be corrected *' : 'Remark (optional)'"></span>
              <textarea name="note" maxlength="2000" :required="result === 'corrections'" placeholder="e.g. Bearing on line 3-4 does not close; check beacon A0879A">{{ old('note') }}</textarea>
            </label>
          </div>

          {{-- Corrections: step 3 Mark for corrections, step 4 Upload corrections, back to the surveyor for stage 3. --}}
          <div class="sp-box" x-show="result === 'corrections'" x-cloak>
            <div class="h"><span class="n">3</span> Mark for corrections <span class="sp-step">Stage 2 · Step 3 of 4</span> <span class="sub" id="spPageCount">0 pages</span></div>
            <p class="sp-stepdesc">Mark the corrections on the plan (step 1's board) and add each marked page.</p>
            @if ($drawable)
              <div><button type="button" class="btn btn-primary btn-sm" id="spAddPage"><i class="fas fa-plus"></i> Add this marked page</button></div>
            @endif
            <div class="sp-thumbs" id="spThumbs"></div>
            <div class="sp-empty" id="spThumbsEmpty">No marked pages yet.</div>
            <div id="spMarkupInputs"></div>
          </div>
          <div class="sp-box tone-green" x-show="result === 'corrections'" x-cloak>
            <div class="h"><span class="n">4</span> Upload corrections <span class="sp-step">Stage 2 · Step 4 of 4</span></div>
            <p class="sp-stepdesc">Upload a marked copy if you have one (optional), then send the corrections back.</p>
            <label style="font-size:13px;font-weight:600;">Marked copy (optional)
              <input type="file" name="correction_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" style="margin-top:6px;" :disabled="result !== 'corrections'">
            </label>
            <div class="sp-flow back"><i class="fas fa-arrow-rotate-left"></i> Goes back to {{ $plan->uploaded_by_name }} for correction (stage 3), then comes back here for checking.</div>
            <div><button class="btn btn-success" type="submit"><i class="fas fa-reply"></i> Send back to {{ $plan->uploaded_by_name }} (Stage 3)</button></div>
          </div>

          {{-- No corrections: step 3 Sign (Checked By, Passed By), step 4 Upload for final signing, to the SG/DSG (stage 4). --}}
          <div class="sp-box" x-show="result === 'none'" x-cloak>
            <div class="h"><span class="n">3</span> Sign <span class="sp-step">Stage 2 · Step 3 of 4</span></div>
            <p class="sp-stepdesc">Checked By and Passed By sign digitally, each with their own password or an email OTP. The signatures go on the Application Plan.</p>
            @foreach (\App\Models\Survey\SurveyPlanSignature::SLOTS as $slot => $slotLabel)
              @include('survey_module.survey_plans._sign_slot', ['slot' => $slot, 'slotLabel' => $slotLabel, 'slotWho' => $slot === 'checked' ? 'a checker of ' . $plan->unit : 'the head of ' . $plan->unit])
            @endforeach
          </div>
          <div class="sp-box tone-green" x-show="result === 'none'" x-cloak :class="! bothSigned && 'off'">
            <div class="h"><span class="n">4</span> Upload for final signing <span class="sp-step">Stage 2 · Step 4 of 4</span></div>
            <p class="sp-stepdesc">KLAES prints both signatures on the Application Plan. Upload a signed copy as well if you have one (optional).</p>
            @if (\App\Models\Survey\SurveyApplicationPlan::installed())
              <div><a class="btn btn-secondary btn-sm" href="{{ route('survey-module.survey-plans.application-plan', $plan) }}" target="_blank" rel="noopener"><i class="fas fa-eye"></i> Open the signed Application Plan</a></div>
            @endif
            <input type="file" name="signed_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" :disabled="result !== 'none'">
            <div class="sp-flow on"><i class="fas fa-arrow-right"></i> No corrections: goes straight to the SG/DSG for signing (stage 4). Stage 3 is skipped.</div>
            <div><button class="btn btn-success" type="submit" :disabled="! bothSigned" :title="bothSigned ? '' : 'Both Checked By and Passed By sign first (step 3)'"><i class="fas fa-paper-plane"></i> Send to the SG/DSG for signing (Stage 4)</button></div>
          </div>
        </div>
      </form>
    </div>
  @elseif ($plan->isStageOpen(2))
    <div class="sp-box off">
      <div class="h"><span class="n">2</span> Stage 2 · Checking and Passing <span class="sub">{{ $plan->unit }}</span></div>
      <p>With {{ $plan->unit }} for checking{{ $spRounds ? ' again: the corrected plan came back (check ' . ($spRounds + 1) . ')' : '' }}.@if (\App\Services\Survey\SurveyPlanStages::isOwnPlan(auth()->user(), $plan)) You uploaded this plan, so its check is done by the checking unit.@endif</p>
    </div>
  @elseif ($plan->isStageDone(2))
    {{-- Every stage done stays on the page (Kunle, 2026-12-02: "the number of stages that the file has gone through should always show"). --}}
    @php $s2Checked = $plan->latestFile(PlanFile::KIND_CHECKED); @endphp
    <div class="sp-box done">
      <div class="h"><span class="n"><i class="fas fa-check"></i></span> Stage 2 · Checking and Passing <span class="sub">{{ $plan->unit }}@if ($plan->checked_by_name) · {{ $plan->checked_by_name }}@endif @if ($plan->checked_at) · {{ $plan->checked_at->format('d M Y H:i') }}@endif</span></div>
      <p>{{ $plan->check_location_label ?? 'Checked' }}@if ($plan->check_result_label) · {{ $plan->check_result_label }}@endif @if ($plan->check_note) · {{ $plan->check_note }}@endif</p>
      @if ($plan->passedCheck())
        <div class="sp-flow on"><i class="fas fa-arrow-right"></i> No corrections: sent to the SG/DSG for signing (stage 4){{ $spRounds ? ' after ' . $spRounds . ' correction round' . ($spRounds > 1 ? 's' : '') : '' }}.</div>
      @else
        <div class="sp-flow back"><i class="fas fa-arrow-rotate-left"></i> Corrections: sent back to {{ $plan->uploaded_by_name }} for correction (stage 3).</div>
      @endif
      @if (\App\Models\Survey\SurveyPlanSignature::installed() && $plan->signatures->isNotEmpty())
        <div class="sp-sig-row">
          @foreach (\App\Models\Survey\SurveyPlanSignature::SLOTS as $slot => $slotLabel)
            @php $sg = $plan->signatureIn($slot); @endphp
            @if ($sg)<div class="sp-sig-done">@if ($sg->image)<img src="{{ $sg->image }}" alt="Signature">@endif<div><b>{{ $slotLabel }}: {{ $sg->signer_name }}</b><small>Signed {{ $sg->signed_at?->format('d M Y H:i') }}</small></div></div>@endif
          @endforeach
        </div>
      @endif
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        @if ($s2Checked)<a class="btn btn-secondary btn-sm" href="{{ $fileUrl($s2Checked) }}" target="_blank" rel="noopener"><i class="fas fa-file-signature"></i> Signed Application Plan</a>@endif
        @if ($plan->currentCorrections()->isNotEmpty() && ! $plan->passedCheck())<span class="sp-step" style="align-self:center;">{{ $plan->currentCorrections()->count() }} marked page(s) sent back to the surveyor</span>@endif
      </div>
    </div>
  @endif

  {{-- ============ Stage 3 · Correction: the surveyor who drew it (user's whiteboard, 2026-12-15) ============
       Only when stage 2 found corrections: 1 Download, 2 Effect corrections, 3 Upload back to stage 2 (checked again). --}}
  @php $s3Marked = $plan->currentCorrections(); @endphp
  @if ($plan->isStageOpen(3) && $canFinal)
    <div class="sp-section" x-data="{ produced: @js(old('produced', '')), got: false }">
      <h3><span class="ic"><i class="fas fa-pen-ruler"></i></span> Stage 3 · Correction <small>Surveyor · {{ $plan->uploaded_by_name }}</small>@if ($spRounds)<span class="sp-round" style="margin-left:8px;"><i class="fas fa-rotate"></i> Round {{ $spRounds + 1 }}</span>@endif</h3>
      <form method="POST" action="{{ route('survey-module.survey-plans.final', $plan) }}" enctype="multipart/form-data" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px;">
        @csrf
        @if ($spFrom)<input type="hidden" name="from" value="{{ $spFrom }}">@endif
        <div class="sp-box" :class="got && 'done'">
          <div class="h"><span class="n">1</span> Download <span class="sp-step">Stage 3 · Step 1 of 3</span> <span class="sub">corrections from {{ $plan->unit }}</span></div>
          <p class="sp-stepdesc">Download the plan and the corrections {{ $plan->unit }} marked on it.</p>
          {{-- Open the marked plan here, not only download it (CR 201102026 item 1d). --}}
          @if ($s3Marked->isNotEmpty())
            @include('survey_module.survey_plans._marked_images', ['miFiles' => $s3Marked, 'miTitle' => 'Marked plan: click a page to open it'])
          @endif
          <p><strong>What to correct:</strong> {{ $plan->check_note ?: optional($s3Marked->last())->note ?: '—' }}</p>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            @if ($plan->file_path)<a class="btn btn-secondary btn-sm" href="{{ route('survey-module.survey-plans.file', $plan) }}" target="_blank" rel="noopener" @click="got = true"><i class="fas fa-download"></i> Download plan</a>@endif
            @foreach ($s3Marked->filter(fn ($f) => ! str_starts_with((string) $f->file_mime, 'image/')) as $mf)<a class="btn btn-secondary btn-sm" href="{{ $fileUrl($mf) }}" target="_blank" rel="noopener" @click="got = true"><i class="fas fa-file-arrow-down"></i> Marked copy</a>@endforeach
          </div>
        </div>
        <div class="sp-box">
          <div class="h"><span class="n">2</span> Effect corrections <span class="sp-step">Stage 3 · Step 2 of 3</span></div>
          <p class="sp-stepdesc">Make the corrections: in other software, or on the plotting in KLAES and regenerate the Application Plan.</p>
          <label style="display:flex;gap:8px;align-items:center;font-size:13.5px;font-weight:600;"><input type="radio" name="produced" value="manual" x-model="produced"> Manual (other software)</label>
          <label style="display:flex;gap:8px;align-items:center;font-size:13.5px;font-weight:600;"><input type="radio" name="produced" value="digital" x-model="produced"> Digital (KLAES Digital Plotting)</label>
          <p x-show="produced === 'digital'" x-cloak>Correct it on <a class="sp-link" style="margin:0" href="{{ $isDigital ? $plotUrl : route('survey-module.survey-plans.digital') }}" target="_blank" rel="noopener">Digital Plotting</a>, then regenerate the plan.</p>
          <div>@include('survey_module.survey_plans._generate_plan_button', ['gpPlan' => $plan, 'gpClass' => 'btn btn-primary btn-sm', 'gpLabel' => 'Regenerate the Application Plan'])</div>
        </div>
        <div class="sp-box tone-green">
          <div class="h"><span class="n">3</span> Upload back to Stage 2 <span class="sp-step">Stage 3 · Step 3 of 3</span></div>
          <p>Upload the corrected plan. It goes back to {{ $plan->unit }} to be checked again (stage 2).</p>
          <input type="file" name="final_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" required>
          <input type="text" name="note" maxlength="2000" placeholder="What was corrected (optional)" style="padding:8px;border:1.5px solid #d1d5db;border-radius:6px;">
          <div class="sp-flow back"><i class="fas fa-arrow-rotate-left"></i> Back to {{ $plan->unit }} for checking: passed, it goes to the SG; more corrections, it comes back here.</div>
          <div><button class="btn btn-success" type="submit"><i class="fas fa-paper-plane"></i> Upload back to {{ $plan->unit }} (Stage 2)</button></div>
        </div>
      </form>
    </div>
  @elseif ($plan->isStageOpen(3))
    <div class="sp-box off">
      <div class="h"><span class="n">3</span> Stage 3 · Correction <span class="sub">{{ $plan->uploaded_by_name }}</span></div>
      <p>With {{ $plan->uploaded_by_name }}{{ $plan->source === 'portal' ? ' on the KN-MLPP-SG portal' : '' }} to effect the corrections and upload the plan back for checking.</p>
      {{-- The marked plan opens here too (CR 201102026 item 1d). --}}
      @if ($s3Marked->isNotEmpty())<div style="display:grid;gap:6px;">@include('survey_module.survey_plans._marked_images', ['miFiles' => $s3Marked, 'miTitle' => 'Marked plan sent back: click a page to open it'])</div>@endif
    </div>
  @elseif ($plan->isStageDone(3) || $spRounds)
    @php $s3Last = $plan->latestFile(PlanFile::KIND_CORRECTED); @endphp
    <div class="sp-box done">
      <div class="h"><span class="n"><i class="fas fa-check"></i></span> Stage 3 · Correction <span class="sub">{{ ($s3Last ?? $final)->by_name ?? $plan->uploaded_by_name }}@if ($s3Last ?? $final) · {{ ($s3Last ?? $final)->created_at?->format('d M Y H:i') }}@endif</span></div>
      @if ($s3Last)
        <p>Corrected {{ $spRounds }} time{{ $spRounds > 1 ? 's' : '' }} and uploaded back to {{ $plan->unit }}{{ $s3Last->note ? ' · ' . $s3Last->note : '' }}.</p>
        <div><a class="btn btn-secondary btn-sm" href="{{ $fileUrl($s3Last) }}" target="_blank" rel="noopener"><i class="fas fa-download"></i> Latest corrected plan</a></div>
      @elseif ($final)
        {{-- A plan from before 2026-12-15: its surveyor uploaded a final survey plan here. --}}
        <p>Final survey plan uploaded{{ $final->note ? ' · ' . $final->note : '' }}; sent to the SG/DSG.</p>
        <div><a class="btn btn-secondary btn-sm" href="{{ $finalUrl }}" target="_blank" rel="noopener"><i class="fas fa-download"></i> Final survey plan</a></div>
      @endif
    </div>
  @elseif ($plan->passedCheck())
    <div class="sp-box off">
      <div class="h"><span class="n">3</span> Stage 3 · Correction <span class="sub">Skipped</span></div>
      <p>Not needed: {{ $plan->unit }} found no corrections, so the plan went straight to the SG/DSG (stage 4).</p>
    </div>
  @endif

  {{-- ============ Stage 4 · SG Signature: SG/DSG only (user's whiteboard, 2026-12-15) ============
       1 Download and check, 2 Sign (electronically, no printing first: the signature goes on the plan's SURVEYOR - GENERAL
       line with the day and month), 3 Upload / Print. --}}
  @php
    $s4Plan = $plan->latestFile(PlanFile::KIND_CHECKED) ?? $final;
    $s4PlanUrl = $s4Plan ? $fileUrl($s4Plan) : $original;
    $s4Prints = array_filter([
      'Application Plan' => \App\Models\Survey\SurveyApplicationPlan::installed() ? route('survey-module.survey-plans.application-plan', $plan) : null,
      'Final Survey Plan' => \App\Models\Survey\SurveyPublicPlan::installed() && $plan->publicPlan()->exists() ? route('survey-module.survey-plans.public-plan', $plan) : null,
    ]);
    $s4Sg = $plan->signatureIn(\App\Models\Survey\SurveyPlanSignature::SLOT_SG);
  @endphp
  @if ($plan->isStageOpen(4) && $canSign)
    <div class="sp-section" x-data="Object.assign(spSign(@js($spSignCfg)), { got: false, manual: @js(old('signing_method') === 'manual') })">
      <h3><span class="ic"><i class="fas fa-signature"></i></span> Stage 4 · SG Signature <small>SG/DSG only</small>@if (\App\Services\Survey\SurveyPlanStages::isAdminOverride(auth()->user(), $plan))<span title="You uploaded this plan. Super Admins may still act on it." style="margin-left:8px;display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;font-size:11px;font-weight:700;vertical-align:middle;"><i class="fas fa-user-shield"></i> Admin override · own upload</span>@endif</h3>
      <form method="POST" action="{{ route('survey-module.survey-plans.sign', $plan) }}" enctype="multipart/form-data" style="display:grid;gap:12px;">
        @csrf
        @if ($spFrom)<input type="hidden" name="from" value="{{ $spFrom }}">@endif
        <input type="hidden" name="signing_method" :value="manual ? 'manual' : 'digital'">
        <div class="sp-grid4" style="grid-template-columns:repeat(auto-fit,minmax(250px,1fr));">
          <div class="sp-box" :class="got && 'done'">
            <div class="h"><span class="n">1</span> Download and check <span class="sp-step">Stage 4 · Step 1 of 3</span></div>
            <p>{{ $plan->unit }} passed it with no corrections{{ $plan->checked_by_name ? ' (' . $plan->checked_by_name . ')' : '' }}. Download the plan first, then check it.</p>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <a class="btn btn-secondary btn-sm" href="{{ $s4PlanUrl }}" target="_blank" rel="noopener" @click="got = true"><i class="fas fa-download"></i> Download</a>
              <a class="btn btn-secondary btn-sm" href="{{ $spCheckMap }}" target="_blank" rel="noopener" @click="got = true"><i class="fas fa-map-location-dot"></i> Check on the map</a>
            </div>
            @if (\App\Models\Survey\SurveyPlanSignature::installed() && $plan->signatures->whereIn('slot', \App\Models\Survey\SurveyPlanSignature::slotsOf(2))->isNotEmpty())
              <div class="sp-sig-row">
                @foreach (\App\Models\Survey\SurveyPlanSignature::SLOTS as $slot => $slotLabel)
                  @php $sg = $plan->signatureIn($slot); @endphp
                  @if ($sg)<div class="sp-sig-done">@if ($sg->image)<img src="{{ $sg->image }}" alt="Signature">@endif<div><b>{{ $slotLabel }}</b><small>{{ $sg->signer_name }}</small></div></div>@endif
                @endforeach
              </div>
            @endif
          </div>
          <div class="sp-box" :class="{ done: slots.sg.signed, off: manual }">
            <div class="h"><span class="n">2</span> Sign <span class="sp-step">Stage 4 · Step 2 of 3</span></div>
            <p class="sp-stepdesc">Sign electronically with your password or an email OTP: no need to print first. Your signature goes on the plan's SURVEYOR - GENERAL line, with today's day and month before the year.</p>
            @include('survey_module.survey_plans._sign_slot', ['slot' => 'sg', 'slotLabel' => 'Surveyor-General', 'slotWho' => 'the SG or DSG'])
            <div class="sp-sgprev" aria-label="How it prints">
              <div class="line"><img x-show="slots.sg.signed" :src="slots.sg.image" alt=""></div>
              <div>SURVEYOR - GENERAL</div>
              <div class="date"><span x-text="slots.sg.signed ? slots.sg.day + ',' : ''"></span>{{ now()->year }}.</div>
            </div>
          </div>
          <div class="sp-box tone-green" :class="{ off: ! slots.sg.signed && ! manual }">
            <div class="h"><span class="n">3</span> Upload / Print <span class="sp-step">Stage 4 · Step 3 of 3</span></div>
            <p x-show="! manual">Print the signed plan, or upload a signed copy (optional), then finish.</p>
            <p x-show="manual" x-cloak>Signed by hand: upload the scanned signed copy.</p>
            @if ($s4Prints)
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                @foreach ($s4Prints as $pLabel => $pUrl)<a class="btn btn-secondary btn-sm" href="{{ $pUrl }}" target="_blank" rel="noopener"><i class="fas fa-print"></i> Print {{ $pLabel }}</a>@endforeach
              </div>
            @endif
            <input type="file" name="signed_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" :required="manual">
            <input type="text" name="note" maxlength="2000" placeholder="Remark (optional)" style="padding:8px;border:1.5px solid #d1d5db;border-radius:6px;">
            <label style="font-size:12.5px;color:#64748b;"><input type="checkbox" x-model="manual"> Signed by hand instead (upload the scan)</label>
            <div><button class="btn btn-success" type="submit" :disabled="! manual && ! slots.sg.signed" :title="manual || slots.sg.signed ? '' : 'Sign first (step 2)'"><i class="fas fa-check-double"></i> Finish: plan signed</button></div>
          </div>
        </div>
      </form>
    </div>
  @elseif ($plan->isStageOpen(4))
    <div class="sp-box off">
      <div class="h"><span class="n">4</span> Stage 4 · SG Signature <span class="sub">SG/DSG only</span></div>
      <p>With the SG/DSG to download and check, sign, then upload or print.</p>
    </div>
  @endif

  @if ($plan->isStageDone(4))
    <div class="sp-box done">
      <div class="h"><span class="n"><i class="fas fa-check"></i></span> Stage 4 · SG Signature <span class="sub">{{ $s4Sg->signer_name ?? $signed->by_name ?? '' }}</span></div>
      @if ($s4Sg)
        <div class="sp-sig-done">@if ($s4Sg->image)<img src="{{ $s4Sg->image }}" alt="Signature">@endif<div><b>Surveyor-General: {{ $s4Sg->signer_name }}</b><small>Signed electronically {{ $s4Sg->signed_at?->format('d M Y H:i') }}</small></div></div>
      @elseif ($signed)
        <p>Signed {{ $plan->signing_method === Plan::SIGN_DIGITAL ? 'digitally' : 'by hand' }} by {{ $signed->by_name }} on {{ $signed->created_at?->format('d M Y H:i') }}.</p>
      @endif
      <div style="display:flex;gap:6px;flex-wrap:wrap;">
        @if ($signed)<a class="btn btn-success btn-sm" href="{{ $fileUrl($signed) }}" target="_blank" rel="noopener"><i class="fas fa-download"></i> Download signed copy</a>@endif
        @foreach ($s4Prints as $pLabel => $pUrl)<a class="btn btn-secondary btn-sm" href="{{ $pUrl }}" target="_blank" rel="noopener"><i class="fas fa-print"></i> Print {{ $pLabel }}</a>@endforeach
      </div>
    </div>
  @endif
</div>
@if ($canFinal && (\App\Models\Survey\SurveyApplicationPlan::installed() || \App\Models\Survey\SurveyPublicPlan::installed()))
  {{-- Generate Plan from this page: stage 1 step 3 (Application Plan) and stage 3 (Final Survey Plan), the uploader only. --}}
  @include('survey_module.survey_plans._application_plan_form')
  @include('survey_module.survey_plans._public_plan_form')
@endif
@endsection

@push('scripts')
@if (($canCheck && $plan->isStageOpen(2)) || ($canSign && $plan->isStageOpen(4)))
<script>
/* The Sign steps: stage 2 step 3 Checked By / Passed By (Kunle, 2026-12-02) and stage 4 step 2 Surveyor-General
   (2026-12-15), each after the signer's own password or email OTP (Land 12's Digital Signature Control check).
   Signed here at once; the stage is sent on with its last step. Stage 2 also keeps the check's result here. */
window.spSign = window.spStage2 = function (cfg) {
  return {
    result: cfg.result, slots: cfg.slots, hasImage: cfg.hasImage,
    form: { slot: null, method: 'password', password: '', otp: '', busy: false, msg: '', err: '' },
    get bothSigned() { return this.slots.checked.signed && this.slots.passed.signed; },
    token() { return (document.querySelector('input[name=_token]') || {}).value || ''; },
    openSign(slot) { this.form = { slot: slot, method: 'password', password: '', otp: '', busy: false, msg: '', err: '' }; },
    async call(url, method, body) {
      const r = await fetch(url, { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.token() }, body: body ? JSON.stringify(body) : null });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error((j.errors && Object.values(j.errors)[0][0]) || j.message || 'That did not work. Try again.');
      return j;
    },
    async sendOtp() {
      this.form.busy = true; this.form.err = ''; this.form.msg = '';
      try { const j = await this.call(cfg.urls[this.form.slot] + '/otp', 'POST'); this.form.msg = j.message || 'Code sent to your email.'; }
      catch (e) { this.form.err = e.message; }
      this.form.busy = false;
    },
    async sign() {
      const f = this.form; if (!f.slot || f.busy) return;
      if (f.method === 'password' && !f.password) { f.err = 'Type your password.'; return; }
      if (f.method === 'email' && !f.otp) { f.err = 'Type the code sent to your email.'; return; }
      f.busy = true; f.err = ''; f.msg = '';
      try {
        const j = await this.call(cfg.urls[f.slot], 'POST', { method: f.method, password: f.password, otp: f.otp });
        this.slots[f.slot] = Object.assign({}, this.slots[f.slot], { signed: true, name: j.name, image: j.image, at: j.at, day: j.day || '', mine: true });
        this.form = { slot: null, method: 'password', password: '', otp: '', busy: false, msg: '', err: '' };
      } catch (e) { f.err = e.message; f.busy = false; }
    },
    async unsign(slot) {
      if (!confirm('Take this signature off?')) return;
      try { await this.call(cfg.urls[slot], 'DELETE'); this.slots[slot] = Object.assign({}, this.slots[slot], { signed: false, name: '', image: '', at: '', mine: false }); }
      catch (e) { alert(e.message); }
    },
  };
};
</script>
@endif
@if ($canCheck && $plan->isStageOpen(2) && $drawable)
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script>
/*
 | Correction markup (CR 11112026-2, item 5, stage 2): the plan drawn on a canvas, the checker's marks on a
 | second one above it. "Add this marked page" flattens both into a JPEG that is posted with the corrections.
 | Tools (user, 2026-11-12): pen, highlighter, line, arrow, box, circle, text, eraser; colour swatches;
 | thickness; undo/redo; zoom; full screen.
 */
(function () {
  var src = @json($original), isPdf = @json($ext === 'pdf');
  var $ = function (id) { return document.getElementById(id); };
  var base = $('spBase'), ink = $('spInk'), stage = $('spStage'), wrap = $('spWrap'), work = $('spWork');
  var bctx = base.getContext('2d'), ictx = ink.getContext('2d');
  var tool = 'pen', color = '#dc2626', width = 4, strokes = [], redo = [], cur = null, pdf = null, page = 1, pageMarks = {};
  var zoom = 1, MAXW = 2200, ready = false;

  function applyZoom() {
    var w = Math.round(base.width * zoom), h = Math.round(base.height * zoom);
    [base, ink].forEach(function (c) { c.style.width = w + 'px'; c.style.height = h + 'px'; });
    wrap.style.width = w + 'px'; wrap.style.height = h + 'px';
    $('spZoomPct').textContent = Math.round(zoom * 100) + '%';
  }
  function sizeTo(w, h) { [base, ink].forEach(function (c) { c.width = w; c.height = h; }); applyZoom(); }
  function fit() {
    if (!base.width) return;
    var r = stage.getBoundingClientRect();
    zoom = Math.max(0.1, Math.min((r.width - 32) / base.width, (r.height - 32) / base.height)); applyZoom();
  }
  function setZoom(z) {
    var old = zoom, cx = stage.scrollLeft + stage.clientWidth / 2, cy = stage.scrollTop + stage.clientHeight / 2;
    zoom = Math.max(0.1, Math.min(4, z)); applyZoom();
    stage.scrollLeft = cx * zoom / old - stage.clientWidth / 2; stage.scrollTop = cy * zoom / old - stage.clientHeight / 2;
  }
  function loaded() { var l = $('spLoading'); if (l) l.remove(); if (!ready) { ready = true; fit(); } redraw(); syncButtons(); }
  function failed() { var l = $('spLoading'); if (l) l.textContent = 'The plan could not be opened here. Download it and upload a marked copy instead.'; }

  function renderPdfPage(n) {
    pdf.getPage(n).then(function (p) {
      var v = p.getViewport({ scale: 1 }); v = p.getViewport({ scale: Math.min(3, MAXW / v.width) });
      sizeTo(Math.floor(v.width), Math.floor(v.height));
      p.render({ canvasContext: bctx, viewport: v }).promise.then(function () {
        $('spPageNo').textContent = n; strokes = pageMarks[n] || []; redo = []; loaded();
      });
    });
  }
  if (isPdf) {
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
    pdfjsLib.getDocument({ url: src, withCredentials: true }).promise.then(function (d) {
      pdf = d; $('spPages').textContent = d.numPages;
      if (d.numPages > 1) $('spPageNav').hidden = false;
      renderPdfPage(1);
    }).catch(failed);
    var go = function (d) { if (!pdf) return; pageMarks[page] = strokes; page = Math.max(1, Math.min(pdf.numPages, page + d)); renderPdfPage(page); };
    $('spPrev').addEventListener('click', function () { go(-1); });
    $('spNext').addEventListener('click', function () { go(1); });
  } else {
    var img = new Image();
    img.onload = function () { var sc = Math.min(1, MAXW / img.naturalWidth); sizeTo(Math.round(img.naturalWidth * sc), Math.round(img.naturalHeight * sc)); bctx.drawImage(img, 0, 0, base.width, base.height); loaded(); };
    img.onerror = failed;
    img.src = src;
  }

  // Widths scale with the plan's size so a mark reads the same on small and large plans.
  function unit() { return Math.max(1, base.width / 1400); }
  function fontPx(st) { return Math.round((14 + st.w * 3) * unit()); }
  function drawOne(c, st) {
    var u = unit(), lw = st.w * u;
    c.save(); c.strokeStyle = st.c; c.fillStyle = st.c; c.lineWidth = lw; c.lineCap = 'round'; c.lineJoin = 'round';
    if (st.t === 'hl') { c.globalAlpha = 0.35; c.lineWidth = lw * 4; c.lineCap = 'butt'; }
    if (st.p) { c.beginPath(); st.p.forEach(function (q, i) { i ? c.lineTo(q[0], q[1]) : c.moveTo(q[0], q[1]); }); c.stroke(); }
    else if (st.t === 'line' || st.t === 'arrow') {
      c.beginPath(); c.moveTo(st.x1, st.y1); c.lineTo(st.x2, st.y2); c.stroke();
      if (st.t === 'arrow') {
        var ang = Math.atan2(st.y2 - st.y1, st.x2 - st.x1), hl = Math.max(14 * u, lw * 4);
        c.beginPath(); c.moveTo(st.x2, st.y2);
        c.lineTo(st.x2 - hl * Math.cos(ang - 0.45), st.y2 - hl * Math.sin(ang - 0.45));
        c.lineTo(st.x2 - hl * Math.cos(ang + 0.45), st.y2 - hl * Math.sin(ang + 0.45)); c.closePath(); c.fill();
      }
    }
    else if (st.t === 'box') c.strokeRect(Math.min(st.x1, st.x2), Math.min(st.y1, st.y2), Math.abs(st.x2 - st.x1), Math.abs(st.y2 - st.y1));
    else if (st.t === 'ellipse') { c.beginPath(); c.ellipse((st.x1 + st.x2) / 2, (st.y1 + st.y2) / 2, Math.abs(st.x2 - st.x1) / 2 || 1, Math.abs(st.y2 - st.y1) / 2 || 1, 0, 0, Math.PI * 2); c.stroke(); }
    else if (st.t === 'text') { c.font = 'bold ' + fontPx(st) + 'px Arial, sans-serif'; c.fillText(st.s, st.x, st.y); }
    c.restore();
  }
  function redraw() { ictx.clearRect(0, 0, ink.width, ink.height); strokes.concat(cur ? [cur] : []).forEach(function (st) { drawOne(ictx, st); }); }
  function bounds(st) {
    var xs, ys;
    if (st.p) { xs = st.p.map(function (q) { return q[0]; }); ys = st.p.map(function (q) { return q[1]; }); }
    else if (st.t === 'text') { var fs = fontPx(st); xs = [st.x, st.x + st.s.length * fs * 0.6]; ys = [st.y - fs, st.y]; }
    else { xs = [st.x1, st.x2]; ys = [st.y1, st.y2]; }
    var pad = (10 + st.w) * unit();
    return [Math.min.apply(null, xs) - pad, Math.min.apply(null, ys) - pad, Math.max.apply(null, xs) + pad, Math.max.apply(null, ys) + pad];
  }
  function syncButtons() { $('spUndo').disabled = !strokes.length; $('spRedo').disabled = !redo.length; $('spClearInk').disabled = !strokes.length; }
  function commit(st) { strokes.push(st); redo = []; redraw(); syncButtons(); }

  function pos(e) { var r = ink.getBoundingClientRect(); return [(e.clientX - r.left) * ink.width / r.width, (e.clientY - r.top) * ink.height / r.height]; }
  ink.addEventListener('pointerdown', function (e) {
    var p = pos(e);
    if (tool === 'erase') {
      for (var i = strokes.length - 1; i >= 0; i--) {
        var bb = bounds(strokes[i]);
        if (p[0] >= bb[0] && p[0] <= bb[2] && p[1] >= bb[1] && p[1] <= bb[3]) { redo = []; strokes.splice(i, 1); redraw(); syncButtons(); break; }
      }
      return;
    }
    if (tool === 'text') {
      e.preventDefault();
      var t = document.createElement('input'); t.type = 'text'; t.placeholder = 'Type, then Enter';
      t.style.cssText = 'position:absolute;z-index:5;padding:6px 8px;border:2px solid ' + color + ';border-radius:6px;font:14px Arial;min-width:200px;box-shadow:0 4px 12px rgba(0,0,0,.2);';
      var wr = wrap.getBoundingClientRect();
      t.style.left = (e.clientX - wr.left) + 'px'; t.style.top = (e.clientY - wr.top - 18) + 'px';
      wrap.appendChild(t); setTimeout(function () { t.focus(); }, 0);
      var c0 = color, w0 = width, closed = false;
      var done = function (keep) { if (closed) return; closed = true; if (keep && t.value.trim()) commit({ t: 'text', c: c0, w: w0, s: t.value.trim(), x: p[0], y: p[1] }); t.remove(); };
      t.addEventListener('keydown', function (k) { k.stopPropagation(); if (k.key === 'Enter') { k.preventDefault(); done(true); } if (k.key === 'Escape') done(false); });
      t.addEventListener('blur', function () { done(true); });
      return;
    }
    ink.setPointerCapture(e.pointerId);
    cur = (tool === 'pen' || tool === 'hl') ? { t: tool, c: color, w: width, p: [p] } : { t: tool, c: color, w: width, x1: p[0], y1: p[1], x2: p[0], y2: p[1] };
  });
  ink.addEventListener('pointermove', function (e) {
    if (!cur) return; var p = pos(e);
    if (cur.p) cur.p.push(p);
    else {
      cur.x2 = p[0]; cur.y2 = p[1];
      if (e.shiftKey && (cur.t === 'line' || cur.t === 'arrow')) { // Shift snaps to 45°
        var dx = cur.x2 - cur.x1, dy = cur.y2 - cur.y1, a = Math.round(Math.atan2(dy, dx) / (Math.PI / 4)) * (Math.PI / 4), d = Math.hypot(dx, dy);
        cur.x2 = cur.x1 + d * Math.cos(a); cur.y2 = cur.y1 + d * Math.sin(a);
      }
    }
    redraw();
  });
  ink.addEventListener('pointerup', function () {
    if (!cur) return; var c = cur; cur = null;
    if (c.p ? c.p.length > 1 : (Math.abs(c.x2 - c.x1) + Math.abs(c.y2 - c.y1) > 3)) commit(c); else redraw();
  });

  function pickTool(name) {
    tool = name;
    document.querySelectorAll('#spTools [data-tool]').forEach(function (x) { x.classList.toggle('on', x.dataset.tool === name); });
    stage.classList.toggle('erase', name === 'erase');
  }
  document.querySelectorAll('#spTools [data-tool]').forEach(function (b) { b.addEventListener('click', function () { pickTool(b.dataset.tool); }); });
  document.querySelectorAll('#spColors [data-color]').forEach(function (b) {
    b.addEventListener('click', function () {
      color = b.dataset.color;
      document.querySelectorAll('#spColors [data-color]').forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-checked', x === b ? 'true' : 'false'); });
      if (tool === 'erase') pickTool('pen');
    });
  });
  document.querySelectorAll('#spWidths [data-w]').forEach(function (b) {
    b.addEventListener('click', function () { width = +b.dataset.w; document.querySelectorAll('#spWidths [data-w]').forEach(function (x) { x.classList.toggle('on', x === b); }); });
  });
  function undo() { if (strokes.length) { redo.push(strokes.pop()); redraw(); syncButtons(); } }
  function redoOne() { if (redo.length) { strokes.push(redo.pop()); redraw(); syncButtons(); } }
  $('spUndo').addEventListener('click', undo);
  $('spRedo').addEventListener('click', redoOne);
  $('spClearInk').addEventListener('click', function () { if (strokes.length && confirm('Clear all marks on this page?')) { strokes = []; redo = []; redraw(); syncButtons(); } });
  $('spZoomIn').addEventListener('click', function () { setZoom(zoom * 1.25); });
  $('spZoomOut').addEventListener('click', function () { setZoom(zoom / 1.25); });
  $('spZoomFit').addEventListener('click', fit);
  stage.addEventListener('wheel', function (e) { if (!e.ctrlKey) return; e.preventDefault(); setZoom(zoom * (e.deltaY < 0 ? 1.1 : 1 / 1.1)); }, { passive: false });

  // Full screen: the same board pinned over the whole window, so the marks carry over.
  function setFull(on) {
    work.classList.toggle('full', on); document.body.classList.toggle('sp-noscroll', on);
    var b = $('spFull'); b.querySelector('span').textContent = on ? 'Exit full screen' : 'Full screen';
    b.querySelector('i').className = on ? 'fas fa-down-left-and-up-right-to-center' : 'fas fa-up-right-and-down-left-from-center';
    setTimeout(fit, 30);
  }
  $('spFull').addEventListener('click', function () { setFull(!work.classList.contains('full')); });
  document.addEventListener('keydown', function (e) {
    var tag = (e.target.tagName || '').toLowerCase(); if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    if (e.key === 'Escape' && work.classList.contains('full')) { setFull(false); return; }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); e.shiftKey ? redoOne() : undo(); return; }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'y') { e.preventDefault(); redoOne(); return; }
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    var keys = { p: 'pen', h: 'hl', l: 'line', a: 'arrow', b: 'box', c: 'ellipse', t: 'text', e: 'erase' }, k = e.key.toLowerCase();
    if (keys[k]) pickTool(keys[k]);
    else if (k === 'f') setFull(!work.classList.contains('full'));
    else if (k === '+' || k === '=') setZoom(zoom * 1.25);
    else if (k === '-') setZoom(zoom / 1.25);
    else if (k === '0') fit();
  });
  window.addEventListener('resize', function () { if (work.classList.contains('full')) fit(); });

  var thumbs = $('spThumbs'), inputs = $('spMarkupInputs'), count = 0;
  function countPages() { var n = thumbs.children.length; $('spPageCount').textContent = n + (n === 1 ? ' page' : ' pages'); $('spThumbsEmpty').hidden = n > 0; }
  function addPage() {
    if (!strokes.length) { alert('Mark the corrections on the plan first.'); return; }
    var out = document.createElement('canvas'); out.width = base.width; out.height = base.height;
    var o = out.getContext('2d'); o.fillStyle = '#fff'; o.fillRect(0, 0, out.width, out.height); o.drawImage(base, 0, 0); o.drawImage(ink, 0, 0);
    var data = out.toDataURL('image/jpeg', 0.85), id = ++count;
    var h = document.createElement('input'); h.type = 'hidden'; h.name = 'markups[]'; h.value = data; h.dataset.id = id; inputs.appendChild(h);
    var fig = document.createElement('figure'); var im = document.createElement('img'); im.src = data; im.alt = 'Marked page';
    var cap = document.createElement('figcaption'); cap.textContent = (isPdf ? 'Page ' + page : 'Marked plan') + ' · ';
    var rm = document.createElement('button'); rm.type = 'button'; rm.textContent = 'Remove'; rm.style.cssText = 'border:0;background:none;color:#b91c1c;cursor:pointer;font-size:11px;font-weight:600;';
    rm.addEventListener('click', function () { fig.remove(); h.remove(); countPages(); });
    cap.appendChild(rm); fig.appendChild(im); fig.appendChild(cap); thumbs.appendChild(fig); countPages();
    var b = $('spAddPageFull'), old = b.innerHTML; b.innerHTML = '<i class="fas fa-check"></i> Page added'; setTimeout(function () { b.innerHTML = old; }, 1400);
  }
  $('spAddPage').addEventListener('click', addPage);
  $('spAddPageFull').addEventListener('click', addPage);
  countPages(); syncButtons();
})();
</script>
@endif
@endpush
