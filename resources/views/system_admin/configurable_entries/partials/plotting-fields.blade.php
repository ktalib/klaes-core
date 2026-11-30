{{-- Plotting Layer Fields (user, 2026-11-27): the default fields of every plotting layer's Points, Lines and Polygon,
     saved by SystemAdmin\SurveySettingsController::savePlottingFields and read by App\Services\Survey\PlottingFieldDefaults.
     Fixed fields are filled in from the plotting: only their alias, length and default value change here.
     Extra default fields are added, changed or switched off here. All of them are locked on the plotting layers. --}}
@php
    // Plotting | e-Charting (Kunle, 2026-11-28): each kind has its own default fields; the keys lead each part.
    // Charting layer (Physical Planning) (2026-11-29): one polygon layer; Area / Perimeter filled by KLAES.
    // Building layer (KADCA) (2026-11-29): one polygon layer too; PlotID, Footprint Area and the site plan filled by KLAES.
    $pfKind = ($plottingKinds ?? false) && request('kind') === 'charting' ? 'charting'
        : (($planningInstalled ?? false) && in_array(request('kind'), ['planning', 'building'], true) ? request('kind') : 'plotting');
    $pfRows = $pfKind === 'charting' ? ($chartingFields ?? []) : ($pfKind === 'planning' ? ($planningFields ?? []) : ($pfKind === 'building' ? ($buildingFields ?? []) : $plottingFields));
    $pfOne = in_array($pfKind, ['planning', 'building'], true);
    $pfName = $pfKind === 'building' ? 'Building layer (KADCA)' : 'Charting layer (Physical Planning / KAMMA)';
    $pfKeys = ($plottingKeys ?? [])[$pfKind] ?? [];
    $parts = $pfOne ? ['polygon' => ['title' => $pfKind === 'building' ? 'Building' : 'Plot', 'sub' => $pfKind === 'building' ? 'The building outline drawn' : 'The polygon drawn', 'icon' => 'square-dashed', 'tone' => 'yellow']] : [
        // e-Charting's Plan table (2026-11-29): a table, no shapes; Name and Sheet are fixed.
        ...($pfKind === 'charting' ? ['plan' => ['title' => 'Sheet', 'sub' => 'The sheet table (no shapes)', 'icon' => 'book-open', 'tone' => 'orange']] : []),
        'points' => ['title' => 'Points', 'sub' => 'Each beacon', 'icon' => 'map-pin', 'tone' => 'blue'],
        'lines' => ['title' => 'Lines', 'sub' => 'Each line between beacons', 'icon' => 'spline', 'tone' => 'green'],
        'polygon' => ['title' => 'Polygon', 'sub' => 'The plot', 'icon' => 'square-dashed', 'tone' => 'yellow'],
    ];
@endphp

@unless($plottingInstalled)
    <div class="iw-card" style="padding:18px 22px">The plotting layer fields table has not been created yet.</div>
@else
@if($plottingKinds ?? false)
<div class="flex gap-2" style="margin-bottom:12px">
    <a href="{{ route('configurable-entries.index', ['tab' => 'plotting-fields', 'kind' => 'plotting']) }}" class="iw-btn iw-btn-sm {{ $pfKind === 'plotting' ? 'iw-btn-primary' : '' }}"><i data-lucide="layers" class="h-4 w-4"></i> Plotting layer</a>
    <a href="{{ route('configurable-entries.index', ['tab' => 'plotting-fields', 'kind' => 'charting']) }}" class="iw-btn iw-btn-sm {{ $pfKind === 'charting' ? 'iw-btn-primary' : '' }}"><i data-lucide="map" class="h-4 w-4"></i> e-Charting layer</a>
    @if($planningInstalled ?? false)
    <a href="{{ route('configurable-entries.index', ['tab' => 'plotting-fields', 'kind' => 'planning']) }}" class="iw-btn iw-btn-sm {{ $pfKind === 'planning' ? 'iw-btn-primary' : '' }}"><i data-lucide="ruler" class="h-4 w-4"></i> Charting layer (Physical Planning / KAMMA)</a>
    <a href="{{ route('configurable-entries.index', ['tab' => 'plotting-fields', 'kind' => 'building']) }}" class="iw-btn iw-btn-sm {{ $pfKind === 'building' ? 'iw-btn-primary' : '' }}"><i data-lucide="building-2" class="h-4 w-4"></i> Building layer (KADCA)</a>
    @endif
