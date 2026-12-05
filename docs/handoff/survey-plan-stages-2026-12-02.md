# Survey plan stage updates: paused 2026-12-02 (SQL Server offline)

Source: Kunle's recordings "App plan1" and "New Recording 191" + WhatsApp list (2026-12-02).
Paused because SQL Server `klas` @ 10.50.1.1 went offline (ping and port 1433 time out).

## When the DB is back: check first

- [ ] `select 1` on sqlsrv works and KLAES pages load again.
- [ ] Run the one pending migration (it failed before touching the DB, so nothing to undo):
      `php artisan migrate --path=database/migrations/2026_12_02_120000_create_survey_plan_signatures.php --force`
- [ ] Confirm the table `survey_plan_signatures` exists (empty).

## Already on disk (not yet used by any page)

- `database/migrations/2026_12_02_120000_create_survey_plan_signatures.php`: new table, one row per signature
  (slot checked|passed, signer, signature image path, method password|email|sms, signed_at, reset_at).
- `app/Models/Survey/SurveyPlanSignature.php`

## Still to build

1. **Generate Plan**
   - Remove it from the checking-unit lists (GKN, Exam/Verification) and the SG/DSG lists (stages 2 and 4).
   - Before stage 2 is done: Application Plan only. From stage 3: Final Survey Plan (and Composite) only.
   - Enforce on the server too: `saveApplicationPlan` / `savePublicPlan`.
2. **Upload Type**: Stage 1 uploads are Application Plans: the Type dropdown offers only "Application Plan"
   (KLAES Manual + Digital, portal). The 2 existing plans stay as they are.
3. **Stage 2 steps**: Step 1 Download, Step 2 Check, then either
   - Step 3 Upload (if corrections), or
   - Step 3 Sign + Step 4 Upload of the signed Application Plan (if no corrections).
   Update the tracker's step list too.
4. **Digital signature** (copy the Land 12 pattern: `SurveyReportController::verifySignature`,
   `LandOfficerSignatureService::sendOtp / verifySecondLevelAuth`, Digital Signature Control = `signing_officers`):
   - "Checked By" is signed by the checking officer; "Passed By" by the unit head or a Super Admin (one person may do both).
   - Password, Email OTP or SMS OTP, as set in Digital Signature Control.
   - Signatures print on the Application Plan's Checked by / Passed by lines.
   - A stage 2 reset sets the signatures aside (reset_at).
5. **Plan page shows every stage done**: today, stages 2-4 disappear once done; keep a done card for each.

## Waiting on the user / Kunle

- Digital Upload Stage 1 = Plotting (COGO) → Raw Upload → Generate Plan → Upload: does the plan reach the checking
  unit only after that last Upload (today it goes at save)?
- Is "Raw Upload" the file field already on the Digital Plotting page, or a different file (raw survey data)?
- Who signs which slot: the recommended split (checker → Checked By, unit head → Passed By) is assumed; confirm.

## Before anyone can sign

Each signer needs a Digital Signature Control entry with a signature image. Only "Surveyor Murtala Muhammad Bala"
(plus the admins) is registered now: add the GKN and Exam/Verification checkers and heads.

## Done earlier the same day (live)

Cadastral sheets: the 18 GeoTIFFs are separate layers (one row each + "All sheets"), tiles in
`storage/app/gis-tiles/cadastral-sheets-each`. The old combined set `storage/app/gis-tiles/cadastral-sheets`
(280 MB) is unused: delete when the user says.

## Also from 2026-12-02 (while the DB was offline)

- Done: "Loss of Documents" → "Loss of Document" (MLS commissioning modal + dropdown + JS label, OP Resettlement, Legal Search label).
- Done, untested against data: Legal Search Reports page has a "Consolidated Report" button (report key `legal-search`:
  every legal_search_logs row; filter by date and Search type Official/Commercial; config re-cached).
  **Test when the DB is back:** open Legal Search Reports → Consolidated Report → Preview / PDF / Excel.
- SG and co. see sidebar sections outside Survey: **needs the DB**.
  - File Tracking shows for EVERY user on purpose since 2026-11-27 (Quick Search - User is for everyone). It is the
    only ungated section. Decide: keep it, or show it only to holders of a File Tracking module.
  - Every other section (e.g. Information Products) shows only when the account's `users.assign_role` holds one of its
    modules (Information Products = Letter of Grant/RofO, Occupancy Permit (OP), Site Plan/Parcel Plan, Certificate of
    Occupancy). So the SG/DSG accounts hold such grants. When the DB is back: list each SG/DSG/Survey account's
    non-Survey grants, show the user, back up the rows, remove only what they approve. Also check whether the
    permission grid lists those modules under the Survey department or as "Bonus · any department" rows.
- Done, not yet tried in the browser (the map page needs the DB): right-click a plot or line on the map:
  - "Lengths and bearings…" (read-only table) is replaced by **Length…** and **Bearing…**, each on its own: pick the side
    (the one right-clicked is preselected), type the value, the far corner moves on the map as you type; Save = Finish
    Sketch (corner points / lines / neighbours follow), Cancel puts it back. Greyed with the reason when the user may not
    edit the shape.
  - **Overlap Report…** is greyed unless the server's overlap check finds at least one other plot overlapping
    ("checking…" while it asks; result kept a minute per plot; if the check fails it stays open as before).
  - **Test:** a plot with an overlap (item live, count shown) and one without (greyed); Length 30 → side redraws; Save
    persists; Cancel restores.
