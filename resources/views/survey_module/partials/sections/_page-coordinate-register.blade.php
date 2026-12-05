@php
    use App\Http\Controllers\Survey\CoordinateRegisterController as CR;

    $inputStyle = 'padding:8px 14px;border:1.5px solid var(--gray-300);border-radius:var(--radius-sm);font-family:var(--font);font-size:14px;background:#fff;';
    $colours = ['its' => 'pink', 'private' => 'yellow', 'beacon' => 'blue', 'control' => 'purple', 'lpkn' => 'green'];
    $chip = fn ($label, $c) => '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-' . $c . '-100 text-' . $c . '-800">' . e($label) . '</span>';
@endphp

@include('survey_module.partials._flash')

<div class="page-header">
    <div></div>
    @include('survey_module.partials._records_export', ['endpoint' => route('survey-module.workflow.coordinate-register.export'), 'title' => 'Coordinate Register', 'dateLabel' => 'Date Recorded'])
</div>

<div class="kpi-grid">
    @foreach (CR::SOURCES as $k => $label)
        <a class="kpi-card" href="{{ route('survey-module.workflow.coordinate-register.index', ['source' => $k]) }}" style="text-decoration:none;color:inherit;">
            <div class="kpi-label">{{ $label }}</div>
            <div class="kpi-value">{{ number_format((int) ($counts[$k] ?? 0)) }}</div>
        </a>
    @endforeach
</div>

{{-- Beacons: Public / Private, then Issued (Pending) / Used, as on the sidebar card (user, 2026-11-20). Either one
     shows beacons only; "All" on both shows every source. --}}
@php
    $crKeep = fn (array $drop, array $add) => route('survey-module.workflow.coordinate-register.index', \Illuminate\Support\Arr::except(request()->query(), array_merge($drop, ['page'])) + $add);
@endphp
<div class="cr-pills" role="tablist" aria-label="Beacon type">
    @foreach (['' => 'All'] + CR::LAYOUTS as $k => $label)
        <a href="{{ $crKeep(['layout'], $k !== '' ? ['layout' => $k] : []) }}" class="{{ (string) request('layout') === (string) $k ? 'on' : '' }}">{{ $label }}</a>
    @endforeach
    <span class="cr-pills-gap"></span>
    @foreach (['' => 'All'] + CR::STATES as $k => $label)
        <a href="{{ $crKeep(['state'], $k !== '' ? ['state' => $k] : []) }}" class="{{ (string) request('state') === (string) $k ? 'on' : '' }}">{{ $label }}</a>
    @endforeach
