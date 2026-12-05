<?php

namespace App\Services\Survey;

use App\Http\Controllers\Survey\BeaconRegisterController;
use App\Models\Cadastral\CadastralSurveyJob;
use App\Models\Survey\SurveyBeaconRegister;
use App\Models\Survey\SurveyBeaconRequest;
use App\Models\Survey\SurveyorPortalAccount;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

/**
 * A beacon request's life (CR 03112026 items 19-21 + the Cadastral I to S): submit, the SG reviews and
 * issues the next numbers or rejects, the requester accepts. Issuing goes through the Beacon Register's
 * own save, so a request gets the same pool, checks and duplicate guard as the Issue window.
 */
class BeaconRequests
{
    /** Kept for reference only: requests have no upper limit since 2026-11-19 (user: "it should be free"). */
    public const MAX_QUANTITY = 1000;

    public function __construct(private SurveyorPortalNotifier $notify, private ItsBeacons $itsBeacons)
    {
    }

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    private function create(array $values): SurveyBeaconRequest
    {
        // Two requests at the same moment can take one number; the unique index refuses the second.
        for ($try = 1; ; $try++) {
            try {
                return SurveyBeaconRequest::create($values + ['request_no' => SurveyBeaconRequest::nextNumber(), 'status' => SurveyBeaconRequest::SUBMITTED]);
            } catch (QueryException $e) {
                if ($try >= 3 || ! str_contains($e->getMessage(), 'ux_survey_beacon_requests_no')) throw $e;
            }
        }
    }

    /**
     * The Job Nos this portal account may quote on a beacon request (Survey Update 5b, user 2026-11-10):
     * public Computation Files commissioned to its surveyors-list entry (SURV-JOB-...), and Cadastral survey
     * jobs assigned to its SURCON entry (private). Keyed by Job No, with the property to fill in.
     *
     * @return array<string, array{kind:string, label:string, plot_no:?string, district:?string, lga:?string}>
     */
    public function jobChoices(SurveyorPortalAccount $a): array
    {
        $out = [];
        if ($a->surveyors_list_id && \Illuminate\Support\Facades\Schema::connection('sqlsrv')->hasColumn('survey_computation_files', 'job_no')) {
            $files = \App\Models\Survey\SurveyComputationFile::query()->whereNotNull('job_no')->where('surveyors_list_id', $a->surveyors_list_id)
                ->orderByDesc('id')->get(['job_no', 'computation_no', 'file_number', 'plot_no', 'district', 'lga']);
            foreach ($files as $f) {
                $out[$f->job_no] = ['kind' => 'Public', 'label' => trim($f->job_no . ' · ' . $f->computation_no . ($f->file_number ? ' · ' . $f->file_number : '')),
                    'plot_no' => $f->plot_no, 'district' => $f->district, 'lga' => $f->lga, 'file_number' => $f->file_number];
            }
        }
        if ($a->cadastral_surveyor_id) {
            $jobs = CadastralSurveyJob::query()->whereNotNull('job_number')->where('cadastral_surveyor_id', $a->cadastral_surveyor_id)
                ->whereNotIn('status', ['Cancelled', 'Rejected'])->orderByDesc('id')->get(['job_number', 'file_number', 'prop_plot', 'prop_district', 'prop_lga']);
            foreach ($jobs as $j) {
                $out[$j->job_number] ??= ['kind' => 'Private', 'label' => trim($j->job_number . ($j->file_number ? ' · ' . $j->file_number : '')),
                    'plot_no' => $j->prop_plot, 'district' => $j->prop_district, 'lga' => $j->prop_lga, 'file_number' => $j->file_number];
            }
        }

        return $out;
    }