- Done, not yet run (needs the DB): **1st Charting Check** fills blank File Title / Plot No. (records) / Land Use (and the
  missing file_indexing_id) from `file_indexings` when the list opens (`FirstChartingCheckController::fillFromIndexing`;
  file_number or temp_file_no; blanks only; logged; a failure never stops the page). **Test:** open the Direct
  Allocation tab: RES-2018-473 / -854 / -3049 / -853 / -3335 / -837 should fill if indexed; check laravel.log for
  "filled from indexing" and that typed values were untouched.
- DB back late on 2026-12-02. 1st Charting Check: 61 entries have a blank, none of them indexed yet (RES-2018-473 etc. not
  indexed), so nothing to fill until they are indexed. Manual Assign Beacon Prefix: built, tested (rolled back), live.
  Still to try in a browser: Legal Search consolidated report, map Length/Bearing/Overlap, survey_plan_signatures migration (not run).
- Checked once the DB was back (2026-12-02 night): signatures migration RUN (empty table); Legal Search consolidated report
  OK (1,469 searches; none logged as Official yet: 1,354 no type, 115 Commercial); map menu OK in a browser (non-overlapping
  plot: Overlap Report greyed "no other plot overlaps this one"; overlapping plot: "overlaps 5 plots"; Length +10 m and
  Bearing N 45 E move the corner live, Cancel restores, nothing saved). SG sidebar: the SG/DSG (#101652, #101653) hold
  Site Plan/Parcel Plan (→ Information Products) and Compensation/Resettlement + Resettlement/Compensation (→ Programmes),
  all three filed under the Survey department in user_roles; Dashboard (#101652) is a bonus module. Fix awaits the user.
- SG sidebar: ON HOLD (user, 2026-12-02: "leave this sidebar update for now"). Finding: the three links are dead
  (/documents/site-plan, /programmes/resettlement/governors-list, /commissioners-list all "Route not found"). Proposed:
  remove the dead links so Information Products / Programmes stop showing for the SG/DSG; not done.

## BUILT 2026-12-02 night (live; tested with a rolled-back script, 21/21 pass; screenshots sent)
- Migration 2026_12_02_200000 (survey_plan_uploads.submitted_at, existing rows = created_at) RUN; signatures table RUN.
- Stage 1: Type = Application Plan only (KLAES + portal). KLAES Digital: Raw Upload required (pdf/img/csv/txt/dxf/zip, 50 MB);
  saved plan held (submitted_at null, off GKN/EV/SG lists, no bell) until Stage 1 step 4 (route survey-plans.submit) after
  Generate Plan (survey_application_plans row). Portal digital still sent at save (portal has no Generate Plan).
- Generate Plan: shared partial _generate_plan_button (phase application before stage 2 done, final after); not on GKN/EV/SG
  lists; server refuses the wrong kind (saveApplicationPlan / savePublicPlan).
- Stage 2: Download → Check → Upload (corrections) | Sign (Checked By = checker, Passed By = unit head / Super Admin; password
  or email OTP; SMS OTP not offered: LandOfficerSignatureService only logs SMS) → Upload signed copy (kind 'checked').
  Reset of stage 2 sets signatures aside. Signatures print on the Application Plan.
- Plan page keeps a done card for stages 2-4. Tracker steps per plan (stageSteps()).
- Also fixed: SignatureImage now reads the public disk root (F:\storage), so Digital Signature Control images show (was "not
  readable" for most; affected Legal Search reports too).
- Portal digital Stage 1 (same 4 steps): ON HOLD (user, 2026-12-02: "since it never had Application Plan before"). If resumed:
  user chose a number-only file lookup for the portal card (file number + plot, never the owner); needs a portal-safe search
  (the global selector and survey-module.lookup.file are staff-only) and portal save/print routes. Nothing built on the portal.
- Beacon prefix change notice: BUILT (SMS key survey_company_prefix_changed, on; email; portal notice).

## Portal digital Stage 1: BUILT 2026-12-02 evening (live, uncommitted; rolled-back test 32/32)
User: "so we have to update the portal too". Same 4 steps as KLAES:
- Raw Upload required on the portal Digital Plotting form (`_plan_details_portal` rawUpload); button "Save (steps 1-2)".
- `SurveyPlanUploads::holdsForStage1` holds every digital plan (portal too); `SurveyPlanStages::submit` takes a portal account.
- Portal routes (kn-mlpp-sg/survey-plans): `lookup-file` (number only: found + plot, never the owner), `{plan}/application-plan/edit`,
  POST `{plan}/application-plan` (save, back to the plan page), GET `{plan}/application-plan` (print, the KLAES view, no Map Graphics), POST `{plan}/submit`.
- New view `surveyor_portal/survey_plans/application_plan_form.blade.php`; office-use entries (Checked by, Passed by, Rank, Date,
  Amount Paid, Receipt No.) are not on it and are kept on save. Stage 1 card on the portal plan page (`show.blade.php`).
- No portal survey plan existed when this went live, so none was caught half-way.
