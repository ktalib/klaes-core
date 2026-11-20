@php
    use App\Models\Survey\SurveyBeaconRegister as Register;

    // Ranges, one per register line (user, 2026-11-19), with their counts.
    $ranges = $request->lines->map(fn ($line) => ['range' => $line->issued_range, 'count' => Register::parseRange($line->beacon_from, $line->beacon_to)['count'] ?? 1]);
    $total = $ranges->sum('count');
    $issued = optional($request->lines->first()?->issue_date ?? $request->reviewed_at)->format('d/m/Y');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Beacon Slip {{ $request->request_no }} — {{ $portalSettings['portal_name'] }}</title>
    <style>
        @page { size: A4; margin: 16mm; }
        body { font-family: Arial, Helvetica, sans-serif; color: #111; font-size: 13px; margin: 0; }
        .head { text-align: center; border-bottom: 2px solid {{ $portalSettings['primary_color'] }}; padding-bottom: 10px; margin-bottom: 14px; }
        .head img { height: 70px; width: auto; }
        .head h1 { font-size: 18px; margin: 8px 0 0; letter-spacing: .03em; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        th, td { border: 1px solid #999; padding: 6px 8px; text-align: left; vertical-align: top; }
        th { background: #F0F2F5; font-size: 12px; }
        .label { width: 22%; background: #F0F2F5; font-weight: 600; font-size: 12px; }
        .numbers { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px 12px; border: 1px solid #999; padding: 10px; margin-bottom: 18px; font-weight: 600; }
        .bar { text-align: center; margin: 10px 0 18px; }
        .bar button { padding: 8px 18px; font-size: 14px; cursor: pointer; }
        .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 36px; }
        .sign div { border-top: 1px solid #111; padding-top: 4px; font-size: 12px; }
        @media print { .bar { display: none; } }
    </style>
</head>
<body>
    <div class="bar"><button type="button" onclick="window.print()">Print</button></div>
    <div class="head">
        <img src="{{ asset($portalSettings['logo_wordmark']) }}" alt="{{ $portalSettings['brand_name'] }}">
        <h1>BEACON ISSUE SLIP</h1>
    </div>
    <table>
        <tr><td class="label">Request No.</td><td>{{ $request->request_no }}</td><td class="label">Date Issued</td><td>{{ $issued }}</td></tr>
        <tr><td class="label">Type</td><td>{{ $request->type_label }}</td><td class="label">Number of Beacons</td><td>{{ number_format($total) }}</td></tr>
        <tr><td class="label">Company</td><td>{{ $request->company_name ?: '—' }}</td><td class="label">Surveyor's Name</td><td>{{ $request->surveyor_name }}</td></tr>
        <tr><td class="label">Job No.</td><td>{{ $request->job_no ?: '—' }}</td><td class="label">Name of Survey</td><td>{{ $request->job_name ?: '—' }}</td></tr>
        <tr><td class="label">Plot No.</td><td>{{ $request->plot_no ?: '—' }}</td><td class="label">TP No.</td><td>{{ $request->tp_no ?: '—' }}</td></tr>
        <tr><td class="label">District</td><td>{{ $request->district ?: '—' }}</td><td class="label"></td><td></td></tr>
        <tr><td class="label">LGA</td><td>{{ $request->lga ? mb_strtoupper($request->lga) : '—' }}</td><td class="label">Location</td><td>{{ $request->location ?: '—' }}</td></tr>
    </table>
    <strong>Beacon Numbers</strong>
    <table style="margin-top:6px;">
        <tr><td class="label">S/N</td><td class="label">Beacon Numbers</td><td class="label">Count</td></tr>
        @foreach ($ranges as $r)
            <tr><td>{{ $loop->iteration }}</td><td style="font-weight:600;">{{ $r['range'] }}</td><td>{{ number_format($r['count']) }}</td></tr>
        @endforeach
    </table>
    <div class="sign">
        <div>Surveyor General</div>
        <div>Received by</div>
    </div>
@include('partials._klaes_print_logo')
</body>
</html>