    /** From the portal. @param array{layout_type:string, request_type:string, quantity:int, amount_paid:string, payment_date:string, job_name:?string, plot_no:?string, district:?string, lga:?string, latitude:?float, longitude:?float, remarks:?string} $data */
    public function fromPortal(SurveyorPortalAccount $account, array $data, ?UploadedFile $paymentEvidence = null): SurveyBeaconRequest
    {
        $evidencePath = null;
        try {
            $request = $this->db()->transaction(function () use ($account, $data, $paymentEvidence, &$evidencePath) {
                // A resend after a network error made BRQ-2026-0006/0007 (user, 2026-11-29). The account row is
                // locked so two sends queue here, and the second finds the first.
                $this->db()->table('surveyor_portal_accounts')->where('id', $account->id)->lockForUpdate()->first(['id']);
                if ($same = $this->recentSame($account, $data)) {
                    throw new DuplicateBeaconRequest($same);
                }
                $request = $this->create($data + [
                    'source' => SurveyBeaconRequest::SOURCE_PORTAL,
                    'surveyor_portal_account_id' => $account->id,
                    'company_id' => $account->company_id,
                    'company_name' => $account->company_name,
                    'surveyor_name' => $account->name,
                    'surveyor_phone' => $account->phone,
                    'location' => $this->location($data['district'] ?? null, $data['lga'] ?? null),
                ]);
                // Optional on a Public request (user, 2026-11-19): no file, nothing stored.
                if ($paymentEvidence) {
                    $extension = $paymentEvidence->guessExtension();
                    $evidencePath = $paymentEvidence->storeAs(
                        "surveyor_portal/beacon_requests/{$request->id}",
                        Str::uuid() . ($extension ? ".{$extension}" : ''),
                        'local'
                    );
                    if (! $evidencePath) {
                        throw new \RuntimeException('The payment evidence could not be stored.');
                    }
                    $request->payment_evidence_path = $evidencePath;
                    $request->save();
                }

                return $request;
            });
        } catch (\Throwable $e) {
            if ($evidencePath) {
                Storage::disk('local')->delete($evidencePath);
            }
            throw $e;
        }
        $this->notify->requestSubmitted($request);

        return $request;
    }

    /** The account's request with the same details sent in the last 10 minutes, if any. */
    private function recentSame(SurveyorPortalAccount $account, array $data): ?SurveyBeaconRequest
    {
        $q = SurveyBeaconRequest::query()
            ->where('surveyor_portal_account_id', $account->id)
            ->where('source', SurveyBeaconRequest::SOURCE_PORTAL)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->where('quantity', (int) $data['quantity']);
        foreach (['request_type', 'layout_type', 'job_no', 'plot_no', 'tp_no', 'district', 'lga', 'payment_date'] as $k) {
            filled($data[$k] ?? null) ? $q->where($k, $data[$k]) : $q->whereNull($k);
        }
        filled($data['amount_paid'] ?? null) ? $q->where('amount_paid', round((float) $data['amount_paid'], 2)) : $q->whereNull('amount_paid');

        return $q->orderByDesc('id')->first();
    }

    /** From a Cadastral I to S: the job's surveyor, firm and location. Cadastral's I to S are private. */
    public function fromCadastralJob(CadastralSurveyJob $job, int $quantity, ?string $remarks): SurveyBeaconRequest
    {
        if (! $job->surveyor_name) {
            throw ValidationException::withMessages(['quantity' => 'Assign a surveyor to the job first.']);
        }
        $company = $job->firm_name
            ? $this->db()->table('survey_companies')->whereRaw('UPPER(name) = ?', [mb_strtoupper(trim($job->firm_name))])->first(['id', 'name'])
            : null;

        $request = $this->db()->transaction(fn () => $this->create([
            'source' => SurveyBeaconRequest::SOURCE_CADASTRAL,
            'cadastral_survey_job_id' => $job->id,
            'layout_type' => 'Private',
            'company_id' => $company->id ?? null,
            'company_name' => $company->name ?? ($job->firm_name ?: null),
            'surveyor_name' => $job->surveyor_name,
            'surveyor_phone' => $job->surveyor?->phone,
            'job_name' => $job->its_number ?: $job->job_number,
            // The Job No quoted on every request (Survey Update 5b): here, the job it is raised from.
            'job_no' => $job->job_number,
            'quantity' => $quantity,
            'plot_no' => $job->prop_plot,
            'district' => $job->prop_district,
            'lga' => $job->prop_lga,
            'location' => $this->location($job->prop_district, $job->prop_lga),
            'remarks' => $remarks,
        ]));
        $this->notify->requestSubmitted($request);

        return $request;
    }

