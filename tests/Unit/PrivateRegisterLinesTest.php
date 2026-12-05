<?php

namespace Tests\Unit;

use App\Services\Survey\PrivateRegisterLines;
use Tests\TestCase;

/** Surveyor's Report (Private) rows from the Private lines of the Beacon Register (user, 2026-11-06). */
class PrivateRegisterLinesTest extends TestCase
{
    private array $group = ['key' => 'RES-2014-1972', 'file_number' => 'RES-2014-1972', 'numbers' => 'A5445J A5446J', 'beacons' => 3, 'points' => 2];

    public function test_a_file_number_is_the_same_file_however_it_was_typed(): void
    {
        $this->assertSame('RES-2014-1972', PrivateRegisterLines::key(' res-2014-1972 '));
        $this->assertNull(PrivateRegisterLines::key('   '));
        $this->assertNull(PrivateRegisterLines::key(null));
    }

    public function test_every_beacon_of_a_register_line_counts_as_in_the_register(): void
    {
        $rec = PrivateRegisterLines::summary($this->group);

        $this->assertSame(3, $rec['beacons']);
        $this->assertSame(3, $rec['in_register']);
        $this->assertSame(0, $rec['flagged']);
        $this->assertSame(2, $rec['points']);
    }

    public function test_the_register_holds_no_traverse_so_those_stay_empty(): void
    {
        $rec = PrivateRegisterLines::summary($this->group);

        foreach (['area', 'perimeter', 'misclosure', 'sketch'] as $k) {
            $this->assertNull($rec[$k], $k);
        }
        $this->assertSame(0, $rec['readings']);
    }

    public function test_coordinate_register_knows_private_points_and_its_view_compiles(): void
    {
        $this->assertArrayHasKey('private', \App\Http\Controllers\Survey\CoordinateRegisterController::SOURCES);
        $this->assertTrue(view()->exists('survey_module.workflow.coordinate_register'));

        // An apostrophe in the page's description once took this page down (2026-11-06).
        $source = file_get_contents(resource_path('views/survey_module/workflow/coordinate_register.blade.php'));
        $compiled = app('blade.compiler')->compileString($source);
        $this->assertNotFalse(token_get_all($compiled, TOKEN_PARSE));

        $table = file_get_contents(resource_path('views/survey_module/partials/sections/_page-coordinate-register.blade.php'));
        $compiledTable = app('blade.compiler')->compileString($table);
        $this->assertNotFalse(token_get_all($compiledTable, TOKEN_PARSE));
        $this->assertStringNotContainsString('<th>Beacon Group</th>', $table);
        // Grouped like the Beacon Register (user, 2026-11-20): a summary row per letter, its points fetched 50 a page.
        $this->assertStringContainsString('<tr class="cr-group" data-group="{{ $g->group_letter }}"', $table);
        $rows = file_get_contents(resource_path('views/survey_module/partials/sections/_coordinate_register_rows.blade.php'));
        $this->assertNotFalse(token_get_all(app('blade.compiler')->compileString($rows), TOKEN_PARSE));
        $this->assertStringContainsString('<strong>{{ $p->point_id }}</strong>', $rows);

        $coordinateController = file_get_contents(app_path('Http/Controllers/Survey/CoordinateRegisterController.php'));
        $this->assertSame(4, substr_count($coordinateController, 'AS group_letter'));
        $this->assertStringContainsString('beacon_from), 1', $coordinateController);

        // The Beacon Register's By issue view already groups and collapses issue rows by the leading letter series.
        $beaconRows = file_get_contents(resource_path('views/survey_module/partials/sections/_beacon_issue_rows.blade.php'));
        $this->assertStringContainsString('class="br-group"', $beaconRows);
        $this->assertStringContainsString('data-series="{{ $group->letters }}"', $beaconRows);

        $beaconView = file_get_contents(resource_path('views/survey_module/partials/sections/_page-beacon-register.blade.php'));
        $compiledBeaconView = app('blade.compiler')->compileString($beaconView);
        $this->assertNotFalse(token_get_all($compiledBeaconView, TOKEN_PARSE));
    }

