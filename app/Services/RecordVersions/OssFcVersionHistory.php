<?php

namespace App\Services\RecordVersions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Record State Versions for the OSS FC / FEFR table (user, 2026-11-21): one "Edited"
 * button per row, its earlier versions drawn as copies of the row, as on Land FC and
 * the Indexed Files table — including edits made before, from indexing or Land FC.
 *
 * The OSS row is drawn from several records, so every logged edit of what the row
 * shows is collected, whichever screen made it:
 *  - Land FC     : fc_record_versions (file_number), since 2026-11-13
 *  - Indexing    : file_snapshots edit saves, since 2026-08-27
 *  - OSS FC      : the OSS application's UPDATED audit_logs rows, since 2026-08-18
 *  - OP card     : fc_record_versions (oss_pra / oss_ic)
 *
 * The versions are walked back from the row as it is shown now: an edit counts only
 * where its new value is what the row showed at that point, compared as the row prints
 * it (upper case, land use in full). So an edit the row never showed, or a duplicate
 * of one already applied, draws nothing.
 */
class OssFcVersionHistory
{
    /** The row's cells a version can differ in (keys of the OSS FC record). */
    public const COLUMNS = ['file_title', 'land_use', 'tp_no', 'plot_no', 'lga', 'location'];

    private const LAND_USE = [
        'RES' => 'RESIDENTIAL',
        'COM' => 'COMMERCIAL',
        'IND' => 'INDUSTRIAL',
        'AGR' => 'AGRICULTURAL',
    ];

    private const LAND_FC_KEYS = [
        'FileName' => 'file_title', 'land_use' => 'land_use', 'tp_no' => 'tp_no',
        'plot_no' => 'plot_no', 'lga' => 'lga', 'location' => 'location',
    ];

    private const INDEXING_PATHS = [
        'identity.file_title' => 'file_title', 'property.land_use_type' => 'land_use', 'property.tp_no' => 'tp_no',
        'property.plot_number' => 'plot_no', 'property.lga' => 'lga', 'property.location' => 'location',
    ];

    private const APPLICATION_KEYS = [
        'applicant_name' => 'file_title', 'land_use' => 'land_use', 'plan_no' => 'tp_no',
        'plot_no' => 'plot_no', 'lga' => 'lga', 'location' => 'location',
    ];

    /** Not file_name: on an OP the name is the allottee, never the row's title. */
    private const OP_CARD_KEYS = [
        'land_use' => 'land_use', 'tp_number' => 'tp_no', 'plot_number' => 'plot_no',
        'lga' => 'lga', 'location' => 'location',
    ];

    private array $userNames = [];

    /**
     * The versions of each row, oldest first; the last is the row as shown now.
     * Rows with no edit the row showed are left out.
     *
     * @param  array<string, array{live: array, sources: array}> $rows  key => the row's
     *         record and its source ids (fn, idx, app, pra, ic)
     * @return array<string, array>
     */
    public function rowVersions(array $rows): array
    {
        $out = [];
        if (empty($rows)) {
            return $out;
        }

        try {
            $events = $this->eventsFor($rows);
        } catch (\Throwable $e) {
            Log::warning('OssFcVersionHistory: could not read the edit history', ['error' => $e->getMessage()]);
            return $out;
        }

        foreach ($rows as $key => $row) {
            $versions = $this->walkBack($row['live'], $events[$key] ?? []);
            if (count($versions) > 1) {
                $out[$key] = $versions;
            }
        }

        return $out;
    }

