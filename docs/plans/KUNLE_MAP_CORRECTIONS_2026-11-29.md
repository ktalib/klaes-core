# Kunle's map corrections — recordings 142–145 (2026-11-29)

Screenshots: `docs/plans/plot-fabric-plan-reference/` (1–9). Follow these exactly; no own ideas.

## A. Cadastral map (?url=cadastral) — e-Charting, not plotting
1. Cadastral sees **only the e-Charting layer**, never the plotting layer. Survey sees plotting, never e-Charting.
2. Names: "General Plotting" → **Plotting**; "General e-Charting" → **e-Charting**.
3. e-Charting **starts from the Plan**: a flat Plan table with default fields (screenshot 6): Name, Description, Surveyor, Company, SurveyDate, LegalDate, AngleUnits (Degrees Minutes Seconds), AreaUnits (Square Meters), DistanceUnits (Meters), DirectionFormat (North Azimuth), LineParameters (Radius and Chord Length, Chord), DistanceAtGround (True), CombinedGridFactor (1), TrueMidBrg (False), Accuracy.
4. **Plan Directory** (screenshots 1, 3, 8, 9): pick the plan from a lookup before charting; Create Plan… if missing (Plan properties: General / Record Format / Corrections / Attributes); **Set as Active Plan**; every plot drawn takes the PlanID automatically (lines → PlotID, points → PlotID). List filter: All, Today, Last 7 days, Last 31 days, Last year, Date range…, By attribute query…, Current map extent.
5. Only an admin can **extend** the Plan table (add fields); non-admins can't extend or create layers.
6. No "Send" / submit on cadastral — they chart, they don't send.
7. Cadastral: the "This plan" sections (4 down) go; "Feature layers" group goes; feature tools stay visible but **greyed out**; Data Driven Pages and Draw stay on; versioning greyed (done).
8. Plot attribute form: **one column, property then value, straight down** (as Parcel Details, screenshot 7) — not side by side; nothing hidden behind a collapsed "Plot details".
9. TP Plan No. (≈2,030 values) as a **searchable dropdown**, not a long scroll list.
10. Satellite imagery **off by default on cadastral** (they work on the scanned raster).

## B. Every map
11. Create Feature: **no type preselected** (today Polygon is); the user picks.
12. Plotting layer order: **Points, Lines, Polygon**.
13. A layer someone adds/imports shows **only in that person's session**, not on everyone's map (except the default layers).
14. Beacon layer **off by default**.
15. Basemap: drop the "None" radio; clicking the active basemap turns it off.

## C. Geodatabase connection menu (SDE)
16. Right-click: **Version Manager ▸** opens a side submenu holding Version Manager…, Create Version…, Reconcile / Post…; **New ▸** opens a side submenu (Feature Dataset…, Feature Class…); **Delete at the bottom**.
17. Make the dialog movable (which dialog: to confirm).

## Later / not now
- Physical Planning: own interface, manual charting, no Plan.
- Recording 145: the Sheet dropdown (UTM sheet) stays as it is; Kunle confirms tomorrow whether Plan is replaced by Sheet.

## Status (built 2026-11-29, live)
- Done: 1, 2, 3, 4, 6, 7 (as "This map", user's choice), 8, 9, 10, 11, 12, 13, 14, 15, 16, 17 (Data Catalog drags by its title bar).
- 3/4: Plan table = 4th part of e-Charting (#990096 on e-Charting #990063; migration 2026_11_29_230000 run). Plan holds the UTM sheet (SheetID); Plan Directory List = All / one UTM sheet (user note "use the UTM sheets as dropdown instead"); plot takes PlanID + SheetID from the active plan; the plot form no longer asks for the sheet. Plot without a plan is refused (server).
- 5: Plan fields added from the attribute table's Add Field (layer managers = Super Admin / its maker).
- 7: Cadastral greys Create Feature, Domains, Buffer, Point, Access road; Select / Line / Polygon (they draw the plot) / Snap / Delete / Sizes stay. Sections 4, 5, checker send and Plot and Send are off Cadastral; "Plot into" too.
- 13: web map lists general layers + the signed-in user's own (layer JSON `mine`); portal unchanged.
- Not done: Plan table + Plan→Plot relationship in the .gdb export; desktop Plan Directory (desktop e-Charting plots are refused until it has one); Configurable Entries tab for Plan fields; Plan in versions.
- Follow-up (user, 2026-11-29): "This map" on every map (not only Cadastral); 1st Charting's map tab (?url=cadastral-charting) is Cadastral too: no section 4 / Export / Plot and Send there, e-Charting only.
- Done later the same day: Plan Directory › Select its plots (GET feature-layers/{layer}/plan-plots, rel_plan_id); Configurable Entries › Plotting Layer Fields › e-Charting › Plan (migration 2026_11_29_240000 run, 16 rows, Name + SheetID fixed); .gdb export carries the Plan table + Plan_Plots relationship (PlanID). Version list bug fixed (large layers by area in a version). Still open: desktop; feature-parts control (Kunle to say what he wants).
