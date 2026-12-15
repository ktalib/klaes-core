@extends('surveyor_portal.layouts.portal')

@section('title', $plan->upload_ref . ' — Survey Plan — KN-MLPP-SG Portal')
@section('heading', 'Survey Plan ' . $plan->upload_ref)

@php
    use App\Models\Survey\SurveyPlanUpload as Plan;
    use App\Models\Survey\SurveyPlanFile as PlanFile;
    // CR 11112026-2 (item 6): the surveyor follows their plan through the four stages here.
    $fileUrl = fn ($f) => route('surveyor-portal.survey-plans.stage-file', [$plan->id, $f->id]);
    $corrections = $plan->files->where('kind', PlanFile::KIND_CORRECTION);
    $signed = $plan->latestFile(PlanFile::KIND_SIGNED);
@endphp

@section('main')
    <div style="display:grid;gap:14px;">
        <div><a class="ks-btn" href="{{ route('surveyor-portal.survey-plans.index') }}"><i data-lucide="arrow-left" class="w-4 h-4"></i> My survey plans</a></div>

        @if ($errors->any())
            <div class="ks-card p-4" style="border-color:#fecaca;background:#fef2f2;color:#991b1b;">
                @foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach
            </div>
        @endif

        @include('survey_module.survey_plans._plan_summary', ['originalUrl' => route('surveyor-portal.survey-plans.file', $plan->id)])

        {{-- Stage 1 · Upload of a digital plan (Kunle, 2026-12-02; the portal too, same day), as in KLAES: 1 Plotting (COGO)
             and 2 Raw Upload on save, 3 Generate Plan (the Application Plan), 4 Upload: only step 4 sends the plan to the
             checking unit. A manual plan is one upload. Done steps green, the step to do next outlined, a locked one muted;
             every step's actions sit at its foot (user, 2026-12-02: "this is not looking nice"). --}}
        @php
            $s1Held = ! $plan->isSubmitted();
            $s1App = $plan->latestFile(PlanFile::KIND_APPLICATION);
            $s1Ap = \App\Models\Survey\SurveyApplicationPlan::installed();
            $s1Generated = $s1Ap && $plan->applicationPlan()->exists();
            $s1Beacons = is_array($plan->plot_data) ? ($plan->plot_data['beacons'] ?? $plan->referenceBeacons->count()) : $plan->referenceBeacons->count();
            $s1DoneCount = 2 + ($s1Generated ? 1 : 0);
        @endphp
        @if ($plan->isDigital() && ($s1Held || $s1App))
        <style>
            .s1 { display:grid; gap:16px; }
            .s1-head { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; }
            .s1-head h2 { margin:0; font-size:17px; font-weight:800; color:var(--ks-ink); }
            .s1-head p { margin:2px 0 0; }
            .s1-pill { display:inline-flex; align-items:center; gap:6px; padding:4px 12px; border-radius:999px; font-size:12.5px; font-weight:700; background:#EEF2F7; color:var(--ks-blue); white-space:nowrap; }
            .s1-pill.ok { background:#DCFCE7; color:#166534; }
            .s1-bar { height:6px; border-radius:999px; background:#E5E7EB; overflow:hidden; }
            .s1-bar span { display:block; height:100%; background:var(--ks-green, #16a34a); border-radius:999px; }
            .s1-steps { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:12px; align-items:start; }
            @media (max-width: 1100px) { .s1-steps { grid-template-columns:repeat(2, minmax(0, 1fr)); } }
            @media (max-width: 560px) { .s1-steps { grid-template-columns:1fr; } }
            .s1-step { display:flex; flex-direction:column; gap:8px; padding:14px; border-radius:12px; border:1.5px solid var(--ks-line); background:#fff; min-width:0; }
            .s1-step.done { border-color:#BBF7D0; background:#F7FEF9; }
            .s1-step.now { border-color:var(--ks-blue); box-shadow:0 0 0 3px rgba(30,64,175,.08); }
            .s1-step.locked { background:#FAFAFA; }
            .s1-step.locked .s1-title, .s1-step.locked .s1-text { color:#9CA3AF; }
            .s1-top { display:flex; align-items:center; gap:10px; }
            .s1-dot { flex:none; display:grid; place-items:center; width:28px; height:28px; border-radius:999px; font-size:13px; font-weight:800; background:#E5E7EB; color:#4B5563; }
            .s1-step.done .s1-dot { background:#16A34A; color:#fff; }
            .s1-step.now .s1-dot { background:var(--ks-blue); color:#fff; }
            .s1-title { font-size:15px; font-weight:800; color:var(--ks-ink); line-height:1.2; }
            .s1-sub { font-size:12px; font-weight:600; color:var(--ks-soft); text-transform:uppercase; letter-spacing:.04em; }
            .s1-text { margin:0; font-size:13.5px; color:var(--ks-soft); line-height:1.45; }
            .s1-file { display:flex; align-items:center; gap:8px; padding:8px 10px; border-radius:8px; background:#fff; border:1px solid var(--ks-line); font-size:13px; font-weight:600; color:var(--ks-ink); min-width:0; }
            .s1-file span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
            .s1-actions { display:grid; gap:8px; }
            .s1-actions.two { grid-template-columns:1fr 1fr; }
            .s1-actions .ks-btn { width:100%; white-space:nowrap; padding:9px 12px; }
            .s1-actions .ks-btn[disabled] { opacity:.5; cursor:not-allowed; }
            .s1-drop { display:flex; align-items:center; gap:8px; padding:8px 10px; border:1.5px dashed #B8BEC5; border-radius:8px; background:#F9FAFB; text-align:left; cursor:pointer; font-size:13px; color:var(--ks-soft); min-width:0; }
            .s1-drop:hover, .s1-drop.over { border-color:var(--ks-blue); background:#EEF2F7; }
            .s1-drop strong { color:var(--ks-blue); font-weight:700; }
            .s1-drop .s1-chosen { max-width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:var(--ks-ink); font-weight:600; }
            .s1-drop input { position:absolute; width:1px; height:1px; opacity:0; pointer-events:none; }
            .s1-step.locked .s1-drop { cursor:not-allowed; opacity:.6; }
        </style>
        @endif
        @if ($plan->isDigital() && $s1Held)
            <div class="ks-card p-6 s1">
                <div class="s1-head">
                    <div>
                        <h2>Stage 1 · Upload</h2>
                        <p class="ks-help">Digital Upload. The plan stays with you until step 4 sends it to {{ $plan->unit }}.</p>
                    </div>
                    <span class="s1-pill">{{ $s1DoneCount }} of 4 steps done</span>
                </div>
                <div class="s1-bar" aria-hidden="true"><span style="width:{{ $s1DoneCount * 25 }}%"></span></div>
                <div class="s1-steps">
                    <div class="s1-step done">
                        <div class="s1-top"><span class="s1-dot"><i data-lucide="check" class="w-4 h-4"></i></span><div><div class="s1-sub">Step 1</div><div class="s1-title">Plotting (COGO)</div></div></div>
                        <p class="s1-text">{{ $s1Beacons }} beacons plotted.</p>
                    </div>
                    <div class="s1-step done">
                        <div class="s1-top"><span class="s1-dot"><i data-lucide="check" class="w-4 h-4"></i></span><div><div class="s1-sub">Step 2</div><div class="s1-title">Raw Upload</div></div></div>
                        @if ($plan->file_path)
                            <div class="s1-file"><i data-lucide="file" class="w-4 h-4" style="flex:none;"></i><span title="{{ $plan->file_name }}">{{ $plan->file_name }}</span></div>
                            <div class="s1-actions"><a class="ks-btn ks-btn-light" href="{{ route('surveyor-portal.survey-plans.file', $plan->id) }}" target="_blank" rel="noopener"><i data-lucide="download" class="w-4 h-4"></i> Download</a></div>
                        @else
                            <p class="s1-text">No raw file: plotted before the Raw Upload was asked for.</p>
                        @endif
                    </div>
                    <div class="s1-step {{ $s1Generated ? 'done' : 'now' }}">
                        <div class="s1-top"><span class="s1-dot">@if ($s1Generated)<i data-lucide="check" class="w-4 h-4"></i>@else 3 @endif</span><div><div class="s1-sub">Step 3</div><div class="s1-title">Generate Plan</div></div></div>
                        <p class="s1-text">{{ $s1Generated ? 'The Application Plan is ready. Print it to sign and upload at step 4.' : 'Fill in the Application Plan details and save them. You can then print it.' }}</p>
                        @if ($s1Ap)
                            <div class="s1-actions {{ $s1Generated ? 'two' : '' }}">
                                <a class="ks-btn {{ $s1Generated ? 'ks-btn-light' : 'ks-btn-primary' }}" href="{{ route('surveyor-portal.survey-plans.application-plan.edit', $plan->id) }}"><i data-lucide="{{ $s1Generated ? 'pencil' : 'file-plus' }}" class="w-4 h-4"></i> {{ $s1Generated ? 'Edit' : 'Generate Plan' }}</a>
                                @if ($s1Generated)<a class="ks-btn ks-btn-light" href="{{ route('surveyor-portal.survey-plans.application-plan', $plan->id) }}" target="_blank" rel="noopener"><i data-lucide="printer" class="w-4 h-4"></i> Print</a>@endif
                            </div>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('surveyor-portal.survey-plans.submit', $plan->id) }}" enctype="multipart/form-data" class="s1-step {{ $s1Generated ? 'now' : 'locked' }}">
                        @csrf
                        <div class="s1-top"><span class="s1-dot">4</span><div><div class="s1-sub">Step 4</div><div class="s1-title">Upload</div></div></div>
                        <p class="s1-text">{{ $s1Generated ? "Upload the printed plan (PDF, JPG, PNG, TIFF; 25 MB max). It then goes to {$plan->unit}." : 'Opens once the Application Plan is generated (step 3).' }}</p>
                        <label class="s1-drop" data-s1-drop style="position:relative;">
                            <input type="file" name="application_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" required @disabled(! $s1Generated)>
                            <i data-lucide="upload-cloud" class="w-4 h-4" style="flex:none;"></i>
                            <span class="s1-chosen" data-s1-chosen title="PDF, JPG, PNG or TIFF, at most 25 MB"><strong>Choose file</strong> or drop it here</span>
                        </label>
                        <input class="ks-input" type="text" name="note" maxlength="2000" placeholder="Remark (optional)" @disabled(! $s1Generated)>
                        <div class="s1-actions"><button class="ks-btn ks-btn-green" @disabled(! $s1Generated) @if (! $s1Generated) title="Generate the Application Plan first (step 3)" @endif><i data-lucide="send" class="w-4 h-4"></i> Send to {{ $plan->unit }}</button></div>
                    </form>
                </div>
            </div>
            <script>
            // Step 4's file box: the chosen (or dropped) file's name shows in it.
            (function () {
                var box = document.querySelector('[data-s1-drop]'); if (!box) return;
                var input = box.querySelector('input[type=file]'), label = box.querySelector('[data-s1-chosen]'), blank = label.innerHTML;
                var show = function () { var f = input.files && input.files[0]; if (f) label.textContent = f.name; else label.innerHTML = blank; };
                input.addEventListener('change', show);
                ['dragenter', 'dragover'].forEach(function (t) { box.addEventListener(t, function (e) { if (input.disabled) return; e.preventDefault(); box.classList.add('over'); }); });
                ['dragleave', 'drop'].forEach(function (t) { box.addEventListener(t, function () { box.classList.remove('over'); }); });
                box.addEventListener('drop', function (e) { if (input.disabled || !e.dataTransfer.files.length) return; e.preventDefault(); input.files = e.dataTransfer.files; show(); });
            })();
            </script>
        @elseif ($plan->isDigital() && $s1App)
            <div class="ks-card p-6 s1">
                <div class="s1-head">
                    <div>
                        <h2>Stage 1 · Upload</h2>
                        <p class="ks-help">Plotted, raw upload, Application Plan generated and uploaded. Sent to {{ $plan->unit }} on {{ ($plan->submitted_at ?? $plan->created_at)?->format('d M Y H:i') }}.</p>
                    </div>
                    <span class="s1-pill ok"><i data-lucide="check" class="w-4 h-4"></i> Done</span>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    @if ($plan->file_path)<a class="ks-btn ks-btn-light" href="{{ route('surveyor-portal.survey-plans.file', $plan->id) }}" target="_blank" rel="noopener"><i data-lucide="download" class="w-4 h-4"></i> Raw upload</a>@endif
                    <a class="ks-btn ks-btn-light" href="{{ $fileUrl($s1App) }}" target="_blank" rel="noopener"><i data-lucide="file-text" class="w-4 h-4"></i> Application Plan</a>
                </div>
            </div>
        @endif

        @if ($plan->isStageOpen(3))
            {{-- Stage 3, Final Survey Plan (Kunle, 2026-11-18): correct (if there are corrections), produce the final
                 survey plan, upload. The check comes back here whether or not there were corrections. --}}
            @php $hasCorrections = $plan->check_result === 'corrections' || ($plan->check_result === null && $corrections->isNotEmpty()); @endphp
            <form method="POST" action="{{ route('surveyor-portal.survey-plans.final', $plan->id) }}" enctype="multipart/form-data" class="ks-card p-6" style="display:grid;gap:14px;">
                @csrf
                <h2 style="margin:0;font-size:16px;font-weight:800;">Stage 3 · Final Survey Plan</h2>
                <p class="ks-help" style="margin:0;">{{ $plan->unit }} checked the plan{{ $plan->check_location_label ? ': ' . $plan->check_location_label : '' }}, {{ $hasCorrections ? 'with corrections' : 'with no corrections' }}.</p>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;">
                    <div style="border:1.5px solid #d1d5db;border-radius:10px;padding:14px;display:grid;gap:8px;align-content:start;{{ $hasCorrections ? '' : 'opacity:.55;' }}">
                        <strong>1. Correct</strong>
                        @if ($hasCorrections)
                            {{-- Open the marked plan here, not only download it (CR 201102026 item 1d). --}}
                            @include('survey_module.survey_plans._marked_images', ['miFiles' => $corrections, 'miTitle' => 'Marked plan: click a page to open it'])
                            <p class="ks-help" style="margin:0;"><strong>What to correct:</strong> {{ $plan->check_note ?: optional($corrections->last())->note }}</p>
                        @else
                            <p class="ks-help" style="margin:0;">Skipped: no corrections.</p>
                        @endif
                    </div>
                    <div style="border:1.5px solid #d1d5db;border-radius:10px;padding:14px;display:grid;gap:8px;align-content:start;">
                        <strong>2. Produce the final survey plan</strong>
                        <label class="ks-help" style="margin:0;"><input type="radio" name="produced" value="manual"> Manual (drawn in other software)</label>
                        <label class="ks-help" style="margin:0;"><input type="radio" name="produced" value="digital"> Digital (Digital Plotting)</label>
                    </div>
                    <div style="border:1.5px solid #d1d5db;border-radius:10px;padding:14px;display:grid;gap:8px;align-content:start;">
                        <strong>3. Upload</strong>
                        <p class="ks-help" style="margin:0;">Upload the final survey plan. It goes to the SG/DSG for signing.</p>
                        <input class="ks-input" type="file" name="final_file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" required>
                        <input class="ks-input" type="text" name="note" maxlength="2000" placeholder="Remark (optional)">
                        <button class="ks-btn ks-btn-primary"><i data-lucide="send" class="w-4 h-4"></i> Send final survey plan</button>
                    </div>
                </div>
            </form>
        @endif

        @if ($plan->stage_no === Plan::STAGE_SIGNED && $signed)
            <div class="ks-card p-6" style="display:grid;gap:8px;border-color:#a7f3d0;background:#f0fdf4;">
                <strong>Signed copy</strong>
                <p class="ks-help" style="margin:0;">Signed {{ $plan->signing_method === Plan::SIGN_DIGITAL ? 'digitally' : 'by hand' }} on {{ $signed->created_at?->format('d M Y') }}.</p>
                <div><a class="ks-btn ks-btn-primary" href="{{ $fileUrl($signed) }}" target="_blank" rel="noopener"><i data-lucide="download" class="w-4 h-4"></i> Download signed copy</a></div>
            </div>
        @endif
    </div>
@endsection
