<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyBeaconRegister;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The public beacon numbers still to be issued (CR 03112026 item 14). Public prefixes run A, B ... Z,
 * AA ... ZZ, AAA ... and the pool starts at KDJ 0001 (user, 2026-11-05): anything older is only ever
 * captured by hand. Each prefix holds 0001 to 9999, one row per number.
 *
 * Rows are filled ahead of time by survey:beacon-pool in small chunks, so nobody waits at the Issue
 * window for a new prefix. A number stays in the pool once issued (status Issued); the register is
 * still what records it, and ux_survey_beacon_numbers_live is still the last guard against a duplicate.
 */
class BeaconPool
{
    public const START_PREFIX = 'KDJ';
    public const MAX_SEQ = 9999;
    /** When the free numbers drop below this, the next prefix is filled. */
    public const LOW_WATER = 500;
    /** Rows per insert: 8 columns x 250 stays under sqlsrv's 2,100 parameters, and short (no snapshot isolation). */
    public const CHUNK = 250;

    public const AVAILABLE = 'Available';
    public const ISSUED = 'Issued';

    private static ?bool $installed = null;

    public static function installed(): bool
    {
        return self::$installed ??= Schema::connection('sqlsrv')->hasTable('survey_beacon_pool');
    }

    private static function db()
    {
        return DB::connection('sqlsrv');
    }

    /** The prefix after this one: KDJ -> KDK, KDZ -> KEA, Z -> AA, ZZZ -> AAAA. */
    public static function nextPrefix(string $prefix): string
    {
        $letters = str_split(strtoupper($prefix));
        for ($i = count($letters) - 1; $i >= 0; $i--) {
            if ($letters[$i] !== 'Z') {
                $letters[$i] = chr(ord($letters[$i]) + 1);

                return implode('', $letters);
            }
            $letters[$i] = 'A';
        }

        return 'A' . implode('', $letters);
    }

