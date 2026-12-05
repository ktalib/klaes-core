{{-- Access road on a printed plan (Kunle, 2026-11-22): double lines outside the plot's road sides with ACCESS ROAD
     written between them, as on the Ministry's samples. $road from App\Services\Survey\PlanAccessRoad::drawing();
     kept inside the frame ($fw x $fh mm). Each label can be taken off like the plan's other labels (data-pf). --}}
@if (! empty($road['lines']))
  <clipPath id="{{ $clipId }}"><rect x="0" y="0" width="{{ $fw }}" height="{{ $fh }}"/></clipPath>
  <g clip-path="url(#{{ $clipId }})" fill="none" stroke-linejoin="miter">
    @foreach ($road['lines'] as $rl)
      @php $rlPts = collect($rl)->map(fn ($p) => $p[0] . ',' . $p[1])->implode(' '); @endphp
      <polyline points="{{ $rlPts }}" stroke="#fff" stroke-width=".9"/>
      <polyline points="{{ $rlPts }}" stroke="#000" stroke-width=".35"/>
    @endforeach
  </g>
  @foreach ($road['labels'] as $rlab)
    <text data-pf="road-{{ $rlab['side'] }}" class="halo" x="{{ $rlab['x'] }}" y="{{ $rlab['y'] }}" font-size="{{ $rlab['font'] ?? $fontSize }}" letter-spacing=".25"
          text-anchor="middle" dominant-baseline="middle" transform="rotate({{ $rlab['rot'] }} {{ $rlab['x'] }} {{ $rlab['y'] }})">{{ $rlab['text'] ?? \App\Services\Survey\PlanAccessRoad::LABEL }}</text>
  @endforeach
@endif
