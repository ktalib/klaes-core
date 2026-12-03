<?php

namespace App\Http\Controllers\Survey;

use App\Http\Controllers\Controller;
use App\Models\Sdi\SdiMapRequest;
use App\Models\Survey\SurveyBeaconRequest;
use App\Models\Survey\SurveyorPortalAccount;
use App\Services\Survey\BeaconPool;
use App\Services\Survey\BeaconRequests;
use App\Services\Survey\SurveyorAccounts;
use App\Services\Survey\SurveyorPortalNotifier;
use App\Services\Survey\SurveyCompanyRegistry;
use App\Services\Survey\SurveySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The Surveyor General's desk (CR 03112026 items 18-21): surveyor registrations waiting for approval,
 * and beacon requests from the portal and from Cadastral I to S. Any holder of Survey - SG may act
 * (user, 2026-11-05). EnforceModulePermission only refuses delete, so the check is here.
 */
class BeaconRequestController extends Controller
{
    use \App\Http\Controllers\Survey\Concerns\ExportsRecords;

    public function __construct(
        private BeaconRequests $requests,
        private SurveyorAccounts $accounts,
        private SurveyCompanyRegistry $companies,
        private SurveyorPortalNotifier $portalNotifier
    )
    {
    }

    private function authorizeSg(): void
    {
        // The DSG works these lists too, from the SG/DSG sidebar group (CR 11112026-2).
        $u = Auth::user();
        abort_unless($u && ($u->canDo(SurveyorPortalNotifier::SG_ROLE, 'view') || $u->canDo('Survey - DSG', 'view')), 403, 'This page is for the Surveyor General and the DSG.');
    }

    public function index(Request $r)
    {
        $this->authorizeSg();
        $tab = in_array($r->query('tab'), ['registrations', 'maps'], true) ? $r->query('tab') : 'requests';
        $registrationTab = $r->query('registration_tab') === 'surveyors' ? 'surveyors' : 'companies';
        $term = trim((string) $r->query('q', ''));
        $status = (string) $r->query('status', '');

        $requests = $this->requestsQuery($r)->paginate(20, ['*'], 'page')->withQueryString();

        $accounts = $this->accountsQuery($r)->paginate(20, ['*'], 'page')->withQueryString();
        $accountWork = $tab === 'registrations' && $registrationTab === 'surveyors'
            ? app(\App\Services\Survey\SurveyorAccountAdmin::class)->work($accounts->pluck('id')->all()) : [];
        $companyApplications = $this->companyApplicationsQuery($r)->paginate(20, ['*'], 'company_page')->withQueryString();
        $companyWork = $tab === 'registrations' && $registrationTab === 'companies'
            ? app(\App\Services\Survey\SurveyCompanyAdmin::class)->work($companyApplications->pluck('id')->map(fn ($v) => (int) $v)->all()) : [];
        // Surveyor Registrations are grouped by company (user, 2026-11-24): each group's
        // header gives its surveyor count across every page of the current filter.
        $companyCounts = [];
        if ($tab === 'registrations' && $registrationTab === 'surveyors') {
            $counted = $this->accountsQuery($r)->reorder()
                ->selectRaw('company_id, company_name, COUNT(*) AS n')->groupBy('company_id', 'company_name')
                ->toBase()->get();
            foreach ($counted as $c) {
                $key = self::accountCompanyKey($c);
                $companyCounts[$key] = ($companyCounts[$key] ?? 0) + (int) $c->n;
            }
        }

        return view('survey_module.beacon_requests.index', [
            'brEdit' => $tab === 'registrations' ? $this->editValues($registrationTab, (int) ($r->old('br_edit') ?: $r->query('edit'))) : null,
            'tab' => $tab, 'registrationTab' => $registrationTab, 'requests' => $requests, 'accounts' => $accounts, 'status' => $status,
            'accountWork' => $accountWork, 'companyCounts' => $companyCounts, 'companyWork' => $companyWork,
            'companyApplications' => $companyApplications,
            'maps' => $this->mapsQuery($r)->paginate(20, ['*'], 'page')->withQueryString(),
            'mapCounts' => SdiMapRequest::whereNotNull('surveyor_portal_account_id')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'companies' => SurveySettings::companies(),
            'pool' => BeaconPool::status(),
            'approvalTab' => self::approvalTab($r),
            'approvalCounts' => [
                'companies' => DB::connection('sqlsrv')->table('survey_companies')->selectRaw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS awaiting, SUM(CASE WHEN status = 'pending' THEN 0 ELSE 1 END) AS decided")->first(),
                'surveyors' => SurveyorPortalAccount::query()->surveyors()->selectRaw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS awaiting, SUM(CASE WHEN status = 'pending' THEN 0 ELSE 1 END) AS decided")->first(),
            ],
            'stats' => [
                'waiting'  => SurveyBeaconRequest::where('status', SurveyBeaconRequest::SUBMITTED)->count(),
                'issued'   => SurveyBeaconRequest::where('status', SurveyBeaconRequest::ISSUED)->count(),
                'accepted' => SurveyBeaconRequest::where('status', SurveyBeaconRequest::ACCEPTED)->count(),
                'pending'  => SurveyorPortalAccount::surveyors()->where('status', SurveyorPortalAccount::PENDING)->count(),
                'pendingCompanies' => DB::connection('sqlsrv')->table('survey_companies')->where('status', SurveyCompanyRegistry::PENDING)->count(),
            ],
        ]);
    }

