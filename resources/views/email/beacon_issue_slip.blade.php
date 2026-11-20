{{-- The Beacon Issue Slip by email (user, 2026-11-19). One table, inline styles, no images, as the portal login email. --}}
@php $row = 'padding:6px 10px;border:1px solid #e2e8f0;font-size:13px;'; $lbl = $row . 'background:#f8fafc;color:#475569;font-weight:700;width:34%;'; @endphp
<table width="100%" cellpadding="0" cellspacing="0" border="0"
    style="background-color:#f5f7fa;padding:24px 12px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','Helvetica Neue',Arial,sans-serif;">
    <tr>
        <td align="center">
            <table width="100%" cellpadding="0" cellspacing="0" border="0"
                style="max-width:600px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;">
                <tr>
                    <td style="padding:20px 28px;background:#f8fafc;border-bottom:1px solid #e2e8f0;text-align:center;">
                        <div style="font-size:18px;font-weight:800;color:#0f172a;letter-spacing:0.02em;">KN-MLPP-SG Portal</div>
                        <div style="margin-top:4px;font-size:11px;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;color:#64748b;">Beacon Issue Slip</div>
                    </td>
                </tr>
                <tr>
                    <td style="padding:24px 28px;">
                        <p style="margin:0 0 14px;font-size:15px;color:#0f172a;">Hello <strong>{{ $q->surveyor_name }}</strong>,</p>
                        <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#475569;">
                            The Office of the Surveyor General has issued the beacons for request <strong>{{ $q->request_no }}</strong>.
                            Open the request on the portal to accept them; you can print this slip there at any time.
                        </p>
                        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 16px;">
                            <tr><td style="{{ $lbl }}">Request No.</td><td style="{{ $row }}">{{ $q->request_no }}</td></tr>
                            <tr><td style="{{ $lbl }}">Date Issued</td><td style="{{ $row }}">{{ $issued ?: '—' }}</td></tr>
                            <tr><td style="{{ $lbl }}">Type</td><td style="{{ $row }}">{{ $q->type_label }}</td></tr>
                            <tr><td style="{{ $lbl }}">Number of Beacons</td><td style="{{ $row }}">{{ number_format($total) }}</td></tr>
                            <tr><td style="{{ $lbl }}">Company</td><td style="{{ $row }}">{{ $q->company_name ?: '—' }}</td></tr>
                            <tr><td style="{{ $lbl }}">Job No.</td><td style="{{ $row }}">{{ $q->job_no ?: '—' }}</td></tr>
                            <tr><td style="{{ $lbl }}">Plot No. / TP No.</td><td style="{{ $row }}">{{ $q->plot_no ?: '—' }} / {{ $q->tp_no ?: '—' }}</td></tr>
                            <tr><td style="{{ $lbl }}">District / LGA</td><td style="{{ $row }}">{{ $q->district ?: '—' }} / {{ $q->lga ? mb_strtoupper($q->lga) : '—' }}</td></tr>
                        </table>
                        <div style="font-size:13px;font-weight:800;color:#0f172a;margin:0 0 6px;">Beacon Numbers</div>
                        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 20px;">
                            <tr><td style="{{ $lbl }}width:10%;">S/N</td><td style="{{ $lbl }}width:65%;">Range</td><td style="{{ $lbl }}width:25%;">Count</td></tr>
                            @foreach ($ranges as $r)
                                <tr><td style="{{ $row }}">{{ $loop->iteration }}</td><td style="{{ $row }}font-weight:700;">{{ $r['range'] }}</td><td style="{{ $row }}">{{ number_format($r['count']) }}</td></tr>
                            @endforeach
                        </table>
                        <table cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 6px;">
                            <tr><td style="border-radius:8px;background:#0b3a7e;">
                                <a href="{{ $slipUrl }}" style="display:inline-block;padding:11px 22px;font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;">Open and print the slip</a>
                            </td></tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td style="padding:14px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:11px;color:#94a3b8;text-align:center;">
                        Office of the Surveyor General, Kano State. This email was sent by the KN-MLPP-SG Portal.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
