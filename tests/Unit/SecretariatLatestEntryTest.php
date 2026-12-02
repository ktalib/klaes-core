<?php

namespace Tests\Unit;

use App\Services\FileTracking\SecretariatFileLogService;
use Tests\TestCase;

/**
 * A log-back to Registry (Log a File / Quick Search) is stored at the FRONT of
 * movement_log. When it is newer than the last entry, it is where the file is now
 * (MLKN 3455: back at KANGIS Registry, not still held at Director Deeds).
 */
class SecretariatLatestEntryTest extends TestCase
{
    private function returnEntry(string $at): array
    {
        return ['action' => 'status_updated', 'office_code' => '0008', 'status' => 'logged_out',
            'log_in_date' => substr($at, 0, 10), 'log_in_time' => substr($at, 11, 5), 'timestamp' => $at];
    }

    public function test_newer_registry_return_at_the_front_is_the_latest(): void
    {
        $log = [
            $this->returnEntry('2026-11-30T14:56:43Z'),
            ['office_code' => 'PS', 'status' => 'completed', 'timestamp' => '2026-11-18T13:46:52Z'],
            ['office_code' => 'DD', 'status' => 'active', 'log_in_date' => '2026-11-18', 'log_in_time' => '15:38', 'timestamp' => '2026-11-18T13:48:36Z'],
        ];

        $this->assertSame('0008', SecretariatFileLogService::latestEntry($log)['office_code']);
    }

    public function test_older_registry_return_does_not_override_a_later_movement(): void
    {
        $log = [
            $this->returnEntry('2026-06-01T09:00:00Z'),
            ['office_code' => 'DD', 'status' => 'active', 'log_in_date' => '2026-11-18', 'log_in_time' => '15:38', 'timestamp' => '2026-11-18T13:48:36Z'],
        ];

        $this->assertSame('DD', SecretariatFileLogService::latestEntry($log)['office_code']);
    }

    public function test_plain_log_returns_the_last_entry_and_empty_is_null(): void
    {
        $this->assertSame('B', SecretariatFileLogService::latestEntry([['office_code' => 'A'], ['office_code' => 'B']])['office_code']);
        $this->assertNull(SecretariatFileLogService::latestEntry([]));
        $this->assertNull(SecretariatFileLogService::latestEntry(null));
    }
}