    /**
     * The SG issues the numbers. Public takes the next numbers from the pool; Private is the company's
     * letters + serial (B0001, AB0001), as on Issue Beacon No, with the letters and start serial from the
     * SG's window. The old A + serial + letters shape (A0001B) is legacy and no longer issued.
     *
     * @param array{letters?:?string, start?:?int, company_choice?:?string, company_other?:?string, issue_date?:?string} $input
     */
    public function issue(SurveyBeaconRequest $request, array $input): SurveyBeaconRequest
    {
        // Public: load the next prefix first if the pool is short (outside the transaction; 2026-12-01).
        if ($request->layout_type === 'Government') BeaconPool::ensure((int) $request->quantity);

        $request = $this->db()->transaction(function () use ($request, $input) {
            $q = SurveyBeaconRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($q->status !== SurveyBeaconRequest::SUBMITTED) {
                throw ValidationException::withMessages(['issue' => "{$q->request_no} is already {$q->status}."]);
            }

            $entries = app(BeaconRegisterController::class)->issueGroups($this->split($this->group($q, $input)), $input['issue_date'] ?? now()->toDateString());
            SurveyBeaconRegister::whereIn('id', array_map(fn ($e) => $e->id, $entries))->update(['survey_beacon_request_id' => $q->id]);

            $numbers = [];
            foreach ($entries as $e) {
                foreach ($e->numbers()->get(['beacon_no', 'beacon_series', 'beacon_seq']) as $n) {
                    $numbers[] = ['no' => $n->beacon_no, 'series' => $n->beacon_series, 'seq' => (int) $n->beacon_seq];
                }
            }
            if ($q->cadastral_survey_job_id) {
                $this->itsBeacons->attach($numbers, 'cadastral_survey_job_id', (int) $q->cadastral_survey_job_id);
            }

            $q->update([
                'status' => SurveyBeaconRequest::ISSUED,
                'issued_numbers' => mb_substr(implode(', ', array_map(fn ($e) => $e->issued_range, $entries)), 0, 500),
                'company_id' => $entries[0]->company_id ?? $q->company_id,
                'company_name' => $entries[0]->company_name ?? $q->company_name,
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
            ]);

            return $q;
        });
        Log::info('Survey beacon request issued', ['request' => $request->request_no, 'numbers' => $request->issued_numbers, 'by' => Auth::id()]);
        $this->notify->requestIssued($request, $this->slipEmail($request, $input['slip_email'] ?? null));

        return $request;
    }

    /**
     * The email typed on Issue Beacons when the surveyor's account had none (user, 2026-11-20). It is kept on the
     * account, so the next issue does not ask again, unless another surveyor account already uses it; the slip
     * goes to it either way.
     */
    private function slipEmail(SurveyBeaconRequest $request, ?string $typed): ?string
    {
        $email = mb_strtolower(trim((string) $typed));
        $account = $request->account;
        if ($email === '' || ! $account || trim((string) $account->email) !== '') {
            return null;
        }
        $taken = $account->newQuery()->where('id', '<>', $account->id)->where('email', $email)->exists();
        if (! $taken) {
            $account->forceFill(['email' => $email])->save();
            Log::info('MLPP-SG surveyor email added on Issue Beacons', ['account' => $account->id, 'request' => $request->request_no, 'email' => $email, 'by' => Auth::id()]);
            $request->setRelation('account', $account);
        }

        return $email;
    }

    public function reject(SurveyBeaconRequest $request, string $note): SurveyBeaconRequest
    {
        $request = $this->db()->transaction(function () use ($request, $note) {
            $q = SurveyBeaconRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($q->status !== SurveyBeaconRequest::SUBMITTED) {
                throw ValidationException::withMessages(['issue' => "{$q->request_no} is already {$q->status}."]);
            }
            $q->update(['status' => SurveyBeaconRequest::REJECTED, 'review_note' => $note, 'reviewed_by' => Auth::id(), 'reviewed_at' => now()]);

            return $q;
        });
        $this->notify->requestRejected($request);

        return $request;
    }

