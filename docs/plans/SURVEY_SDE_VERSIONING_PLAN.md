# KLAES Geodatabase: Database Connections + Versioning (web + desktop)

Plan written 2026-11-27 from Kunle's Recordings 107 and 112, `Downloads\MS SQL Database SDE Connection.pdf`
(10 pages) and `Downloads\screenshot\` (13 WhatsApp images, 2026-11-27).

## 1. Decisions (user, 2026-11-27)

| # | Question | Answer |
|---|---|---|
| 1 | Our own "SDE" on the KLAES SQL Server, or edit ArcGIS's KANGISMAIN versions directly? | **Our own** (recommended). ArcGIS geodatabases are connected read-only. |
| 2 | Separate database for the geodatabase? | **Yes**: see 3.1 (needs a DBA, or the fallback). |
| 3 | Who reconciles and posts to DEFAULT? | **Super Admin**. |
| 4 | Conflict rule | **ArcGIS default**: by object (a feature edited in both versions since they split is a conflict). |
| 5 | KANGISMAIN on GISMAC | **Not sure**: left until GISMAC is reachable. See 2.2: an ArcGIS geodatabase already sits on the KLAES server. |

Still open (not blocking phase 1): versions per person or per job: SETTLED 2026-11-27 as a Configurable Entries
setting (see Progress); whether the surveyor portal (KN-MLPP-SG) gets versioning (default: no, KLAES
staff only); replication timing (phase 4).

## 2. What exists today

### 2.1 KLAES
- Shared feature layers: `survey_feature_layers` + `survey_layer_features` (klas, soft delete), with
  `geodatabase` / `feature_dataset` columns ("KLAES server: layer inside a Geodatabase", 2026-11-24). Web,
  portal and desktop all save through KLAES (web/portal FeatureLayerController, desktop
  DesktopFeatureLayerController), so a server-side version store serves every app the same way.
- Data Catalog (web + portal; desktop has Catalog Preview) lists one built-in "KLAES (SQL Server)" connection,
  Kano GIS, layers on this computer and folder connections (.gdb / shapefile).
- .gdb read/write via GDAL 3.12 OpenFileGDB (`resources/gis/layer_export.py`, desktop `gis/vector_io`).
- Nothing exists for: Add Database Connection, versions, reconcile/post, ToC "List by", Field Calculator,
  Calculate Geometry, Freeze column.

### 2.2 ArcGIS geodatabases on the KLAES SQL Server (found 2026-11-27)
`DC-01\SQLEXPRESS` (SQL Server 2022) also holds **SectionalTitlingDB**, an **ArcGIS 10.7 enterprise
geodatabase** (`sde` schema), readable by the KLAES login (`klaesDb`):
- 15 spatial layers, all **native SQL Server `geometry`** (readable without ArcGIS): Building_Outlines(_1),
  KANGISFabric_Stage_{Parcels,Lines,Points,LinePoints,Control,Adjustments} and their `_old_` copies.
- Feature dataset `SectionalTitlingDB.DBO.DataSets`; 16 tables (fabric Plans, Jobs, Vectors, History…);
  coded value domains landUse, LGAName, lgaName_1, specifically, TDP_Status.
- Traditional versioning: `a<id>` / `D<id>` delta tables and `_evw` versioned views, `sde.SDE_states` (287),
  one version (`sde.DEFAULT`). Kunle's ToC screenshot shows `sectionalTitlingDB.DBO.DataSets` under
  `sde.DEFAULT (GISMAC)`, so this is likely a copy of a GISMAC geodatabase.

So phase 1's "connect to an ArcGIS SDE" can be built and tested **now** against SectionalTitlingDB, without
GISMAC. KANGISMAIN (ArcGIS 10.8, versions DEFAULT / BELLO.Bello / DBO.Kunle) joins once GISMAC is reachable.

## 3. Design

### 3.1 Where the KLAES geodatabase lives
- **Preferred (decision 2): new database `KLAES_GDB`** on DC-01\SQLEXPRESS. `klaesDb` is not sysadmin or
  dbcreator, so a DBA must: create it; make `klaesDb` db_owner; add it to the 06:00 / 18:00 backup jobs
  (today they back up `klas` only, to `F:\KlaesBackups\Scheduled` and the MSSQL Backup folder); decide TDE
  (`klas` is TDE-encrypted with KlasTDECert; a new database is not, unless the DBA enables it).
- **Fallback (no DBA needed): schema `gdb` inside `klas`**. `klaesDb` is db_owner of `klas`, so this works
  today, and the data is covered by the existing backups and TDE. The tables stay apart from business tables
  by schema. Moving to `KLAES_GDB` later is a copy of one schema.
- Code reads one connection name (`gdb`, config/database.php → `KLAES_GDB` or `klas` + schema `gdb`), so the
  choice can change without code changes.

### 3.2 Tables (all additive; prefix shown for the `gdb` schema)
| Table | Purpose |
|---|---|
| `gdb.connections` | Saved database connections per user: name, platform (SQL Server), instance, database, auth type, user, **password encrypted** (Laravel Crypt), kind `klaes` / `esri_sde` / `sql_spatial`. `sa` is refused. |
| `gdb.versions` | name, owner_user_id, parent_id, access `private` / `protected` / `public`, description, base_state_id, created/modified, is_locked. DEFAULT = id 1, owner Super Admin, access protected. |
| `gdb.states` | State lineage, like `sde.SDE_states`: id, version_id, parent_state_id, created_by, created_at. Each save / post opens a state. |
| `gdb.edits` | **The "updates table"** (Recording 112): one row per change: state_id, version_id, layer_id, feature_id, op `insert` / `update` / `delete`, geometry, attribute_values, edited_by, edited_at. |
| `gdb.reconciles` | Log of each reconcile: version, target, from_state, to_state, conflicts found, by, at. |
| `gdb.conflicts` | layer, feature, kind `update-update` / `update-delete` / `delete-update`, edit / target / common-ancestor values, resolution `edit` / `target` / pending. |
| `gdb.locks` | Version locks (an edit session holds a shared lock; reconcile/post holds an exclusive one), for the Locks tab. |
| `gdb.sessions` | Who is connected, from which app/PC, since when: Connections tab. |
| `survey_feature_layers.is_versioned` (klas, additive column) | "Register As Versioned". |

### 3.3 How versions behave (ArcGIS traditional versioning)
- **DEFAULT** = today's `survey_layer_features` rows. Unversioned layers keep today's behaviour unchanged.
- **Register As Versioned** (Super Admin, on a layer or a feature dataset): from then on, edits on that
  layer go into a version, never straight into the base rows.
- **Create New Version**: child of the current version; at creation it is identical to its parent (it
  records the parent's state as `base_state_id`; no rows are copied: the "snapshot").
- **Reading a version** = base rows, plus the parent chain's posted edits up to its base state, plus its own
  `gdb.edits`, newest edit per feature winning.
- **Editing in a version** (web + desktop editors): Start Editing on a versioned layer requires a version
  other than DEFAULT (DEFAULT is protected; only Super Admin posts into it). Each save writes `gdb.edits`
  rows in a new state.
- **Reconcile** (owner or Super Admin): pull the target's (parent's) edits since `base_state_id` into the
  version. A feature changed on both sides since the common ancestor = conflict (decision 4, by object).
  Options as ArcGIS: abort if conflicts, or keep them for review; default resolution in favour of the
  **target** or the **edit version**. Updates `base_state_id`.
- **Conflicts** window: per layer → feature → three columns (Pre-reconcile / Conflict / Common ancestor) and
  Replace With Edit / Target / Ancestor, as the ArcGIS Conflicts dialog.
- **Post** (**Super Admin only**, decision 3): only after a reconcile with no unresolved conflicts and no
  newer target edits. Applies the version's edits to the parent (for DEFAULT: into `survey_layer_features`)
  in one transaction, recorded as a DEFAULT state so other versions can reconcile against it.
- **Version Changes**: list inserts / updates / deletes between a version and an ancestor, zoom to each.
- **Delete Version**: owner or Super Admin; refused while the version has children or locks.
- **Compress** (Administration): drop states no version needs (later; nothing is lost from DEFAULT).
- Audit: every edit row keeps who/when; posts and reconciles are logged.

### 3.4 ArcGIS geodatabases (read-only)
- Add Database Connection to an ArcGIS geodatabase (SectionalTitlingDB now, KANGISMAIN later): list feature
  datasets, feature classes, tables, domains from `sde.GDB_ITEMS`; versions from `sde.SDE_versions`.
- Read DEFAULT through the `_evw` versioned views (native `geometry` → GeoJSON via `STAsBinary`, reprojected
  from the class's spatial reference to WGS84 for the map).
- No writes into ArcGIS tables. "Import into the KLAES geodatabase" copies a class into a KLAES layer.
- Same-server databases are read through the existing `sqlsrv` login (three-part names); other servers
  (GISMAC) need their own connection, read-only login, firewall and port.

## 4. Screens (web Survey maps + desktop; same names, same order)
From the PDF and screenshots:
1. **Data Catalog → Database Connections → Add Database Connection**: Database Platform (SQL Server only for
   now), Instance, Authentication Type (Database authentication / Operating system authentication: the
   latter only for the desktop on the same domain), User name, Password, Save user name and password,
   Database (list filled after sign-in). Connection file kept on the server per user (no `.sde` file on disk).
2. **Connection right-click menu**: Copy, Delete, Rename, Refresh · New (Feature Dataset, Feature Class,
   Table) · Import (Feature Class single/multiple, Table) · Export (To Geodatabase, To Shapefile) ·
   Administration (Administer Geodatabase) · Connect / Disconnect · Connection Properties · **Geodatabase
   Connection Properties** (Transactional version list Name/Owner; Historical version later) · Properties.
   ArcGIS-only items (CAD, Coverage, dBASE, XML Workspace, Raster, Relationship Class, Toolbox, Distributed
   Geodatabase until phase 4) are shown disabled, or left out: to confirm with Kunle.
3. **Dataset / feature class → Manage**: Register As Versioned / Unregister As Versioned, Enable Editor
   Tracking, Privileges (Super Admin).
4. **Geodatabase Administration** window: tabs Versions (Transactional list Name/Owner/Modified + filter;
   Tree View; properties Name, Owner, Parent, Description, Access, Created, Modified, Is Blocking, Is Locked;
   right-click Reconcile Version / New Version / Delete Version / View Locks), Connections (User Name, Session,
   Connection Type, Client Machine, Date), Locks.
5. **Versioning toolbar** (main map): Version Manager · Create New Version · Refresh · Change Version ·
   Reconcile · Post · Conflicts · Version Changes; the ToC shows the connection as `<version> (<server>)`,
   e.g. `KUNLE.Kunle (KLAES)`.
6. **Table of Contents**: List by Drawing Order (default) · List by Source · List by Visibility · List by
   Selection · Options (Sort layers by, Show selected features in selection list, Show group layer name).
   List by Source groups by connection → feature dataset → feature class, then .gdb paths, then folders.
7. **Attribute table column menu** (phase 3): Sort Ascending / Descending, Advanced Sorting, Summarize,
   Statistics, Field Calculator, Calculate Geometry, Turn Field Off, Freeze/Unfreeze Column, Delete Field,
   Properties.

## 5. Phases
1. **Connections + List by Source** (web, then desktop): `gdb` connection + tables, Add Database Connection,
   KLAES connection, ArcGIS read-only connection (tested on SectionalTitlingDB), Geodatabase Connection
   Properties (pick version: DEFAULT only until phase 2), ToC List by modes + Options.
2. **Versioning**: Register As Versioned, versions, editing in a version, Reconcile + Conflicts, Post (Super
   Admin), Version Changes, Geodatabase Administration, locks, sessions. Desktop API endpoints under
   `/api/desktop/v1/gdb/*` reuse the same service (`app/Services/Survey/Gdb/*`).
3. **Attribute table extras** (item 7).
4. **Replication** (Recording 107: "a copy on your own PC for the weekend"): desktop checks out a version to
   a local store, edits offline, synchronises: upload as a version + reconcile, download others' posts.
5. **KANGISMAIN** when GISMAC is reachable (IP, port, firewall, read-only login, not `sa`).

### Progress
- **2026-11-27, phase 1 on the web: BUILT (live).** `KLAES_GDB` created by the user (FULL recovery, TDE with KlasTDECert,
  `klaesDb` db_owner) and added to `scripts/db_backup/klas_backup.php` (06:00 / 18:00). Connection `gdb`
  (config/database.php), `config/survey_gdb.php` (allowed hosts, KLAES-login databases = SectionalTitlingDB, refused
  logins = sa, 20,000 features a class). Migration `2026_11_27_100000_create_gdb_connections_and_versions` (RUN):
  `gdb_connections`, `gdb_versions` (DEFAULT seeded). Services `app/Services/Survey/Gdb/{DatabaseConnections,
  SqlServerGeodatabase, Wkb}`; `GdbConnectionController`; routes `survey-module.survey-plans.gdb.*`. Web map: Data
  Catalog > Database Connections (Add Database Connection, Connection Properties, Geodatabase Connection Properties,
  Properties, Rename, Delete, Connect / Disconnect; New / Export / Administer shown disabled), Preview Geography /
  Table, Add to map; Layers panel List By Drawing Order / Source / Visibility / Selection + Options (Selectable
  switch respected by the Select tool). Tested on SectionalTitlingDB (54 parcels land on Kano).
- **2026-11-27, phase 1 on the desktop: BUILT, 0.4.0 installer built, NOT published.** Server: routes `desktop.gdb.*`
  (/api/desktop/v1/gdb/…, same controller; a password not saved comes in `X-GDB-Password`, the service no longer needs a
  web session). App: api/client.py gdb_*; gis/vector_io.from_native (reprojects with the class's SRID / ArcGIS WKT);
  ui/gis_tools.py Catalog Database Connections + GdbConnectionDialog (+ `_GDB_PW` session passwords); ui/layers.py List By
  modes (second read-only tree; prefs in settings.extra['layers_list']); map/index.html setSelectable. 114 desktop tests.
- Choices made while building (tell the user): the web cannot do Operating system authentication (shown disabled);
  "KLAES server login" replaces it for the allowed geodatabases on the KLAES server; choosing another version is saved
  but KLAES still reads DEFAULT until phase 2; Building_Outlines (648,147 shapes) sends its first 20,000.

- **2026-11-27, phase 2 (versioning): BUILT on web (live) and desktop (in the unpublished 0.4.0).** Migration
  `2026_11_27_140000_create_gdb_versioning_tables` (RUN): gdb_states, gdb_edits (updates table, DEFAULT rows keep the
  before-image), gdb_registered, gdb_reconciles, gdb_conflicts, gdb_sessions. `app/Services/Survey/Gdb/Versions.php`
  (read a version as at any state = parent as at its base + own latest edits; reconcile by object, policy target/edit,
  abort option; post Super Admin only, needs base >= parent head; resolve Replace With edit/target/ancestor; changes;
  register/unregister SA, refused for plotting/portal layers and while edits are pending). `GdbVersionController`
  (extends FeatureLayerController; routes survey-module.survey-plans.gdb.versions.* and desktop.gdb.versions.*).
  FeatureLayerController: layer JSON `versioned`, index `?version=`, direct edits of a registered layer refused.
  Web: Versioning toolbar (#spc-verTb), flFetch hook `window.__spcVerRewrite`, Change Version, Create New Version,
  Version Manager (Versions / Tree View / Connections / Locks), Reconcile, Post, Conflicts, Version Changes; Data
  Catalog KLAES menu + feature class Manage › Register As Versioned. Desktop: ui/versioning.py, client routing,
  Catalog menus. Tests: 23-step service scenario + 17 HTTP checks (rolled back), browser run on Digital Map (test
  layer only inside rolled-back transactions; KLAES_GDB test rows deleted after), 117 desktop tests.
- Not in phase 2: Historical versions, By Attribute conflicts, image uploads made inside a version are kept as typed
  values only, plotting layers cannot be versioned, Compress, replication (phase 4).

- **2026-11-27 (later), the phase 1-2 gaps closed + phase 3 + phase 4: web BUILT (live); desktop phase 4 in the
  unpublished 0.4.0 source.** Migration `2026_11_27_180000_create_gdb_phase3_tables` (RUN, KLAES_GDB, additive):
  gdb_layer_settings, gdb_privileges, gdb_historical_markers, gdb_datasets, gdb_replicas.
  - Versions.php: `reconcile(..., definition)` By Attribute (mergeByAttribute: both sides' changes to different fields
    merge; same field or both shapes = conflict); historical markers (createMarker / historical / stateAt; DEFAULT read
    as at a state); `compress()` (SA: superseded version rows before every child base / replica checkout, DEFAULT
    history older than every child base and marker, unreferenced non-base states); a plotting layer registers /
    unregisters with its three parts (portal layers still refused: open decision).
  - PlottingLayers `saveAny` / `saveInVersion`: Plot into, the web Submit (hidden `gdb_version`) and the desktop Plot
    and Send go into the version chosen; a versioned plotting layer without a version is refused.
  - Pictures in a version: `gdb/versions/{id}/features/{fid}/attachment/{field}` serves the version's file.
  - LayerManage.php: Editor Tracking (created_user, created_date, last_edited_user, last_edited_date added to the
    class, filled on every save incl. versions, bulk, import, replica sync; read-only in the Attributes form) and
    Privileges (none listed = open as before; listed = only those users + maker / SA; insert/update/delete imply select;
    plotting parts follow the parent). Enforced in FeatureLayerController + GdbVersionController.
  - Data Catalog: KLAES menu New Feature Dataset (gdb_datasets, listed in Save to) / Feature Class; Import Feature Class
    single + multiple (`feature-layers/import`, ≤20,000 shapes, multi-part split, bad values left blank and counted);
    Export To File Geodatabase; Distributed Geodatabase items. Feature class menu: Manage (Register, Editor Tracking,
    Privileges) + Export To File Geodatabase / Shapefile. ArcGIS connections: Administer Geodatabase read only
    (sde.SDE_process_information + state/table/object locks); New stays disabled (decision 1); Export on each class
    (To KLAES, To .gdb, To .shp); the same Export on folder .gdb classes / shapefiles. **New Table: NOT built.**
  - Change Version: Transactional / Historical tabs (marker or date-time; read only, edits refused). Version Manager:
    Historical (SA makes / deletes markers), Replicas tabs; Compress (SA).
  - Phase 3 (web + portal, same JS): column menu Sort Asc/Desc, Advanced Sorting (4 keys), Summarize (CSV), Statistics
    (+ frequency distribution), Field Calculator (own parser: [field] / !field!, & + - * / %, comparisons, AND/OR/NOT,
    UPPER LOWER TRIM LEN LEFT RIGHT MID REPLACE ROUND ABS INT SQRT IIF STR NUM NZ PROPER CONCAT), Calculate Geometry
    (area m²/ha/acres/km², perimeter/length m/km/ft, X/Y in the card system, lat/lon), Turn Field Off, Freeze /
    Unfreeze, Delete Field (`feature-layers/{layer}/fields/{field}`), Properties. Calculations need Start Editing, own
    shapes only, `feature-layers/{layer}/features/bulk` (versioned: `gdb/versions/{v}/layers/{layer}/features/bulk`).
    **Desktop has not got phase 3 or the gaps' screens** (only By Attribute reconcile + plotting into a version).
  - Phase 4 Replicas.php + routes `gdb/replicas*`: Create Replica = private version `R_<name>` (child of the version
    picked) + data → the browser/desktop writes `Replica_<name>.gdb` with KLAES_FID (web via feature-layers/export
    kind=geodatabase, as=files into a chosen folder or a zip; desktop ui/replication.py via layer_files). Synchronize
    Changes: the .gdb read back (web: gdb-catalog upload + read + toLatLon; desktop: vector_io) → server compares with
    the version as at checkout (shape to ~1 cm, ring start/direction ignored; MultiPolygon split) → inserts / updates /
    deletes as edits in the version, optional reconcile, fresh copy written back. Manage Replicas (sync, write again,
    change to its version, unregister). Only versioned, non-plotting-parent classes; pictures not copied.
  - Tests: 20-step service scenario (rolled back on sqlsrv AND gdb); headless Edge run on Digital Map through a proxy
    rolling back both connections (column menu, stats, summarize, sorting, freeze, field calculator, calculate
    geometry, delete field, catalog menus, new dataset, privileges search, historical read-only, manager tabs, create
    replica → real .gdb read back with KLAES_FID in EPSG:26332); desktop 120 tests (3 new in test_replication.py).

- **2026-11-27 (evening), user: "we will build and publish after we are done; 2 and 3 go on; 4 they should have; 5 I will
  get back to you; 6 we will test".** Desktop 0.4.0 stays unpublished until everything is built. Built:
  - **Portal versioning (web, live).** Migration `2026_11_27_210000_add_portal_owner_to_gdb_versions` (RUN, KLAES_GDB, two
    nullable columns): a portal surveyor's version has `owner_portal_account_id` / `owner_portal_company_id` (their account ids
    are not KLAES user ids, so `owner_user_id` and every `user_id` they write stay null; owner names are `SG_<username>`;
    sessions are user 0 with client `sg:<account id>`). Versions.php: `isPortal`, `isOwner`, `canSee` (a surveyor sees
    DEFAULT and their company's non-private versions, never staff ones; staff see portal non-private versions, a Super
    Admin all), `canEdit` (owner, or a public version of the same company). Register As Versioned of a portal layer is now
    allowed (Super Admin, from KLAES); Post stays Super Admin. `SurveyorPortal\Concerns\PortalLayerScope` (trait taken out of
    PortalFeatureLayerController) + `PortalGdbVersionController`; routes `surveyor-portal.survey-plans.gdb.*` (versions,
    edits, reconcile, conflicts, changes, historical list, admin). FeatureLayerController reads `?version=` / historical on
    the portal too; Plot and the portal Submit go through `saveAny` (a versioned plotting layer into the chosen version).
    Map: Versioning toolbar shown on the portal (`data-gdb-ver`), no replica buttons / tab there. Not on the portal:
    replicas, privileges, editor tracking, Field Calculator (the portal has no bulk route, versioned or not).
  - **New Table (web, live).** `geometry_type = 'table'` (Layer::TABLE): rows stored in survey_layer_features with an empty
    GeometryCollection (the column is NOT NULL), sent to the maps with geometry null. A table stays a table; import refuses
    one; exports write a standalone .gdb table / a .dbf (layer_export.py); versioning works; replicas refuse tables for now
    (the .gdb reader used by Synchronize lists feature classes only). Map: Catalog › KLAES › New › Table…, Layers panel group
    "Standalone Tables", table menu (Open, Table Properties, Export CSV, Move, Stop Editing, Delete; Start Editing disabled
    as every layer's), attribute table Add Row (needs the Editor's Start Editing), no Shape / length / area columns.
  - **Desktop (in the unpublished 0.4.0 source).** core/fieldcalc.py (the web's expression parser ported: 46/46 cases give
    the same values as the JS; Summarize, Statistics, natural sort); ui/table_tools.py (heading menu: Sort, Advanced Sorting,
    Summarize + CSV, Statistics + histogram, Field Calculator, Calculate Geometry, Turn Field Off, Freeze / Unfreeze via an
    overlay view, Delete Field, Properties); ui/gdb_manage.py (Catalog KLAES › New Feature Dataset / Feature Class / Table,
    Import Feature Class single / multiple from files, Export To File Geodatabase; a class › Manage: Register, Editor
    Tracking, Privileges; Export To .gdb / .shp); versioning.py: Change Version › Historical tab, Version Manager ›
    Historical (Super Admin markers) + Compress; New Table end to end (Standalone Tables, Add Row); client calls for all of
    them (historical reads refuse edits). tests/test_phase3_tables.py (9).
  - **Desktop: Operating system authentication (user 2026-11-27, "ok").** gis/local_gdb.py (pyodbc 5.5, ODBC Driver
    18/17/"SQL Server"): the app opens SQL Server itself as the Windows user (Trusted_Connection, read-only intent, SELECTs
    only), a Python copy of SqlServerGeodatabase (same catalog as KLAES's on SectionalTitlingDB: 14 classes, 16 tables, 5
    domains). Connections kept on this PC only (settings.extra['local_gdb'], ids pc-<n>, no secrets), listed even when
    signed out; reads DEFAULT (as the server). Add Database Connection enables the option on the desktop; a KLAES-kept
    connection cannot switch to it. tests/test_local_gdb.py (live test with KLAES_TEST_SQL). The web still cannot.

- **2026-11-27 (user): versions setting + table replicas + portal replicas.** Migration
  `2026_11_28_090000_add_gdb_settings_and_version_plan` (RUN, KLAES_GDB, additive): `gdb_settings` (key/value),
  `gdb_versions.survey_plan_upload_id`, `gdb_replicas.owner_portal_account_id` / `owner_portal_company_id`.
  - **Who can create versions** = Configurable Entries > Survey Versions (`survey-versions` tab,
    `SurveySettingsController::saveVersionPolicy`, `App\Services\Survey\Gdb\VersionPolicy`): Anyone (default) · One
    version per person · One version per survey plan (SPU-…, by id or reference; named after it when no name is typed; a
    portal surveyor only their company's plans) · Super Admin only. Enforced in `Versions::create` (web, portal, desktop).
    A Super Admin is never limited; replica versions are not counted (but under Super Admin only, only a SA replicates).
    Versions list JSON carries `create_mode`; version JSON `plan_id` / `plan_ref`. Web + desktop Create New Version show
    the Survey plan box / notes by mode.
  - **Replicas of standalone tables**: `gdb_catalog.py list --tables` / read of a table (rows, geometry null);
    `GdbCatalog::open(zip, tables)` (gdb-catalog `tables=1`, sent only by Synchronize); refusal removed from Replicas.
    Desktop: `replication._read_table`, tables detected from the .gdb (geometry None).
  - **Replicas on the portal**: routes `surveyor-portal.survey-plans.gdb.replicas.*`; a surveyor's own (owner_user_id null,
    client `portal`); toolbar buttons + Version Manager Replicas tab on the portal.
  - Tests: rolled-back service run (13 checks: every mode, table replica write → read with --tables → sync 1 added / 1
    changed / 1 deleted) + portal replica run (owner, visibility, sync) + tab render; desktop 134 passed (new
    test_table_replica_round_trip). Web dialogs not browser-tested. Desktop changes in source only (not built/published).
  - **Pictures in replicas (same day):** a picture field goes into the .gdb as text = the picture's file name
    `<layer>_<fid>_<field>.<ext>`; the pictures sit in `Replica_<name>_Pictures` beside the .gdb (web folder mode and desktop
    fetch each / the zip; web download mode = a second zip `replicas/{id}/pictures`). Synchronize: the name KLAES gave =
    unchanged, blank = removed, another file name = a new picture, sent first (`POST replicas/{id}/pictures`, JPG/PNG/WEBP
    ≤10 MB, stored under feature-attachments/replica-<id>/) and only those paths are taken. Replacing a picture's file
    while keeping KLAES's name is NOT seen: give the new picture a new name. Replica list JSON: layers[].pictures.
  - **Version Manager** (web + desktop): S/N + Survey plan columns, Survey plan in Properties, plan in the Tree View.

## 6. Testing
- PHP unit tests for the version maths with an in-memory fixture: create → edit → reconcile (no conflict,
  update-update, update-delete, delete-update) → post; reading a version through a 3-level chain.
- Writes tested in an outer `sqlsrv` transaction, rolled back (CLAUDE.md); no `RefreshDatabase` on sqlsrv.
- Read-only checks against SectionalTitlingDB (row counts per class equal ArcGIS's; geometry reprojects onto
  the Kano basemap).
- Browser checks (headless Edge) for the dialogs; desktop pytest + offscreen screenshots.

## 7. Risks
- **Backups**: a new `KLAES_GDB` is not backed up until the DBA adds it (3.1). Don't put real edits there
  before that.
- **Two editors, one feature, unversioned layer**: unchanged from today (last save wins); only versioned
  layers get conflict detection.
- `klas` has no snapshot isolation (long write transactions block reads): post and reconcile keep their
  transactions short, layer by layer.
- ArcGIS data is read-only from KLAES by design; editing ArcGIS versions from outside ArcGIS is not planned.
