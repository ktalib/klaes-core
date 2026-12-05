<?php

/*
 * KLAES-CORE Survey Desktop API (user, 2026-11-17; plan docs/plans/KLAES_SURVEY_DESKTOP_PLAN.md section 5).
 * Loaded by RouteServiceProvider under /api/desktop/v1 with the 'api' middleware group (stateless, JSON).
 */

use App\Http\Controllers\Api\Desktop\DesktopAuthController;
use App\Http\Controllers\Api\Desktop\DesktopDataController;
use App\Http\Controllers\Api\Desktop\DesktopFeatureLayerController;
use App\Http\Controllers\Api\Desktop\DesktopMapController;
use App\Http\Controllers\Api\Desktop\DesktopPlottingController;
use Illuminate\Support\Facades\Route;

Route::name('desktop.')->group(function () {
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('auth/login', [DesktopAuthController::class, 'login'])->name('login');
        Route::post('auth/verify', [DesktopAuthController::class, 'verify'])->name('verify');
        Route::post('auth/resend', [DesktopAuthController::class, 'resend'])->name('resend');
    });

    Route::middleware(['auth:sanctum', \App\Http\Middleware\DesktopToken::class])->group(function () {
        Route::post('auth/logout', [DesktopAuthController::class, 'logout'])->name('logout');
        Route::get('me', [DesktopAuthController::class, 'me'])->name('me');
        Route::get('plans', [DesktopDataController::class, 'plans'])->name('plans');
        Route::get('plans/{plan}', [DesktopDataController::class, 'show'])->whereNumber('plan')->name('plans.show');
        Route::get('plans/{plan}/file', [DesktopDataController::class, 'file'])->whereNumber('plan')->name('plans.file');
        // The map's Layout View, saved per plan (user, 2026-11-25), shared with the web map.
        Route::get('plans/{plan}/layout', [DesktopDataController::class, 'layout'])->whereNumber('plan')->name('plans.layout');
        Route::put('plans/{plan}/layout', [DesktopDataController::class, 'saveLayout'])->whereNumber('plan')->middleware('throttle:120,1')->name('plans.layout.save');
        Route::get('beacons/search', [DesktopDataController::class, 'searchBeacons'])->middleware('throttle:120,1')->name('beacons.search');
        Route::get('register/beacons', [DesktopDataController::class, 'register'])->name('register');
        // The Kano map data, for a PC without its own copy (user, 2026-11-18: as on the web). Range reads, so no low throttle.
        Route::get('map/layers', [DesktopMapController::class, 'layers'])->name('map.layers');
        Route::get('gis/{file}', [DesktopMapController::class, 'gis'])->where('file', '[a-z_]+')->withoutMiddleware('throttle:api')->middleware('throttle:3000,1')->name('map.gis');
        // Digital Plotting from the app (user, 2026-11-18): the form's lists, and Plot and Send.
        Route::get('lookups/digital-plotting', [DesktopPlottingController::class, 'lookups'])->name('plotting.lookups');
        Route::post('plans/digital', [DesktopPlottingController::class, 'store'])->middleware('throttle:30,1')->name('plotting.store');
        // Feature layers and domains, as on the web maps (2026-11-23): the same controller, signed in with the desktop token.
        Route::get('feature-layers', [DesktopFeatureLayerController::class, 'index'])->name('feature-layers.index');
        // e-Charting plot form (desktop 0.4.11, as on the web): Beacon Control Name, and an MLS file's KANGIS / New KANGIS.
        Route::get('feature-layers/control-beacons', [DesktopFeatureLayerController::class, 'controlBeacons'])->middleware('throttle:240,1')->name('feature-layers.control-beacons');
        Route::get('feature-layers/file-links', [DesktopFeatureLayerController::class, 'fileLinks'])->middleware('throttle:240,1')->name('feature-layers.file-links');
        Route::post('feature-layers', [DesktopFeatureLayerController::class, 'store'])->middleware('throttle:60,1')->name('feature-layers.store');
        Route::put('feature-layers/{layer}', [DesktopFeatureLayerController::class, 'update'])->whereNumber('layer')->name('feature-layers.update');
        Route::delete('feature-layers/{layer}', [DesktopFeatureLayerController::class, 'destroy'])->whereNumber('layer')->name('feature-layers.destroy');
        Route::get('feature-layers/{layer}/field-values', [DesktopFeatureLayerController::class, 'fieldValues'])->whereNumber('layer')->middleware('throttle:120,1')->name('feature-layers.field-values');   // Symbology > Add All Values (2026-11-30)
        Route::get('feature-layers/{layer}/area', [DesktopFeatureLayerController::class, 'area'])->whereNumber('layer')->middleware('throttle:600,1')->name('feature-layers.area');
        Route::get('feature-layers/{layer}/sheet-plots', [DesktopFeatureLayerController::class, 'sheetPlots'])->whereNumber('layer')->middleware('throttle:120,1')->name('feature-layers.sheet-plots');   // e-Charting Sheet Directory › Select its plots
        Route::post('feature-layers/{layer}/features', [DesktopFeatureLayerController::class, 'storeFeature'])->whereNumber('layer')->middleware('throttle:240,1')->name('feature-layers.features.store');
        // Attribute table, phase 3 + Data Catalog Import (2026-11-27), as on the web.
        Route::post('feature-layers/{layer}/features/bulk', [DesktopFeatureLayerController::class, 'bulkFeatures'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.features.bulk');
        Route::delete('feature-layers/{layer}/fields/{field}', [DesktopFeatureLayerController::class, 'deleteField'])->whereNumber('layer')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('feature-layers.fields.destroy');
        Route::post('feature-layers/import', [DesktopFeatureLayerController::class, 'import'])->middleware('throttle:20,1')->name('feature-layers.import');
        Route::post('layer-features/{feature}', [DesktopFeatureLayerController::class, 'updateFeature'])->whereNumber('feature')->name('feature-layers.features.update');        Route::delete('layer-features/{feature}', [DesktopFeatureLayerController::class, 'destroyFeature'])->whereNumber('feature')->name('feature-layers.features.destroy');
        Route::get('layer-features/{feature}/attachment/{field}', [DesktopFeatureLayerController::class, 'attachment'])->whereNumber('feature')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('feature-layers.attachment');
        // The 18 cadastral sheets, one layer each (web 2026-12-02; desktop 2026-12-03): the list, and each sheet's tiles.
        Route::get('sheet-tiles/index.json', [\App\Http\Controllers\Survey\GisTilesController::class, 'sheetIndex'])->name('sheet-tiles.info');
        Route::get('sheet-tiles/{sheet}/{z}/{x}/{y}.webp', [\App\Http\Controllers\Survey\GisTilesController::class, 'sheetTile'])->where('sheet', '[a-z0-9-]+')->whereNumber(['z', 'x', 'y'])
            ->withoutMiddleware('throttle:api')->middleware('throttle:6000,1')->name('sheet-tiles');
        // Overlap Report on a plot (web 2026-12-01; desktop catch-up 2026-12-03): its overlaps, the Yes / No kept, the sheet.
        Route::get('layer-features/{feature}/overlaps', [\App\Http\Controllers\Survey\PlotOverlapController::class, 'show'])->whereNumber('feature')->middleware('throttle:240,1')->name('overlap-reports.check');
        Route::post('layer-features/{feature}/overlap-report', [\App\Http\Controllers\Survey\PlotOverlapController::class, 'store'])->whereNumber('feature')->middleware('throttle:60,1')->name('overlap-reports.store');
        Route::get('overlap-reports/{report}', [\App\Http\Controllers\Survey\PlotOverlapController::class, 'sheet'])->whereNumber('report')->name('overlap-reports.sheet');
        // Plotting layers, representations, a layer's default display, and each person's layer settings (2026-11-24, as on the web).
        Route::post('feature-layers/{layer}/plot', [DesktopFeatureLayerController::class, 'plot'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.plot');
        Route::put('feature-layers/{layer}/representation', [DesktopFeatureLayerController::class, 'saveRepresentation'])->whereNumber('layer')->name('feature-layers.representation');
        Route::post('feature-layers/{layer}/representation/assign', [DesktopFeatureLayerController::class, 'assignRule'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.representation.assign');
        Route::put('feature-layers/{layer}/display', [DesktopFeatureLayerController::class, 'saveDisplay'])->whereNumber('layer')->name('feature-layers.display');
        Route::get('map-settings', [\App\Http\Controllers\Survey\MapLayerSettingsController::class, 'index'])->name('map-settings.index');
        Route::put('map-settings/{key}', [\App\Http\Controllers\Survey\MapLayerSettingsController::class, 'update'])->where('key', '[A-Za-z0-9_.:\-]{1,80}')->middleware('throttle:240,1')->name('map-settings.update');
        Route::get('feature-domains', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'index'])->name('feature-domains.index');
        Route::get('feature-domains/values', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'values'])->middleware('throttle:240,1')->name('feature-domains.values');
        // The Site Plan (Sketch) form's File No. backfill (web 2026-12-04/05; desktop 2026-12-05), on the JSI PP map.
        Route::get('site-plan/file', [\App\Http\Controllers\Gis\RecommendedSitePlanController::class, 'file'])->middleware('throttle:120,1')->name('site-plan.file');
        // The Kano GIS reference layers' attribute tables, every row a page at a time (Kunle, 2026-11-23).
        Route::get('gis-tables/{layer}', [\App\Http\Controllers\Survey\GisTablesController::class, 'index'])->where('layer', '[a-z-]+')->middleware('throttle:240,1')->name('gis-tables');
        Route::get('gis-tables/{layer}/preview', [\App\Http\Controllers\Survey\GisTablesController::class, 'preview'])->where('layer', '[a-z-]+')->middleware('throttle:120,1')->name('gis-tables.preview');
        // Data Driven Pages (desktop 0.3.8, 2026-11-26): the page list of an index layer and each page's row + shape.
        Route::get('gis-tables/{layer}/pages', [\App\Http\Controllers\Survey\GisTablesController::class, 'pages'])->where('layer', '[a-z-]+')->middleware('throttle:60,1')->name('gis-tables.pages');
        Route::get('gis-tables/{layer}/rows', [\App\Http\Controllers\Survey\GisTablesController::class, 'rows'])->where('layer', '[a-z-]+')->middleware('throttle:240,1')->name('gis-tables.rows');
        Route::get('gis-tables/{layer}/{fid}', [\App\Http\Controllers\Survey\GisTablesController::class, 'feature'])->where('layer', '[a-z-]+')->whereNumber('fid')->middleware('throttle:240,1')->name('gis-tables.feature');
        // Catalog > Database Connections (2026-11-27, as on the web; docs/plans/SURVEY_SDE_VERSIONING_PLAN.md phase 1). Same
        // controller: each user's saved connections, read on the KLAES server. A password not saved comes in X-GDB-Password.
        Route::prefix('gdb')->name('gdb.')->controller(\App\Http\Controllers\Survey\GdbConnectionController::class)->group(function () {
            Route::get('connections', 'index')->name('connections.index');
            Route::post('connections/databases', 'databases')->middleware('throttle:30,1')->name('connections.databases');
            Route::post('connections', 'store')->middleware('throttle:30,1')->name('connections.store');
            Route::put('connections/{id}', 'update')->whereNumber('id')->middleware('throttle:30,1')->name('connections.update');
            Route::delete('connections/{id}', 'destroy')->whereNumber('id')->name('connections.destroy');
            Route::get('connections/{id}/catalog', 'catalog')->whereNumber('id')->middleware('throttle:60,1')->name('connections.catalog');
            Route::get('connections/{id}/features', 'features')->whereNumber('id')->middleware('throttle:60,1')->name('connections.features');
            Route::get('connections/{id}/versions', 'versions')->whereNumber('id')->name('connections.versions');
            Route::put('connections/{id}/version', 'setVersion')->whereNumber('id')->name('connections.version');
            // Versions, edits, Reconcile / Post and KLAES-made classes on an enterprise geodatabase (2026-11-28, as the web's).
            Route::post('connections/{id}/versions', 'createVersion')->whereNumber('id')->middleware('throttle:30,1')->name('connections.versions.store');
            Route::delete('connections/{id}/versions', 'deleteVersion')->whereNumber('id')->middleware('throttle:30,1')->name('connections.versions.destroy');
            Route::post('connections/{id}/edits', 'edits')->whereNumber('id')->middleware('throttle:240,1')->name('connections.edits');
            Route::get('connections/{id}/reconcile', 'reconcilePreview')->whereNumber('id')->middleware('throttle:60,1')->name('connections.reconcile.preview');
            Route::post('connections/{id}/reconcile', 'reconcile')->whereNumber('id')->middleware('throttle:30,1')->name('connections.reconcile');
            Route::post('connections/{id}/klaes-datasets', 'storeKlaesDataset')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-datasets.store');
            Route::delete('connections/{id}/klaes-datasets', 'destroyKlaesDataset')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-datasets.destroy');
            Route::post('connections/{id}/klaes-classes', 'storeKlaesClass')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-classes.store');
            Route::delete('connections/{id}/klaes-classes', 'destroyKlaesClass')->whereNumber('id')->middleware('throttle:30,1')->name('connections.klaes-classes.destroy');
            Route::get('klaes/versions', 'klaesVersions')->name('klaes.versions');
            Route::get('connections/{id}/admin', 'admin')->whereNumber('id')->middleware('throttle:30,1')->name('connections.admin');
            Route::get('datasets', 'datasets')->name('datasets.index');
            Route::post('datasets', 'storeDataset')->middleware('throttle:30,1')->name('datasets.store');
        });
        // Versioning (phase 2, 2026-11-27), as on the web.
        Route::prefix('gdb')->name('gdb.')->controller(\App\Http\Controllers\Survey\GdbVersionController::class)->group(function () {
            Route::get('versions', 'list')->name('versions.index');
            Route::post('versions', 'create')->middleware('throttle:30,1')->name('versions.store');
            Route::get('versions/people', 'people')->middleware('throttle:120,1')->name('versions.people');   // Version for (Super Admin, 2026-11-30)
            Route::put('versions/{id}', 'updateVersion')->whereNumber('id')->name('versions.update');
            Route::delete('versions/{id}', 'remove')->whereNumber('id')->name('versions.destroy');
            Route::post('versions/{id}/layers/{layer}/features', 'storeVersionFeature')->whereNumber('id')->whereNumber('layer')->middleware('throttle:240,1')->name('versions.features.store');
            Route::post('versions/{id}/features/{fid}', 'updateVersionFeature')->whereNumber('id')->where('fid', '-?[0-9]+')->middleware('throttle:240,1')->name('versions.features.update');
            Route::delete('versions/{id}/features/{fid}', 'destroyVersionFeature')->whereNumber('id')->where('fid', '-?[0-9]+')->name('versions.features.destroy');
            Route::post('versions/{id}/reconcile', 'reconcile')->whereNumber('id')->middleware('throttle:30,1')->name('versions.reconcile');
            Route::post('versions/{id}/post', 'post')->whereNumber('id')->middleware('throttle:30,1')->name('versions.post');
            Route::get('versions/{id}/conflicts', 'conflicts')->whereNumber('id')->name('versions.conflicts');
            Route::post('versions/{id}/conflicts/{conflict}', 'resolve')->whereNumber('id')->whereNumber('conflict')->name('versions.resolve');
            Route::get('versions/{id}/changes', 'changes')->whereNumber('id')->name('versions.changes');
            Route::post('layers/{layer}/register', 'register')->whereNumber('layer')->name('layers.register');
            Route::post('datasets/register', 'registerDataset')->name('datasets.register');
            Route::delete('datasets/register', 'registerDataset')->name('datasets.unregister');
            Route::delete('layers/{layer}/register', 'unregister')->whereNumber('layer')->name('layers.unregister');
            // Gaps closed + phase 4 (2026-11-27): pictures in a version, Field Calculator in a version, historical
            // markers, Compress, Manage (editor tracking, privileges), replicas.
            Route::get('versions/{id}/features/{fid}/attachment/{field}', 'versionAttachment')->whereNumber('id')->where('fid', '-?[0-9]+')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('versions.attachment');
            Route::post('versions/{id}/layers/{layer}/features/bulk', 'bulkVersionFeatures')->whereNumber('id')->whereNumber('layer')->middleware('throttle:60,1')->name('versions.features.bulk');
            Route::get('historical', 'markers')->name('historical.index');
            Route::post('historical', 'storeMarker')->middleware('throttle:30,1')->name('historical.store');
            Route::delete('historical/{marker}', 'destroyMarker')->whereNumber('marker')->name('historical.destroy');
            Route::post('compress', 'compress')->middleware('throttle:6,1')->name('compress');
            Route::put('layers/{layer}/tracking', 'tracking')->whereNumber('layer')->name('layers.tracking');
            Route::get('layers/{layer}/privileges', 'privileges')->whereNumber('layer')->name('layers.privileges');
            Route::put('layers/{layer}/privileges', 'setPrivileges')->whereNumber('layer')->name('layers.privileges.update');
            Route::put('layers/{layer}/access', 'access')->whereNumber('layer')->name('layers.access');
            Route::get('users', 'users')->middleware('throttle:60,1')->name('users');
            Route::get('replicas', 'replicaList')->name('replicas.index');
            Route::post('replicas', 'createReplica')->middleware('throttle:20,1')->name('replicas.store');
            Route::get('replicas/{id}/data', 'replicaData')->whereNumber('id')->middleware('throttle:30,1')->name('replicas.data');
            // Pictures in replicas (2026-11-27): the pictures zipped, and a new picture sent back before Synchronize.
            Route::get('replicas/{id}/pictures', 'replicaPictures')->whereNumber('id')->middleware('throttle:30,1')->name('replicas.pictures');
            Route::post('replicas/{id}/pictures', 'replicaPicture')->whereNumber('id')->middleware('throttle:600,1')->name('replicas.pictures.store');
            Route::post('replicas/{id}/synchronize', 'synchronize')->whereNumber('id')->middleware('throttle:20,1')->name('replicas.synchronize');
            Route::delete('replicas/{id}', 'unregisterReplica')->whereNumber('id')->name('replicas.destroy');
            Route::get('admin', 'admin')->name('admin');
        });
    });
});
