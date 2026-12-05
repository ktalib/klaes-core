{{-- One page of a By issue row's beacon numbers (numberRows, user 2026-11-20), in the issue row's columns. Each number
     carries its own line's details. The amount covers the whole line, so it is not repeated on each beacon. --}}
@php
    $userName = fn ($u) => $u ? trim($u->first_name . ' ' . $u->last_name) : null;
    $coord = fn ($v) => $v !== null ? rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') : '—';
@endphp
@foreach ($numbers as $n)
    @php $line = $n->register; @endphp
    <tr class="br-num-row">
        <td class="br-num-sn">{{ $rowSn }}.{{ $numbers->firstItem() + $loop->index }}</td>
        <td style="white-space:nowrap;">{{ $line->layout_type_label ?: '—' }}</td>
        <td style="white-space:nowrap;">@forelse ($line->fileNumberList() as $fno)<div>{{ $fno }}</div>@empty — @endforelse</td>
        <td>{{ $line->register_no ?: '—' }}</td>
        <td style="white-space:nowrap;"><span class="br-num-no">{{ \App\Models\Survey\SurveyBeaconRegister::display($n->beacon_no) }}</span></td>
        <td>1</td>
        <td>{{ $line->plan_no ?: '—' }}</td>
        <td>{{ $line->company_name ?: '—' }}</td><td>{{ $line->surveyor_name ?: '—' }}</td>
        <td>{{ $line->surveyor_registration ?: '—' }}</td>
        <td>{{ $line->prop_plot ?: '—' }}</td>
        <td>{{ $line->resolvedDistrict('prop_') ?: '—' }}</td>
        <td>{{ mb_strtoupper((string) \App\Support\AddressBuilder::resolve($line->prop_lga)) ?: '—' }}</td>
        <td>{{ $line->resolvedStreet('prop_') ?: '—' }}</td>
        <td style="white-space:nowrap;">{{ $coord($line->coord_x) }}</td>
        <td style="white-space:nowrap;">{{ $coord($line->coord_y) }}</td>
        <td style="white-space:nowrap;">{{ $coord($n->coord_z ?? $line->coord_z) }}</td>
        <td>{{ $line->teller_no ?: '—' }}</td>
        <td style="text-align:right;color:var(--gray-400);">—</td>
        <td style="white-space:nowrap;">{{ optional($line->date_received)->format('d/m/Y') ?: '—' }}</td>
        <td style="white-space:nowrap;">{{ $userName($line->creator) ?: '—' }}</td>
        <td style="white-space:nowrap;">{{ $line->issue_date->format('d/m/Y') }}</td>
        <td></td>
        <td></td>
    </tr>
@endforeach
