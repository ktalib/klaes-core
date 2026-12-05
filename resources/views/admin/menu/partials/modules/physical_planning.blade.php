<!-- 8. Physical Planning -->
{{-- One module per sidebar item (user, 2026-11-17): the permission grid's Physical Planning
     rows are these ten, in this order. The 17 older module names were folded into them. --}}
@php
  $ppModules = ['PP - Title Status Update', 'Shadow File Commissioning', 'Conversion Applications', 'ST One Stop Shop',
    'SLTR Applications', 'Parcel/Title Management', 'Bills & Payments',
    'PP Director - Master JSI Approval', 'PP Director - Conversion', 'PP Director - Sectional Titling', 'PP Director - SLTR',
    'PP - Digital Archive', 'PP Reports'];
  // PP Director is a group of four modules, one per item (user, 2026-11-17).
  $ppDirMasterJsi = $hasRole('PP Director - Master JSI Approval');
  $ppDirConversion = $hasRole('PP Director - Conversion');
  $ppDirSt = $hasRole('PP Director - Sectional Titling');
  $ppDirSltr = $hasRole('PP Director - SLTR');
  $ppAny = collect($ppModules)->contains(fn ($m) => $hasRole($m));
@endphp
@if($ppAny)
  <div class="py-1 px-3 mb-0.5 border-t border-slate-100">
    <div
      class="sidebar-module-header flex items-center justify-between py-2 px-3 mb-0.5 cursor-pointer hover:bg-slate-50 rounded-md"
      data-module="physicalPlanning">
      <div class="flex items-center gap-2">
        <i data-lucide="ruler" class="h-5 w-5 text-red-600"></i>
        <span class="text-sm font-bold uppercase tracking-wider">Physical Planning</span>
      </div>
      <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
        data-chevron="physicalPlanning"></i>
    </div>


    <div class="pl-4 mt-1 space-y-0.5 hidden" data-content="physicalPlanning">
      {{-- Dashboard (KLAES sidebar outline, 2026-11-10): App\Services\ModuleDashboards. Commented out for now (user, 2026-11-10). --}}
      {{--
      <a href="{{ route('module-dashboard.show', 'physical_planning') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('module-dashboard.show') && request()->route('module') === 'physical_planning' ? 'active' : '' }}">
        <i data-lucide="layout-dashboard" class="h-4 w-4 text-red-500"></i>
        <span>Dashboard</span>
      </a>
      --}}

    @if($hasRole('PP - Title Status Update'))
      <!-- a. Title Status Update -->
      <a href="{{ route('title-status.index') }}?url=pp"
        class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('title-status.index') && request('url') === 'pp' ? 'active' : '' }}">
        <i data-lucide="badge-check" class="h-4 w-4 text-red-500"></i>
        <span>Title Status Update</span>
      </a>
    @endif

    @if($hasRole('Shadow File Commissioning'))
      <!-- b. Shadow File Commissioning -->
      <a href="{{ route('lands-file-no-matching.index') }}"
        class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('lands-file-no-matching.index') ? 'active' : '' }}">
        <i data-lucide="files" class="h-4 w-4 text-red-500"></i>
        <span>Shadow File Commissioning</span>
      </a>

      {{--
      <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
        data-section="shadowFileCommissioning">
        <div class="flex items-center gap-2">
          <i data-lucide="files" class="h-4 w-4 text-red-500"></i>
          <span>Shadow File Commissioning</span>
        </div>
        <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
          data-chevron="shadowFileCommissioning"></i>
      </div>

      <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="shadowFileCommissioning">
        <a href="{{ route('lands-file-no-matching.index') }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('lands-file-no-matching.index') ? 'active' : '' }}">
          <i data-lucide="map" class="h-3.5 w-3.5 text-red-400"></i>
          <span>Lands</span>
        </a>
        <a href="{{ route('st-file-no-matching.index') }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('st-file-no-matching.index') ? 'active' : '' }}">
          <i data-lucide="building-2" class="h-3.5 w-3.5 text-red-400"></i>
          <span>ST</span>
        </a>
        <a href="{{ route('sltr-file-no-matching.index') }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('sltr-file-no-matching.index') ? 'active' : '' }}">
          <i data-lucide="clipboard-copy" class="h-3.5 w-3.5 text-red-400"></i>
          <span>SLTR</span>
        </a>
      </div>
      --}}
   @endif

      
      @if($hasRole('Conversion Applications'))
        <!-- c. Conversion Applications -->
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
          data-section="conversionApplications">
          <div class="flex items-center gap-2">
            <i data-lucide="clipboard-list" class="h-4 w-4 text-red-500"></i>
            <span>Conversion Applications</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
            data-chevron="conversionApplications"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="conversionApplications">
            <!-- i. Planning Recommendation -->
            <a href="{{ route('physical-planning.regular.planning-recommendation') }}"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('physical-planning.regular.planning-recommendation', 'physical-planning.regular.planning-recommendation.approval') && request()->query('role') !== 'pp_director' ? 'active' : '' }}">
              <i data-lucide="clipboard-check" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Planning Recommendation</span>
            </a>

            <!-- ii. Memo -->
            <a href="/physical-planning/regular/memo"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200">
              <i data-lucide="clipboard-list" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Memo</span>
            </a>

        </div>   
      @endif

      @if($hasRole('ST One Stop Shop'))
        <!-- d. ST One Stop Shop -->
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
          data-section="stApplications">
          <div class="flex items-center gap-2">
            <i data-lucide="clipboard-list" class="h-4 w-4 text-red-500"></i>
            <span>ST One Stop Shop</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
            data-chevron="stApplications"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="stApplications">
            <!-- i. Planning Recommendation -->
            <a href="{{ route('programmes.approvals.planning_recomm') }}?url=view"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('programmes.approvals.planning_recomm') && request()->query('url') === 'view' ? 'active' : '' }}">
              <i data-lucide="clipboard-check" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Planning Recommendation</span>
            </a>

            <!-- ii. ST Applications for Memo -->
            <a href="{{ route('stmemo.siteplan') }}?url=applications"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('stmemo.siteplan') && request()->query('url') === 'applications' ? 'active' : '' }}">
              <i data-lucide="file-text" class="h-3.5 w-3.5 text-red-400"></i>
              <span>ST Applications for Memo</span>
            </a>

            <!-- iii. ST eRegistry -->
            <a href="{{ route('programmes.eRegistry') }}?url=pp"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 text-black {{ request()->routeIs('programmes.eRegistry') && request()->query('url') === 'pp' ? 'active' : '' }}">
              <i data-lucide="folder" class="h-3.5 w-3.5 text-red-400"></i>
              <span>ST eRegistry</span>
            </a>
        </div>
      @endif

      @if($hasRole('SLTR Applications'))
        <!-- e. SLTR Applications -->
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
          data-section="sltrApplications">
          <div class="flex items-center gap-2">
            <i data-lucide="clipboard-list" class="h-4 w-4 text-red-500"></i>
            <span>SLTR Applications</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
            data-chevron="sltrApplications"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="sltrApplications">
            <a href="{{ route('physical-planning.sltr.planning-recommendation') }}"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('physical-planning.sltr.planning-recommendation', 'physical-planning.sltr.planning-recommendation.approval') && request()->query('role') !== 'pp_director' ? 'active' : '' }}">
              <i data-lucide="clipboard-check" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Planning Recommendation</span>
            </a>

            <a href="/physical-planning/sltr/memo"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200">
              <i data-lucide="clipboard-list" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Memo</span>
            </a>

            {{-- iii. SLTR e-Registry: placeholder until the screen exists. --}}
            <a href="#" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200">
              <i data-lucide="folder" class="h-3.5 w-3.5 text-red-400"></i>
              <span>SLTR e-Registry</span>
            </a>
        </div>
      @endif

      @if($hasRole('Parcel/Title Management'))
        {{-- f. Parcel/Title Management (sits above PP Director) --}}
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
          data-section="ppParcelTitleManagement">
          <div class="flex items-center gap-2">
            <i data-lucide="layout-grid" class="h-4 w-4 text-red-500"></i>
            <span>Parcel/Title Management</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
            data-chevron="ppParcelTitleManagement"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppParcelTitleManagement">
          {{-- i. Master JSI -- also reached from every parcel-update action menu. --}}
          <a href="{{ route('master-jsi.index') }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('master-jsi.*') && !request()->routeIs('master-jsi.approvals') ? 'active' : '' }}">
            <i data-lucide="clipboard-check" class="h-3.5 w-3.5 text-red-400"></i>
            <span>Master JSI</span>
          </a>
        </div>
      @endif

      @if($hasRole('Bills & Payments'))
        {{-- g. Bills & Payments: one central area, a tab per application type. --}}
        @php
          $ppBillsCentral = \App\Services\PhysicalPlanningBillSources::isCentral(request());
        @endphp
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
          data-section="ppBillsPayments">
          <div class="flex items-center gap-2">
            <i data-lucide="credit-card" class="h-4 w-4 text-red-500"></i>
            <span>Bills & Payments</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
            data-chevron="ppBillsPayments"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppBillsPayments">
          <a href="{{ route('programmes.bills') }}?url=physical_planning"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('programmes.bills') && $ppBillsCentral ? 'active' : '' }}">
            <i data-lucide="credit-card" class="h-3.5 w-3.5 text-red-400"></i>
            <span>Bills</span>
          </a>
          <a href="{{ route('programmes.payments') }}?url=physical_planning"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('programmes.payments') && $ppBillsCentral && request()->query('url') !== 'report' ? 'active' : '' }}">
            <i data-lucide="banknote" class="h-3.5 w-3.5 text-red-400"></i>
            <span>Payments</span>
          </a>
          <a href="{{ route('programmes.payments') }}?url=report&source={{ \App\Services\PhysicalPlanningBillSources::ST }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('programmes.payments') && $ppBillsCentral && request()->query('url') === 'report' ? 'active' : '' }}">
            <i data-lucide="history" class="h-3.5 w-3.5 text-red-400"></i>
            <span>Payment Reports</span>
          </a>
        </div>
      @endif

      @if($ppDirMasterJsi || $ppDirConversion || $ppDirSt || $ppDirSltr)
        <!-- h. PP Director -->
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
          data-section="ppDirector">
          <div class="flex items-center gap-2">
            <i data-lucide="user-check" class="h-4 w-4 text-red-500"></i>
            <span>PP Director</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="ppDirector"></i>
        </div>

        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppDirector">

          {{-- i. Master JSI Approval: every Master JSI created, approved from here. --}}
          @if($ppDirMasterJsi)
          <a href="{{ route('master-jsi.approvals') }}"
            class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('master-jsi.approvals') && request('stage') !== 'ps' ? 'active' : '' }}">
            <i data-lucide="clipboard-check" class="h-3.5 w-3.5 text-red-400"></i>
            <span>Master JSI Approval</span>
          </a>
          @endif

          @if($ppDirConversion)
          <!-- ii. Conversion -->
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
            data-section="ppDirectorConversion">
            <div class="flex items-center gap-2">
              <i data-lucide="refresh-cw" class="h-4 w-4 text-red-500"></i>
              <span>Conversion</span>
            </div>
            <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
              data-chevron="ppDirectorConversion"></i>
          </div>

          <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppDirectorConversion">
            <!-- 1. Planning Recommendation Approval -->
            <a href="{{ route('physical-planning.regular.planning-recommendation') }}?role=pp_director"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('physical-planning.regular.planning-recommendation', 'physical-planning.regular.planning-recommendation.approval') && request()->query('role') === 'pp_director' ? 'active' : '' }}">
              <i data-lucide="check-circle" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Planning Recommendation Approval</span>
            </a>

            <!-- 2. Physical Planning Memo -->
            <a href="/physical-planning/regular/memo"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->is('physical-planning/regular/memo') ? 'active' : '' }}">
              <i data-lucide="clipboard-list" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Physical Planning Memo</span>
            </a>
          </div>
          @endif

          @if($ppDirSt)
          <!-- iii. Sectional Titling -->
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
            data-section="ppDirectorST">
            <div class="flex items-center gap-2">
              <i data-lucide="building" class="h-4 w-4 text-red-500"></i>
              <span>Sectional Titling</span>
            </div>
            <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
              data-chevron="ppDirectorST"></i>
          </div>

          <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppDirectorST">
            <!-- 1. Planning Recommendation Approval -->
            <a href="{{ route('programmes.approvals.planning_recomm') }}?url=approval"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('programmes.approvals.planning_recomm') && request()->query('url') === 'approval' ? 'active' : '' }}">
              <i data-lucide="check-circle" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Planning Recommendation Approval</span>
            </a>

            <!-- 2. Physical Planning Memo -->
            <a href="{{ route('stmemo.siteplan') }}?url=memo&view"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('stmemo.siteplan') && request()->query('url') === 'memo' ? 'active' : '' }}">
              <i data-lucide="clipboard-list" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Physical Planning Memo</span>
            </a>
          </div>
          @endif

          @if($ppDirSltr)
          <!-- iv. SLTR -->
          <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
            data-section="ppDirectorSltr">
            <div class="flex items-center gap-2">
              <i data-lucide="file-badge" class="h-4 w-4 text-red-500"></i>
              <span>SLTR</span>
            </div>
            <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
              data-chevron="ppDirectorSltr"></i>
          </div>

          <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppDirectorSltr">
            <!-- 1. Planning Recommendation Approval -->
            <a href="{{ route('physical-planning.sltr.planning-recommendation') }}?role=pp_director"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('physical-planning.sltr.planning-recommendation', 'physical-planning.sltr.planning-recommendation.approval') && request()->query('role') === 'pp_director' ? 'active' : '' }}">
              <i data-lucide="check-circle" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Planning Recommendation Approval</span>
            </a>

            <!-- 2. Physical Planning Memo -->
            <a href="/physical-planning/sltr/memo"
              class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->is('physical-planning/sltr/memo') ? 'active' : '' }}">
              <i data-lucide="clipboard-list" class="h-3.5 w-3.5 text-red-400"></i>
              <span>Physical Planning Memo</span>
            </a>
          </div>
          @endif
        </div>
      @endif

      {{-- Digital Map (Kunle, first Plot Fabric recording: "extend this digital map for physical planning"; user
           2026-11-29): the Digital Map in Physical Planning mode, where Create Feature makes a Charting layer (Physical
           Planning). Everyone who sees Physical Planning; ?url=pp lights this entry. --}}
      {{-- Under a GIS group (Change Request 02122026 item 9: GIS for JSI (PP)); the map works on the JSI_PP dataset. --}}
      <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="ppGis">
        <div class="flex items-center gap-2">
          <i data-lucide="map" class="h-4 w-4 text-red-500"></i>
          <span>GIS</span>
        </div>
        <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="ppGis"></i>
      </div>
      <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="ppGis">
        <a href="{{ route('survey-module.tools.digital-map') }}?url=pp"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('survey-module.tools.digital-map') && request('url') === 'pp' ? 'active' : '' }}">
          <i data-lucide="map" class="h-3.5 w-3.5 text-red-400"></i>
          <span>Digital Map (JSI)</span>
        </a>
      </div>

      {{-- i. Digital Archive --}}
      @if($hasRole('PP - Digital Archive'))
      <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md"
        data-section="digitalArchive-pp">
        <div class="flex items-center gap-2">
          <i data-lucide="archive" class="h-4 w-4 text-red-500"></i>
          <span>Digital Archive</span>
        </div>
        <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200"
          data-chevron="digitalArchive-pp"></i>
      </div>

      <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="digitalArchive-pp">
        {{-- i. File Tracker Dashboard --}}
        <a href="{{ route('file-tracker.dashboard', ['url' => 'pp']) }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('file-tracker.dashboard') && request('url') === 'pp' ? 'active' : '' }}">
          <i data-lucide="bar-chart-2" class="h-3.5 w-3.5 text-red-400"></i>
          <span>File Tracker Dashboard</span>
        </a>

        {{-- ii. File Tracker (Archive) --}}
        <a href="{{ route('track-file-archive.index', ['url' => 'pp']) }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('track-file-archive.index') && request('url') === 'pp' ? 'active' : '' }}">
          <i data-lucide="archive" class="h-3.5 w-3.5 text-red-400"></i>
          <span>File Tracker (Archive)</span>
        </a>

        {{-- iii. Quick Search --}}
        <a href="{{ route('create-file-tracker.quick-search', ['url' => 'pp']) }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.quick-search') && request('url') === 'pp' ? 'active' : '' }}">
          <i data-lucide="search" class="h-3.5 w-3.5 text-red-400"></i>
          <span>Quick Search</span>
        </a>

        {{-- iv. Log a File --}}
        <a href="{{ route('create-file-tracker.index', ['url' => 'pp']) }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.index') && request('url') === 'pp' ? 'active' : '' }}">
          <i data-lucide="file-plus" class="h-3.5 w-3.5 text-red-400"></i>
          <span>Log a File</span>
        </a>

        {{-- v. File Digital Library – Doc-WARE --}}
        <a href="{{ route('filearchive.index', ['url' => 'pp']) }}"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('filearchive.index') && request('url') === 'pp' ? 'active' : '' }}">
          <i data-lucide="library" class="h-3.5 w-3.5 text-red-400"></i>
          <span>File Digital Library – Doc-WARE</span>
        </a>

        {{-- vi. EDMS Update --}}
        <a href="#"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200">
          <i data-lucide="refresh-cw" class="h-3.5 w-3.5 text-red-400"></i>
          <span>DMS Update</span>
        </a>
      </div>
      @endif

      <!-- j. PP Reports -->
      @if($hasRole('PP Reports'))
        <a href="/physical-planning/reports"
          class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200">
          <i data-lucide="file-bar-chart" class="h-4 w-4 text-red-500"></i>
          <span>PP Reports</span>
        </a>
      @endif
    </div>
  </div>
@endif
