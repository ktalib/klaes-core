<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyorPortalAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SurveyCompanyRegistry
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    private function db()
    {
        return DB::connection('sqlsrv');
    }

    /**
     * The next company beacon prefix: the first unused one from AA (AA, AB … ZZ, then AAA …). The single
     * letters already given stay with their companies, but their gaps (F, J …) are held, not filled (user, 2026-11-12).
     */
    public static function nextBeaconLetters(array $used): string
    {
        $used = array_fill_keys(array_map(fn ($value) => mb_strtoupper(trim((string) $value)), $used), true);

        for ($serial = 27; $serial <= 18278; $serial++) {   // 27 = AA
            $candidate = self::lettersFor($serial);
            if (! isset($used[$candidate])) {
                return $candidate;
            }
        }

        throw new RuntimeException('No three-letter company beacon prefix remains.');
    }

    private static function lettersFor(int $serial): string
    {
        $letters = '';
        while ($serial > 0) {
            $serial--;
            $letters = chr(65 + ($serial % 26)) . $letters;
            $serial = intdiv($serial, 26);
        }

        return $letters;
    }

    public function register(array $data): object
    {
        $this->assertInstalled();

        return $this->db()->transaction(function () use ($data) {
            $this->rejectDuplicate($data);
            $now = now();
            $id = $this->db()->table('survey_companies')->insertGetId($data + [
                'beacon_letters' => null,
                'is_active' => 0,
                'status' => self::PENDING,
                'created_by' => null,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $this->db()->table('survey_companies')->where('id', $id)->first();
        });
    }

    /**
     * Edit a company (user, 2026-11-12): name, RC No., phone, email and address. Its surveyors' accounts and its own
     * login carry the company name / RC No., so they follow; the company login also takes the new phone, email and
     * address (where its sign-in codes go). Status and beacon prefix are untouched. Before/after go to the log.
     */
    public function update(int $id, array $data): object
    {
        $this->assertInstalled();

        return $this->db()->transaction(function () use ($id, $data) {
            $before = $this->db()->table('survey_companies')->where('id', $id)->lockForUpdate()->first();
            abort_unless($before, 404);

            $nameKey = self::duplicateKey($data['name'] ?? '');
            $rcKey = self::duplicateKey($data['company_rc_no'] ?? '');
            foreach ($this->db()->table('survey_companies')->where('id', '<>', $id)->get(['name', 'company_rc_no']) as $other) {
                if ($nameKey !== '' && $nameKey === self::duplicateKey($other->name)) {
                    throw ValidationException::withMessages(['name' => "Another company is already registered as {$other->name}."]);
                }
                if ($rcKey !== '' && $rcKey === self::duplicateKey($other->company_rc_no)) {
                    throw ValidationException::withMessages(['company_rc_no' => "This RC number already belongs to {$other->name}."]);
                }
            }

            $this->db()->table('survey_companies')->where('id', $id)->update($data + ['updated_by' => Auth::id(), 'updated_at' => now()]);
            $accounts = $this->db()->table('surveyor_portal_accounts')->where('company_id', $id);
            (clone $accounts)->update(['company_name' => $data['name'], 'company_rc_no' => $data['company_rc_no'], 'updated_at' => now()]);

            $login = (clone $accounts)->where('surveyor_type', SurveyorPortalAccount::COMPANY)->first();
            if ($login) {
                $phone = SurveyorPortalAccount::normalizePhone((string) $data['phone']) ?: trim((string) $data['phone']);
                $address = array_intersect_key($data, array_flip(SurveyorPortalAccount::addressColumns('addr_')));
                $this->db()->table('surveyor_portal_accounts')->where('id', $login->id)
                    ->update($address + ['name' => $data['name'], 'phone' => $phone, 'email' => $data['email'], 'updated_at' => now()]);
            }

            Log::info('MLPP-SG company edited', ['company' => $id, 'by' => Auth::id(), 'before' => (array) $before, 'after' => $data]);

            return $this->db()->table('survey_companies')->where('id', $id)->first();
        });
    }

    public function approve(int $id): object
    {
        $this->assertInstalled();

        $company = $this->db()->transaction(function () use ($id) {
            $company = $this->db()->table('survey_companies')->where('id', $id)->lockForUpdate()->first();
            abort_unless($company, 404);
            if ($company->status !== self::PENDING) {
                throw ValidationException::withMessages(['company' => "{$company->name} is already {$company->status}."]);
            }

            $used = $this->db()->table('survey_companies')->whereNotNull('beacon_letters')->pluck('beacon_letters')->all();
            $letters = self::nextBeaconLetters($used);
            $this->db()->table('survey_companies')->where('id', $id)->update([
                'beacon_letters' => $letters,
                'is_active' => 1,
                'status' => self::APPROVED,
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'review_note' => null,
                'updated_by' => Auth::id(),
                'updated_at' => now(),
            ]);

            return $this->db()->table('survey_companies')->where('id', $id)->first();
        });

        $this->syncPrefixLookup();   // the prefix lookup's is_used (2026-12-04)
        Log::info('Survey company approved', ['company' => $company->id, 'beacon_letters' => $company->beacon_letters, 'by' => Auth::id()]);

        return $company;
    }

    public function reject(int $id, string $note): object
    {
        $this->assertInstalled();

        $company = $this->db()->transaction(function () use ($id, $note) {
            $company = $this->db()->table('survey_companies')->where('id', $id)->lockForUpdate()->first();
            abort_unless($company, 404);
            if ($company->status !== self::PENDING) {
                throw ValidationException::withMessages(['company' => "{$company->name} is already {$company->status}."]);
            }

            $this->db()->table('survey_companies')->where('id', $id)->update([
                'is_active' => 0,
                'status' => self::REJECTED,
                'review_note' => $note,
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'updated_by' => Auth::id(),
                'updated_at' => now(),
            ]);

            return $this->db()->table('survey_companies')->where('id', $id)->first();
        });

        Log::info('Survey company registration rejected', ['company' => $company->id, 'by' => Auth::id()]);

        return $company;
    }

    private function rejectDuplicate(array $data): void
    {
        $nameKey = self::duplicateKey($data['name'] ?? '');
        $rcKey = self::duplicateKey($data['company_rc_no'] ?? '');
        $companies = $this->db()->table('survey_companies')->get(['id', 'name', 'company_rc_no', 'status', 'is_active']);

        foreach ($companies as $company) {
            $sameName = $nameKey !== '' && $nameKey === self::duplicateKey($company->name);
            $sameRc = $rcKey !== '' && $rcKey === self::duplicateKey($company->company_rc_no);
            if ($sameName || $sameRc) {
                $field = $sameRc && ! $sameName ? 'company_rc_no' : 'name';
                $message = match ($company->status ?? ($company->is_active ? self::APPROVED : self::REJECTED)) {
                    self::APPROVED => $sameRc && ! $sameName
                        ? 'This RC number already belongs to an approved company. Select that company from the Private company list.'
                        : 'This company already exists. Select it from the Private company list.',
                    self::PENDING => 'A registration for this company is already waiting for approval.',
                    default => 'A registration for this company already exists. Contact the Office of the Surveyor General.',
                };
                throw ValidationException::withMessages([
                    $field => $message,
                ]);
            }
        }

        $legacy = $this->db()->table('surveyor_portal_accounts')
            ->where('surveyor_type', 'Private')
            ->where('status', '!=', 'rejected')
            ->get(['company_name', 'company_rc_no']);
        foreach ($legacy as $account) {
            $sameName = $nameKey !== '' && $nameKey === self::duplicateKey($account->company_name);
            $sameRc = $rcKey !== '' && $rcKey === self::duplicateKey($account->company_rc_no);
            if ($sameName || $sameRc) {
                $field = $sameRc && ! $sameName ? 'company_rc_no' : 'name';
                throw ValidationException::withMessages([
                    $field => 'This company already has a surveyor registration. Select the existing company or contact the Office of the Surveyor General.',
                ]);
            }
        }
    }

    /*
     | Manual Assign Beacon Prefix (user, 2026-12-02): the single letters F, J, L, M, N, O, P, Q, U, V, W, X and Y were left
     | out of the list of prefixes given to us, so they can go to companies by hand (e.g. to the companies given AA-AE).
     | As with Land FC's "Use a missing serial number", the officer picks; the system never hands them out by itself
     | (nextBeaconLetters still starts at AA). Every prefix, picked or typed, is checked for duplicates first.
     */

    /** Single letters (A-Z) that no company, issued beacon, pool or Beacon Prefix row holds: the "missing" prefixes. */
    public function missingLetters(): array
    {
        $db = $this->db();
        $schema = Schema::connection('sqlsrv');
        $held = array_fill_keys(array_map(fn ($v) => mb_strtoupper(trim((string) $v)),
            $db->table('survey_companies')->whereNotNull('beacon_letters')->pluck('beacon_letters')->all()), true);
        if ($schema->hasTable('survey_beacon_numbers')) {
            $held += array_fill_keys($db->table('survey_beacon_numbers')->whereNull('deleted_at')
                ->selectRaw("DISTINCT UPPER(LEFT(beacon_series, CHARINDEX('|', beacon_series + '|') - 1)) AS p")->pluck('p')->all(), true);
        }
        if ($schema->hasTable('survey_beacon_pool')) {
            $held += array_fill_keys($db->table('survey_beacon_pool')->distinct()->pluck('prefix')->map(fn ($v) => mb_strtoupper($v))->all(), true);
        }
        if ($schema->hasTable('survey_beacon_prefixes')) {
            $held += array_fill_keys($db->table('survey_beacon_prefixes')->pluck('prefix')->map(fn ($v) => mb_strtoupper(trim((string) $v)))->all(), true);
        }

        return array_values(array_filter(range('A', 'Z'), fn ($l) => ! isset($held[$l])));
    }

    /** The company beacon prefix lookup (user, 2026-12-04), once its migration has run. */
    public function prefixLookupInstalled(): bool
    {
        return Schema::connection('sqlsrv')->hasTable('survey_company_beacon_prefixes');
    }

    /**
     * Set is_used / used_by on the prefix lookup from who holds each prefix now: a company (its name), beacon numbers
     * already issued under it, the Public Beacon Pool, or the Beacon Prefix list. Only rows whose state changed are
     * written. Run before the drop-down is shown and after a prefix is assigned or a company approved.
     */
    public function syncPrefixLookup(): void
    {
        if (! $this->prefixLookupInstalled()) return;
        $db = $this->db();
        $schema = Schema::connection('sqlsrv');
        $held = [];
        $hold = function (?string $p, string $by, ?int $companyId = null) use (&$held) {
            $p = mb_strtoupper(trim((string) $p));
            if ($p !== '' && ! isset($held[$p])) $held[$p] = [$by, $companyId];
        };
        foreach ($db->table('survey_companies')->whereNotNull('beacon_letters')->get(['id', 'name', 'beacon_letters']) as $c) $hold($c->beacon_letters, (string) $c->name, (int) $c->id);
        if ($schema->hasTable('survey_beacon_numbers')) {
            foreach ($db->table('survey_beacon_numbers')->whereNull('deleted_at')
                ->selectRaw("DISTINCT UPPER(LEFT(beacon_series, CHARINDEX('|', beacon_series + '|') - 1)) AS p")->pluck('p') as $p) $hold($p, 'Issued beacon numbers');
        }
        if ($schema->hasTable('survey_beacon_pool')) foreach ($db->table('survey_beacon_pool')->distinct()->pluck('prefix') as $p) $hold($p, 'Public Beacon Pool');
        if ($schema->hasTable('survey_beacon_prefixes')) foreach ($db->table('survey_beacon_prefixes')->pluck('prefix') as $p) $hold($p, 'Beacon Prefix list');

        foreach ($db->table('survey_company_beacon_prefixes')->get(['id', 'prefix', 'is_used', 'used_by', 'used_by_company_id']) as $r) {
            [$by, $cid] = $held[mb_strtoupper($r->prefix)] ?? [null, null];
            $used = $by !== null;
            if ((bool) $r->is_used !== $used || (string) $r->used_by !== (string) $by || (int) $r->used_by_company_id !== (int) $cid) {
                $db->table('survey_company_beacon_prefixes')->where('id', $r->id)->update([
                    'is_used' => $used, 'used_by' => $by ? mb_substr($by, 0, 255) : null, 'used_by_company_id' => $cid, 'updated_at' => now(),
                ]);
            }
        }
    }

    /** The prefixes the drop-down offers: the lookup's unused ones, single letters first. */
    public function freePrefixes(): array
    {
        if (! $this->prefixLookupInstalled()) return [];
        $this->syncPrefixLookup();

        return $this->db()->table('survey_company_beacon_prefixes')->where('is_used', 0)->orderBy('sort_order')->pluck('prefix')->all();
    }

    /**
     * Who already holds a prefix, as a sentence, or null when it is free. $companyId: the company it is meant for (its
     * own prefix, and beacons issued to it under that prefix, do not count against it).
     */
    public function prefixTakenBy(string $letters, ?int $companyId = null): ?string
    {
        $letters = mb_strtoupper(trim($letters));
        $db = $this->db();
        $schema = Schema::connection('sqlsrv');

        $other = $db->table('survey_companies')->whereRaw('UPPER(LTRIM(RTRIM(beacon_letters))) = ?', [$letters])
            ->when($companyId, fn ($q) => $q->where('id', '<>', $companyId))->first(['id', 'name']);
        if ($other) return "{$letters} is already the prefix of {$other->name}.";

        // Beacons already issued under it (prefix|suffix series) to someone else, or to no company.
        if ($schema->hasTable('survey_beacon_numbers')) {
            $issued = $db->table('survey_beacon_numbers as n')
                ->leftJoin('survey_beacon_register as r', 'r.id', '=', 'n.survey_beacon_register_id')
                ->whereNull('n.deleted_at')
                ->where('n.beacon_series', 'like', str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $letters) . '|%')
                ->when($companyId && $schema->hasColumn('survey_beacon_register', 'company_id'),
                    fn ($q) => $q->where(fn ($w) => $w->whereNull('r.company_id')->orWhere('r.company_id', '<>', $companyId)))
                ->selectRaw('COUNT(*) AS n, MAX(r.company_name) AS company')->first();
            if ($issued && (int) $issued->n > 0) {
                return "{$letters} is already on " . number_format((int) $issued->n) . ' issued beacon number(s)' . ($issued->company ? " ({$issued->company})" : '') . '.';
            }
        }

        if ($schema->hasTable('survey_beacon_pool') && $db->table('survey_beacon_pool')->where('prefix', $letters)->exists()) {
            return "{$letters} is a Public Beacon Pool prefix.";
        }
        if ($schema->hasTable('survey_beacon_prefixes')
            && $db->table('survey_beacon_prefixes')->whereRaw('UPPER(LTRIM(RTRIM(prefix))) = ?', [$letters])->exists()) {
            return "{$letters} is on the Beacon Prefix list (Configurable Entries > Survey).";
        }

        return null;
    }

    /**
     * Give an approved company a prefix by hand: a missing single letter, or one typed (one to three letters). Its old
     * prefix is freed; beacons already issued under the old one keep their numbers. Returns [company, old prefix].
     */
    public function assignPrefix(int $id, string $letters, ?string $reason = null): array
    {
        $letters = mb_strtoupper(trim($letters));
        if (! preg_match('/^[A-Z]{1,3}$/', $letters)) {
            throw ValidationException::withMessages(['letters' => 'The prefix is one to three letters (A-Z).']);
        }
        // Picked from the prefix lookup (user, 2026-12-04), not typed.
        if ($this->prefixLookupInstalled() && ! $this->db()->table('survey_company_beacon_prefixes')->where('prefix', $letters)->exists()) {
            throw ValidationException::withMessages(['letters' => "{$letters} is not on the beacon prefix list. Pick one from the drop-down."]);
        }

        [$company, $old] = $this->db()->transaction(function () use ($id, $letters) {
            $company = $this->db()->table('survey_companies')->where('id', $id)->lockForUpdate()->first();
            abort_unless($company, 404);
            if ($company->status !== self::APPROVED) {
                throw ValidationException::withMessages(['letters' => "{$company->name} is not approved; a prefix is given when it is approved."]);
            }
            $old = trim((string) $company->beacon_letters);
            if (mb_strtoupper($old) === $letters) {
                throw ValidationException::withMessages(['letters' => "{$letters} is already {$company->name}'s prefix."]);
            }
            if ($why = $this->prefixTakenBy($letters, $id)) {
                throw ValidationException::withMessages(['letters' => $why . ' Choose another prefix.']);
            }
            $this->db()->table('survey_companies')->where('id', $id)->update([
                'beacon_letters' => $letters, 'updated_by' => Auth::id(), 'updated_at' => now(),
            ]);

            return [$this->db()->table('survey_companies')->where('id', $id)->first(), $old];
        });

        app(\App\Services\AuditService::class)->logAction('Assign Beacon Prefix', 'SurveyCompany', $id,
            ['beacon_letters' => $old ?: null], ['beacon_letters' => $letters],
            "Beacon prefix of {$company->name}: " . ($old ?: 'none') . " -> {$letters}" . ($reason ? ". Reason: {$reason}" : ''));
        $this->syncPrefixLookup();   // the prefix lookup's is_used (2026-12-04)
        Log::info('Survey company beacon prefix assigned', ['company' => $id, 'from' => $old ?: null, 'to' => $letters, 'by' => Auth::id()]);

        return [$company, $old];
    }

    /** Beacons issued under each company prefix (live numbers of its series), keyed by the upper-case prefix. */
    public function issuedByPrefix(array $prefixes): array
    {
        $prefixes = array_values(array_filter(array_map(fn ($p) => mb_strtoupper(trim((string) $p)), $prefixes)));
        if (! $prefixes || ! Schema::connection('sqlsrv')->hasTable('survey_beacon_numbers')) return [];
        $rows = $this->db()->table('survey_beacon_numbers')->whereNull('deleted_at')
            ->selectRaw("UPPER(LEFT(beacon_series, CHARINDEX('|', beacon_series + '|') - 1)) AS p, COUNT(*) AS n")
            ->groupByRaw("UPPER(LEFT(beacon_series, CHARINDEX('|', beacon_series + '|') - 1))")->get();
        $want = array_flip($prefixes);

        return $rows->filter(fn ($r) => isset($want[$r->p]))->mapWithKeys(fn ($r) => [$r->p => (int) $r->n])->all();
    }

    private static function duplicateKey(?string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $value));
    }

    private function assertInstalled(): void
    {
        $schema = Schema::connection('sqlsrv');
        foreach ([
            'company_rc_no', 'phone', 'email', 'status', 'addr_house', 'addr_plot', 'addr_street', 'addr_street_other',
            'addr_district', 'addr_district_other', 'addr_lga', 'addr_state',
        ] as $column) {
            if (! $schema->hasColumn('survey_companies', $column)) {
                abort(503, 'Company registration is temporarily unavailable while the company registry is being set up.');
            }
        }
    }
}
