<!DOCTYPE html>
{{-- Overlap Report Sheet (user, 2026-12-01). One A4 page (user with Kunle: "fit in one page", "Most of the fields are not
     necessary", "that table @ the center shld be a comparison of the basic details of both applications", "Remove the
     first table", "Add 2 signature columns: the charting officer & the head of the unit", "add labels to the snapshot"):
     header, the Yes / No answer, the comparison table, remarks, the labelled snapshot, two signatures. --}}
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Overlap Report Sheet — {{ $rep->file_number ?: ($rep->plot_no ?: 'Plot #' . $rep->survey_layer_feature_id) }}</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 0; background: #f3f4f6; }
        .sw, .legend i { -webkit-print-color-adjust: exact; print-color-adjust: exact; }   /* red / blue shading prints */
        .sheet { max-width: 900px; margin: 16px auto 24px; background: #fff; border: 1px solid #d1d5db; padding: 24px 30px; }
        .head { text-align: center; border-bottom: 2px solid #111; padding-bottom: 6px; margin-bottom: 10px; }
        .head .title-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .head .logo { height: 15mm; width: auto; display: block; flex: none; }
        .head h1 { font-size: 15px; margin: 0; letter-spacing: .03em; text-transform: uppercase; }
        .head h2 { font-size: 14px; margin: 4px 0 0; letter-spacing: .5px; }
        .head p { margin: 2px 0 0; font-size: 12px; color: #4b5563; }
        h2 { font-size: 12.5px; text-transform: uppercase; letter-spacing: .6px; margin: 10px 0 4px; color: #1f2937; }
        table { width: 100%; border-collapse: collapse; }
        .cmp th, .cmp td { border: 1px solid #d1d5db; padding: 4px 7px; font-size: 12px; text-align: left; vertical-align: top; }
        .cmp thead th { background: #f3f4f6; font-size: 12px; }
        .cmp tbody th { background: #f9fafb; color: #4b5563; font-weight: 600; width: 17%; white-space: nowrap; }
        .cmp .ov td { background: #fff1f2; }
        .sw { display: inline-block; width: 10px; height: 10px; border: 2px solid; vertical-align: -1px; margin-right: 4px; }
        .ans { display: inline-block; padding: 2px 10px; border-radius: 999px; font-weight: 700; font-size: 12.5px; }
        .ans.yes { background: #fee2e2; color: #991b1b; } .ans.no { background: #dcfce7; color: #166534; }
        .tag { display: inline-block; font-size: 10.5px; padding: 1px 5px; border-radius: 4px; background: #e0f2fe; color: #075985; margin-left: 3px; }
        .line { font-size: 12.5px; margin: 0 0 6px; }
        .remarks { border: 1px solid #d1d5db; min-height: 30px; padding: 5px 7px; font-size: 12px; white-space: pre-wrap; }
        .snap { border: 1px solid #d1d5db; }
        .snap svg { display: block; max-height: 100mm; margin: 0 auto; }
        .legend { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 11.5px; margin-top: 4px; }
        .legend span { display: inline-flex; align-items: center; gap: 5px; }
        .legend i { display: inline-block; width: 14px; height: 10px; border: 2px solid; }
        .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 11mm; font-size: 12px; }
        .sign div { border-top: 1px solid #111; padding-top: 4px; }
        .sign b { display: block; font-size: 12.5px; }
        .muted { color: #6b7280; font-size: 11.5px; }
        .bar { max-width: 900px; margin: 16px auto 0; text-align: right; }
        .bar button { padding: 8px 16px; font-size: 14px; cursor: pointer; }
        @page { size: A4 portrait; margin: 10mm 12mm; }
        @media print {
            body { background: #fff; } .bar { display: none; } .sheet { border: 0; margin: 0; padding: 0; max-width: none; }
            .sheet { page-break-inside: avoid; }
        }
    </style>
</head>
<body>
    <div class="bar"><button type="button" onclick="window.print()">Print sheet</button></div>
    <div class="sheet">
        {{-- The printouts' header (as the Charting Card / File Movement Card): [logo] ministry name [logo], title under it. --}}
        <div class="head">
            <div class="title-row">
                <img class="logo" src="{{ asset('assets/logo/ministry1.jpg') }}" alt="Kano State">
                <h1>Kano State Ministry of Land and Physical Planning</h1>
                <img class="logo" src="{{ asset('assets/logo/ministry2.png') }}" alt="Ministry of Land and Physical Planning">
            </div>
            <h2>OVERLAP REPORT SHEET</h2>
            <p>Cadastral Department &middot; e-Charting &middot; Report No. OVR-{{ str_pad($rep->id, 5, '0', STR_PAD_LEFT) }} &middot; reported by {{ $rep->created_by_name ?: '—' }}, {{ \Carbon\Carbon::parse($rep->created_at)->format('d/m/Y H:i') }}</p>
        </div>

        <p class="line"><b>Does this plot overlap another plot?</b> &nbsp;<span class="ans {{ $rep->answer }}">{{ strtoupper($rep->answer) }}</span>
            <span class="muted">&nbsp;{{ $rep->source === 'auto' ? 'Detected by the system when the plot was saved' : 'Checked from the map (right-click)' }}@if ($plotDeleted) &middot; the plot has since been deleted @endif</span></p>

        {{-- The comparison: the new charting beside each plot it overlaps, basic details only. --}}
        @php
            $cols = array_slice($existing, 0, 3);
            $more = count($existing) - count($cols);
            $v = fn ($x) => filled($x) ? $x : '—';
            $rows = [
                'File No.' => fn ($b) => $v($b['file_number']),
                'File Title' => fn ($b) => $b['title'] ? '<b>' . e($b['title']) . '</b>' : ($b['file_number'] ? '<span class="muted">not in the file records</span>' : '—'),
                'Plot No.' => fn ($b) => $v($b['plot_no']),
                'District' => fn ($b) => $v($b['district']),
                'LGA' => fn ($b) => $v($b['lga']),
                'Location' => fn ($b) => $v($b['location']),
                'Land Use' => fn ($b) => $v($b['land_use']),
                'TP Plan No.' => fn ($b) => $v($b['tp_plan']),
                'Area' => fn ($b) => $b['area_sqm'] !== null ? number_format($b['area_sqm'], 2) . ' m²' : '—',
            ];
        @endphp
        <h2>Comparison: the new charting and the existing plot{{ count($existing) > 1 ? 's' : '' }}</h2>
        @if (! $existing)
            <p class="muted">The system found no plot sharing more than 1 m² with this plot when the report was made.</p>
        @endif
        <table class="cmp">
            <thead>
                <tr>
                    <th></th>
                    <th><span class="sw" style="border-color:#dc2626;background:rgba(220,38,38,.4)"></span>NEW charting</th>
                    @foreach ($cols as $i => $b)
                        <th><span class="sw" style="border-color: {{ $colours[$i % count($colours)] }};background:rgba(37,99,235,.35)"></span>Existing plot {{ $i + 1 }}
                            @if ($b['same_file']) <span class="tag">same file</span>@elseif ($b['same_shape']) <span class="tag">same shape</span>@endif
                            @if ($b['deleted']) <span class="tag">since deleted</span>@endif</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $label => $cell)
                    <tr><th>{{ $label }}</th><td>{!! $label === 'File Title' ? $cell($new) : e($cell($new)) !!}</td>
                        @foreach ($cols as $b)<td>{!! $label === 'File Title' ? $cell($b) : e($cell($b)) !!}</td>@endforeach</tr>
                @endforeach
                @if ($cols)
                    <tr class="ov"><th>Overlap</th><td>—</td>
                        @foreach ($cols as $b)<td><b>{{ number_format((float) $b['overlap_sqm'], 2) }} m²</b> &middot; {{ $b['pct_this'] }}% of the new &middot; {{ $b['pct_other'] }}% of this plot</td>@endforeach</tr>
                @endif
            </tbody>
        </table>
        @if ($more > 0)
            <p class="muted">And {{ $more }} more plot{{ $more > 1 ? 's' : '' }} overlapped: see the snapshot.</p>
        @endif

        <h2>Remarks</h2>
        <div class="remarks">{{ $rep->remarks ?: ' ' }}</div>

        {{-- The snapshot, labelled, at the bottom. --}}
        @if ($snapshot)
            <h2>Snapshot of the overlap</h2>
            <div class="snap">{!! $snapshot !!}</div>
            <div class="legend">
                {{-- New plot red, existing plots blue, shaded (user, 2026-12-01). --}}
                <span><i style="border-color:#dc2626;background:rgba(220,38,38,.4)"></i> NEW = the new charting</span>
                @foreach ($existing as $i => $b)
                    <span><i style="border-color: {{ $colours[$i % count($colours)] }};background:rgba(37,99,235,.35)"></i> {{ $i + 1 }} = existing plot {{ $b['file_number'] ?: '' }}</span>
                @endforeach
                <span><i style="border-color:#7f1d1d;background:repeating-linear-gradient(45deg,#7f1d1d 0 1.5px,rgba(124,58,237,.35) 1.5px 4px)"></i> overlap</span>
            </div>
            @if ($snapshotNow)
                <p class="muted">Drawn from the plots as they are now: this report was made before shapes were kept with it.</p>
            @endif
        @endif

        <div class="sign">
            <div><b>Charting Officer</b>Name, signature, date</div>
            <div><b>Head of Unit</b>Name, signature, date</div>
        </div>
        @include('partials._klaes_print_logo')
    </div>
</body>
</html>
