<?php

namespace Tests\Unit;

use App\Services\Survey\PlanAccessRoad;
use PHPUnit\Framework\TestCase;

/** Access road on the printed survey plans (Kunle, 2026-11-22). */
class PlanAccessRoadTest extends TestCase
{
    /** A 40 x 20 mm plot on the sheet (y down), corners in order, each side with its corner lines. */
    private function plot(): array
    {
        $pts = [[10, 10], [50, 10], [50, 30], [10, 30]];
        $sides = [];
        foreach ($pts as $i => $p) $sides[$i] = ['extA' => [0, 0, 0, 0], 'extB' => [0, 0, 0, 0]];

        return [$pts, $sides];
    }

    public function test_side_numbers_are_cleaned(): void
    {
        $this->assertSame([0, 2], PlanAccessRoad::cleanSides('2,0,9,x,2', 4));
        $this->assertSame([1], PlanAccessRoad::cleanSides([1, '1', 1.5, -1], 4));
        $this->assertSame([], PlanAccessRoad::cleanSides('', 4));
    }

    public function test_one_road_side_draws_two_lines_outside_and_stops_the_corner_lines(): void
    {
        [$pts, $sides] = $this->plot();
        $road = PlanAccessRoad::drawing($pts, $sides, [0]);

        $this->assertCount(2, $road['lines']);   // near and far line
        $this->assertCount(1, $road['labels']);
        // Side 0 is the top (y = 10): the road is above it, outside the plot.
        $this->assertSame(10 - PlanAccessRoad::GAP, $road['lines'][0][0][1]);
        $this->assertSame(10 - PlanAccessRoad::GAP - PlanAccessRoad::WIDTH, $road['lines'][1][0][1]);
        // It runs on past both corners.
        $this->assertSame(10 - PlanAccessRoad::RUN_ON, $road['lines'][0][0][0]);
        $this->assertSame(50 + PlanAccessRoad::RUN_ON, end($road['lines'][0])[0]);
        // No corner line runs on into the road: the side's own and its neighbours' toward it.
        $this->assertArrayNotHasKey('extA', $sides[0]);
        $this->assertArrayNotHasKey('extB', $sides[0]);
        $this->assertArrayNotHasKey('extB', $sides[3]);
        $this->assertArrayNotHasKey('extA', $sides[1]);
        $this->assertArrayHasKey('extB', $sides[1]);
        $this->assertArrayHasKey('extA', $sides[2]);
        // Its beacons' numbers go inside the plot.
        $this->assertSame([0, 1], array_keys($road['inside']));
        $this->assertGreaterThan(10, $road['inside'][0]['y']);
    }

    public function test_corner_sides_meet_and_a_ring_closes(): void
    {
        [$pts, $sides] = $this->plot();
        $road = PlanAccessRoad::drawing($pts, $sides, [0, 1]);
        $this->assertCount(2, $road['lines']);
        $this->assertCount(3, $road['lines'][0]);   // start, the mitre at the shared corner, end
        $this->assertSame([50 + PlanAccessRoad::GAP, 10 - PlanAccessRoad::GAP], $road['lines'][0][1]);

        [$pts, $sides] = $this->plot();
        $ring = PlanAccessRoad::drawing($pts, $sides, [0, 1, 2, 3]);
        $this->assertSame($ring['lines'][0][0], end($ring['lines'][0]));
    }

    public function test_no_road_or_too_few_corners_draws_nothing(): void
    {
        [$pts, $sides] = $this->plot();
        $this->assertSame([], PlanAccessRoad::drawing($pts, $sides, [])['lines']);
        $this->assertArrayHasKey('extA', $sides[0]);
        $line = [[0, 0], [10, 0]];
        $s = [['extA' => [], 'extB' => []]];
        $this->assertSame([], PlanAccessRoad::drawing($line, $s, [0])['lines']);
    }
}