    public function test_coordinate_groups_include_beacons_and_control_points_by_the_leading_letter(): void
    {
        $points = ['A5428B', 'A5433J', 'KAA001', 'KB150', 'KN302', 'K2400', 'K2449'];
        $groups = array_map(fn ($point) => strtoupper(substr($point, 0, 1)), $points);

        $this->assertSame(['A', 'A', 'K', 'K', 'K', 'K', 'K'], $groups);

        $controller = file_get_contents(app_path('Http/Controllers/Survey/CoordinateRegisterController.php'));
        $this->assertStringContainsString('group_letter, COUNT(*) AS points', $controller);
        $this->assertStringContainsString("orderBy('group_letter')", $controller);

        $beaconController = file_get_contents(app_path('Http/Controllers/Survey/BeaconRegisterController.php'));
        $this->assertStringContainsString('LEFT(beacon_series, 1)', $beaconController);
    }

    public function test_farm_capture_choices_use_the_requested_labels(): void
    {
        $menu = file_get_contents(resource_path('views/survey_module/partials/_capture_land_button.blade.php'));
        $this->assertStringContainsString('<strong>Capture New Farm</strong>', $menu);
        $this->assertStringContainsString('<strong>Capture Existing Farm Record</strong>', $menu);
        $this->assertStringNotContainsString('Capture Existing Farmers List', $menu);

        $page = file_get_contents(resource_path('views/survey_module/compensation/capture_list.blade.php'));
        $this->assertStringContainsString("'Capture Existing Farm Record — KLAES'", $page);
    }

    public function test_the_private_report_uses_the_shared_report_form_and_file_picker(): void
    {
        $form = file_get_contents(resource_path('views/survey_module/partials/sections/_page-gkn-report-form.blade.php'));

        $this->assertStringContainsString("name=\"grid_origin\"", $form);
        $this->assertStringContainsString("name=\"control_points\"", $form);
        $this->assertStringContainsString("'id' => 'srPrivate'", $form);
        $this->assertStringNotContainsString('name="plan_choice"', $form);
        $this->assertStringNotContainsString('name="discrepancies"', $form);
    }

    public function test_ground_check_and_confirmation_forms_are_buttons_below_record_plot_showing(): void
    {
        $page = file_get_contents(resource_path('views/survey_module/compensation/plot_confirmations.blade.php'));

        // The dropdown holds its two choices, and only those.
        // Labels harmonised (user, 2026-11-20): New Plot Showing / Old Plot Showing Register.
        $menu = substr($page, strpos($page, 'role="menu" class="absolute right-0 z-50 w-72'));
        $menu = substr($menu, 0, strpos($menu, '</div>'));
        $this->assertSame(2, substr_count($menu, 'role="menuitem"'));
        $this->assertStringContainsString('New Plot Showing', $menu);
        $this->assertStringContainsString('Old Plot Showing Register', $menu);

        // The two buttons come straight after it, in this order.
        $ground = strpos($page, "onclick=\"pcEntry('new', 'check')\"");
        $confirm = strpos($page, 'onclick="pcConfirmOpen()"');
        $this->assertNotFalse($ground);
        $this->assertGreaterThan(strpos($page, 'role="menu" class="absolute right-0 z-50 w-72'), $ground);
        $this->assertGreaterThan($ground, $confirm);
        $this->assertStringNotContainsString('pcFormTabs', $page);
    }

    public function test_the_counts_open_the_registers_on_the_file_or_the_one_beacon(): void
    {
        $links = PrivateRegisterLines::links($this->group);
        $this->assertStringContainsString('beacon-register?q=RES-2014-1972', $links['beacons']);
        $this->assertStringContainsString('coordinate-register?', $links['coordinates']);
        $this->assertStringContainsString('source=beacon', $links['coordinates']);

        $noFile = PrivateRegisterLines::links(['file_number' => null, 'numbers' => 'A5436J']);
        $this->assertStringContainsString('q=A5436J', $noFile['beacons']);
    }
}