    /** Soft-delete a Submitted or Rejected request. Issued numbers live in the Beacon Register, so those requests stay. */
    public function delete(SurveyBeaconRequest $request, string $reason): SurveyBeaconRequest
    {
        return $this->db()->transaction(function () use ($request, $reason) {
            $q = SurveyBeaconRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! in_array($q->status, [SurveyBeaconRequest::SUBMITTED, SurveyBeaconRequest::REJECTED], true) || $q->lines()->exists()) {
                throw ValidationException::withMessages(['request' => "{$q->request_no} is {$q->status} with beacon numbers, so it cannot be deleted."]);
            }
            $q->update(['review_note' => mb_substr(trim('Deleted: ' . $reason . ($q->review_note ? " | {$q->review_note}" : '')), 0, 1000)]);
            $q->loadMissing('account');
            $q->delete();
            // The requester is told, with the reason (Kunle, 2026-12-02).
            $this->notify->requestDeleted($q, $reason);

            return $q;
        });
    }

    public function accept(SurveyBeaconRequest $request): SurveyBeaconRequest
    {
        if ($request->status !== SurveyBeaconRequest::ISSUED) {
            throw ValidationException::withMessages(['accept' => "{$request->request_no} is {$request->status}; only issued beacons can be accepted."]);
        }
        $request->update(['status' => SurveyBeaconRequest::ACCEPTED, 'accepted_at' => now()]);
        $this->notify->requestAccepted($request);

        return $request;
    }

    /** The request as one Issue group. The surveyor is the linked directory entry when there is one. */
    private function group(SurveyBeaconRequest $q, array $input): array
    {
        $choice = 'other';
        if ($q->account?->cadastral_surveyor_id) {
            $choice = 'surcon:' . $q->account->cadastral_surveyor_id;
        } elseif ($q->account?->surveyors_list_id) {
            $choice = 'staff:' . $q->account->surveyors_list_id;
        } elseif ($q->cadastral_survey_job_id && ($id = CadastralSurveyJob::whereKey($q->cadastral_survey_job_id)->value('cadastral_surveyor_id'))) {
            $choice = 'surcon:' . $id;
        }

        $group = [
            'layout_type'         => $q->layout_type,
            'surveyor_choice'     => $choice,
            'surveyor_name_other' => $choice === 'other' ? $q->surveyor_name : null,
            'prop_plot'           => $q->plot_no,
            'prop_district'       => $q->district ? ['Other'] : [],
            'prop_district_other' => $q->district,
            'prop_lga'            => $q->lga ? [$q->lga] : [],
            'prop_state'          => $q->district || $q->lga ? 'Kano' : null,
        ];

        if ($q->layout_type === 'Government') {
            return $group + ['count' => $q->quantity];
        }

        $letters = strtoupper(trim((string) ($input['letters'] ?? '')));
        $start = (int) ($input['start'] ?? 0);
        if (! preg_match('/^[A-Z]{1,3}$/', $letters)) {
            throw ValidationException::withMessages(['letters' => 'Enter the letters, one to three.']);
        }
        if ($start < 1 || $start + $q->quantity - 1 > BeaconPool::MAX_SEQ) {
            throw ValidationException::withMessages(['start' => 'Enter a start serial that fits ' . $q->quantity . ' beacons up to 9999.']);
        }

        $number = fn (int $seq) => $letters . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        $company = trim((string) ($input['company_choice'] ?? ''));
        if ($company === '' && $q->company_id) $company = (string) $q->company_id;
        $other = trim((string) ($input['company_other'] ?? ''));
        if ($company === '' && $q->company_name) { $company = 'other'; $other = $q->company_name; }
        // The letters are not typed (user, 2026-12-04): a registered company issues under its own prefix only; Other
        // (specify), or a company with no prefix yet, takes one from the beacon prefix lookup.
        $own = ctype_digit($company)
            ? strtoupper(trim((string) \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('survey_companies')->where('id', (int) $company)->value('beacon_letters')))
            : '';
        if ($own !== '' && $own !== $letters) {
            throw ValidationException::withMessages(['letters' => "This company's prefix is {$own}; its beacons are issued under {$own}."]);
        }
        $registry = app(\App\Services\Survey\SurveyCompanyRegistry::class);
        if ($own === '' && $registry->prefixLookupInstalled()
            && ! \Illuminate\Support\Facades\DB::connection('sqlsrv')->table('survey_company_beacon_prefixes')->where('prefix', $letters)->exists()) {
            throw ValidationException::withMessages(['letters' => "{$letters} is not on the beacon prefix list. Pick one from the drop-down."]);
        }

        return $group + [
            'beacon_from'    => $number($start),
            'beacon_to'      => $q->quantity > 1 ? $number($start + $q->quantity - 1) : null,
            'company_choice' => $company,
            'company_other'  => $other,
        ];
    }

    /**
     * One register line holds at most SurveyBeaconRegister::MAX_RANGE numbers; a larger request (no limit since
     * 2026-11-19) is issued as consecutive lines: 2,500 Public = 1,000 + 1,000 + 500; Private AB0001-AB2500 =
     * AB0001-AB1000, AB1001-AB2000, AB2001-AB2500.
     *
     * @return array<int, array>
     */
    private function split(array $group): array
    {
        $max = SurveyBeaconRegister::MAX_RANGE;
        if (isset($group['count'])) {
            $out = [];
            for ($left = (int) $group['count']; $left > 0; $left -= $max) {
                $out[] = ['count' => min($max, $left)] + $group;
            }

            return $out;
        }
        $from = SurveyBeaconRegister::parseBeacon($group['beacon_from'] ?? null);
        $to = SurveyBeaconRegister::parseBeacon($group['beacon_to'] ?? null);
        if (! $from || ! $to || $to['n'] - $from['n'] + 1 <= $max) {
            return [$group];
        }
        $number = fn (int $n) => $from['prefix'] . str_pad((string) $n, $from['width'], '0', STR_PAD_LEFT) . $from['suffix'];
        $out = [];
        for ($start = $from['n']; $start <= $to['n']; $start += $max) {
            $end = min($to['n'], $start + $max - 1);
            $out[] = ['beacon_from' => $number($start), 'beacon_to' => $end > $start ? $number($end) : null] + $group;
        }

        return $out;
    }

    /**
     * What issuing this request would give, nothing taken: one row per register line (<= MAX_RANGE). Public reads the
     * next free pool numbers; Private uses the letters and start serial typed in the pop-up.
     *
     * @return array{ranges: array<int, array{range:string, count:int}>, total:int, short:int}
     */
    public function preview(SurveyBeaconRequest $q, array $input): array
    {
        $rows = [];
        if ($q->layout_type === 'Government') {
            BeaconPool::ensure((int) $q->quantity);   // a request past the loaded prefixes loads the next one (2026-12-01)
            $peek = BeaconPool::peek((int) $q->quantity);
            $run = null;
            foreach ($peek['numbers'] as $shown) {
                $b = SurveyBeaconRegister::parseBeacon($shown);
                if ($run && $b && $b['series'] === $run['series'] && $b['n'] === $run['to'] + 1 && $run['count'] < SurveyBeaconRegister::MAX_RANGE) {
                    $run['to'] = $b['n']; $run['toNo'] = $shown; $run['count']++;
                    continue;
                }
                if ($run) $rows[] = $run;
                $run = $b ? ['series' => $b['series'], 'to' => $b['n'], 'fromNo' => $shown, 'toNo' => $shown, 'count' => 1] : null;
            }
            if ($run) $rows[] = $run;
            $rows = array_map(fn ($r) => ['range' => $r['count'] > 1 ? $r['fromNo'] . ' → ' . $r['toNo'] : $r['fromNo'], 'count' => $r['count']], $rows);
        } else {
            foreach ($this->split($this->group($q, $input)) as $g) {
                $count = SurveyBeaconRegister::parseRange($g['beacon_from'], $g['beacon_to'] ?? null)['count'] ?? 1;
                $rows[] = ['range' => SurveyBeaconRegister::display($g['beacon_from']) . (! empty($g['beacon_to']) ? ' → ' . SurveyBeaconRegister::display($g['beacon_to']) : ''), 'count' => $count];
            }
        }
        $total = array_sum(array_column($rows, 'count'));

        return ['ranges' => $rows, 'total' => $total, 'short' => max(0, (int) $q->quantity - $total)];
    }

    private function location(?string $district, ?string $lga): ?string
    {
        // Location is district + LGA (+ state); the plot number never goes in it.
        return implode(', ', array_filter([$district, $lga])) ?: null;
    }
}