    /** The ranges an issue would give, for the Issue pop-up (user, 2026-11-19). Nothing is taken. */
    public function issuePreview(Request $r, SurveyBeaconRequest $request)
    {
        $this->authorizeSg();
        try {
            return response()->json($this->requests->preview($request, $r->only(['letters', 'start', 'company_choice', 'company_other'])));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['ranges' => [], 'total' => 0, 'short' => 0, 'message' => collect($e->errors())->flatten()->first()]);
        }
    }

    public function issue(Request $r, SurveyBeaconRequest $request)
    {
        $this->authorizeSg();
        $data = $r->validate([
            'issue_date'     => 'required|date|before_or_equal:today',
            'letters'        => 'nullable|string|max:3',
            'start'          => 'nullable|integer|min:1|max:9999',
            'company_choice' => 'nullable|string|max:30',
            'company_other'  => 'nullable|string|max:255',
            // Asked for only when the surveyor's account has no email (user, 2026-11-20); optional.
            'slip_email'     => 'nullable|email|max:150',
        ], ['issue_date.required' => 'Enter the issue date.', 'slip_email.email' => 'Enter a valid email address, or leave it blank.']);

        $done = $this->requests->issue($request, $data);

        return redirect()->route('survey-module.beacon-requests.index')->with('success', "{$done->request_no} issued: {$done->issued_numbers}.");
    }

    public function reject(Request $r, SurveyBeaconRequest $request)
    {
        $this->authorizeSg();
        $data = $r->validate(['review_note' => 'required|string|max:1000'], ['review_note.required' => 'Give the reason.']);
        $done = $this->requests->reject($request, trim($data['review_note']));

        return redirect()->route('survey-module.beacon-requests.index')->with('success', "{$done->request_no} was not issued.");
    }

    /** Delete a request that holds no numbers, e.g. one sent twice (user, 2026-11-29). Soft delete; the reason is kept. */
    public function destroy(Request $r, SurveyBeaconRequest $request)
    {
        $this->authorizeSg();
        $data = $r->validate(['reason' => 'required|string|max:1000'], ['reason.required' => 'Give the reason.']);
        $done = $this->requests->delete($request, trim($data['reason']));

        return redirect()->back()->with('success', "{$done->request_no} was deleted. " . ($done->account ? 'The surveyor has been told, with the reason.' : 'Its requester has been told, with the reason.'));
    }

    public function slip(SurveyBeaconRequest $request)
    {
        $this->authorizeSg();
        abort_unless(in_array($request->status, [SurveyBeaconRequest::ISSUED, SurveyBeaconRequest::ACCEPTED], true), 404);

        return view('surveyor_portal.requests.slip', ['request' => $request->load('lines.numbers')]);
    }

    /** The passport photograph a surveyor gave at registration, for the SG's review. Private disk only. */
    public function passport(SurveyorPortalAccount $account)
    {
        $this->authorizeSg();
        $path = $account->passport_path;
        abort_unless($path && \Illuminate\Support\Facades\Storage::disk('local')->exists($path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    /** The private payment receipt submitted with a portal beacon request. */
    public function paymentEvidence(SurveyBeaconRequest $request)
    {
        $this->authorizeSg();
        $path = $request->payment_evidence_path;
        abort_unless($path && \Illuminate\Support\Facades\Storage::disk('local')->exists($path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function approveAccount(SurveyorPortalAccount $account)
    {
        $this->authorizeSg();
        $done = $this->accounts->approve($account);

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors'])
            ->with('success', "{$done->holder_name} approved. Surveyor ID {$done->surveyor_id_no}.");
    }

    public function rejectAccount(Request $r, SurveyorPortalAccount $account)
    {
        $this->authorizeSg();
        $data = $r->validate(['review_note' => 'required|string|max:1000'], ['review_note.required' => 'Give the reason.']);
        $done = $this->accounts->reject($account, trim($data['review_note']));

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors'])->with('success', "{$done->holder_name}'s registration was not approved.");
    }

    public function approveCompany(int $company)
    {
        $this->authorizeSg();
        [$done, $loginLine] = $this->approveCompanyWithLogin($company);

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations'])
            ->with('success', "{$done->name} approved. Its system-assigned beacon prefix is {$done->beacon_letters}.{$loginLine}");
    }

    /**
     * Add Company on Registrations (user, 2026-11-10): the portal's company form, filled in by the SG. The SG is the
     * approver, so the company is registered and approved at once, with its prefix and its login sent once.
     */
    public function storeCompany(Request $r)
    {
        $this->authorizeSg();
        $data = \App\Http\Controllers\SurveyorPortal\CompanyRegistrationController::input($r);
        $company = DB::connection('sqlsrv')->transaction(fn () => $this->companies->register($data));
        [$done, $loginLine] = $this->approveCompanyWithLogin((int) $company->id);

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies'])
            ->with('success', "{$done->name} added and approved. Its system-assigned beacon prefix is {$done->beacon_letters}.{$loginLine}");
    }

    /**
     * Add Surveyor on Registrations (user, 2026-11-10): the Cadastral "Add a Surveyor" form, with the company picked
     * from the approved list instead of Firm / RC No. typed, plus the portal username. Approved at once; the login
     * (temporary password) is sent once by SMS and email.
     */
    public function storeSurveyor(Request $r)
    {
        $this->authorizeSg();
        $data = $r->validate([
            'company_id' => 'required|integer',
            'full_name' => 'required|string|max:255',
            'surcon_number' => 'nullable|string|max:50',
            'phone' => 'required|string|max:30',
            // Email optional and Licence Expires / Firm RC No. dropped from this form (user, 2026-11-10).
            'email' => 'nullable|email|max:150',
            'username' => ['required', 'string', 'min:3', 'max:150', 'regex:/^[A-Za-z0-9._@-]+$/'],
            'licence_status' => ['required', \Illuminate\Validation\Rule::in(\App\Models\Cadastral\CadastralSurveyor::LICENCE_STATUSES)],
            'is_active' => 'nullable|boolean',
            // As on the portal: District is optional; State comes first and the LGA must be one of its LGAs.
            'addr_district' => 'nullable|string|max:255',
        ] + \App\Services\Cadastral\CadastralAddress::rules('addr_'), \App\Services\Cadastral\CadastralAddress::messages('addr_') + [
            'company_id.required' => 'Choose the surveyor\'s company.',
            'full_name.required' => 'Enter the surveyor\'s full name.',
            'username.required' => 'Choose a username for the portal sign-in.',
            'username.regex' => 'Use only letters, numbers and . _ - @ in the username (no spaces).',
        ]);
        $fail = fn (string $field, string $message) => throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);

        $company = SurveySettings::companies()->firstWhere('id', (int) $data['company_id']) ?? $fail('company_id', 'Choose an approved company from the list.');
        if (! \App\Services\Cadastral\CadastralAddress::lgaBelongsToState($data['addr_lga'] ?? null, $data['addr_state'] ?? null)) {
            $fail('addr_lga', 'Choose an LGA that belongs to the selected state.');
        }
        $phone = SurveyorPortalAccount::normalizePhone($data['phone']) ?? $fail('phone', 'Enter a valid Nigerian phone number, e.g. 08031234567.');
        $email = mb_strtolower(trim((string) ($data['email'] ?? ''))) ?: null;
        $username = trim($data['username']);
        if (SurveyorPortalAccount::surveyors()->where('phone', $phone)->exists()) $fail('phone', 'A surveyor account already uses this phone number.');
        if ($email && SurveyorPortalAccount::surveyors()->where('email', $email)->exists()) $fail('email', 'A surveyor account already uses this email address.');
        if (SurveyorPortalAccount::whereRaw('LOWER(username) = ?', [mb_strtolower($username)])->exists()) $fail('username', 'That username is taken. Choose another.');

        $address = array_intersect_key(\App\Services\Cadastral\CadastralAddress::normalise($data, 'addr_'), array_flip(SurveyorPortalAccount::addressColumns('addr_')));
        $made = $this->accounts->createByAdmin($address + [
            'surveyor_type' => 'Private',
            'company_id' => $company->id,
            'company_name' => $company->name,
            'company_rc_no' => $company->company_rc_no ?? null,
            'name' => preg_replace('/\s+/', ' ', trim($data['full_name'])),
            'phone' => $phone,
            'email' => $email,
            'surcon_number' => ($s = mb_strtoupper(trim((string) ($data['surcon_number'] ?? '')))) !== '' ? $s : null,
            'username' => $username,
        ], [
            'licence_status' => $data['licence_status'],
            'is_active' => $r->boolean('is_active'),
        ]);
        $a = $made['account'];
        $sent = app(\App\Services\Survey\SurveyCompanyLogins::class)->send($a, $made['password']);

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors'])
            ->with('success', "{$a->name} added under {$a->company_name}, Surveyor ID {$a->surveyor_id_no}." . $this->loginLine($a->username, $sent));
    }

    /**
     * Edit on Company / Surveyor Registrations (user, 2026-11-12): the record's current values for the Add form,
     * opened as an edit. Null when there is nothing to edit.
     */
    private function editValues(string $registrationTab, int $id): ?array
    {
        if ($id <= 0) return null;
        // The form has one box each for street and district: "Other" shows the name typed with it.
        $addr = function ($row) {
            $v = collect(SurveyorPortalAccount::addressColumns('addr_'))->mapWithKeys(fn ($c) => [$c => $row->{$c} ?? null])->all();
            foreach (['addr_street', 'addr_district'] as $c) {
                if (strcasecmp(trim((string) ($v[$c] ?? '')), 'Other') === 0) $v[$c] = $row->{$c . '_other'} ?? null;
            }

            return $v;
        };

        if ($registrationTab === 'companies') {
            $c = DB::connection('sqlsrv')->table('survey_companies')->where('id', $id)->first();

            return $c ? $addr($c) + ['id' => $c->id, 'name' => $c->name, 'company_rc_no' => $c->company_rc_no, 'phone' => $c->phone, 'email' => $c->email] : null;
        }

        $a = SurveyorPortalAccount::query()->surveyors()->find($id);
        if (! $a) return null;
        $dir = $a->cadastral_surveyor_id
            ? DB::connection('sqlsrv')->table('cadastral_surveyors')->where('id', $a->cadastral_surveyor_id)->first(['licence_status', 'is_active'])
            : null;

        return $addr($a) + [
            'id' => $a->id, 'company_id' => $a->company_id, 'full_name' => $a->name, 'surcon_number' => $a->surcon_number,
            'phone' => $a->phone, 'email' => $a->email, 'username' => $a->username,
            'licence_status' => $dir->licence_status ?? 'Active', 'is_active' => $dir ? (bool) $dir->is_active : true,
            'has_directory' => (bool) $dir,
        ];
    }

    /** Edit a company (user, 2026-11-12). Its name, RC No., phone, email and address; its logins follow. */
    public function updateCompany(Request $r, int $company)
    {
        $this->authorizeSg();
        $data = \App\Http\Controllers\SurveyorPortal\CompanyRegistrationController::input($r);
        $done = $this->companies->update($company, $data);

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies'])
            ->with('success', "{$done->name} updated.");
    }

    /** Edit a surveyor's portal account (user, 2026-11-12): the Add Surveyor fields. No new login is sent. */
    public function updateSurveyor(Request $r, int $account)
    {
        $this->authorizeSg();
        $a = SurveyorPortalAccount::query()->surveyors()->findOrFail($account);
        $data = $r->validate([
            'company_id' => 'required|integer',
            'full_name' => 'required|string|max:255',
            'surcon_number' => 'nullable|string|max:50',
            'phone' => 'required|string|max:30',
            'email' => 'nullable|email|max:150',
            'username' => ['required', 'string', 'min:3', 'max:150', 'regex:/^[A-Za-z0-9._@-]+$/'],
            'licence_status' => ['required', \Illuminate\Validation\Rule::in(\App\Models\Cadastral\CadastralSurveyor::LICENCE_STATUSES)],
            'is_active' => 'nullable|boolean',
            'addr_district' => 'nullable|string|max:255',
        ] + \App\Services\Cadastral\CadastralAddress::rules('addr_'), \App\Services\Cadastral\CadastralAddress::messages('addr_') + [
            'company_id.required' => 'Choose the surveyor\'s company.',
            'full_name.required' => 'Enter the surveyor\'s full name.',
            'username.required' => 'Choose a username for the portal sign-in.',
            'username.regex' => 'Use only letters, numbers and . _ - @ in the username (no spaces).',
        ]);
        $fail = fn (string $field, string $message) => throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);

        $company = SurveySettings::companies()->firstWhere('id', (int) $data['company_id']) ?? $fail('company_id', 'Choose an approved company from the list.');
        if (! \App\Services\Cadastral\CadastralAddress::lgaBelongsToState($data['addr_lga'] ?? null, $data['addr_state'] ?? null)) {
            $fail('addr_lga', 'Choose an LGA that belongs to the selected state.');
        }
        $phone = SurveyorPortalAccount::normalizePhone($data['phone']) ?? $fail('phone', 'Enter a valid Nigerian phone number, e.g. 08031234567.');
        $email = mb_strtolower(trim((string) ($data['email'] ?? ''))) ?: null;
        $username = trim($data['username']);
        $others = fn () => SurveyorPortalAccount::query()->where('id', '<>', $a->id);
        if ($others()->surveyors()->where('phone', $phone)->exists()) $fail('phone', 'Another surveyor account already uses this phone number.');
        if ($email && $others()->surveyors()->where('email', $email)->exists()) $fail('email', 'Another surveyor account already uses this email address.');
        if ($others()->whereRaw('LOWER(username) = ?', [mb_strtolower($username)])->exists()) $fail('username', 'That username is taken. Choose another.');

        $address = array_intersect_key(\App\Services\Cadastral\CadastralAddress::normalise($data, 'addr_'), array_flip(SurveyorPortalAccount::addressColumns('addr_')));
        $done = $this->accounts->updateByAdmin($a, $address + [
            'company_id' => $company->id,
            'company_name' => $company->name,
            'company_rc_no' => $company->company_rc_no ?? null,
            'name' => preg_replace('/\s+/', ' ', trim($data['full_name'])),
            'phone' => $phone,
            'email' => $email,
            'surcon_number' => ($s = mb_strtoupper(trim((string) ($data['surcon_number'] ?? '')))) !== '' ? $s : null,
            'username' => $username,
        ], [
            'licence_status' => $data['licence_status'],
            'is_active' => $r->boolean('is_active'),
        ]);

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors'])
            ->with('success', "{$done->name}'s account updated.");
    }

    /*
     * Surveyor row menu (user, 2026-11-16: the LAAS Portal Accounts menu, without Merge, plus Transfer to another
     * company). The work is in SurveyorAccountAdmin.
     */
    private function backToSurveyors()
    {
        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'surveyors']);
    }

    /** View profile: the pop-up's body. */
    public function accountProfile(int $account)
    {
        $this->authorizeSg();

        return view('survey_module.beacon_requests._surveyor_profile', app(\App\Services\Survey\SurveyorAccountAdmin::class)->profile($account));
    }

    public function accountContact(Request $r, int $account)
    {
        $this->authorizeSg();
        $data = $r->validate(['phone' => 'required|string|max:30', 'email' => 'nullable|email|max:150'], ['phone.required' => 'Enter the phone number.']);
        $a = app(\App\Services\Survey\SurveyorAccountAdmin::class)->updateContact($account, $data['phone'], $data['email'] ?? null);

        return $this->backToSurveyors()->with('success', "{$a->name}'s contact updated.");
    }

    /** Issue sign-in slip: a new temporary password, on a page to print. */
    public function accountSlip(int $account)
    {
        $this->authorizeSg();

        return view('survey_module.beacon_requests.surveyor_slip', app(\App\Services\Survey\SurveyorAccountAdmin::class)->issueSlip($account));
    }

    public function accountTransfer(Request $r, int $account)
    {
        $this->authorizeSg();
        $data = $r->validate(['company_id' => 'required|integer', 'reason' => 'required|string|max:500'],
            ['company_id.required' => 'Choose the company to move the surveyor to.', 'reason.required' => 'Say why the surveyor is moved.']);
        $a = app(\App\Services\Survey\SurveyorAccountAdmin::class)->transfer($account, (int) $data['company_id'], trim($data['reason']));

        return $this->backToSurveyors()->with('success', "{$a->name} moved to {$a->company_name}.");
    }

    public function accountToggle(int $account)
    {
        $this->authorizeSg();
        $a = app(\App\Services\Survey\SurveyorAccountAdmin::class)->toggle($account);

        return $this->backToSurveyors()->with('success', $a->status === SurveyorPortalAccount::SUSPENDED
            ? "{$a->name} is suspended and cannot sign in." : "{$a->name} is restored and can sign in again.");
    }

    public function accountDestroy(int $account)
    {
        $this->authorizeSg();
        $name = app(\App\Services\Survey\SurveyorAccountAdmin::class)->delete($account);

        return $this->backToSurveyors()->with('success', "{$name}'s account was deleted.");
    }

    /*
     * Company row menu (user, 2026-11-30): the surveyor menu for a company, without Transfer. The work is in
     * SurveyCompanyAdmin.
     */
    private function backToCompanies()
    {
        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations', 'registration_tab' => 'companies', 'approval' => 'approved']);
    }

    public function companyProfile(int $company)
    {
        $this->authorizeSg();

        return view('survey_module.beacon_requests._company_profile', app(\App\Services\Survey\SurveyCompanyAdmin::class)->profile($company));
    }

    public function companyContact(Request $r, int $company)
    {
        $this->authorizeSg();
        $data = $r->validate(['phone' => 'required|string|max:30', 'email' => 'required|email|max:150'],
            ['phone.required' => 'Enter the phone number.', 'email.required' => 'Enter the email address.']);
        $c = app(\App\Services\Survey\SurveyCompanyAdmin::class)->updateContact($company, $data['phone'], $data['email']);

        return $this->backToCompanies()->with('success', "{$c->name}'s contact updated.");
    }

    public function companySlip(int $company)
    {
        $this->authorizeSg();

        return view('survey_module.beacon_requests.surveyor_slip', app(\App\Services\Survey\SurveyCompanyAdmin::class)->issueSlip($company));
    }

    /**
     * Manual Assign Beacon Prefix (user, 2026-12-02): the duplicate check as the prefix is typed or picked. READ ONLY.
     */
    public function companyPrefixCheck(Request $r)
    {
        $this->authorizeSg();
        $letters = mb_strtoupper(trim((string) $r->query('letters', '')));
        if (! preg_match('/^[A-Z]{1,3}$/', $letters)) {
            return response()->json(['free' => false, 'message' => 'One to three letters (A-Z).']);
        }
        $why = $this->companies->prefixTakenBy($letters, $r->integer('company') ?: null);

        return response()->json(['free' => $why === null, 'message' => $why ?? "{$letters} is free."]);
    }

    /** Manual Assign Beacon Prefix: give an approved company a missing (or typed) prefix, after the duplicate check. */
    public function companyPrefix(Request $r, int $company)
    {
        $this->authorizeSg();
        $data = $r->validate(['letters' => 'required|string|max:3', 'reason' => 'nullable|string|max:500'],
            ['letters.required' => 'Pick a missing prefix or type one.']);
        [$c, $old] = $this->companies->assignPrefix($company, $data['letters'], trim((string) ($data['reason'] ?? '')) ?: null);
        // The company is told by SMS, email and its portal notices (user, 2026-12-02).
        $this->portalNotifier->companyPrefixChanged($c, (string) $old);

        return redirect()->back()->with('success', "{$c->name}'s beacon prefix is now {$c->beacon_letters}"
            . ($old !== '' ? " (was {$old}; beacons already issued under {$old} keep their numbers)" : '') . '. New beacons for it start at its next free number under ' . $c->beacon_letters . '. The company has been told by SMS and email.');
    }

    public function companyToggle(int $company)
    {
        $this->authorizeSg();
        $c = app(\App\Services\Survey\SurveyCompanyAdmin::class)->toggle($company);

        return $this->backToCompanies()->with('success', (int) $c->is_active === 1
            ? "{$c->name} is restored: it is back in the company lists and its login can sign in." : "{$c->name} is suspended: it is out of the company lists and its login cannot sign in.");
    }

    public function companyDestroy(int $company)
    {
        $this->authorizeSg();
        $name = app(\App\Services\Survey\SurveyCompanyAdmin::class)->delete($company);

        return $this->backToCompanies()->with('success', "{$name} was deleted.");
    }

    /** Approve a company, make its portal login in the same transaction, send the login after commit. */
    private function approveCompanyWithLogin(int $company): array
    {
        // The company's own portal login is made with the approval (user, 2026-11-10) and its details sent once, after commit.
        $logins = app(\App\Services\Survey\SurveyCompanyLogins::class);
        [$done, $login] = DB::connection('sqlsrv')->transaction(function () use ($company, $logins) {
            $done = $this->companies->approve($company);

            return [$done, $logins->create($done)];
        });
        $this->portalNotifier->companyApproved($done);
        $sent = $login ? $logins->send($login['account'], $login['password']) : null;

        return [$done, $login ? $this->loginLine($login['account']->username, $sent, 'Its') : ''];
    }

    private function loginLine(string $username, ?array $sent, string $whose = 'The'): string
    {
        $how = $sent ? implode(' and ', array_keys(array_filter(['SMS' => $sent['sms'], 'email' => $sent['email']]))) : '';

        return $how !== '' ? " {$whose} portal login ({$username}) was sent by {$how}."
            : " {$whose} portal login ({$username}) was made, but neither the SMS nor the email went through.";
    }

    public function rejectCompany(Request $r, int $company)
    {
        $this->authorizeSg();
        $data = $r->validate(['review_note' => 'required|string|max:1000'], ['review_note.required' => 'Give the reason.']);
        $done = $this->companies->reject($company, trim($data['review_note']));

        return redirect()->route('survey-module.beacon-requests.index', ['tab' => 'registrations'])
            ->with('success', "{$done->name}'s company registration was not approved.");
    }

    /** The Requests tab's filters and order, shared with Export Records. */
    private function requestsQuery(Request $r)
    {
        $tab = $r->query('tab') === 'registrations' ? 'registrations' : 'requests';
        $term = trim((string) $r->query('q', ''));
        $status = (string) $r->query('status', '');

        return SurveyBeaconRequest::query()->with(['lines:id,survey_beacon_request_id', 'account:id,name,email'])
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('request_no', 'like', "%$term%")->orWhere('company_name', 'like', "%$term%")
                ->orWhere('surveyor_name', 'like', "%$term%")->orWhere('job_name', 'like', "%$term%")->orWhere('job_no', 'like', "%$term%")->orWhere('issued_numbers', 'like', "%$term%")))
            ->when($tab === 'requests' && $status !== '', fn ($q) => $q->where('status', $status))
            // Not issued / Issued tabs (user, 2026-11-19), each newest first.
            ->when($tab === 'requests', fn ($q) => self::requestState($r) === 'issued'
                ? $q->where('status', '<>', SurveyBeaconRequest::SUBMITTED)
                : $q->where('status', SurveyBeaconRequest::SUBMITTED))
            ->orderByDesc('id');
    }

    /** Which requests tab is open: 'waiting' (not issued, the default) or 'issued' (issued, accepted or rejected). */
    public static function requestState(Request $r): string
    {
        return $r->query('state') === 'issued' ? 'issued' : 'waiting';
    }

    /**
     * Awaiting Approval / Approved on Companies and on Surveyors (user, 2026-11-22): a new registration waits at the
     * top of its own table instead of sinking to the bottom of the list. Not approved and suspended rows sit in
     * Approved with their red/grey badge, as on the Cadastral approval tabs.
     */
    public static function approvalTab(Request $r): string
    {
        return $r->query('approval') === 'approved' ? 'approved' : 'awaiting';
    }

    /** The Registrations tab's filters and order, shared with Export Records. */
    private function accountsQuery(Request $r)
    {
        $tab = $r->query('tab') === 'registrations' ? 'registrations' : 'requests';
        $term = trim((string) $r->query('q', ''));
        $status = (string) $r->query('status', '');

        return SurveyorPortalAccount::query()->surveyors()
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")->orWhere('company_name', 'like', "%$term%")
                ->orWhere('registration_id', 'like', "%$term%")->orWhere('surveyor_id_no', 'like', "%$term%")->orWhere('phone', 'like', "%$term%")))
            ->when($tab === 'registrations', fn ($q) => self::approvalTab($r) === 'approved'
                ? $q->where('status', '<>', SurveyorPortalAccount::PENDING)
                : $q->where('status', SurveyorPortalAccount::PENDING))
            ->when($tab === 'registrations' && $status !== '', fn ($q) => $q->where('status', $status === SurveyCompanyRegistry::APPROVED ? SurveyorPortalAccount::ACTIVE : $status))
            // Grouped by company (user, 2026-11-24): company A-Z, no company last; newest first inside.
            ->orderByRaw("CASE WHEN company_name IS NULL OR LTRIM(RTRIM(company_name)) = '' THEN 1 ELSE 0 END")
            ->orderBy('company_name')->orderBy('company_id')
            ->orderByDesc('id');
    }

    /** The company group a surveyor account falls in: its company record, else its typed company name. */
    public static function accountCompanyKey($account): string
    {
        if (!empty($account->company_id)) {
            return 'id:' . (int) $account->company_id;
        }
        $name = mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) ($account->company_name ?? ''))));

        return $name === '' ? 'none' : 'name:' . $name;
    }

    private function companyApplicationsQuery(Request $r)
    {
        $term = trim((string) $r->query('q', ''));
        $status = (string) $r->query('status', '');

        return DB::connection('sqlsrv')->table('survey_companies')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")
                ->orWhere('company_rc_no', 'like', "%$term%")
                ->orWhere('phone', 'like', "%$term%")->orWhere('email', 'like', "%$term%")))
            ->when($status === SurveyorPortalAccount::ACTIVE, fn ($q) => $q->where('is_active', 1)
                ->where(fn ($w) => $w->where('status', SurveyCompanyRegistry::APPROVED)->orWhereNull('status')))
            ->when($status === SurveyorPortalAccount::SUSPENDED, fn ($q) => $q->where('is_active', 0)
                ->where(fn ($w) => $w->where('status', SurveyCompanyRegistry::APPROVED)->orWhereNull('status')))
            ->when(! in_array($status, ['', SurveyorPortalAccount::ACTIVE, SurveyorPortalAccount::SUSPENDED], true), fn ($q) => $q->where('status', $status))
            // Awaiting Approval: newest first. Approved: by beacon prefix, as before.
            ->when(self::approvalTab($r) === 'approved',
                fn ($q) => $q->where(fn ($w) => $w->where('status', '<>', SurveyCompanyRegistry::PENDING)->orWhereNull('status'))
                    ->orderByRaw("CASE WHEN beacon_letters IS NULL OR LTRIM(RTRIM(beacon_letters)) = '' THEN 1 ELSE 0 END")
                    ->orderBy('beacon_letters')->orderBy('name'),
                fn ($q) => $q->where('status', SurveyCompanyRegistry::PENDING)->orderByDesc('id'));
    }

    /** Map Requests: what surveyors asked for on the portal. The Production Unit works them; this list follows them. */
    private function mapsQuery(Request $r)
    {
        $term = trim((string) $r->query('q', ''));
        $status = $r->query('tab') === 'maps' ? (string) $r->query('status', '') : '';

        return SdiMapRequest::query()->with(['mapType:id,name', 'portalAccount:id,surveyor_type,company_name,name,surveyor_id_no'])
            ->whereNotNull('surveyor_portal_account_id')
            ->when($term !== '', fn ($q) => $q->where(function ($w) use ($term) {
                foreach (['request_ref', 'map_name', 'map_reference', 'requester_other', 'contact_name', 'contact_phone', 'production_officer'] as $col) {
                    $w->orWhere($col, 'like', "%$term%");
                }
            }))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE WHEN status IN ('pending', 'in_progress') THEN 0 ELSE 1 END")->orderByDesc('id');
    }

    public function export(Request $r)
    {
        $this->authorizeSg();

        if ($r->query('tab') === 'maps') {
            return $this->exportRecords($r, fn () => $this->mapsQuery($r), [
                'request_no' => 'Request No.', 'date' => 'Date', 'type' => 'Type', 'company' => 'Company', 'surveyor' => "Surveyor's Name", 'phone' => 'Phone', 'map' => 'Map', 'map_type' => 'Map Type',
                'reference' => 'Map Reference', 'formats' => 'Formats', 'officer' => 'Officer', 'status' => 'Status',
            ], fn ($m) => [
                'request_no' => $m->request_ref, 'date' => $this->exportDate($m->received_date, 'd/m/Y'), 'type' => $m->portalAccount?->type_label, 'company' => $m->portalAccount?->company_name,
                'surveyor' => $m->contact_name, 'phone' => $m->contact_phone, 'map' => $m->map_name, 'map_type' => $m->mapTypeLabel(), 'reference' => $m->map_reference,
                'formats' => $m->formatsLabel(), 'officer' => $m->production_officer, 'status' => $m->statusLabel(),
            ], 'received_date');
        }

        if ($r->query('tab') === 'registrations') {
            return $this->exportRecords($r, fn () => $this->accountsQuery($r), [
                'registration_id' => 'Registration ID', 'surveyor_id' => 'Surveyor ID', 'date' => 'Date', 'type' => 'Type', 'company' => 'Company', 'rc_no' => 'RC No.', 'name' => "Surveyor's Name",
                'surcon' => 'SURCON No.', 'phone' => 'Phone', 'email' => 'Email', 'address' => 'Address', 'status' => 'Status',
            ], fn ($a) => [
                'registration_id' => $a->registration_id, 'surveyor_id' => $a->surveyor_id_no, 'date' => $this->exportDate($a->created_at, 'd/m/Y'), 'type' => $a->type_label,
                'company' => $a->company_name, 'rc_no' => $a->company_rc_no, 'name' => $a->name, 'surcon' => $a->surcon_number, 'phone' => $a->phone, 'email' => $a->email, 'address' => $a->person_address,
                'status' => $a->status,
            ]);
        }

        return $this->exportRecords($r, fn () => $this->requestsQuery($r), [
            'request_no' => 'Request No.', 'date' => 'Date', 'from' => 'From', 'type' => 'Type', 'company' => 'Company', 'surveyor' => "Surveyor's Name", 'job_no' => 'Job No.', 'job' => 'Job', 'beacons' => 'Beacons',
            'plot_no' => 'Plot No.', 'tp_no' => 'TP No.', 'district' => 'District', 'lga' => 'LGA', 'location' => 'Location', 'latitude' => 'Latitude', 'longitude' => 'Longitude', 'status' => 'Status', 'issued' => 'Issued Numbers',
        ], fn ($q) => [
            'request_no' => $q->request_no, 'date' => $this->exportDate($q->created_at, 'd/m/Y'), 'from' => $q->source_label, 'type' => $q->type_label, 'company' => $q->company_name,
            'surveyor' => $q->surveyor_name, 'job_no' => $q->job_no, 'job' => $q->job_name, 'beacons' => $q->quantity, 'plot_no' => $q->plot_no, 'tp_no' => $q->tp_no, 'district' => $q->district,
            'lga' => $q->lga ? mb_strtoupper($q->lga) : null, 'location' => $q->location, 'latitude' => $q->latitude, 'longitude' => $q->longitude, 'status' => $q->status, 'issued' => $q->issued_numbers,
        ]);
    }
}
