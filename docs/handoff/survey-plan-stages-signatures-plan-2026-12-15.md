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

---

## Appendix: conversation transcript (2026-12-15)

The user's messages are copied **word for word**: they are voice dictation, so wording is rough and some parts repeat. The assistant's replies are summarised in *italics*. The whiteboard photos and screenshots the user sent are not in this file: ask the user for them.

**User, message 1**

> We are supposed to work on survey plan upload in careless call, but the main server is offline for almost 14 hours now. And all the latest updates we did are on the, not all, but most of it we did locally on the system. We haven't committed for about two, for about 4 days now. We haven't committed any code to GitHub. So I don't know. You can check the survey plan. All I just need now is just if you can do it and send screenshot and then wait. Once the server is back online, then we can go ahead and do it on the server directly. Then commit the code to GitHub again. So I don't know, check the survey plan on this repo and see if you can be able to do the update and take some screenshot. Let me provide you with the update details.

*Assistant: first looked at the wrong screen (Survey Plan Extraction).*

**User, message 2**

> No, I think you got the update wrong. It's not survey plan, it's fraction. That's totally different. It's survey plan. So if you're confused, check the sidebar menu, that is admin/menu etc. You will see survey module from there. Then from the sidebar you will see survey plan management or survey management, something like that. Then from there you will see the survey plan upload. It has some steps, about 4 steps, about 4 stages, and each of these stages has steps in it. So it's those steps and stages that we are going to work on actually.

*Assistant: found Survey Plan Management (route `survey-module.survey-plans.*`) on GitHub branch `feature/cadastral-dept-workflow` (last commit 2026-12-05), with 4 stages: Upload / Checking and Passing / Final Survey Plan / Sign and Upload.*

**User, message 3** (with 7 photos: whiteboard notes for each stage, plus a screenshot of the live Stage 2 with "SIGN · Stage 2 · Step 3 of 4" (Checked By / Passed By with "Show on the plan") and "SEND · Stage 2 · Step 4 of 4": "KLAES writes both signatures into the surveyor's plan and sends the signed copy back to … for the final survey plan (stage 3). Nothing to print.")

