<?php

namespace Tests\Unit\Survey;

use App\Services\Survey\PlanLayouts;
use PHPUnit\Framework\TestCase;

/** Data Driven Pages and Data Frame Properties (Kunle, 2026-11-25) are kept with the saved layout, tidied. */
class PlanLayoutsDdpTest extends TestCase
{
    public function test_data_driven_pages_and_frame_properties_are_kept(): void
    {
        $out = (new PlanLayouts())->clean([
            'paper' => 'A4', 'orient' => 'portrait',
            'frame' => ['x' => 20, 'y' => 20, 'w' => 170, 'h' => 257, 'name' => 'TDP', 'lw' => 0.5, 'color' => '#DC2626'],
            'els' => [['id' => 'e1', 'type' => 'text', 'x' => 10, 'y' => 10, 'text' => 'Plot <dyn type="page" property="plotNo"/>', 'size' => 10]],
            'ddp' => ['on' => true, 'layer' => 'gis-parcels', 'name' => 'plotNo', 'sort' => 'OID', 'asc' => false, 'rot' => '', 'sr' => '', 'pnum' => '',
                'start' => 5, 'ext' => 'fit', 'margin' => 125, 'munit' => 'pct', 'round' => 10, 'sfield' => '', 'show' => 'page', 'cur' => 7117],
        ]);

        $this->assertSame(['x' => 20.0, 'y' => 20.0, 'w' => 170.0, 'h' => 257.0, 'name' => 'TDP', 'lw' => 0.5, 'color' => '#dc2626'], $out['frame']);
        $this->assertSame('Plot <dyn type="page" property="plotNo"/>', $out['els'][0]['text']);
        $this->assertTrue($out['ddp']['on']);
        $this->assertSame('gis-parcels', $out['ddp']['layer']);
        $this->assertSame('plotNo', $out['ddp']['name']);
        $this->assertFalse($out['ddp']['asc']);
        $this->assertSame(5, $out['ddp']['start']);
        $this->assertSame('page', $out['ddp']['show']);
        $this->assertSame(7117, $out['ddp']['cur']);
    }

    public function test_bad_values_fall_back(): void
    {
        $out = (new PlanLayouts())->clean([
            'frame' => ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100, 'lw' => 99, 'color' => 'red'],
            'ddp' => ['on' => 1, 'layer' => '<script>', 'ext' => 'zoom', 'munit' => 'inches', 'margin' => -4, 'round' => 'x', 'start' => -3, 'show' => 'x'],
        ]);

        $this->assertSame(10.0, $out['frame']['lw']);
        $this->assertArrayNotHasKey('color', $out['frame']);
        $this->assertArrayNotHasKey('name', $out['frame']);
        $this->assertSame('', $out['ddp']['layer']);
        $this->assertSame('fit', $out['ddp']['ext']);
        $this->assertSame('pct', $out['ddp']['munit']);
        $this->assertSame(0.0, $out['ddp']['margin']);
        $this->assertSame(10, (int) $out['ddp']['round']);
        $this->assertSame(0, $out['ddp']['start']);
        $this->assertSame('name', $out['ddp']['show']);
    }

    public function test_a_layout_without_ddp_stays_without_it(): void
    {
        $out = (new PlanLayouts())->clean(['paper' => 'A3', 'frame' => ['x' => 1, 'y' => 1, 'w' => 50, 'h' => 50]]);

        $this->assertArrayNotHasKey('ddp', $out);
        $this->assertSame(['x' => 1.0, 'y' => 1.0, 'w' => 50.0, 'h' => 50.0], $out['frame']);
    }
}
