<?php

namespace App\Services\Survey;

use App\Models\Sdi\SdiMapRequest;
use App\Models\SmsSetting;
use App\Models\Survey\SurveyBeaconRequest;
use App\Models\Survey\SurveyorPortalAccount;
use App\Models\Survey\SurveyorPortalNotification;
use App\Models\User;
use App\Services\Sms\KlaesSmsDispatcher;
use App\Services\SurveyorPortalSettings;
use App\Services\UserNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Who hears what on the surveyor portal (CR 03112026 items 18-21). The SG is every active holder of
 * the Survey - SG role, told on the staff bell; a surveyor is
 * told in the portal and by SMS; a Cadastral officer who asked is told on the staff bell.
 *
 * Telling people must never undo the work, so everything here runs after commit and swallows failures.
 * The SMS messages ship switched off, like every message in config/klaes_sms.php.
 */
class SurveyorPortalNotifier
{
    public const SG_ROLE = 'Survey - SG';

    public function __construct(
        private UserNotificationService $bell,
        private KlaesSmsDispatcher $sms,
        private SurveyorPortalSettings $portalSettings
    ) {
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    public function surveyorGenerals()
    {
        return User::query()
            ->whereRaw("',' + REPLACE(ISNULL(assign_role, ''), ', ', ',') + ',' LIKE ?", ['%,' . self::SG_ROLE . ',%'])
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
            ->get(['id', 'first_name', 'last_name', 'phone_number']);
    }

    private function afterCommit(callable $work): void
    {
        DB::connection('sqlsrv')->afterCommit(function () use ($work) {
            try {
                $work();
            } catch (\Throwable $e) {
                Log::warning('Surveyor portal: a notice could not be sent', ['error' => $e->getMessage()]);
            }
        });
    }

    private function toSg(string $title, string $body, string $path): void
    {
        foreach ($this->surveyorGenerals() as $sg) {
            $this->bell->create((int) $sg->id, 'survey_beacon_request', $title, $body, ['open_path' => $path], ['module' => 'survey']);
        }
    }

    private function toAccount(SurveyorPortalAccount $a, string $title, string $body, ?string $link, ?string $smsKey, array $tokens, string $dedupe): void
    {
        SurveyorPortalNotification::create(['surveyor_portal_account_id' => $a->id, 'title' => $title, 'body' => $body, 'link' => $link]);
        if ($smsKey) {
            $this->sms->queue($smsKey, $a->phone, $tokens, ['dedupe_key' => $dedupe, 'phone_confirmed' => true]);
        }
    }

    public function registered(SurveyorPortalAccount $a): void
    {
        $this->afterCommit(function () use ($a) {
            $this->sms->queue(SmsSetting::KEY_SURVEY_PORTAL_REGISTERED, $a->phone, ['Name' => $a->holder_name, 'Ref' => $a->registration_id],
                ['dedupe_key' => 'kssgof-reg:' . $a->id, 'phone_confirmed' => true]);
            $path = parse_url(route('survey-module.beacon-requests.index', ['tab' => 'registrations']), PHP_URL_PATH) . '?tab=registrations';
            $this->toSg('New surveyor registration', "{$a->holder_name} ({$a->type_label}) registered on the portal and is waiting for approval. {$a->registration_id}.", $path);
            $this->sms->queue(SmsSetting::KEY_SURVEY_PORTAL_REGISTERED_SG, $this->sgPhone(), ['Name' => $a->holder_name, 'Ref' => $a->registration_id],
                ['dedupe_key' => 'kssgof-reg-sg:' . $a->id, 'phone_confirmed' => true]);
        });
    }

    /** A company submitted on the portal: the SG's bell and a text to the SG phone (user, 2026-11-09). */
    public function companyRegistered(\stdClass $company): void
    {
        $this->afterCommit(function () use ($company) {
            $path = parse_url(route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies']), PHP_URL_PATH)
                . '?tab=registrations&registration_tab=companies';
            $rc = trim((string) ($company->company_rc_no ?? ''));
            $this->toSg('New company registration', "{$company->name}" . ($rc !== '' ? " ({$rc})" : '') . ' registered as a survey company and is waiting for approval.', $path);
            $this->sms->queue(SmsSetting::KEY_SURVEY_COMPANY_REGISTERED_SG, $this->sgPhone(), [
                'Company' => $company->name,
                'Rc' => $rc,
            ], ['dedupe_key' => 'kssgof-company-sg:' . $company->id, 'phone_confirmed' => true]);
        });
    }

    /** A Surveyor's Report submitted on the portal: the SG's bell, opening the report (user, 2026-11-09). */
    public function reportSubmitted(\App\Models\Survey\SurveyChangeReport $r, SurveyorPortalAccount $a): void
    {
        $this->afterCommit(function () use ($r, $a) {
            $path = parse_url(route('survey-module.workflow.change-reports.edit', $r), PHP_URL_PATH);
            $where = $r->location ?: trim(implode(', ', array_filter([$r->district, $r->lga])));
            $this->toSg("Surveyor's Report {$r->report_ref} submitted",
                "{$a->holder_name} submitted Surveyor's Report {$r->report_ref}" . ($where ? " for {$where}" : '') . ' on the portal.', $path);
        });
    }

    /** The SG phone from Configurable Entries > Surveyor Portal, the one beacon requests go to. */
    private function sgPhone(): ?string
    {
        return $this->portalSettings->values()['beacon_request_sms_phone'] ?? null;
    }

    public function accountApproved(SurveyorPortalAccount $a): void
    {
        $this->afterCommit(fn () => $this->toAccount($a, 'Account approved', "Your account is active. Your Surveyor ID is {$a->surveyor_id_no}.", null,
            SmsSetting::KEY_SURVEY_PORTAL_ACTIVE, ['Name' => $a->holder_name, 'Ref' => $a->surveyor_id_no], 'kssgof-active:' . $a->id));
    }

    public function accountRejected(SurveyorPortalAccount $a): void
    {
        $this->afterCommit(fn () => $this->sms->queue(SmsSetting::KEY_SURVEY_PORTAL_DECLINED, $a->phone, ['Name' => $a->holder_name, 'Ref' => $a->registration_id],
            ['dedupe_key' => 'kssgof-declined:' . $a->id, 'phone_confirmed' => true]));
    }

    public function companyApproved(\stdClass $company): void
    {
        $this->afterCommit(function () use ($company) {
            SurveyorPortalNotification::create([
                'company_id' => $company->id,
                'title' => 'Company registration confirmed',
                'body' => "{$company->name} can now register surveyors. Its system-assigned beacon prefix is {$company->beacon_letters}.",
                'link' => route('surveyor-portal.register'),
            ]);

            $this->sms->queue(SmsSetting::KEY_SURVEY_COMPANY_APPROVED, $company->phone ?? null, [
                'Company' => $company->name,
                'Prefix' => $company->beacon_letters,
            ], ['dedupe_key' => 'kssgof-company-approved:' . $company->id, 'phone_confirmed' => true]);
        });
    }

    /**
     * Manual Assign Beacon Prefix (user, 2026-12-02: "they should get sms or email"): the company is told its new prefix by
     * SMS, by email and on its portal notices. A failed email is logged; the change stands.
     */
    public function companyPrefixChanged(\stdClass $company, string $old): void
    {
        $this->afterCommit(function () use ($company, $old) {
            $was = $old !== '' ? $old : 'none';
            $body = "{$company->name}'s beacon prefix is now {$company->beacon_letters} (was {$was}). Use {$company->beacon_letters} for new beacons; beacons already issued keep their numbers.";
            SurveyorPortalNotification::create([
                'company_id' => $company->id,
                'title' => 'Beacon prefix changed',
                'body' => $body,
                'link' => null,
            ]);

            $this->sms->queue(SmsSetting::KEY_SURVEY_COMPANY_PREFIX_CHANGED, $company->phone ?? null, [
                'Company' => $company->name,
                'Prefix' => $company->beacon_letters,
                'Old' => $was,
            ], ['dedupe_key' => 'kssgof-company-prefix:' . $company->id . ':' . $company->beacon_letters, 'phone_confirmed' => true]);

            $email = trim((string) ($company->email ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                try {
                    \Illuminate\Support\Facades\Mail::raw("Dear {$company->name},\n\n{$body}\n\nOffice of the Surveyor General, Kano State (KN-MLPP-SG).",
                        fn ($m) => $m->to($email)->subject('KN-MLPP-SG: your beacon prefix is now ' . $company->beacon_letters));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Beacon prefix email not sent', ['company' => $company->id, 'error' => $e->getMessage()]);
                }
            }
        });
    }

    public function requestSubmitted(SurveyBeaconRequest $q): void
    {
        $this->afterCommit(function () use ($q) {
            $path = parse_url(route('survey-module.beacon-requests.index'), PHP_URL_PATH);
            $from = $q->company_name ?: $q->surveyor_name;
            $this->toSg("Beacon request {$q->request_no}", "{$from} asked for {$q->quantity} beacon(s) ({$q->type_label}, {$q->source_label}).", $path);
            $this->sms->queue(SmsSetting::KEY_SURVEY_BEACON_REQUEST, $this->sgPhone(), [
                'Ref' => $q->request_no,
                'Name' => $from,
                'Qty' => (string) $q->quantity,
            ], ['dedupe_key' => 'brq-sg:' . $q->id, 'phone_confirmed' => true]);

            if ($q->account) {
                $this->toAccount($q->account, "Request {$q->request_no} submitted", "Your request for {$q->quantity} beacon(s) has gone to the Surveyor General.",
                    route('surveyor-portal.requests.show', $q), SmsSetting::KEY_SURVEY_BEACON_RECEIVED, ['Ref' => $q->request_no], 'brq-got:' . $q->id);
            }
        });
    }

    public function requestIssued(SurveyBeaconRequest $q, ?string $slipEmail = null): void
    {
        $this->afterCommit(function () use ($q, $slipEmail) {
            if ($q->account) {
                $this->toAccount($q->account, "Beacons ready: {$q->request_no}", "{$q->issued_numbers}. Open the request to accept them and print your slip.",
                    route('surveyor-portal.requests.show', $q), SmsSetting::KEY_SURVEY_BEACON_READY, ['Ref' => $q->request_no], 'brq-ready:' . $q->id);
                // The Beacon Issue Slip by email (user, 2026-11-19). A failed send is logged; the issue stands.
                $email = trim((string) $q->account->email) ?: trim((string) $slipEmail);
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    try {
                        \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\BeaconIssueSlip($q, route('surveyor-portal.requests.slip', $q)));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Beacon issue slip email failed', ['request' => $q->request_no, 'email' => $email, 'error' => $e->getMessage()]);
                    }
                }
            } elseif ($q->created_by) {
                $this->bell->create((int) $q->created_by, 'survey_beacon_request', "Beacons issued: {$q->request_no}", (string) $q->issued_numbers,
                    ['open_path' => $this->jobPath($q)], ['module' => 'cadastral']);
            }
        });
    }

    /**
     * Kunle, 2026-12-02 ("Beacon delete update"): a deleted request is told to whoever made it, with the reason, by SMS
     * and the portal notices (or the staff bell for a KLAES request), since they may not have asked for it.
     */
    public function requestDeleted(SurveyBeaconRequest $q, string $reason): void
    {
        $this->afterCommit(function () use ($q, $reason) {
            $body = "{$q->request_no} ({$q->quantity} beacon(s)) was deleted by the Office of the Surveyor General. Reason: {$reason}. If you did not ask for this, contact the office.";
            if ($q->account) {
                $this->toAccount($q->account, "Request {$q->request_no} deleted", $body, route('surveyor-portal.requests.index'),
                    SmsSetting::KEY_SURVEY_BEACON_DELETED, ['Ref' => $q->request_no, 'Reason' => $reason], 'brq-deleted:' . $q->id);
            } elseif ($q->created_by) {
                $this->bell->create((int) $q->created_by, 'survey_beacon_request', "Request {$q->request_no} deleted", $body,
                    ['open_path' => $this->jobPath($q)], ['module' => 'cadastral']);
            }
        });
    }

    public function requestRejected(SurveyBeaconRequest $q): void
    {
        $this->afterCommit(function () use ($q) {
            if ($q->account) {
                $this->toAccount($q->account, "Request {$q->request_no} not approved", (string) $q->review_note,
                    route('surveyor-portal.requests.show', $q), SmsSetting::KEY_SURVEY_BEACON_DECLINED, ['Ref' => $q->request_no], 'brq-no:' . $q->id);
            } elseif ($q->created_by) {
                $this->bell->create((int) $q->created_by, 'survey_beacon_request', "Request {$q->request_no} not approved", (string) $q->review_note,
                    ['open_path' => $this->jobPath($q)], ['module' => 'cadastral']);
            }
        });
    }

    public function requestAccepted(SurveyBeaconRequest $q): void
    {
        $this->afterCommit(fn () => $this->toSg("Beacons accepted: {$q->request_no}", ($q->company_name ?: $q->surveyor_name) . ' accepted ' . $q->issued_numbers . '.',
            parse_url(route('survey-module.beacon-requests.index'), PHP_URL_PATH)));
    }

    /*
     | Map requests from the portal (user, 2026-11-06): the SG on the staff bell, the surveyor in the portal. No SMS yet:
     | a text needs its own switched-off message in config/klaes_sms.php.
     */
    public function mapRequestSubmitted(SdiMapRequest $m): void
    {
        $this->afterCommit(function () use ($m) {
            $path = parse_url(route('survey-module.beacon-requests.index'), PHP_URL_PATH) . '?tab=maps';
            $this->toSg("Map request {$m->request_ref}", "{$m->contact_name} ({$m->requesterName()}) asked for a map on the portal: {$m->map_name}.", $path);
            $this->toMapAccount($m, "Map request {$m->request_ref} submitted", 'Your request has gone to the Production Unit.');
        });
    }

    public function mapRequestStarted(SdiMapRequest $m): void
    {
        $this->afterCommit(fn () => $this->toMapAccount($m, "Map request {$m->request_ref} in production", 'The Production Unit has started on your map.'));
    }

    public function mapRequestFulfilled(SdiMapRequest $m): void
    {
        $this->afterCommit(fn () => $this->toMapAccount($m, "Your map is ready: {$m->request_ref}", $m->response_note ?: 'Open the request to download it.'));
    }

    public function mapRequestRejected(SdiMapRequest $m): void
    {
        $this->afterCommit(fn () => $this->toMapAccount($m, "Map request {$m->request_ref} rejected", (string) $m->response_note));
    }

    /** Requests logged by Survey staff have no account, so nobody is told here. */
    private function toMapAccount(SdiMapRequest $m, string $title, string $body): void
    {
        if ($m->surveyor_portal_account_id) {
            SurveyorPortalNotification::create(['surveyor_portal_account_id' => $m->surveyor_portal_account_id, 'title' => $title, 'body' => $body,
                'link' => route('surveyor-portal.map-requests.show', $m)]);
        }
    }

    private function jobPath(SurveyBeaconRequest $q): string
    {
        return $q->cadastral_survey_job_id
            ? (string) parse_url(route('cadastral-module.survey-jobs.edit', $q->cadastral_survey_job_id), PHP_URL_PATH)
            : '/';
    }

    /** New notices stay quiet until the tables exist. */
    public static function installed(): bool
    {
        return Schema::connection('sqlsrv')->hasTable('survey_beacon_requests');
    }
}
