{{-- Survey Plan Check card, sections 1-4 (CR 11112026-2 item 8; user, 2026-11-12, from the approved prototype
     /maps/survey-plan-check.html). Shared by KLAES (Upload Survey Plan pop-up, Check Survey Plan page) and the KN-MLPP-SG
     portal upload page. Order from the recordings: 1 coordinate system, 2 ONE reference coordinate (drives the map),
     3 the other beacons in order of the traverse, 4 map (swapped 2026-11-13). The host page puts Plan details (5, upload only) and then includes
     _plan_check_export for Export, the styles and the script.
     $spcMode: 'upload' (the reference coordinate and the system are submitted), 'check' (nothing is saved) or 'digital'
     (Digital Plotting, Recording 5 2026-11-16: no reference section, the plotted beacons are submitted, X1 first, as the
     reference; sections 1 system, 2 beacons, 3 map).
     $spcSearchUrl: the beacon search route. $spcPrefill: ['sys' => '26392', 'ref' => [...], 'others' => [[...]], 'note' => html] or null. --}}
@php
  $spcMode = $spcMode ?? 'upload';
  // Which department's map (?url): cadastral and cadastral-charting (1st Charting's map tab) are both Cadastral e-Charting.
  $spcUrl = (string) request('url');
  $spcArea = str_starts_with($spcUrl, 'cadastral') ? 'cadastral' : (in_array($spcUrl, ['pp', 'kamma', 'kadca', 'sltr', 'st', 'kangis', 'gis', 'sp'], true) ? $spcUrl : null);   // sltr, st: CR 02122026 item 9
  // A charting desk's map tab charts into one stage (Change Request 02122026 items 6-7): 1st Charting -> Preliminary,
  // 2nd / Final Charting -> Final. GIS › e-Charting keeps both.
  $spcChtStage = \App\Services\Survey\GisAreas::chartingStage($spcUrl, request('queue'));
  // The Buffer interface (2026-12-04): Cadastral's map showing Preliminary e-Charting only, Select the one tool. Kunle,
  // 2026-12-04: the buffer is a fixed layer (Metropolitan Kano and the Urban Centres); the plots are checked against it, not buffered again.
  $spcBuffer = $spcUrl === 'cadastral' && request('mode') === 'buffer' && ! $spcChtStage;
  $spcPrefill = $spcPrefill ?? null;
  // After a failed upload, the entered system and reference come back.
  if ($spcMode === 'upload' && ! $spcPrefill && (old('coord_system') || old('beacons'))) {
      $ob = (array) (old('beacons')[0] ?? []);
      $spcPrefill = ['sys' => old('coord_system'), 'ref' => ['beacon_no' => $ob['beacon_no'] ?? '', 'x' => $ob['x'] ?? '', 'y' => $ob['y'] ?? '', 'z' => $ob['z'] ?? '', 'source' => $ob['source'] ?? '']];
  }
  // Digital Plotting: after a failed send, the plotted beacons come back as X / Y rows.
  if ($spcMode === 'digital' && ! $spcPrefill && (old('coord_system') || old('beacons'))) {
      $spcPrefill = ['sys' => old('coord_system'), 'ref' => null, 'others' => collect((array) old('beacons'))->map(fn ($b) => ['beacon_no' => $b['beacon_no'] ?? '', 'x' => $b['x'] ?? '', 'y' => $b['y'] ?? '', 'z' => $b['z'] ?? '', 'source' => $b['source'] ?? ''])->values()->all()];
  }
  $spcDigital = $spcMode === 'digital';
  // Review (Kunle, 2026-11-18): a plan opened for checking. The checker is not plotting: the system and the reference
  // come from the upload and show on the map; Reset / Refresh, the charts, the other beacons (section 3), the drawing
  // tools and Add layer are hidden (kept on the page, as the card's script works with them).
  $spcReview = ! empty($spcReview);
  // Section numbers: Digital Plotting has no reference section (2).
  $spcN = $spcDigital ? ['beacons' => 2, 'map' => 3] : ['beacons' => 3, 'map' => 4];
  if ($spcReview) $spcN['map'] = 3;   // review: section 3 (other beacons) is hidden
  // The coordinate system and the beacons are on the Coordinate System and COGO toolbars (Kunle, 2026-12-04), so the
  // Map is section 1 on a Digital Map.
  if ($spcDigital && ! $spcReview) $spcN['map'] = 1;
  $spcErrors = isset($errors) ? collect($errors->getMessages())->filter(fn ($m, $k) => str_starts_with($k, 'beacons') || $k === 'coord_system')->flatten() : collect();
@endphp
@php
    // Feature layers (Create Feature, 2026-11-22): KLAES maps only; the portal does not get them.
    // Layer tools: KLAES staff get the shared layers; the KN-MLPP-SG portal gets layers kept on the surveyor's own computer
    // only (user, 2026-11-23), never KLAES's shared layers.
    $spcFlPortal = request()->routeIs('surveyor-portal.*');
    $spcFlUrl = $spcFlPortal ? route('surveyor-portal.survey-plans.feature-layers.index')
        : (\App\Models\Survey\SurveyFeatureLayer::installed() ? route('survey-module.survey-plans.feature-layers.index') : null);
    $spcFlPlan = isset($plan) && $plan instanceof \App\Models\Survey\SurveyPlanUpload ? $plan->id : '';
@endphp
@php
    // Kano GIS layers (2026-11-15): the portal gets the parcels without file numbers / deeds details.
    $spcGisUrl = request()->routeIs('surveyor-portal.*')
        ? route('surveyor-portal.survey-plans.gis-tiles', ['layer' => '__LAYER__'])
        : route('survey-module.survey-plans.gis-tiles', ['layer' => '__LAYER__']);
    // Their attribute tables, every row (Kunle, 2026-11-23).
    $spcGisTableUrl = request()->routeIs('surveyor-portal.*')
        ? route('surveyor-portal.survey-plans.gis-tables', ['layer' => '__LAYER__'])
        : route('survey-module.survey-plans.gis-tables', ['layer' => '__LAYER__']);