> Apa pun is. So we need to remix that thing. Now, stage 1. Yeah. I don't draft, so I want you to understand what I put. So stage 1. Yes. We have 3 steps. Yeah. We go 3 step ones. So this step 1, upload, that's into brackets if it is manual. Okay. Continue. And the name of this stage 1 is submission/upload. Okay. -surveyor. That's the survey. So this surveyor, when you write here now, you can put it at the extreme here. That's the person that owns the task. Okay. But the name of that stage is submission/upload. Okay. So step 1 is upload into brackets if it is manual. Okay. Step 1 for digital, the plot into brackets digital. Okay. Then step 2, upload for the, after you've plotted, you have to now upload. Yes. So those are the 3 steps under stage 1. Now for stage 2, which is checking and passing. Okay, added. Oh, okay. So sorry, you can leave the title and read this thing like that. Okay. So this one you have 5 steps, even though step 3 will be repeated. Okay. So step 1 we download. Step 2 check. Yes. Step 3, the first step 3 mark for corrections if there are corrections. Yes. The second step 3, if there is no correction, they can sign. Okay. But once there is correction, there will be step 4. Okay. Instead of the 4 we did here now. Yes. We have to, no vex. I forgot after step 3 signing, there's step 4. It's either if there are corrections, step 4 will be upload for corrections. Yes. But if there's no correction, to be upload for final signing. Okay. Now, please pay attention. Okay. The only reason why there will be step 3 now is if there's correction. So let's take the first scenario. There's no correction from stage 4, step 4, stage 2. Yes. It will go straight to Survey Generals for signing. Okay. Okay. You get? Yes, I get. But once there's correction, then stage 3 will be activated. Okay. So this stage 3 now is no longer final survey plan. Understand. Stage 3 will now be correction. Yes. Now, for that stage 3, the first step will be download. Step 2 will be effect corrections. Yes. Then step 3 will be upload back to stage 2. Okay. You understand? Yes, I understand. From stage 2 now, once it is correct, it moves to stage 4 for SG signature. Yes. You understand? Yes, sir. So now that stage 4 now, you name it SG signature. Okay. Then step 1 will be download and check. Not check, you can't check before you download. You have to download first before you check. Yes. You understand what I'm saying? Yes, I understand. Then step 2, he will sign. So he's signing electronically now. He does not need to print before he signs. Yes. Since that thing is working now. Yes. Now, see where he's signing. Look at where he's going to sign. Look at where his signature is coming. Here. Here. Okay, at the top there. Yes, and then the date will come. Okay, at the top there. I've seen it. But notice that 2020 is already there, so it's the dates and months that will add. I've seen it. Yes, sir. You get it? Yes, sir. Now, then step 3 will now be upload or print. Okay. So there are going to be 4 steps there, not 3 steps there, not 4. Not 4, yes. Yes. You understand? Yes, I understand. So, if there is no correction from stage 2, it moves to stage 4. Okay. But if there is correction, it goes to stage 3. The person will do the corrections and it will move back to stage 2. Okay. Let me snap these stages one by one so that show, because it might not show well in that combined. And also let's add signature to the reset. No, we have a reset for the steps, but we forgot to add signature to it. So let's add signature too as part of the reset. Okay, Yes, we need that correction sharp because they submitted a lot of plans. I don't want to dispute them. Yes, let me start working on it. So here like this, once they say no correction like this, then we'll bring this signing. But once there's correction, this signing, no will come. Okay, you done it? No, it was there before. You've done that part? Yeah, I've done the part before. And once there's correction, send back to then now go back to no, okay. If there's correction, to send back to this way of what for stage 3. Yes. Which is correction page. Yes. So please Power off. send back to this thing, the person into brackets stage for stage 3. Yeah, I've done the part before. And what's the expiration? Send back. This send function will now go back to them. No, okay. If there's correction, to send back to this survey of what's for stage 3. Yes. Which is correction stage. Yes. So please write this, send back to this thing, the person into brackets stage for stage 3. Okay. So the last part is a bit messy. I played more than 3 times, so you have to carefully listen to that part. Then also I will be attaching the screenshot. That is the workflow he did yesterday to the chat so that you can go ahead with the update. You say you can access the production server to take the screenshot. That's true. So I don't know if we can temporarily use SQLite or anything or static. I just need the screenshot once our own server is back online. Then we can now go ahead and do the updates there on the server directly.

*Assistant, how it read the spec (the user did not object to this reading):*
- *Stage 4 has 3 steps (Download and check → Sign → Upload / Print). The dictation says "3 steps there, not 4".*
- *Stage 1 has 1 manual step and 2 digital steps.*
- *The corrections button reads "Send back to {surveyor's name} (Stage 3)".*

*Assistant: built a trial version on GitHub (with sample data) and sent screenshots. That version printed the SG signature on the generated Final Survey Plan printout.*

**User, message 4** (with the trial printout crossed out in red, and the live Stage 2 screenshot again)

> You did not quite get the template. That is a printout. The one we have on production, this is from the second screenshot I sent to you. So check it and see. The signature of SG is up, and the other box is way below, and then the other signatures, and then the header. So check again.

*Assistant: changed the trial so the SG signs on the surveyor's own uploaded plan (SURVEYOR GENERAL line at the top, day and month on the date line, drag to place), and KLAES writes it into a copy of the plan.*

**User, message 5**

> So the server is back online now. So I think you have to undo what you did because the template does not match production and a lot of things are missing. And also there's this feature that we need to add. Most of the signatures that the user uploaded, they are not sharp. They are not sharp at all. So I don't know how we can enhance the signature or prevent users from uploading weak or anyhow signature. That's number one. You can add this to the plan. So number two, what you do is that compile all these updates together. You already have the transcripts and also the screenshots. Make another plan so that I'll copy it, then give it to the production agent, which is Claude. Then you now do the updates. I also send in the screenshot myself. What again? And don't forget the signature part. It's very important. Then and also the template. Yeah.

*Assistant: reverted the trial build and wrote this plan.*

**User, message 6**

> See, but I suggest you should also ask at the end of the survey plan stages signature plan 2026 12/15. So at the end of the document, add the transcript of the conversation there so that it will be easy for the agent to pick around.