</div>
<style>
    .cr-pills { display:flex; gap:6px; flex-wrap:wrap; align-items:center; margin:4px 0 12px; }
    .cr-pills a { padding:5px 14px; border:1px solid #cbd5e1; border-radius:999px; font-size:13px; font-weight:600; color:#475569; text-decoration:none; background:#fff; }
    .cr-pills a:hover { border-color:var(--primary,#1d4ed8); color:var(--primary,#1d4ed8); }
    .cr-pills a.on { background:var(--primary,#1d4ed8); border-color:var(--primary,#1d4ed8); color:#fff; }
    .cr-pills-gap { width:1px; height:22px; background:#cbd5e1; margin:0 6px; }
</style>

<form method="GET" class="table-toolbar">
    @foreach (['layout', 'state'] as $keepKey)
        @if (request($keepKey))<input type="hidden" name="{{ $keepKey }}" value="{{ request($keepKey) }}">@endif
    @endforeach
    <div class="left" style="flex-wrap:wrap;">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="Search point, file no., reference…" style="{{ $inputStyle }}width:260px;" />
        <select name="source" style="{{ $inputStyle }}">
            <option value="">All Sources</option>
            @foreach (CR::SOURCES as $k => $label)
                <option value="{{ $k }}" @selected(request('source') === $k)>{{ $label }}</option>
            @endforeach
        </select>
        <button class="btn btn-secondary" type="submit"><i class="fas fa-filter"></i> Filter</button>
        @if (request()->hasAny(['q', 'source']))
            <a class="btn btn-outline btn-sm" href="{{ route('survey-module.workflow.coordinate-register.index', request()->only(['layout', 'state'])) }}">Clear</a>
        @endif
    </div>
</form>

<div class="table-wrapper">
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>S/N</th>
                    <th>Source</th>
                    <th>Point</th>
                    <th style="text-align:right;">Easting (X)</th>
                    <th style="text-align:right;">Northing (Y)</th>
                    <th style="text-align:right;">Z (Height)</th>
                    <th>File No.</th>
                    <th>Reference</th>
                    <th>Recorded</th>
                    <th></th>
                </tr>
            </thead>
            {{-- As the Beacon Register's groups (user, 2026-11-20): one summary row per letter group, numbered 1, 2, 3.
                 Opening it fetches its points 50 at a time (groupRows), numbered under it (6.1, 6.2), with Show more. --}}
            <tbody id="coordinateRegisterRows" data-rows-url="{{ route('survey-module.workflow.coordinate-register.group-rows', request()->only(['q', 'source', 'layout', 'state'])) }}" data-open-all="{{ request()->filled('q') ? '1' : '' }}">
                @forelse ($groups as $g)
                    @php $source = request('source') ?: (request()->hasAny(['layout', 'state']) ? 'beacon' : null); @endphp
                    <tr class="cr-group" data-group="{{ $g->group_letter }}" data-sn="{{ $loop->iteration }}" tabindex="0" aria-expanded="false"
                        onclick="crGroupToggle(this, event)" onkeydown="if (event.target === this && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); crGroupToggle(this); }">
                        <td style="white-space:nowrap;"><i class="fas fa-chevron-right cr-group-icon"></i>{{ $loop->iteration }}</td>
                        <td>{!! isset(CR::SOURCES[$source]) ? $chip(CR::SOURCES[$source], $colours[$source] ?? 'gray') : '—' !!}</td>
                        <td style="white-space:nowrap;">
                            <strong>{{ $g->group_letter === '#' ? 'Other' : 'Group ' . $g->group_letter }}</strong>
                            <span class="cr-group-sub">{{ $g->lowest === $g->highest ? $g->lowest : $g->lowest . ' to ' . $g->highest }}</span>
                        </td>
                        <td colspan="7" style="color:var(--gray-500);font-size:13px;">{{ number_format((int) $g->points) }} {{ (int) $g->points === 1 ? 'point' : 'points' }} · click to open</td>
                    </tr>
                @empty
                    <tr><td colspan="10" style="text-align:center;padding:28px;color:var(--gray-500);">
                        {{ request()->hasAny(['q', 'source', 'layout', 'state']) ? 'No coordinates match this search.' : 'No coordinates recorded yet.' }}
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="table-footer">
        <span>{{ $groups->count() }} {{ $groups->count() === 1 ? 'group' : 'groups' }} · {{ number_format((int) $groups->sum('points')) }} points · read-only; edit them where they were recorded</span>
    </div>
</div>

<style>
    tr.cr-group { cursor:pointer; }
    tr.cr-group:hover td { background:var(--gray-100,#f3f4f6); }
    tr.cr-group[aria-expanded="true"] td { background:#eef2ff; }
    tr.cr-group:focus-visible { outline:2px solid var(--primary,#2563eb); outline-offset:-2px; }
    .cr-group-icon { width:14px;font-size:11px;color:var(--gray-500,#6b7280);margin-right:6px;transition:transform .15s; }
    tr.cr-group[aria-expanded="true"] .cr-group-icon { transform:rotate(90deg); }
    .cr-group-sub { display:block;font-size:12px;color:var(--gray-500,#6b7280); }
    #coordinateRegisterRows tr[data-cr-group] td:first-child { padding-left:34px;color:var(--gray-500,#6b7280); }
    #coordinateRegisterRows tr.cr-more td { text-align:center; }
</style>
<script>
    // As the Beacon Register's By issue groups: a group opens in place, its points fetched 50 at a time.
    // What is open is remembered for this tab, and a search opens every group it found.
    var CR_OPEN = 'crOpenGroups';
    function crOpenRead() { try { return JSON.parse(sessionStorage.getItem(CR_OPEN)) || []; } catch (e) { return []; } }
    function crOpenSave(group, on) {
        var list = crOpenRead().filter(function (g) { return g !== group; });
        if (on) list.push(group);
        try { sessionStorage.setItem(CR_OPEN, JSON.stringify(list)); } catch (e) {}
    }
    function crGroupRows(tr) {
        return Array.prototype.filter.call(document.querySelectorAll('#coordinateRegisterRows tr[data-cr-group]'), function (r) { return r.dataset.crGroup === tr.dataset.group; });
    }
    function crGroupNote(tr, text) {
        var row = document.createElement('tr'), cell = document.createElement('td');
        row.className = 'cr-more'; row.dataset.crGroup = tr.dataset.group;
        cell.colSpan = 10; cell.textContent = text; row.appendChild(cell);
        return row;
    }
    function crGroupFetch(tr, url, after) {
        var icon = tr.querySelector('.cr-group-icon');
        icon.className = 'fas fa-spinner fa-spin cr-group-icon';
        return fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (d) {
                if (tr.getAttribute('aria-expanded') !== 'true') return;   // closed while it was loading
                var holder = document.createElement('tbody'), last = after;
                holder.innerHTML = d.html;
                Array.prototype.slice.call(holder.children).forEach(function (row) {
                    row.dataset.crGroup = tr.dataset.group;
                    last.after(row); last = row;
                });
                if (d.next) {
                    var more = crGroupNote(tr, ''), btn = document.createElement('button');
                    btn.type = 'button'; btn.className = 'btn btn-outline btn-sm';
                    btn.textContent = 'Show more (' + d.shown.toLocaleString() + ' of ' + d.total.toLocaleString() + ')';
                    btn.addEventListener('click', function () {
                        btn.disabled = true;
                        crGroupFetch(tr, d.next, more.previousElementSibling).then(function () { more.remove(); });
                    });
                    more.firstChild.appendChild(btn);
                    last.after(more);
                }
                if (window.lucide && lucide.createIcons) lucide.createIcons();
            })
            .catch(function () {
                if (tr.getAttribute('aria-expanded') === 'true') after.after(crGroupNote(tr, 'This group could not be loaded. Close it and try again.'));
            })
            .finally(function () { icon.className = 'fas fa-chevron-right cr-group-icon'; });
    }
    function crGroupToggle(tr, e) {
        if (e && e.target.closest('a, button, [x-data]')) return;
        var open = tr.getAttribute('aria-expanded') !== 'true';
        tr.setAttribute('aria-expanded', open ? 'true' : 'false');
        crOpenSave(tr.dataset.group, open);
        crGroupRows(tr).forEach(function (r) { r.remove(); });
        if (!open) return;
        var url = new URL(document.getElementById('coordinateRegisterRows').dataset.rowsUrl, location.href);
        url.searchParams.set('group', tr.dataset.group);
        url.searchParams.set('sn', tr.dataset.sn);
        crGroupFetch(tr, url.toString(), tr);
    }
    document.addEventListener('DOMContentLoaded', function () {
        var body = document.getElementById('coordinateRegisterRows');
        if (!body) return;
        var remembered = crOpenRead(), all = body.dataset.openAll === '1';
        body.querySelectorAll('tr.cr-group').forEach(function (tr) {
            if (all || remembered.indexOf(tr.dataset.group) !== -1) crGroupToggle(tr);
        });
    });
</script>