@endphp
<div class="spc @if ($spcReview) spc-review @endif" id="spc" @if ($spcFlUrl) data-fl="{{ $spcFlUrl }}" data-fl-plan="{{ $spcFlPortal ? '' : $spcFlPlan }}" @if ($spcFlPortal) data-fl-portal="1" @endif @endif data-review="{{ $spcReview ? '1' : '0' }}" @if ($spcFlPlan !== '' && ! $spcFlPortal && \App\Models\Survey\SurveyPlanLayout::installed()) data-layout="{{ route('survey-module.survey-plans.layout', $spcFlPlan) }}" @endif data-gdb-catalog="{{ request()->routeIs('surveyor-portal.*') ? route('surveyor-portal.survey-plans.gdb-catalog') : route('survey-module.survey-plans.gdb-catalog') }}" data-gdb-read="{{ request()->routeIs('surveyor-portal.*') ? route('surveyor-portal.survey-plans.gdb-catalog.read') : route('survey-module.survey-plans.gdb-catalog.read') }}" @if (! request()->routeIs('surveyor-portal.*') && \Illuminate\Support\Facades\Route::has('survey-module.survey-plans.gdb.connections.index')) data-gdb-conn="{{ route('survey-module.survey-plans.gdb.connections.index') }}" @endif @if (request()->routeIs('surveyor-portal.*') && \Illuminate\Support\Facades\Route::has('surveyor-portal.survey-plans.gdb.versions.index')) data-gdb-ver="{{ preg_replace('#/versions$#', '', route('surveyor-portal.survey-plans.gdb.versions.index')) }}" @endif @if (! request()->routeIs('surveyor-portal.*') && auth()->user() && method_exists(auth()->user(), 'isSuperAdmin') && auth()->user()->isSuperAdmin()) data-gis-admin="1" @endif @if (! empty($spcPp) || request('url') === 'pp') data-pp="1" @endif @if ($spcArea) data-fl-area="{{ $spcArea }}" @endif @if ($spcChtStage) data-cht-stage="{{ $spcChtStage }}" @endif @if ($spcBuffer) data-buffer-mode="1" @endif data-csrf="{{ csrf_token() }}" @if (! request()->routeIs('surveyor-portal.*') && auth()->user()) data-me="{{ auth()->user()->username ?? auth()->user()->name }}" @endif data-column-picker="off" data-mode="{{ $spcMode }}" data-search="{{ $spcSearchUrl }}" data-gis="{{ $spcGisUrl }}" data-plot-colours="{{ json_encode(\App\Services\Survey\SurveySettings::plotTypeColourRules()) }}" data-sheet-tiles="{{ request()->routeIs('surveyor-portal.*') ? '' : dirname(route('survey-module.survey-plans.sheet-tiles.info', [], false)) }}" data-gis-table="{{ $spcGisTableUrl }}"data-gis-full="{{ request()->routeIs('surveyor-portal.*') ? '0' : '1' }}" data-prefill='@json($spcPrefill)'>
  {{-- Coloured top bar with Refresh and Reset, as on the FC commissioning card (user, 2026-11-15).
       Refresh reloads the Beacon Register and redraws, keeping what is typed; Reset clears what was entered. --}}
  {{-- Each module's map has its own colour (user, 2026-12-04): its sidebar colour; Survey's own map is pink, the portal stays teal. --}}
  <div class="spc-topbar spc-topbar--{{ $spcArea ?? (request()->routeIs('surveyor-portal.*') ? 'portal' : 'survey') }}">
    <div class="spc-topbar-t"><span class="spc-topbar-ic"><i class="fas fa-map-location-dot"></i></span>
      @php
        // The banner follows the sidebar entry that opened the map (2026-11-29).
        $spcBanner = match (request('url')) {
            'cadastral', 'cadastral-charting' => $spcBuffer ? ['Buffer', 'Check whether each Preliminary e-Charting plot falls within or outside the fixed buffer (Metropolitan Kano and the Urban Centres)']
                : [\App\Services\Survey\GisAreas::chartingLabel($spcChtStage), 'Choose the plan, then draw the plot (or its sides) on the map'],
            'pp' => ['Digital Map · Physical Planning', 'Draw the plot: its sides and area show, then its details'],
            'kamma' => ['Digital Map · KAMMA', 'Draw the plot: its sides and area show, then its details'],
            'kadca' => ['Digital Map · KADCA', 'Place the building site plan, then draw the buildings inside their plots'],
            'sltr' => ['Digital Map · SLTR', 'Draw the plot: its sides and area show, then its details'],
            'sp' => ['GIS · Special Assignment', 'The plots by land use: zoom in to see them'],
            'st' => ['Digital Map · Sectional Titling', 'Draw the plot: its sides and area show, then its details'],
            'kangis' => ['Digital Map · KANGIS', 'Draw the plot: its sides and area show, then its details'],
            'gis' => ['GIS Interface', 'Draw the plot: its sides and area show, then its details'],
            default => null,
        };
      @endphp
      <div><b>{{ $spcDigital ? ($spcBanner[0] ?? 'Digital Plotting') : 'Survey Plan Check' }}</b><small>{{ $spcDigital ? ($spcBanner[1] ?? 'Plot the plan: beacons by X / Y or by bearing and distance') : ($spcReview ? 'The plan on the map, as the surveyor sent it' : 'Coordinates, beacons and the plan on the map') }}</small></div></div>
    <span class="spc-topbar-msg" id="spc-topMsg" hidden></span>
    <div class="spc-topbar-btns">
      <button type="button" class="spc-top-btn reset" id="spc-resetBtn" title="Clear everything entered on this card and start again"><i class="fas fa-eraser"></i> Reset</button>
      <button type="button" class="spc-top-btn refresh" id="spc-refreshBtn" title="Reload the Beacon Register and redraw the map; your entries are kept"><i class="fas fa-rotate"></i> Refresh</button>
    </div>
  </div>
  @if (! empty($spcPrefill['note']))
    <div class="spc-prefill"><i class="fas fa-circle-info"></i> {!! $spcPrefill['note'] !!}</div>
  @endif
  @if ($spcErrors->isNotEmpty())
    <div class="spc-err">@foreach ($spcErrors as $m)<div>{{ $m }}</div>@endforeach</div>
  @endif

  {{-- The entry sections (system, beacons): moved beside the map by "Entry beside map" (Recording 5, 2026-11-16). --}}
  <div class="spc-entry-home" id="spc-entryHome"><div class="spc-entry" id="spc-entry">
  <div class="spc-group"><span class="n">1</span><span>Reference coordinate system <span class="spc-req">*</span></span><span class="aside">The X / Y on the plan are read in this system.</span></div>
  <input type="hidden" id="spc-coord" @if (in_array($spcMode, ['upload', 'digital'], true)) name="coord_system" @endif value="">
  {{-- Two halves (user, 2026-11-12): the systems on the left, the NTM vs UTM chart on the right. --}}
  {{-- In the Entry card beside the map the three systems are a dropdown, for room (user, 2026-11-22); it ticks the radios below. --}}
  <select class="spc-sys-sel" id="spc-sysSel" aria-label="Reference coordinate system">
    <option value="minna">Minna / UTM Zone 32N (EPSG:26332)</option>
    <option value="ntm">NTM · Nigerian Transverse Mercator (Minna datum)</option>
    <option value="utm">UTM · Universal Transverse Mercator (WGS 84)</option>
  </select>
  {{-- The systems fold under one card (user, 2026-11-24): "Set Map Coordinate System" with the system in use; a click
       opens the full choice below, and choosing a system folds it again. --}}
  <button type="button" class="spc-syscard" id="spc-sysCard" aria-expanded="false" aria-controls="spc-sysRow">
    <i class="fas fa-globe-africa spc-syscard-ic" aria-hidden="true"></i>
    <span class="spc-syscard-t"><b>Set Map Coordinate System</b><small id="spc-sysCardNow">Minna / UTM Zone 32N (EPSG:26332)</small></span>
    <span class="spc-syscard-go">Change <i class="fas fa-chevron-down" aria-hidden="true"></i></span>
  </button>
  <div class="spc-sysrow folded" id="spc-sysRow">
  <div class="spc-sys" role="radiogroup" aria-label="Coordinate system">
    <div class="spc-opt">
      <input type="radio" name="spc_sys" value="minna" id="spc-sysMinna" data-sys checked>
      <label class="t" for="spc-sysMinna">Minna / UTM Zone 32N</label>
      <span class="d">Minna datum, Clarke 1880 (RGS) ellipsoid, central meridian 9° E, false easting 500,000 m (EPSG:26332). Kano's survey plans and the Beacon Register use this.</span>
    </div>
    <div class="spc-opt">
      <input type="radio" name="spc_sys" value="ntm" id="spc-sysNtm" data-sys>
      <label class="t" for="spc-sysNtm">NTM · Nigerian Transverse Mercator (Minna datum)</label>
      <span class="d">Clarke 1880 ellipsoid, three 4° belts. Kano is in the Mid Belt.</span>
      <span class="spc-belt" role="radiogroup" aria-label="NTM belt">
        <label><input type="radio" name="spc_belt" value="26391">West Belt · CM 4.5° E</label>
        <label><input type="radio" name="spc_belt" value="26392" checked>Mid Belt · CM 8.5° E</label>
        <label><input type="radio" name="spc_belt" value="26393">East Belt · CM 12.5° E</label>
      </span>
    </div>
    <div class="spc-opt">
      <input type="radio" name="spc_sys" value="utm" id="spc-sysUtm" data-sys>
      <label class="t" for="spc-sysUtm">UTM · Universal Transverse Mercator (WGS 84)</label>
      <span class="d">WGS 84 ellipsoid, zone 32N, central meridian 9° E (EPSG:32632). GPS / GNSS coordinates.</span>
    </div>
  </div>
  {{-- Reference charts in one tabbed card (Kunle, 2026-11-15): NTM vs UTM, the UTM Sheet Index, the Application Plan Data Sheet.
       Check Survey Plan and Survey Plan Upload (KLAES and portal). --}}
  @php
    $spcGuides = [
      'ntm' => ['tab' => 'NTM vs UTM', 'img' => 'assets/survey/ntm-vs-utm.webp', 'title' => "NTM vs UTM: Nigeria's two Transverse Mercator grids",
                'text' => 'How the NTM belts (Minna) line up with the UTM zones (WGS 84). Kano is in the NTM Mid Belt and UTM zone 32N. Never convert one to the other by adding constants.'],
      'sheets' => ['tab' => 'Sheet Index', 'img' => 'assets/survey/utm-sheet-index.webp', 'title' => 'Greater Kano UTM Sheet Index',
                'text' => 'The map sheets of Greater Kano (Minna / UTM 32N): the nine A0 sheets, the metric index grid and the 1:50,000 topo sheets. Use it to find the Map Sheet for the plan.'],
    ];
    $spcGuideJson = json_encode(array_map(fn ($g) => ['title' => $g['title'], 'src' => asset($g['img'])], $spcGuides), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
  @endphp
    <div class="spc-guide spc-guides">
      <div class="spc-gtabs" role="tablist" aria-label="Reference charts">
        @foreach ($spcGuides as $k => $g)
          <button type="button" role="tab" class="spc-gtab @if ($loop->first) active @endif" data-spc-gtab="{{ $k }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">{{ $g['tab'] }}</button>
        @endforeach
      </div>
      @foreach ($spcGuides as $k => $g)
        <div class="spc-gpane" data-spc-gpane="{{ $k }}" role="tabpanel" @if (! $loop->first) hidden @endif>
          <button type="button" class="spc-guide-thumb" data-spc-guide="{{ $k }}" aria-label="View {{ $g['title'] }}"><img src="{{ asset($g['img']) }}" alt="" loading="lazy"></button>
          <div class="spc-guide-text">
            <b>{{ $g['title'] }}</b>
            <span>{{ $g['text'] }}</span>
          </div>
          <button type="button" class="spc-btn spc-plot" data-spc-guide="{{ $k }}"><i class="fas fa-book-atlas"></i> View chart</button>
        </div>
      @endforeach
    </div>
  </div>
    <div class="spc-lightbox" id="spc-guide" hidden role="dialog" aria-modal="true" aria-label="Reference chart">
      <div class="spc-lightbox-bar">
        <b id="spc-guideTitle"></b>
        <span style="flex:1"></span>
        <a class="spc-btn spc-plot" id="spc-guideOpen" href="#" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Open full size</a>
        <button type="button" class="spc-btn spc-clear" data-spc-guide-close><i class="fas fa-xmark"></i> Close</button>
      </div>
      <div class="spc-lightbox-body" data-spc-guide-close><img id="spc-guideImg" src="" alt=""></div>
    </div>
    <script type="application/json" id="spc-guideData">{!! $spcGuideJson !!}</script>

  {{-- Digital Plotting has no reference section: line 1's From beacon (X1) is the reference (Recording 5, 2026-11-16).
       The rows stay on the page, hidden, as the card's script works with them. --}}
  <div @if ($spcDigital) hidden @endif>
  <div class="spc-group"><span class="n">2</span><span>Reference coordinate <span class="spc-req">*</span></span><span class="aside" @unless ($spcDigital) id="spc-data-note" @endunless>Loading the Beacon Register…</span></div>
  <p class="spc-note">One reference beacon. Search the Beacon No. list: a beacon in the Beacon Register fills X and Y for you. If it is not listed, type the number, pick <b>Not listed</b>, and enter X (Easting) and Y (Northing) as on the plan. <b>Go to point</b> takes the map there.</p>
  <div class="spc-bt">
    <table>
      <thead><tr><th style="text-align:center">#</th><th>Beacon No.</th><th>X (Easting)</th><th>Y (Northing)</th><th>Z (Height)</th><th></th></tr></thead>
      <tbody id="spc-refRows"></tbody>
    </table>
  </div>
  <div class="spc-verdict" id="spc-refVerdict" hidden></div>
  </div>

  {{-- Other Beacons (3) before the Map (4) (user, 2026-11-13): the plot shows right under the lines being typed. --}}
  <div class="spc-sv-sec">
  @if ($spcArea === 'cadastral')
    {{-- Cadastral charts on the map (user, 2026-11-29): "e-CHARTING". The X / Y and bearing and distance entry is back
         (user, 2026-11-30: "they use coordinates and they use traverse sometimes"): the closed plot goes into the
         e-Charting layer chosen in Chart into (Preliminary or Final e-Charting). --}}
    <div class="spc-group"><span class="n">{{ $spcN['beacons'] }}</span><span>{{ \App\Services\Survey\GisAreas::chartingLabel($spcChtStage) }}</span><span class="aside" id="spc-data-note">Loading the Beacon Register…</span></div>
    <p class="spc-note">{{ $spcChtStage ? 'This desk charts into ' . \App\Services\Survey\GisAreas::chartingLabel($spcChtStage) . ' only.' : 'Choose Preliminary or Final e-Charting in Chart into.' }} Then draw the plot on the map (Polygon, or its sides with Line, on the Features toolbar), or type its corners below by X / Y or by bearing and distance and press Create polygon: its corner points, lines and keys are made for you.</p>
    <div id="spc-chartAnchor"></div>
    <div>
  @elseif ($spcDigital)
    <div class="spc-group"><span class="n">{{ $spcN['beacons'] }}</span><span>Beacons (in order of the traverse) <span class="spc-req">*</span></span><span class="aside" id="spc-data-note">Loading the Beacon Register…</span></div>
    <p class="spc-note">Point 1 (X1) is the reference: pick it from the Beacon Register or type its X / Y. Then the next beacons in order, by X / Y or by bearing and distance. At least three.</p>
  @else
  <div class="spc-group"><span class="n">3</span><span>Other Beacons (in order of the traverse)</span><span class="aside">Point 1, 2, 3… as surveyed. Each is joined to the one before.</span></div>
  @endif
  {{-- Two ways in (user, 2026-11-13, from the prototype): X / Y of each point, or a traverse from a start point by
       bearing and distance, line by line (X1 to X2 ... back to X1). The traverse fields have no names: nothing is saved. --}}
  <div class="spc-mode" role="radiogroup" aria-label="How the other beacons are entered">
    <label><input type="radio" name="spc_svmode" value="xy" checked><span><i class="fas fa-table-cells"></i> X / Y coordinates</span></label>
    <label><input type="radio" name="spc_svmode" value="brg"><span><i class="fas fa-compass"></i> Bearing and distance (traverse)</span></label>
  </div>
  <div id="spc-svBrg" class="spc-trav" hidden>
    {{-- Each line runs From beacon -> To beacon on one row (user's sketch, 2026-11-13): line 1's From beacon is
         picked (X1); every next line starts from the line before's To beacon. --}}
    <div class="spc-row">
      <span class="spc-note">Line 1: pick its From beacon (X1){{ $spcDigital ? ', the reference' : ' or use the reference coordinate' }}. Each next line starts at the last line's To beacon.</span>
      <button type="button" class="spc-btn spc-travref" id="spc-trUseRef" style="margin-left:auto" @if ($spcDigital) hidden @endif><i class="fas fa-location-crosshairs"></i> Use the reference coordinate</button>
    </div>
    <div id="spc-trHold" hidden>
      <div class="spc-trav-pick" id="spc-trStartWrap"><select id="spc-trStartB" aria-label="From beacon (X1)" data-no-search></select>
        <input type="text" id="spc-trStartOther" class="spc-tother" maxlength="60" placeholder="Specify the beacon number" aria-label="Specify the From beacon" hidden></div>
      <input type="text" id="spc-trStartX" inputmode="decimal" placeholder="X (Easting)" aria-label="From X (Easting)">
      <input type="text" id="spc-trStartY" inputmode="decimal" placeholder="Y (Northing)" aria-label="From Y (Northing)">
      <input type="text" id="spc-trStartZ" inputmode="decimal" placeholder="Z (optional)" aria-label="From Z (Height), optional">
    </div>
    <div class="spc-bt">
      <table class="spc-trav-table">
        <thead><tr><th>Line</th><th>From Beacon</th><th>X</th><th>Y</th><th>Z</th><th>Bearing</th><th>Distance (m)</th><th title="Curved side only: the arc's radius, curving Right or Left. Bearing and Distance are then the chord's.">Radius (m)</th><th>To Beacon</th><th>X</th><th>Y</th><th>Z</th><th></th></tr></thead>
        <tbody id="spc-travRows"></tbody>
      </table>
    </div>
    <div class="spc-row">
      <button type="button" class="spc-btn spc-add" id="spc-trAdd"><i class="fas fa-plus"></i> Add line</button>
      <label class="spc-check" for="spc-trClose" style="margin-left:6px"><input type="checkbox" id="spc-trClose" checked><span>Last line closes on the first From beacon (X1)</span></label>
      <span class="spc-note" style="margin-left:auto">Bearing as on the plan: N/S, degrees, minutes, seconds, E/W (e.g. N 84° 17′ 01″ W). A whole-circle bearing over 90° (e.g. 275° 42′ 59″) needs no N/S/E/W. Scroll the table sideways if it does not fit.</span>
    </div>
    <div class="spc-verdict" id="spc-trVerdict" hidden></div>
  </div>
  <div class="spc-bt" id="spc-svXY">
    <table>
      <thead><tr><th style="text-align:center">#</th><th>Beacon No.</th><th>X (Easting)</th><th>Y (Northing)</th><th>Z (Height)</th><th></th></tr></thead>
      <tbody id="spc-svRows"></tbody>
    </table>
  </div>
  <div class="spc-row">
    <button type="button" class="spc-btn spc-add" id="spc-svAdd"><i class="fas fa-plus"></i> Add beacon</button>
    <button type="button" class="spc-btn spc-plot" id="spc-svPlot"><i class="fas fa-location-crosshairs"></i> Plot and zoom</button>
    <button type="button" class="spc-btn spc-poly" id="spc-svPoly"><i class="fas fa-draw-polygon"></i> Create polygon</button>
    <button type="button" class="spc-btn spc-clear" id="spc-svClear"><i class="fas fa-eraser"></i> Clear</button>
  </div>
  <div class="spc-row" style="align-items:flex-start">
    <details class="spc-opts" id="spc-pasteBox">
      <summary>Paste from Excel</summary>
      <label for="spc-paste" style="display:grid;gap:6px;margin-top:8px;min-width:min(520px,80vw);font-size:13px;font-weight:500">One beacon per line, in survey order: number, X, Y
        <textarea id="spc-paste" rows="4" placeholder="A0876A	669007.00	912420.35"></textarea></label>
      <div class="spc-row" style="margin-top:8px"><button type="button" class="spc-btn spc-plot" id="spc-usepaste">Use these rows</button></div>
    </details>
    <details class="spc-opts" style="margin-left:auto">
      <summary>Check options</summary>
      <div style="display:grid;gap:8px;margin-top:8px;max-width:360px">
        <label for="spc-tol" style="font-size:13px;font-weight:500">Register tolerance (m)<input type="number" id="spc-tol" value="1" min="0.01" step="any" style="margin-top:4px"></label>
        <label class="spc-check" for="spc-autofix"><input type="checkbox" id="spc-autofix" checked><span>Switch X and Y back when they were typed the wrong way round</span></label>
      </div>
    </details>
  </div>
  <div class="spc-stats" id="spc-svStats" hidden></div>
  @if ($spcArea === 'cadastral')
    </div>
  @endif
  </div>
  </div></div>

  {{-- No "1 Map" header on a Digital Map (user, 2026-12-04: "remove the label"): the map is the page; its legend went with it. --}}
  @unless ($spcDigital && ! $spcReview)
  <div class="spc-group"><span class="n">{{ $spcN['map'] }}</span><span>Map</span>
    <span class="aside spc-legend">
      <span><span class="spc-dot" style="background:var(--spc-ref)"></span>{{ $spcDigital ? 'X1 (reference)' : 'Reference coordinate' }}</span>
      <span><span class="spc-dot" style="background:var(--spc-sv)"></span>{{ $spcDigital ? 'Beacon' : 'Other beacon' }}</span>
      <span><span class="spc-dot" style="background:var(--spc-reg)"></span>Beacon Register</span>
      <span><span class="spc-dot" style="background:var(--spc-ctl)"></span>Control point</span>
      <span><span class="spc-dot" style="background:var(--spc-draw)"></span>Drawn</span>
    </span></div>
  @endunless
  <div class="spc-mapbox" id="spc-mapbox">
    {{-- Map tools as ArcMap-style toolbars above the map header (user, 2026-11-16): icon buttons, grips and separators; toggles stay checkboxes for the JS. --}}
    <div class="spc-toctools" id="spc-tocTools" role="toolbar" aria-label="Map tools">
      {{-- Tools (Kunle, 2026-12-04, as ArcMap's Tools toolbar): zoom in / out, the basemap, full extent and the Previous / Next
           Extent arrows (keys < and >). The toolbars' order is set in survey-plan-check.css (#spc-tocTools order). --}}
      <div class="tb" id="spc-navTb" role="group" aria-label="Tools">
        <span class="grip" aria-hidden="true"></span>
        <span class="tb-lbl" aria-hidden="true">Tools</span>
        <button type="button" class="mb" id="spc-zoomIn" title="Zoom In" aria-label="Zoom in"><i class="fas fa-magnifying-glass-plus"></i></button>
        <button type="button" class="mb" id="spc-zoomOut" title="Zoom Out" aria-label="Zoom out"><i class="fas fa-magnifying-glass-minus"></i></button>
        <button type="button" class="mb" id="spc-btn-street" title="Street map" aria-label="Street map"><i class="fas fa-road"></i></button>
        <button type="button" class="mb active" id="spc-btn-satellite" title="Satellite imagery" aria-label="Satellite imagery"><i class="fas fa-satellite"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <label class="mb tg" title="Basemap on/off (off = plain georeferenced backdrop)"><input type="checkbox" id="spc-baseOn" @checked($spcArea !== 'cadastral')><i class="fas fa-earth-africa"></i><span class="sr">Basemap</span></label>
        <label class="mb tg" title="Coordinate grid in the chosen system"><input type="checkbox" id="spc-gridOn"><i class="fas fa-border-all"></i><span class="sr">Grid</span></label>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-mapFit" title="Full extent: zoom to the beacons" aria-label="Full extent"><i class="fas fa-expand"></i></button>
        <button type="button" class="mb" id="spc-extBack" disabled title="Go Back To Previous Extent: back to the previous extent of the map after navigating (key <)" aria-label="Go back to previous extent"><i class="fas fa-arrow-left"></i></button><button type="button" class="mb" id="spc-extFwd" disabled title="Go To Next Extent: forward again through the extents you have been viewing (key >)" aria-label="Go to next extent"><i class="fas fa-arrow-right"></i></button>
      </div>
      <div class="tb" id="spc-tools" role="group" aria-label="Features">
        <span class="grip" aria-hidden="true"></span>
        {{-- Features (Kunle, 2026-11-23, Recording 88): Point / Line / Polygon / Access road go into a feature layer, chosen
             first; graphics are on the Draw toolbar beside it, never mixed with features. --}}
        <span class="tb-lbl" aria-hidden="true">Features</span>
        {{-- Select + Delete (CR 201102026 item 1b): pick a drawn shape or graphic on the map, then Delete. --}}
        <button type="button" class="mb" data-tool="select" title="Select a shape or graphic on the map; then Delete removes it" aria-label="Select"><i class="fas fa-arrow-pointer"></i></button>
        <button type="button" class="mb" data-tool="point" title="Point feature: asks which point layer it goes into" aria-label="Point feature"><i class="fas fa-location-dot"></i></button>
        <button type="button" class="mb" data-tool="line" title="Line feature: asks which line layer it goes into" aria-label="Line feature"><i class="fas fa-bezier-curve"></i></button>
        <button type="button" class="mb" data-tool="polygon" title="Polygon feature: asks which polygon layer it goes into (or this plan's plot, digitized)" aria-label="Polygon feature"><i class="fas fa-draw-polygon"></i></button>
        {{-- Access road (Kunle, 2026-11-22): double lines with ACCESS ROAD inside; the plot sides it runs along go with the plotting. --}}
        <button type="button" class="mb" data-tool="road" title="Access road: click along the middle of the road, double-click to finish. Shown as double lines with ACCESS ROAD inside" aria-label="Draw an access road"><i class="fas fa-road"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <label class="mb tg" title="Snap to beacons and lines"><input type="checkbox" id="spc-snap" checked><i class="fas fa-magnet"></i><span class="sr">Snap</span></label>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-delSel" title="Delete the selected shape or graphic (Delete key)" aria-label="Delete selected" disabled><i class="fas fa-trash-can"></i></button>
        {{-- Sizes (CR 201102026 item 1c): side lengths and areas on the drawn shapes, sized to the map scale. --}}
        <label class="mb tg" title="Sizes: side lengths and areas on the drawn shapes, sized to the map scale"><input type="checkbox" id="spc-dimsOn" checked><i class="fas fa-ruler-combined"></i><span class="sr">Sizes</span></label>
      </div>
      {{-- Map Graphics (CR 201102026 item 1g): notes for looks only (text such as FARMLAND or ROAD, arrows, boxes, a north
           arrow), as on a printed plan. Not part of the plotting: never sent with the plan, never exported. --}}
      {{-- The Draw toolbar, as ArcMap's (Kunle, 2026-11-23, Recording 88): graphics only, kept in the Map graphics and
           Map Annotations layers of the Layers panel; double-click one for its Properties, right-click for its menu. --}}
      <div class="tb" id="spc-gfx" role="group" aria-label="Draw (graphics)">
        <span class="grip" aria-hidden="true"></span>
        <span class="tb-lbl" aria-hidden="true">Draw</span>
        <button type="button" class="mb" data-tool="g-box" title="Graphic · Rectangle: click one corner, then the opposite one" aria-label="Graphic rectangle"><i class="far fa-square"></i></button>
        <button type="button" class="mb" data-tool="g-poly" title="Graphic · Polygon: click the corners; double-click or Enter to finish" aria-label="Graphic polygon"><i class="fas fa-draw-polygon" style="opacity:.75"></i></button>
        <button type="button" class="mb" data-tool="g-circle" title="Graphic · Circle: click the centre, then a point on the edge" aria-label="Graphic circle"><i class="far fa-circle"></i></button>
        <button type="button" class="mb" data-tool="g-ellipse" title="Graphic · Ellipse: click one corner of its box, then the opposite one" aria-label="Graphic ellipse"><i class="far fa-circle" style="transform:scaleX(1.45)"></i></button>
        <button type="button" class="mb" data-tool="g-line" title="Graphic · Line: click the points; double-click or Enter to finish" aria-label="Graphic line"><i class="fas fa-slash"></i></button>
        <button type="button" class="mb" data-tool="g-curve" title="Graphic · Curve: click the points it bends through; double-click or Enter to finish" aria-label="Graphic curve"><i class="fas fa-wave-square"></i></button>
        <button type="button" class="mb" data-tool="g-free" title="Graphic · FreeHand: press and drag" aria-label="Graphic freehand"><i class="fas fa-signature"></i></button>
        <button type="button" class="mb" data-tool="g-marker" title="Graphic · Marker: click where it goes" aria-label="Graphic marker"><i class="fas fa-circle" style="font-size:8px"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" data-tool="g-text" title="Graphic · Text: click where it goes; its Properties open to type it" aria-label="Graphic text"><i class="fas fa-font"></i></button>
        <button type="button" class="mb" data-tool="g-arrow" title="Graphic · Arrow: click the start, then the end" aria-label="Graphic arrow"><i class="fas fa-arrow-right-long"></i></button>
        <button type="button" class="mb" data-tool="g-north" title="Graphic · North arrow: click where it goes" aria-label="Graphic north arrow"><i class="fas fa-location-arrow" style="transform:rotate(-45deg)"></i></button>
      </div>
      {{-- Layout toolbar, as ArcMap's (user, 2026-11-25): shown in Layout View only. The page, its data frame and the
           elements (Insert) are drawn by survey-plan-check.js; Export makes a PNG or PDF of the page. --}}
      <div class="tb" id="spc-layoutTb" role="group" aria-label="Layout" hidden>
        <span class="grip" aria-hidden="true"></span>
        <span class="tb-lbl" aria-hidden="true">Layout</span>
        <button type="button" class="mb" id="spc-loInsert" title="Insert: Title, Text, Neatline, Legend, North Arrow, Scale Bar, Scale Text, Picture" aria-haspopup="menu"><i class="fas fa-square-plus"></i><span class="tb-txt">Insert</span><i class="fas fa-caret-down" style="font-size:10px"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-loIn" title="Zoom in on the page" aria-label="Zoom in on the page"><i class="fas fa-magnifying-glass-plus"></i></button>
        <button type="button" class="mb" id="spc-loOut" title="Zoom out on the page" aria-label="Zoom out on the page"><i class="fas fa-magnifying-glass-minus"></i></button>
        <button type="button" class="mb" id="spc-loPan" title="Pan the page: drag it" aria-label="Pan the page" aria-pressed="false"><i class="fas fa-hand"></i></button>
        <button type="button" class="mb" id="spc-loWhole" title="Zoom to the whole page" aria-label="Zoom to the whole page"><i class="fas fa-file"></i></button>
        <button type="button" class="mb" id="spc-loActual" title="Zoom to 100%" aria-label="Zoom to 100%"><span class="tb-txt" style="font-size:11px">1:1</span></button>
        <select id="spc-loZoom" class="lo-sel" title="Page zoom" aria-label="Page zoom"></select>
        <span class="sep" aria-hidden="true"></span>
        <select id="spc-loPaper" class="lo-sel" title="Page size and orientation" aria-label="Page size and orientation">
          <option value="A4-portrait">A4 Portrait</option><option value="A4-landscape">A4 Landscape</option>
          <option value="A3-portrait">A3 Portrait</option><option value="A3-landscape">A3 Landscape</option>
          <option value="A2-portrait">A2 Portrait</option><option value="A2-landscape">A2 Landscape</option>
          <option value="Letter-portrait">Letter Portrait</option><option value="Letter-landscape">Letter Landscape</option></select>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-loExport" title="Export the page: PNG or PDF" aria-haspopup="menu"><i class="fas fa-file-export"></i><span class="tb-txt">Export</span><i class="fas fa-caret-down" style="font-size:10px"></i></button>
        {{-- Recommended Site Plan (user, 2026-12-04): PP and KAMMA maps only (the script shows it there); the plot's row
             in its Attribute Table has it too. --}}
        <button type="button" class="mb" id="spc-loSite" hidden title="Recommended Site Plan: the selected plot on the sheet, in its format"><i class="fas fa-file-signature"></i><span class="tb-txt">Site Plan</span></button>
        <span class="lo-status" id="spc-loStatus" aria-live="polite"></span>
      </div>
      {{-- Data Driven Pages toolbar, as ArcMap's (Kunle, 2026-11-25): Setup, Refresh, the page list, the arrows, the page
           box (Show Name / Show Page) and Page Text. Shown in Data View and Layout View (user, 2026-11-26); Page Text is
           Layout View only. Drawn by survey-plan-check.js. --}}
      <div class="tb" id="spc-ddpTb" role="group" aria-label="Data Driven Pages">
        <span class="grip" aria-hidden="true"></span>
        <span class="tb-lbl" aria-hidden="true">Data Driven Pages</span>
        <button type="button" class="mb" id="spc-ddpSetup" title="Data Driven Page Setup: the index layer, name, sort and extent" aria-label="Data Driven Page Setup"><i class="fas fa-file-lines"></i></button>
        <button type="button" class="mb" id="spc-ddpRefresh" title="Refresh Data Driven Pages: read the index layer again" aria-label="Refresh Data Driven Pages"><i class="fas fa-rotate"></i></button>
        <button type="button" class="mb" id="spc-ddpTable" title="The pages: a list to go to one" aria-label="List of pages"><i class="fas fa-table-list"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-ddpFirst" title="First page" aria-label="First page"><i class="fas fa-backward-step"></i></button>
        <button type="button" class="mb" id="spc-ddpPrev" title="Previous page" aria-label="Previous page"><i class="fas fa-caret-left"></i></button>
        <span class="ddp-box" id="spc-ddpBox"><input type="text" id="spc-ddpPage" title="The page: type its name (or its number) and press Enter" aria-label="Page"><button type="button" id="spc-ddpShow" title="Show Name / Show Page" aria-label="Show name or page number" aria-haspopup="menu"><i class="fas fa-caret-down"></i></button></span>
        <button type="button" class="mb" id="spc-ddpNext" title="Next page" aria-label="Next page"><i class="fas fa-caret-right"></i></button>
        <button type="button" class="mb" id="spc-ddpLast" title="Last page" aria-label="Last page"><i class="fas fa-forward-step"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-ddpText" title="Page Text: the page's number, name or a value on the layout" aria-haspopup="menu"><span class="tb-txt">Page Text</span><i class="fas fa-caret-down" style="font-size:10px"></i></button>
        <span class="lo-status" id="spc-ddpCount" aria-live="polite"></span>
      </div>
      @if (\Illuminate\Support\Facades\Route::has(request()->routeIs('surveyor-portal.*') ? 'surveyor-portal.survey-plans.gdb.versions.index' : 'survey-module.survey-plans.gdb.versions.index'))
      {{-- Versioning toolbar, as ArcMap's (Kunle, 2026-11-27): Version Manager, Create New Version, Refresh, Change Version,
           Reconcile, Post, Conflicts, Version Changes. KLAES staff, and the portal for its company's layers (2026-11-27;
           replicas there too since 2026-11-27). Drawn by survey-plan-check.js. --}}
      <div class="tb" id="spc-verTb" role="group" aria-label="Versioning">
        <span class="grip" aria-hidden="true"></span>
        <span class="tb-lbl" aria-hidden="true">Versioning</span>
        <button type="button" class="mb" id="spc-verManager" title="Version Manager: create, rename, delete versions and change their properties" aria-label="Version Manager"><i class="fas fa-sitemap"></i></button>
        <button type="button" class="mb" id="spc-verNew" title="Create New Version: a child of the current version, identical to it when made" aria-label="Create New Version"><i class="fas fa-code-branch"></i></button>
        <button type="button" class="mb" id="spc-verRefresh" title="Refresh: read the versioned layers again, to see changes reconciled and posted" aria-label="Refresh versions"><i class="fas fa-rotate"></i></button>
        <button type="button" class="mb" id="spc-verChange" title="Change Version: work in another version" aria-label="Change Version"><i class="fas fa-right-left"></i></button>
        <span class="lo-status" id="spc-verCur" aria-live="polite" title="The version the versioned layers show"></span>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-verReconcile" title="Reconcile: pull the parent version's changes into this version" aria-label="Reconcile"><i class="fas fa-code-merge"></i></button>
        <button type="button" class="mb" id="spc-verPost" title="Post: push this version's changes into its parent (Super Admin; reconcile first)" aria-label="Post"><i class="fas fa-upload"></i></button>
        <button type="button" class="mb" id="spc-verConflicts" title="Conflicts: features edited in both versions, and which one stands" aria-label="Conflicts"><i class="fas fa-triangle-exclamation"></i></button>
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-verChanges" title="Version Changes: what this version changed against its parent" aria-label="Version Changes"><i class="fas fa-list-check"></i></button>
        {{-- Distributed Geodatabase (phase 4, 2026-11-27): a two-way replica in a File Geodatabase, edited away from KLAES.
             On the portal too (2026-11-27): a surveyor's own replicas. --}}
        @if (! request()->routeIs('surveyor-portal.*') || \Illuminate\Support\Facades\Route::has('surveyor-portal.survey-plans.gdb.replicas.index'))
        <span class="sep" aria-hidden="true"></span>
        <button type="button" class="mb" id="spc-repCreate" title="Create Replica: copy versioned feature classes into a File Geodatabase to edit away from KLAES" aria-label="Create Replica"><i class="fas fa-clone"></i></button>
        <button type="button" class="mb" id="spc-repSync" title="Synchronize Changes: send the replica's edits back (and bring in others' posted work)" aria-label="Synchronize Changes"><i class="fas fa-cloud-arrow-up"></i></button>
        <button type="button" class="mb" id="spc-repManage" title="Manage Replicas" aria-label="Manage Replicas"><i class="fas fa-boxes-stacked"></i></button>
        @endif
      </div>
      @endif
      {{-- Data View (the map) and Layout View (the page, for export), as ArcMap's two views (user, 2026-11-25). --}}
      <div class="spc-viewtabs" role="tablist" aria-label="View">
        <button type="button" role="tab" id="spc-viewData" aria-selected="true" title="Data View: the map"><i class="fas fa-globe"></i> Data View</button>
        <button type="button" role="tab" id="spc-viewLayout" aria-selected="false" title="Layout View: the map on a page, for export"><i class="far fa-file"></i> Layout View</button>
      </div>
    </div>
    <div class="spc-mapbar" role="toolbar" aria-label="Map tools">
      {{-- A scanned plan or GeoTIFF under the plotting (public/js/survey-plan-scan.js, 2026-11-15). --}}
      {{-- The button stays (survey-plan-scan.js opens the panel from it) but is hidden: Add layer > Scanned plan opens it (user, 2026-11-16). --}}
      <div class="grp" hidden><button type="button" class="mb spc-scan-btn" id="spc-scanBtn" title="Put a scanned plan or GeoTIFF on the map"><i class="fas fa-file-image"></i> Scanned plan</button></div>
      <div class="grp spc-scan-grp" id="spc-scanGrp" hidden>
        <label class="snap" title="Show or hide the scanned plan"><input type="checkbox" id="spc-scanVis" checked> <span id="spc-scanTag" class="spc-scan-tag">Scan</span></label>
        <label class="snap" title="See-through" for="spc-scanOp"><i class="fas fa-circle-half-stroke"></i><input type="range" id="spc-scanOp" min="10" max="100" value="75" aria-label="Scan opacity"></label>
        <select id="spc-scanPaper" class="mb" title="Remove the paper so only the plan&#39;s lines lie on the map" aria-label="Scan paper"><option value="keep">Paper: keep</option><option value="dark">Lines only: dark</option><option value="yellow">Lines only: yellow</option></select>
        <button type="button" class="mb" id="spc-scanAdj" title="Drag the scan on the map to line it up; Shift + drag turns it"><i class="fas fa-up-down-left-right"></i> Move</button>
        <span id="spc-scanAdjBox" class="spc-scan-adj" hidden><label class="snap" title="Turn clockwise, in degrees">Turn<input type="number" id="spc-scanRot" step="0.05" value="0" aria-label="Turn in degrees"></label><label class="snap" title="Size, % of the placed size">Size %<input type="number" id="spc-scanSize" step="0.1" min="10" max="1000" value="100" aria-label="Size in percent"></label><button type="button" class="mb" id="spc-scanReset" title="Back to where it was placed">Reset</button></span>
        <button type="button" class="mb" id="spc-scanDel" title="Remove the scan from the map" aria-label="Remove the scan"><i class="fas fa-xmark"></i></button>
      </div>
      {{-- Table of Contents (CR 141102026 item 4): every layer on / off. Existing layers (2026-11-15) are added from
           its Add layer: parcels, beacons, lines from a file, read in the browser and never uploaded. --}}
      {{-- Layers panel and Add layer together (Recording 5, 2026-11-16). --}}
      <div class="grp"><button type="button" class="mb active" id="spc-tocBtn" title="Table of contents: turn each layer on or off, drag to reorder, right-click for its menu"><i class="fas fa-list-check"></i> Layers</button>
        <button type="button" class="mb" id="spc-addLayerBtn" title="Add existing parcels, beacons or lines: a shapefile, GeoJSON, KML or a Geodatabase"><i class="fas fa-plus"></i> Add layer</button>
        <button type="button" class="mb" id="spc-sideBtn" title="Put the coordinate system and the beacons beside the map, for more room"><i class="fas fa-table-columns"></i> Entry beside map</button></div>
      <input type="file" id="spc-lyrFile" accept=".zip,.shp,.dbf,.prj,.cpg,.geojson,.json,.kml" multiple hidden>
      <span class="grow"></span>
      {{-- The scale can be typed (user, 2026-11-25): 1:2500, 2500 or 1:2,500 + Enter, or picked from the list. --}}
      <span class="spc-scalebox" id="spc-scaleBox" title="The map scale at the centre of the map: type one (e.g. 1:2500) and press Enter, or pick one from the list"><label for="spc-scaleTag">Scale</label><input type="text" id="spc-scaleTag" autocomplete="off" spellcheck="false" aria-label="Map scale"><button type="button" id="spc-scaleList" aria-label="Pick a scale" aria-haspopup="menu"><i class="fas fa-caret-down"></i></button></span>
      <span class="gridtag" id="spc-gridtag"></span>
      <button type="button" class="full" id="spc-mapFull" title="Full screen"><i class="fas fa-up-right-and-down-left-from-center"></i> <span>Full screen</span></button>
    </div>
    {{-- Status strip above the map (user, 2026-11-30: the black drawing hint and X / Y bar blocked the charting): the hint
         on the left, the cursor's X / Y on the right, never over the map. --}}
    <div class="spc-mapstatus" id="spc-mapStatus"><div class="spc-drawinfo" id="spc-drawinfo" hidden></div></div>
    <div class="spc-mapbody" id="spc-mapbody">
    <aside class="spc-toc" id="spc-toc" aria-label="Layers"><div id="spc-tocTree"></div>
      {{-- Map tools sit in the Layers panel, after Base layers (user, 2026-11-16: "the tools should be after Base layers
           and remove them from the card header"). --}}
    </aside>
    <div class="spc-map" id="spc-map">
      {{-- Permanent demo label (2026-12-04): DO NOT REMOVE until explicitly instructed. --}}
      <span class="spc-map-watermark" aria-hidden="true">Dev-SDK4.3-Demo</span>
      <div class="spc-fullstats" id="spc-fullStats"></div>
    </div>
    <aside class="spc-side" id="spc-side" aria-label="Entry beside the map"><div class="spc-side-h"><i class="fas fa-table-columns"></i> Entry <button type="button" id="spc-sideClose">Back under the map</button></div></aside>
    </div>
  </div>
  {{-- Scanned plan panel (survey-plan-scan.js). The file is read in the browser; nothing is uploaded. --}}
  <div class="spc-geo-ovl" id="spc-geoPanel" hidden role="dialog" aria-modal="true" aria-labelledby="spc-geoTitle">
    <div class="spc-geo-box">
      <div class="spc-geo-h">
        <i class="fas fa-file-image" style="color:var(--spc-blue)"></i>
        <div><h3 id="spc-geoTitle">Put a scanned plan on the map</h3><p class="spc-note">A GeoTIFF places itself from the georeferencing inside it: no coordinates to type. A plain scan (TIFF, JPG, PNG) is placed from at least four beacons on it (X1 Y1 … X4 Y4). The file stays in your browser: nothing is uploaded.</p></div>
        <span style="flex:1"></span>
        <label class="spc-geo-btn spc-geo-btn-primary" for="spc-geoFile"><i class="fas fa-folder-open"></i> Open scan<input type="file" id="spc-geoFile" accept=".tif,.tiff,.jpg,.jpeg,.png,image/tiff,image/jpeg,image/png" hidden></label>
        <button type="button" class="spc-geo-btn" id="spc-geoSample" title="Kano 1:2,500 map sheet 439/1326/NE (Minjibir), georeferenced to Minna / UTM 32N"><i class="fas fa-flask"></i> Load the sample (GeoTIFF)</button>
        <button type="button" class="spc-geo-ib" id="spc-geoClose" aria-label="Close" title="Close (Esc)"><i class="fas fa-xmark"></i></button>
      </div>
      <div class="spc-geo-body">
        <div class="spc-geo-view">
          <div class="spc-geo-viewbar"><span id="spc-gvName" class="spc-mono">No scan open</span><span style="flex:1"></span>
            <button type="button" class="spc-geo-ib" id="spc-gvOut" aria-label="Zoom out" title="Zoom out"><i class="fas fa-minus"></i></button>
            <button type="button" class="spc-geo-ib" id="spc-gvIn" aria-label="Zoom in" title="Zoom in"><i class="fas fa-plus"></i></button>
            <button type="button" class="spc-geo-ib" id="spc-gvFit" aria-label="Fit" title="Fit the sheet"><i class="fas fa-expand"></i></button></div>
          <div class="spc-geo-canvas"><canvas id="spc-gvCanvas"></canvas></div>
          <div class="spc-geo-hint" id="spc-gvHint"></div>
        </div>
        <div class="spc-geo-side">
          <p class="spc-note" id="spc-geoMsg">Open a scan, or load the sample.</p>
          {{-- Control points only, at least four (Recording 5, 2026-11-16); the one-beacon way is gone. --}}
          <div class="spc-geo-method" role="radiogroup" aria-label="How to place the scan" hidden>
            <label><input type="radio" name="spc_geomethod" value="quick"><span><i class="fas fa-location-dot"></i> One beacon + scale</span></label>
            <label><input type="radio" name="spc_geomethod" value="cps" checked><span><i class="fas fa-crosshairs"></i> Control points</span></label>
          </div>
          <p class="spc-note"><b>Control points:</b> click a beacon on the scan, then give its number or X / Y. At least four, spread over the sheet.</p>
          <p class="spc-note">Coordinates in <b id="spc-geoSys"></b> (section 1).</p>
          <div id="spc-geoQuick" class="spc-geo-form" hidden>
            <label class="lbl">Beacon clicked on the scan <span class="spc-note" id="spc-gqPx">not clicked yet</span></label>
            <input type="text" id="spc-gqName" placeholder="Beacon No." aria-label="Beacon No.">
            <div class="spc-geo-two"><label class="lbl">X (Easting)<input type="text" id="spc-gqX" inputmode="decimal"></label><label class="lbl">Y (Northing)<input type="text" id="spc-gqY" inputmode="decimal"></label></div>
            <div class="spc-geo-three"><label class="lbl">Scale 1 :<input type="text" id="spc-gqScale" inputmode="decimal" value="2500"></label><label class="lbl">Scan dpi<input type="text" id="spc-gqDpi" inputmode="decimal" value="200"></label><label class="lbl">Turn (&deg;)<input type="text" id="spc-gqRot" inputmode="decimal" value="0" title="How far the sheet&#39;s north is turned clockwise from grid north"></label></div>
            <p class="spc-note">The scale is printed on the plan. Turn stays 0 when the sheet&#39;s north arrow points straight up.</p>
          </div>
          <div id="spc-geoCps" class="spc-geo-form">
            <div class="spc-geo-tablewrap"><table class="spc-geo-table"><thead><tr><th>#</th><th>On scan</th><th>Beacon No.</th><th>X (Easting)</th><th>Y (Northing)</th><th>Miss</th><th></th></tr></thead><tbody id="spc-gcRows"></tbody></table></div>
            <div><button type="button" class="spc-geo-btn" id="spc-gcClear"><i class="fas fa-eraser"></i> Clear points</button>
              <span class="spc-note">A Beacon Register number fills its X / Y. The fit takes paper stretch and shows each point's miss.</span></div>
          </div>
          <div class="spc-geo-fit" id="spc-geoFit"></div>
          <button type="button" class="spc-geo-btn spc-geo-btn-success" id="spc-geoPlace" disabled><i class="fas fa-map-location-dot"></i> Place on map</button>
        </div>
      </div>
    </div>
  </div>
  @if ($spcDigital)
    {{-- The plotted beacons and lines, written by the script when the form is sent. --}}
    <div id="spc-plotInputs" hidden></div>
  @endif

</div>
@if ($spcReview)
<style>
  /* Review: what the checker does not need is hidden; the system and reference are as uploaded (read only). */
  .spc-review .spc-topbar-btns, .spc-review .spc-guides, .spc-review .spc-sv-sec, .spc-review #spc-tools, .spc-review #spc-gfx,
  .spc-review #spc-addLayerBtn, .spc-review #spc-sideBtn, .spc-review .spc-scan-grp, .spc-review #spc-refRows .spc-del,
  .spc-review #spc-refRows .hint, .spc-review > .spc-entry-home .spc-note { display: none !important; }
  .spc-review .spc-sys { pointer-events: none; }
  .spc-review .spc-sys .spc-opt:not(:has(input[data-sys]:checked)) { display: none; }
  .spc-review #spc-refRows td.b, .spc-review #spc-refRows input { pointer-events: none; background: #f8fafc; }
</style>
@endif
