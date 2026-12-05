{{-- Sidebar tab cards (user, 2026-11-06): a sidebar page that has tabs asks where to go first.
     A link opts in with data-tab-card="<key>"; a plain click opens this card on that key's options
     and each option goes straight to the tab. The link keeps its real href, so Ctrl/middle click and
     a browser without dialog support still open the page. The card title is the sidebar label.

     Only tabs reached by URL can be listed. A tab that is shown only when it has rows (Batches,
     Re-issuance, Mother, OSS) is still listed: the page opens it, empty if there is nothing in it.
     Survey File Status repeats survey_module.partials._file_status_tabs; change them together. --}}
@php
  // [text/icon, light tint]
  $tcTones = [
      'amber' => ['#b45309', '#fffbeb'], 'green' => ['#15803d', '#f0fdf4'], 'violet' => ['#6d28d9', '#f5f3ff'],
      'red' => ['#b91c1c', '#fef2f2'], 'rose' => ['#be123c', '#fff1f2'], 'indigo' => ['#4338ca', '#eef2ff'],
      'blue' => ['#1d4ed8', '#eff6ff'], 'teal' => ['#0f766e', '#f0fdfa'], 'slate' => ['#475569', '#f1f5f9'],
      'orange' => ['#c2410c', '#fff7ed'], 'pink' => ['#be185d', '#fdf2f8'], 'purple' => ['#7e22ce', '#faf5ff'],
  ];

  // The printed / not printed strip of the RofO and Recommendation pages, for one set of URLs.
  $tcRofo = fn (string $route, array $base, bool $batches = true, bool $reissuance = true) => array_values(array_filter([
      ['Not Printed', 'file-clock', route($route, $base + ['tab' => 'not_printed']), 'amber'],
      ['Printed', 'printer-check', route($route, $base + ['tab' => 'printed']), 'green'],
      $batches ? ['Batches', 'layers', route($route, $base + ['tab' => 'batches']), 'violet'] : null,
      $reissuance ? ['Re-issuance', 'refresh-cw', route($route, $base + ['tab' => 'reissuance']), 'red'] : null,
  ]));
  $tcRecommendation = fn (string $route, string $type) => array_values(array_filter([
      ['Not Printed', 'file-clock', route($route, ['type' => $type, 'tab' => 'not_printed']), 'amber'],
      ['Printed', 'printer-check', route($route, ['type' => $type, 'tab' => 'printed']), 'green'],
      $type === 'OSS' ? null : ['Mother Recommendations', 'file-check-2', route($route, ['type' => $type, 'tab' => 'extant']), 'indigo'],
      $type === 'OSS' ? null : ['OSS Recommendations', 'store', route($route, ['type' => $type, 'tab' => 'oss']), 'rose'],
      $type === 'OSS' ? null : ['Batch Recommendations', 'layers', route($route, ['type' => $type, 'tab' => 'batches']), 'violet'],
  ]));
  $tcGovPrivate = fn (string $route) => [
      ['Public', 'landmark', route($route), 'blue'],
      ['Private', 'user-round', route($route, ['tab' => 'private']), 'teal'],
  ];
  $tcFileNos = ['source' => 'lands-one-stop-shop', 'type' => 'change-of-name'];

  $tabCards = [
      // Lands
      'land-recommendation' => $tcRecommendation('land-recommendations.index', 'ROFO'),
      // Survey Plan Management (Recording 5, 2026-11-16): choose Manual Upload or Digital Plotting first.
      'survey-plan-management' => [
          ['Manual Upload', 'file-up', route('survey-module.survey-plans.index', ['method' => 'manual']), 'blue'],
          ['Digital Plotting', 'map-pinned', route('survey-module.survey-plans.index', ['method' => 'digital']), 'teal'],
      ],
      'oss-recommendation' => $tcRecommendation('land-recommendations.index', 'OSS'),
      'land-rofo' => $tcRofo('land-rofos.index', []),
      // OSS has no Batches or Re-issuance on its cards (user, 2026-11-06).
      'oss-rofo' => $tcRofo('land-rofos.index', ['view' => 'only'], false, false),
      'regrant' => [
          ['Re-grant Register', 'list', route('regrant.index', ['tab' => 'register']), 'blue'],
          ['To Be Re-granted', 'alarm-clock', route('regrant.index', ['tab' => 'due']), 'red'],
      ],
      'oss-generate-filenos' => [
          ['File Commissioning (FC)', 'file-plus-2', route('lands-one-stop-shop.applications.index', $tcFileNos + ['record_type' => 'fc']), 'blue'],
          ['Fetch Existing File Record (FEFR)', 'folder-search-2', route('lands-one-stop-shop.applications.index', $tcFileNos + ['record_type' => 'fefr']), 'orange'],
      ],

      // Cadastral: view only, so no Batches, as on the page.
      'cadastral-rofo' => $tcRofo('land-rofos.index', ['url' => 'cadastral'], false),

      // Cadastral charting lists with the e-Charting map as their other tab (user, 2026-11-24): Final Charting
      // (D&C), 1st Charting (Cadastral Information), 1st / 2nd Charting (Cadastral Report). The map's desk +
      // queue only keep the sidebar entry lit (cadastral_workflow $cadChart).
      ...collect([['ad_drawing', 'final_charting'], ['ad_information', 'first_charting'], ['ad_report', 'charting_first'], ['ad_report', 'charting_second']])
          ->mapWithKeys(fn ($q) => ['cad-chart-' . $q[0] . '-' . $q[1] => [
              ['Files', 'list', route('cadastral-dept.desks.show', ['desk' => $q[0], 'queue' => $q[1]]), 'rose'],
              // Preliminary on 1st Charting, Final on 2nd / Final Charting (Change Request 02122026 items 6-7).
              [\App\Services\Survey\GisAreas::chartingLabel(\App\Services\Survey\GisAreas::CHARTING_QUEUE_STAGES[$q[1]] ?? null) . ' (map)', 'map-pinned', route('survey-module.survey-plans.digital', ['url' => 'cadastral-charting', 'desk' => $q[0], 'queue' => $q[1]]), 'teal'],
          ]])->all(),

      // Cadastral > GIS > Buffer Analysis (2026-12-04, the recording: "When you click on that ... buffer ... it will prompt
      // them"): its files, or the Buffer interface. The Buffer interface is offered here only, not under e-Charting (user, 2026-12-04).
      'cad-gis-buffer' => [
          ['Buffer Analysis (files)', 'list', route('cadastral-dept.desks.show', ['desk' => 'cadastral_gis', 'queue' => 'buffer']), 'rose'],
          ['Buffer', 'radius', route('survey-module.survey-plans.digital', ['url' => 'cadastral', 'mode' => 'buffer']), 'amber'],
      ],

      // Cadastral > Cadastral Information > 1st Charting Check (user, 2026-12-01): two types; "Composite Plan" is
      // the Direct Allocation plan, not a third one.
      'cad-first-charting-check' => [
          ['Direct Allocation (Composite Plan)', 'file-check', route('cadastral-dept.first-charting-check.index', ['type' => 'direct', 'start' => 1]), 'rose'],
          ['Conversion', 'repeat', route('cadastral-dept.first-charting-check.index', ['type' => 'conversion']), 'teal'],
      ],

      // Cadastral > Verification > File Status (user, 2026-11-17), the same as Survey's; repeats
      // cadastral_dept/partials/_file_status_tabs: change them together.
      'cadastral-file-status' => [
          ['Search', 'search', route('cadastral-dept.file-status'), 'pink'],
          ['RofO', 'file-check', route('land-rofos.index', ['url' => 'cadastral']), 'rose'],
          ['CofO', 'award', route('propertycard.cofo', ['url' => 'cadastral']), 'amber'],
          ['Decommissioned', 'archive', route('file-decommissioning.decommissioned', ['url' => 'cadastral']), 'slate'],
          ['Duplicates', 'copy', route('file-search-db.index', ['url' => 'cadastral']), 'violet'],
          ['Title Status', 'badge-check', route('title-status.index') . '?url=cadastral', 'green'],
          ['DCIV', 'folder-kanban', route('dciv-generation.index', ['url' => 'cadastral']), 'blue'],
          ['ST Files', 'building-2', route('st-file-status.index', ['url' => 'cadastral']), 'purple'],
          ['group' => 'Regrant Files', 'items' => [
              ['Regrant Register', 'list', route('regrant.index', ['tab' => 'register', 'url' => 'cadastral']), 'teal'],
              ['To be Regranted', 'alarm-clock', route('regrant.index', ['tab' => 'due', 'url' => 'cadastral']), 'teal'],
          ]],
          ['group' => 'Encumbrance', 'items' => [
              ['Caveat', 'shield-alert', route('caveat.index') . '?url=cadastral', 'orange'],
              ['Mortgage', 'landmark', route('mortgages.index') . '?url=cadastral', 'orange'],
              ['Surrender & Release', 'key-round', route('surrender-release.index', ['url' => 'cadastral']), 'orange'],
              ['Lien', 'lock', null, 'slate'],
          ]],
      ],

      // Survey
      'survey-file-status' => [
          ['Search', 'search', route('survey-module.file-status'), 'pink'],
          ['RofO', 'file-check', route('land-rofos.index', ['url' => 'survey']), 'rose'],
          ['CofO', 'award', route('propertycard.cofo', ['url' => 'survey']), 'amber'],
          ['Decommissioned', 'archive', route('file-decommissioning.decommissioned', ['url' => 'survey']), 'slate'],
          ['Duplicates', 'copy', route('file-search-db.index', ['url' => 'survey']), 'violet'],
          ['Title Status', 'badge-check', route('title-status.index') . '?url=survey', 'green'],
          ['DCIV', 'folder-kanban', route('dciv-generation.index', ['url' => 'survey']), 'blue'],
          ['ST Files', 'building-2', route('st-file-status.index', ['url' => 'survey']), 'purple'],
          ['group' => 'Regrant Files', 'items' => [
              ['Regrant Register', 'list', route('regrant.index', ['tab' => 'register', 'url' => 'survey']), 'teal'],
              ['To be Regranted', 'alarm-clock', route('regrant.index', ['tab' => 'due', 'url' => 'survey']), 'teal'],
          ]],
          ['group' => 'Encumbrance', 'items' => [
              ['Caveat', 'shield-alert', route('caveat.index') . '?url=survey', 'orange'],
              ['Mortgage', 'landmark', route('mortgages.index') . '?url=survey', 'orange'],
              ['Surrender & Release', 'key-round', route('surrender-release.index', ['url' => 'survey']), 'orange'],
              ['Lien', 'lock', null, 'slate'],
          ]],
      ],
      // Plus Survey's Awaiting Approval / Approved tabs (CR item 13, 2026-11-09).
      'survey-recommendation' => array_merge($tcRecommendation('survey-module.lg.land-recommendations.index', 'ROFO'), [
          ['Awaiting Approval', 'clock', route('survey-module.lg.land-recommendations.index', ['type' => 'ROFO', 'tab' => 'awaiting_approval']), 'orange'],
          ['Approved', 'check-circle', route('survey-module.lg.land-recommendations.index', ['type' => 'ROFO', 'tab' => 'approved']), 'green'],
      ]),
      'survey-rofo' => $tcRofo('survey-module.lg.land-rofos.index', []),
      'survey-docware' => [
          ['Files', 'folder', route('filearchive.index', ['url' => 'survey']), 'pink'],
          ['Scanned Map Layouts', 'map', route('filearchive.index', ['url' => 'survey', 'section' => 'layouts']), 'blue'],
      ],
      // MLPP-SG Portal Admin > Registrations: the page's two registration tabs (user, 2026-11-10).
      'mlppsg-registrations' => [
          // Four tabs (user, 2026-11-22): Companies and Surveyors, each Awaiting Approval / Approved.
          ['Companies · Awaiting Approval', 'building-2', route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies']), 'amber'],
          ['Companies · Approved', 'building-2', route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies', 'approval' => 'approved']), 'blue'],
          ['Surveyors · Awaiting Approval', 'user-check', route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors']), 'amber'],
          ['Surveyors · Approved', 'user-check', route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors', 'approval' => 'approved']), 'teal'],
      ],
      'survey-op' => [
          ['Existing', 'archive', route('survey-module.compensation.op', ['tab' => 'existing']), 'slate'],
          ['New', 'file-signature', route('survey-module.compensation.op', ['tab' => 'new']), 'blue'],
      ],
      'survey-trees' => [
          ['Economic Trees', 'tree-pine', route('survey-module.compensation.trees', ['tab' => 'economic']), 'green'],
          ['Cash Crops', 'sprout', route('survey-module.compensation.trees', ['tab' => 'cash']), 'amber'],
      ],
      'survey-complaints' => collect(\App\Models\Survey\SurveyComplaint::CATEGORIES)
          ->map(fn ($label, $key) => [$label, 'message-square-warning', route('survey-module.compensation.complaints', ['tab' => $key]), 'orange'])
          ->values()->all(),
      'survey-surveyors' => $tcGovPrivate('survey-module.records.surveyors.index'),
      'survey-computation-files' => $tcGovPrivate('survey-module.gkn.computation-files'),
      'survey-its' => $tcGovPrivate('survey-module.gkn.its.index'),
      'survey-plot-showing-resettlement' => [
          ['Plot Showing', 'check-check', route('survey-module.compensation.plot-confirmations'), 'pink'],
          ['Ground Check', 'locate-fixed', route('survey-module.compensation.plot-confirmations', ['tab' => 'checks']), 'teal'],
      ],
      'survey-plot-showing' => [
          ['Plot Showing', 'check-check', route('survey-module.gkn.plot-showing'), 'pink'],
          ['Ground Check', 'locate-fixed', route('survey-module.gkn.plot-showing', ['tab' => 'checks']), 'teal'],
      ],
      // Beacon Requests (user, 2026-11-19): the Not issued / Issued tabs.
      'survey-beacon-requests' => [
          ['Not issued', 'clock', route('survey-module.beacon-requests.index', ['from' => 'sgdsg']), 'amber'],
          ['Issued', 'check-circle', route('survey-module.beacon-requests.index', ['from' => 'sgdsg', 'state' => 'issued']), 'green'],
      ],
      'mlppsg-beacon-requests' => [
          ['Not issued', 'clock', route('survey-module.beacon-requests.index'), 'amber'],
          ['Issued', 'check-circle', route('survey-module.beacon-requests.index', ['state' => 'issued']), 'green'],
      ],
      // Beacon Register (user, 2026-11-20): Public or Private first, then Issued or Used. By issue / By beacon number /
      // By group stay as the page's own tabs.
      'survey-beacon-register' => [
          ['step' => 'Public', 'icon' => 'landmark', 'tone' => 'blue', 'items' => [
              ['Issued', 'send', route('survey-module.workflow.beacon-register.index', ['layout' => 'Government', 'state' => 'issued']), 'blue'],
              ['Used', 'check-circle', route('survey-module.workflow.beacon-register.index', ['layout' => 'Government', 'state' => 'used']), 'green'],
          ]],
          ['step' => 'Private', 'icon' => 'user-round', 'tone' => 'teal', 'items' => [
              ['Issued', 'send', route('survey-module.workflow.beacon-register.index', ['layout' => 'Private', 'state' => 'issued']), 'blue'],
              ['Used', 'check-circle', route('survey-module.workflow.beacon-register.index', ['layout' => 'Private', 'state' => 'used']), 'green'],
          ]],
      ],
      // Coordinate Register (user, 2026-11-20): as the Beacon Register, Public or Private, then Issued or Used.
      // All coordinates keeps the I to S, control point and LPKN points reachable.
      'survey-coordinate-register' => [
          ['step' => 'Public', 'icon' => 'landmark', 'tone' => 'blue', 'items' => [
              ['Issued', 'send', route('survey-module.workflow.coordinate-register.index', ['layout' => 'Government', 'state' => 'issued']), 'blue'],
              ['Used', 'check-circle', route('survey-module.workflow.coordinate-register.index', ['layout' => 'Government', 'state' => 'used']), 'green'],
          ]],
          ['step' => 'Private', 'icon' => 'user-round', 'tone' => 'teal', 'items' => [
              ['Issued', 'send', route('survey-module.workflow.coordinate-register.index', ['layout' => 'Private', 'state' => 'issued']), 'blue'],
              ['Used', 'check-circle', route('survey-module.workflow.coordinate-register.index', ['layout' => 'Private', 'state' => 'used']), 'green'],
          ]],
          ['All coordinates', 'map-pin', route('survey-module.workflow.coordinate-register.index'), 'slate'],
      ],
      'survey-production-unit' => [
          ['Queue', 'list', route('survey-module.sdi.production', ['tab' => 'queue']), 'amber'],
          ['Produced', 'check-circle', route('survey-module.sdi.production', ['tab' => 'produced']), 'green'],
          ['Rejected', 'x-circle', route('survey-module.sdi.production', ['tab' => 'rejected']), 'red'],
          // The former Geo-informatics > Tools, now the Map Tools tab (user, 2026-11-19: missing from this card).
          ['Map Tools', 'wrench', route('survey-module.sdi.production', ['tab' => 'map']), 'pink'],
          ['MDAs', 'building-2', route('survey-module.sdi.registry'), 'blue'],
          ['Map Types', 'layers', route('survey-module.sdi.registry', ['tab' => 'types']), 'violet'],
      ],

      // System Admin
      'users' => [
          ['MDC - Mass Data Capture', 'users', route('users.index', ['tab' => 'mdc']), 'blue'],
          ['MLPP - Ministry of Land and Physical Planning', 'landmark', route('users.index', ['tab' => 'mlpp']), 'green'],
      ],
  ];

  // Match the create permission and destination of the page's New Recommendation button.
  if (auth()->check() && auth()->user()->canDo('Letter of Grant (RofO)', 'create')) {
      $tabCards['land-recommendation'][] = [
          'New Recommendation',
          'plus-circle',
          route('land-recommendations.create'),
          'green',
      ];
      // Survey's own copy of the page and its button (user, 2026-11-09).
      $tabCards['survey-recommendation'][] = [
          'New Recommendation',
          'plus-circle',
          route('survey-module.lg.land-recommendations.create'),
          'green',
      ];
  }

  $tcStyle = function (string $tone) use ($tcTones) {
      [$c, $bg] = $tcTones[$tone] ?? $tcTones['slate'];

      return '--c:' . $c . ';--bg:' . $bg;
  };
@endphp
<style>
  .tab-card { width: min(36rem, calc(100vw - 2rem)); max-height: calc(100vh - 3rem); margin: auto; padding: 1.25rem; border: 0; border-radius: 1rem; background: #fff; color: #0f172a; box-shadow: 0 25px 50px -12px rgba(0,0,0,.35); overflow-y: auto; }
  .tab-card::backdrop { background: rgba(15,23,42,.5); }
  .tab-card__head { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; margin-bottom: 1rem; }
  .tab-card__title { margin: 0; font-size: 1.05rem; font-weight: 700; line-height: 1.3; }
  .tab-card__hint { margin: .15rem 0 0; font-size: .8rem; color: #64748b; }
  .tab-card__close { flex-shrink: 0; display: inline-flex; padding: .3rem; border: 0; border-radius: .375rem; background: none; color: #64748b; cursor: pointer; }
  .tab-card__close:hover { background: #f1f5f9; color: #0f172a; }
  .tab-card__close svg { width: 18px; height: 18px; }
  .tab-card__grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(13rem, 100%), 1fr)); gap: .5rem; }
  .tab-card__grid[hidden] { display: none; }
  .tab-card__group { grid-column: 1 / -1; margin-top: .5rem; font-size: .7rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #64748b; }
  .tab-card__opt { display: flex; align-items: center; gap: .6rem; min-height: 3rem; padding: .6rem .75rem; border: 1px solid #e2e8f0; border-radius: .625rem; background: #fff; color: var(--c, #475569); font-size: .85rem; font-weight: 600; line-height: 1.25; text-decoration: none; transition: background .12s, border-color .12s; }
  .tab-card__opt:hover { background: var(--bg, #f1f5f9); border-color: var(--c, #475569); color: var(--c, #475569); }
  .tab-card__opt:focus-visible, .tab-card__close:focus-visible { outline: 2px solid var(--c, #2563eb); outline-offset: 1px; }
  .tab-card__opt svg { width: 18px; height: 18px; flex-shrink: 0; }
  button.tab-card__opt { width: 100%; text-align: left; cursor: pointer; font-family: inherit; }
  .tab-card__back { grid-column: 1 / -1; justify-self: start; display: inline-flex; align-items: center; gap: .35rem; margin-top: .25rem; padding: .35rem .6rem; border: 0; border-radius: .375rem; background: none; color: #64748b; font-size: .8rem; font-weight: 600; cursor: pointer; }
  .tab-card__back:hover { background: #f1f5f9; color: #0f172a; }
  .tab-card__back svg { width: 16px; height: 16px; }
  .tab-card__opt.is-disabled { background: #f8fafc; border-color: #e2e8f0; color: #94a3b8; cursor: default; }
</style>
<dialog id="sidebarTabCard" class="tab-card" aria-labelledby="sidebarTabCardTitle">
  <div class="tab-card__head">
    <div>
      <h2 class="tab-card__title" id="sidebarTabCardTitle"></h2>
      <p class="tab-card__hint" id="sidebarTabCardHint">Choose where to go</p>
    </div>
    <button type="button" class="tab-card__close" data-tab-card-close aria-label="Close">
      <i data-lucide="x"></i>
    </button>
  </div>
  @foreach ($tabCards as $cardKey => $cardOptions)
    <div class="tab-card__grid" data-tab-card-panel="{{ $cardKey }}" hidden>
      @foreach ($cardOptions as $option)
        @if (isset($option['step']))
          {{-- A two-step card (Beacon Register, user 2026-11-20): this choice opens its own options. --}}
          <button type="button" class="tab-card__opt" style="{{ $tcStyle($option['tone']) }}" data-tab-card-step="{{ $cardKey }}::{{ $loop->index }}" data-step-label="{{ $option['step'] }}">
            <i data-lucide="{{ $option['icon'] }}"></i><span>{{ $option['step'] }}</span>
          </button>
          @continue
        @endif
        @foreach (isset($option['group']) ? $option['items'] : [$option] as [$optLabel, $optIcon, $optHref, $optTone])
          @if (isset($option['group']) && $loop->first)
            <div class="tab-card__group">{{ $option['group'] }}</div>
          @endif
          @if ($optHref)
            <a href="{{ $optHref }}" class="tab-card__opt" style="{{ $tcStyle($optTone) }}">
              <i data-lucide="{{ $optIcon }}"></i><span>{{ $optLabel }}</span>
            </a>
          @else
            <span class="tab-card__opt is-disabled" aria-disabled="true" title="No page yet">
              <i data-lucide="{{ $optIcon }}"></i><span>{{ $optLabel }}</span>
            </span>
          @endif
        @endforeach
      @endforeach
    </div>
    @foreach ($cardOptions as $option)
      @if (isset($option['step']))
        <div class="tab-card__grid" data-tab-card-panel="{{ $cardKey }}::{{ $loop->index }}" hidden>
          @foreach ($option['items'] as [$optLabel, $optIcon, $optHref, $optTone])
            <a href="{{ $optHref }}" class="tab-card__opt" style="{{ $tcStyle($optTone) }}">
              <i data-lucide="{{ $optIcon }}"></i><span>{{ $optLabel }}</span>
            </a>
          @endforeach
          <button type="button" class="tab-card__back" data-tab-card-back="{{ $cardKey }}"><i data-lucide="arrow-left"></i> Back</button>
        </div>
      @endif
    @endforeach
  @endforeach
</dialog>
<script>
  (function () {
    var card = document.getElementById('sidebarTabCard');
    if (!card || typeof card.showModal !== 'function') return;
    var title = document.getElementById('sidebarTabCardTitle');
    var hint = document.getElementById('sidebarTabCardHint');
    function showPanel(panel, hintText) {
      card.querySelectorAll('[data-tab-card-panel]').forEach(function (p) { p.hidden = p !== panel; });
      hint.textContent = hintText || 'Choose where to go';
      var first = panel.querySelector('a, button');
      if (first) first.focus();
    }

    // Capture phase: the sidebar's own click handlers must not move the active highlight
    // to a link the user may still cancel out of.
    document.addEventListener('click', function (e) {
      var link = e.target.closest ? e.target.closest('a[data-tab-card]') : null;
      if (!link || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
      var panel = card.querySelector('[data-tab-card-panel="' + link.getAttribute('data-tab-card') + '"]');
      if (!panel) return;

      e.preventDefault();
      e.stopPropagation();
      var label = link.querySelector('span');
      title.textContent = label ? label.textContent.trim() : '';
      card.showModal();
      showPanel(panel);
    }, true);

    card.addEventListener('click', function (e) {
      // The dialog itself is only the target for a click on its backdrop.
      if (e.target === card || e.target.closest('[data-tab-card-close]')) { card.close(); return; }
      // Two-step cards: the first choice opens its own options; Back returns to the first list.
      var step = e.target.closest('[data-tab-card-step]');
      if (step) {
        var sub = card.querySelector('[data-tab-card-panel="' + step.getAttribute('data-tab-card-step') + '"]');
        if (sub) showPanel(sub, step.getAttribute('data-step-label') + ': Issued or Used?');
        return;
      }
      var back = e.target.closest('[data-tab-card-back]');
      if (back) {
        var top = card.querySelector('[data-tab-card-panel="' + back.getAttribute('data-tab-card-back') + '"]');
        if (top) showPanel(top);
      }
    });
  })();
</script>
