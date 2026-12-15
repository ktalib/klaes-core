# Survey Plan Management: stage rework, SG signing on the plan, signature quality

**Plan for the production agent (2026-12-15).** It brings together the user's whiteboard spec, the voice notes and the screenshots.

The user will send their own screenshots alongside this plan. Those screenshots, and the live screens, are the source of truth for layout and wording; where this text and a screenshot disagree, follow the screenshot.

## 0. Read first

- **Production code is newer than GitHub.**
  - A trial build was made on GitHub branch `claude/peaceful-goodall-wt1dkf`, commits `69a41f61d` and `b2fe47e33`. It is **reverted** because it was built on the 2026-12-05 code and does not match production.
  - Use it only for ideas. Do **not** copy its views.
  - Build on the production screens as they are now. Keep their components, styles, wording and the Stage 2 "Show on the plan" / "SEND" feature that writes signatures into the surveyor's plan.
- **Follow CLAUDE.md.**
  - Build in the dev clone (`C:\xampp\klas-dev`, `http://127.0.0.1:8088`) on a feature branch, then merge. Deploying to production is a separate step that needs the user's authorisation.
  - Back up affected rows before any write.
  - Run migrations one file at a time with `--path`; `--pretend` does not protect sqlsrv.
  - Never re-run the survey generator scripts.
  - Use `@canDo ... @else ... @endcanDo`.
- **Inspect before changing.** Find the current versions of:
  - `app/Models/Survey/SurveyPlanUpload.php` (STAGES / STAGE_STEPS / isStageOpen / isStageDone);
  - `app/Services/Survey/SurveyPlanStages.php` (check, uploadFinal, sign, reset, signSlot);
  - `app/Http/Controllers/Survey/SurveyPlanUploadController.php`;
  - `resources/views/survey_module/survey_plans/show.blade.php` and `_plan_summary.blade.php`;
  - the surveyor portal plan view and controller;
  - the code that writes Checked By / Passed By onto the plan, and how it stores positions.

## 1. The stages and steps (the user's final spec)

| Stage | Name | Owner (shown at the right of the stage header) | Steps |
|---|---|---|---|
| 1 | **Submission/Upload** | Surveyor | Manual: **Step 1 Upload (Manual)**. Digital: **Step 1 Plot (Digital)**, **Step 2 Upload (Digital)** |
| 2 | **Checking and Passing** | Checking unit (GKN / Exam-Verification) | **Step 1 Download** → **Step 2 Check** → **Step 3 Mark for corrections** (if corrections) **or Step 3 Sign** (if no corrections) → **Step 4 Upload corrections** (if corrections) **or Upload for final signing** (if no corrections) |
| 3 | **Correction** (was "Final Survey Plan") | Surveyor | **Step 1 Download** → **Step 2 Effect corrections** → **Step 3 Upload back to Stage 2** |
| 4 | **SG Signature** | SG/DSG only | **Step 1 Download and check** → **Step 2 Sign** → **Step 3 Upload / Print** |

Stage 2 lists five step lines, with step 3 shown twice, because it branches. Show both step 3 lines in the stage tracker.

### Flow rules

- **No corrections at stage 2:** Checked By and Passed By sign (step 3). Step 4 sends the plan **straight to stage 4 (SG)**. Stage 3 is skipped and shown as "Skipped · no corrections".
- **Corrections at stage 2:** the checker marks them (step 3). The step 4 button must read exactly **"Send back to {surveyor's name} (Stage 3)"**.
  - Stage 3 opens. The surveyor downloads, effects the corrections, and uploads the corrected plan **back to stage 2**.
  - Stage 2 then checks it again. Repeat as many rounds as needed, and show "Corrected plan · check N".
- Stage 3 is only active when there were corrections.
- **Production change to watch:** the live Stage 2 "SEND" step currently sends the signed copy back to the surveyor "for the final survey plan (stage 3)".
  - Under the new flow, no corrections → **stage 4 SG**.
  - Corrections never get stage-2 signatures; signing happens only on the no-corrections branch.
- **Lists and notifications:**
  - The SG signing list must include plans passed at stage 2 with no corrections.
  - The surveyor's "Correction" list (portal and KLAES) must include only plans sent back with corrections.
  - Notify the surveyor on "sent back for correction" and on "passed".
  - Notify the unit when a corrected plan comes back.
  - Notify the SG/DSG when a plan reaches stage 4.
- **Statuses** (suggested):
  - "With the surveyor for correction (stage 3)";
  - "Corrected: awaiting check again";
  - "Passed: awaiting SG signature (stage 4)";
  - "Signed".
- **Existing plans:** plans already passed with no corrections under the old flow will now show as waiting at stage 4. Check with the user how many there are (report the count first).

## 2. Stage 4: the SG signs on the surveyor's own plan (not on a template)

The user rejected signing the generated Final Survey Plan / Application Plan printout. The SG signs the **surveyor's uploaded plan**, the same way stage 2 already writes Checked By / Passed By onto it.

- **Step 1 Download and check.** The plan to download is the newest copy of the surveyor's plan: the stage-2 signed copy if there is one, otherwise the latest corrected plan, otherwise the original. Download comes first, then check.
- **Step 2 Sign.**
  - Sign electronically with a password or email OTP; there is no printing first. Reuse the existing signature-slot component and add an `sg` slot. `survey_plan_signatures.slot` is varchar(20); add `'sg'` to the route `whereIn`s.
  - The signature goes **at the top of the plan, on the SURVEYOR GENERAL line under the heading**.
  - The **day and month** (e.g. "15th December") go on the "……… 20.." date line below it. The year is already printed on the plan, so add only the day and month.
  - Reuse the stage-2 "Show on the plan" placement: drag to move, pull the corner to resize, with sensible defaults for where the SURVEYOR GENERAL line usually sits.
