{{-- Public Plan (user, 2026-11-21): a public (GKN) survey plan, printed in the format of the Ministry's samples
     GURJIYA (Final Survey Plan, a single plot) and BIGGIE 1 (Layout / Composite Plan). The Application Plan is the private one.
     Opened from the Survey Plan list's row menu after the pop-up (SurveyPlanUploadController::publicPlan).
     $pp: the entries (SurveyPublicPlan::FIELDS; blank ones print as dotted lines to fill by hand).
     $beacons: [['no' => 'D3495A', 'e' => 475973.829, 'n' => 1302850.306], ...] in order round the plot, metres.
     The drawing (copied from the Application Plan): distance inside each side, bearing outside it (degrees near the
     side's first beacon, minutes near its last), corner crosses, beacon numbers; no map behind it, as on the samples. --}}
@php
  use App\Models\Survey\SurveyPublicPlan as PP;
  $pp = $pp ?? [];
  $v = fn ($k) => trim((string) ($pp[$k] ?? ''));
  $layout = $v('kind') === PP::KIND_LAYOUT;
  $beacons = array_values(array_filter($beacons ?? [], fn ($b) => is_numeric($b['e'] ?? null) && is_numeric($b['n'] ?? null)));
  // A closing beacon that repeats the first (same point) would draw a 0.00m side.
  if (count($beacons) > 2 && abs($beacons[0]['e'] - end($beacons)['e']) < 0.001 && abs($beacons[0]['n'] - end($beacons)['n']) < 0.001) array_pop($beacons);

  // The drawing area on the sheet (mm): the whole width for a single plot; a layout keeps a column on the right
  // for the Surveyor-General, the plots and the key diagram, as BIGGIE 1 does.
  [$dx0, $dy0, $fw, $fh] = $layout ? [14, 58, 124, 176] : [14, 66, 182, 132];
  $pad = 16;
  $scale = (int) ($pp['scale'] ?? 0);
  $scales = \App\Models\Survey\SurveyApplicationPlan::SCALES;
  if (request()->has('scale')) {
    $scale = in_array((int) request('scale'), $scales, true) ? (int) request('scale') : 0;
  }
  $scaleChosen = $scale;
  $plot = null;
  $road = ['lines' => [], 'labels' => []];
  if (count($beacons) >= 1) {
    $es = array_column($beacons, 'e'); $ns = array_column($beacons, 'n');
    $ce = (min($es) + max($es)) / 2; $cn = (min($ns) + max($ns)) / 2;
    $spanE = max($es) - min($es); $spanN = max($ns) - min($ns);
    if ($scale <= 0 && count($beacons) === 1) $scale = 1000;
    if ($scale <= 0) {
      $scale = 100000;
      foreach ([250, 500, 1000, 1250, 2000, 2500, 5000, 10000, 25000, 50000, 100000] as $s) {
        if ($spanE * 1000 / $s <= $fw - 2 * $pad && $spanN * 1000 / $s <= $fh - 2 * $pad) { $scale = $s; break; }
      }
    }
    $mm = fn ($b) => [round($fw / 2 + ($b['e'] - $ce) * 1000 / $scale, 2), round($fh / 2 - ($b['n'] - $cn) * 1000 / $scale, 2)];
    $pts = array_map($mm, $beacons);
    $area = 0; $sides = [];
    $nb = count($beacons);
    for ($i = 0; $i < $nb; $i++) {
      $a = $beacons[$i]; $b = $beacons[($i + 1) % $nb];
      $area += $a['e'] * $b['n'] - $b['e'] * $a['n'];
      if ($nb > 2 || ($nb === 2 && $i === 0)) {
        $sides[] = ['d' => hypot($b['e'] - $a['e'], $b['n'] - $a['n']), 'p' => [($pts[$i][0] + $pts[($i + 1) % $nb][0]) / 2, ($pts[$i][1] + $pts[($i + 1) % $nb][1]) / 2]];
      }
    }
    $gx = array_sum(array_column($pts, 0)) / count($pts); $gy = array_sum(array_column($pts, 1)) / count($pts);
    foreach ($sides as $j => $sd) {
      $p0 = $pts[$j]; $p1 = $pts[($j + 1) % count($pts)];
      $g0 = $beacons[$j]; $g1 = $beacons[($j + 1) % count($beacons)];
      $lx = $p1[0] - $p0[0]; $ly = $p1[1] - $p0[1]; $len = hypot($lx, $ly) ?: 1;
      $ux = $lx / $len; $uy = $ly / $len;
      $nx = -$uy; $ny = $ux;
      if (($sd['p'][0] - $gx) * $nx + ($sd['p'][1] - $gy) * $ny < 0) { $nx = -$nx; $ny = -$ny; }
      $rot = rad2deg(atan2($ly, $lx));
      if ($rot > 90) $rot -= 180; elseif ($rot < -90) $rot += 180;
      $fromA = cos(deg2rad($rot)) * $lx + sin(deg2rad($rot)) * $ly >= 0;
      $wcb = fmod(rad2deg(atan2($g1['e'] - $g0['e'], $g1['n'] - $g0['n'])) + 360, 360);
      $mins = (int) round($wcb * 60);
      $deg = intdiv($mins, 60) % 360; $min = $mins % 60;
      $at = fn (float $t, float $off) => [$p0[0] + $lx * $t + $nx * $off, $p0[1] + $ly * $t + $ny * $off];
      $ext = 7;
      $sides[$j] += [
        'extA' => [$p0[0] - $ux * $ext, $p0[1] - $uy * $ext, $p0[0], $p0[1]],
        'extB' => [$p1[0], $p1[1], $p1[0] + $ux * $ext, $p1[1] + $uy * $ext],
        'rot' => $rot,
        'dist' => $at(0.5, -2.4),
        'deg' => $at($fromA ? 0.16 : 0.84, 2.2),   // where the upright text starts reading (user, 2026-12-03)
        'min' => $at($fromA ? 0.84 : 0.16, 2.2),
        'degText' => sprintf('%d°', $deg),
        'minText' => sprintf("%02d'", $min),
      ];
    }
    // Access road (Kunle, 2026-11-22): double lines outside the road sides; their corner lines stop at the plot.
    $road = \App\Services\Survey\PlanAccessRoad::drawing($pts, $sides, $roadSides ?? [], $roadStyle ?? [], (int) $scale, 2.6);
    // Access road (Kunle, 2026-11-22): double lines outside the road sides; their corner lines stop at the plot.
    $road = \App\Services\Survey\PlanAccessRoad::drawing($pts, $sides, $roadSides ?? [], $roadStyle ?? [], (int) $scale, 2.6);
    $plot = ['pts' => $pts, 'area' => abs($area) / 2, 'sides' => $sides, 'gx' => $gx, 'gy' => $gy];
  }
  $scaleText = $scale > 0 ? number_format($scale) : '';
  // Scale bar: one unit left of 0 and four to the right, about 40 to 60 mm long (GURJIYA: 10m | 0 ... 20 ... 40m).
  $unit = 0; $unitMm = 0;
  if ($scale > 0) {
    foreach ([1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000] as $u) {
      if ($u * 4 * 1000 / $scale <= 56) { $unit = $u; $unitMm = round($u * 1000 / $scale, 2); }
    }
  }
  $haText = $plot && count($plot['pts']) >= 3 ? number_format($plot['area'] / 10000, 4) . 'ha' : '';

  // Heading: the computation number, with the plan number after it when it differs (BIGGIE 1: "LPKN. 1160 (PLAN NO: 83B)").
  $comp = $v('computation_no'); $pno = $v('plan_no');
  $heading = $comp !== '' ? $comp . ($pno !== '' && strcasecmp($pno, $comp) !== 0 ? ' (PLAN NO: ' . $pno . ')' : '') : $pno;
  $up = fn ($s) => mb_strtoupper($s);
  $dots = fn ($k, $min = 30) => $v($k) !== '' ? '<b class="val">' . e($v($k)) . '</b>' : '<span class="dots" style="min-width:' . $min . 'mm"></span>';
  $date = $v('survey_date');
  if ($date !== '') { try { $date = \Illuminate\Support\Carbon::parse($date)->format('j F Y'); } catch (\Throwable $e) {} }
  $coordB = collect($beacons)->first(fn ($b) => strcasecmp((string) $b['no'], $v('coord_beacon')) === 0);
  $grp = fn ($x) => number_format((float) $x, 3, '.', ' ');
  $imp = $v('imperial_sheet') !== '' ? PP::imperialParts($v('imperial_sheet')) : ['sheet' => '', 'no' => ''];
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $layout ? 'Layout Plan' : 'Survey Plan' }}{{ $heading !== '' ? ' ' . $heading : '' }}</title>
<style>
  @page { size: A4 portrait; margin: 0; }
  * { box-sizing: border-box; }
  html, body { margin: 0; background: #e5e7eb; }
  body { font-family: Arial, Helvetica, sans-serif; color: #000; }
  .sheet { position: relative; width: 210mm; height: 297mm; overflow: hidden; margin: 10mm auto; background: #fff; box-shadow: 0 2px 14px rgba(0,0,0,.18); }
  @media print { html, body { background: #fff; } .sheet { margin: 0; box-shadow: none; } .noprint { display: none !important; } }
  .border { position: absolute; left: 8mm; top: 8mm; width: 194mm; height: 281mm; border: .3mm solid #000; }
  .abs { position: absolute; }
  .title { left: 30mm; width: 150mm; top: 12mm; text-align: center; font-size: 11pt; line-height: 1.3; }
  .scale-line { text-align: center; font-size: 10pt; }
  .sbar { position: relative; height: 2mm; margin: 1mm auto 0; }
  .sbar i { position: absolute; top: 0; height: 2mm; border: .25mm solid #000; }
  .sbar span { position: absolute; top: -4.2mm; font-size: 8.5pt; transform: translateX(-50%); white-space: nowrap; }
  .red { color: #d00; }
  .u { text-decoration: underline; }
  .small { font-size: 9.5pt; line-height: 1.5; }
  .dots { display: inline-block; border-bottom: .3mm dotted #000; height: 1em; vertical-align: baseline; }
  .val { font-weight: 400; }
  .box { border: .3mm solid #000; padding: 2mm 3mm; }
  .lies { font-size: 9pt; line-height: 1.3; }
  .lies div { display: flex; gap: 1.5mm; align-items: baseline; border-bottom: .25mm solid #000; padding: .3mm 0; white-space: nowrap; }
  .lies div:last-child { border-bottom: 0; }
  .lies .f { flex: 1; text-align: center; }
  .brace { display: inline-flex; align-items: center; gap: 1.5mm; }
  .brace .b { font-size: 20pt; line-height: 1; font-weight: 300; }
  .cno { display: inline-grid; grid-template-columns: auto auto; column-gap: 2mm; }
  .bar { display: flex; justify-content: center; gap: 8px; padding: 8px; background: #0f172a; flex-wrap: wrap; }
  .bar button { font: 600 13px system-ui, sans-serif; padding: 7px 14px; border-radius: 8px; border: 0; cursor: pointer; background: #2563eb; color: #fff; }
  .bar span { color: #cbd5e1; font: 13px system-ui, sans-serif; align-self: center; }
  .bar select { font: 600 13px system-ui, sans-serif; padding: 6px 8px; border-radius: 8px; border: 0; }
  .bar .note { color: #fde68a; font-size: 12px; }
  .halo { paint-order: stroke; stroke: #fff; stroke-width: .7; stroke-linejoin: round; }
  .bar button.off { background: #334155; }
  /* Frame: Map puts the satellite picture under the drawing at the plan's scale (Kunle, 2026-11-21); Plain is the samples' look. */
  .pp-map { position: absolute; overflow: hidden; background: #fff; }
  #ppMap { position: absolute !important; inset: 0; width: 100%; height: 100%; }
  .pp-map .maplibregl-ctrl-attrib { display: none; }
  .pp-credit { position: absolute; font-size: 6pt; color: #555; text-align: right; }
</style>
</head>
<body>
<div class="bar noprint">
  @if ($plot)
    <span>Frame:</span>
    <button type="button" data-pp-bg="map" class="off">Map</button>
    <button type="button" data-pp-bg="plain">Plain</button>
  @endif
  <span>Scale:</span>
  <select aria-label="Scale" onchange="var q = new URLSearchParams(location.search); q.set('scale', this.value); location.search = q.toString();">
    <option value="auto" @selected($scaleChosen === 0)>Auto{{ $scaleChosen === 0 && $scale > 0 ? ' (1:' . number_format($scale) . ')' : '' }}</option>
    @foreach ($scales as $sc)<option value="{{ $sc }}" @selected($scaleChosen === $sc)>1:{{ number_format($sc) }}</option>@endforeach
  </select>
  <button type="button" id="ppPrint" onclick="window.ppPrint ? window.ppPrint() : window.print()">Print</button>
  <span class="note">Print at 100% (Actual size), not "Fit to page", so the scale holds.</span>
</div>
@include('survey_module.survey_plans._print_graphics', ['printGraphics' => $printGraphics ?? null, 'pgSvg' => 'ppSvg',
  'pgGeo' => $plot ? ['ce' => $ce, 'cn' => $cn, 'scale' => $scale, 'fw' => $fw, 'fh' => $fh] : null])
<div class="sheet">
  <div class="border"></div>

  {{-- Title block --}}
  <div class="abs title">
    @if ($heading !== '')<div>{{ $up($heading) }}</div>@endif
    @if ($layout)
      @if ($v('description') !== '')<div>{{ $up($v('description')) }}</div>@endif
      @if ($v('tp_no') !== '')<div>BASED ON APPROVED {{ $up($v('tp_no')) }}</div>@endif
    @else
      <div>LAND GRANTED TO {!! $v('granted_to') !== '' ? e($up($v('granted_to'))) : '<span class="dots" style="min-width:60mm"></span>' !!}</div>
    @endif
    @if ($v('place') !== '')<div>AT {{ $up($v('place')) }}</div>@endif
    @if ($v('district') !== '' || $v('lga') !== '')
      <div>{{ collect([$v('district') !== '' ? $up($v('district')) . ' DISTRICT' : null, $v('lga') !== '' ? $up($v('lga')) . ' LOCAL GOVERNMENT' : null])->filter()->implode(', ') }}</div>
    @endif
    <div>KANO STATE</div>
    @unless ($layout)
      {{-- GURJIYA: the scale, its bar, the origin and the area under the title. --}}
      <div class="scale-line" style="margin-top:3mm;">Scale:- 1 : {{ $scaleText }}</div>
      @if ($unit > 0)
        <div class="sbar" style="width: {{ $unitMm * 5 }}mm; margin-top: 5mm;">
          <i style="left:0; width:{{ $unitMm }}mm;"></i>
          @for ($k = 0; $k < 4; $k++)<i style="left:{{ $unitMm * ($k + 1) }}mm; width:{{ $unitMm }}mm; background:{{ $k % 2 ? '#fff' : '#000' }};"></i>@endfor
          <span style="left:0;">{{ $unit }}m</span><span style="left:{{ $unitMm }}mm;">0</span><span style="left:{{ $unitMm * 3 }}mm;">{{ $unit * 2 }}</span><span style="left:{{ $unitMm * 5 }}mm;">{{ $unit * 4 }}m</span>
        </div>
      @endif
      <div style="margin-top:4mm; font-size:10pt;">ORIGIN - {!! $v('origin') !== '' ? e($up($v('origin'))) : '<span class="dots" style="min-width:25mm"></span>' !!}</div>
      @if ($haText !== '')<div class="red u" style="margin-top:1.5mm; font-size:10pt;">AREA = {{ $haText }}</div>@endif
    @endunless
  </div>

  {{-- North arrow: a tall line, half-black head, "U N" across it (as on both samples). --}}
  <svg class="abs" style="left:182mm; top:13mm; width:14mm; height:{{ $layout ? 60 : 82 }}mm;" viewBox="0 0 14 {{ $layout ? 60 : 82 }}">
    <line x1="7" y1="1" x2="7" y2="{{ $layout ? 60 : 82 }}" stroke="#000" stroke-width=".3"/>
    <polygon points="7,1 4.2,{{ $layout ? 16 : 20 }} 7,{{ $layout ? 14 : 18 }}" fill="#000"/>
    <polygon points="7,1 9.8,{{ $layout ? 16 : 20 }} 7,{{ $layout ? 14 : 18 }}" fill="#fff" stroke="#000" stroke-width=".3"/>
    <line x1="1" y1="{{ $layout ? 36 : 46 }}" x2="13" y2="{{ $layout ? 36 : 46 }}" stroke="#000" stroke-width=".3"/>
    <text x="5.8" y="{{ $layout ? 35 : 45 }}" font-size="4" text-anchor="end" font-family="Arial">U</text>
    <text x="8.2" y="{{ $layout ? 35 : 45 }}" font-size="4" font-family="Arial">N</text>
  </svg>

  @if ($plot)
    <div class="pp-map" id="ppMapBox" aria-hidden="true" style="left:{{ $dx0 }}mm; top:{{ $dy0 }}mm; width:{{ $fw }}mm; height:{{ $fh }}mm; visibility:hidden;"><div id="ppMap"></div></div>
    <div class="pp-credit" id="ppCredit" style="left:{{ $dx0 }}mm; top:{{ $dy0 + $fh + .5 }}mm; width:{{ $fw }}mm; visibility:hidden;"></div>
  @endif
  {{-- The drawing --}}
  <svg id="ppSvg" class="abs" style="left:{{ $dx0 }}mm; top:{{ $dy0 }}mm; width:{{ $fw }}mm; height:{{ $fh }}mm; overflow:visible;" viewBox="0 0 {{ $fw }} {{ $fh }}" font-family="Arial, sans-serif">
    @if ($plot)
      @if (count($plot['pts']) >= 3)
        <polygon points="{{ collect($plot['pts'])->map(fn ($p) => $p[0] . ',' . $p[1])->implode(' ') }}" fill="none" stroke="#d00" stroke-width=".4" stroke-linejoin="round"/>
      @elseif (count($plot['pts']) === 2)
        <polyline points="{{ collect($plot['pts'])->map(fn ($p) => $p[0] . ',' . $p[1])->implode(' ') }}" fill="none" stroke="#d00" stroke-width=".4"/>
      @endif
      @foreach ($plot['sides'] as $s)
        @foreach (['extA', 'extB'] as $ek)
          @continue(! isset($s[$ek]))
          <line x1="{{ round($s[$ek][0], 2) }}" y1="{{ round($s[$ek][1], 2) }}" x2="{{ round($s[$ek][2], 2) }}" y2="{{ round($s[$ek][3], 2) }}" stroke="#000" stroke-width=".25"/>
        @endforeach
      @endforeach
      @include('survey_module.survey_plans._print_access_road', ['road' => $road, 'clipId' => 'ppRoadClip', 'fw' => $fw, 'fh' => $fh, 'fontSize' => 2.6])
      @foreach ($plot['sides'] as $s)
        <text data-pf="dist-{{ $loop->index }}" class="halo" x="{{ round($s['dist'][0], 2) }}" y="{{ round($s['dist'][1], 2) }}" font-size="2.8" text-anchor="middle" dominant-baseline="middle"
              fill="#d00" transform="rotate({{ round($s['rot'], 2) }} {{ round($s['dist'][0], 2) }} {{ round($s['dist'][1], 2) }})">{{ number_format($s['d'], 2) }}m</text>
        <text data-pf="deg-{{ $loop->index }}" class="halo" x="{{ round($s['deg'][0], 2) }}" y="{{ round($s['deg'][1], 2) }}" font-size="2.8" text-anchor="middle" dominant-baseline="middle"
              fill="#d00" transform="rotate({{ round($s['rot'], 2) }} {{ round($s['deg'][0], 2) }} {{ round($s['deg'][1], 2) }})">{{ $s['degText'] }}</text>
        <text data-pf="min-{{ $loop->index }}" class="halo" x="{{ round($s['min'][0], 2) }}" y="{{ round($s['min'][1], 2) }}" font-size="2.8" text-anchor="middle" dominant-baseline="middle"
              fill="#d00" transform="rotate({{ round($s['rot'], 2) }} {{ round($s['min'][0], 2) }} {{ round($s['min'][1], 2) }})">{{ $s['minText'] }}</text>
      @endforeach
      @if ($layout && count($plot['pts']) >= 3)
        {{-- BIGGIE 1: the plot number and its area, underlined, in the plot. --}}
        @if ($v('plot_no') !== '')<text data-pf="plotno" class="halo" x="{{ $plot['gx'] }}" y="{{ $plot['gy'] - 1.5 }}" font-size="3.4" text-anchor="middle">{{ $v('plot_no') }}</text>@endif
        <text data-pf="area" class="halo" x="{{ $plot['gx'] }}" y="{{ $plot['gy'] + 3.5 }}" font-size="3" text-anchor="middle" text-decoration="underline">{{ $haText }}</text>
      @endif
      @foreach ($plot['pts'] as $i => $p)
        @php
          $ddx = $p[0] - $plot['gx']; $ddy = $p[1] - $plot['gy'];
          // A beacon at the access road: its number inside the plot, off the road's lines.
          $bl = $road['inside'][$i] ?? ['x' => $p[0] + ($ddx >= 0 ? 1.6 : -1.6), 'y' => $p[1] + ($ddy >= 0 ? 4 : -1.8), 'anchor' => $ddx >= 0 ? 'start' : 'end'];
        @endphp
        <text data-pf="beacon-{{ $i }}" class="halo" x="{{ $bl['x'] }}" y="{{ $bl['y'] }}" text-anchor="{{ $bl['anchor'] }}" font-size="2.9">{{ $beacons[$i]['no'] ?? ($i + 1) }}</text>
      @endforeach
    @else
      <text x="{{ $fw / 2 }}" y="{{ $fh / 2 }}" font-size="3.5" text-anchor="middle" fill="#666">No beacon co-ordinates on this plan yet: nothing to draw.</text>
    @endif
  </svg>

  @if ($v('note') !== '')
    <div class="abs small" style="left:{{ $layout ? 144 : 120 }}mm; top:{{ $layout ? 197 : 186 }}mm; width:{{ $layout ? 54 : 76 }}mm;{{ $layout ? ' font-size:8.5pt; line-height:1.35;' : '' }}"><div>NOTE</div><div>{{ $v('note') }}</div></div>
  @endif

  @if ($layout)
    {{-- BIGGIE 1, right column: Surveyor-General, the plots, the grant box and the key diagram. --}}
    {{-- SG Signature (stage 4, 2026-12-15): the SG's signature on the line, and the day and month on the date line
         before the year (user: "2020 is already there, so it's the date and month that will add"). --}}
    @php $sgSig = $sgSignature ?? null; $sgImg = $sgSig?->image; @endphp
    <div class="abs small" style="left:140mm; top:80mm; width:40mm; text-align:center;">
      <div style="position:relative;">
        @if ($sgImg)<img src="{{ $sgImg }}" alt="Surveyor-General's signature" style="position:absolute; left:50%; bottom:.6mm; transform:translateX(-50%); height:11mm; max-width:36mm; object-fit:contain;">@endif
        <span class="dots" style="width:36mm"></span>
      </div>
      <div>SURVEYOR - GENERAL</div>
      <div style="margin-top:2mm;">@if ($sgSig && $sgSig->signed_at)<span style="display:inline-block; min-width:26mm; border-bottom:1px dotted #000; font-style:italic;">{{ $sgSig->signed_at->format('jS F') }},</span>{{ $sgSig->signed_at->year }}.@else<span class="dots" style="width:26mm"></span>{{ now()->year }}.@endif</div>
    </div>
    <div class="abs small u" style="left:144mm; top:104mm; width:52mm; text-align:center;">TOTAL NO.OF PLOTS = {!! $v('total_plots') !== '' ? e($v('total_plots')) : '<span class="dots" style="min-width:10mm"></span>' !!}</div>
    <div class="abs small" style="left:144mm; top:114mm; width:54mm; line-height:1.9; font-size:9pt; white-space:nowrap;">
      PLOT NO. <span class="dots" style="width:12mm"></span> GRANTED TO<br>
      <span class="dots" style="width:52mm"></span><br>
      UNDER RIGHT OF OCCUPANCY<br>
      NO. LKN / <span class="dots" style="width:30mm"></span>
    </div>
    <div class="abs" style="left:144mm; top:146mm; width:52mm;">
      <div style="text-align:center; font-weight:700; font-size:10pt;">KEY DIAGRAM</div>
      <div class="box" style="height:44mm;"></div>
    </div>
    <div class="abs small" style="left:14mm; top:242mm;">
      <div class="brace"><span>U.T.M. Co-ordinates of {!! $coordB ? e($coordB['no']) : '<span class="dots" style="min-width:18mm"></span>' !!}<br>
        Y = {{ $coordB ? $grp($coordB['n']) . 'm' : '' }}<br>X = {{ $coordB ? $grp($coordB['e']) . 'm' : '' }}</span>
        @if ($v('origin') !== '')<span class="b">}</span><span>{{ $up($v('origin')) }}</span>@endif</div>
    </div>
    <div class="abs small" style="left:14mm; top:235.5mm; width:{{ $fw }}mm; text-align:center;">Scale:- 1: {{ $scaleText }}{{ $scale > 0 ? ' or 1cm to ' . rtrim(rtrim(number_format($scale / 100, 2), '0'), '.') . ' meters' : '' }}</div>
    <div class="abs small" style="left:14mm; top:258mm; width:100mm;">
      <div>Surveyed by :- {!! $dots('surveyed_by', 50) !!}</div>
      <div>Drawn by :- {!! $dots('drawn_by', 50) !!}</div>
      <div>Checked by :- {!! $dots('checked_by', 50) !!}</div>
      <div>Passed by :- {!! $dots('passed_by', 50) !!}</div>
    </div>
  @else
    {{-- GURJIYA, bottom left: the UTM co-ordinates, Checked / Charted / Passed by. --}}
    <div class="abs small" style="left:14mm; top:204mm; width:100mm;">
      <div>UTM Co-ordinates of {!! $coordB ? e($coordB['no']) : '<span class="dots" style="min-width:18mm"></span>' !!}</div>
      <div>Y {{ $coordB ? $grp($coordB['n']) . 'm' : '' }}</div>
      <div>X {{ $coordB ? $grp($coordB['e']) . 'm' : '' }}</div>
      <div style="margin-top:3mm;">Checked by {!! $dots('checked_by', 55) !!}</div>
      <div style="margin-top:1.5mm;">Charted by {!! $dots('drawn_by', 55) !!}</div>
      <div style="margin-top:1.5mm;">Passed by {!! $dots('passed_by', 55) !!}</div>
    </div>
    {{-- The surveyor's box --}}
    <div class="abs box small" style="left:122mm; top:204mm; width:72mm; height:32mm; display:flex; flex-direction:column; justify-content:flex-end;">
      <div><span class="dots" style="width:45mm"></span></div>
      <div>Surveyor {{ $v('surveyor') }}</div>
      <div>Registration No. {!! $dots('reg_no', 25) !!}</div>
      <div>Date {!! $date !== '' ? e($date) : '<span class="dots" style="min-width:40mm"></span>' !!}</div>
    </div>
  @endif

  {{-- Computation / Plan numbers --}}
  <div class="abs small" style="left:{{ $layout ? 144 : 14 }}mm; top:{{ $layout ? 213 : 247 }}mm;">
    <div class="brace"><span class="cno"><span>Computation</span><span>No</span><span>Plan</span><span>No</span></span><span class="b">}</span>
      <span>{!! $comp !== '' ? e($comp) : '<span class="dots" style="min-width:30mm"></span>' !!}@if ($layout && $pno !== '')<br>( Plan No. {{ $pno }} )@endif</span></div>
  </div>

  {{-- All bearings ... and This Survey lies on --}}
  <div class="abs small" style="left:{{ $layout ? 142 : 118 }}mm; top:{{ $layout ? 225 : 239 }}mm; width:{{ $layout ? 56 : 80 }}mm; line-height:1.35; font-size:{{ $layout ? 8 : 9.5 }}pt;">
    All bearings, distances and area shewn on this plan are computed from registered co-ordinates.
  </div>
  <div class="abs box lies" style="left:{{ $layout ? 142 : 118 }}mm; top:{{ $layout ? 239 : 250 }}mm; width:{{ $layout ? 56 : 78 }}mm; padding:.5mm 2mm;">
    <div>This Survey lies on :-</div>
    <div><span>Metric sheet:</span><span class="f">{{ $v('metric_sheet') !== '' ? 'Kano index grid' : '' }}</span></div>
    <div><span>No:</span><span class="f">{{ $v('metric_sheet') }}</span><span>Scale:</span><span class="f">{{ $v('metric_scale') }}</span></div>
    <div><span>Imperial sheet:</span><span class="f">{{ $imp['sheet'] }}</span></div>
    <div><span>No:</span><span class="f">{{ $imp['no'] }}</span><span>Scale:</span><span class="f">{{ $v('imperial_scale') }}</span></div>
  </div>

  <div class="abs" style="left:8mm; width:194mm; top:282mm; text-align:center; font-size:{{ $layout ? 9.5 : 10.5 }}pt;">
    {{ $layout ? 'Plan prepared by ' . ($v('prepared_by') ?: PP::PREPARED_BY) : 'PLAN PREPARED BY ' . $up($v('prepared_by') ?: PP::PREPARED_BY) }}
  </div>
</div>
@if ($plot)
<link rel="stylesheet" href="{{ asset('maps/vendor/maplibre-gl.css') }}">
<script src="{{ asset('maps/vendor/maplibre-gl.js') }}"></script>
<script src="{{ asset('maps/vendor/proj4.js') }}"></script>
<script>
(function () {
  // Frame: Map or Plain (as on the Application Plan). The map is drawn the first time Map is chosen, centred on the
  // plot at the plan's scale (1 mm on paper = scale / 1000 m); Print waits for its tiles, 20 s at most.
  var sys = 'EPSG:' + @json($coordSystem ?? '26332'), scale = {{ (int) $scale }}, ce = {{ $ce }}, cn = {{ $cn }};
  var box = document.getElementById('ppMap'), wrap = document.getElementById('ppMapBox'), credit = document.getElementById('ppCredit');
  var btn = document.getElementById('ppPrint'), waiting = null, started = false;
  window.ppPrint = function () {
    if (!waiting) return window.print();
    btn.textContent = 'Preparing…';
    waiting.then(function () { btn.textContent = 'Print'; window.print(); });
  };
  var start = function () {
    if (started) return; started = true;
    var done; waiting = new Promise(function (res) { done = res; setTimeout(res, 20000); });
    var MINNA = '+a=6378249.145 +rf=293.465 +towgs84=-92,-93,122,0,0,0,0 +units=m +no_defs';
    if (!window.maplibregl || !window.proj4) { done(); return; }
    proj4.defs('EPSG:26391', '+proj=tmerc +lat_0=4 +lon_0=4.5 +k=0.99975 +x_0=230738.26 +y_0=0 ' + MINNA);
    proj4.defs('EPSG:26392', '+proj=tmerc +lat_0=4 +lon_0=8.5 +k=0.99975 +x_0=670553.98 +y_0=0 ' + MINNA);
    proj4.defs('EPSG:26393', '+proj=tmerc +lat_0=4 +lon_0=12.5 +k=0.99975 +x_0=1110369.7 +y_0=0 ' + MINNA);
    proj4.defs('EPSG:26332', '+proj=utm +zone=32 ' + MINNA);
    proj4.defs('EPSG:32632', '+proj=utm +zone=32 +datum=WGS84 +units=m +no_defs');
    if (!proj4.defs(sys)) { done(); return; }
    var ll = proj4(sys, 'EPSG:4326', [ce, cn]);
    var mpp = scale / 1000 * 25.4 / 96;
    var zoom = Math.log2(2 * Math.PI * 6378137 * Math.cos(ll[1] * Math.PI / 180) / (512 * mpp));
    var inside = function (b) { return b && ll[0] >= b[0] && ll[0] <= b[2] && ll[1] >= b[1] && ll[1] <= b[3]; };
    var base = @json(url('/'));
    var sets = [{ dir: '/tiles/kano-imagery', name: 'Kano imagery 0.5 m' }, { dir: '/tiles/kano-metro-ortho', name: 'Kano Metro orthophoto 7 cm' }];
    Promise.all(sets.map(function (s) {
      return fetch(base + s.dir + '/tiles.json').then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; })
        .then(function (j) { s.info = j; return s; });
    })).then(function () {
      var style = { version: 8, sources: {
        esri: { type: 'raster', tileSize: 256, maxzoom: 19, tiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'] } },
        layers: [{ id: 'bg', type: 'background', paint: { 'background-color': '#fff' } }, { id: 'esri', type: 'raster', source: 'esri' }] };
      var used = ['Esri World Imagery'];
      sets.forEach(function (s, i) {
        if (!s.info || !inside(s.info.bounds)) return;
        style.sources['k' + i] = { type: 'raster', tileSize: 256, bounds: s.info.bounds, minzoom: s.info.minzoom, maxzoom: s.info.maxzoom,
          tiles: [base + s.dir + '/{z}/{x}/{y}.' + (s.info.format || 'webp')] };
        style.layers.push({ id: 'k' + i, type: 'raster', source: 'k' + i });
        used.unshift(s.name);
      });
      var map = new maplibregl.Map({ container: box, style: style, center: ll, zoom: zoom, interactive: false, attributionControl: false,
        pixelRatio: Math.max(3, window.devicePixelRatio || 1), canvasContextAttributes: { preserveDrawingBuffer: true }, fadeDuration: 0 });
      if (credit) credit.textContent = 'Map: ' + used.join(' / ');
      map.once('idle', done);
      map.on('error', function () { /* a missing tile leaves that square white; the drawing still prints */ });
    });
  };
  document.querySelectorAll('[data-pp-bg]').forEach(function (b) {
    b.addEventListener('click', function () {
      var on = b.getAttribute('data-pp-bg') === 'map';
      if (on) start();
      wrap.style.visibility = on ? '' : 'hidden';
      credit.style.visibility = on ? '' : 'hidden';
      if (!on) waiting = null;
      document.querySelectorAll('[data-pp-bg]').forEach(function (x) { x.classList.toggle('off', x !== b); });
    });
  });
})();
</script>
@endif
</body>
</html>