</div>
@endif
@if($pfKind === 'building')
<div class="iw-card" style="padding:14px 20px;margin-bottom:16px">
    <div class="iw-card-sub" style="line-height:1.6">
        <b>Building layer (KADCA)</b>: building outlines drawn inside the plots of the general plotting (or e-Charting) layer, over the building site plan placed on the map.
        <b>PlotID</b> (the plot the outline sits in), <b>Footprint Area</b> and the <b>site plan</b> (picture and corners) are filled by KLAES and never typed: only their alias changes here.
        An outline outside every plot, or across a plot boundary, is refused. The other fields are the form; add, change or switch them off here.
    </div>
</div>
@elseif($pfKind === 'planning')
<div class="iw-card" style="padding:14px 20px;margin-bottom:16px">
    <div class="iw-card-sub" style="line-height:1.6">
        <b>Charting layer (Physical Planning / KAMMA)</b>: a polygon layer the person names. The plot's sides and area show on the map, and these fields open as soon as the polygon is finished.
        <b>Area</b> and <b>Perimeter</b> are filled by KLAES from the shape and never typed: only their alias changes here. The other fields are the form; add, change or switch them off here.
        A change reaches every Charting layer (Physical Planning) at once; switching a field off or changing its data type applies to new layers only.
    </div>
</div>
@else
<div class="iw-card" style="padding:14px 20px;margin-bottom:16px">
    <div class="iw-card-sub" style="line-height:1.6">
        @if($pfKind === 'charting')
            <b>e-Charting layer</b> (KLAES staff only): the plot is drawn and KLAES puts a point on each corner and makes the lines. The Plot carries its <b>SheetID</b> (UTM / Intelligent Sheet).<br>
        @endif
        <i data-lucide="key-round" class="h-3 w-3" style="display:inline"></i> <b>Keys</b> (PlotID, LineID, PointID, Sequence, FromPointID, ToPointID{{ $pfKind === 'charting' ? ', SheetID' : '' }}) are filled by KLAES on every save and never typed: only their alias changes here.<br>
        Every plotting layer's <b>Points</b>, <b>Lines</b> and <b>Polygon</b> start with these fields, on the web map, the KN-MLPP-SG portal and the desktop app.
        They are <b>locked</b> on the layers: nobody changes or removes them in a layer's properties; people can still add their own fields.
        <br><i data-lucide="lock" class="h-3 w-3" style="display:inline"></i> <b>Fixed</b> fields are filled in from the plotting, so their name and data type never change; their alias (the name people see), length and default value can.
        <br>A change reaches <b>every plotting layer</b> at once (aliases, lengths, default values; an extra field added joins them, empty).
        Switching an extra field <b>off</b>, removing it, or changing its data type applies to <b>new</b> plotting layers only: values already typed are never lost.
    </div>
