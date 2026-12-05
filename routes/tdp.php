<?php

use App\Http\Controllers\Gis\TitleDeedPlanController;
use Illuminate\Support\Facades\Route;

/*
| KANGIS → Title Deed Plan Management: the TDP store on the GIS server
| (config/tdp.php → TDP_ROOT_PATH), one folder per Kano LGA.
|
| The plans here are the BACK PAGE of the ST Certificate of Occupancy; the
| front page is produced in KLAES/ST at programmes.certificates.
|
| Access is checked in the controller (tdp.roles: view / manage; Supper Admin
| always passes).
*/
Route::middleware(['auth'])->prefix('gis/title-deed-plans')->name('tdp.')->group(function () {
    Route::get('/', [TitleDeedPlanController::class, 'index'])->name('index');
    Route::get('/reconciliation', [TitleDeedPlanController::class, 'reconciliation'])->name('reconciliation');
    // Plans are streamed through the app; the filesystem path is never exposed.
    Route::get('/file', [TitleDeedPlanController::class, 'file'])->name('file');
    Route::post('/', [TitleDeedPlanController::class, 'store'])->name('store');
});

/*
| GIS → Recommended Site Plan, Physical Planning (user, 2026-12-03: "let's do the template first"). Template only
| for now (sample from the KNUPDA sketch of LKN/RES/RC/82/1504); where it sits in GIS is still to be decided.
*/
Route::middleware(['auth', 'XSS'])->prefix('gis/recommended-site-plan')->name('gis.site-plan.')->group(function () {
    Route::get('/template', [\App\Http\Controllers\Gis\RecommendedSitePlanController::class, 'template'])->name('template');
});

/*
| GIS → GIS Reports: the GIS dashboard (user, 2026-12-04: "nice gis dashboard, with map"). Read-only; the controller
| lets in GIS Reports holders and Super Admins.
*/
Route::middleware(['auth', 'XSS'])->prefix('gis/dashboard')->name('gis-dashboard.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Gis\GisDashboardController::class, 'index'])->name('index');
    Route::get('/map', [\App\Http\Controllers\Gis\GisDashboardController::class, 'map'])->name('map');
});