    /** The stored number, no space: KDJ0001. Screens show it through SurveyBeaconRegister::display(). */
    public static function number(string $prefix, int $seq): string
    {
        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    /** Prefixes filled so far, in issue order, with what is left on each. */
    public static function prefixes(): array
    {
        if (! self::installed()) return [];

        return self::db()->table('survey_beacon_pool')
            ->selectRaw('prefix, COUNT(*) AS total, MAX(seq) AS last_seq, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS available', [self::AVAILABLE])
            ->groupBy('prefix')->orderByRaw('LEN(prefix)')->orderBy('prefix')->get()->all();
    }

    /**
     * Where the Public pool issues from (Configurable Entries > Survey > Public Beacon Pool, user 2026-12-01): a prefix
     * and serial. Numbers before it (earlier prefixes, and lower serials of that prefix) are not offered, but stay in the
     * pool, so a lower start brings them back. No setting: the pool's first number, as before.
     *
     * @return array{prefix:?string, seq:int}
     */
    public static function start(): array
    {
        $v = Schema::connection('sqlsrv')->hasTable('survey_beacon_settings')
            ? self::db()->table('survey_beacon_settings')->where('key', 'public_pool_start')->value('value') : null;
        $j = $v ? json_decode($v, true) : null;

        return ['prefix' => is_array($j) && ! empty($j['prefix']) ? strtoupper((string) $j['prefix']) : null,
                'seq' => is_array($j) ? max(1, min(self::MAX_SEQ, (int) ($j['seq'] ?? 1))) : 1];
    }

    public static function saveStart(string $prefix, int $seq, ?int $by): void
    {
        $row = ['value' => json_encode(['prefix' => strtoupper($prefix), 'seq' => $seq]), 'updated_by' => $by, 'updated_at' => now()];
        $db = self::db();
        $db->table('survey_beacon_settings')->where('key', 'public_pool_start')->exists()
            ? $db->table('survey_beacon_settings')->where('key', 'public_pool_start')->update($row)
            : $db->table('survey_beacon_settings')->insert($row + ['key' => 'public_pool_start', 'created_at' => now()]);
    }

    /** SQL (and bindings) leaving out the pool rows before the start: [where, bindings], or ['', []] with no start. */
    private static function startClause(): array
    {
        $s = self::start();
        if (! $s['prefix']) return ['', []];
        $order = array_map(fn ($p) => $p->prefix, self::prefixes());
        $before = array_slice($order, 0, max(0, (int) array_search($s['prefix'], $order, true)));
        if (! in_array($s['prefix'], $order, true)) $before = [];   // a start on a prefix not filled yet: nothing left out
        $sql = '(prefix <> ? OR seq >= ?)';
        $bind = [$s['prefix'], $s['seq']];
        if ($before) {
            $sql .= ' AND prefix NOT IN (' . implode(',', array_fill(0, count($before), '?')) . ')';
            $bind = array_merge($bind, $before);
        }

        return [$sql, $bind];
    }

    /**
     * Free numbers per prefix FROM THE START on (user, 2026-12-02: the card said "KDJ (7,099 free)" when the start was KDJ
     * 7101 and 7101-9999 were all issued; the 7,099 were the numbers below the start, which are not offered).
     *
     * @return array<string, int> prefix => free from the start
     */
    public static function freeFromStart(): array
    {
        if (! self::installed()) return [];
        [$where, $bind] = self::startClause();

        return self::db()->table('survey_beacon_pool')->where('status', self::AVAILABLE)
            ->when($where, fn ($w) => $w->whereRaw($where, $bind))
            ->selectRaw('prefix, COUNT(*) AS n')->groupBy('prefix')->pluck('n', 'prefix')->map(fn ($n) => (int) $n)->all();
    }

    /** The prefix numbers are coming from now, and how many free numbers there are in all (from the start on). */
    public static function status(): array
    {
        if (! self::installed()) return ['prefix' => null, 'available' => 0];
        [$where, $bind] = self::startClause();
        $q = self::db()->table('survey_beacon_pool')->where('status', self::AVAILABLE)->when($where, fn ($w) => $w->whereRaw($where, $bind));
        $available = (int) (clone $q)->count();
        $open = $available ? (clone $q)->orderByRaw('LEN(prefix)')->orderBy('prefix')->value('prefix') : null;

        return ['prefix' => $open, 'available' => $available];
    }

    /** The prefix the filler should load next, or null while the pool still has plenty. */
    public static function prefixToFill(): ?string
    {
        $all = self::prefixes();
        if (! $all) return self::START_PREFIX;

        $last = end($all);
        // A prefix interrupted part way through is finished first.
        if ((int) $last->last_seq < self::MAX_SEQ) return $last->prefix;

        // Free from the configured start on: numbers before it are never offered, so they don't count (2026-12-01).
        return self::status()['available'] < self::LOW_WATER ? self::nextInChain() : null;
    }

    /**
     * Load the next prefix(es) now until $count numbers are free from the start on (user, 2026-12-01: a 9,600 request
     * stopped at KDJ 9999 because KDK was only ever loaded by the night job, and only once under 500 were left).
     * Call outside any transaction: one prefix is ~10,000 rows. The lock keeps two windows from loading the same prefix.
     */
    public static function ensure(int $count): void
    {
        if (! self::installed() || $count < 1 || self::status()['available'] >= $count) return;

        Cache::lock('survey-beacon-pool-fill', 600)->block(120, function () use ($count) {
            for ($guard = 0; $guard < 100 && self::status()['available'] < $count; $guard++) {
                self::fill(self::nextInChain());
            }
        });
    }

    /** Load one prefix now (a start typed on a prefix not in the pool yet), under the same lock as ensure(). */
    public static function load(string $prefix): array
    {
        return Cache::lock('survey-beacon-pool-fill', 600)->block(120, fn () => self::fill($prefix));
    }

    /**
     * The first prefix not fully loaded, walking on from the start prefix (KDJ, KDK, KDL ...), so the numbers follow
     * on from wherever the start was typed (user, 2026-12-01: "the prefix should be editable").
     */
    public static function nextInChain(): string
    {
        $loaded = [];
        foreach (self::prefixes() as $p) $loaded[$p->prefix] = (int) $p->last_seq;
        $prefix = self::start()['prefix'] ?: self::START_PREFIX;
        for ($i = 0; $i < 10000 && ($loaded[$prefix] ?? 0) >= self::MAX_SEQ; $i++) {
            $prefix = self::nextPrefix($prefix);
        }

        return $prefix;
    }

    /**
     * Load the serials of a prefix not yet in the pool, in short chunks with no wrapping transaction.
     * A number already in the register (captured by hand) goes in as Issued, so it is never offered.
     *
     * @return array{prefix:string, added:int, already_issued:int}
     */
    public static function fill(string $prefix): array
    {
        $prefix = strtoupper($prefix);
        $db = self::db();
        $have = (int) $db->table('survey_beacon_pool')->where('prefix', $prefix)->max('seq');
        $added = 0;
        $taken = 0;

        for ($start = $have + 1; $start <= self::MAX_SEQ; $start += self::CHUNK) {
            $end = min(self::MAX_SEQ, $start + self::CHUNK - 1);
            $used = self::registerLines($prefix, $start, $end);
            $now = now();
            $rows = [];
            for ($seq = $start; $seq <= $end; $seq++) {
                $line = $used[$seq] ?? null;
                $rows[] = [
                    'prefix' => $prefix, 'seq' => $seq, 'beacon_no' => self::number($prefix, $seq),
                    'status' => $line ? self::ISSUED : self::AVAILABLE,
                    'survey_beacon_register_id' => $line,
                    'issued_at' => $line ? $now : null,
                    'created_at' => $now, 'updated_at' => $now,
                ];
                $taken += $line ? 1 : 0;
            }
            $db->table('survey_beacon_pool')->insert($rows);
            $added += count($rows);
        }

        return ['prefix' => $prefix, 'added' => $added, 'already_issued' => $taken];
    }

    /** seq => register line, for the numbers of this prefix already in the register. */
    public static function registerLines(string $prefix, int $from, int $to): array
    {
        return self::db()->table('survey_beacon_numbers')->whereNull('deleted_at')
            ->where('beacon_series', $prefix . '|')->whereBetween('beacon_seq', [$from, $to])
            ->pluck('survey_beacon_register_id', 'beacon_seq')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * The next numbers, without taking them: what the Issue window shows. $skip leaves out those
     * already sitting in the window's table.
     *
     * @return array{prefix:?string, available:int, numbers:array<int,string>}
     */
    public static function peek(int $count, int $skip = 0): array
    {
        if (! self::installed()) return ['prefix' => null, 'available' => 0, 'numbers' => []];

        $status = self::status();
        [$where, $bind] = self::startClause();
        $rows = $count < 1 ? [] : self::db()->table('survey_beacon_pool')->where('status', self::AVAILABLE)
            ->when($where, fn ($w) => $w->whereRaw($where, $bind))
            ->orderByRaw('LEN(prefix)')->orderBy('prefix')->orderBy('seq')
            ->offset(max(0, $skip))->limit($count)->pluck('beacon_no')->all();

        return ['prefix' => $status['prefix'], 'available' => $status['available'],
                'numbers' => array_map([SurveyBeaconRegister::class, 'display'], $rows)];
    }

    /**
     * Take the next numbers for issue. Call inside the save's transaction: the rows stay locked until
     * it commits, and READPAST lets a second person take the following numbers rather than wait.
     * Comes back as unbroken runs, since one register line holds one run.
     *
     * @return array<int, array{prefix:string, from:string, to:string}>
     */
    public static function claim(int $count): array
    {
        if (! self::installed()) {
            throw ValidationException::withMessages(['count' => 'The public beacon pool has not been set up yet.']);
        }

        [$where, $bind] = self::startClause();   // from the configured start on (2026-12-01)
        $rows = self::db()->select(
            "SELECT TOP ({$count}) prefix, seq, beacon_no FROM survey_beacon_pool WITH (UPDLOCK, ROWLOCK, READPAST)
              WHERE status = ?" . ($where ? " AND {$where}" : '') . ' ORDER BY LEN(prefix), prefix, seq', array_merge([self::AVAILABLE], $bind));

        if (count($rows) < $count) {
            throw ValidationException::withMessages(['count' => 'Only ' . count($rows) . " public beacon number(s) are free in the pool; {$count} were asked for."]);
        }

        return self::runs($rows);
    }

    /**
     * Group rows (prefix, seq, beacon_no) into unbroken runs.
     *
     * @param array<int, object> $rows in issue order
     * @return array<int, array{prefix:string, from:string, to:string}>
     */
    public static function runs(array $rows): array
    {
        $runs = [];
        $i = -1;
        foreach (array_values($rows) as $n => $row) {
            $prev = $n ? $rows[$n - 1] : null;
            if (! $prev || $prev->prefix !== $row->prefix || (int) $prev->seq + 1 !== (int) $row->seq) {
                $i++;
                $runs[$i] = ['prefix' => $row->prefix, 'from' => $row->beacon_no, 'to' => $row->beacon_no];
            }
            $runs[$i]['to'] = $row->beacon_no;
        }

        return $runs;
    }

    /** Mark the numbers of a register line as taken, however they reached the register. */
    public static function markIssued(int $entryId, string $series, int $from, int $to): void
    {
        if (! self::installed() || ! str_ends_with($series, '|')) return;

        self::db()->table('survey_beacon_pool')
            ->where('prefix', substr($series, 0, -1))->whereBetween('seq', [$from, $to])
            ->update(['status' => self::ISSUED, 'survey_beacon_register_id' => $entryId, 'issued_at' => now(), 'updated_at' => now()]);
    }

    /** A deleted or changed line gives its numbers back. */
    public static function release(int $entryId): void
    {
        if (! self::installed()) return;

        self::db()->table('survey_beacon_pool')->where('survey_beacon_register_id', $entryId)
            ->update(['status' => self::AVAILABLE, 'survey_beacon_register_id' => null, 'issued_at' => null, 'updated_at' => now()]);
    }
}
