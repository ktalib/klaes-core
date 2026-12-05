# KAMMA / KADCA hand-off (2026-11-23, second session)

Apps: `C:\xampp\htdocs\KADCA` (KLAES-CONTROL, Building Plan Approval, serves on 127.0.0.1:8092) and
`C:\xampp\htdocs\KAMMA` (KLAES-METRO, planning recommendation, 127.0.0.1:8091). Laravel 12, no git. Both `.env` point at the
DEV DB `klas_dev_20261007` with their own logins. Never point them at prod `klas`; run no migrations without the user's approval.

## User request this session
"Continue working on KADCA and KAMMA. Finish all the [Soon items] on screen and all the front end. The two portals should have a
landing page, not straight to login, with login and sign-up buttons." Then: the agency logo is the **preloader** for the apps.

## Done this session
- **Preloader:** `resources/views/components/layout/preloader.blade.php` in both apps now shows the agency logo
  (`public/images/logo.png`: KADCA = KLAES-CONTROL, KAMMA = KLAES-METRO) with a green/gold spinning ring, plain CSS/JS (no Alpine),
  light/dark, hides on window load (min `$delay`, max 6 s). Used by `layouts/app` and `layouts/guest`. Old version backed up in the
  session scratchpad `backup-preloader/`.
- Script that lists sidebar leaves with no route ("Soon"): `scratchpad/menu-leaves.php`. To recreate it, walk
  `config/kadca_menu.php` / `config/kamma_menu.php` and print leaves without `'route'`. At the start of this session KADCA had
  72 of 99 unrouted leaves and KAMMA had 44 of 106.

## In progress when usage ran low (background agents; check their file changes before trusting them)
1. **KADCA Soon items** (kadca-dev agent): route every leaf in `config/kadca_menu.php`, copying the KLAES screen for each
   (MD's View, CRM, DMS extras, Archive dashboard/Folio, Information Products, REV-M, Land Records, KAMMA block, KADCA Zonal /
   Field Data / GIS / Memo / Final Conveyance, GIS, Legacy, HR, System Admin). UI-first: forms post to `ui.preview` (routes/ui.php,
   Ui\PreviewController, stores nothing); KLAES data comes from App\Services\Records\KlaesRecords (read-only). Backups go to
   `scratchpad/backup-kadca-soon/`.
2. **KAMMA** (kamma-dev agent): fix the 18 failing tests (DmsTest, LogAFileTest BindingResolution, KlaesAccountTest greeting),
   route all leaves in `config/kamma_menu.php`, and build the KAMMA screens (Shadow File commissioning, processing fee, site visit
   with geocoded photos, zonal KSI wizard, Planning Recommendation + Memo, MD KAMMA approvals, betterment bill with the 4x no-BPA
   penalty, file return to the Ministry, dashboard + reports). Copy from KADCA and change only the branding and data.
3. **Portals** (general agent): a guest landing page at `/portal` in both apps (hero with `images/landing/kano-1..3.webp`,
   services, steps, requirements, fees, contact, FAQ, **Sign in** + **Create account** buttons; a signed-in applicant still goes to
   the dashboard; "Back to home" on login/register; preloader on portal layouts). The KAMMA portal (`routes/portal.php` was an
   empty stub) is copied from the KADCA portal (demo.applicant / kamma-demo, session-only, preview saves). KADCA portal demo:
   demo.applicant / kadca-demo.

To see what changed: compare file modification times after 2026-11-23 against the scratchpad backups, run `php artisan test` in
each app, and run the leaf script again.

## Portals: DONE (agent report)
- `/portal` = guest landing in both apps (LandingController + portal/landing.blade.php, inline CSS, preloader, Sign in + Create
  account); a signed-in applicant is redirected to the dashboard. Login/register have "Back to home".
- KAMMA portal built (copied from KADCA): 6-step request wizard, dashboard, bills (×4 penalty badge), 9-step timeline, notifications,
  profile; demo.applicant / kamma-demo; saves are preview only. Migration written, NOT run:
  `KAMMA/database/migrations/portal/2026_11_23_400001_create_portal_tables.php`.
- Tests: KADCA Portal 16 pass; KAMMA PortalTest 11 pass. curl 200 on /portal, /login, /register in both apps.
- TODO: `npm run build` in KAMMA (portal Tailwind classes + wizard won't work until then). `tests/Feature/QuickSearchTest.php:64`
  in KAMMA has a syntax error (staff agent's file). Placeholders: office address/phone, KAMMA processing fee (demo ₦20,000),
  KAMMA documents list, number formats. Not built: real applicant accounts/SMS, online payment, KAMMA portal error pages.

## Next steps
1. Finish the three items above. Get both test suites green (KADCA was 100/100 before this session).
2. `npm run build` + `php artisan view:clear` in both apps; browser-check the light and dark themes.
3. Go Live links: `C:\xampp\metro-control-launcher\Go Live.cmd` (Cloudflare quick tunnels, new links on each start).
4. Backend phase: run the pending migrations on DEV only, with the user's approval (KAMMA 2026_11_23_000001..3, KADCA portal draft
   migration, any new ones the agents wrote).

## Rules (from the user)
- Copy the KLAES screen (layout, fields, wording, flow) for anything KLAES already has; design only what's new, in KLAES style.
  Never edit `C:\xampp\htdocs\klas` from this work.
- Long forms are wizards (`resources/js/wizard.js` + `<x-wizard-steps>`/`<x-wizard-nav>`, review step). S/N column first;
  row actions in a three-dots dropdown; property order Plot No., District, LGA, Location; light + dark; light sidebar in light mode.
- Roles/permissions and the Zonal Office roles are on hold until last.
- Blade: use `@php … @endphp`, never inline `@php(...)`; put a space after `</x-slot:icon>` before text.
- Own tables use the `kadca_` / `kamma_` prefix; shared KLAES tables use a `source` column (see the kamma-kadca-db skill in
  `~\.claude\skills`). Earlier context: `docs/guides/KAMMA-KADCA` (briefing transcript).
