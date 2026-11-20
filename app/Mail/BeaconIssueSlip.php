<?php

namespace App\Mail;

use App\Models\Survey\SurveyBeaconRegister;
use App\Models\Survey\SurveyBeaconRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The Beacon Issue Slip, emailed to the surveyor when the SG issues a request (user, 2026-11-19: "sent to the
 * email of the surveyor"; email only). The surveyor can still print it from the portal. Not queued: no queue
 * worker is guaranteed (see SurveyCompanyLoginDetails).
 */
class BeaconIssueSlip extends Mailable
{
    use Queueable;

    public function __construct(public SurveyBeaconRequest $request, public string $slipUrl)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Beacon Issue Slip {$this->request->request_no}");
    }

    public function content(): Content
    {
        $q = $this->request->loadMissing('lines');
        $ranges = $q->lines->map(fn ($line) => [
            'range' => $line->issued_range,
            'count' => SurveyBeaconRegister::parseRange($line->beacon_from, $line->beacon_to)['count'] ?? 1,
        ]);

        return new Content(view: 'email.beacon_issue_slip', with: [
            'q' => $q,
            'ranges' => $ranges,
            'total' => $ranges->sum('count'),
            'issued' => optional($q->lines->first()?->issue_date ?? $q->reviewed_at)->format('d/m/Y'),
            'slipUrl' => $this->slipUrl,
        ]);
    }
}
