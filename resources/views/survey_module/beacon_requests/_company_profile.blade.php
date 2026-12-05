{{-- View profile on Registrations > Companies (2026-11-30): loaded into the Company Profile pop-up. --}}
@php
    $statusLabel = ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Not approved', 'suspended' => 'Suspended'][$status] ?? $status;
    $loginLabel = $login ? $login->username . ' · ' . (['active' => 'Active', 'suspended' => 'Suspended'][$login->status] ?? $login->status) . ($login->must_change_password ? ' · must change password at the next sign-in' : '') : 'None yet (Issue sign-in slip makes one)';
    $rows = [
        'Company' => $c->name,
        'Beacon prefix' => $c->beacon_letters,
        'RC No.' => $c->company_rc_no,
        'Phone' => $c->phone,
        'Email' => $c->email,
        'Address' => \App\Services\Cadastral\CadastralAddress::personAddress($c, 'addr_'),
        'Status' => $statusLabel . ($c->review_note ? ' — ' . $c->review_note : ''),
        'Portal login' => $status === 'approved' || $login ? $loginLabel : null,
        'Registered' => $c->created_at ? \Illuminate\Support\Carbon::parse($c->created_at)->format('d/m/Y H:i') : null,
    ];
    $labels = \App\Services\Survey\SurveyCompanyAdmin::WORK + \App\Services\Survey\SurveyorAccountAdmin::WORK;
@endphp
<div style="margin-bottom:12px;">
    <p style="font-size:16px;font-weight:700;margin:0;">{{ $c->name }}</p>
    <p class="helper-text" style="margin:2px 0 0;">{{ $c->beacon_letters ? 'Prefix ' . $c->beacon_letters . ' · ' : '' }}{{ $statusLabel }}</p>
</div>
<table style="width:100%;border-collapse:collapse;font-size:13px;">
    @foreach ($rows as $label => $value)
        <tr style="border-top:1px solid #f1f5f9;">
            <td style="padding:6px 8px 6px 0;color:#64748b;width:38%;vertical-align:top;">{{ $label }}</td>
            <td style="padding:6px 0;vertical-align:top;overflow-wrap:anywhere;">{{ ($value ?? '') !== '' ? $value : '—' }}</td>
        </tr>
    @endforeach
</table>
<p style="font-weight:700;margin:14px 0 6px;">Surveyors ({{ $surveyors->count() }})</p>
@if ($surveyors->isEmpty())
    <p class="helper-text" style="margin:0;">No surveyor is registered under this company.</p>
@else
    <table style="width:100%;border-collapse:collapse;font-size:13px;">
        <tr style="color:#64748b;text-align:left;"><th style="padding:4px 8px 4px 0;">S/N</th><th style="padding:4px 8px 4px 0;">Name</th><th style="padding:4px 8px 4px 0;">Surveyor ID</th><th style="padding:4px 8px 4px 0;">Phone</th><th style="padding:4px 0;">Status</th></tr>
        @foreach ($surveyors as $s)
            <tr style="border-top:1px solid #f1f5f9;">
                <td style="padding:5px 8px 5px 0;">{{ $loop->iteration }}</td>
                <td style="padding:5px 8px 5px 0;">{{ $s->name }}</td>
                <td style="padding:5px 8px 5px 0;white-space:nowrap;">{{ $s->surveyor_id_no ?: $s->registration_id }}</td>
                <td style="padding:5px 8px 5px 0;white-space:nowrap;">{{ $s->phone ?: '—' }}</td>
                <td style="padding:5px 0;">{{ ['pending' => 'Waiting', 'active' => 'Approved', 'rejected' => 'Not approved', 'suspended' => 'Suspended'][$s->status] ?? $s->status }}</td>
            </tr>
        @endforeach
    </table>
@endif
<p style="font-weight:700;margin:14px 0 6px;">Work</p>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px;">
    @foreach ($labels as $key => $label)
        <div style="border:1px solid #e5e7eb;border-radius:8px;padding:8px 10px;">
            <div style="font-size:18px;font-weight:700;">{{ number_format($work[$key] ?? 0) }}</div>
            <div class="helper-text" style="margin:0;">{{ $label }}</div>
        </div>
    @endforeach
</div>
@if (! $work)
    <p class="helper-text" style="margin-top:8px;">No surveyors or work yet, so this company can be deleted.</p>
@else
    <p class="helper-text" style="margin-top:8px;">This company has surveyors or work, so it can be suspended but not deleted.</p>
@endif
