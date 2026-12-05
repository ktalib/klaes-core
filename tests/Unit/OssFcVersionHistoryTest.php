<?php

namespace Tests\Unit;

use App\Services\RecordVersions\OssFcVersionHistory;
use PHPUnit\Framework\TestCase;

/**
 * OSS FC row versions are walked back from the row as shown now: an edit counts only
 * where its new value is what the row showed, compared as the row prints it.
 */
class OssFcVersionHistoryTest extends TestCase
{
    private function live(array $over = []): array
    {
        return $over + [
            'file_title' => 'EMMANUEL OZOANDINDE', 'land_use' => 'RESIDENTIAL', 'tp_no' => 'TP/KNUPDA/277B',
            'plot_no' => '1121', 'lga' => 'UNGOGO', 'location' => 'FANISAU, UNGOGO, KANO',
        ];
    }

    private function event(string $at, string $via, array $changes, ?string $by = 'X'): array
    {
        return ['at' => $at, 'by' => $by, 'via' => $via, 'changes' => $changes];
    }

    public function test_edits_from_every_screen_become_row_versions(): void
    {
        $versions = (new OssFcVersionHistory())->walkBack($this->live(), [
            $this->event('2026-11-19 16:22:48', 'Land FC', ['file_title' => ['EMMANUEL  OZOADINE', 'EMMANUEL  OZOANDINDE']]),
            $this->event('2026-11-19 16:29:39', 'OSS FC', ['plot_no' => [null, '1121'], 'location' => [null, 'FANISAU, Ungogo, Kano']]),
            $this->event('2026-11-20 11:58:28', 'Land FC', ['tp_no' => ['', 'TP/KNUPDA/277B']]),
        ]);

        $this->assertCount(4, $versions);
        $this->assertTrue($versions[0]['is_original']);
        $this->assertSame('EMMANUEL OZOADINE', $versions[0]['state']['file_title']);
        $this->assertSame('—', $versions[0]['state']['plot_no']);
        $this->assertSame('Land FC', $versions[1]['via']);
        $this->assertSame('EMMANUEL OZOANDINDE', $versions[1]['state']['file_title']);
        $this->assertSame('—', $versions[1]['state']['plot_no']);
        $this->assertSame('1121', $versions[2]['state']['plot_no']);
        $this->assertSame('—', $versions[2]['state']['tp_no']);
        $this->assertSame('2026-11-20 11:58', $versions[3]['at']);
        $this->assertSame('TP/KNUPDA/277B', $versions[3]['state']['tp_no'], 'the newest version is the row as shown');
    }

    public function test_changes_the_row_never_showed_draw_nothing(): void
    {
        $versions = (new OssFcVersionHistory())->walkBack($this->live(), [
            // Capitals only, and RES -> RESIDENTIAL: the row printed the same before and after.
            $this->event('2026-10-19 11:34:00', 'Indexing', ['file_title' => ['emmanuel ozoandinde', 'EMMANUEL OZOANDINDE'], 'land_use' => ['RES', 'RESIDENTIAL']]),
            // A value the row does not show (the OP allottee is not the title).
            $this->event('2026-10-20 09:00:00', 'Land FC', ['file_title' => ['A', 'TUKUR MAMUDA']]),
        ]);

        $this->assertSame([], $versions);
    }

    public function test_the_same_edit_logged_by_two_screens_counts_once(): void
    {
        $versions = (new OssFcVersionHistory())->walkBack($this->live(['lga' => 'UNGOGO']), [
            $this->event('2026-11-19 16:39:58', 'Land FC', ['lga' => ['', 'Ungogo']]),
            $this->event('2026-11-19 16:39:59', 'OSS FC', ['lga' => [null, 'UNGOGO']]),
        ]);

        $this->assertCount(2, $versions);
        $this->assertSame('—', $versions[0]['state']['lga']);
    }

    public function test_a_change_logged_again_later_keeps_its_first_time(): void
    {
        $versions = (new OssFcVersionHistory())->walkBack($this->live(), [
            $this->event('2026-11-19 16:29:39', 'OSS FC', ['plot_no' => [null, '1121']], 'System Admin'),
            $this->event('2026-11-20 11:58:28', 'Land FC', ['plot_no' => ['', '1121'], 'tp_no' => ['', 'TP/KNUPDA/277B']], null),
        ]);

        $this->assertCount(3, $versions);
        $this->assertSame('OSS FC', $versions[1]['via']);
        $this->assertSame('1121', $versions[1]['state']['plot_no']);
        $this->assertSame('—', $versions[1]['state']['tp_no']);
        $this->assertSame('Land FC', $versions[2]['via']);
    }
}
