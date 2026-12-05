{{-- Coordinate Register rows, fetched a group at a time (CoordinateRegisterController::groupRows) and numbered
     under the group's own S/N (6.1, 6.2), as the Beacon Register's groups are (user, 2026-11-20). --}}
@php
    use App\Http\Controllers\Survey\CoordinateRegisterController as CR;

    $svItem = 'flex items-center gap-2 w-full px-3 py-2 text-sm text-left text-gray-700 hover:bg-gray-50';
    $colours = ['its' => 'pink', 'private' => 'yellow', 'beacon' => 'blue', 'control' => 'purple', 'lpkn' => 'green'];
    $chip = fn ($label, $c) => '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-' . $c . '-100 text-' . $c . '-800">' . e($label) . '</span>';
    // Coordinates as surveyors write them (Kunle, 2026-11-18): X before Y, no thousands commas.
    $n = fn ($v) => $v === null ? '—' : number_format((float) $v, 3, '.', '');
@endphp
@foreach ($points as $p)
    @php
        $open = match ($p->source) {
            'its'     => route('survey-module.gkn.coordinates.show', $p->link),
            'private' => route('survey-module.workflow.private.coordinates.show', $p->link),
            'beacon'  => route('survey-module.workflow.beacon-register.index', ['q' => $p->point_id]),
            'control' => route('survey-module.workflow.control-points.index', ['q' => $p->point_id]),
            'lpkn'    => route('survey-module.records.lpkn.coordinates', ['layout' => $p->link]),
            default   => null,
        };
    @endphp
    <tr>
        <td>{{ $groupNo }}.{{ $rowStart + $loop->index }}</td>
        <td>{!! $chip(CR::SOURCES[$p->source] ?? $p->source, $colours[$p->source] ?? 'gray') !!}</td>
        <td>
            <strong>{{ $p->point_id }}</strong>
            {{-- An issued beacon is Pending until it is used; its coordinates then fill in (user, 2026-11-20). --}}
            @if ($p->source === 'beacon')
                <span style="display:block;font-size:12px;color:var(--gray-500);">{{ CR::LAYOUTS[$p->layout_type] ?? '' }}{{ isset(CR::LAYOUTS[$p->layout_type]) ? ' · ' : '' }}@if ($p->beacon_state === 'used')<span style="color:#15803d;font-weight:600;">Used</span>@else<span style="color:#b45309;font-weight:600;">Pending</span>@endif</span>
            @endif
        </td>
        @if ($p->source === 'beacon' && $p->easting === null && $p->northing === null)
            <td colspan="2" style="text-align:center;color:#b45309;font-size:13px;white-space:nowrap;" title="The coordinates fill in when the beacon is used">Pending</td>
        @else
            <td style="text-align:right;font-family:monospace;">{{ $n($p->easting) }}</td>
            <td style="text-align:right;font-family:monospace;">{{ $n($p->northing) }}</td>
        @endif
        <td style="text-align:right;font-family:monospace;">{{ $n($p->elevation) }}</td>
        <td style="font-family:monospace;">{{ $p->file_number ?: '—' }}</td>
        <td>{{ $p->reference ?: '—' }}</td>
        <td>{{ $p->recorded_at ? \Illuminate\Support\Carbon::parse($p->recorded_at)->format('d M Y') : '—' }}</td>
        <td>
            @if ($open)
                <div class="inline-block text-left" x-data="{ open: false, top: 0, left: 0 }" @keydown.escape.window="open = false">
                    <button type="button" x-ref="btn" title="Actions" aria-label="Actions"
                            @click.stop="const r = $refs.btn.getBoundingClientRect(); top = r.bottom + 4; left = Math.max(8, r.right - 224); open = !open"
                            class="inline-flex items-center justify-center w-8 h-8 rounded-full text-gray-600 hover:bg-gray-100">
                        <i data-lucide="more-vertical" class="w-5 h-5"></i>
                    </button>
                    <div x-show="open" x-cloak @click.outside="open = false" @scroll.window="open = false"
                         :style="'top:' + top + 'px; left:' + left + 'px'"
                         class="fixed z-50 w-56 rounded-lg border border-gray-200 bg-white shadow-lg py-1">
                        <a href="{{ $open }}" class="{{ $svItem }}"><i data-lucide="external-link" class="w-4 h-4 text-gray-500"></i> Open in {{ CR::SOURCES[$p->source] }}</a>
                    </div>
                </div>
            @endif
        </td>
    </tr>
@endforeach