    /** The row as shown now, then one step back per edit it showed. */
    public function walkBack(array $live, array $events): array
    {
        $state = [];
        foreach (self::COLUMNS as $col) {
            $state[$col] = $this->shown($col, $live[$col] ?? null);
        }

        usort($events, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        // The same change logged again by another screen (or caught up by a later save)
        // belongs to the first: drop a field's repeat of the change it last went through.
        $lastPair = [];
        foreach ($events as &$event) {
            foreach ($event['changes'] as $col => [$from, $to]) {
                if ($this->shown($col, $from) === $this->shown($col, $to)) {
                    unset($event['changes'][$col]);
                    continue;
                }
                $pair = $this->shown($col, $from) . "\0" . $this->shown($col, $to);
                if (($lastPair[$col] ?? null) === $pair) {
                    unset($event['changes'][$col]);
                } else {
                    $lastPair[$col] = $pair;
                }
            }
        }
        unset($event);

        $newestFirst = [];
        foreach (array_reverse($events) as $event) {
            $before = $state;
            foreach ($event['changes'] as $col => [$from, $to]) {
                $from = $this->shown($col, $from);
                $to = $this->shown($col, $to);
                if ($from !== $to && $state[$col] === $to) {
                    $before[$col] = $from;
                }
            }
            if ($before === $state) {
                continue;
            }
            $newestFirst[] = ['state' => $state, 'by' => $event['by'], 'at' => $event['at'], 'via' => $event['via']];
            $state = $before;
        }

        if (empty($newestFirst)) {
            return [];
        }

        $versions = [['state' => $state, 'by' => null, 'at' => null, 'via' => null, 'is_original' => true]];
        foreach (array_reverse($newestFirst) as $v) {
            $versions[] = $v + ['is_original' => false];
        }
        foreach ($versions as $i => &$v) {
            $v['version'] = $i + 1;
            $v['at'] = $v['at'] ? substr((string) $v['at'], 0, 16) : null;
        }
        unset($v);

        return $versions;
    }

    /** Every logged edit of each row's sources: [key => [['at','by','via','changes' => [col => [from, to]]]]]. */
    private function eventsFor(array $rows): array
    {
        $db = DB::connection('sqlsrv');
        $ids = ['fn' => [], 'idx' => [], 'app' => [], 'pra' => [], 'ic' => []];
        foreach ($rows as $key => $row) {
            foreach (array_keys($ids) as $source) {
                $id = (int) ($row['sources'][$source] ?? 0);
                if ($id > 0) {
                    $ids[$source][$id][] = $key;
                }
            }
        }

        $events = [];
        $add = function (array $keys, array $event) use (&$events) {
            if (!empty($event['changes'])) {
                foreach ($keys as $key) {
                    $events[$key][] = $event;
                }
            }
        };

        // Land FC and the OP card: consecutive saved states.
        $stateSources = [
            'file_number' => ['fn', self::LAND_FC_KEYS, 'Land FC'],
            'oss_pra' => ['pra', self::OP_CARD_KEYS, 'OP card'],
            'oss_ic' => ['ic', self::OP_CARD_KEYS, 'OP card'],
        ];
        foreach ($stateSources as $entity => [$source, $keys, $via]) {
            if (empty($ids[$source])) {
                continue;
            }
            $versions = $db->table('fc_record_versions')->where('entity', $entity)
                ->whereIn('record_id', array_keys($ids[$source]))
                ->orderBy('record_id')->orderBy('version')
                ->get(['record_id', 'state', 'edited_by_name', 'created_at'])
                ->groupBy('record_id');
            foreach ($versions as $recordId => $list) {
                $previous = null;
                foreach ($list as $v) {
                    $state = json_decode((string) $v->state, true) ?: [];
                    if ($previous !== null) {
                        $changes = [];
                        foreach ($keys as $from => $col) {
                            if (array_key_exists($from, $state)) {
                                $changes[$col] = [$previous[$from] ?? null, $state[$from]];
                            }
                        }
                        $add($ids[$source][$recordId], ['at' => (string) $v->created_at, 'by' => $v->edited_by_name ?: null, 'via' => $via, 'changes' => $changes]);
                    }
                    $previous = $state;
                }
            }
        }

        // Indexing edit saves.
        if (!empty($ids['idx'])) {
            $snaps = $db->table('file_snapshots')->whereIn('file_indexing_id', array_keys($ids['idx']))
                ->where('source', 'file_indexing.update')
                ->get(['file_indexing_id', 'changes', 'performed_by_name', 'performed_at']);
            foreach ($snaps as $snap) {
                $changes = [];
                foreach (json_decode((string) $snap->changes, true) ?: [] as $change) {
                    $col = self::INDEXING_PATHS[$change['path'] ?? ''] ?? null;
                    if ($col) {
                        $changes[$col] = [$change['from'] ?? null, $change['to'] ?? null];
                    }
                }
                $add($ids['idx'][$snap->file_indexing_id], ['at' => (string) $snap->performed_at, 'by' => $snap->performed_by_name ?: null, 'via' => 'Indexing', 'changes' => $changes]);
            }
        }

        // OSS FC edits of the application.
        if (!empty($ids['app'])) {
            $audits = $db->table('audit_logs')->where('resource_type', 'LandsOneStopShopApplication')
                ->where('action', 'UPDATED')->whereIn('resource_id', array_keys($ids['app']))
                ->get(['resource_id', 'user_id', 'old_values', 'new_values', 'created_at']);
            foreach ($audits as $audit) {
                $old = $this->decode($audit->old_values);
                $changes = [];
                foreach ($this->decode($audit->new_values) as $key => $value) {
                    if (isset(self::APPLICATION_KEYS[$key])) {
                        $changes[self::APPLICATION_KEYS[$key]] = [$old[$key] ?? null, $value];
                    }
                }
                $add($ids['app'][$audit->resource_id], ['at' => (string) $audit->created_at, 'by' => $this->userName((int) $audit->user_id), 'via' => 'OSS FC', 'changes' => $changes]);
            }
        }

        return $events;
    }

    /** A value as the OSS row prints it. */
    public function shown(string $col, $value): string
    {
        $value = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $value)));
        if ($col === 'land_use') {
            $value = self::LAND_USE[$value] ?? $value;
        }

        return ($value === '' || $value === 'N/A' || $value === '—') ? '—' : $value;
    }

    /** audit_logs stores the values JSON-encoded, sometimes twice. */
    private function decode($value): array
    {
        $decoded = json_decode((string) $value, true);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function userName(int $id): ?string
    {
        if ($id < 1) {
            return null;
        }
        if (!array_key_exists($id, $this->userNames)) {
            $user = DB::connection('sqlsrv')->table('users')->where('id', $id)->first(['first_name', 'last_name']);
            $name = $user ? trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) : '';
            $this->userNames[$id] = $name !== '' ? $name : null;
        }

        return $this->userNames[$id];
    }
}