- **Step 3 Upload / Print.**
  - "Finish" writes the SG signature and date into a **copy** of the plan, stored as the signed plan; never overwrite the original.
  - The SG can then download and print it, or upload a hand-signed scan instead ("Signed by hand instead" option).
  - TIFF (or any format the writer cannot handle) → ask for the signed upload.
- Only the SG who signed (or a Super Admin) can move or take off the SG signature, and only while stage 4 is open.

## 3. Reset must include signatures

The step/stage Reset menu gets **"Reset signatures · stage 2"** (Checked By + Passed By) and **"Reset signatures · stage 4"** (SG).

- A reason is required.
- Signatures are set aside (`reset_at`), never deleted. Record the reset in the stage-reset log.
- If that stage was already done, it reopens. Stepping back over a skipped stage 3 goes to stage 2.
- Resetting a stage (the existing reset) also sets aside that stage's signatures.

## 4. Signature quality (new; the user says this is very important)

Many uploaded signatures are blurred, small or faint. Do all four parts.

### 4a. Stop weak uploads

Uploads come in through:
- Digital Signature Control: `LandOfficerSettingsController` store/update, view `digital_signatures/index`;
- `ProfileController` (signature_file);
- `SystemAdmin/ConfigurableEntriesController` (document signatories).

Put one shared service behind all three, e.g. `app/Services/SignatureQuality.php` (GD, no new packages). After cropping to the ink:
- **Size:** ink area at least ~300 px wide and ~80 px tall. Reject tiny images; don't upscale more than 2×.
- **Contrast:** use an Otsu threshold. The ink must be clearly darker than the background; reject faint pencil or grey-on-grey.
- **Sharpness:** variance of the Laplacian above a threshold. Reject blurred images.
- **Clean background:** reject photos with shadows, lines or paper texture (background brightness varies too much).
- **Sensible ink amount:** reject empty images, and reject solid blobs or whole-page photos.

**Calibrate the thresholds on the real signatures first** (see 4d). Don't guess.

Show the reason and a tip, for example: "Too blurred: sign with a black pen on white paper and scan it, or draw it below."

### 4b. Enhance on upload

For a signature that passes:
- convert to greyscale;
- remove the background to transparent (alpha from the threshold, with a soft edge);
- crop to the ink, with padding;
- scale to a standard height (e.g. 240 px);
- even out the ink colour (black or dark blue);
- apply a light unsharp mask;
- save as PNG.

Keep the original file, and store the enhanced one as the signature that gets used. Show a before/after preview, and let the user accept or upload again.

### 4c. Draw option

Add a "Draw your signature" pad (canvas at 2–3× pixel ratio, exported as PNG). The result is sharp by design.

### 4d. Existing signatures

**Read-only report first:** an artisan command such as `signatures:quality-report` that lists each officer/user, their score and the reason. Show the report to the user.

Then, **only with the user's approval** (this is a data change):
- back up the rows;
- produce enhanced copies as new files;
- point the records at the new files;
- keep the old paths.

Officers whose signature still fails should get a banner in Digital Signature Control asking them to upload or draw a new one.

Optional, if the user agrees: block (or warn) at signing time when the signer's signature fails the check.

### 4e. Watch out

`survey_plan_signatures.signature_path` is varchar(500), and the signing code truncates to 500. A signature stored as an inline `data:` URI (thousands of characters) is cut off and renders blank. Store signatures as file paths, and check how production stores them.

## 5. Pitfalls found in the trial build

- The survey module's shared CSS has a `.page` class that hides elements (`_prototype_css*.blade.php`). Don't name a class `page` inside survey views.
- Blade: `@endif@if` with no space between them breaks parsing ("unexpected elseif"). Always put a space between directives.
- Don't keep pdf.js document objects in Alpine reactive state: they break inside its proxy. Hold them in a closure variable.
- FPDI + FPDF (installed) can write into PDF plans, and FPDF handles transparent PNGs, so the signature doesn't cover the plan's lines. GD handles JPG/PNG. A TTF font for the date is in `vendor/dompdf/dompdf/lib/fonts/DejaVuSerif-Italic.ttf`.
- Where the code builds a `new SurveyPlanUpload([...])` in unit tests, use `forceFill`; `fill` triggers a sqlsrv schema lookup.

## 6. Checks before reporting done

1. Manual plan: upload → no corrections → both sign → sent to the SG → SG signs on the plan → the signed copy has the SG signature on the SURVEYOR GENERAL line with day + month; the original is unchanged.
2. Digital plan: Plot → Upload → stage 2.
3. Corrections → the button reads "Send back to {name} (Stage 3)" → the surveyor corrects and uploads back → stage 2 checks again (round 2) → passes → SG.
4. Reset signatures for stage 2 and for stage 4 (done and not done); reset of a stage after a skipped stage 3.
5. Permissions: only the unit checks; only the SG/DSG signs at stage 4; never the plan's own uploader unless a Super Admin.
6. Signature quality:
   - a blurred, a tiny, a faint and a photographed signature are rejected with clear reasons;
   - a good scan is enhanced;
   - the drawn pad works;
   - the report runs read-only.
7. PDF, JPG and PNG plans all get the SG signature; TIFF asks for an upload.
8. Report to the user: files changed, migrations, tests run, screenshots, remaining issues.
