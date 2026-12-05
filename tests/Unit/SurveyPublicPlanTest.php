<?php

namespace Tests\Unit;

use App\Models\Survey\SurveyPublicPlan;
use Tests\TestCase;

/** Public Plan print (user, 2026-11-21): the Imperial sheet prints as name + quarter and number, as on GURJIYA ("WUDIL NW", 81). */
class SurveyPublicPlanTest extends TestCase
{
    public function test_imperial_sheet_splits_into_name_and_number(): void
    {
        $this->assertSame(['sheet' => 'BICHI NE', 'no' => '57'], SurveyPublicPlan::imperialParts('57ne'));
    }

    public function test_an_unlisted_sheet_prints_as_given(): void
    {
        $this->assertSame(['sheet' => '99ZZ', 'no' => ''], SurveyPublicPlan::imperialParts('99zz'));
    }

    public function test_layout_and_single_are_the_two_kinds(): void
    {
        $this->assertSame(['Final Survey Plan', 'Layout (Composite) Plan'], SurveyPublicPlan::KINDS);
    }

    /** Kunle's three plan types (2026-11-21): every kind has a menu name, and each print keeps its own graphics. */
    public function test_each_kind_has_a_menu_name_and_its_own_graphics(): void
    {
        $this->assertSame(['Final Survey Plan', 'Final Survey Plan (Composite)'], array_values(SurveyPublicPlan::KIND_LABELS));
        $this->assertSame(SurveyPublicPlan::KINDS, array_keys(SurveyPublicPlan::KIND_LABELS));
        $this->assertSame(['application', 'final', 'composite'], array_keys(\App\Models\Survey\SurveyPlanPrintGraphic::PRINTS));
    }
}
