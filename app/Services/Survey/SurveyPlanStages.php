<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyorPortalAccount;
use App\Models\Survey\SurveyorPortalNotification;
use App\Models\Survey\SurveyPlanFile as PlanFile;
use App\Models\Survey\SurveyPlanSignature as Signature;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Models\User;
use App\Services\UserNotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The four stages of a survey plan, for KLAES and the MLPP-SG portal alike (Kunle, 2026-11-18; reworked by the
 * user's whiteboard, 2026-12-15):
 *
 *   1 Submission/Upload    the surveyor uploads (manual) or plots and uploads (digital) the plan;
 *   2 Checking and Passing the checking unit (GKN or Examination/Verification) downloads and checks it, then
 *                          - corrections:    marks them and sends them back to the surveyor -> stage 3;
 *                          - no corrections: Checked By and Passed By sign, and it goes for final signing -> stage 4;
 *   3 Correction           the surveyor downloads, effects the corrections and uploads back to stage 2 (checked again);
 *   4 SG Signature         the SG/DSG downloads and checks, signs electronically, and uploads / prints.
 *
 * The uploader acts on stages 1 and 3 only: they cannot check or sign their own plan.
 * Every step is told: the staff bell (which the KLAES app mirrors as a push) or the portal's own notices.
 */
class SurveyPlanStages
{
    public function __construct(private UserNotificationService $bell)
    {
    }

    /* ----------------------------------------------------------------- who may act */

    /** The KLAES staff member who uploaded the plan (a portal plan has none). */
    public static function isOwnPlan(?User $u, Plan $plan): bool
    {
        return $u && $plan->source !== 'portal' && $plan->created_by && (int) $plan->created_by === (int) $u->id;
    }

    /**
     * A Super Admin may check or sign a plan they uploaded themselves (user, 2026-11-19: admins upload test plans).
     * The page shows an "Admin override" badge when this is used; everyone else is still kept off their own plan.
     */
    public static function isAdminOverride(?User $u, Plan $plan): bool
    {
        return self::isOwnPlan($u, $plan) && $u->isSuperAdmin();
    }

    /** Stage 2: the plan's unit (or Survey - Records, or a Super Admin), never the uploader (Kunle, 2026-11-18) unless a Super Admin. */
    public static function isChecker(?User $u, Plan $plan): bool
    {
        if (! $u || (self::isOwnPlan($u, $plan) && ! $u->isSuperAdmin())) return false;
        $role = Plan::UNIT_ROLES[$plan->unit] ?? null;

        return ($role && $u->canDo($role, 'view')) || $u->canDo('Survey - Records', 'view') || $u->isSuperAdmin();
    }

    /** Stage 4: the SG or DSG (or a Super Admin); with a plan, never its uploader. */
    public static function isSigner(?User $u, ?Plan $plan = null): bool
    {
        if (! $u || ($plan && self::isOwnPlan($u, $plan) && ! $u->isSuperAdmin())) return false;
        foreach (Plan::SIGNING_ROLES as $role) {
            if ($u->canDo($role, 'view')) return true;
        }

        return $u->isSuperAdmin();
    }

    /** Stage 3: only the surveyor who uploaded a KLAES plan (Kunle, 2026-11-18: "stage three is for the surveyor who did it"). */
    public static function isStaffUploader(?User $u, Plan $plan): bool
    {
        return self::isOwnPlan($u, $plan);
    }

    /**
     * The Sign steps. Stage 2 (Kunle, 2026-12-02): "Checked By" is signed by a checker of the plan's unit, "Passed By" by
     * the unit's head (or a Super Admin); one person holding both may sign both. Stage 4 (2026-12-15): the SG or DSG
     * signs the Surveyor-General line. Never the plan's own uploader, except a Super Admin. Only while that stage is open.
     */
    public static function canSignSlot(?User $u, Plan $plan, string $slot): bool
    {
        if (! $u || ! isset(Signature::ALL_SLOTS[$slot]) || ! $plan->isStageOpen(Signature::stageOf($slot))) return false;
        if (self::isOwnPlan($u, $plan) && ! $u->isSuperAdmin()) return false;

        return match ($slot) {
            Signature::SLOT_CHECKED => self::isChecker($u, $plan),
            Signature::SLOT_PASSED => Plan::isUnitHead($u, (string) $plan->unit),
            Signature::SLOT_SG => self::isSigner($u, $plan),
        };
    }

    /**
     * The signer's signature, as Land 12 finds it: Digital Signature Control (signing_officers) first, then
     * users.signature. ['officer' => ?LandOfficer, 'path' => ?string (only when it can be shown), 'name', 'rank'].
     */
    public static function signerOf(User $u): array
    {
        $officer = \App\Models\LandOfficer::where('user_id', $u->id)->first();
        $path = trim((string) ($officer->signature_file ?? '')) ?: trim((string) ($u->signature ?? ''));

        return [
            'officer' => $officer,
            'path' => $path !== '' && \App\Support\SignatureImage::embeddable($path) !== null ? $path : null,
            'name' => trim((string) ($officer->name ?? '')) ?: trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: (string) $u->name,
            'rank' => trim((string) (($u->rank ?? null) ?: ($officer->rank ?? ''))) ?: null,
        ];
    }

    /**
     * Stage Reset (user, 2026-11-22): who may set a done stage back. The SG/DSG, the head of the plan's unit, or a
     * Super Admin; not the surveyor and not the ordinary checkers.
     */
    public static function canReset(?User $u, Plan $plan): bool
    {
        if (! $u) return false;
        if ($u->isSuperAdmin() || Plan::isUnitHead($u, (string) $plan->unit)) return true;
        foreach (Plan::SIGNING_ROLES as $role) {
            if ($u->canDo($role, 'view')) return true;
        }

        return false;
    }

    /**
     * Set one done stage back (2 Checking and Passing, 3 Correction or 4 SG Signature), on its own (user, 2026-11-22): the later stages
     * stay done. The furthest stage reached moves the plan back a stage; one below it is reopened (reopened_stages)
     * and is redone in place. Stage 1 is the upload itself and is not reset. Nothing is deleted: that stage's files
     * are kept with reset_at, and the reset is recorded with the reason and the plan's values before.
     */
    public function reset(Plan $plan, User $by, int $stage, string $reason): Plan
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the stage is being reset.']);
        }
        if ($stage < Plan::STAGE_CORRECTION || $stage > Plan::STAGE_SIGNED) {
            throw ValidationException::withMessages(['stage' => 'Only stages 2, 3 and 4 can be reset; stage 1 is the upload itself.']);
        }

        return $this->write($plan, function () use ($plan, $by, $stage, $reason) {
            $plan->refresh();
            $from = $plan->stage_no;
            if (! $plan->isStageDone($stage)) {
                throw ValidationException::withMessages(['stage' => "Stage {$stage} of {$plan->upload_ref} is not done, so there is nothing to reset."]);
            }
            $before = $plan->only(['stage', 'status', 'check_result', 'check_location', 'check_note', 'checked_by', 'checked_by_name', 'checked_at', 'signing_method', 'reopened_stages']);
            $before['checked_at'] = $plan->checked_at?->format('Y-m-d H:i:s');
            // That stage's own files only (a check's marked pages, the final plan, the signed copy).
            $aside = PlanFile::where('survey_plan_upload_id', $plan->id)->whereNull('reset_at')->where('stage', $stage)->update(['reset_at' => now()]);

            // That stage's signatures go with it (kept, set aside): Checked By / Passed By at 2, the SG's at 4.
            $this->setSignaturesAside($plan, $stage);
            if ($stage === Plan::STAGE_CORRECTION) {
                $plan->check_result = null;
                $plan->check_location = null;
                $plan->check_note = null;
                $plan->checked_by = null;
                $plan->checked_by_name = null;
                $plan->checked_at = null;
            }
            if ($stage === Plan::STAGE_SIGNED) {
                $plan->signing_method = null;
            }
            $re = $plan->reopenedStages();
            if ($stage === $from) {
                // The furthest stage: the plan steps back; a reopened stage just below it becomes the furthest open one.
                $top = $stage - 1;
                // A plan that passed its first check never went through stage 3 (Correction): step back past it.
                if ($top === Plan::STAGE_FINAL && $plan->correctionSkipped()) $top = Plan::STAGE_CORRECTION;
                while ($top > 1 && in_array($top, $re, true)) $top--;
                $plan->stage = $top;
                $re = array_values(array_filter($re, fn ($n) => $n < $top));
            } else {
                $re[] = $stage;
            }
            sort($re);
            $plan->reopened_stages = $re ? implode(',', array_unique($re)) : null;
            $plan->status = $this->statusFor($plan);
            $plan->saveQuietly();
            $before['signatures_set_aside'] = $this->lastSetAside;

            \App\Models\Survey\SurveyPlanStageReset::create([
                'survey_plan_upload_id' => $plan->id, 'reset_stage' => $stage, 'from_stage' => $from,
                'reason' => mb_substr($reason, 0, 1000), 'before' => $before, 'files_set_aside' => $aside,
                'reset_by' => $by->id, 'reset_by_name' => mb_substr((string) $by->name, 0, 255),
            ]);

            $name = Plan::STAGES[$stage];
            $body = "{$by->name} reset stage {$stage} ({$name}) of {$plan->upload_ref}: {$reason}. " . ($stage === $from ? '' : 'The later stages stay done.');
            $this->tellUploader($plan, "{$plan->upload_ref} reset to stage {$stage}", $body);
            $this->tellUnit($plan, "{$plan->upload_ref} reset to stage {$stage}", $body);
        });
    }

    /**
     * Reset signatures (user, 2026-12-15: "add signature to the reset"): take a stage's signatures off on their own,
     * with a reason, so they can be signed again. Stage 2: Checked By and Passed By; stage 4: the SG's. While the stage
     * is still open only the signatures come off; once it is done its signatures are part of it, so the stage is reset
     * too (see reset()). Kept, set aside (reset_at), and recorded like a stage reset.
     */
    public function resetSignatures(Plan $plan, User $by, int $stage, string $reason): Plan
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the signatures are being reset.']);
        }
        if (! in_array($stage, [Plan::STAGE_CORRECTION, Plan::STAGE_SIGNED], true)) {
            throw ValidationException::withMessages(['stage' => 'Only stage 2 and stage 4 have signatures.']);
        }
        if (! Signature::installed() || ! Signature::where('survey_plan_upload_id', $plan->id)->whereNull('reset_at')->whereIn('slot', Signature::slotsOf($stage))->exists()) {
            throw ValidationException::withMessages(['stage' => "Stage {$stage} of {$plan->upload_ref} has no signature to reset."]);
        }
        if ($plan->isStageDone($stage)) {
            return $this->reset($plan, $by, $stage, 'Signatures reset: ' . $reason);
        }

        return $this->write($plan, function () use ($plan, $by, $stage, $reason) {
            $this->setSignaturesAside($plan, $stage);
            \App\Models\Survey\SurveyPlanStageReset::create([
                'survey_plan_upload_id' => $plan->id, 'reset_stage' => $stage, 'from_stage' => $plan->stage_no,
                'reason' => mb_substr('Signatures reset: ' . $reason, 0, 1000),
                'before' => ['signatures_only' => true, 'signatures_set_aside' => $this->lastSetAside], 'files_set_aside' => 0,
                'reset_by' => $by->id, 'reset_by_name' => mb_substr((string) $by->name, 0, 255),
            ]);
            $names = implode(', ', array_column($this->lastSetAside, 'slot'));
            $body = "{$by->name} took the stage {$stage} signatures off {$plan->upload_ref} ({$names}): {$reason}. They can be signed again.";
            $this->tellUnit($plan, "{$plan->upload_ref}: signatures reset", $body);
            if ($stage === Plan::STAGE_SIGNED) $this->tellSigners($plan, "{$plan->upload_ref}: signature reset", $body);
        });
    }

    /** What the last setSignaturesAside() took off: [['slot' => 'Checked By', 'signer' => name], ...]. */
    private array $lastSetAside = [];

    /** A stage's current signatures, set aside (never deleted). */
    private function setSignaturesAside(Plan $plan, int $stage): void
    {
        $this->lastSetAside = [];
        if (! Signature::installed() || ! ($slots = Signature::slotsOf($stage))) return;
        $rows = Signature::where('survey_plan_upload_id', $plan->id)->whereNull('reset_at')->whereIn('slot', $slots)->get();
        foreach ($rows as $row) {
            $this->lastSetAside[] = ['slot' => Signature::ALL_SLOTS[$row->slot] ?? $row->slot, 'signer' => $row->signer_name];
        }
        if ($rows->isNotEmpty()) Signature::whereIn('id', $rows->pluck('id'))->update(['reset_at' => now()]);
        $plan->unsetRelation('signatures');
    }

    /** The status column after a reset: a reopened stage first, otherwise the furthest stage done. */
    private function statusFor(Plan $plan): string
    {
        $re = $plan->reopenedStages();
        if ($re) return mb_substr('Stage ' . $re[0] . ' Reset', 0, 30);
        if ($plan->stage_no === Plan::STAGE_CORRECTION) {
            return $plan->check_result === 'corrections' ? 'Corrections Sent' : 'Awaiting Signature';
        }

        return Plan::STAGE_CODES[$plan->stage_no];
    }

    /** A stage reset on its own is redone in place: the plan keeps the furthest stage it reached. */
    private function redone(Plan $plan, int $stage): bool
    {
        if (! in_array($stage, $plan->reopenedStages(), true)) return false;
        $re = array_values(array_diff($plan->reopenedStages(), [$stage]));
        $plan->reopened_stages = $re ? implode(',', $re) : null;
        $plan->status = $this->statusFor($plan);

        return true;
    }

    /* ----------------------------------------------------------------- the steps */

    /**
     * Stage 2, Check: whether the plan falls on location ($location: falls | not_falls) and whether there are corrections
     * ($result: corrections | none). User's whiteboard, 2026-12-15:
     *   corrections:    step 3 Mark for corrections, step 4 Upload corrections: back to the surveyor for stage 3
     *                   (Correction). A note is needed; $markups (pages marked on screen, as image data URLs) and $file
     *                   (a marked copy) are optional.
     *   no corrections: step 3 Sign (Checked By and Passed By), step 4 Upload for final signing: straight to the SG/DSG
     *                   for stage 4 (SG Signature); stage 3 is skipped. $file is an optional signed copy: KLAES prints the
     *                   two signatures on the Application Plan itself.
     */
    public function check(Plan $plan, User $by, string $result, string $location, ?string $note, array $markups = [], ?UploadedFile $file = null): Plan
    {
        $this->expectOpen($plan, Plan::STAGE_CORRECTION);
        if (! array_key_exists($result, Plan::CHECK_RESULTS)) {
            throw ValidationException::withMessages(['check_result' => 'Say whether there are corrections.']);
        }
        if (! array_key_exists($location, Plan::CHECK_LOCATIONS)) {
            throw ValidationException::withMessages(['check_location' => 'Say whether the map falls on location.']);
        }
        $note = trim(preg_replace('/\s+/u', ' ', (string) $note));
        $corrections = $result === 'corrections';
        if ($corrections && $note === '') {
            throw ValidationException::withMessages(['note' => 'Say what has to be corrected.']);
        }
        $pngs = $corrections ? array_values(array_filter($markups, fn ($d) => is_string($d)
            && (str_starts_with($d, 'data:image/png;base64,') || str_starts_with($d, 'data:image/jpeg;base64,')))) : [];
        // No corrections: step 3 Sign (Checked By and Passed By, digitally) first. $file is then an optional signed copy;
        // with corrections it is the marked copy.
        $signedCopy = null;
        if (! $corrections && Signature::installed()) {
            $plan->unsetRelation('signatures');
            foreach (Signature::SLOTS as $slot => $label) {
                if (! $plan->signatureIn($slot)) {
                    throw ValidationException::withMessages(['signatures' => "Sign {$label} first (Stage 2, step 3)."]);
                }
            }
        }
        if (! $corrections && $file) {
            $this->checkFile($file, 'signed_file');
            $signedCopy = $file;
        }
        $file = $corrections ? $file : null;

        return $this->write($plan, function () use ($plan, $by, $note, $pngs, $file, $result, $location, $corrections, $signedCopy) {
            if ($signedCopy) {
                $this->storeUpload($plan, Plan::STAGE_CORRECTION, PlanFile::KIND_CHECKED, $signedCopy, $note !== '' ? $note : null, $by, null);
            }
            foreach ($pngs as $i => $data) {
                $jpeg = str_starts_with($data, 'data:image/jpeg;');
                $bytes = base64_decode(substr($data, strpos($data, ',') + 1), true);
                $magicOk = $bytes !== false && ($jpeg ? str_starts_with($bytes, "\xFF\xD8") : str_starts_with($bytes, "\x89PNG"));
                if (! $magicOk || strlen($bytes) > 20 * 1024 * 1024) {
                    throw ValidationException::withMessages(['markups' => 'A marked page could not be read. Draw it again.']);
                }
                $ext = $jpeg ? 'jpg' : 'png';
                $path = $this->dir($plan) . '/' . Str::uuid() . '.' . $ext;
                Storage::disk(Plan::DISK)->put($path, $bytes);
                $this->record($plan, Plan::STAGE_CORRECTION, PlanFile::KIND_CORRECTION, $path,
                    "{$plan->upload_ref}-correction-" . ($i + 1) . '.' . $ext, $jpeg ? 'image/jpeg' : 'image/png', strlen($bytes), $note, $by, null);
            }
            if ($file) {
                $this->storeUpload($plan, Plan::STAGE_CORRECTION, PlanFile::KIND_CORRECTION, $file, $note, $by, null);
            }
            $plan->check_result = $result;
            if (! $this->redone($plan, Plan::STAGE_CORRECTION)) {
                // Stage 2 done. Corrections open stage 3 (Correction); none open stage 4 (SG Signature) at once.
                $plan->stage = Plan::STAGE_CORRECTION;
                $plan->status = $corrections ? 'Corrections Sent' : 'Awaiting Signature';
            }
            $plan->check_location = $location;
            $plan->check_note = $note !== '' ? mb_substr($note, 0, 2000) : null;
            $plan->checked_by = $by->id;
            $plan->checked_by_name = mb_substr((string) $by->name, 0, 255);
            $plan->checked_at = now();
            $plan->saveQuietly();

            $where = Plan::CHECK_LOCATIONS[$location];
            if ($corrections) {
                $this->tellUploader($plan, "Corrections on {$plan->upload_ref}",
                    "{$plan->unit} checked {$plan->upload_ref}: {$where}; corrections: {$note}. Download it, effect the corrections and upload it back for checking (stage 3).");
            } else {
                $this->tellUploader($plan, "Passed: {$plan->upload_ref}",
                    "{$plan->unit} checked and passed {$plan->upload_ref}: {$where}; no corrections" . ($note !== '' ? " ({$note})" : '') . '. It went to the SG/DSG for signing (stage 4).');
                $this->tellSigners($plan, "{$plan->upload_ref} for SG signature",
                    "{$plan->unit} checked and passed {$plan->upload_ref} ({$plan->plan_type}). Download and check it, sign it, then upload or print it.");
            }
        });
    }

    /**
     * Stage 1 step 4 of a digital plan (Kunle, 2026-12-02): the uploader uploads the Application Plan made at step 3
     * (Generate Plan), and only now does the plan go to its checking unit. $by is the KLAES surveyor, or null with the
     * portal surveyor as $account (the portal's own Stage 1, same day).
     */
    public function submit(Plan $plan, ?User $by, UploadedFile $file, ?string $note, ?SurveyorPortalAccount $account = null): Plan
    {
        if ($plan->isSubmitted()) {
            throw ValidationException::withMessages(['application_file' => "{$plan->upload_ref} was already sent to {$plan->unit}."]);
        }
        if (\App\Models\Survey\SurveyApplicationPlan::installed() && ! $plan->applicationPlan()->exists()) {
            throw ValidationException::withMessages(['application_file' => 'Generate the Application Plan first (Stage 1, step 3).']);
        }
        $this->checkFile($file, 'application_file');

        $plan = $this->write($plan, function () use ($plan, $by, $file, $note, $account) {
            $this->storeUpload($plan, Plan::STAGE_UPLOADED, PlanFile::KIND_APPLICATION, $file, trim((string) $note) ?: null, $by, $account);
            $plan->submitted_at = now();
            $plan->saveQuietly();
        });
        app(SurveyPlanUploads::class)->notifySubmitted($plan, $by?->id);

        return $plan;
    }

    /**
     * Stage 2 step 3 (Kunle, 2026-12-02) and stage 4 step 2 (2026-12-15): sign "Checked By", "Passed By" or the
     * Surveyor-General line digitally, after the signer's own password or
     * email OTP (Land 12's Digital Signature Control check). The signature image is the signer's, from Digital Signature
     * Control (or the user's own signature); without one nothing is signed.
     */
    public function signSlot(Plan $plan, User $by, string $slot, string $method, ?string $otp, ?string $password): Signature
    {
        if (! self::canSignSlot($by, $plan, $slot)) {
            throw ValidationException::withMessages(['signature' => 'You cannot sign ' . (Signature::ALL_SLOTS[$slot] ?? 'this') . ' on this plan.']);
        }
        if (! in_array($method, ['password', 'email'], true)) {
            throw ValidationException::withMessages(['signature' => 'Confirm with your password or an email OTP.']);
        }
        $plan->unsetRelation('signatures');
        if ($had = $plan->signatureIn($slot)) {
            throw ValidationException::withMessages(['signature' => Signature::ALL_SLOTS[$slot] . " is already signed by {$had->signer_name}."]);
        }
        $signer = self::signerOf($by);
        if (! $signer['path']) {
            throw ValidationException::withMessages(['signature' => 'You have no signature image: add it in Digital Signature Control first.']);
        }
        if ($method === 'email' && ! $signer['officer']) {
            throw ValidationException::withMessages(['signature' => 'Email OTP needs you in Digital Signature Control; confirm with your password.']);
        }
        $check = app(\App\Services\LandOfficerSignatureService::class)
            ->verifySecondLevelAuth($signer['officer'] ?? new \App\Models\LandOfficer(['user_id' => $by->id]), $method, $otp, $password);
        if (! ($check['success'] ?? false)) {
            throw ValidationException::withMessages(['signature' => $check['message'] ?? 'The check failed.']);
        }

        $row = Signature::create([
            'survey_plan_upload_id' => $plan->id, 'slot' => $slot, 'user_id' => $by->id,
            'signer_name' => mb_substr($signer['name'], 0, 255), 'signer_rank' => $signer['rank'] ? mb_substr($signer['rank'], 0, 255) : null,
            'signature_path' => mb_substr($signer['path'], 0, 500), 'method' => $method, 'signed_at' => now(),
        ]);
        Log::info('Survey plan signed', ['ref' => $plan->upload_ref, 'slot' => $slot, 'by' => $by->id, 'method' => $method]);

        return $row;
    }

    /**
     * Where a signature goes on the surveyor's plan (user, 2026-12-15): saved by its own signer while its stage is
     * open, as fractions of the page. KLAES writes it there when the stage finishes.
     */
    public function placeSignature(Plan $plan, User $by, string $slot, array $place): Signature
    {
        if (! Signature::placeable()) {
            throw ValidationException::withMessages(['signature' => 'Run the placement migration (2026_12_15_100000) first.']);
        }
        $plan->unsetRelation('signatures');
        $row = isset(Signature::ALL_SLOTS[$slot]) ? $plan->signatureIn($slot) : null;
        if (! $row) {
            throw ValidationException::withMessages(['signature' => 'Sign first, then place the signature on the plan.']);
        }
        if ((int) $row->user_id !== (int) $by->id && ! $by->isSuperAdmin()) {
            throw ValidationException::withMessages(['signature' => 'Only ' . $row->signer_name . ' can move this signature.']);
        }
        if (! $plan->isStageOpen(Signature::stageOf($slot))) {
            throw ValidationException::withMessages(['signature' => 'This stage is finished: reset its signatures to sign again.']);
        }
        $f = fn ($k, $min, $max) => isset($place[$k]) && is_numeric($place[$k]) ? max($min, min($max, round((float) $place[$k], 5))) : null;
        $row->forceFill([
            'place_page' => max(1, min(500, (int) ($place['page'] ?? 1))),
            'place_x' => $f('x', 0, 0.98), 'place_y' => $f('y', 0, 0.98), 'place_w' => $f('w', 0.02, 0.9),
            'date_x' => $f('date_x', 0, 0.98), 'date_y' => $f('date_y', 0, 0.98), 'date_w' => $f('date_w', 0.02, 0.9),
        ])->save();

        return $row;
    }

    /** Take a signature off before its stage is sent on: its signer, or a Super Admin. Kept, set aside. */
    public function unsignSlot(Plan $plan, User $by, string $slot): void
    {
        $plan->unsetRelation('signatures');
        $row = isset(Signature::ALL_SLOTS[$slot]) ? $plan->signatureIn($slot) : null;
        if (! $row || ! $plan->isStageOpen(Signature::stageOf($slot))) {
            throw ValidationException::withMessages(['signature' => 'There is no signature to take off.']);
        }
        if ((int) $row->user_id !== (int) $by->id && ! $by->isSuperAdmin()) {
            throw ValidationException::withMessages(['signature' => "Only {$row->signer_name} can take this signature off."]);
        }
        $row->update(['reset_at' => now()]);
    }

    /** The email OTP for the Sign step, sent to the signer's own email (Digital Signature Control). */
    public function signOtp(Plan $plan, User $by, string $slot): array
    {
        if (! self::canSignSlot($by, $plan, $slot)) {
            return ['success' => false, 'message' => 'You cannot sign this on this plan.'];
        }
        $signer = self::signerOf($by);
        if (! $signer['officer']) {
            return ['success' => false, 'message' => 'Email OTP needs you in Digital Signature Control; confirm with your password.'];
        }

        return app(\App\Services\LandOfficerSignatureService::class)->sendOtp($signer['officer'], 'email');
    }

    /**
     * Stage 3 (Correction), step 3 (user's whiteboard, 2026-12-15): the surveyor uploads the corrected plan back to
     * stage 2, and the checking unit checks it again (as many rounds as it takes). Stage 2's earlier answer is kept on
     * the plan until the new check replaces it. Named uploadFinal for the portal, which calls it too.
     */
    public function uploadFinal(Plan $plan, UploadedFile $file, ?User $staff, ?SurveyorPortalAccount $account, ?string $note): Plan
    {
        $this->expectOpen($plan, Plan::STAGE_FINAL);
        $this->checkFile($file, 'final_file');

        return $this->write($plan, function () use ($plan, $file, $staff, $account, $note) {
            $this->storeUpload($plan, Plan::STAGE_FINAL, PlanFile::KIND_CORRECTED, $file, trim((string) $note) ?: null, $staff, $account);
            if (in_array(Plan::STAGE_FINAL, $plan->reopenedStages(), true)) {
                $this->redone($plan, Plan::STAGE_FINAL);
            } else {
                // Back to stage 2: waiting for the check again.
                $plan->stage = Plan::STAGE_UPLOADED;
                $plan->status = 'Corrected - Awaiting Check';
            }
            $plan->saveQuietly();

            $who = $account ? $account->name : ($staff?->name ?? 'The surveyor');
            $this->tellUnit($plan, "{$plan->upload_ref} corrected: check it again",
                "{$who} effected the corrections on {$plan->upload_ref} and uploaded it back for checking (stage 2).");
        });
    }

    /**
     * Stage 4 (SG Signature), step 3 Upload / Print (user's whiteboard, 2026-12-15). Digital: the SG signed electronically
     * at step 2 (slot sg); a scanned or exported signed copy is optional, since KLAES prints the signature on the plan.
     * Manual (kept for a plan signed by hand): the signed copy is required.
     */
    public function sign(Plan $plan, User $by, string $method, ?UploadedFile $file, ?string $note): Plan
    {
        $this->expectOpen($plan, Plan::STAGE_SIGNED);
        if (! in_array($method, [Plan::SIGN_DIGITAL, Plan::SIGN_MANUAL], true)) {
            throw ValidationException::withMessages(['signing_method' => 'Choose Digital or Manual signing.']);
        }
        if ($method === Plan::SIGN_DIGITAL && Signature::installed()) {
            $plan->unsetRelation('signatures');
            if (! $plan->signatureIn(Signature::SLOT_SG)) {
                throw ValidationException::withMessages(['signatures' => 'Sign the plan first (Stage 4, step 2).']);
            }
        }
        if (! $file && ($method === Plan::SIGN_MANUAL || ! Signature::installed())) {
            throw ValidationException::withMessages(['signed_file' => 'Upload the signed copy.']);
        }
        if ($file) $this->checkFile($file, 'signed_file');

        // Signed electronically with no upload (user, 2026-12-15): KLAES writes the SG's signature, and the day and
        // month, into the surveyor's plan where the SG placed it. A plan it cannot write into (TIFF) needs the upload.
        $written = null;
        if (! $file && $method === Plan::SIGN_DIGITAL) {
            $base = $plan->signBase();
            $written = $base ? app(SurveyPlanSignatureWriter::class)->write($plan, $base['path'], $base['name'],
                [$plan->signatureIn(Signature::SLOT_SG)], $this->dir($plan)) : null;
            if (! $written) {
                throw ValidationException::withMessages(['signed_file' => 'KLAES cannot write the signature into this plan'
                    . ($base ? ' (' . strtoupper(pathinfo($base['name'], PATHINFO_EXTENSION)) . ')' : '') . ': print it, sign it and upload the signed copy.']);
            }
        }

        return $this->write($plan, function () use ($plan, $by, $method, $file, $note, $written) {
            if ($file) $this->storeUpload($plan, Plan::STAGE_SIGNED, PlanFile::KIND_SIGNED, $file, trim((string) $note) ?: null, $by, null);
            if ($written) {
                $this->record($plan, Plan::STAGE_SIGNED, PlanFile::KIND_SIGNED, $written['path'], $written['name'], $written['mime'], $written['size'],
                    trim('Signed electronically: KLAES wrote the SG\'s signature into the plan. ' . trim((string) $note)), $by, null);
            }
            $plan->signing_method = $method;
            if (! $this->redone($plan, Plan::STAGE_SIGNED)) {
                $plan->stage = Plan::STAGE_SIGNED;
                $plan->status = Plan::STAGE_CODES[Plan::STAGE_SIGNED];
            }
            $plan->saveQuietly();

            $how = $method === Plan::SIGN_DIGITAL ? 'digitally' : 'by hand';
            $this->tellUploader($plan, "{$plan->upload_ref} is signed",
                "{$plan->upload_ref} ({$plan->plan_type}) was signed {$how} by {$by->name}. Download the signed copy.");
            $this->tellUnit($plan, "{$plan->upload_ref} is signed", "{$plan->upload_ref} was signed {$how} by {$by->name}.");
        });
    }

    /* ----------------------------------------------------------------- files */

    public function checkFile(UploadedFile $file, string $field): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, Plan::FILE_TYPES, true) || $file->getSize() > 25 * 1024 * 1024) {
            throw ValidationException::withMessages([$field => 'Upload a PDF, JPG, PNG or TIFF of at most 25 MB.']);
        }
    }

    private function dir(Plan $plan): string
    {
        return 'app/survey/survey-plans/' . $plan->created_at?->format('Y/m') . '/' . $plan->upload_ref;
    }

    private function storeUpload(Plan $plan, int $stage, string $kind, UploadedFile $file, ?string $note, ?User $staff, ?SurveyorPortalAccount $account): void
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: 'pdf');
        $path = Storage::disk(Plan::DISK)->putFileAs($this->dir($plan), $file, Str::uuid() . '.' . $ext);
        if (! $path) {
            throw new \RuntimeException('The file could not be stored.');
        }
        $this->record($plan, $stage, $kind, $path, mb_substr($file->getClientOriginalName(), 0, 255),
            mb_substr((string) $file->getMimeType(), 0, 120), $file->getSize(), $note, $staff, $account);
    }

    private function record(Plan $plan, int $stage, string $kind, string $path, ?string $name, ?string $mime, ?int $size, ?string $note, ?User $staff, ?SurveyorPortalAccount $account): void
    {
        PlanFile::create([
            'survey_plan_upload_id' => $plan->id, 'stage' => $stage, 'kind' => $kind,
            'file_path' => $path, 'file_name' => $name, 'file_mime' => $mime, 'file_size' => $size,
            'note' => $note !== null ? mb_substr($note, 0, 2000) : null,
            'by_user_id' => $staff?->id, 'by_portal_account_id' => $account?->id,
            'by_name' => $account ? $account->name : $staff?->name,
        ]);
    }

    /* ----------------------------------------------------------------- plumbing */

    /** The stage must be open: the next one, or one reset on its own. */
    private function expectOpen(Plan $plan, int $stage): void
    {
        if (! $plan->isStageOpen($stage)) {
            throw ValidationException::withMessages(['stage' => "{$plan->upload_ref} is at {$plan->stage_label} ({$plan->stage_status}); that step is not open now."]);
        }
    }

    private function expect(Plan $plan, array $stages): void
    {
        if (! in_array($plan->stage_no, $stages, true)) {
            throw ValidationException::withMessages(['stage' => "{$plan->upload_ref} is at {$plan->stage_label} ({$plan->stage_status}); that step is not open now."]);
        }
    }

    private function write(Plan $plan, callable $step): Plan
    {
        DB::connection('sqlsrv')->transaction(function () use ($plan, $step) {
            // Lock the row so two people cannot move the same plan at once.
            DB::connection('sqlsrv')->table('survey_plan_uploads')->where('id', $plan->id)->lockForUpdate()->first();
            $step();
        });
        Log::info('Survey plan stage', ['ref' => $plan->upload_ref, 'stage' => $plan->stage]);

        return $plan->fresh(['files', 'referenceBeacons']);
    }

    private function link(Plan $plan, bool $portal): string
    {
        return $portal ? route('surveyor-portal.survey-plans.show', $plan->id) : route('survey-module.survey-plans.show', $plan->id);
    }

    private function tellUploader(Plan $plan, string $title, string $body): void
    {
        DB::connection('sqlsrv')->afterCommit(function () use ($plan, $title, $body) {
            try {
                if ($plan->source === 'portal' && $plan->surveyor_portal_account_id) {
                    SurveyorPortalNotification::create(['surveyor_portal_account_id' => $plan->surveyor_portal_account_id,
                        'title' => $title, 'body' => $body, 'link' => $this->link($plan, true)]);
                } elseif ($plan->created_by) {
                    $this->bell->create((int) $plan->created_by, 'survey_plan_upload', $title, $body,
                        ['open_path' => parse_url($this->link($plan, false), PHP_URL_PATH)], ['module' => 'survey']);
                }
            } catch (\Throwable $e) {
                Log::warning('Survey plan: uploader not told', ['ref' => $plan->upload_ref, 'error' => $e->getMessage()]);
            }
        });
    }

    private function tellSigners(Plan $plan, string $title, string $body): void
    {
        $this->tellRoles($plan, Plan::SIGNING_ROLES, $title, $body);
    }

    private function tellUnit(Plan $plan, string $title, string $body): void
    {
        $this->tellRoles($plan, array_filter([Plan::UNIT_ROLES[$plan->unit] ?? null]), $title, $body);
    }

    private function tellRoles(Plan $plan, array $roles, string $title, string $body): void
    {
        DB::connection('sqlsrv')->afterCommit(function () use ($plan, $roles, $title, $body) {
            try {
                $users = User::query()
                    ->where(function ($q) use ($roles) {
                        foreach ($roles as $role) {
                            $q->orWhereRaw("',' + REPLACE(ISNULL(assign_role, ''), ', ', ',') + ',' LIKE ?", ['%,' . $role . ',%']);
                        }
                    })
                    ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', 1))
                    ->pluck('id');
                $path = parse_url($this->link($plan, false), PHP_URL_PATH);
                foreach ($users->unique() as $id) {
                    $this->bell->create((int) $id, 'survey_plan_upload', $title, $body, ['open_path' => $path], ['module' => 'survey']);
                }
            } catch (\Throwable $e) {
                Log::warning('Survey plan: role holders not told', ['ref' => $plan->upload_ref, 'error' => $e->getMessage()]);
            }
        });
    }
}
