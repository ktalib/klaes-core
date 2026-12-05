<!-- 16. Cadastral -->
{{-- NEW LAYOUT, ENABLED FOR EVERYONE 2026-10-12 (built 2026-10-11), restructured to the user's corrected
     list (WhatsApp image, 2026-10-12): a. Dashboard  b. Registry  c. D CAD  d. DD CAD  e. Cadastral Information
     f. Cadastral Report  g. Plans & Descriptions  h. Other Departments  i. GIS  j. File Digital Library
     k. Digital Archive. Earlier notes: the user's proposed sidebar in
     docs/plans/CADASTRAL_SIDEBAR_CURRENT.md. cadastral.blade.php is the previous layout, kept as it
     was and switched off in admin/menu.blade.php.

     The old module's Registry, Cadastral Report, Cadastral Information and Plans &
     Descriptions groups are not in this layout; their pages still open by URL.

     Earlier layout notes, from the Cadastral sidebar brief (2026-10-03):
     a. Registry  b. Cadastral Report  c. Cadastral Information  d. Plans & Descriptions
     e. Other Departments  f. GIS  h. Digital Archive  i. Reports. (g. File Digital
     Library is now the first entry under Digital Archive, 2026-10-11.)
     Each entry keeps the role check it had before the reorganisation; a group header
     shows when at least one of its entries does.

     The NEW badge marks the recently added Cadastral Module entries. ml-auto pushes it
     to the right of the "flex items-center gap-2" row; on a sub-module header (which
     already ends in a chevron) it is swapped for ml-1. --}}
@php
  // Block form, not the inline form: Blade pairs an inline opener with the next
  // block closer, which broke the Cadastral Module block further down.
  // Switched off on request (2026-10-02). To show the NEW badges again, set
  // $cadShowNew to true; every placement below is left in place.
  $cadShowNew = false;
  $cadNew = $cadShowNew
      ? '<span class="ml-auto inline-flex items-center rounded-full bg-rose-100 px-1.5 py-0.5 text-[9px] font-bold uppercase leading-none tracking-wide text-rose-700 ring-1 ring-inset ring-rose-200">New</span>'
      : '';

  // Who sees what. Kept as the gates the entries had before the reorganisation.
  $cadModule   = $hasRole('Cad - Records') || $hasRole('Supper Admin');   // the rebuilt Cadastral Module screens
  $cadLegacyIc = $hasRole('Deeds – Property Index Cards Assistant (Legacy Records)');
  $cadExtract  = $hasRole('Cadastral Reports') || $hasRole('Supper Admin');
  $cadArchive  = $hasRole('Cad - Digital Archive') || $hasRole('Supper Admin');
  // Cadastral Information > Surveyors on its own role too (user, 2026-10-21).
  $cadSurveyors = $hasRole('Cad - Surveyors');
  // Cadastral Information > 1st Charting Check on its own module (user, 2026-12-01); Central Admin too.
  $cadFirstCheck = $hasRole(\App\Http\Controllers\CadastralDept\FirstChartingCheckController::MODULE)
      || $hasRole(\App\Services\CadastralDept\DeskAccess::centralAdminRole());

  // Desk roles (config cadastral_dept.desk_roles): each desk's entry shows for its own role only
  // (user, 2026-10-26: Cad - Records no longer shows every desk). Super Admin passes every role check.
  $cadDeskRoles = (array) config('cadastral_dept.desk_roles', []);
  // Its own role or an extra one (desk_extra_roles: Cad - Records opens Cadastral Report, 2026-10-26).
  $cadDesk = fn (string $desk) => collect(\App\Services\CadastralDept\DeskAccess::rolesFor($desk))->contains(fn ($r) => $hasRole($r));
  $cadVerify = $hasRole((string) config('cadastral_dept.verification_role', 'Cad - Verification'));
  $cadAnyDesk = $cadVerify || collect(array_keys($cadDeskRoles))->contains(fn ($d) => $cadDesk($d));
