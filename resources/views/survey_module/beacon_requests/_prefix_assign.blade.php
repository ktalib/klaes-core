{{-- Manual Assign Beacon Prefix (user, 2026-12-02), shared by Configurable Entries > Survey (the tool) and the Companies
     row menu on MLPP-SG Registrations. As Land FC's "Use a missing serial number": the officer ticks "Use a missing
     prefix" and picks one of the single letters nobody holds (F, J, L ...), or types a prefix; either is checked for
     duplicates in the background before Assign. Self-contained (no Alpine needed). Opened by
     window.svPrefixAssign({ id, name, letters }) from a row, or with no company from the tool, where it is picked.
     $paCompanies: approved companies (id, name, beacon_letters) for the tool's picker, or null. --}}
@php
  $paMissing = app(\App\Services\Survey\SurveyCompanyRegistry::class)->missingLetters();
  $paCompanies = $paCompanies ?? null;
@endphp
<div id="svPa" class="svpa-ovl" hidden role="dialog" aria-modal="true" aria-labelledby="svPaTitle">
  <style>
    .svpa-ovl { position: fixed; inset: 0; z-index: 3000; background: rgba(15,23,42,.45); display: flex; align-items: center; justify-content: center; padding: 16px; }
    .svpa-ovl[hidden], .svpa-b [hidden] { display: none !important; }
    .svpa-dlg { background: #fff; border-radius: 14px; width: 100%; max-width: 480px; box-shadow: 0 20px 50px rgba(0,0,0,.25); overflow: hidden; }
    .svpa-h { display: flex; align-items: center; gap: 10px; padding: 14px 18px; background: linear-gradient(135deg, #b91c1c, #ef4444); color: #fff; font-weight: 800; }
    .svpa-h button { margin-left: auto; background: none; border: 0; color: #fff; font-size: 22px; line-height: 1; cursor: pointer; }
    .svpa-b { padding: 16px 18px; display: grid; gap: 12px; font-size: 14px; color: #374151; }
    .svpa-b label.f { display: grid; gap: 4px; font-size: 13px; font-weight: 600; }
    .svpa-b select, .svpa-b input[type=text], .svpa-b textarea { width: 100%; padding: 8px 10px; border: 1.5px solid #d1d5db; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
    .svpa-b input[data-pa-type] { text-transform: uppercase; font-family: ui-monospace, Consolas, monospace; font-weight: 700; letter-spacing: .08em; }
    .svpa-cur { padding: 8px 10px; border-radius: 8px; background: #f8fafc; border: 1px solid #e2e8f0; font-size: 13px; }
    .svpa-cur b { font-family: ui-monospace, Consolas, monospace; }
    .svpa-miss { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 700; color: #b45309; cursor: pointer; }
    .svpa-chk { font-size: 12.5px; min-height: 18px; }
    .svpa-chk.ok { color: #047857; } .svpa-chk.bad { color: #b91c1c; } .svpa-chk.wait { color: #64748b; }
    .svpa-note { font-size: 12px; color: #64748b; margin: 0; }
    .svpa-f { display: flex; justify-content: flex-end; gap: 8px; padding: 12px 18px; border-top: 1px solid #e5e7eb; background: #f9fafb; }
    .svpa-f button { padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 14px; cursor: pointer; border: 1px solid #d1d5db; background: #fff; color: #374151; }
    .svpa-f button.ok { background: #b91c1c; border-color: #b91c1c; color: #fff; }
    .svpa-f button.ok:disabled { opacity: .5; cursor: not-allowed; }
  </style>
  <form method="POST" class="svpa-dlg" id="svPaForm" data-action="{{ route('survey-module.beacon-requests.companies.prefix', ['company' => '__ID__']) }}">
    @csrf
    <div class="svpa-h"><i class="fas fa-map-pin"></i> <span id="svPaTitle">Manual Assign Beacon Prefix</span><button type="button" data-pa-x aria-label="Close">&times;</button></div>
    <div class="svpa-b">
      @if ($paCompanies !== null)
        <label class="f" data-pa-pickrow>Company <span style="font-weight:400;color:#6b7280;">(approved companies)</span>
          <select data-pa-company>
            <option value="">— Select company —</option>
            @foreach ($paCompanies as $c)
              <option value="{{ $c->id }}" data-name="{{ $c->name }}" data-letters="{{ $c->beacon_letters }}">{{ $c->name }}{{ $c->beacon_letters ? ' · ' . $c->beacon_letters : '' }}</option>
            @endforeach
          </select>
        </label>
      @endif
      <div class="svpa-cur" data-pa-cur hidden></div>
      <label class="svpa-miss"><input type="checkbox" data-pa-usemiss @disabled(! $paMissing)> <i class="fas fa-rotate-left"></i> Use a missing prefix
        <span style="font-weight:400;color:#6b7280;">({{ $paMissing ? count($paMissing) . ' free: ' . implode(', ', $paMissing) : 'none free' }})</span></label>
      <label class="f" data-pa-missrow hidden>Missing prefix
        <select data-pa-miss>
          <option value="">— Select a missing prefix —</option>
          @foreach ($paMissing as $l)<option value="{{ $l }}">{{ $l }}</option>@endforeach
        </select>
      </label>
      <label class="f" data-pa-typerow>Prefix <span style="font-weight:400;color:#6b7280;">(one to three letters)</span>
        <input type="text" data-pa-type maxlength="3" autocomplete="off" placeholder="e.g. F">
      </label>
      <input type="hidden" name="letters" value="">
      <div class="svpa-chk" data-pa-chk></div>
      <label class="f">Reason <span style="font-weight:400;color:#6b7280;">(optional, kept in the audit log)</span>
        <textarea name="reason" rows="2" maxlength="500" placeholder="e.g. Reassigned from AA to a missing single letter"></textarea>
      </label>
      <p class="svpa-note">Beacons already issued under the old prefix keep their numbers. New beacons for the company start at the next free number under the new prefix.</p>
    </div>
    <div class="svpa-f"><button type="button" data-pa-cancel>Cancel</button><button type="submit" class="ok" data-pa-ok disabled><i class="fas fa-check"></i> Assign</button></div>
  </form>
</div>
<script>
(function () {
  var ovl = document.getElementById('svPa'), form = document.getElementById('svPaForm');
  if (!ovl || ovl.dataset.ready) return; ovl.dataset.ready = '1';
  var q = function (s) { return form.querySelector(s); };
  var checkUrl = @json(route('survey-module.beacon-requests.companies.prefix-check'));
  var pick = q('[data-pa-company]'), cur = q('[data-pa-cur]'), useMiss = q('[data-pa-usemiss]'), missRow = q('[data-pa-missrow]'), miss = q('[data-pa-miss]');
  var typeRow = q('[data-pa-typerow]'), typed = q('[data-pa-type]'), hidden = q('[name=letters]'), chk = q('[data-pa-chk]'), ok = q('[data-pa-ok]');
  var company = null, seq = 0, timer = null;
  var say = function (t, cls) { chk.textContent = t || ''; chk.className = 'svpa-chk' + (cls ? ' ' + cls : ''); };
  var setCompany = function (c) {
    company = c && c.id ? c : null;
    form.action = company ? form.dataset.action.replace('__ID__', company.id) : '';
    cur.hidden = !company;
    if (company) cur.innerHTML = '<span></span> · current prefix <b></b>';
    if (company) { cur.querySelector('span').textContent = company.name; cur.querySelector('b').textContent = company.letters || 'none'; }
    run();
  };
  var value = function () { return (useMiss.checked ? miss.value : typed.value).toUpperCase().replace(/[^A-Z]/g, ''); };
  // The duplicate check, in the background, as the prefix is picked or typed.
  var run = function () {
    var v = value(); hidden.value = v; ok.disabled = true; clearTimeout(timer);
    if (!company) { say(pick ? 'Select the company first.' : '', 'wait'); return; }
    if (!v) { say('', ''); return; }
    if (company.letters && v === company.letters.toUpperCase()) { say(v + ' is already this company\'s prefix.', 'bad'); return; }
    var n = ++seq; say('Checking ' + v + '…', 'wait');
    timer = setTimeout(function () {
      fetch(checkUrl + '?letters=' + encodeURIComponent(v) + '&company=' + encodeURIComponent(company.id), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (n !== seq) return; say(j.message, j.free ? 'ok' : 'bad'); ok.disabled = !j.free; })
        .catch(function () { if (n === seq) say('The check could not be made. Try again.', 'bad'); });
    }, 250);
  };
  var open = function (c) {
    form.reset(); useMiss.checked = false; missRow.hidden = true; typeRow.hidden = false; say('', '');
    if (pick) { pick.closest('[data-pa-pickrow]').hidden = !!(c && c.id); pick.value = c && c.id ? String(c.id) : ''; }
    setCompany(c && c.id ? c : null);
    ovl.hidden = false;
    (c && c.id ? (useMiss.disabled ? typed : useMiss) : (pick || typed)).focus();
  };
  var close = function () { ovl.hidden = true; };
  window.svPrefixAssign = open;
  if (pick) pick.addEventListener('change', function () {
    var o = pick.selectedOptions[0];
    setCompany(pick.value ? { id: pick.value, name: o.dataset.name, letters: o.dataset.letters } : null);
  });
  useMiss.addEventListener('change', function () { missRow.hidden = !useMiss.checked; typeRow.hidden = useMiss.checked; run(); });
  miss.addEventListener('change', run);
  typed.addEventListener('input', function () { typed.value = typed.value.toUpperCase().replace(/[^A-Z]/g, ''); run(); });
  form.addEventListener('submit', function (e) { if (ok.disabled || !company) { e.preventDefault(); return; } hidden.value = value(); ok.disabled = true; });
  q('[data-pa-x]').onclick = close; q('[data-pa-cancel]').onclick = close;
  ovl.addEventListener('click', function (e) { if (e.target === ovl) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !ovl.hidden) close(); });
})();
</script>
