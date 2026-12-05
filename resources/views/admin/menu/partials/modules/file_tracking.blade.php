    <!-- 2b. File Tracking (standalone, un-scoped / corporate). Role-gated again (user, 2026-12-03): Quick Search - User has
         its own module "Quick Search - User"; the menu shows to holders of any File Tracking module. -->
    @php
      $ftQsUser = $hasRole('Quick Search - User') || $hasRole('File Tracker/Tracking');
      $ftPreKlaes = $hasRole('Pre-KLAES File Requests');   // its own module since 2026-12-03
      $ftTracker = $hasRole('File Tracker/Tracking') || $ftQsUser || $hasRole('Log a File') || $ftPreKlaes;
    @endphp
    @if($ftTracker || $hasRole('File Movement (Department)'))
    <div class="py-1 px-3 mb-0.5 border-t border-slate-100">
      <div class="sidebar-module-header flex items-center justify-between py-2 px-3 mb-0.5 cursor-pointer hover:bg-slate-50 rounded-md" data-module="fileTracking">
        <div class="flex items-center gap-2">
          <i data-lucide="folder-search" class="h-5 w-5 text-teal-600"></i>
          <span class="text-sm font-bold uppercase tracking-wider">File Tracking</span>
        </div>
        <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="fileTracking"></i>
      </div>

      <div class="pl-4 mt-1 space-y-0.5 hidden" data-content="fileTracking">
        <!-- a. File Tracker Dashboard -->
        @if($hasRole('File Tracker/Tracking'))
        <a href="{{ route('file-tracker.dashboard') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('file-tracker.dashboard') && !request('url') ? 'active' : '' }}">
          <i data-lucide="bar-chart-2" class="h-4 w-4 text-teal-500"></i>
          <span>File Tracker Dashboard</span>
        </a>
        @endif

        <!-- b. Find File (Archive) -->
        @if($hasRole('File Tracker/Tracking'))
        <a href="{{ route('track-file-archive.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('track-file-archive.index') && !request('url') ? 'active' : '' }}">
          <i data-lucide="archive" class="h-4 w-4 text-teal-500"></i>
          <span>Find File (Archive)</span>
        </a>
        @endif

        <!-- c. File Tracker: i. Quick Search - Master, ii. Quick Search - User, iii. Log a File -->
        @if($ftTracker)
        <div class="sidebar-submodule-header flex items-center justify-between py-1.5 px-3 cursor-pointer rounded-md" data-section="fileTracking-tracker">
          <div class="flex items-center gap-2">
            <i data-lucide="folder-search" class="h-4 w-4 text-teal-500"></i>
            <span>File Tracker</span>
          </div>
          <i data-lucide="chevron-right" class="h-4 w-4 transition-transform duration-200" data-chevron="fileTracking-tracker"></i>
        </div>
        <div class="pl-4 mt-1 mb-1 space-y-0.5 hidden" data-content="fileTracking-tracker">
          @if($hasRole('File Tracker/Tracking'))
          <a href="{{ route('create-file-tracker.quick-search') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.quick-search') && !request('url') ? 'active' : '' }}">
            <i data-lucide="search" class="h-3.5 w-3.5 text-teal-400"></i>
            <span>Quick Search – Master</span>
          </a>
          @endif
          @if($ftQsUser)
          <a href="{{ route('create-file-tracker.quick-search.user') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.quick-search.user') ? 'active' : '' }}">
            <i data-lucide="user-search" class="h-3.5 w-3.5 text-teal-400"></i>
            <span>Quick Search - User</span>
          </a>
          @endif
          @if($hasRole('Log a File'))
          <a href="{{ route('create-file-tracker.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('create-file-tracker.index') && !request('url') ? 'active' : '' }}">
            <i data-lucide="file-plus" class="h-3.5 w-3.5 text-teal-400"></i>
            <span>Log a File</span>
          </a>
          @endif
          {{-- after Log a File (user, 2026-12-03) --}}
          @if($ftPreKlaes)
          <a href="{{ route('pre-klaes-file-requests.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('pre-klaes-file-requests.*') ? 'active' : '' }}">
            <i data-lucide="file-clock" class="h-3.5 w-3.5 text-teal-400"></i>
            <span>Pre-KLAES File Requests</span>
          </a>
          @endif
        </div>

        @endif

        <!-- d. Mail/File Movement (Departments) — in/out register for HC / PS / Directors' offices -->
        @if($hasRole('File Movement (Department)'))
        <a href="{{ route('secretariat-file-log.index') }}" class="sidebar-item flex items-center gap-2 py-2 px-3 rounded-md transition-all duration-200 {{ request()->routeIs('secretariat-file-log.*') ? 'active' : '' }}">
          <i data-lucide="arrow-left-right" class="h-4 w-4 text-teal-500"></i>
          <span>Mail/File Movement (Departments)</span>
        </a>
        @endif
      </div>
    </div>
    @endif