</div>
@endif
<div class="grid gap-5">
    @foreach($parts as $role => $p)
        @php $rows = collect($pfRows[$role] ?? []); $roleKeys = $pfKeys[$role] ?? []; @endphp
        <form method="POST" action="{{ route('configurable-entries.plotting-fields.save', $role) }}" class="iw-card">
            @csrf
            <input type="hidden" name="kind" value="{{ $pfKind }}">
            <div class="iw-card-head" style="align-items:center">
                <div>
                    <div class="iw-card-title"><span class="iw-icon-tile {{ $p['tone'] }}"><i data-lucide="{{ $p['icon'] }}" class="h-5 w-5"></i></span> {{ $pfKind === 'charting' ? 'e-Charting ' : ($pfOne ? $pfName . ' · ' : '') }}{{ $p['title'] }}</div>
                    <div class="iw-card-sub">{{ $p['sub'] }} · {{ $rows->where('is_fixed', 1)->count() }} fixed, {{ $rows->where('is_fixed', 0)->count() }} extra</div>
                </div>
                <button type="submit" class="iw-btn iw-btn-primary iw-btn-sm"><i data-lucide="save" class="h-4 w-4"></i> Save {{ $p['title'] }} fields</button>
            </div>
            <div class="overflow-x-auto">
                <table class="ce-table">
                    <thead><tr><th style="width:50px">S/N</th><th>Field Name</th><th>Data Type</th><th>Alias (shown)</th><th style="width:100px">Length</th><th>Default Value</th><th style="width:90px">Active</th><th style="width:90px">Remove</th></tr></thead>
                    <tbody>
                        @foreach($rows->concat([null]) as $i => $row)
                            @php
                                $fixed = $row && $row->is_fixed;
                                $isKey = $fixed && in_array($row->name, $roleKeys, true);
                                $n = "rows[{$i}]";
                            @endphp
                            <tr @if($fixed) style="background:#f8fafc" @endif>
                                <td class="ce-muted">{{ $row ? $loop->iteration : '+' }}</td>
                                <td>
                                    @if($row)<input type="hidden" name="{{ $n }}[id]" value="{{ $row->id }}">@endif
                                    @if($isKey)
                                        <span class="font-medium text-gray-700" title="A key: filled by KLAES on every save, never typed"><i data-lucide="key-round" class="h-3 w-3" style="display:inline;color:#be185d"></i> {{ $row->name }}</span>
                                    @elseif($fixed)
                                        <span class="font-medium text-gray-700" title="Filled in from the plotting: the name never changes"><i data-lucide="lock" class="h-3 w-3" style="display:inline;color:#94a3b8"></i> {{ $row->name }}</span>
                                    @else
                                        <input type="text" name="{{ $n }}[name]" value="{{ $row?->name }}" maxlength="30" class="iw-input" placeholder="{{ $row ? '' : 'Add a field, e.g. beacon_type' }}" pattern="[A-Za-z][A-Za-z0-9_]*" title="Letters, numbers and _ only, starting with a letter">
                                    @endif
                                </td>
                                <td>
                                    @if($fixed)
                                        <span class="ce-muted">{{ $plottingTypes[$row->type]['label'] ?? $row->type }}</span>
                                    @else
                                        <select name="{{ $n }}[type]" class="iw-input">
                                            @foreach($plottingTypes as $t => $def)<option value="{{ $t }}" @selected(($row->type ?? 'text') === $t)>{{ $def['label'] }}</option>@endforeach
                                        </select>
                                    @endif
                                </td>
                                <td><input type="text" name="{{ $n }}[alias]" value="{{ $row?->alias }}" maxlength="60" class="iw-input" placeholder="e.g. Beacon type"></td>
                                @if($isKey)
                                    <td class="ce-muted">{{ $row->length }}</td>
                                    <td class="ce-muted">Filled by KLAES</td>
                                @else
                                <td><input type="number" name="{{ $n }}[length]" value="{{ $row?->length }}" min="1" max="4000" class="iw-input"></td>
                                <td><input type="text" name="{{ $n }}[default]" value="{{ $row?->default_value }}" maxlength="400" class="iw-input" placeholder="None"></td>
                                @endif
                                <td>
                                    @if($isKey)
                                        <span class="ce-pill" style="background:#fdf2f8;color:#be185d">Key</span>
                                    @elseif($fixed)
                                        <span class="ce-pill green">Always</span>
                                    @else
                                        <input type="hidden" name="{{ $n }}[active]" value="0">
                                        <span class="ce-switch"><input type="checkbox" name="{{ $n }}[active]" value="1" @checked(! $row || $row->is_active) aria-label="Active"><span></span></span>
                                    @endif
                                </td>
                                <td>
                                    @if($row && ! $fixed)
                                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="{{ $n }}[delete]" value="1"> Remove</label>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </form>
    @endforeach
</div>
@endunless
