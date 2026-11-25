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
        Route::post('feature-layers', [DesktopFeatureLayerController::class, 'store'])->middleware('throttle:60,1')->name('feature-layers.store');
        Route::put('feature-layers/{layer}', [DesktopFeatureLayerController::class, 'update'])->whereNumber('layer')->name('feature-layers.update');
        Route::delete('feature-layers/{layer}', [DesktopFeatureLayerController::class, 'destroy'])->whereNumber('layer')->name('feature-layers.destroy');
        Route::post('feature-layers/{layer}/features', [DesktopFeatureLayerController::class, 'storeFeature'])->whereNumber('layer')->middleware('throttle:240,1')->name('feature-layers.features.store');
        Route::post('layer-features/{feature}', [DesktopFeatureLayerController::class, 'updateFeature'])->whereNumber('feature')->name('feature-layers.features.update');
        Route::delete('layer-features/{feature}', [DesktopFeatureLayerController::class, 'destroyFeature'])->whereNumber('feature')->name('feature-layers.features.destroy');
        Route::get('layer-features/{feature}/attachment/{field}', [DesktopFeatureLayerController::class, 'attachment'])->whereNumber('feature')->where('field', '[A-Za-z][A-Za-z0-9_]*')->name('feature-layers.attachment');
        // Plotting layers, representations, a layer's default display, and each person's layer settings (2026-11-24, as on the web).
        Route::post('feature-layers/{layer}/plot', [DesktopFeatureLayerController::class, 'plot'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.plot');
        Route::put('feature-layers/{layer}/representation', [DesktopFeatureLayerController::class, 'saveRepresentation'])->whereNumber('layer')->name('feature-layers.representation');
        Route::post('feature-layers/{layer}/representation/assign', [DesktopFeatureLayerController::class, 'assignRule'])->whereNumber('layer')->middleware('throttle:60,1')->name('feature-layers.representation.assign');
        Route::put('feature-layers/{layer}/display', [DesktopFeatureLayerController::class, 'saveDisplay'])->whereNumber('layer')->name('feature-layers.display');
        Route::get('map-settings', [\App\Http\Controllers\Survey\MapLayerSettingsController::class, 'index'])->name('map-settings.index');
        Route::put('map-settings/{key}', [\App\Http\Controllers\Survey\MapLayerSettingsController::class, 'update'])->where('key', '[A-Za-z0-9_.:\-]{1,80}')->middleware('throttle:240,1')->name('map-settings.update');
        Route::get('feature-domains', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'index'])->name('feature-domains.index');
        Route::get('feature-domains/values', [\App\Http\Controllers\Survey\FeatureDomainController::class, 'values'])->middleware('throttle:240,1')->name('feature-domains.values');
        // The Kano GIS reference layers' attribute tables, every row a page at a time (Kunle, 2026-11-23).
        Route::get('gis-tables/{layer}', [\App\Http\Controllers\Survey\GisTablesController::class, 'index'])->where('layer', '[a-z-]+')->middleware('throttle:240,1')->name('gis-tables');
        Route::get('gis-tables/{layer}/preview', [\App\Http\Controllers\Survey\GisTablesController::class, 'preview'])->where('layer', '[a-z-]+')->middleware('throttle:120,1')->name('gis-tables.preview');
        Route::get('gis-tables/{layer}/{fid}', [\App\Http\Controllers\Survey\GisTablesController::class, 'feature'])->where('layer', '[a-z-]+')->whereNumber('fid')->middleware('throttle:240,1')->name('gis-tables.feature');
    });
});
