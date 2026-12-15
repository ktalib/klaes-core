<?php

use App\Http\Controllers\Survey\AllocationRecordController;
use App\Http\Controllers\Survey\BeaconRegisterController;
use App\Http\Controllers\Survey\BeneficiaryController;
use App\Http\Controllers\Survey\BoundaryDisputeController;
use App\Http\Controllers\Survey\CadastralFilesController;
use App\Http\Controllers\Survey\CalculatorController;
use App\Http\Controllers\Survey\CaseController;
use App\Http\Controllers\Survey\ChangeReportController;
use App\Http\Controllers\Survey\CoFileController;
use App\Http\Controllers\Survey\CommissioningSheetController;
use App\Http\Controllers\Survey\ControlPointRegisterController;
use App\Http\Controllers\Survey\CoordinateRegisterController;
use App\Http\Controllers\Survey\ComplaintController;
use App\Http\Controllers\Survey\DashboardController;
use App\Http\Controllers\Survey\ExaminationController;
use App\Http\Controllers\Survey\FileStatusController;
use App\Http\Controllers\Survey\GknApplicationController;
use App\Http\Controllers\Survey\GknController;
use App\Http\Controllers\Survey\LookupController;
use App\Http\Controllers\Survey\LpknController;
use App\Http\Controllers\Survey\MiscKnController;
use App\Http\Controllers\Survey\MobileCaseController;
use App\Http\Controllers\Survey\MobileObservationController;
use App\Http\Controllers\Survey\MobileOfflineController;
use App\Http\Controllers\Survey\MobilePlotController;
use App\Http\Controllers\Survey\PlotConfirmationController;
use App\Http\Controllers\Survey\OldSurveyController;
use App\Http\Controllers\Survey\OpController;
use App\Http\Controllers\Survey\OpShowingController;
use App\Http\Controllers\Survey\OpVerificationController;
use App\Http\Controllers\Survey\PlotAllocationController;
use App\Http\Controllers\Survey\ProjectController;
use App\Http\Controllers\Survey\RegisterFileController;
use App\Http\Controllers\Survey\ReportController;
use App\Http\Controllers\Survey\ResettlementCalculatorController;
use App\Http\Controllers\Survey\SdiMapRequestController;
use App\Http\Controllers\Survey\SdiProductionController;
use App\Http\Controllers\Survey\SdiRegistryController;
use App\Http\Controllers\Survey\SurveyBeaconNosController;
use App\Http\Controllers\Survey\SurveyCoordinateController;
use App\Http\Controllers\Survey\SurveySketchPlanController;
use App\Http\Controllers\Survey\SurveyItsController;
use App\Http\Controllers\Survey\SurveyorReportController;
use App\Http\Controllers\Survey\SurveyorListController;
use App\Http\Controllers\Survey\TreeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Survey Module
|--------------------------------------------------------------------------
| Auth is required: these views render inside layouts.app, whose admin.menu
| partial reads auth()->user()->assignedRoleNames().
*/

