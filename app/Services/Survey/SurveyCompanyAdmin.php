<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyorPortalAccount as Account;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Company row menu on KN-MLPP-SG Portal Admin > Registrations > Companies (user, 2026-11-30: "the company should have
 * these action menus as well"): the surveyor row menu (SurveyorAccountAdmin) for a company. View profile, Update
 * contact, Issue sign-in slip, Suspend / Restore, Delete; Transfer has no meaning for a company. A company is its
 * survey_companies row plus its own portal login (SurveyCompanyLogins); every change here keeps the two together.
 */
class SurveyCompanyAdmin
{
    /** What stops a company being deleted, beside its login's own work (SurveyorAccountAdmin::WORK). */
    public const WORK = [
        'surveyors' => 'Surveyors',
        'survey_beacon_requests' => 'Beacon requests',
        'survey_beacon_register' => 'Beacon register lines',
    ];

    public function __construct(private SurveyCompanyLogins $logins)
    {
    }

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function company(int $id): object
    {
        $c = $this->db()->table('survey_companies')->where('id', $id)->first();
        abort_unless($c, 404);

        return $c;
    }

    /** Approved (or an older company with no status) and not suspended. */
    public static function isApproved(object $c): bool
    {
        return in_array($c->status ?? null, [null, SurveyCompanyRegistry::APPROVED], true);
    }

    /** The row's status for the list: pending, approved, suspended or rejected. */
    public static function statusOf(object $c): string
    {
        return self::isApproved($c) ? ((int) $c->is_active === 1 ? 'approved' : 'suspended') : (string) $c->status;
    }

    /** @return array<int, array<string, int>> company id => [what => count], for the ids given */
    public function work(array $ids): array
    {
        $out = [];
        if (! $ids) return $out;
        $add = function ($rows, string $what) use (&$out) {
            foreach ($rows as $r) if ((int) $r->n > 0) $out[(int) $r->c][$what] = ($out[(int) $r->c][$what] ?? 0) + (int) $r->n;
        };
        $add($this->db()->table('surveyor_portal_accounts')->whereIn('company_id', $ids)->where('surveyor_type', '<>', Account::COMPANY)
            ->selectRaw('company_id AS c, COUNT(*) AS n')->groupBy('company_id')->get(), 'surveyors');
        foreach (['survey_beacon_requests', 'survey_beacon_register'] as $t) {
            $add($this->db()->table($t)->whereIn('company_id', $ids)->selectRaw('company_id AS c, COUNT(*) AS n')->groupBy('company_id')->get(), $t);
        }
        // The company login's own work (its requests are counted once, by company, above).
        $logins = Account::where('surveyor_type', Account::COMPANY)->whereIn('company_id', $ids)->pluck('company_id', 'id')->all();
        foreach (app(SurveyorAccountAdmin::class)->work(array_keys($logins)) as $loginId => $w) {
            unset($w['survey_beacon_requests']);
            foreach ($w as $t => $n) $out[(int) $logins[$loginId]][$t] = ($out[(int) $logins[$loginId]][$t] ?? 0) + $n;
        }

        return $out;
    }

    public function profile(int $id): array
    {
        $c = $this->company($id);
        $surveyors = Account::query()->surveyors()->where('company_id', $id)->orderBy('name')
            ->get(['id', 'name', 'surveyor_id_no', 'registration_id', 'phone', 'status']);

        return ['c' => $c, 'status' => self::statusOf($c), 'login' => $this->logins->for($id), 'surveyors' => $surveyors, 'work' => $this->work([$id])[$id] ?? []];
    }

    /** Phone and email of the company and of its login (where its sign-in codes go). The same rules as Edit company. */
    public function updateContact(int $id, string $phoneIn, string $emailIn): object
    {
        $c = $this->company($id);
        $phone = Account::normalizePhone($phoneIn) ?? $this->fail('phone', 'Enter a valid Nigerian phone number, e.g. 08031234567.');
        $email = mb_strtolower(trim($emailIn));
        $before = ['phone' => $c->phone, 'email' => $c->email];

        $this->db()->transaction(function () use ($id, $phone, $email) {
            $this->db()->table('survey_companies')->where('id', $id)->update(['phone' => $phone, 'email' => $email, 'updated_by' => Auth::id(), 'updated_at' => now()]);
            Account::where('surveyor_type', Account::COMPANY)->where('company_id', $id)->update(['phone' => $phone, 'email' => $email, 'updated_at' => now()]);
        });
        Log::info('MLPP-SG company contact updated', ['company' => $id, 'by' => Auth::id(), 'before' => $before, 'after' => ['phone' => $phone, 'email' => $email]]);

        return $this->company($id);
    }

    /**
     * A new temporary password on a slip to print. A company approved before company logins existed has none yet:
     * its login is made here, as approval makes it.
     */
    public function issueSlip(int $id): array
    {
        $c = $this->company($id);
        if (self::statusOf($c) !== 'approved') $this->fail('company', "{$c->name} is not an approved, active company, so no sign-in slip can be issued.");

        $a = $this->logins->for($id);
        if ($a) {
            if (! $a->isActive()) $this->fail('company', "{$c->name}'s portal login is {$a->status}, so no sign-in slip can be issued.");
            $password = $this->logins->reissue($a);
        } else {
            $made = $this->db()->transaction(fn () => $this->logins->create($c))
                ?? $this->fail('company', "{$c->name} has no phone or email for a portal login. Add them with Update contact first.");
            [$a, $password] = [$made['account'], $made['password']];
        }

        return ['a' => $a->fresh(), 'password' => $password, 'prefix' => $c->beacon_letters,
            'url' => rtrim((string) config('app.url'), '/') . '/kn-mlpp-sg/login/company'];
    }

    /**
     * Approved <-> suspended. A suspended company leaves the company lists (Add Surveyor, Transfer, portal sign-up)
     * and its login is signed out at the next page. Its surveyors' own accounts are not touched.
     */
    public function toggle(int $id): object
    {
        $c = $this->company($id);
        $now = self::statusOf($c);
        if (! in_array($now, ['approved', 'suspended'], true)) $this->fail('company', "{$c->name}'s registration is {$now}: approve or refuse it first.");
        $suspend = $now === 'approved';

        $this->db()->transaction(function () use ($id, $suspend) {
            $this->db()->table('survey_companies')->where('id', $id)->update(['is_active' => $suspend ? 0 : 1, 'updated_by' => Auth::id(), 'updated_at' => now()]);
            Account::where('surveyor_type', Account::COMPANY)->where('company_id', $id)
                ->whereIn('status', [Account::ACTIVE, Account::SUSPENDED])->update(['status' => $suspend ? Account::SUSPENDED : Account::ACTIVE, 'updated_at' => now()]);
        });
        Log::info('MLPP-SG company ' . ($suspend ? 'suspended' : 'restored'), ['company' => $id, 'by' => Auth::id()]);

        return $this->company($id);
    }

    /**
     * Only a company with no work: no surveyors, beacon requests or register lines, and nothing done on its login.
     * Its login (with its notifications and security answers) goes with it. Both rows are logged first.
     */
    public function delete(int $id): string
    {
        return $this->db()->transaction(function () use ($id) {
            $c = $this->db()->table('survey_companies')->where('id', $id)->lockForUpdate()->first();
            abort_unless($c, 404);
            $work = $this->work([$id])[$id] ?? [];
            if ($work) {
                $labels = self::WORK + SurveyorAccountAdmin::WORK;
                $what = implode(', ', array_map(fn ($t, $n) => ($labels[$t] ?? $t) . ': ' . $n, array_keys($work), $work));
                $this->fail('company', "{$c->name} cannot be deleted because it has work ({$what}). Suspend it instead.");
            }
            $login = null; $notes = 0; $answers = 0;
            if ($a = $this->logins->for($id)) {
                $login = (array) $this->db()->table('surveyor_portal_accounts')->where('id', $a->id)->first();
                unset($login['password'], $login['reset_code'], $login['remember_token']);
                $notes = $this->db()->table('surveyor_portal_notifications')->where('surveyor_portal_account_id', $a->id)->delete();
                $answers = $this->db()->table('surveyor_portal_security_answers')->where('surveyor_portal_account_id', $a->id)->delete();
                $this->db()->table('surveyor_portal_accounts')->where('id', $a->id)->delete();
            }
            $this->db()->table('survey_companies')->where('id', $id)->delete();
            Log::warning('MLPP-SG company deleted', ['by' => Auth::id(), 'company' => (array) $c, 'login' => $login, 'notifications' => $notes, 'security_answers' => $answers]);

            return (string) $c->name;
        });
    }
}