@endphp
@if(
    $hasRole('Cad - Records') || $hasRole('Cad - GIS') || $hasRole('Cad - Approvals') ||
    $hasRole('Cad - E-Registry') || $hasRole('Cadastral Reports')|| $hasRole('Match Existing FileNo (MLSFileNo)') ||
    $hasRole('Deeds – Property Index Cards Assistant (Legacy Records)') || $hasRole('Cad - Digital Archive') || $hasRole('Supper Admin') ||
    $hasRole('Cad - Surveyors') || $cadFirstCheck || $cadAnyDesk
  )
  @php
    $cadBadge  = fn ($n, $title) => '';
    $cadQueues = $cadQueueCounts = [];
    try {
        // The desk groups; legacy index-card users need Cadastral Report's too.
        $cadQueues = (new \App\Services\CadastralDept\WorkflowDefinition())->queues();
    } catch (\Throwable $cadQueueError) {
        $cadQueues = [];
    }

    if ($cadAnyDesk) {
        // Inline colours: the rose palette is not in the Tailwind v2 CDN build.
        $cadBadge = function ($n, $title) {
            $n = (int) $n;
            if ($n <= 0) {
                return '';
            }
            return '<span class="sidebar-badge ml-auto" title="' . e($title) . '" style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;padding:1px 6px;border-radius:9999px;background:#ffe4e6;color:#be123c;font-size:10px;font-weight:700;line-height:14px;">'
                . ($n > 999 ? '999+' : $n) . '</span>';
        };

        // Cadastral Department lists (config cadastral_dept.queues), counted and cached
        // for a minute by DeskQueues; a failure hides the counts, never the menu.
        try {
            $cadQueueCounts = app(\App\Services\CadastralDept\DeskQueues::class)->counts();
        } catch (\Throwable $cadDeptError) {
            $cadQueueCounts = [];
        }
    }
  @endphp
  <div class="py-1 px-3 mb-0.5 border-t border-slate-100">
    <div
      class="sidebar-module-header flex items-center justify-between py-2 px-3 mb-0.5 cursor-pointer hover:bg-slate-50 rounded-md"
      data-module="cadastral">
      <div class="flex items-center gap-2">
        <i data-lucide="land-plot" class="h-5 w-5 text-rose-600"></i>
        <span class="text-sm font-bold uppercase tracking-wider">Cadastral</span>
      </div>
      <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="cadastral"></i>
    </div>

    <div class="pl-4 mt-1 space-y-0.5 hidden" data-content="cadastral">

      {{-- Module home; not in the brief's list, kept so the rebuilt module keeps its landing page. --}}
      @if($cadModule)
        <a href="{{ route('cadastral-module.dashboard') }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('cadastral-module.dashboard') ? 'active' : '' }}">
          <i data-lucide="gauge" class="h-4 w-4 text-rose-500"></i>
          <span>Dashboard</span>{!! $cadNew !!}
        </a>
      @endif

      {{-- Admin > Central Admin (CADASTRAL UPDATE, 2026-10-26), straight after Dashboard: every open file
           in one table. Shown only to users given the Central Admin role, or Super Admin (user, 2026-10-26). --}}
      @php
        $cadCentral = \App\Services\CadastralDept\DeskAccess::isCentralAdmin(auth()->user());
      @endphp
      @if($cadCentral)
        <div class="px-3 pt-2 pb-0.5 text-[10px] font-bold uppercase tracking-wider text-slate-400">Admin</div>
        <a href="{{ route('cadastral-dept.central-admin.index') }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('cadastral-dept.central-admin.*') ? 'active' : '' }}">
          <i data-lucide="user-cog" class="h-4 w-4 text-rose-500"></i>
          <span>Central Admin</span>
        </a>
      @endif

      {{-- b–k: the user's corrected sidebar (WhatsApp image, 2026-10-12). Desk entries open the desk's
           inbox, or one of its lists (config cadastral_dept.queues); the actions stay in each row's menu. --}}
      @php
        $cadDeskOn = fn (string $desk, ?string $queue = null) => request()->routeIs('cadastral-dept.desks.show')
            && request()->route('desk') === $desk && ($queue === null ? ! request('queue') : request('queue') === $queue);
        $cadDeskUrl = fn (string $desk, ?string $queue = null) => route('cadastral-dept.desks.show', $queue === null ? $desk : ['desk' => $desk, 'queue' => $queue]);
        $cadCount = fn (string $desk, ?string $queue = null) => $cadQueueCounts[$desk][$queue ?? '_all'] ?? 0;
        $cadLabel = fn (string $desk, string $queue, string $fallback) => $cadQueues[$desk]['entries'][$queue]['label'] ?? $fallback;
        // One sidebar link. $sub: an entry inside a group (smaller icon).
        $cadLink = function (string $label, string $url, string $icon, bool $on, string $badge = '', bool $sub = true) {
            $size = $sub ? 'h-3.5 w-3.5 text-rose-400' : 'h-4 w-4 text-rose-500';
            return '<a href="' . e($url) . '" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 ' . ($on ? 'active' : '') . '">'
                . '<i data-lucide="' . e($icon) . '" class="' . $size . '"></i><span>' . e($label) . '</span>' . $badge . '</a>';
        };
        // A charting list with the e-Charting map as its other tab (user, 2026-11-24: "Add the Map here as a Tab"):
        // its tab card (tab_cards: cad-chart-<desk>-<queue>) offers the list or the map; the map opened from it
        // carries desk + queue so this entry stays lit. GIS keeps its own e-Charting entry.
        $cadChart = function (string $desk, string $queue, string $label, string $icon, bool $on, string $badge = '') use ($cadLink, $cadDeskUrl) {
            $map = request()->routeIs('survey-module.survey-plans.digital') && request()->query('url') === 'cadastral-charting'
                && request()->query('desk') === $desk && request()->query('queue') === $queue;
            return str_replace('<a ', '<a data-tab-card="cad-chart-' . e($desk) . '-' . e($queue) . '" ',
                $cadLink($label, $cadDeskUrl($desk, $queue), $icon, $on || $map, $badge));
        };
        // A collapsible group header; its entries go in the matching data-content div.
        $cadGroup = function (string $key, string $label, string $icon, bool $sub = false) {
            $size = $sub ? 'h-3.5 w-3.5' : 'h-4 w-4';
            return '<div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="' . e($key) . '">'
                . '<div class="flex items-center gap-2"><i data-lucide="' . e($icon) . '" class="' . $size . ' text-rose-500"></i><span>' . e($label) . '</span></div>'
                . '<i data-lucide="chevron-right" class="' . $size . ' transition-transform duration-200" data-chevron="' . e($key) . '"></i></div>';
        };
        // "AD CAD <unit> > Approval" (sidebar doc, 2026-10-15): the desk's files with nothing left
        // to do at their step, waiting for the AD to send them on (queue `approval`).
        $cadApproval = function (string $desk, string $label) use ($cadGroup, $cadLink, $cadDeskUrl, $cadDeskOn, $cadBadge, $cadCount) {
            // Hidden while head approval is switched off (config cadastral_dept.head_approval, 2026-10-26).
            if (! \App\Services\CadastralDept\HeadApproval::enabled()) {
                return '';
            }
            $key = 'cadastralDept-' . $desk . '-approval';
            return $cadGroup($key, $label, 'user-check', true)
                . '<div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="' . e($key) . '">'
                . $cadLink('Approval', $cadDeskUrl($desk, 'approval'), 'check-circle', $cadDeskOn($desk, 'approval'), $cadBadge($cadCount($desk, 'approval'), 'Awaiting approval'))
                . '</div>';
        };
      @endphp

      {{-- b. Registry: Intake Queue, Cadastral Print File Label, AD CAD Registry > Approval, DMS Update > Scan More / More Pages --}}
      {{-- The whole group, Print File Label included, is the Registry role's (user, 2026-10-26: every entry gated). --}}
      @if($cadDesk('registry'))
      {!! $cadGroup('cadastralDept-registry', 'Registry', 'folder-input') !!}
      <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-registry">
          {!! $cadLink('Intake Queue', $cadDeskUrl('registry'), 'inbox', $cadDeskOn('registry'), $cadBadge($cadCount('registry'), 'Files at Registry')) !!}
          {!! $cadLink('Cadastral Print File Label', route('cadastral_printlabel.index'), 'printer', request()->routeIs('cadastral_printlabel.index')) !!}
          {!! $cadApproval('registry', 'AD CAD Registry') !!}
          {{-- iv. DMS Update (sidebar, cadastral.jpeg 2026-10-20): the DMS Scan More and Type More pages,
               listing only the files in the Cadastral Department (cadastral=1). The counts are the
               files back from Land still to scan / page-type (queues dms_scan, dms_pages). --}}
          {!! $cadGroup('cadastralDept-registry-dms', 'DMS Update', 'scan-line', true) !!}
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-registry-dms">
            {!! $cadLink('Scan More', url('/scanning?url=scmore&cadastral=1'), 'scan', request()->is('scanning') && request('url') === 'scmore' && request()->boolean('cadastral'), $cadBadge($cadCount('registry', 'dms_scan'), 'Pages to scan')) !!}
            {!! $cadLink('More Pages', url('/pagetyping?url=ptmore&cadastral=1'), 'files', request()->is('pagetyping') && request('url') === 'ptmore' && request()->boolean('cadastral'), $cadBadge($cadCount('registry', 'dms_pages'), 'Pages to page-type')) !!}
          </div>
      </div>
      @endif

      {{-- c. D CAD  d. DD CAD. The AD CAD desk link is gone: the updated workflow no longer routes
           files there and the sidebar doc (2026-10-15) has no entry for it. --}}
      {{-- D CAD > Recommend, DD CAD > Recommend (renamed from Approval, user 2026-10-18) (sidebar, WhatsApp image 2026-10-16 5.38 PM). The directors
           have no head above them in the unit, so Recommend is every file at their desk, waiting
           for their decision (queue `approval`, no rule). --}}
      @foreach (['director_cadastral' => ['D CAD', 'crown'], 'deputy_director_cadastral' => ['DD CAD', 'briefcase']] as $cadDirDesk => [$cadDirLabel, $cadDirIcon])
        @if($cadDesk($cadDirDesk))
          {!! $cadGroup('cadastralDept-' . $cadDirDesk, $cadDirLabel, $cadDirIcon) !!}
          <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-{{ $cadDirDesk }}">
            {!! $cadLink('Recommend', $cadDeskUrl($cadDirDesk, 'approval'), 'thumbs-up', $cadDeskOn($cadDirDesk, 'approval') || $cadDeskOn($cadDirDesk), $cadBadge($cadCount($cadDirDesk, 'approval'), 'Files at ' . $cadDirLabel)) !!}
          </div>
        @endif
      @endforeach

      @if($cadDesk('ad_information') || $cadSurveyors || $cadFirstCheck)
        {{-- e. Cadastral Information: Job Book and Surveyors moved here from P&D (sidebar doc, 2026-10-15),
             since AD Cad Info now issues the job number and assigns the surveyor. Surveyors also
             shows for the Cad - Surveyors role, alone for a user who has only that (2026-10-21). --}}
        {!! $cadGroup('cadastralDept-ad_information', 'Cadastral Information', 'clipboard-list') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-ad_information">
          @if($cadDesk('ad_information'))
            {!! $cadLink($cadLabel('ad_information', 'fmc', 'File Movement Card (FMC)'), $cadDeskUrl('ad_information', 'fmc'), 'id-card', $cadDeskOn('ad_information', 'fmc'), $cadBadge($cadCount('ad_information', 'fmc'), 'File Movement Card (FMC)')) !!}
            {!! $cadChart('ad_information', 'first_charting', $cadLabel('ad_information', 'first_charting', '1st Charting (Direct Allocation Files)'), 'route', $cadDeskOn('ad_information', 'first_charting'), $cadBadge($cadCount('ad_information', 'first_charting'), '1st Charting (Direct Allocation Files)')) !!}
            {!! $cadLink('Job Book', route('cadastral-module.survey-jobs.index'), 'book-open', request()->routeIs('cadastral-module.survey-jobs.*')) !!}
          @endif
          @if($cadDesk('ad_information') || $cadSurveyors)
            {!! $cadLink('Surveyors', route('cadastral-module.surveyors.index'), 'users', request()->routeIs('cadastral-module.surveyors.*')) !!}
          @endif
          @if($cadDesk('ad_information'))
            {!! $cadLink($cadLabel('ad_information', 'job_no', 'Assign to Surveyor (I to S)'), $cadDeskUrl('ad_information', 'job_no'), 'send', $cadDeskOn('ad_information', 'job_no'), $cadBadge($cadCount('ad_information', 'job_no'), 'Assign to Surveyor (I to S)')) !!}
            {!! $cadApproval('ad_information', 'AD CAD Information') !!}
          @endif
          @if($cadFirstCheck)
            {{-- 1st Charting Check (user, 2026-12-01): data entry for plots already charted, the last entry here (moved
                 from GIS, then from after the FMC, the same day); its own module Cad - 1st Charting Check.
                 Tab card: Direct Allocation (Composite Plan) / Conversion. --}}
            {!! str_replace('<a ', '<a data-tab-card="cad-first-charting-check" ', $cadLink('1st Charting Check', route('cadastral-dept.first-charting-check.index'), 'clipboard-check', request()->routeIs('cadastral-dept.first-charting-check.*'))) !!}
          @endif
        </div>
      @endif

      {{-- f. Cadastral Report (also shown to legacy index-card users, who see only Property Index Cards).
           iv. Property Index Cards (Legacy Records) stays here (sidebar doc, 2026-10-20); Generate
           Property Index Card is a button on that page, not its own entry. --}}
      @if($cadDesk('ad_report') || $cadLegacyIc)
        {!! $cadGroup('cadastralDept-ad_report', 'Cadastral Report', 'file-text') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-ad_report">
          @if($cadDesk('ad_report'))
            {!! $cadLink($cadLabel('ad_report', 'all', 'All Reports'), $cadDeskUrl('ad_report'), 'list', $cadDeskOn('ad_report') || $cadDeskOn('ad_report', 'all'), $cadBadge($cadCount('ad_report'), 'Files at AD Cad Report')) !!}

            {!! $cadGroup('cadastralDept-ad_report-charting', 'Charting', 'map', true) !!}
            <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-ad_report-charting">
              @foreach (['charting_first' => '1st Charting (Conversion Files)', 'charting_second' => '2nd Charting (Direct Allocation Files)'] as $cadQKey => $cadQLabel)
                {!! $cadChart('ad_report', $cadQKey, $cadLabel('ad_report', $cadQKey, $cadQLabel), 'corner-down-right', $cadDeskOn('ad_report', $cadQKey), $cadBadge($cadCount('ad_report', $cadQKey), $cadQLabel)) !!}
              @endforeach
            </div>
          @endif
          @if($cadDesk('ad_report') || $hasRole('Match Existing FileNo (MLSFileNo)'))
            {{-- The old "Commission Correspondence File (Match MLSFileNo)" page. --}}
            {!! $cadLink('Commission/Match Correspondence File', route('mls-file-no-matching.index'), 'check', request()->routeIs('mls-file-no-matching.index')) !!}
          @endif
          {!! $cadLink('Property Index Cards (Legacy Records)', route('property_index_card.index'), 'book-marked', request()->routeIs('property_index_card.index') || request()->routeIs('cadastral-dept.pic.*')) !!}
          @if($cadDesk('ad_report'))
            {!! $cadApproval('ad_report', 'AD CAD Report') !!}
          @endif
        </div>
      @elseif($hasRole('Match Existing FileNo (MLSFileNo)'))
        {{-- Matching-only users see just this page. --}}
        {!! $cadLink('Commission/Match Correspondence File', route('mls-file-no-matching.index'), 'check', request()->routeIs('mls-file-no-matching.index'), '', false) !!}
      @endif

      @if($cadDesk('ad_pnd'))
        {{-- g. Plans & Descriptions --}}
        {!! $cadGroup('cadastralDept-ad_pnd', 'Plans & Descriptions', 'drafting-compass') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-ad_pnd">
          {!! $cadLink($cadLabel('ad_pnd', 'all', 'All Files at P&D'), $cadDeskUrl('ad_pnd'), 'list', $cadDeskOn('ad_pnd') || $cadDeskOn('ad_pnd', 'all'), $cadBadge($cadCount('ad_pnd'), 'Files at AD P&D')) !!}
          @foreach (['its' => ['I to S', 'send'], 'bill' => ['Fees, Plan and Description', 'receipt']] as $cadQKey => [$cadQLabel, $cadQIcon])
            {!! $cadLink($cadLabel('ad_pnd', $cadQKey, $cadQLabel), $cadDeskUrl('ad_pnd', $cadQKey), $cadQIcon, $cadDeskOn('ad_pnd', $cadQKey), $cadBadge($cadCount('ad_pnd', $cadQKey), $cadQLabel)) !!}
          @endforeach
          {!! $cadApproval('ad_pnd', 'AD CAD P&D') !!}
        </div>
      @endif

      @if($cadDesk('ad_drawing'))
        {{-- h. Drawing & Charting (updated workflow, 2026-10-15) --}}
        {!! $cadGroup('cadastralDept-ad_drawing', 'Drawing & Charting', 'pencil-ruler') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastralDept-ad_drawing">
          {!! $cadChart('ad_drawing', 'final_charting', $cadLabel('ad_drawing', 'final_charting', 'Final Charting'), 'pen-tool', $cadDeskOn('ad_drawing', 'final_charting') || $cadDeskOn('ad_drawing'), $cadBadge($cadCount('ad_drawing', 'final_charting'), 'Final Charting')) !!}
          {!! $cadApproval('ad_drawing', 'AD CAD D&C') !!}
        </div>
      @endif

      {{-- i. GIS (sidebar, WhatsApp image 2026-10-16 4.27 PM): Buffer Analysis and AD GIS > Approval,
           shown again under the doc's names. Survey Plan Extraction stays for its own users. --}}
      @if($cadExtract || $cadDesk('cadastral_gis'))
        {!! $cadGroup('cadastral-gis', 'GIS', 'globe') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-gis">
          @if($cadDesk('cadastral_gis'))
            {{-- The Digital Plotting map for the GIS desk (user, 2026-11-22), named e-Charting and put
                 first (user, 2026-11-23); Digital Map was taken off this sidebar the same day.
                 Whoever has GIS sees it, no new role. ?url= only decides which sidebar lights the entry. --}}
            {{-- Opens the map straight away; the Buffer interface lives under Buffer Analysis only (user, 2026-12-04). --}}
            @php $cadBufferMap = request()->routeIs('survey-module.survey-plans.digital') && request()->query('url') === 'cadastral' && request()->query('mode') === 'buffer'; @endphp
            {!! $cadLink('e-Charting', route('survey-module.survey-plans.digital') . '?url=cadastral', 'map-pinned', request()->routeIs('survey-module.survey-plans.digital') && request()->query('url') === 'cadastral' && ! $cadBufferMap) !!}
            {{-- The Cadastral GIS Unit's buffer analysis (transcript, 2026-10-16); AD GIS sends to KAMMA / Physical Planning.
                 Its tab card offers the files or the Buffer interface; it stays lit on the Buffer interface. --}}
            {!! str_replace('<a ', '<a data-tab-card="cad-gis-buffer" ', $cadLink($cadLabel('cadastral_gis', 'buffer', 'Buffer Analysis'), $cadDeskUrl('cadastral_gis', 'buffer'), 'radius', $cadDeskOn('cadastral_gis', 'buffer') || $cadDeskOn('cadastral_gis') || $cadBufferMap, $cadBadge($cadCount('cadastral_gis', 'buffer'), 'Buffer Analysis'))) !!}
            {!! $cadApproval('cadastral_gis', 'AD GIS') !!}
          @endif
          @if($cadExtract)
            {{-- ?url= only decides which sidebar lights the entry. --}}
            {!! $cadLink('Survey Plan Extraction', route('survey_plan_extraction.index') . '?url=cadastral', 'sparkles', request()->routeIs('survey_plan_extraction.index') && request()->query('url') === 'cadastral') !!}
          @endif
        </div>
      @endif

      @if($cadVerify)
        {{-- h. Verification (user's sidebar update, WhatsApp image 2026-10-14):
             i. Logs: every Verification file, with its status.
             ii. File Status: RofO, CofO, Decommissioned Files, Duplicate Files, Regrant Files
                 (Register, To be Regranted) (WhatsApp image 2026-10-15), Title Status Update,
                 DCIV Management, Encumbrance (Caveat, Mortgage, Surrender & Release, Lien).
                 ?url=cadastral lights the entry here and opens every page view only. Duplicate
                 Files is the Problem Files search database. --}}
        {!! $cadGroup('cadastral-verification', 'Verification', 'shield-check') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-verification">
          {!! $cadLink('Logs', route('cadastral-dept.cases.index', ['workflow' => 'verification']), 'scroll-text', request()->routeIs('cadastral-dept.cases.index') && request('workflow') === 'verification') !!}

          {{-- File Status: one entry (user, 2026-11-17: "the same style we used for survey"). It opens a card of the
               lists (tab_cards: cadastral-file-status) and the Search page; each list is a tab on the page
               (cadastral_dept/partials/_file_status_tabs). ?url=cadastral lights it. --}}
          @php
            $cadFsOn = request()->routeIs('cadastral-dept.file-status') || request('url') === 'cadastral' && request()->routeIs('land-rofos.index', 'propertycard.cofo', 'file-decommissioning.decommissioned', 'file-search-db.index', 'regrant.index', 'title-status.index', 'dciv-generation.index', 'caveat.index', 'mortgages.index', 'surrender-release.*', 'st-file-status.index');
          @endphp
          {!! str_replace('<a ', '<a data-tab-card="cadastral-file-status" ', $cadLink('File Status', route('cadastral-dept.file-status'), 'file-search', $cadFsOn)) !!}
        </div>
      @endif

      {{-- i. Other Departments ▸ Land ▸ Cadastral to Land (Land 12) (WhatsApp image 2026-10-14). Land 12 is
           AD Cad Report's, done with the Yes/No form, so the group is that desk role's (2026-10-26). --}}
      {{-- ii. Survey (user, 2026-10-30): the Cadastral files with each Survey unit, the same pages as Survey >
           Other Departments > Cadastral. Each entry is its unit role's; Supper Admin and Cad - Central Admin see all.
           ?url=cadastral lights only this menu's entry. --}}
      @php
        $cadSvUnit = fn (string $role) => $hasRole($role) || $hasRole('Supper Admin') || $hasRole(\App\Services\CadastralDept\DeskAccess::centralAdminRole());
        $cadSv = ['compensation_unit' => $cadSvUnit('Survey - Compensation Check'), 'dsg' => $cadSvUnit('Survey - DSG'),
                  'examination_unit' => $cadSvUnit('Survey - Examination'), 'surveyor_general' => $cadSvUnit('Survey - SG')];
        $cadSvLink = fn (string $label, string $desk, string $icon) => $cadLink($label,
            route('cadastral-dept.other-departments.show', $desk) . '?url=cadastral', $icon,
            request()->routeIs('cadastral-dept.other-departments.show') && request()->route('desk') === $desk && request()->query('url') === 'cadastral');
      @endphp
      @if($cadDesk('ad_report') || in_array(true, $cadSv, true))
      {!! $cadGroup('cadastral-other-departments', 'Other Departments', 'building-2') !!}
      <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-other-departments">
        @if($cadDesk('ad_report'))
        {!! $cadGroup('cadastral-other-land', 'Land', 'map', true) !!}
        <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-other-land">
          {!! $cadLink('Cadastral to Land (Land 12)', route('survey-report.index') . '?url=cadastral', 'file-output', request()->routeIs('survey-report.index') && request()->query('url') === 'cadastral') !!}
        </div>
        @endif
        @if(in_array(true, $cadSv, true))
        {!! $cadGroup('cadastral-other-survey', 'Survey', 'compass', true) !!}
        <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-other-survey">
          @if($cadSv['compensation_unit'])
            {!! $cadSvLink('Compensation Status', 'compensation_unit', 'scale') !!}
          @endif
          @if($cadSv['dsg'])
            {!! $cadGroup('cadastral-other-survey-dsg', 'DSG', 'user-check', true) !!}
            <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-other-survey-dsg">
              {!! $cadSvLink('Approval', 'dsg', 'check-circle') !!}
            </div>
          @endif
          @if($cadSv['examination_unit'])
            {!! $cadSvLink('Examination Check', 'examination_unit', 'search-check') !!}
          @endif
          @if($cadSv['surveyor_general'])
            {!! $cadGroup('cadastral-other-survey-sg', 'SG', 'award', true) !!}
            <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="cadastral-other-survey-sg">
              {!! $cadSvLink('Approval', 'surveyor_general', 'check-circle') !!}
            </div>
          @endif
        </div>
        @endif
      </div>
      @endif

      @if($cadArchive)
        {{-- k. File Digital Library – Doc-WARE (the client's "Digital Registry"), on its own again --}}
        {!! $cadLink('File Digital Library – Doc-WARE', route('filearchive.index', ['url' => 'cadastral']), 'library', request()->routeIs('filearchive.index') && request('url') === 'cadastral', '', false) !!}

        {{-- l. Digital Archive --}}
        {!! $cadGroup('digitalArchive-cadastral', 'Digital Archive', 'archive') !!}
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="digitalArchive-cadastral">
          {!! $cadLink('File Tracker Dashboard', route('file-tracker.dashboard', ['url' => 'cadastral']), 'bar-chart-2', request()->routeIs('file-tracker.dashboard') && request('url') === 'cadastral') !!}
          {!! $cadLink('File Tracker (Archive)', route('track-file-archive.index', ['url' => 'cadastral']), 'folder-search', request()->routeIs('track-file-archive.index') && request('url') === 'cadastral') !!}
          {{-- Quick Search, Log a File, DMS Update (sidebar doc, 2026-10-15), as in the previous layout;
               DMS Update has no page yet, the same placeholder as the other modules' menus. --}}
          {!! $cadLink('Quick Search', route('create-file-tracker.quick-search', ['url' => 'cadastral']), 'search', request()->routeIs('create-file-tracker.quick-search') && request('url') === 'cadastral') !!}
          {!! $cadLink('Log a File', route('create-file-tracker.index', ['url' => 'cadastral']), 'file-plus', request()->routeIs('create-file-tracker.index') && request('url') === 'cadastral') !!}
          {!! $cadLink('DMS Update', '#', 'hard-drive-upload', false) !!}
        </div>
      @endif

      {{-- m. Reports, after Digital Archive (user, 2026-10-13): the module's report page, as in the previous layout --}}
      {{-- The Cadastral Reports role's, not Cad - Records' (user, 2026-10-26). --}}
      @if($cadExtract)
        {!! $cadLink('Reports', route('cadastral-module.analytics'), 'file-bar-chart', request()->routeIs('cadastral-module.analytics'), '', false) !!}
      @endif
    </div>
  </div>
@endif
