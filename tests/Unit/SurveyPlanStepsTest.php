<?php

namespace Tests\Unit;

use App\Models\Survey\SurveyPlanFile as PlanFile;
use App\Models\Survey\SurveyPlanSignature as Signature;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Models\User;
use App\Services\Survey\SurveyPlanStages as Stages;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

/**
 * The four stages (Kunle, 2026-11-18; reworked by the user's whiteboard, 2026-12-15): `stage` is the last one done;
 * stage 2 with corrections opens stage 3 (Correction), which goes back to stage 2; with none, stage 4 (SG Signature).
 * The uploader never checks or signs.
 */
class SurveyPlanStepsTest extends TestCase
{
    /** A plan held in memory: no database (forceFill skips the guarded-column lookup). $files: [kind, ...]. */
    private function plan(int $stage, ?string $result = null, array $files = []): Plan
    {
        $p = (new Plan())->forceFill(['stage' => $stage, 'check_result' => $result]);
        $id = 0;
        $p->setRelation('files', new Collection(array_map(function ($kind) use (&$id) {
            $f = (new PlanFile())->forceFill(['kind' => $kind]);
            $f->id = ++$id;

            return $f;
        }, $files)));

        return $p;
    }

    public function test_the_stage_names_and_steps_follow_the_whiteboard(): void
    {
        $this->assertSame([1 => 'Submission/Upload', 2 => 'Checking and Passing', 3 => 'Correction', 4 => 'SG Signature'], Plan::STAGES);
        $this->assertSame('Surveyor', Plan::STAGE_OWNERS[1]);

        $manual = $this->plan(1);
        $this->assertSame([[1, 'Upload (Manual)']], $manual->stageSteps(1));
        $digital = $this->plan(1);
        $digital->plan_method = Plan::METHOD_DIGITAL;
        $this->assertSame([[1, 'Plot (Digital)'], [2, 'Upload (Digital)']], $digital->stageSteps(1));

        // Stage 2: five lines, two of them step 3.
        $this->assertSame([1, 2, 3, 3, 4], array_column($manual->stageSteps(2), 0));
        $this->assertSame(['Download', 'Effect corrections', 'Upload back to Stage 2'], array_column($manual->stageSteps(3), 1));
        $this->assertSame(['Download and check', 'Sign', 'Upload / Print'], array_column($manual->stageSteps(4), 1));
    }

    public function test_the_open_step_follows_the_last_one_done(): void
    {
        $open = fn (Plan $p) => [$p->step_no, $p->stage_label];

        $this->assertSame([2, 'Checking and Passing'], $open($this->plan(Plan::STAGE_UPLOADED)));
        $this->assertSame([3, 'Correction'], $open($this->plan(Plan::STAGE_CORRECTION, 'corrections')));
        $this->assertSame([4, 'SG Signature'], $open($this->plan(Plan::STAGE_CORRECTION, 'none')));
        $this->assertSame([4, 'SG Signature'], $open($this->plan(Plan::STAGE_FINAL)));   // a plan from before 2026-12-15
        $this->assertSame([4, 'Signed'], $open($this->plan(Plan::STAGE_SIGNED, 'none')));
    }

    public function test_corrections_open_stage_3_and_no_corrections_skip_to_stage_4(): void
    {
        $corr = $this->plan(Plan::STAGE_CORRECTION, 'corrections', [PlanFile::KIND_CORRECTION]);
        $this->assertTrue($corr->isStageOpen(3));
        $this->assertFalse($corr->isStageOpen(4));
        $this->assertFalse($corr->generatesFinal(), 'the corrections go on the Application Plan');

        $none = $this->plan(Plan::STAGE_CORRECTION, 'none');
        $this->assertFalse($none->isStageOpen(3));
        $this->assertTrue($none->isStageOpen(4));
        $this->assertTrue($none->correctionSkipped());
        $this->assertFalse($none->isStageDone(3));
        $this->assertSame('Passed: awaiting SG signature (stage 4)', $none->stage_status);

        $signed = $this->plan(Plan::STAGE_SIGNED, 'none');
        $this->assertFalse($signed->isStageDone(3), 'a skipped stage 3 is not shown as done');
        $this->assertTrue($signed->isStageDone(4));
    }

    public function test_a_corrected_plan_goes_back_to_stage_2_and_counts_its_rounds(): void
    {
        // Corrected once, waiting for the check again.
        $back = $this->plan(Plan::STAGE_UPLOADED, 'corrections', [PlanFile::KIND_CORRECTION, PlanFile::KIND_CORRECTED]);
        $this->assertTrue($back->isStageOpen(2));
        $this->assertFalse($back->isStageOpen(3));
        $this->assertSame(1, $back->correctionRounds());
        $this->assertSame('Corrected: awaiting check again', $back->stage_status);
        $this->assertCount(0, $back->currentCorrections(), 'the first round\'s marks are not shown as still to correct');

        // Then passed: stage 3 counts as done (it ran), stage 4 opens.
        $passed = $this->plan(Plan::STAGE_CORRECTION, 'none', [PlanFile::KIND_CORRECTION, PlanFile::KIND_CORRECTED]);
        $this->assertFalse($passed->correctionSkipped());
        $this->assertTrue($passed->isStageDone(3));
        $this->assertTrue($passed->isStageOpen(4));

        // Or more corrections: only the new round's marks are current.
        $again = $this->plan(Plan::STAGE_CORRECTION, 'corrections', [PlanFile::KIND_CORRECTION, PlanFile::KIND_CORRECTED, PlanFile::KIND_CORRECTION]);
        $this->assertSame([3], $again->currentCorrections()->pluck('id')->all());
    }

    public function test_signature_slots_belong_to_their_stage(): void
    {
        $this->assertSame(['checked', 'passed'], Signature::slotsOf(2));
        $this->assertSame(['sg'], Signature::slotsOf(4));
        $this->assertSame(4, Signature::stageOf(Signature::SLOT_SG));
        $this->assertArrayNotHasKey(Signature::SLOT_SG, Signature::SLOTS, 'stage 2 still asks for Checked By and Passed By only');
    }

    public function test_the_uploader_cannot_check_or_sign_their_own_plan(): void
    {
        $u = new User();
        $u->id = 77;
        $plan = (new Plan())->forceFill(['source' => 'klaes']);
        $plan->created_by = 77;

        $this->assertTrue(Stages::isOwnPlan($u, $plan));
        $this->assertTrue(Stages::isStaffUploader($u, $plan));
        $this->assertFalse(Stages::isChecker($u, $plan));
        $this->assertFalse(Stages::isSigner($u, $plan));
    }

    public function test_a_portal_plan_has_no_staff_uploader(): void
    {
        $u = new User();
        $u->id = 77;
        $plan = (new Plan())->forceFill(['source' => 'portal']);
        $plan->created_by = 77;

        $this->assertFalse(Stages::isOwnPlan($u, $plan));
        $this->assertFalse(Stages::isStaffUploader($u, $plan));
    }
}
