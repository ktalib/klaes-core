<?php

namespace Tests\Unit;

use App\Services\Survey\SurveyPlanUploads;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * CR 201102026 item 1a: a plot digitized by hand on the Digital Plotting map is sent as the drawn corners, with no
 * reference beacon and no three-beacon minimum. Typed beacons keep the minimum.
 */
class SurveyPlanDigitizedTest extends TestCase
{
    private function rows(array $xy): array
    {
        return array_map(fn ($p, $i) => ['beacon_no' => 'X' . ($i + 1), 'x' => $p[0], 'y' => $p[1], 'source' => 'digitized'], $xy, array_keys($xy));
    }

    public function test_a_digitized_plot_needs_no_beacon_minimum(): void
    {
        $r = Request::create('/', 'POST', ['digitized' => '1', 'beacons' => $this->rows([['447714.744', '1326586.456'], ['447912.158', '1326601.779']])]);
        $rows = app(SurveyPlanUploads::class)->validatedPlot($r);

        $this->assertCount(2, $rows);
        $this->assertSame('digitized', $rows[0]['source']);
        $this->assertSame('X1', $rows[0]['beacon_no']);
    }

    public function test_a_digitized_plot_must_have_something_drawn(): void
    {
        try {
            app(SurveyPlanUploads::class)->validatedPlot(Request::create('/', 'POST', ['digitized' => '1']));
            $this->fail('An empty digitized plot was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('beacons', $e->errors());
        }
    }

    public function test_typed_beacons_still_need_three(): void
    {
        $beacons = $this->rows([['447714.744', '1326586.456'], ['447912.158', '1326601.779']]);
        try {
            app(SurveyPlanUploads::class)->validatedPlot(Request::create('/', 'POST', ['beacons' => $beacons]));
            $this->fail('Two typed beacons were accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('beacons', $e->errors());
        }
    }

    public function test_only_digitized_plots_are_marked_digitized(): void
    {
        $beacons = $this->rows([['1', '2'], ['3', '4'], ['5', '6']]);
        $rows = app(SurveyPlanUploads::class)->validatedPlot(Request::create('/', 'POST', ['beacons' => $beacons]));

        $this->assertSame('typed', $rows[0]['source']);
    }
}