Route::middleware(['auth'])->prefix('survey-module')->name('survey-module.')->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    // File Status search across every File Status list (CR 30102026 item 29, 2026-10-31).
    Route::get('/file-status', [FileStatusController::class, 'index'])->name('file-status');
    // Survey Plan Upload (Survey Update 5g/5h, 2026-11-10): the short form, every upload, and the plan file.
    Route::prefix('survey-plans')->name('survey-plans.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'index'])->name('index');
        Route::get('/export', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'export'])->name('export');
        Route::post('/', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'store'])->name('store');
        Route::get('/{plan}/file', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'file'])->whereNumber('plan')->name('file');
        // CR 11112026-2 (items 4-7): reference beacon search, the four stages, SG/DSG signing list, portal uploads.
        Route::get('/beacons', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'beacons'])->name('beacons');
        // Survey Plan Check > Export > Geodatabase (user, 2026-11-15).
        Route::post('/export-gdb', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'gdb'])->middleware('throttle:20,1')->name('gdb');
        // Add layer > Geodatabase: its catalog, then the layers picked (Recording 5, 2026-11-16).
        Route::post('/gdb-catalog', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'gdbCatalog'])->middleware('throttle:20,1')->name('gdb-catalog');
        Route::post('/gdb-catalog/read', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'gdbCatalogRead'])->middleware('throttle:60,1')->name('gdb-catalog.read');
        // Data Catalog > Database Connections (Kunle, 2026-11-27; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 1):
        // each user's saved SQL Server / ArcGIS geodatabase connections, browsed read-only. KLAES staff only (not the portal).
        Route::prefix('gdb')->name('gdb.')->controller(\App\Http\Controllers\Survey\GdbConnectionController::class)->group(function () {
            Route::get('/connections', 'index')->name('connections.index');
            Route::post('/connections/databases', 'databases')->middleware('throttle:30,1')->name('connections.databases');
            Route::post('/connections', 'store')->middleware('throttle:30,1')->name('connections.store');
            Route::put('/connections/{id}', 'update')->whereNumber('id')->middleware('throttle:30,1')->name('connections.update');
            Route::delete('/connections/{id}', 'destroy')->whereNumber('id')->name('connections.destroy');
            Route::get('/connections/{id}/catalog', 'catalog')->whereNumber('id')->middleware('throttle:60,1')->name('connections.catalog');
            Route::get('/connections/{id}/features', 'features')->whereNumber('id')->middleware('throttle:60,1')->name('connections.features');
            Route::get('/connections/{id}/versions', 'versions')->whereNumber('id')->name('connections.versions');
            Route::put('/connections/{id}/version', 'setVersion')->whereNumber('id')->name('connections.version');
            // ArcGIS versions made / deleted from KLAES (user, 2026-11-27: "let read and write").
            Route::post('/connections/{id}/versions', 'createVersion')->whereNumber('id')->middleware('throttle:30,1')->name('connections.versions.store');
            Route::delete('/connections/{id}/versions', 'deleteVersion')->whereNumber('id')->middleware('throttle:30,1')->name('connections.versions.destroy');
            Route::post('/connections/{id}/edits', 'edits')->whereNumber('id')->middleware('throttle:240,1')->name('connections.edits');
            Route::get('/connections/{id}/reconcile', 'reconcilePreview')->whereNumber('id')->middleware('throttle:60,1')->name('connections.reconcile.preview');
            Route::post('/connections/{id}/reconcile', 'reconcile')->whereNumber('id')->middleware('throttle:30,1')->name('connections.reconcile');
            // New Feature Dataset / Feature Class made by KLAES inside an ArcGIS geodatabase (2026-11-27).
            Route::post('/connections/{id}/klaes-datasets', 'storeKlaesDataset')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-datasets.store');
            Route::delete('/connections/{id}/klaes-datasets', 'destroyKlaesDataset')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-datasets.destroy');
            Route::post('/connections/{id}/klaes-classes', 'storeKlaesClass')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-classes.store');
            Route::delete('/connections/{id}/klaes-classes', 'destroyKlaesClass')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-classes.destroy');
            Route::get('/klaes/versions', 'klaesVersions')->name('klaes.versions');
            Route::get('/connections/{id}/admin', 'admin')->whereNumber('id')->middleware('throttle:30,1')->name('connections.admin');
            Route::get('/datasets', 'datasets')->name('datasets.index');
            Route::post('/datasets', 'storeDataset')->middleware('throttle:30,1')->name('datasets.store');
        });
        // Versioning (phase 2, 2026-11-27): versions, edits in a version (ids < 0 = made in it), reconcile, post, conflicts.
        Route::prefix('gdb')->name('gdb.')->controller(\App\Http\Controllers\Survey\GdbVersionController::class)->group(function () {
            Route::get('/versions', 'list')->name('versions.index');
            Route::post('/versions', 'create')->middleware('throttle:30,1')->name('versions.store');
            Route::get('/versions/people', 'people')->middleware('throttle:120,1')->name('versions.people');
            Route::put('/versions/{id}', 'updateVersion')->whereNumber('id')->name('versions.update');
            Route::delete('/versions/{id}', 'remove')->whereNumber('id')->name('versions.destroy');
            Route::post('/versions/{id}/layers/{layer}/features', 'storeVersionFeature')->whereNumber('id')->whereNumber('layer')->middleware('throttle:240,1')->name('versions.features.store');
            Route::post('/versions/{id}/features/{fid}', 'updateVersionFeature')->whereNumber('id')->where('fid', '-?[0-9]+')->middleware('throttle:240,1')->name('versions.features.update');
            Route::delete('/versions/{id}/features/{fid}', 'destroyVersionFeature')->whereNumber('id')->where('fid', '-?[0-9]+')->name('versions.features.destroy');
            Route::post('/versions/{id}/reconcile', 'reconcile')->whereNumber('id')->middleware('throttle:30,1')->name('versions.reconcile');
            Route::post('/versions/{id}/post', 'post')->whereNumber('id')->middleware('throttle:30,1')->name('versions.post');
            Route::get('/versions/{id}/conflicts', 'conflicts')->whereNumber('id')->name('versions.conflicts');
            Route::post('/versions/{id}/conflicts/{conflict}', 'resolve')->whereNumber('id')->whereNumber('conflict')->name('versions.resolve');
            Route::get('/versions/{id}/changes', 'changes')->whereNumber('id')->name('versions.changes');
            Route::post('/layers/{layer}/register', 'register')->whereNumber('layer')->name('layers.register');
            Route::post('/datasets/register', 'registerDataset')->name('datasets.register');
            Route::delete('/datasets/register', 'registerDataset')->name('datasets.unregister');
            Route::delete('/layers/{layer}/register', 'unregister')->whereNumber('layer')->name('layers.unregister');
            // Gaps closed + phase 4 (2026-11-27): pictures in a version, Field Calculator in a version, historical
            // markers, Compress, Manage (editor tracking, privileges), replicas.
            Route::get('/versions/{id}/features/{fid}/attachment/{field}', 'versionAttachment')->whereNumber('id')->where('fid', '-?[0-9]+')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('versions.attachment');
            Route::post('/versions/{id}/layers/{layer}/features/bulk', 'bulkVersionFeatures')->whereNumber('id')->whereNumber('layer')->middleware('throttle:60,1')->name('versions.features.bulk');
            Route::get('/historical', 'markers')->name('historical.index');
            Route::post('/historical', 'storeMarker')->middleware('throttle:30,1')->name('historical.store');
            Route::delete('/historical/{marker}', 'destroyMarker')->whereNumber('marker')->name('historical.destroy');
            Route::post('/compress', 'compress')->middleware('throttle:6,1')->name('compress');
            Route::put('/layers/{layer}/tracking', 'tracking')->whereNumber('layer')->name('layers.tracking');
            Route::get('/layers/{layer}/privileges', 'privileges')->whereNumber('layer')->name('layers.privileges');
            Route::put('/layers/{layer}/privileges', 'setPrivileges')->whereNumber('layer')->name('layers.privileges.update');
            Route::put('/layers/{layer}/access', 'access')->whereNumber('layer')->name('layers.access');
            Route::get('/users', 'users')->middleware('throttle:60,1')->name('users');
            Route::get('/replicas', 'replicaList')->name('replicas.index');
            Route::post('/replicas', 'createReplica')->middleware('throttle:20,1')->name('replicas.store');
            Route::get('/replicas/{id}/data', 'replicaData')->whereNumber('id')->middleware('throttle:30,1')->name('replicas.data');
            Route::post('/replicas/{id}/synchronize', 'synchronize')->whereNumber('id')->middleware('throttle:20,1')->name('replicas.synchronize');
            Route::delete('/replicas/{id}', 'unregisterReplica')->whereNumber('id')->name('replicas.destroy');
            // Pictures in replicas (2026-11-27): the pictures zipped, and a new picture sent back before Synchronize.
            Route::get('/replicas/{id}/pictures', 'replicaPictures')->whereNumber('id')->middleware('throttle:30,1')->name('replicas.pictures');
            Route::post('/replicas/{id}/pictures', 'replicaPicture')->whereNumber('id')->middleware('throttle:600,1')->name('replicas.pictures.store');
            Route::get('/admin', 'admin')->name('admin');
        });
        // Feature layers on the maps (Create Feature, 2026-11-22): shared layer definitions, shapes and their attributes.
        Route::get('/feature-layers', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'index'])->name('feature-layers.index');
        // Data Catalog (Super Admin, 2026-12-04): every server layer by geodatabase / dataset, names only, from any map.
        Route::get('/feature-layers/catalog', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'catalogList'])->name('feature-layers.catalog');
        // Domains (2026-11-23): KLAES lookup lists + domains created / imported on the maps, for feature layer fields.
        Route::get('/feature-domains', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'index'])->name('feature-domains.index');
        Route::get('/feature-domains/values', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'values'])->name('feature-domains.values');
        Route::post('/feature-domains', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'store'])->middleware('throttle:60,1')->name('feature-domains.store');
        Route::put('/feature-domains/{domain}', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'update'])->whereNumber('domain')->name('feature-domains.update');
        Route::delete('/feature-domains/{domain}', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'destroy'])->whereNumber('domain')->name('feature-domains.destroy');
        Route::post('/feature-layers', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'store'])->middleware('throttle:60,1')->name('feature-layers.store');
        // Create Feature > Save to this computer (Kunle, 2026-11-23): the layer as a zipped Shapefile or File Geodatabase.
        Route::post('/feature-layers/export', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'export'])->middleware('throttle:30,1')->name('feature-layers.save-file');   // POST: builds the file from the layer sent, stores nothing
        Route::put('/feature-layers/{layer}', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'update'])->whereNumber('layer')->name('feature-layers.update');
        Route::delete('/feature-layers/{layer}', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'destroy'])->whereNumber('layer')->name('feature-layers.destroy');
        // Layer Properties > Symbology > Add All Values (2026-11-30): a field's values and counts over the whole layer.
        Route::get('/feature-layers/{layer}/field-values', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'fieldValues'])->whereNumber('layer')->middleware('throttle:120,1')->name('feature-layers.field-values');
        Route::get('/feature-layers/{layer}/area', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'area'])->whereNumber('layer')->middleware('throttle:600,1')->name('feature-layers.area');
        // The plots of one plan (e-Charting, Plan Directory > Select its plots, 2026-11-29).
        Route::get('/feature-layers/control-beacons', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'controlBeacons'])->middleware('throttle:240,1')->name('feature-layers.control-beacons');   // e-Charting Beacon Control Name
        Route::get('/feature-layers/file-links', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'fileLinks'])->middleware('throttle:240,1')->name('feature-layers.file-links');   // e-Charting: MLS file -> its KANGIS / New KANGIS
        Route::get('/feature-layers/{layer}/sheet-plots', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'sheetPlots'])->whereNumber('layer')->middleware('throttle:120,1')->name('feature-layers.sheet-plots');
        Route::post('/feature-layers/{layer}/features', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'storeFeature'])->whereNumber('layer')->middleware('throttle:240,1')->name('feature-layers.features.store');
        // A plotting layer: the plotting saved into its Points, Lines and Polygon at once (Daniel via the user, 2026-11-22).
        Route::put('/feature-layers/{layer}/display', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'saveDisplay'])->whereNumber('layer')->name('feature-layers.display');   // 2026-11-24
        Route::get('/map-settings', [\App\Http\Controllers\Survey\MapLayerSettingsController::class, 'index'])->name('map-settings.index');
        Route::put('/map-settings/{key}', [\App\Http\Controllers\Survey\MapLayerSettingsController::class, 'update'])->where('key', '[A-Za-z0-9_.:\-]{1,80}')->middleware('throttle:240,1')->name('map-settings.update');
        Route::put('/feature-layers/{layer}/representation', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'saveRepresentation'])->whereNumber('layer')->name('feature-layers.representation');   // 2026-11-24
        Route::post('/feature-layers/{layer}/representation/assign', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'assignRule'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.representation.assign');
        Route::post('/feature-layers/{layer}/plot', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'plot'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.plot');
        // Attribute table, phase 3 (2026-11-27): Field Calculator / Calculate Geometry, Delete Field; Data Catalog Import.
        Route::post('/feature-layers/{layer}/features/bulk', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'bulkFeatures'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.features.bulk');
        Route::delete('/feature-layers/{layer}/fields/{field}', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'deleteField'])->whereNumber('layer')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('feature-layers.fields.destroy');
        Route::post('/feature-layers/import', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'import'])->middleware('throttle:20,1')->name('feature-layers.import');
        Route::post('/layer-features/{feature}', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'updateFeature'])->whereNumber('feature')->name('feature-layers.features.update');
        // Edit Sketch on a plot: its corners moved together (2026-11-30).
        Route::post('/layer-features/{feature}/reshape', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'reshapePlot'])->whereNumber('feature')->name('feature-layers.features.reshape');
        Route::delete('/layer-features/{feature}', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'destroyFeature'])->whereNumber('feature')->name('feature-layers.features.destroy');
        Route::get('/layer-features/{feature}/attachment/{field}', [\App\Http\Controllers\Survey\FeatureLayerController::class, 'attachment'])->whereNumber('feature')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('feature-layers.attachment');
        // Overlap Report on a plot (2026-12-01): its overlaps, the Yes / No answer kept, and the printable sheet.
        Route::get('/layer-features/{feature}/overlaps', [\App\Http\Controllers\Survey\PlotOverlapController::class, 'show'])->whereNumber('feature')->middleware('throttle:240,1')->name('overlap-reports.check');
        Route::post('/layer-features/{feature}/overlap-report', [\App\Http\Controllers\Survey\PlotOverlapController::class, 'store'])->whereNumber('feature')->middleware('throttle:60,1')->name('overlap-reports.store');
        Route::get('/overlap-reports/{report}', [\App\Http\Controllers\Survey\PlotOverlapController::class, 'sheet'])->whereNumber('report')->name('overlap-reports.sheet');
        // Recommended Site Plan from the PP / KAMMA map's Layout View (user, 2026-12-04): the sheet, and its file details.
        Route::post('/site-plan', [\App\Http\Controllers\Gis\RecommendedSitePlanController::class, 'render'])->middleware('throttle:60,1')->name('site-plan');
        Route::get('/site-plan/file', [\App\Http\Controllers\Gis\RecommendedSitePlanController::class, 'file'])->middleware('throttle:120,1')->name('site-plan.file');
        // Kano GIS layers (F:\GIS Data) for the card's Layers panel, signed-in only (2026-11-15).
        Route::get('/gis-tiles/{layer}.pmtiles', [\App\Http\Controllers\Survey\GisTilesController::class, 'show'])->where('layer', '[a-z-]+')->name('gis-tiles');
        // The georeferenced cadastral sheets as map tiles, signed-in staff only (2026-12-01); one set per sheet (2026-12-02).
        Route::get('/sheet-tiles/index.json', [\App\Http\Controllers\Survey\GisTilesController::class, 'sheetIndex'])->name('sheet-tiles.info');
        Route::get('/sheet-tiles/{sheet}/tiles.json', [\App\Http\Controllers\Survey\GisTilesController::class, 'sheetInfo'])->where('sheet', '[a-z0-9-]+')->name('sheet-tiles.sheet');
        Route::get('/sheet-tiles/{sheet}/{z}/{x}/{y}.webp', [\App\Http\Controllers\Survey\GisTilesController::class, 'sheetTile'])->where('sheet', '[a-z0-9-]+')->whereNumber(['z', 'x', 'y'])->name('sheet-tiles');
        // Their attribute tables, every row a page at a time (Kunle, 2026-11-23).
        Route::get('/gis-tables/{layer}', [\App\Http\Controllers\Survey\GisTablesController::class, 'index'])->where('layer', '[a-z-]+')->middleware('throttle:240,1')->name('gis-tables');
        // Table Options on the GIS tables (2026-11-24): select by filter/attributes, rows by fid, CSV export.
        Route::get('/gis-tables/{layer}/preview', [\App\Http\Controllers\Survey\GisTablesController::class, 'preview'])->where('layer', '[a-z-]+')->middleware('throttle:120,1')->name('gis-tables.preview');
        Route::get('/gis-tables/{layer}/select', [\App\Http\Controllers\Survey\GisTablesController::class, 'select'])->where('layer', '[a-z-]+')->middleware('throttle:240,1')->name('gis-tables.select');
        Route::get('/gis-tables/{layer}/pages', [\App\Http\Controllers\Survey\GisTablesController::class, 'pages'])->where('layer', '[a-z-]+')->middleware('throttle:60,1')->name('gis-tables.pages');
        Route::get('/gis-tables/{layer}/rows', [\App\Http\Controllers\Survey\GisTablesController::class, 'rows'])->where('layer', '[a-z-]+')->middleware('throttle:240,1')->name('gis-tables.rows');
        Route::get('/gis-tables/{layer}/export', [\App\Http\Controllers\Survey\GisTablesController::class, 'export'])->where('layer', '[a-z-]+')->middleware('throttle:60,1')->name('gis-tables.export');
        Route::get('/gis-tables/{layer}/{fid}', [\App\Http\Controllers\Survey\GisTablesController::class, 'feature'])->where('layer', '[a-z-]+')->whereNumber('fid')->middleware('throttle:240,1')->name('gis-tables.feature');
        Route::get('/signing', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'signing'])->name('signing');
        // Survey Plan Check (user, 2026-11-12): blank, or filled in from an uploaded plan.
        Route::get('/check', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'check'])->name('check');
        // Digital Plotting (Recording 5, 2026-11-16): its own page; Manual Upload stays the pop-up on the list.
        Route::get('/digital', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'digital'])->name('digital');
        Route::get('/{plan}/check', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'checkPlan'])->whereNumber('plan')->name('check-plan');
        // The Ministry's Application Plan form filled from the upload, the parcel on the map in its frame (user, 2026-11-17).
        Route::get('/{plan}/application-plan', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'applicationPlan'])->whereNumber('plan')->name('application-plan');
        Route::post('/{plan}/application-plan', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'saveApplicationPlan'])->whereNumber('plan')->name('application-plan.save');
        // The public (GKN) plan in the Ministry samples' format, GURJIYA / BIGGIE 1 (user, 2026-11-21).
        Route::get('/{plan}/public-plan', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'publicPlan'])->whereNumber('plan')->name('public-plan');
        Route::post('/{plan}/public-plan', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'savePublicPlan'])->whereNumber('plan')->name('public-plan.save');
        // Map Graphics on those prints, for looks only (Kunle, 2026-11-21).
        // The map's Layout View, saved per plan (user, 2026-11-25).
        Route::get('/{plan}/layout', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'layout'])->whereNumber('plan')->name('layout');
        Route::put('/{plan}/layout', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'saveLayout'])->whereNumber('plan')->middleware('throttle:120,1')->name('layout.save');
        Route::post('/{plan}/print-graphics/{print}', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'savePrintGraphics'])->whereNumber('plan')->where('print', 'application|final|composite')->name('print-graphics.save');
        Route::get('/portal', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'portalPlans'])->name('portal');
        Route::get('/{plan}', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'show'])->whereNumber('plan')->name('show');
        Route::post('/{plan}/corrections', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'corrections'])->whereNumber('plan')->name('corrections');
        Route::post('/{plan}/pass', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'pass'])->whereNumber('plan')->name('pass');
        Route::post('/{plan}/final', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'final'])->whereNumber('plan')->name('final');
        Route::post('/{plan}/reset-stage', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'resetStage'])->whereNumber('plan')->name('reset-stage');
        // Stage 1 step 4 of a digital plan, and stage 2's Sign step (Kunle, 2026-12-02).
        Route::post('/{plan}/submit', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'submit'])->whereNumber('plan')->name('submit');
        Route::post('/{plan}/signatures/{slot}/otp', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'signOtp'])->whereNumber('plan')->whereIn('slot', ['checked', 'passed', 'sg'])->middleware('throttle:10,1')->name('signatures.otp');
        Route::post('/{plan}/signatures/{slot}', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'signSlot'])->whereNumber('plan')->whereIn('slot', ['checked', 'passed', 'sg'])->middleware('throttle:20,1')->name('signatures.sign');
        // Stage 4 (2026-12-15): place the signature on the surveyor's plan, and the plan it is written into.
        Route::post('/{plan}/signatures/{slot}/place', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'placeSlot'])->whereNumber('plan')->whereIn('slot', ['checked', 'passed', 'sg'])->middleware('throttle:60,1')->name('signatures.place');
        Route::get('/{plan}/sign-base', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'signBase'])->whereNumber('plan')->name('sign-base');
        Route::delete('/{plan}/signatures/{slot}', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'unsignSlot'])->whereNumber('plan')->whereIn('slot', ['checked', 'passed', 'sg'])->name('signatures.unsign');
        Route::post('/{plan}/sign', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'sign'])->whereNumber('plan')->name('sign');
        Route::get('/{plan}/files/{file}', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'stageFile'])->whereNumber(['plan', 'file'])->name('stage-file');
        // A Digital Plotting's traverse + reference beacon details, CSV (Kunle, 2026-11-17).
        Route::get('/{plan}/traverse', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'traverse'])->whereNumber('plan')->name('traverse');
    });

    /* ------------------------------ Compensation ------------------------------ */
    Route::prefix('compensation')->name('compensation.')->group(function () {

        Route::get('/dashboard', [DashboardController::class, 'compensation'])->name('dashboard');

        // Special Projects > Confirmation Forms: serials per layout, blank form and capture.
        Route::prefix('confirmation-forms')->name('confirmation-forms')->group(function () {
            Route::get('/', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'index'])->name('');
            Route::post('/generate', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'generate'])->name('.generate');
            Route::get('/print', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'print'])->name('.print');
            Route::get('/export', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'export'])->name('.export');
            Route::post('/capture', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'capture'])->name('.capture');
            Route::post('/{form}', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'update'])->whereNumber('form')->name('.update');
            Route::post('/{form}/void', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'void'])->whereNumber('form')->name('.void');
            // The Guarantor's Form, step 2 of capture, printed from the row menu (user, 2026-11-03).
            Route::get('/{form}/guarantor', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'guarantorPrint'])->whereNumber('form')->name('.guarantor');
            // Guarantor Forms: their own table and form under the Confirmation Forms tab (user, 2026-11-03).
            Route::post('/guarantor', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'saveGuarantor'])->name('.guarantor.save');
            Route::post('/{form}/guarantor/remove', [\App\Http\Controllers\Survey\ConfirmationFormController::class, 'removeGuarantor'])->whereNumber('form')->name('.guarantor.remove');
        });

        // CO files (CO-YYYY-0001), one to many projects (user, 2026-10-25)
        // Two lists (user, 2026-10-30): CO Files = captured files, Commission CO File = commissioned files.
        Route::get('/co-files', [CoFileController::class, 'index'])->name('co-files');
        Route::get('/co-files/export', [CoFileController::class, 'export'])->name('co-files.export');
        Route::get('/co-files/commissioned', [CoFileController::class, 'commissioned'])->name('co-files.commissioned');
        Route::get('/co-files/commission', [CoFileController::class, 'create'])->name('co-files.create');
        Route::get('/co-files/related-lookup', [CoFileController::class, 'relatedLookup'])->name('co-files.related-lookup');
        Route::get('/co-files/number-lookup', [CoFileController::class, 'numberLookup'])->name('co-files.number-lookup');
        Route::get('/co-files/options', [CoFileController::class, 'options'])->name('co-files.options');
        Route::post('/co-files', [CoFileController::class, 'store'])->name('co-files.store');
        // Commissioning Sheet (CR 30102026 item 2): the MLPP sheet, issued by the Survey Department.
        Route::get('/co-files/{coFile}/commissioning-sheet', [CommissioningSheetController::class, 'coFile'])->name('co-files.commissioning-sheet');
        // View Uploaded Files: the raw blind-scan pages until the file is page-typed (CR 30102026 item 17).
        Route::get('/co-files/{coFile}/uploaded-files', [\App\Http\Controllers\Survey\CoFileScansController::class, 'show'])->name('co-files.uploaded-files');
        Route::get('/co-files/{coFile}/edit', [CoFileController::class, 'edit'])->name('co-files.edit');
        Route::put('/co-files/{coFile}', [CoFileController::class, 'update'])->name('co-files.update');
        Route::delete('/co-files/{coFile}', [CoFileController::class, 'destroy'])->name('co-files.destroy');

        // Allocation Records: surveyor portions per project, read-only (2026-10-25)
        Route::get('/allocation-records', [AllocationRecordController::class, 'index'])->name('allocation-records');

        // Letter of Grant is now Recommendation + RofO (CR 03112026 items 9-10, App\Support\SurveyLandRoutes). The old
        // list of Deeds OPs is gone from this page; no OP was changed. This keeps old links working.
        Route::get('/letter-of-grant', fn () => redirect()->route('survey-module.lg.land-recommendations.index', ['type' => 'ROFO']))->name('letter-of-grant');

        // Plot Confirmation register: OP showings and ground checks from the field app (2026-10-30).
        Route::get('/plot-confirmations', [PlotConfirmationController::class, 'index'])->name('plot-confirmations');
        Route::get('/plot-confirmations/export', [PlotConfirmationController::class, 'export'])->name('plot-confirmations.export');
        // Record Plot Showing from the office (user, 2026-11-02): the OP search and the save.
        Route::get('/plot-confirmations/op-search', [PlotConfirmationController::class, 'opSearch'])->name('plot-confirmations.op-search');
        Route::get('/plot-confirmations/tp-plots', [PlotConfirmationController::class, 'tpPlots'])->name('plot-confirmations.tp-plots');
        Route::get('/plot-confirmations/file-search', [PlotConfirmationController::class, 'indexedFileSearch'])->name('plot-confirmations.file-search');
        // Capture OP: OPs already captured that match what is being typed (user, 2026-11-10).
        Route::get('/plot-confirmations/op-matches', [PlotConfirmationController::class, 'opMatches'])->name('plot-confirmations.op-matches');
        Route::post('/plot-confirmations/ops', [PlotConfirmationController::class, 'storeShowingOp'])->name('plot-confirmations.ops.store');
        Route::post('/plot-confirmations/showings', [PlotConfirmationController::class, 'storeShowing'])->name('plot-confirmations.showings.store');
        // Evidence of Payment on Record Plot Showing (New), Survey Update 5e (2026-11-10).
        Route::get('/plot-confirmations/showings/{showing}/payment-evidence', [PlotConfirmationController::class, 'paymentEvidence'])->whereNumber('showing')->name('plot-confirmations.showings.payment-evidence');
        // Ground Check from the office (user, 2026-11-06): a tab on Record Plot Showing.
        Route::post('/plot-confirmations/checks', [PlotConfirmationController::class, 'storeCheck'])->name('plot-confirmations.checks.store');
        // Old register entries (user, 2026-11-03): showings captured from the old book, no OP needed.
        Route::post('/plot-confirmations/old', [PlotConfirmationController::class, 'storeOld'])->name('plot-confirmations.old.store');
        Route::put('/plot-confirmations/old/{showing}', [PlotConfirmationController::class, 'updateOld'])->whereNumber('showing')->name('plot-confirmations.old.update');
        Route::delete('/plot-confirmations/old/{showing}', [PlotConfirmationController::class, 'destroyOld'])->whereNumber('showing')->name('plot-confirmations.old.destroy');

        // Resettlement Calculator: plots = area ÷ plot size by land use / density (SG formulas, 2026-10-29).
        Route::get('/resettlement-calculator', [ResettlementCalculatorController::class, 'index'])->name('resettlement-calculator');
        Route::get('/resettlement-calculator/export', [ResettlementCalculatorController::class, 'export'])->name('resettlement-calculator.export');
        Route::post('/resettlement-calculator', [ResettlementCalculatorController::class, 'store'])->name('resettlement-calculator.store');
        Route::post('/resettlement-calculator/rates', [ResettlementCalculatorController::class, 'storeRate'])->name('resettlement-calculator.rates.store');
        Route::put('/resettlement-calculator/rates/{rate}', [ResettlementCalculatorController::class, 'updateRate'])->whereNumber('rate')->name('resettlement-calculator.rates.update');
        Route::post('/resettlement-calculator/rates/{rate}/toggle', [ResettlementCalculatorController::class, 'toggleRate'])->whereNumber('rate')->name('resettlement-calculator.rates.toggle');

        // Complaints (2026-10-25)
        Route::get('/complaints', [ComplaintController::class, 'index'])->name('complaints');
        Route::get('/complaints/export', [ComplaintController::class, 'export'])->name('complaints.export');
        Route::post('/complaints', [ComplaintController::class, 'store'])->name('complaints.store');
        Route::get('/complaints/print-blank', [ComplaintController::class, 'printBlank'])->name('complaints.print-blank');
        Route::get('/complaints/{complaint}/print', [ComplaintController::class, 'print'])->name('complaints.print');
        Route::get('/complaints/{complaint}/edit', [ComplaintController::class, 'edit'])->name('complaints.edit');
        Route::put('/complaints/{complaint}', [ComplaintController::class, 'update'])->name('complaints.update');
        Route::post('/complaints/{complaint}/status', [ComplaintController::class, 'status'])->name('complaints.status');
        Route::delete('/complaints/{complaint}', [ComplaintController::class, 'destroy'])->name('complaints.destroy');

        // Projects — scheme type is set here and inherited by cases
        Route::get('/projects', [ProjectController::class, 'index'])->name('projects');
        Route::get('/projects/export', [ProjectController::class, 'export'])->name('projects.export');
        Route::get('/projects/create', [ProjectController::class, 'create'])->name('projects.create');
        Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
        Route::get('/projects/{project}/edit', [ProjectController::class, 'edit'])->name('projects.edit');
        Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');

        // Cases — the six-step register
        Route::get('/cases', [CaseController::class, 'index'])->name('cases');
        // Farm Assessment > Imported: a block's farms, one per farmer, loaded in place (user, 2026-11-09).
        Route::get('/cases/farms', [CaseController::class, 'farms'])->name('cases.farms');
        // Farm Assessment > Computation Sheet: the workbook as written, a sheet's lines loaded in place (user, 2026-11-06).
        Route::get('/computation-sheet/rows', [\App\Http\Controllers\Survey\ComputationSheetController::class, 'rows'])->name('computation-sheet.rows');
        Route::get('/computation-sheet/export', [\App\Http\Controllers\Survey\ComputationSheetController::class, 'export'])->name('computation-sheet.export');
        // A staged KMC Access farm record's passport photo (user, 2026-11-11).
        Route::get('/computation-sheet/photo/{id}', [\App\Http\Controllers\Survey\ComputationSheetController::class, 'photo'])->whereNumber('id')->name('computation-sheet.photo');
        Route::get('/cases/register', [CaseController::class, 'create'])->name('cases.register');
        // Capture Compensation List: paper lists keyed in by hand (user, 2026-10-30)
        Route::get('/capture-list', [\App\Http\Controllers\Survey\CompensationCaptureController::class, 'create'])->name('capture-list');
        Route::post('/capture-list', [\App\Http\Controllers\Survey\CompensationCaptureController::class, 'store'])->name('capture-list.store');
        Route::post('/cases', [CaseController::class, 'store'])->name('cases.store');
        // "Is this the existing farmer?" (CR 03112026). Before {case}, so it is not read as a case id.
        Route::get('/cases/farmer-lookup', [CaseController::class, 'farmerLookup'])->name('cases.farmer-lookup');
        Route::get('/cases/next-section', [CaseController::class, 'nextSectionPreview'])->name('cases.next-section');
        Route::get('/cases/{case}', [CaseController::class, 'show'])->name('cases.show');
        Route::get('/cases/{case}/farm-sheet/{farm}', [CaseController::class, 'farmSheet'])->whereNumber('farm')->name('cases.farm-sheet');
        Route::get('/cases/{case}/edit', [CaseController::class, 'edit'])->name('cases.edit');
        Route::put('/cases/{case}', [CaseController::class, 'update'])->name('cases.update');
        Route::delete('/cases/{case}', [CaseController::class, 'destroy'])->name('cases.destroy');
        Route::post('/cases/{case}/submit', [CaseController::class, 'submit'])->name('cases.submit');

        // Beneficiaries
        Route::get('/beneficiaries', [BeneficiaryController::class, 'index'])->name('beneficiaries');
        Route::get('/beneficiaries/export', [BeneficiaryController::class, 'export'])->name('beneficiaries.export');
        Route::post('/beneficiaries', [BeneficiaryController::class, 'store'])->name('beneficiaries.store');
        Route::get('/beneficiaries/{beneficiary}/edit', [BeneficiaryController::class, 'edit'])->name('beneficiaries.edit');
        Route::put('/beneficiaries/{beneficiary}', [BeneficiaryController::class, 'update'])->name('beneficiaries.update');
        Route::delete('/beneficiaries/{beneficiary}', [BeneficiaryController::class, 'destroy'])->name('beneficiaries.destroy');

        // Economic trees — catalogue plus per-case lines
        Route::get('/trees', [TreeController::class, 'index'])->name('trees');
        Route::get('/trees/export', [TreeController::class, 'export'])->name('trees.export');
        // Open Gazette, one per tab (user, 2026-11-18).
        Route::get('/trees/gazette/{tab}', [TreeController::class, 'gazette'])->whereIn('tab', ['economic', 'cash'])->name('trees.gazette');
        Route::post('/trees/gazette/{tab}', [TreeController::class, 'storeGazette'])->whereIn('tab', ['economic', 'cash'])->name('trees.gazette.store');
        Route::post('/trees', [TreeController::class, 'store'])->name('trees.store');
        Route::put('/trees/{treeType}', [TreeController::class, 'update'])->name('trees.update');
        Route::delete('/trees/{treeType}', [TreeController::class, 'destroy'])->name('trees.destroy');
        Route::post('/cases/{case}/trees', [TreeController::class, 'storeCaseTree'])->name('trees.case.store');
        Route::delete('/case-trees/{caseTree}', [TreeController::class, 'destroyCaseTree'])->name('trees.case.destroy');

        Route::get('/calculator', [CalculatorController::class, 'index'])->name('calculator');
        Route::post('/calculator', [CalculatorController::class, 'calculate'])->name('calculator.run');

        Route::get('/land', [CaseController::class, 'landAllocation'])->name('land');

        // OP Verification (Records): Survey checks each generated OP, then marks it sent to Deeds (Survey-side only).
        Route::get('/op-verification', [OpVerificationController::class, 'index'])->name('op-verification');
        Route::post('/op-verification/{op}', [OpVerificationController::class, 'act'])->name('op-verification.act');
        // Showing History per OP (Compensation Status → Verification (Records), 2026-10-29).
        Route::get('/op-verification/{op}/showings', [OpShowingController::class, 'index'])->whereNumber('op')->name('op-verification.showings');
        Route::post('/op-verification/{op}/showings', [OpShowingController::class, 'store'])->whereNumber('op')->name('op-verification.showings.store');
        Route::get('/op-showing-photos/{photo}', [OpShowingController::class, 'photo'])->whereNumber('photo')->name('op-showings.photo');

        // Occupancy Permits
        Route::get('/op', [OpController::class, 'index'])->name('op');
        Route::get('/op/export', [OpController::class, 'export'])->name('op.export');
        Route::post('/op/generate', [OpController::class, 'generate'])->name('op.generate');
        // Existing OPs, captured as issued (user, 2026-11-03): the Existing tab; no generator.
        Route::post('/op/existing', [OpController::class, 'storeExisting'])->name('op.existing.store');
        // By TP No.: a layout's OPs, cascaded under its row (user, 2026-11-18).
        Route::get('/op/tp-ops', [OpController::class, 'tpOps'])->name('op.tp-ops');
        Route::put('/op/existing/{op}', [OpController::class, 'updateExisting'])->whereNumber('op')->name('op.existing.update');
        Route::delete('/op/existing/{op}', [OpController::class, 'destroyExisting'])->whereNumber('op')->name('op.existing.destroy');
        Route::post('/op/{op}/advance', [OpController::class, 'advance'])->name('op.advance');
        Route::delete('/op/{op}', [OpController::class, 'destroy'])->name('op.destroy');
        // Return a generated OP made by mistake; its number is freed (CR 30102026 item 35).
        Route::post('/op/{op}/return', [OpController::class, 'returnOp'])->name('op.return');

        Route::get('/reports', [ReportController::class, 'compensation'])->name('reports');
    });

    /* ---------------------------------- GKN ---------------------------------- */
    Route::prefix('gkn')->name('gkn.')->group(function () {
        // Register File (user, 2026-11-21): accept a file into the department, then send it to a unit.
        Route::get('/register-file', [\App\Http\Controllers\Survey\GknRegisterFileController::class, 'index'])->name('register-file.index');
        Route::post('/register-file', [\App\Http\Controllers\Survey\GknRegisterFileController::class, 'store'])->name('register-file.store');
        Route::post('/register-file/{file}/send', [\App\Http\Controllers\Survey\GknRegisterFileController::class, 'send'])->whereNumber('file')->name('register-file.send');
        // Plot Showing Register, Resettlement + Direct Allocation, with the actions (CR 03112026 item 1).
        Route::get('/plot-showing', [PlotConfirmationController::class, 'gkn'])->name('plot-showing');
        Route::get('/plot-showing/export', [PlotConfirmationController::class, 'gknExport'])->name('plot-showing.export');
        Route::get('/dashboard', [DashboardController::class, 'gkn'])->name('dashboard');
        // Applications: GKN / LPKN / LPPL / Misc KN files in one typed table (2026-10-25).
        Route::get('/applications', [GknApplicationController::class, 'index'])->name('applications');
        Route::get('/applications/export', [GknApplicationController::class, 'export'])->name('applications.export');
        // Commissioning Sheet for GKN, Misc KN, LPKN, LPPL and RDKN files (CR 30102026 item 2).
        Route::get('/applications/{id}/commissioning-sheet', [CommissioningSheetController::class, 'applicationFile'])->whereNumber('id')->name('applications.commissioning-sheet');
        // Computation Files (Field Jackets), CR 30102026 items 12-14 (2026-10-31): Government = commissioned here
        // (LPKN-<year>-<serial>); Private = Cadastral's (LPPL-<year>-<serial>), read-only.
        Route::get('/computation-files', [\App\Http\Controllers\Survey\ComputationFileController::class, 'index'])->name('computation-files');
        Route::get('/computation-files/export', [\App\Http\Controllers\Survey\ComputationFileController::class, 'export'])->name('computation-files.export');
        Route::get('/computation-files/beacon-search', [\App\Http\Controllers\Survey\ComputationFileController::class, 'beaconSearch'])->name('computation-files.beacon-search');
        Route::post('/computation-files', [\App\Http\Controllers\Survey\ComputationFileController::class, 'store'])->name('computation-files.store');
        Route::put('/computation-files/{computationFile}', [\App\Http\Controllers\Survey\ComputationFileController::class, 'update'])->whereNumber('computationFile')->name('computation-files.update');
        // Passing & Checking (Final Survey Plan), CR 30102026 item 21 (2026-10-31): a first version.
        Route::get('/passing-checks', [\App\Http\Controllers\Survey\PassingCheckController::class, 'index'])->name('passing-checks');
        Route::get('/passing-checks/export', [\App\Http\Controllers\Survey\PassingCheckController::class, 'export'])->name('passing-checks.export');
        Route::post('/passing-checks', [\App\Http\Controllers\Survey\PassingCheckController::class, 'store'])->name('passing-checks.store');
        Route::put('/passing-checks/{passingCheck}', [\App\Http\Controllers\Survey\PassingCheckController::class, 'update'])->whereNumber('passingCheck')->name('passing-checks.update');
        // Checking & Passing (Survey Plan) > Uploaded Survey Plan: plans sent to GKN (Survey Update 5i, 2026-11-10).
        Route::get('/uploaded-survey-plans', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'gkn'])->name('uploaded-plans');
        // Instruction to Survey: Survey's own jobs plus Cadastral's, read-only (2026-10-25).
        Route::prefix('instruction-to-survey')->name('its.')->group(function () {
            Route::get('/', [SurveyItsController::class, 'index'])->name('index');
            Route::get('/export', [SurveyItsController::class, 'export'])->name('export');
            Route::get('/create', [SurveyItsController::class, 'create'])->name('create');
            Route::post('/', [SurveyItsController::class, 'store'])->name('store');
            Route::get('/lookup', [SurveyItsController::class, 'lookup'])->name('lookup');
            Route::get('/beacon-search', [SurveyItsController::class, 'beaconSearch'])->name('beacon-search');
            Route::get('/{its}/edit', [SurveyItsController::class, 'edit'])->name('edit');
            Route::put('/{its}', [SurveyItsController::class, 'update'])->name('update');
            Route::post('/{its}/issue', [SurveyItsController::class, 'issue'])->name('issue');
            Route::post('/{its}/complete', [SurveyItsController::class, 'complete'])->name('complete');
            Route::post('/{its}/cancel', [SurveyItsController::class, 'cancel'])->name('cancel');
            Route::get('/{its}/print', [SurveyItsController::class, 'print'])->name('print');
            Route::post('/{its}/return', [SurveyItsController::class, 'saveReturn'])->name('return');
            Route::get('/blank-print', [SurveyItsController::class, 'printBlank'])->name('print-blank');
            // The Private (Cadastral) I to S on the Survey Department's form (user, 2026-11-10).
            Route::get('/private/{job}/print', [SurveyItsController::class, 'printPrivate'])->whereNumber('job')->name('print-private');
            Route::post('/private', [SurveyItsController::class, 'storePrivate'])->name('store-private');
        });
        // List of Coordinates and Field Observations, per I to S (2026-10-25). {its} = survey-<id> | cadastral-<id>.
        Route::prefix('coordinates')->name('coordinates.')->group(function () {
            Route::get('/', [SurveyCoordinateController::class, 'index'])->name('index');
            Route::get('/export', [SurveyCoordinateController::class, 'exportCoordinates'])->name('export');
            Route::get('/{its}', [SurveyCoordinateController::class, 'show'])->where('its', '(survey|cadastral)-[0-9]+')->name('show');
            Route::post('/{its}', [SurveyCoordinateController::class, 'storeCoordinate'])->where('its', '(survey|cadastral)-[0-9]+')->name('store');
            Route::put('/{its}/{coord}', [SurveyCoordinateController::class, 'updateCoordinate'])->where('its', '(survey|cadastral)-[0-9]+')->name('update');
            Route::post('/{its}/{coord}/move', [SurveyCoordinateController::class, 'moveCoordinate'])->where('its', '(survey|cadastral)-[0-9]+')->name('move');
            Route::delete('/{its}/{coord}', [SurveyCoordinateController::class, 'destroyCoordinate'])->where('its', '(survey|cadastral)-[0-9]+')->name('destroy');
        });
        Route::prefix('field-observations')->name('observations.')->group(function () {
            Route::get('/', [SurveyCoordinateController::class, 'observations'])->name('index');
            Route::get('/export', [SurveyCoordinateController::class, 'exportObservations'])->name('export');
            Route::get('/{its}', [SurveyCoordinateController::class, 'showObservations'])->where('its', '(survey|cadastral)-[0-9]+')->name('show');
            Route::post('/{its}', [SurveyCoordinateController::class, 'storeObservation'])->where('its', '(survey|cadastral)-[0-9]+')->name('store');
            Route::delete('/{its}/{obs}', [SurveyCoordinateController::class, 'destroyObservation'])->where('its', '(survey|cadastral)-[0-9]+')->name('destroy');
        });
        // Beacon Nos (checked against the Beacon Register) and the Sketch Plan on Field Observations (change list p.2, 2026-10-29).
        Route::get('/beacon-nos', [SurveyBeaconNosController::class, 'index'])->name('beacons.index');
        Route::get('/beacon-nos/export', [SurveyBeaconNosController::class, 'export'])->name('beacons.export');
        Route::get('/beacon-nos/{its}', [SurveyBeaconNosController::class, 'show'])->where('its', '(survey|cadastral)-[0-9]+')->name('beacons.show');
        Route::post('/field-observations/{its}/sketch-plan', [SurveySketchPlanController::class, 'store'])->where('its', '(survey|cadastral)-[0-9]+')->name('sketch.store');
        // Surveyors Report against an issued I to S, from the Survey Dept form (2026-10-25).
        Route::prefix('surveyors-report')->name('reports.')->group(function () {
            Route::get('/', [SurveyorReportController::class, 'index'])->name('index');
            Route::get('/export', [SurveyorReportController::class, 'export'])->name('export');
            Route::get('/create', [SurveyorReportController::class, 'create'])->name('create');
            Route::post('/', [SurveyorReportController::class, 'store'])->name('store');
            Route::get('/{report}/edit', [SurveyorReportController::class, 'edit'])->name('edit');
            Route::put('/{report}', [SurveyorReportController::class, 'update'])->name('update');
            Route::post('/{report}/submit', [SurveyorReportController::class, 'submit'])->name('submit');
            Route::delete('/{report}', [SurveyorReportController::class, 'destroy'])->name('destroy');
            Route::get('/{report}/print', [SurveyorReportController::class, 'print'])->name('print');
        });
        Route::get('/lands', [GknController::class, 'index'])->name('lands');
        Route::get('/register', [GknController::class, 'create'])->name('register');
        Route::post('/register', [GknController::class, 'store'])->name('register.store');
        // Backfill for a number picked in the global file number selector (2026-10-21).
        Route::get('/lookup', [GknController::class, 'lookup'])->name('lookup');
        Route::get('/{gkn}/edit', [GknController::class, 'edit'])->name('edit');
        Route::put('/{gkn}', [GknController::class, 'update'])->name('update');
        Route::delete('/{gkn}', [GknController::class, 'destroy'])->name('destroy');

        Route::get('/tracking', [GknController::class, 'tracking'])->name('tracking');
        Route::post('/tracking', [GknController::class, 'storeMovement'])->name('tracking.store');
        Route::post('/tracking/{movement}/receive', [GknController::class, 'receiveMovement'])->name('tracking.receive');

        Route::get('/reports', [ReportController::class, 'gkn'])->name('reports');
    });

    /* ------------------------------ Other records ------------------------------ */
    Route::prefix('records')->name('records.')->group(function () {
        Route::get('/misc', [MiscKnController::class, 'index'])->name('misc');
        Route::post('/misc', [MiscKnController::class, 'store'])->name('misc.store');
        Route::put('/misc/{misc}', [MiscKnController::class, 'update'])->name('misc.update');
        Route::delete('/misc/{misc}', [MiscKnController::class, 'destroy'])->name('misc.destroy');

        // Survey Department staff list (surveyors_list), user 2026-10-22
        Route::prefix('surveyors')->name('surveyors.')->group(function () {
            Route::get('/', [SurveyorListController::class, 'index'])->name('index');
            Route::get('/export', [SurveyorListController::class, 'export'])->name('export');
            Route::post('/', [SurveyorListController::class, 'store'])->name('store');
            Route::put('/{surveyor}', [SurveyorListController::class, 'update'])->name('update');
            Route::post('/{surveyor}/toggle', [SurveyorListController::class, 'toggle'])->name('toggle');
        });

        // Public Survey → Private Layout and Layout Records (user, 2026-10-30).
        Route::get('/private-layouts', [\App\Http\Controllers\Survey\PrivateLayoutController::class, 'index'])->name('private-layouts');
        Route::get('/private-layouts/export', [\App\Http\Controllers\Survey\PrivateLayoutController::class, 'export'])->name('private-layouts.export');
        Route::post('/private-layouts', [\App\Http\Controllers\Survey\PrivateLayoutController::class, 'store'])->name('private-layouts.store');
        Route::put('/private-layouts/{layout}', [\App\Http\Controllers\Survey\PrivateLayoutController::class, 'update'])->whereNumber('layout')->name('private-layouts.update');
        Route::delete('/private-layouts/{layout}', [\App\Http\Controllers\Survey\PrivateLayoutController::class, 'destroy'])->whereNumber('layout')->name('private-layouts.destroy');
        Route::get('/private-layouts/{layout}/plan', [\App\Http\Controllers\Survey\PrivateLayoutController::class, 'plan'])->whereNumber('layout')->name('private-layouts.plan');
        Route::get('/layout-records', [\App\Http\Controllers\Survey\LayoutRecordsController::class, 'index'])->name('layout-records');
        Route::get('/layout-records/export', [\App\Http\Controllers\Survey\LayoutRecordsController::class, 'export'])->name('layout-records.export');
        // TP Nos register, by serial number (user, 2026-10-30).
        Route::get('/tp-numbers', [\App\Http\Controllers\Survey\TpNumberController::class, 'index'])->name('tp-numbers');
        Route::get('/tp-numbers/export', [\App\Http\Controllers\Survey\TpNumberController::class, 'export'])->name('tp-numbers.export');
        Route::post('/tp-numbers', [\App\Http\Controllers\Survey\TpNumberController::class, 'store'])->name('tp-numbers.store');
        Route::put('/tp-numbers/{tp}', [\App\Http\Controllers\Survey\TpNumberController::class, 'update'])->whereNumber('tp')->name('tp-numbers.update');
        Route::delete('/tp-numbers/{tp}', [\App\Http\Controllers\Survey\TpNumberController::class, 'destroy'])->whereNumber('tp')->name('tp-numbers.destroy');

        Route::get('/lpkn', [LpknController::class, 'index'])->name('lpkn');
        Route::get('/lpkn/export', [LpknController::class, 'export'])->name('lpkn.export');
        foreach (['instruction', 'report', 'coordinates', 'observations'] as $section) {
            Route::get('/lpkn/' . $section, [LpknController::class, 'section'])
                ->defaults('section', $section)->name('lpkn.' . $section);
        }
        Route::put('/lpkn/{lpkn}/instruction', [LpknController::class, 'saveInstruction'])->name('lpkn.instruction.save');
        Route::put('/lpkn/{lpkn}/report', [LpknController::class, 'saveReport'])->name('lpkn.report.save');
        Route::post('/lpkn/{lpkn}/coordinates', [LpknController::class, 'saveCoordinate'])->name('lpkn.coordinates.save');
        Route::delete('/lpkn/{lpkn}/coordinates/{coordinate}', [LpknController::class, 'deleteCoordinate'])->name('lpkn.coordinates.delete');
        Route::post('/lpkn', [LpknController::class, 'store'])->name('lpkn.store');
        Route::put('/lpkn/{lpkn}', [LpknController::class, 'update'])->name('lpkn.update');
        Route::delete('/lpkn/{lpkn}', [LpknController::class, 'destroy'])->name('lpkn.destroy');
    });

    /* -------------------------------- Workflow -------------------------------- */
    Route::prefix('workflow')->name('workflow.')->group(function () {
        // Checking & Passing (Survey Plan) > Uploaded Survey Plan: plans sent to Examination/Verification (Survey Update 5i).
        Route::get('/uploaded-survey-plans', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'examination'])->name('uploaded-plans');
        // Surveyor's Report (Private): List of Coordinates, Beacon Nos, Field Observations and Sketch Plan
        // on the report (change list p.2, 2026-10-29). The GKN editors, anchored "private-<report id>".
        Route::prefix('private-report')->name('private.')->group(function () {
            $p = 'private-[0-9]+';
            Route::get('/coordinates/{its}', [SurveyCoordinateController::class, 'show'])->where('its', $p)->name('coordinates.show');
            Route::post('/coordinates/{its}', [SurveyCoordinateController::class, 'storeCoordinate'])->where('its', $p)->name('coordinates.store');
            Route::put('/coordinates/{its}/{coord}', [SurveyCoordinateController::class, 'updateCoordinate'])->where('its', $p)->name('coordinates.update');
            Route::post('/coordinates/{its}/{coord}/move', [SurveyCoordinateController::class, 'moveCoordinate'])->where('its', $p)->name('coordinates.move');
            Route::delete('/coordinates/{its}/{coord}', [SurveyCoordinateController::class, 'destroyCoordinate'])->where('its', $p)->name('coordinates.destroy');
            Route::get('/field-observations/{its}', [SurveyCoordinateController::class, 'showObservations'])->where('its', $p)->name('observations.show');
            Route::post('/field-observations/{its}', [SurveyCoordinateController::class, 'storeObservation'])->where('its', $p)->name('observations.store');
            Route::delete('/field-observations/{its}/{obs}', [SurveyCoordinateController::class, 'destroyObservation'])->where('its', $p)->name('observations.destroy');
            Route::post('/field-observations/{its}/sketch-plan', [SurveySketchPlanController::class, 'store'])->where('its', $p)->name('sketch.store');
            Route::get('/beacon-nos/{its}', [SurveyBeaconNosController::class, 'show'])->where('its', $p)->name('beacons.show');
        });

        Route::get('/examination', [ExaminationController::class, 'index'])->name('examination');
        Route::post('/examination', [ExaminationController::class, 'store'])->name('examination.store');
        Route::post('/examination/{examination}/pass', [ExaminationController::class, 'pass'])->name('examination.pass');
        Route::post('/examination/{examination}/return', [ExaminationController::class, 'returnItem'])->name('examination.return');
        Route::delete('/examination/{examination}', [ExaminationController::class, 'destroy'])->name('examination.destroy');
        // Register File (2026-10-25): files from Cadastral (auto) and registered here; Verification only.
        Route::prefix('register-file')->name('register-file.')->group(function () {
            Route::get('/', [RegisterFileController::class, 'index'])->name('index');
            Route::get('/export', [RegisterFileController::class, 'export'])->name('export');
            Route::get('/create', [RegisterFileController::class, 'create'])->name('create');
            Route::post('/', [RegisterFileController::class, 'store'])->name('store');
            Route::post('/{file}/status', [RegisterFileController::class, 'status'])->name('status');
            Route::get('/lookup/file', [RegisterFileController::class, 'lookupFile'])->name('lookup.file');
            Route::get('/lookup/files', [RegisterFileController::class, 'lookupFiles'])->name('lookup.files');
            Route::get('/lookup/file-status', [RegisterFileController::class, 'lookupFileStatus'])->name('lookup.file-status');
        });
        // Cadastral Dept Verification files, read-only from Survey (2026-10-21).
        Route::get('/cadastral-files', [CadastralFilesController::class, 'index'])->name('cadastral-files');

        Route::get('/occupancy', [OpController::class, 'workflow'])->name('occupancy');

        // Boundary Dispute, Old Surveys, Surveyors' Report (Changes) (2026-10-25)
        Route::prefix('boundary-disputes')->name('boundary-disputes.')->group(function () {
            Route::get('/', [BoundaryDisputeController::class, 'index'])->name('index');
            Route::get('/export', [BoundaryDisputeController::class, 'export'])->name('export');
            Route::post('/', [BoundaryDisputeController::class, 'store'])->name('store');
            Route::get('/{dispute}/edit', [BoundaryDisputeController::class, 'edit'])->name('edit');
            Route::put('/{dispute}', [BoundaryDisputeController::class, 'update'])->name('update');
            Route::post('/{dispute}/status', [BoundaryDisputeController::class, 'status'])->name('status');
            Route::delete('/{dispute}', [BoundaryDisputeController::class, 'destroy'])->name('destroy');
        });
        Route::prefix('old-surveys')->name('old-surveys.')->group(function () {
            Route::get('/', [OldSurveyController::class, 'index'])->name('index');
            Route::get('/export', [OldSurveyController::class, 'export'])->name('export');
            Route::post('/', [OldSurveyController::class, 'store'])->name('store');
            Route::get('/{old}/edit', [OldSurveyController::class, 'edit'])->name('edit');
            Route::put('/{old}', [OldSurveyController::class, 'update'])->name('update');
            Route::post('/{old}/verify', [OldSurveyController::class, 'verify'])->name('verify');
            Route::delete('/{old}', [OldSurveyController::class, 'destroy'])->name('destroy');
        });
        Route::prefix('change-reports')->name('change-reports.')->group(function () {
            Route::get('/', [ChangeReportController::class, 'index'])->name('index');
            Route::get('/export', [ChangeReportController::class, 'export'])->name('export');
            Route::get('/create', [ChangeReportController::class, 'create'])->name('create');
            Route::post('/', [ChangeReportController::class, 'store'])->name('store');
            Route::get('/{report}/edit', [ChangeReportController::class, 'edit'])->name('edit');
            Route::put('/{report}', [ChangeReportController::class, 'update'])->name('update');
            Route::post('/{report}/issue', [ChangeReportController::class, 'issue'])->name('issue');
            Route::delete('/{report}', [ChangeReportController::class, 'destroy'])->name('destroy');
            Route::get('/{report}/print', [ChangeReportController::class, 'print'])->name('print');
        });

        // Coordinate Register: every coordinate in the module, read-only (2026-10-25)
        Route::get('/coordinate-register', [CoordinateRegisterController::class, 'index'])->name('coordinate-register.index');
        Route::get('/coordinate-register/export', [CoordinateRegisterController::class, 'export'])->name('coordinate-register.export');
        Route::get('/coordinate-register/group-rows', [CoordinateRegisterController::class, 'groupRows'])->name('coordinate-register.group-rows');

        // Control Points: a copy of the Beacon Register in its own tables (user, 2026-10-25)
        Route::prefix('control-points')->name('control-points.')->group(function () {
            Route::get('/', [ControlPointRegisterController::class, 'index'])->name('index');
            Route::get('/export', [ControlPointRegisterController::class, 'export'])->name('export');
            Route::post('/', [ControlPointRegisterController::class, 'store'])->name('store');
            Route::put('/{entry}', [ControlPointRegisterController::class, 'update'])->name('update');
            Route::delete('/{entry}', [ControlPointRegisterController::class, 'destroy'])->name('destroy');
            Route::post('/{entry}/review', [ControlPointRegisterController::class, 'review'])->name('review');
            Route::post('/{entry}/audit', [ControlPointRegisterController::class, 'audit'])->name('audit');
        });

        // SURCON Beacon Register (user, 2026-10-22)
        Route::prefix('beacon-register')->name('beacon-register.')->group(function () {
            Route::get('/', [BeaconRegisterController::class, 'index'])->name('index');
            Route::get('/export', [BeaconRegisterController::class, 'export'])->name('export');
            // By issue: the entries of one letter group, opened in place (user, 2026-11-06).
            Route::get('/group-rows', [BeaconRegisterController::class, 'groupRows'])->name('group-rows');
            // An entry's beacon numbers, 100 a page (user, 2026-11-20).
            Route::get('/number-rows', [BeaconRegisterController::class, 'numberRows'])->name('number-rows');
            // Rev-M payment lookup for the Payment section, and the printed book (2026-10-25).
            Route::get('/revm-lookup', [BeaconRegisterController::class, 'revmLookup'])->name('revm-lookup');
            Route::get('/print', [BeaconRegisterController::class, 'printBook'])->name('print');
            // Issue Beacon No (user, 2026-10-31): the next free serial for a prefix (and optional letter).
            Route::get('/next-serial', [BeaconRegisterController::class, 'nextSerial'])->name('next-serial');
            // Issue Beacon No: numbers of a run already in the register (duplicate check, user 2026-11-02).
            Route::get('/check-range', [BeaconRegisterController::class, 'checkRange'])->name('check-range');
            // CR 03112026: the next public numbers from the pool, and the Duplicate Checker.
            Route::get('/next-public', [BeaconRegisterController::class, 'nextPublic'])->name('next-public');
            Route::post('/duplicate-check', [BeaconRegisterController::class, 'duplicateCheck'])->name('duplicate-check');
            // Issue Beacon No: save every group in the table as its own entry (user, 2026-11-02).
            Route::post('/issue', [BeaconRegisterController::class, 'issueBatch'])->name('issue');
            Route::post('/', [BeaconRegisterController::class, 'store'])->name('store');
            Route::put('/{entry}', [BeaconRegisterController::class, 'update'])->name('update');
            Route::delete('/{entry}', [BeaconRegisterController::class, 'destroy'])->name('destroy');
            Route::post('/{entry}/review', [BeaconRegisterController::class, 'review'])->name('review');
            Route::post('/{entry}/audit', [BeaconRegisterController::class, 'audit'])->name('audit');
        });
    });

    /* ------------------- Beacon Requests (the SG's desk, CR 03112026) ------------------- */
    Route::prefix('beacon-requests')->name('beacon-requests.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'index'])->name('index');
        Route::get('/export', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'export'])->name('export');
        Route::post('/{request}/issue', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'issue'])->whereNumber('request')->name('issue');
        Route::get('/{request}/issue-preview', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'issuePreview'])->whereNumber('request')->name('issue-preview');
        Route::post('/{request}/reject', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'reject'])->whereNumber('request')->name('reject');
        Route::delete('/{request}', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'destroy'])->whereNumber('request')->name('destroy');
        Route::get('/{request}/payment-evidence', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'paymentEvidence'])->whereNumber('request')->name('payment-evidence');
        Route::get('/{request}/slip', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'slip'])->whereNumber('request')->name('slip');
        Route::get('/accounts/{account}/passport', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'passport'])->whereNumber('account')->name('accounts.passport');
        Route::post('/accounts/{account}/approve', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'approveAccount'])->whereNumber('account')->name('accounts.approve');
        Route::post('/accounts/{account}/reject', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'rejectAccount'])->whereNumber('account')->name('accounts.reject');
        Route::post('/companies/{company}/approve', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'approveCompany'])->whereNumber('company')->name('companies.approve');
        // Add Company / Add Surveyor on Registrations (user, 2026-11-10): the SG's own forms, approved at once.
        Route::post('/companies', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'storeCompany'])->name('companies.store');
        Route::post('/accounts', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'storeSurveyor'])->name('accounts.store');
        // Edit on Company / Surveyor Registrations (user, 2026-11-12).
        Route::put('/companies/{company}', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'updateCompany'])->whereNumber('company')->name('companies.update');
        Route::put('/accounts/{account}', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'updateSurveyor'])->whereNumber('account')->name('accounts.update');
        // Surveyor row menu (2026-11-16): View profile, Update contact, sign-in slip, Transfer, Suspend / Restore, Delete.
        Route::get('/accounts/{account}/profile', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'accountProfile'])->whereNumber('account')->name('accounts.profile');
        Route::post('/accounts/{account}/contact', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'accountContact'])->whereNumber('account')->name('accounts.contact');
        Route::post('/accounts/{account}/slip', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'accountSlip'])->whereNumber('account')->name('accounts.slip');
        Route::post('/accounts/{account}/transfer', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'accountTransfer'])->whereNumber('account')->name('accounts.transfer');
        Route::post('/accounts/{account}/toggle', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'accountToggle'])->whereNumber('account')->name('accounts.toggle');
        Route::delete('/accounts/{account}', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'accountDestroy'])->whereNumber('account')->name('accounts.destroy');
        Route::post('/companies/{company}/reject', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'rejectCompany'])->whereNumber('company')->name('companies.reject');
        // Company row menu (user, 2026-11-30): as the surveyor menu, without Transfer.
        Route::get('/companies/{company}/profile', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companyProfile'])->whereNumber('company')->name('companies.profile');
        Route::post('/companies/{company}/contact', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companyContact'])->whereNumber('company')->name('companies.contact');
        Route::post('/companies/{company}/slip', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companySlip'])->whereNumber('company')->name('companies.slip');
        Route::post('/companies/{company}/toggle', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companyToggle'])->whereNumber('company')->name('companies.toggle');
        // Manual Assign Beacon Prefix (user, 2026-12-02): the missing prefixes (F, J, L ...) or a typed one, duplicate-checked.
        Route::get('/companies/prefix-check', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companyPrefixCheck'])->middleware('throttle:120,1')->name('companies.prefix-check');
        Route::post('/companies/{company}/prefix', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companyPrefix'])->whereNumber('company')->name('companies.prefix');
        Route::delete('/companies/{company}', [\App\Http\Controllers\Survey\BeaconRequestController::class, 'companyDestroy'])->whereNumber('company')->name('companies.destroy');
    });

    /* ---------------------------------- Tools ---------------------------------- */
    Route::prefix('tools')->name('tools.')->group(function () {
        Route::get('/gis', [DashboardController::class, 'gis'])->name('gis');
        // Geo-informatics > Digital Map (CR 201102026 item 1h): the Digital Plotting map as a tool; nothing is saved.
        Route::get('/digital-map', [\App\Http\Controllers\Survey\SurveyPlanUploadController::class, 'digitalMap'])->name('digital-map');

        Route::get('/plot-allocation', [PlotAllocationController::class, 'index'])->name('plot-allocation');
        Route::post('/plot-allocation', [PlotAllocationController::class, 'store'])->name('plot-allocation.store');
        Route::post('/plot-allocation/add-row', [PlotAllocationController::class, 'addRow'])->name('plot-allocation.add-row');
        Route::put('/plot-allocation/{plot}', [PlotAllocationController::class, 'update'])->name('plot-allocation.update');
        Route::delete('/plot-allocation/{plot}', [PlotAllocationController::class, 'destroy'])->name('plot-allocation.destroy');
        Route::get('/plot-allocation/export', [PlotAllocationController::class, 'export'])->name('plot-allocation.export');
    });

    /* ------------- Geo-informatics → SDI (ported from ALAES, 2026-10-29) ------------- */
    Route::prefix('sdi')->name('sdi.')->group(function () {
        Route::get('/map-requests', [SdiMapRequestController::class, 'index'])->name('map-requests');
        Route::get('/map-requests/export', [SdiMapRequestController::class, 'export'])->name('map-requests.export');
        Route::get('/map-requests/create', [SdiMapRequestController::class, 'create'])->name('map-requests.create');
        Route::get('/map-requests/land-use-points', [SdiMapRequestController::class, 'landUsePoints'])->name('map-requests.land-use-points');
        Route::post('/map-requests', [SdiMapRequestController::class, 'store'])->name('map-requests.store');
        Route::get('/map-requests/{mapRequest}/request-file', [SdiMapRequestController::class, 'requestFile'])->name('map-requests.request-file');
        Route::get('/map-requests/{mapRequest}', [SdiMapRequestController::class, 'show'])->whereNumber('mapRequest')->name('map-requests.show');
        Route::get('/map-requests/{mapRequest}/edit', [SdiMapRequestController::class, 'edit'])->whereNumber('mapRequest')->name('map-requests.edit');
        Route::put('/map-requests/{mapRequest}', [SdiMapRequestController::class, 'update'])->whereNumber('mapRequest')->name('map-requests.update');
        Route::delete('/map-requests/{mapRequest}', [SdiMapRequestController::class, 'destroy'])->whereNumber('mapRequest')->name('map-requests.destroy');
        Route::get('/map-requests/{mapRequest}/map', [SdiMapRequestController::class, 'deliverable'])->whereNumber('mapRequest')->name('map-requests.deliverable');

        // Geo-informatics > Basemap (Satellite Imagery) (user, 2026-11-03): the SDI maps on the satellite basemap.
        Route::get('/basemap', [SdiMapRequestController::class, 'basemap'])->name('basemap');
        Route::get('/production', [SdiProductionController::class, 'index'])->name('production');
        Route::get('/production/export', [SdiProductionController::class, 'export'])->name('production.export');
        Route::post('/production/{mapRequest}/start', [SdiProductionController::class, 'start'])->whereNumber('mapRequest')->name('production.start');
        Route::post('/production/{mapRequest}/fulfil', [SdiProductionController::class, 'fulfil'])->whereNumber('mapRequest')->name('production.fulfil');
        Route::post('/production/{mapRequest}/reject', [SdiProductionController::class, 'reject'])->whereNumber('mapRequest')->name('production.reject');

        Route::get('/registry', [SdiRegistryController::class, 'index'])->name('registry');
        Route::get('/registry/export', [SdiRegistryController::class, 'export'])->name('registry.export');
        Route::post('/registry/mdas', [SdiRegistryController::class, 'storeMda'])->name('registry.mdas.store');
        Route::put('/registry/mdas/{mda}', [SdiRegistryController::class, 'updateMda'])->whereNumber('mda')->name('registry.mdas.update');
        Route::post('/registry/mdas/{mda}/toggle', [SdiRegistryController::class, 'toggleMda'])->whereNumber('mda')->name('registry.mdas.toggle');
        Route::post('/registry/map-types', [SdiRegistryController::class, 'storeType'])->name('registry.types.store');
        Route::put('/registry/map-types/{mapType}', [SdiRegistryController::class, 'updateType'])->whereNumber('mapType')->name('registry.types.update');
        Route::post('/registry/map-types/{mapType}/toggle', [SdiRegistryController::class, 'toggleType'])->whereNumber('mapType')->name('registry.types.toggle');
    });

    Route::get('/reports', [ReportController::class, 'index'])->name('reports');

    /* ------------------------ Address-builder lookups ------------------------ */
    Route::prefix('lookup')->name('lookup.')->group(function () {
        Route::get('/districts', [LookupController::class, 'districts'])->name('districts');
        Route::get('/streets', [LookupController::class, 'streets'])->name('streets');
        Route::get('/lgas', [LookupController::class, 'lgas'])->name('lgas');
        Route::get('/states', [LookupController::class, 'states'])->name('states');
        // A file number's details, for any number picked in the global file number selector.
        Route::get('/file', [SurveyItsController::class, 'lookup'])->name('file');
    });
});

/*
|--------------------------------------------------------------------------
| Survey Mobile — Register Compensation Case in the field
|--------------------------------------------------------------------------
| Its own URL and login page, like the VFC and File Tracker mobile apps. The
| login routes sit outside `auth` so a signed-out officer is not bounced to the
| desktop login; RequireLoginOtp still asks for the sign-in code.
*/
Route::middleware(['survey.mobile.enabled'])->prefix('survey-module/mobile')->name('survey-module.mobile.')->group(function () {
    Route::middleware([\App\Http\Middleware\RememberSurveyMobileApp::class])->group(function () {
        // Offline support: keep the app-specific context for the worker and manifest.
        Route::get('/sw.js', [MobileOfflineController::class, 'serviceWorker'])->name('sw');
        Route::get('/manifest.webmanifest', [MobileOfflineController::class, 'manifest'])->name('manifest');
        Route::get('/offline', [MobileOfflineController::class, 'offline'])->name('offline');

        Route::get('/login', [MobileCaseController::class, 'loginForm'])->name('login');
        Route::post('/login', [MobileCaseController::class, 'login'])->middleware('throttle:10,1')->name('login.submit');
        Route::post('/logout', [MobileCaseController::class, 'logout'])->name('logout');

        Route::middleware(['auth'])->group(function () {
            Route::get('/', [MobileCaseController::class, 'index'])->name('index');
            Route::get('/register', [MobileCaseController::class, 'create'])->name('register');
            // Existing farmer on Add farmer, as on the web register (2026-11-15).
            Route::get('/farmer-lookup', [MobileCaseController::class, 'farmerLookup'])->name('farmer-lookup');
            Route::post('/cases', [MobileCaseController::class, 'store'])->name('cases.store');
            Route::get('/cases/{case}', [MobileCaseController::class, 'show'])->name('cases.show');
            Route::post('/cases/{case}/submit', [MobileCaseController::class, 'submit'])->name('cases.submit');

            Route::get('/session', [MobileOfflineController::class, 'session'])->name('session');
            Route::post('/cases/{case}/photos', [MobileOfflineController::class, 'storePhoto'])->name('cases.photos.store');
            Route::get('/cases/{case}/photos/{photo}', [MobileOfflineController::class, 'showPhoto'])->name('cases.photos.show');
            Route::get('/observations', [MobileObservationController::class, 'index'])->name('observations');
            Route::get('/observations/{its}', [MobileObservationController::class, 'show'])->where('its', '(survey|cadastral|private)-[0-9]+')->name('observations.show');
            Route::post('/observations/{its}', [MobileObservationController::class, 'store'])->where('its', '(survey|cadastral|private)-[0-9]+')->name('observations.store');
            // Beacon Number dropdown on the phone (2026-11-15): the same search as the web Survey Plan card.
            Route::get('/beacon-search', [MobileObservationController::class, 'beaconSearch'])->name('beacon-search');
            Route::post('/observations/{its}/traverse',[MobileObservationController::class, 'storeTraverse'])->where('its', '(survey|cadastral|private)-[0-9]+')->name('observations.traverse.store');
            Route::post('/observations/{its}/coordinates',[MobileObservationController::class, 'storeCoordinate'])->where('its', '(survey|cadastral|private)-[0-9]+')->name('observations.coords.store');
            Route::post('/observations/{its}/sketch-plan', [SurveySketchPlanController::class, 'store'])->where('its', '(survey|cadastral|private)-[0-9]+')->name('observations.sketch.store');

            Route::prefix('plots')->name('plots.')->group(function () {
                Route::get('/', [MobilePlotController::class, 'index'])->name('index');
                Route::get('/ops', [MobilePlotController::class, 'ops'])->name('ops');
                Route::get('/ops/{op}', [MobilePlotController::class, 'op'])->where('op', '(capture|pra)-[0-9]+')->name('op');
                Route::post('/ops/{op}/showings', [MobilePlotController::class, 'storeShowing'])->where('op', '(capture|pra)-[0-9]+')->name('showings.store');
                Route::post('/showings/{showing}/photos', [MobilePlotController::class, 'storeShowingPhoto'])->whereNumber('showing')->name('showings.photos.store');
                Route::get('/showing-photos/{photo}', [MobilePlotController::class, 'showingPhoto'])->whereNumber('photo')->name('showings.photos.show');
                Route::get('/checks/new', [MobilePlotController::class, 'createCheck'])->name('checks.create');
                Route::post('/checks', [MobilePlotController::class, 'storeCheck'])->name('checks.store');
                Route::get('/checks/{check}', [MobilePlotController::class, 'check'])->whereNumber('check')->name('checks.show');
                Route::post('/checks/{check}/photos', [MobilePlotController::class, 'storeCheckPhoto'])->whereNumber('check')->name('checks.photos.store');
                Route::get('/check-photos/{photo}', [MobilePlotController::class, 'checkPhoto'])->whereNumber('photo')->name('checks.photos.show');
            });
        });
    });
});
