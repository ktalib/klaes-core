<!-- 15. Survey -->
{{-- Menu order follows the Survey outline (user, 2026-10-22). Items without a page yet render as
     muted "Soon" entries via $svSoon; give them a route when the page is built. --}}

    @if(
      $hasRole('Survey - Records') || $hasRole('Survey - AI Digital Assistant') ||
      $hasRole('Survey - GIS') || $hasRole('Survey - E-Registry') || $hasRole('Survey - Digital Archive') ||
      $hasRole('Survey Reports') || $hasRole('Survey - Beacon Register') || $hasRole('Supper Admin') ||
      $hasRole('Survey - Compensation Check') || $hasRole('Survey - DSG') || $hasRole('Survey - Examination') || $hasRole('Survey - SG') ||
      $hasRole('Survey - Compensation') || $hasRole('Survey - Public Survey') || $hasRole('Survey - GKN') ||
      $hasRole('Survey - Examination/Verification') ||
      $hasRole('Survey - Head of GKN Unit') || $hasRole('Survey - Head of Examination/Verification')
    )
    @php
      $svSoon = fn (string $label, string $icon) =>
          '<a href="#" onclick="return false;" aria-disabled="true" title="Coming soon" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md opacity-60 cursor-default">'
          . '<i data-lucide="' . e($icon) . '" class="h-3.5 w-3.5 text-pink-400"></i>'
          . '<span>' . e($label) . '</span>'
          . '<span class="ml-auto text-[10px] uppercase tracking-wide text-gray-400">Soon</span></a>';
      $svRecords = $hasRole('Survey - Records') || $hasRole('Survey - AI Digital Assistant') || $hasRole('Supper Admin');
      $svGkn = $hasRole('Survey - GKN');
      $svExaminationVerification = $hasRole('Survey - Examination/Verification');
      // Heads of unit (user, 2026-11-21): only they see their unit's Checking & Passing (Survey Plan).
      $svHeadGkn = $hasRole('Survey - Head of GKN Unit') || $hasRole('Supper Admin');
      $svHeadEv  = $hasRole('Survey - Head of Examination/Verification') || $hasRole('Supper Admin');
      // Beacon Register has its own role (user, 2026-10-23); it shows alone for a user who holds only that.
      $svBeacon  = $hasRole('Survey - Beacon Register');
      // Page-area roles (user, 2026-10-30); Survey - Records still sees both areas.
      $svCompensation = $svRecords || $hasRole('Survey - Compensation');
      $svPublic       = $svRecords || $hasRole('Survey - Public Survey');
    @endphp
    <div class="py-1 px-3 mb-0.5 border-t border-slate-100">
      <div class="sidebar-module-header flex items-center justify-between py-2 px-3 mb-0.5 cursor-pointer hover:bg-slate-50 rounded-md" data-module="survey">
        <div class="flex items-center gap-2">
          <i data-lucide="compass" class="h-5 w-5 text-pink-600"></i>
          <span class="text-sm font-bold uppercase tracking-wider">Survey</span>
        </div>
        <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="survey"></i>
      </div>

      <div class="pl-4 mt-1 space-y-0.5 hidden" data-content="survey">

        {{-- a. Dashboard --}}
        @if($hasRole('Survey - Records') || $hasRole('Survey - AI Digital Assistant') || $hasRole('Survey - GIS') || $hasRole('Survey - E-Registry') || $hasRole('Survey Reports') || $hasRole('Supper Admin'))
        <a href="{{ route('survey-module.dashboard') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.dashboard') ? 'active' : '' }}">
          <i data-lucide="layout-dashboard" class="h-4 w-4 text-pink-500"></i>
          <span>Dashboard</span>
        </a>
        @endif

        {{-- c. GKN --}}
        @if($svPublic || $svGkn || $svHeadGkn)
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-gkn">
          <div class="flex items-center gap-2">
            <i data-lucide="building-2" class="h-4 w-4 text-pink-500"></i>
            <span>GKN</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="survey-gkn"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-gkn">
          @php
            // A plan opened from one of the plan lists carries ?from=gkn|ev|portal|signing, so the sidebar
            // lights that list rather than Survey Plan Management (user, 2026-11-19).
            $spFrom = request()->routeIs('survey-module.survey-plans.*') && in_array(request('from'), ['gkn', 'ev', 'portal', 'signing'], true) ? request('from') : null;
            $gknPlansOn = request()->routeIs('survey-module.gkn.uploaded-plans') || $spFrom === 'gkn';
          @endphp

          {{-- Register File (user, 2026-11-21): files accepted into the department, then sent to a unit.
               Named "Send File" (Kunle, 2026-11-25). --}}
          @if($svRecords || $svGkn)
          <a href="{{ route('survey-module.gkn.register-file.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.gkn.register-file.*') ? 'active' : '' }}">
            <i data-lucide="file-input" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Send File</span>
          </a>
          @endif

          {{-- c.i Applications: GKN / LPKN / LPPL / Misc KN as tabs on one page (transcript, 2026-10-25).
               The old GKN Files, LPKN and Misc KN pages keep their routes but leave the sidebar. --}}
          @if($svRecords || $svGkn)
          <a href="{{ route('survey-module.gkn.applications') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.gkn.applications') ? 'active' : '' }}">
            <i data-lucide="folders" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Applications</span>
          </a>
          @endif

          @if($svPublic)
          {{-- c.ii - c.vii --}}
          {{-- Public Survey (was Layout Plan; Workflow_V02 3 + sidebar update 2026-10-29) --}}
          {{-- A collapsible group with its pages nested under it (user, 2026-10-30). --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-gkn-public">
            <div class="flex items-center gap-2">
              <i data-lucide="landmark" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Public Survey</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-gkn-public"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-gkn-public">
            {{-- Public Layout Plans shows the TP Nos table; the separate TP Nos entry is gone (user, 2026-10-30).
                 The LPKN register stays reachable from the dashboard, GKN Applications and the Coordinate Register. --}}
            <a href="{{ route('survey-module.records.tp-numbers') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.records.tp-numbers*', 'survey-module.records.lpkn*') ? 'active' : '' }}">
              <i data-lucide="map" class="h-3.5 w-3.5 text-pink-400"></i><span>Public Layout Plans</span>
            </a>
            <a href="{{ route('survey-module.records.private-layouts') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.records.private-layouts*') ? 'active' : '' }}">
              <i data-lucide="map-pinned" class="h-3.5 w-3.5 text-pink-400"></i><span>Private Layout</span>
            </a>
            <a href="{{ route('survey-module.records.layout-records') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.records.layout-records') ? 'active' : '' }}">
              <i data-lucide="table-2" class="h-3.5 w-3.5 text-pink-400"></i><span>Layout Records</span>
            </a>
          </div>
          @endif
          @if($svRecords || $svGkn)
          {{-- Survey Management (CR 30102026 item 15 and the sidebar outline, 2026-10-31). --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-gkn-mgmt">
            <div class="flex items-center gap-2">
              <i data-lucide="briefcase" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Survey Management</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-gkn-mgmt"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-gkn-mgmt">
          <a data-tab-card="survey-surveyors" href="{{ route('survey-module.records.surveyors.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.records.surveyors.*') ? 'active' : '' }}">
            <i data-lucide="users" class="h-3.5 w-3.5 text-pink-400"></i><span>Surveyors</span>
          </a>
          {{-- Government = Survey's own (LPKN), Private = Cadastral's (LPPL) (CR 30102026 items 12-14). --}}
          <a data-tab-card="survey-computation-files" href="{{ route('survey-module.gkn.computation-files') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.gkn.computation-files') ? 'active' : '' }}">
            <i data-lucide="folder-archive" class="h-3.5 w-3.5 text-pink-400"></i><span>Computation Files (Field Jackets)</span>
          </a>
          <a data-tab-card="survey-its" href="{{ route('survey-module.gkn.its.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.gkn.its.*') ? 'active' : '' }}">
            <i data-lucide="clipboard-list" class="h-3.5 w-3.5 text-pink-400"></i><span>Instruction to Survey</span>
          </a>
          {{-- One page (recording, 2026-11-06): Beacon Nos, List of Coordinates and Computation Field Observations are
               the three sections of its table, no longer items here. Their record pages keep this item current. --}}
          <a href="{{ route('survey-module.gkn.reports.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.gkn.reports.*', 'survey-module.gkn.beacons.*', 'survey-module.gkn.coordinates.*', 'survey-module.gkn.observations.*') ? 'active' : '' }}">
            <i data-lucide="file-text" class="h-3.5 w-3.5 text-pink-400"></i><span>Surveyors Report</span>
          </a>
          </div>
          {{-- Resettlement + Direct Allocation, with the actions (CR 03112026 item 1). --}}
          <a data-tab-card="survey-plot-showing" href="{{ route('survey-module.gkn.plot-showing') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.gkn.plot-showing') ? 'active' : '' }}">
            <i data-lucide="check-check" class="h-3.5 w-3.5 text-pink-400"></i><span>Plot Showing Register</span>
          </a>
          {{-- The old Checking & Passing (Survey Plan) form (CR 30102026 item 21) is switched off: "no longer required"
               (CR 11112026-2). Checking now happens on each uploaded plan's page (stages 1-2).
               Uploaded Survey Plan sits inside Checking & Passing (Survey Plan), still under GKN (user, 2026-11-18),
               as under Examination/Verification. --}}
          @endif
          {{-- Head of GKN Unit (user, 2026-11-21): Checking & Passing (Survey Plan) moved under it; only the head sees it. --}}
          @if($svHeadGkn)
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-gkn-head">
            <div class="flex items-center gap-2">
              <i data-lucide="user-cog" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Head of GKN Unit</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200 {{ $gknPlansOn ? 'rotate-90' : '' }}" data-chevron="survey-gkn-head"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 {{ $gknPlansOn ? '' : 'hidden' }}" data-content="survey-gkn-head">
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-gkn-cp">
            <div class="flex items-center gap-2">
              <i data-lucide="clipboard-check" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Checking &amp; Passing (Survey Plan)</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200 {{ $gknPlansOn ? 'rotate-90' : '' }}" data-chevron="survey-gkn-cp"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 {{ $gknPlansOn ? '' : 'hidden' }}" data-content="survey-gkn-cp">
          <a href="{{ route('survey-module.gkn.uploaded-plans') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $gknPlansOn ? 'active' : '' }}">
            <i data-lucide="file-up" class="h-3.5 w-3.5 text-pink-400"></i><span>Uploaded Survey Plan</span>
          </a>
          </div>
          </div>
          @endif
        </div>
        @endif

        @if($svCompensation)
        {{-- b. Compensation --}}
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-compensation">
          <div class="flex items-center gap-2">
            <i data-lucide="hand-coins" class="h-4 w-4 text-pink-500"></i>
            <span>Compensation</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="survey-compensation"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-compensation">

          {{-- b.i Project Management (before Records: spec p.3 arrow, user 2026-10-26) --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-comp-projects">
            <div class="flex items-center gap-2">
              <i data-lucide="folder" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Project Management</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-comp-projects"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-comp-projects">
            @php
              // Commission CO File = commissioned files, CO Files = captured files (user, 2026-10-30); an open
              // form or edit lights the entry of its own kind.
              $coEdit = request()->routeIs('survey-module.compensation.co-files.edit') ? request()->route('coFile') : null;
              $coCommissionOn = request()->routeIs('survey-module.compensation.co-files.commissioned')
                  || (request()->routeIs('survey-module.compensation.co-files.create') && request('mode') !== 'captured')
                  || ($coEdit && $coEdit->source === \App\Models\Survey\SurveyCoFile::SOURCE_COMMISSIONED);
              $coCapturedOn = request()->routeIs('survey-module.compensation.co-files')
                  || (request()->routeIs('survey-module.compensation.co-files.create') && request('mode') === 'captured')
                  || ($coEdit && $coEdit->source !== \App\Models\Survey\SurveyCoFile::SOURCE_COMMISSIONED);
            @endphp
            <a href="{{ route('survey-module.compensation.co-files.commissioned') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $coCommissionOn ? 'active' : '' }}">
              <i data-lucide="file-plus" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Commission CO File</span>
            </a>
            {{-- Create Project is a button on the Projects page. --}}
            <a href="{{ route('survey-module.compensation.projects') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.projects', 'survey-module.compensation.projects.create', 'survey-module.compensation.projects.edit') ? 'active' : '' }}">
              <i data-lucide="folders" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Projects</span>
            </a>
            <a href="{{ route('survey-module.compensation.confirmation-forms') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.confirmation-forms*') ? 'active' : '' }}">
              <i data-lucide="sparkles" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Special Projects</span>
            </a>
          </div>

          {{-- b.ii Records --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-comp-records">
            <div class="flex items-center gap-2">
              <i data-lucide="folder-open" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Records</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-comp-records"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-comp-records">
            <a href="{{ route('survey-module.compensation.co-files') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $coCapturedOn ? 'active' : '' }}">
              <i data-lucide="folder" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>CO Files</span>
            </a>
            {{-- Allocation Records removed from Records (CR 30102026 item 18); the page keeps its route. --}}
            {{-- The Deeds OP Verification page, opened with ?url=survey (user, 2026-10-27); Deeds' own entry stays unlit.
                 Was "Resettlement Plot Verification" (CR 30102026 item 20). --}}
            {{-- Commented out for now (user, 2026-11-02): Plot Showing Register opened op-verifications?url=survey.
            <a href="{{ route('op-verifications.index', ['url' => 'survey']) }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ (request()->routeIs('op-verifications.*') && request('url') === 'survey') || (request()->routeIs('survey-module.compensation.op-verification') && request('via') !== 'examination') ? 'active' : '' }}">
              <i data-lucide="check-check" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Plot Showing Register</span>
            </a>
            --}}
            {{-- Plot Showing Register opens the Plot Confirmation register: OP showings (1st, 2nd... with reasons) and
                 ground checks, with Record Plot Showing (user, 2026-11-02; was the lands list ?view=showing earlier that day). --}}
            <a data-tab-card="survey-plot-showing-resettlement" href="{{ route('survey-module.compensation.plot-confirmations') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.plot-confirmations') ? 'active' : '' }}">
              <i data-lucide="check-check" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Plot Showing Register - Resettlement</span>
            </a>
            {{-- Showings and ground checks from the Plot Confirmation app (2026-10-30); hidden from the sidebar for now (user, 2026-10-30). --}}
            @if (false)
            <a href="{{ route('survey-module.compensation.plot-confirmations') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.plot-confirmations') ? 'active' : '' }}">
              <i data-lucide="locate-fixed" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Plot Confirmation</span>
            </a>
            @endif
          </div>

          {{-- b.iii Compensation Management (was Compensation Cases; Workflow_V02 2.1, 2026-10-29) --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-comp-cases">
            <div class="flex items-center gap-2">
              <i data-lucide="list" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Compensation Management</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-comp-cases"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-comp-cases">
            <a href="{{ route('survey-module.compensation.beneficiaries') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.beneficiaries') ? 'active' : '' }}">
              <i data-lucide="users" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Farmers</span>
            </a>
            <a data-tab-card="survey-trees" href="{{ route('survey-module.compensation.trees') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.trees') ? 'active' : '' }}">
              <i data-lucide="tree-pine" class="h-3.5 w-3.5 text-pink-400"></i>
              {{-- The tree / cash crop rates page: Farm Assessment renamed Farm Features (user, 2026-11-03). --}}
              <span>Farm Features</span>
            </a>
            {{-- Register Land is a button on the Lands page (Cases renamed Lands, 2026-10-29); so is
                 Capture Compensation List (sidebar link removed 2026-10-30), which keeps this item lit.
                 Lands Assessment renamed Farm Assessment (user, 2026-11-03). --}}
            <a href="{{ route('survey-module.compensation.cases') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.cases', 'survey-module.compensation.cases.register', 'survey-module.compensation.cases.show', 'survey-module.compensation.cases.edit', 'survey-module.compensation.capture-list') && request('view') !== 'showing' ? 'active' : '' }}">
              <i data-lucide="list" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Farm Assessment</span>
            </a>
            {{-- The Resettlement Calculator now opens from the Land to Land calculator here (CR 30102026 item 10).
                 Nested under Farm Assessment (user's marked-up sidebar, 2026-11-03); kept on the sidebar (user, 2026-11-03). --}}
            <a href="{{ route('survey-module.compensation.calculator') }}" class="sidebar-item flex items-center gap-2 py-2 pl-8 pr-3 rounded-md transition-all duration-200 text-sm {{ request()->routeIs('survey-module.compensation.calculator', 'survey-module.compensation.resettlement-calculator*') ? 'active' : '' }}">
              <i data-lucide="calculator" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Compensation Calculator</span>
            </a>
            {!! $svSoon('Map Sheet No', 'map') !!}
          </div>

          {{-- b.iv Resettlement Plot Allocation: standalone (was OP Allocation under Compensation Cases; Workflow_V02 2.3) --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-comp-resettlement">
            <div class="flex items-center gap-2">
              <i data-lucide="land-plot" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Resettlement Plot Allocation</span>
            </div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-comp-resettlement"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-comp-resettlement">
            {{-- The Land to Land lands page (survey-module.compensation.land) is hidden from the menu (user, 2026-10-30).
                 The page still works by its link. OP and Letter of Grant sit directly here; the inner Plot Showing
                 Register group was removed (user, 2026-11-03). --}}
            <a data-tab-card="survey-op" href="{{ route('survey-module.compensation.op') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.op', 'survey-module.compensation.op.*') ? 'active' : '' }}">
              <i data-lucide="file-signature" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>OP</span>
            </a>
            {{-- Letter of Grant, Direct Allocation: Recommendation and RofO (sidebar outline, CR 03112026 items 9-10). --}}
            <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-comp-lg">
              <div class="flex items-center gap-2">
                <i data-lucide="scroll-text" class="h-3.5 w-3.5 text-pink-400"></i>
                <span>Letter of Grant – Direct Allocation</span>
              </div>
              <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-comp-lg"></i>
            </div>
            <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-comp-lg">
              <a data-tab-card="survey-recommendation" href="{{ route('survey-module.lg.land-recommendations.index', ['type' => 'ROFO']) }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.lg.land-recommendations.*') ? 'active' : '' }}">
                <i data-lucide="file-check" class="h-3.5 w-3.5 text-pink-400"></i><span>Recommendation</span>
              </a>
              <a data-tab-card="survey-rofo" href="{{ route('survey-module.lg.land-rofos.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.lg.land-rofos.*') ? 'active' : '' }}">
                <i data-lucide="file-badge" class="h-3.5 w-3.5 text-pink-400"></i><span>RofO</span>
              </a>
            </div>
          </div>

          {{-- b.v Complaints --}}
          <a data-tab-card="survey-complaints" href="{{ route('survey-module.compensation.complaints') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.compensation.complaints*') ? 'active' : '' }}">
            <i data-lucide="message-square-warning" class="h-4 w-4 text-pink-400"></i>
            <span>Complaints</span>
          </a>
        </div>
        @endif

        {{-- d. Geo-informatics --}}
        @if($hasRole('Survey - GIS') || $hasRole('Survey - Records') || $hasRole('Survey Reports') || $hasRole('Supper Admin'))
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-gis">
          <div class="flex items-center gap-2">
            <i data-lucide="map-pinned" class="h-4 w-4 text-pink-500"></i>
            <span>Geo-informatics</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="survey-gis"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-gis">
          {{-- Digital Map (CR 201102026 item 1h): the Digital Plotting map as a tool. --}}
          <a href="{{ route('survey-module.tools.digital-map') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.tools.digital-map') && ! in_array(request('url'), ['cadastral', 'pp', 'kamma', 'kadca', 'sltr', 'st', 'kangis', 'gis', 'sp'], true) ? 'active' : '' }}">
            <i data-lucide="map" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Digital Map</span>
          </a>
          {{-- Tools: now the Map Tools tab of Production Unit (user, 2026-11-18). The route stays.
          <a href="{{ route('survey-module.tools.gis') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.tools.gis') ? 'active' : '' }}">
            <i data-lucide="wrench" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Tools</span>
          </a>
          --}}
          <a href="{{ route('survey-module.tools.plot-allocation') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.tools.plot-allocation') ? 'active' : '' }}">
            <i data-lucide="table" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Resettlement Plots (Production)</span>
          </a>
          {{-- iii. Basemap (Satellite Imagery), commented out (user, 2026-11-18). The route stays.
          <a href="{{ route('survey-module.sdi.basemap') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.sdi.basemap') ? 'active' : '' }}">
            <i data-lucide="satellite" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Basemap (Satellite Imagery)</span>
          </a>
          --}}
          {{-- SDI (ported from ALAES, 2026-10-29): Map Request feeds the Production Unit. Only Production Unit is on
               the sidebar now; Map Request is a button on its page and keeps it lit (user, 2026-11-03). --}}
          <div class="px-3 pt-2 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-400">SDI</div>
          <a data-tab-card="survey-production-unit" href="{{ route('survey-module.sdi.production') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.sdi.production*', 'survey-module.sdi.map-requests*', 'survey-module.sdi.registry*') ? 'active' : '' }}">
            <i data-lucide="factory" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Production Unit</span>
          </a>
          @if($hasRole('Survey Reports') || $hasRole('Supper Admin'))
          <a href="{{ route('survey_plan_extraction.index') }}?url=survey" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey_plan_extraction.index') && request()->query('url') === 'survey' ? 'active' : '' }}">
            <i data-lucide="sparkles" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Survey Plan Extraction</span>
          </a>
          @endif
        </div>
        @endif

        @if($svRecords || $svBeacon || $svExaminationVerification || $svHeadEv)
        {{-- e. Examination/Verification --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-examination">
            <div class="flex items-center gap-2">
              <i data-lucide="workflow" class="h-4 w-4 text-pink-500"></i>
              <span>Examination/Verification</span>
            </div>
            <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="survey-examination"></i>
          </div>
          <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-examination">
            {{-- Order and nesting as the spec outline (user, 2026-10-30): i Register File, ii Compensation Status
                 > Verification (Records), iii Boundary Dispute > Property / Public > LGA / Interstate, iv Old Surveys,
                 v Control Points, vi Beacon Register, vii Coordinate Register, viii Surveyor's Report (Private).
                 Groups collapse and open by themselves on their current page. --}}
            @php
              // A group whose own page is open with no sub-item for it (e.g. all disputes) is marked current:
              // the sidebar script opens the menus around it, and the group renders open.
              $exGroup = fn (string $key, string $label, string $icon, bool $on = false) =>
                  '<' . ($on ? 'a role="button"' : 'div') . ' class="sidebar-submodule-header flex items-center justify-between py-2 px-3 cursor-pointer rounded-md' . ($on ? ' active font-semibold' : '') . '" data-section="' . e($key) . '">'
                  . '<div class="flex items-center gap-2">' . ($icon ? '<i data-lucide="' . e($icon) . '" class="h-3.5 w-3.5 text-pink-400"></i>' : '') . '<span>' . e($label) . '</span></div>'
                  . '<i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200' . ($on ? ' rotate-90' : '') . '" data-chevron="' . e($key) . '"></i></' . ($on ? 'a' : 'div') . '>';
              $exLink = fn (string $label, string $href, bool $on, string $icon = '') =>
                  '<a href="' . e($href) . '" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 text-sm ' . ($on ? 'active' : '') . '">'
                  . ($icon ? '<i data-lucide="' . e($icon) . '" class="h-3.5 w-3.5 text-pink-400"></i>' : '') . '<span>' . e($label) . '</span></a>';
              $bdOn = request()->routeIs('survey-module.workflow.boundary-disputes.*');
              $bdType = (string) request()->query('type');
              $bdSub = fn (string $label, string $type) => $exLink($label, route('survey-module.workflow.boundary-disputes.index', ['type' => $type]), $bdOn && $bdType === $type);
              $bdAll = $bdOn && ! in_array($bdType, \App\Models\Survey\SurveyBoundaryDispute::TYPES, true);
            @endphp
            @if($svRecords || $svExaminationVerification)
            <a href="{{ route('survey-module.workflow.register-file.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.workflow.register-file.*') ? 'active' : '' }}">
              <i data-lucide="file-input" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Register File</span>
            </a>
            {{-- ii. Compensation Status > Verification (Records): hidden from the sidebar for now (user, 2026-10-30). --}}
            @if (false)
            {!! $exGroup('survey-exam-comp', 'Compensation Status', 'badge-check') !!}
            <div class="pl-6 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-exam-comp">
              {!! $exLink('Verification (Records)', route('survey-module.compensation.op-verification', ['via' => 'examination']),
                  request()->routeIs('survey-module.compensation.op-verification') && request('via') === 'examination') !!}
            </div>
            @endif
            {!! $exGroup('survey-bd', 'Boundary Dispute', 'split', $bdAll) !!}
            <div class="pl-6 mt-1 mb-1 space-y-0.5 {{ $bdAll ? '' : 'hidden' }}" data-content="survey-bd">
              {!! $bdSub('Property Boundary', \App\Models\Survey\SurveyBoundaryDispute::TYPE_PROPERTY) !!}
              {!! $exGroup('survey-bd-public', 'Public Boundary', '') !!}
              <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-bd-public">
                {!! $bdSub('LGA Boundary', \App\Models\Survey\SurveyBoundaryDispute::TYPE_PUBLIC_LGA) !!}
                {!! $bdSub('Interstate Boundary', \App\Models\Survey\SurveyBoundaryDispute::TYPE_PUBLIC_INTERSTATE) !!}
                {!! $bdSub('Others', \App\Models\Survey\SurveyBoundaryDispute::TYPE_PUBLIC_OTHER) !!}
              </div>
            </div>
            <a href="{{ route('survey-module.workflow.old-surveys.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.workflow.old-surveys.*') ? 'active' : '' }}">
              <i data-lucide="history" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Old Surveys</span>
            </a>
            <a href="{{ route('survey-module.workflow.control-points.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.workflow.control-points.*') ? 'active' : '' }}">
              <i data-lucide="crosshair" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Control Points</span>
            </a>
            @endif
            @if($svBeacon || $svExaminationVerification)
            <a data-tab-card="survey-beacon-register" href="{{ route('survey-module.workflow.beacon-register.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.workflow.beacon-register.*') ? 'active' : '' }}">
              <i data-lucide="map-pin" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Beacon Register</span>
            </a>
            @endif
            @if($svRecords || $svExaminationVerification)
            <a data-tab-card="survey-coordinate-register" href="{{ route('survey-module.workflow.coordinate-register.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.workflow.coordinate-register.*') ? 'active' : '' }}">
              <i data-lucide="grid-3x3" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Coordinate Register</span>
            </a>
            {{-- One page, as under GKN (recording, 2026-11-06). --}}
            {!! $exLink("Surveyor's Report (Private)", route('survey-module.workflow.change-reports.index'), request()->routeIs('survey-module.workflow.change-reports.*', 'survey-module.workflow.private.*'), 'file-check') !!}
            @endif
            @if($svHeadEv)
            {{-- Head of Examination/Verification (user, 2026-11-21) > Checking & Passing (Survey Plan) > Uploaded Survey Plan;
                 only the head sees it. --}}
            @php $evPlansOn = request()->routeIs('survey-module.workflow.uploaded-plans') || ($spFrom ?? null) === 'ev'; @endphp
            {!! $exGroup('survey-ev-head', 'Head of Examination/Verification', 'user-cog') !!}
            <div class="pl-6 mt-1 mb-1 space-y-0.5 {{ $evPlansOn ? '' : 'hidden' }}" data-content="survey-ev-head">
              {!! $exGroup('survey-ev-cp', 'Checking & Passing (Survey Plan)', 'clipboard-check') !!}
              <div class="pl-6 mt-1 mb-1 space-y-0.5 {{ $evPlansOn ? '' : 'hidden' }}" data-content="survey-ev-cp">
                {!! $exLink('Uploaded Survey Plan', route('survey-module.workflow.uploaded-plans'), $evPlansOn, 'file-up') !!}
              </div>
            </div>
            @endif
          </div>
        @endif

        {{-- f. Survey Plan Management (was Survey Plan Upload; Recording 5, 2026-11-16): Manual Upload or Digital Plotting, sent to GKN or Examination/Verification. --}}
        @if($svRecords || $svGkn || $svExaminationVerification || $svPublic || $hasRole('Survey - SG'))
        <a data-tab-card="survey-plan-management" href="{{ route('survey-module.survey-plans.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.survey-plans.*') && ! request()->routeIs('survey-module.survey-plans.portal', 'survey-module.survey-plans.signing') && empty($spFrom) && ! in_array(request('url'), ['cadastral', 'cadastral-charting'], true) ? 'active' : '' }}">
          <i data-lucide="upload" class="h-4 w-4 text-pink-500"></i>
          <span>Survey Plan Management</span>
        </a>
        @endif

        {{-- g. SG/DSG (CR 11112026-2): Beacon Requests, Signing and Upload (Survey Plan), Map Requests. --}}
        @php
          $sgdsg = $hasRole('Survey - SG') || $hasRole('Survey - DSG') || $hasRole('Supper Admin');
          $sgBr = request()->routeIs('survey-module.beacon-requests.*') && request('from') === 'sgdsg';
          $sgSigning = request()->routeIs('survey-module.survey-plans.signing') || ($spFrom ?? null) === 'signing';
          $sgOn = $sgBr || $sgSigning;
        @endphp
        @if($sgdsg)
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-sgdsg">
          <div class="flex items-center gap-2">
            <i data-lucide="award" class="h-4 w-4 text-pink-500"></i>
            <span>SG/DSG</span>
          </div>
          <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200 {{ $sgOn ? 'rotate-90' : '' }}" data-chevron="survey-sgdsg"></i>
        </div>
        <div class="pl-4 mt-1 mb-1 space-y-0.5 {{ $sgOn ? '' : 'hidden' }}" data-content="survey-sgdsg">
          <a data-tab-card="survey-beacon-requests" href="{{ route('survey-module.beacon-requests.index', ['from' => 'sgdsg']) }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $sgBr && request('tab') !== 'maps' ? 'active' : '' }}">
            <i data-lucide="map-pin" class="h-3.5 w-3.5 text-pink-400"></i><span>Beacon Requests</span>
          </a>
          <a href="{{ route('survey-module.survey-plans.signing') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $sgSigning ? 'active' : '' }}">
            <i data-lucide="pen-tool" class="h-3.5 w-3.5 text-pink-400"></i><span>Signing and Upload (Survey Plan)</span>
          </a>
          <a href="{{ route('survey-module.beacon-requests.index', ['tab' => 'maps', 'from' => 'sgdsg']) }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $sgBr && request('tab') === 'maps' ? 'active' : '' }}">
            <i data-lucide="map" class="h-3.5 w-3.5 text-pink-400"></i><span>Map Requests</span>
          </a>
        </div>
        @endif

        {{-- File Status (user, 2026-10-26): the same pages as Cadastral > Verification > File Status,
             right after Examination/Verification. ?url=survey opens each one view only and keeps
             the other modules' entries for these pages unlit. One entry since 2026-10-30: the lists
             (RofO .. Lien) are tabs on the page, survey_module.partials._file_status_tabs. --}}
        @if($svRecords)
          @php
            // Opens the File Status search page (CR 30102026 item 29); the lists are its tabs.
            $svFsOn = request()->routeIs('survey-module.file-status') || request('url') === 'survey' && request()->routeIs('land-rofos.index', 'propertycard.cofo', 'file-decommissioning.decommissioned', 'file-search-db.index', 'regrant.index', 'title-status.index', 'dciv-generation.index', 'caveat.index', 'mortgages.index', 'surrender-release.index', 'st-file-status.index');
          @endphp
          <a data-tab-card="survey-file-status" href="{{ route('survey-module.file-status') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $svFsOn ? 'active' : '' }}">
            <i data-lucide="file-search" class="h-4 w-4 text-pink-500"></i>
            <span>File Status</span>
          </a>
        @endif

        {{-- f. Other Departments ▸ Cadastral (user, 2026-10-28): the Cadastral files now with each Survey
             unit, which sends them on itself. Each entry is its unit role's (config cadastral_dept.external_desk_roles);
             Supper Admin and Cad - Central Admin see all four. --}}
        @php
          $svUnit = fn (string $role) => $hasRole($role) || $hasRole('Supper Admin') || $hasRole(\App\Services\CadastralDept\DeskAccess::centralAdminRole());
          $svComp = $svUnit('Survey - Compensation Check');
          $svDsg  = $svUnit('Survey - DSG');
          $svExam = $svUnit('Survey - Examination');
          $svSg   = $svUnit('Survey - SG');
          $svOn   = fn (string $desk) => request()->routeIs('cadastral-dept.other-departments.show') && request()->route('desk') === $desk && request()->query('url') !== 'cadastral';
          $svOdLink = fn (string $label, string $desk, string $icon) =>
              '<a href="' . e(route('cadastral-dept.other-departments.show', $desk)) . '" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 ' . ($svOn($desk) ? 'active' : '') . '">'
              . '<i data-lucide="' . e($icon) . '" class="h-3.5 w-3.5 text-pink-400"></i><span>' . e($label) . '</span></a>';
          $svOdGroup = fn (string $key, string $label, string $icon, bool $sub = false) =>
              '<div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="' . e($key) . '">'
              . '<div class="flex items-center gap-2"><i data-lucide="' . e($icon) . '" class="' . ($sub ? 'h-3.5 w-3.5 text-pink-400' : 'h-4 w-4 text-pink-500') . '"></i><span>' . e($label) . '</span></div>'
              . '<i data-lucide="chevron-right" class="' . ($sub ? 'h-3.5 w-3.5' : 'h-4 w-4') . ' transition-transform duration-200" data-chevron="' . e($key) . '"></i></div>';
        @endphp
        @if($svComp || $svDsg || $svExam || $svSg)
          {!! $svOdGroup('survey-other-departments', 'Other Departments', 'building-2') !!}
          <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-other-departments">
            {!! $svOdGroup('survey-other-cadastral', 'Cadastral', 'map', true) !!}
            <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-other-cadastral">
              @if($svComp)
                {!! $svOdLink('Compensation Status', 'compensation_unit', 'scale') !!}
              @endif
              @if($svDsg)
                {!! $svOdGroup('survey-other-dsg', 'DSG', 'user-check', true) !!}
                <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-other-dsg">
                  {!! $svOdLink('Approval', 'dsg', 'check-circle') !!}
                </div>
              @endif
              @if($svExam)
                {!! $svOdLink('Examination Check', 'examination_unit', 'search-check') !!}
              @endif
              @if($svSg)
                {!! $svOdGroup('survey-other-sg', 'SG', 'award', true) !!}
                <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-other-sg">
                  {!! $svOdLink('Approval', 'surveyor_general', 'check-circle') !!}
                </div>
              @endif
            </div>
          </div>
        @endif

        {{-- g. File Digital Library / h. Digital Archive: Survey - E-Registry, or its own role Survey - Digital Archive (user, 2026-11-18). --}}
        @if($hasRole('Survey - E-Registry') || $hasRole('Survey - Digital Archive') || $hasRole('Supper Admin'))
          <a data-tab-card="survey-docware" href="{{ route('filearchive.index', ['url' => 'survey']) }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('filearchive.index') && request('url') === 'survey' ? 'active' : '' }}">
            <i data-lucide="library" class="h-4 w-4 text-pink-500"></i>
            <span>File Digital Library – Doc-WARE</span>
          </a>
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="digitalArchive-survey">
          <div class="flex items-center gap-2">
            <i data-lucide="archive" class="h-4 w-4 text-pink-500"></i>
            <span>Digital Archive</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="digitalArchive-survey"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="digitalArchive-survey">
          <a href="{{ route('file-tracker.dashboard', ['url' => 'survey']) }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('file-tracker.dashboard') && request('url') === 'survey' ? 'active' : '' }}">
            <i data-lucide="bar-chart-2" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>File Tracker Dashboard</span>
          </a>
          <a href="{{ route('track-file-archive.index', ['url' => 'survey']) }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('track-file-archive.index') && request('url') === 'survey' ? 'active' : '' }}">
            <i data-lucide="archive" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>File Tracker (Archive)</span>
          </a>
          {{-- PFL: Survey Print File Labels (user, 2026-11-09). --}}
          <a href="{{ route('survey-printlabel.index') }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-printlabel.*') ? 'active' : '' }}">
            <i data-lucide="printer" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Print File Label</span>
          </a>
          <a href="{{ route('create-file-tracker.quick-search', ['url' => 'survey']) }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.quick-search') && request('url') === 'survey' ? 'active' : '' }}">
            <i data-lucide="search" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Quick Search</span>
          </a>
          <a href="{{ route('create-file-tracker.index', ['url' => 'survey']) }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.index') && request('url') === 'survey' ? 'active' : '' }}">
            <i data-lucide="file-plus" class="h-3.5 w-3.5 text-pink-400"></i>
            <span>Log a File</span>
          </a>

          {{-- DMS Update: the shared DMS Scan More and More Pages screens, as Cadastral's Registry uses (2026-10-25).
               One group with the two under it (user, 2026-11-09). --}}
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-dms-update">
            <div class="flex items-center gap-2"><i data-lucide="refresh-cw" class="h-3.5 w-3.5 text-pink-400"></i><span>DMS Update</span></div>
            <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200" data-chevron="survey-dms-update"></i>
          </div>
          <div class="pl-3 mt-1 mb-1 space-y-0.5 hidden" data-content="survey-dms-update">
            <a href="{{ url('/scanning?url=scmore&survey=1') }}"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->is('scanning') && request('url') === 'scmore' && request()->boolean('survey') ? 'active' : '' }}">
              <i data-lucide="scan" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>Scan More</span>
            </a>
            <a href="{{ url('/pagetyping?url=ptmore&survey=1') }}"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->is('pagetyping') && request('url') === 'ptmore' && request()->boolean('survey') ? 'active' : '' }}">
              <i data-lucide="files" class="h-3.5 w-3.5 text-pink-400"></i>
              <span>More Pages</span>
            </a>
          </div>
        </div>
        @endif

        {{-- h. Survey Reports --}}
        @if($hasRole('Survey Reports') || $hasRole('Survey - Records') || $hasRole('Supper Admin'))
        <a href="{{ route('survey-module.reports') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.reports') ? 'active' : '' }}">
          <i data-lucide="file-bar-chart" class="h-4 w-4 text-pink-500"></i>
          <span>Survey Reports</span>
        </a>
        @endif

        {{-- MLPP-SG Portal Admin (named and placed last as on the KLAES sidebar outline, 2026-11-10; KNSSGOF Admin, user 2026-11-06): the portal's staff page, beacon requests and surveyor registrations. For the SG role, as the page itself is. --}}
        {{-- Its two lists are items here, no tabs on the page (user, 2026-11-06). The only link to them since the one under Other Departments > SG was removed. --}}
        @if($svSg)
        @php
          $ksPlans = request()->routeIs('survey-module.survey-plans.portal') || ($spFrom ?? null) === 'portal';
          $ksOn = request()->routeIs('survey-module.beacon-requests.*') && request('from') !== 'sgdsg' || $ksPlans;
          $ksReg = $ksOn && request('tab') === 'registrations';
          $ksMaps = $ksOn && request('tab') === 'maps';
        @endphp
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="survey-kssgof">
          <div class="flex items-center gap-2">
            <i data-lucide="shield-check" class="h-4 w-4 text-pink-500"></i>
            <span>KN-MLPP-SG Portal Admin</span>
          </div>
          <i data-lucide="chevron-right" class="h-3.5 w-3.5 transition-transform duration-200 {{ $ksOn ? 'rotate-90' : '' }}" data-chevron="survey-kssgof"></i>
        </div>
        <div class="pl-4 mt-1 mb-1 space-y-0.5 {{ $ksOn ? '' : 'hidden' }}" data-content="survey-kssgof">
          <a data-tab-card="mlppsg-registrations" href="{{ route('survey-module.beacon-requests.index', ['tab' => 'registrations']) }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $ksReg ? 'active' : '' }}">
            <i data-lucide="user-check" class="h-3.5 w-3.5 text-pink-400"></i><span>Registrations</span>
          </a>
          <a data-tab-card="mlppsg-beacon-requests" href="{{ route('survey-module.beacon-requests.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $ksOn && ! $ksReg && ! $ksMaps && ! $ksPlans ? 'active' : '' }}">
            <i data-lucide="map-pin" class="h-3.5 w-3.5 text-pink-400"></i><span>Beacon Requests</span>
          </a>
          <a href="{{ route('survey-module.survey-plans.portal') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $ksPlans ? 'active' : '' }}">
            <i data-lucide="file-up" class="h-3.5 w-3.5 text-pink-400"></i><span>Uploaded Survey Plan</span>
          </a>
          <a href="{{ route('survey-module.beacon-requests.index', ['tab' => 'maps']) }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ $ksMaps ? 'active' : '' }}">
            <i data-lucide="map" class="h-3.5 w-3.5 text-pink-400"></i><span>Map Requests</span>
          </a>
        </div>
        @endif

      </div>
    </div>
    @endif
