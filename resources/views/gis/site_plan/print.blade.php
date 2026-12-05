{{-- Recommended Site Plan, Physical Planning (user, 2026-12-03; from the KNUPDA sketch of LKN/RES/RC/82/1504).
     A4 portrait. $d: file details (File No., Plot No., District, LGA, Location in that order, UTM sheet, layout,
     purpose). $sp: RecommendedSitePlan::build() — the plot, its recommended parts, neighbours, road / railway.
     Header as the other KLAES sheets (two Ministry logos), KLAES logo at the foot. --}}
@php
  $v = fn ($k) => trim((string) ($d[$k] ?? ''));
  $line = fn ($k, $min = 0) => $v($k) !== '' ? '<span class="fill">' . e($v($k)) . '</span>' : '<span class="blank" style="min-width:' . $min . 'mm"></span>';
  $fw = $sp['fw']; $fh = $sp['fh'];
  $r = fn ($x) => round($x, 2);
  $poly = fn ($pts) => collect($pts)->map(fn ($p) => $p[0] . ',' . $p[1])->implode(' ');
  $m2 = fn ($a) => number_format($a, 2) . ' m²';
  $ha = fn ($a) => number_format($a / 10000, 4) . ' ha';
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Recommended Site Plan{{ $v('file_number') !== '' ? ' ' . $v('file_number') : '' }}</title>
<style>
  @page { size: A4 portrait; margin: 0; }
  * { box-sizing: border-box; }
  html, body { margin: 0; background: #e5e7eb; }
  body { font-family: "Times New Roman", Times, serif; color: #000; }
  .sheet { width: 210mm; height: 297mm; overflow: hidden; margin: 10mm auto; padding: 7mm 11mm 5mm; background: #fff; box-shadow: 0 2px 14px rgba(0,0,0,.18); position: relative; }
  @media print { html, body { background: #fff; } .sheet { margin: 0; box-shadow: none; } .noprint { display: none !important; } }
  .head { display: grid; grid-template-columns: 17mm 1fr 17mm; align-items: center; gap: 3mm; }
  .head img { width: 17mm; height: 17mm; object-fit: contain; }
  .head h1 { margin: 0; text-align: center; font-size: 13pt; line-height: 1.2; font-weight: 700; }
  .head .dept { display: block; font-size: 11.5pt; font-weight: 700; margin-top: .6mm; }
  .title { text-align: center; font-size: 15pt; font-weight: 700; letter-spacing: .06em; margin: 2.5mm 0 1.5mm; text-decoration: underline; }
  .rows { font-size: 11pt; line-height: 1.55; }
  .row { display: flex; align-items: baseline; gap: 1.2mm; }
  .row > span:not(.fill):not(.blank) { white-space: nowrap; }
  .blank { flex: 1; border-bottom: 1px dotted #000; height: 1em; display: inline-block; }
  .fill { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; border-bottom: 1px dotted #000; padding: 0 1mm; font-family: Arial, sans-serif; font-size: 10pt; }
  .frame-wrap { margin: 2mm auto 0; width: 188mm; }
  .frame-wrap svg { display: block; width: 188mm; height: 162mm; overflow: visible; }
  .halo { paint-order: stroke; stroke: #fff; stroke-width: .7; stroke-linejoin: round; }
  .scale { text-align: center; font-family: Arial, sans-serif; font-size: 9.5pt; font-weight: 700; margin-top: .5mm; }
  .scalebar { display: flex; justify-content: center; margin-top: 1mm; font-family: Arial, sans-serif; font-size: 7.5pt; }
  .scalebar .sb { position: relative; height: 2mm; border: .25mm solid #000; display: flex; }
  .scalebar .sb i { display: block; height: 100%; width: 50%; }
  .scalebar .sb i:first-child { background: #000; }
  .scalebar .lbl { position: relative; height: 3.6mm; margin-top: .5mm; }
  .scalebar .lbl span { position: absolute; transform: translateX(-50%); white-space: nowrap; }
  .lower { display: grid; grid-template-columns: 1fr 74mm; gap: 6mm; margin-top: 2mm; align-items: start; }
  table.sched { width: 100%; border-collapse: collapse; font-family: Arial, sans-serif; font-size: 8.5pt; }
  table.sched th, table.sched td { border: .25mm solid #000; padding: 1mm 1.5mm; text-align: left; }
  table.sched th { background: #f1f5f9; font-weight: 700; }
  /* Signature section (user, 2026-12-03): the three lines only, no stamp oval or headings. */
  .stamp { font-family: Arial, sans-serif; padding-top: 1mm; }
  .stamp .ln { display: flex; gap: 2mm; align-items: baseline; font-size: 9.5pt; margin-top: 4mm; }
  .stamp .ln span { width: 22mm; font-weight: 700; }
  .stamp .ln i { flex: 1; border-bottom: .25mm solid #000; height: 4mm; }
  .bar { display: flex; justify-content: center; gap: 8px; padding: 8px; background: #0f172a; align-items: center; flex-wrap: wrap; }
  .bar button { font: 600 13px system-ui, sans-serif; padding: 7px 14px; border-radius: 8px; border: 0; cursor: pointer; background: #2563eb; color: #fff; }
  .bar span { color: #cbd5e1; font: 13px system-ui, sans-serif; }
  .bar select { font: 600 13px system-ui, sans-serif; padding: 6px 8px; border-radius: 8px; border: 0; }
  .bar .note { color: #fde68a; font-size: 12px; }
</style>
</head>
<body>
{{-- Shown inside the map's Layout View (embedded): the map's own toolbar has Scale and Print. --}}
@if (empty($embedded))
<div class="bar noprint">
  @if (! empty($isTemplate))<span class="note">Template, with sample data from the KNUPDA sketch of LKN/RES/RC/82/1504.</span>@endif
  <span>Scale:</span>
  <select aria-label="Scale" onchange="var q = new URLSearchParams(location.search); q.set('scale', this.value); location.search = q.toString();">
    @foreach (\App\Services\Gis\RecommendedSitePlan::SCALES as $sc)<option value="{{ $sc }}" @selected($sp['scale'] === $sc)>1:{{ number_format($sc) }}</option>@endforeach
  </select>
  <button type="button" onclick="window.print()">Print</button>
  <span class="note">Print at 100% (Actual size) so the scale holds.</span>
</div>
@endif
<div class="sheet">
  <div class="head">
    <img src="{{ asset('assets/logo/ministry1.jpg') }}" alt="Kano State coat of arms">
    <h1>KANO STATE MINISTRY OF LAND AND PHYSICAL PLANNING<span class="dept">{{ $deptLine ?? 'PHYSICAL PLANNING DEPARTMENT' }}</span></h1>
    <img src="{{ asset('assets/logo/ministry2.png') }}" alt="Kano State Ministry of Land and Physical Planning seal">
  </div>
  <div class="title">RECOMMENDED SITE PLAN</div>

  <div class="rows">
    <div class="row"><span>File No.:</span>{!! $line('file_number', 40) !!}<span>File Title:</span>{!! $line('file_title', 60) !!}</div>
    <div class="row"><span>Plot No.:</span>{!! $line('plot_no', 18) !!}<span>District:</span>{!! $line('district', 30) !!}<span>LGA:</span>{!! $line('lga', 30) !!}</div>
    <div class="row"><span>Location:</span>{!! $line('location', 60) !!}<span>Map Sheet:</span>{!! $line('utm_sheet', 40) !!}</div>
    <div class="row"><span>Layout / TP No.:</span>{!! $line('layout', 40) !!}<span>Purpose:</span>{!! $line('purpose', 60) !!}</div>
  </div>

  <div class="frame-wrap">
    <svg viewBox="-9 -6 188 162" xmlns="http://www.w3.org/2000/svg" font-family="Arial, sans-serif">
      <rect x="0" y="0" width="{{ $fw }}" height="{{ $fh }}" fill="none" stroke="#000" stroke-width=".5"/>
      {{-- Grid ticks round the frame, every 20 mm, as on the sheet. --}}
      @for ($x = 20; $x < $fw; $x += 20)
        <line x1="{{ $x }}" y1="0" x2="{{ $x }}" y2="2" stroke="#000" stroke-width=".3"/>
        <line x1="{{ $x }}" y1="{{ $fh }}" x2="{{ $x }}" y2="{{ $fh - 2 }}" stroke="#000" stroke-width=".3"/>
      @endfor
      @for ($y = 20; $y < $fh; $y += 20)
        <line x1="0" y1="{{ $y }}" x2="2" y2="{{ $y }}" stroke="#000" stroke-width=".3"/>
        <line x1="{{ $fw }}" y1="{{ $y }}" x2="{{ $fw - 2 }}" y2="{{ $y }}" stroke="#000" stroke-width=".3"/>
      @endfor
      @if ($v('layout') !== '')<text x="1.5" y="-1.5" font-size="2.6" font-weight="700">{{ strtoupper($v('layout')) }}</text>@endif
      @if ($v('utm_sheet') !== '')<text x="{{ $fw - 1.5 }}" y="-1.5" font-size="2.6" font-weight="700" text-anchor="end">{{ strtoupper($v('utm_sheet')) }}</text>@endif

      @if ($sp['ok'])
        <defs><clipPath id="spClip"><rect x="0" y="0" width="{{ $fw }}" height="{{ $fh }}"/></clipPath></defs>
        <g clip-path="url(#spClip)">
          {{-- Roads (two dashed lines) and the railway (a black and white bar). --}}
          @foreach ($sp['features'] as $f)
            @if ($f['type'] === 'road')
              @foreach ($f['lines'] as $l)
                <line x1="{{ $r($l[0]) }}" y1="{{ $r($l[1]) }}" x2="{{ $r($l[2]) }}" y2="{{ $r($l[3]) }}" stroke="#000" stroke-width=".35" stroke-dasharray="4 2"/>
              @endforeach
            @else
              @php $l = $f['lines'][0]; @endphp
              <line x1="{{ $r($l[0]) }}" y1="{{ $r($l[1]) }}" x2="{{ $r($l[2]) }}" y2="{{ $r($l[3]) }}" stroke="#000" stroke-width="1.6"/>
              <line x1="{{ $r($l[0]) }}" y1="{{ $r($l[1]) }}" x2="{{ $r($l[2]) }}" y2="{{ $r($l[3]) }}" stroke="#fff" stroke-width=".9" stroke-dasharray="2.2 2.2"/>
            @endif
            @if ($f['name'] !== '')
              <text class="halo" x="{{ $r($f['label'][0]) }}" y="{{ $r($f['label'][1]) }}" font-size="2.8" font-weight="700" letter-spacing=".5" text-anchor="middle" dominant-baseline="middle"
                    transform="rotate({{ $r($f['rot']) }} {{ $r($f['label'][0]) }} {{ $r($f['label'][1]) }})">{{ $f['name'] }}</text>
            @endif
          @endforeach
        </g>

        {{-- Corner crosses: each side carried on past its beacons. --}}
        @foreach ($sp['sides'] as $s)
          @foreach (['extA', 'extB'] as $ek)
            <line x1="{{ $r($s[$ek][0]) }}" y1="{{ $r($s[$ek][1]) }}" x2="{{ $r($s[$ek][2]) }}" y2="{{ $r($s[$ek][3]) }}" stroke="#000" stroke-width=".3" stroke-dasharray="1.6 1"/>
          @endforeach
        @endforeach

        {{-- The recommended parts (red), then the plot outline (black) over them. --}}
        @foreach ($sp['parts'] as $p)
          <polygon points="{{ $poly($p['pts']) }}" fill="#dc2626" fill-opacity=".05" stroke="#c00" stroke-width=".45" stroke-linejoin="round"/>
        @endforeach
        <polygon points="{{ $poly($sp['pts']) }}" fill="none" stroke="#000" stroke-width=".6" stroke-linejoin="round"/>

        {{-- Plot sides: distance inside, bearing outside (degrees where the text starts, minutes where it ends). --}}
        @foreach ($sp['sides'] as $s)
          @if (empty($sp['parts']))
            <text class="halo" x="{{ $r($s['dist'][0]) }}" y="{{ $r($s['dist'][1]) }}" font-size="2.4" text-anchor="middle" dominant-baseline="middle"
                  transform="rotate({{ $r($s['rot']) }} {{ $r($s['dist'][0]) }} {{ $r($s['dist'][1]) }})">{{ number_format($s['d'], 2) }}m</text>
          @endif
          <text class="halo" x="{{ $r($s['deg'][0]) }}" y="{{ $r($s['deg'][1]) }}" font-size="2.4" text-anchor="middle" dominant-baseline="middle"
                transform="rotate({{ $r($s['rot']) }} {{ $r($s['deg'][0]) }} {{ $r($s['deg'][1]) }})">{{ $s['degText'] }}</text>
          <text class="halo" x="{{ $r($s['min'][0]) }}" y="{{ $r($s['min'][1]) }}" font-size="2.4" text-anchor="middle" dominant-baseline="middle"
                transform="rotate({{ $r($s['rot']) }} {{ $r($s['min'][0]) }} {{ $r($s['min'][1]) }})">{{ $s['minText'] }}</text>
        @endforeach

        {{-- Each recommended part: its sides' lengths inside it, the letter and area in the middle. --}}
        @foreach ($sp['parts'] as $p)
          @foreach ($p['sides'] as $ps)
            <text class="halo" x="{{ $r($ps['at'][0]) }}" y="{{ $r($ps['at'][1]) }}" font-size="2.7" fill="#c00" text-anchor="middle" dominant-baseline="middle"
                  transform="rotate({{ $r($ps['rot']) }} {{ $r($ps['at'][0]) }} {{ $r($ps['at'][1]) }})">{{ number_format($ps['d'], 2) }}m</text>
          @endforeach
          <text class="halo" x="{{ $r($p['cx']) }}" y="{{ $r($p['cy'] - .6) }}" font-size="6" font-weight="700" fill="#c00" text-anchor="middle">{{ $p['label'] }}</text>
          <text class="halo" x="{{ $r($p['cx']) }}" y="{{ $r($p['cy'] + 3.6) }}" font-size="2.5" fill="#c00" text-anchor="middle">{{ $m2($p['area']) }}</text>
        @endforeach

        {{-- Beacons and their numbers. --}}
        @foreach ($sp['pts'] as $i => $pt)
          @php $dx = $pt[0] - $sp['gx']; $dy = $pt[1] - $sp['gy']; @endphp
          <circle cx="{{ $pt[0] }}" cy="{{ $pt[1] }}" r=".95" fill="#fff" stroke="#000" stroke-width=".4"/>
          <text class="halo" x="{{ $r($pt[0] + ($dx >= 0 ? 1.6 : -1.6)) }}" y="{{ $r($pt[1] + ($dy >= 0 ? 3.4 : -1.4)) }}" text-anchor="{{ $dx >= 0 ? 'start' : 'end' }}" font-size="2.6" font-weight="700">{{ $sp['beacons'][$i]['no'] }}</text>
        @endforeach

        {{-- What lies beyond each side. --}}
        @foreach ($sp['neighbours'] as $nb)
          <text class="halo" x="{{ $r($nb['at'][0]) }}" y="{{ $r($nb['at'][1]) }}" font-size="2.8" font-weight="700" text-anchor="middle" dominant-baseline="middle"
                transform="rotate({{ $r($nb['rot']) }} {{ $r($nb['at'][0]) }} {{ $r($nb['at'][1]) }})">{{ $nb['text'] }}</text>
        @endforeach
      @else
        <text x="{{ $fw / 2 }}" y="{{ $fh / 2 }}" font-size="4" text-anchor="middle" fill="#64748b">No plot drawn for this file yet.</text>
      @endif

      {{-- North arrow --}}
      <g transform="translate({{ $fw - 9 }} 7)">
        <text x="0" y="0" font-size="4.5" font-weight="700" text-anchor="middle">N</text>
        <polygon points="0,1.5 -2.2,7 0,5.6 2.2,7" fill="#000"/>
        <line x1="0" y1="5.6" x2="0" y2="15" stroke="#000" stroke-width=".8"/>
      </g>
    </svg>
    <div class="scale">Scale:- {{ $sp['cmText'] ?? '' }} or 1/{{ number_format($sp['scale']) }}</div>
    @if (($sp['barM'] ?? 0) > 0)
      <div class="scalebar"><div>
        <div class="sb" style="width: {{ $sp['barMm'] }}mm;"><i></i><i></i></div>
        <div class="lbl" style="width: {{ $sp['barMm'] }}mm;"><span style="left:0;">0</span><span style="left:50%;">{{ rtrim(rtrim(number_format($sp['barM'] / 2, 1), '0'), '.') }}</span><span style="left:100%;">{{ number_format($sp['barM']) }} m</span></div>
      </div></div>
    @endif
  </div>

  <div class="lower">
    <div>
      @if ($sp['ok'])
        <table class="sched">
          <thead><tr><th>Plot</th><th>Sides (m)</th><th>Area</th></tr></thead>
          <tbody>
            @foreach ($sp['parts'] as $p)
              <tr><td><b>{{ $p['label'] }}</b></td><td>{{ collect($p['sides'])->map(fn ($s) => number_format($s['d'], 2))->implode(' × ') }}</td><td>{{ $m2($p['area']) }} ({{ $ha($p['area']) }})</td></tr>
            @endforeach
            <tr><td><b>Whole plot</b></td><td>{{ collect($sp['sides'])->map(fn ($s) => number_format($s['d'], 2))->implode(' × ') }}</td><td>{{ $m2($sp['area']) }} ({{ $ha($sp['area']) }})</td></tr>
          </tbody>
        </table>
        <div style="font: 7.5pt Arial, sans-serif; margin-top: 1.5mm;">Beacons: {{ collect($sp['beacons'])->pluck('no')->implode(', ') }} · Coordinates: Minna / UTM Zone 32N</div>
      @endif
    </div>
    <div class="stamp">
      <div class="ln"><span>Rank:</span><i></i></div>
      <div class="ln"><span>Date:</span><i></i></div>
      <div class="ln"><span>Signature:</span><i></i></div>
    </div>
  </div>
  @include('partials._klaes_print_logo', ['klaesLogoStyle' => 'position:absolute;left:0;right:0;bottom:4mm;', 'klaesLogoHeight' => '9mm'])
</div>
</body>
</html>
