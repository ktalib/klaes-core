<?php

use App\Http\Controllers\SystemAdmin\ConfigurableEntriesController as Entries;
use Illuminate\Support\Facades\Route;

/*
| System Admin → Configurable Entries: Revenue Items, Bill Formulas, Departments
| & Roles, Deeds Instrument Volume, Valuation → Consent → Registration, Land
| Rates, Logos, Signatories, Cadastral. Access is checked in the controller
| (System Settings role or Super Admin).
|
| The FileNo Prefix & SerialNo and Instrument Registration Pipeline routes below
| are still live but their tabs are withdrawn — see
| ConfigurableEntriesController::HIDDEN_TABS.
*/
Route::middleware(['auth'])->prefix('system-admin/configurable-entries')->name('configurable-entries.')->group(function () {
    Route::get('/', [Entries::class, 'index'])->name('index');
    // Farm Features tab (2026-11-18): the Survey tree catalogue inside this page.
    Route::get('/farm-features', [Entries::class, 'farmFeatures'])->name('farm-features');

    Route::post('/revenue-items', [Entries::class, 'storeRevenueItem'])->name('revenue.store');
    Route::post('/revenue-items/{item}', [Entries::class, 'updateRevenueItem'])->whereNumber('item')->name('revenue.update');
    Route::post('/fee-mappings', [Entries::class, 'saveFeeMapping'])->name('fee-mappings.save');

    Route::post('/bill-formulas', [Entries::class, 'storeBillingType'])->name('billing-types.store');
    Route::post('/bill-formulas/{type}', [Entries::class, 'saveBillingType'])->whereNumber('type')->name('billing-types.update');
    Route::post('/bill-formulas/{type}/items', [Entries::class, 'saveBillingItem'])->whereNumber('type')->name('billing-items.store');
    Route::post('/bill-formulas/{type}/items/{item}', [Entries::class, 'saveBillingItem'])->whereNumber(['type', 'item'])->name('billing-items.update');

    Route::post('/schedules', [Entries::class, 'storeSchedule'])->name('schedules.store');
    Route::post('/schedules/{schedule}', [Entries::class, 'updateSchedule'])->whereNumber('schedule')->name('schedules.update');
    Route::post('/formats', [Entries::class, 'storeFormat'])->name('formats.store');
    Route::post('/formats/{format}', [Entries::class, 'updateFormat'])->whereNumber('format')->name('formats.update');
    Route::post('/formats/{format}/generate', [Entries::class, 'generateSerials'])->whereNumber('format')->name('formats.generate');

    // Serial Initialization: the starting serial for one counter of one register
    // (land | deeds | survey). One-time — the action refuses a locked counter.
    Route::post('/serials/{register}', [Entries::class, 'initializeSerial'])
        ->whereIn('register', array_keys(Entries::SERIAL_REGISTERS))
        ->name('serials.initialize');

    Route::post('/volumes/{type}', [Entries::class, 'updateVolume'])->whereNumber('type')->name('volumes.update');
    // One register (vault) directly: counters, page limit, Unified Register flag (T5).
    Route::post('/registers/{vault}', [Entries::class, 'updateVault'])->whereNumber('vault')->name('volumes.vault');

    Route::post('/pipeline', [Entries::class, 'savePipeline'])->name('pipeline.save');

    // Valuation -> Consent -> Print -> Registration: how hard each hand-off is
    // enforced. Read back by App\Services\DeedsPipelineStatus::gateMode().
    Route::post('/deeds-workflow', [Entries::class, 'saveDeedsWorkflow'])->name('deeds-workflow.save');

    // Logos: one slot per position on a screen or document (config/alaes_logos.php).
    Route::post('/logos/{slot}', [Entries::class, 'saveLogo'])->name('logos.save');
    Route::post('/logos/{slot}/reset', [Entries::class, 'resetLogo'])->name('logos.reset');

    // MLPP-SG (was KNSSGOF) Surveyor Portal branding and contact settings.
    Route::post('/surveyor-portal', [Entries::class, 'saveSurveyorPortalSettings'])->name('surveyor-portal.save');


    // Signatories: the office holders printed on issued documents (Commissioner,
    // Governor, and any further ones added). Rows of signing_officers with no
    // user_id -- see App\Models\LandOfficer::scopeDocumentSignatories().
    Route::post('/signatories', [Entries::class, 'saveSignatory'])->name('signatories.store');
    Route::post('/signatories/{signatory}', [Entries::class, 'saveSignatory'])->whereNumber('signatory')->name('signatories.update');
    Route::post('/signatories/{signatory}/delete', [Entries::class, 'deleteSignatory'])->whereNumber('signatory')->name('signatories.delete');

    // Kano MDAs (kano_mdas): the OP Source = Kano MDAs list and the File Movement
    // External sender list. An MDA an Occupancy Permit names is switched off, not deleted.
    Route::post('/kano-mdas', [Entries::class, 'saveKanoMda'])->name('kano-mdas.store');
    Route::post('/kano-mdas/{mda}', [Entries::class, 'saveKanoMda'])->whereNumber('mda')->name('kano-mdas.update');
    Route::post('/kano-mdas/{mda}/toggle', [Entries::class, 'toggleKanoMda'])->whereNumber('mda')->name('kano-mdas.toggle');
    Route::post('/kano-mdas/{mda}/delete', [Entries::class, 'deleteKanoMda'])->whereNumber('mda')->name('kano-mdas.delete');

    // Survey (CR 30102026, 2026-10-31): sharing ratios, Classmark, land rates, beacon prefixes.
    $surveyLists = ['ratios', 'classmarks', 'land-rates', 'beacon-prefixes', 'survey-types', 'plot-colours'];   // plot-colours: 2026-12-01
    Route::post('/survey/{list}', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'save'])->whereIn('list', $surveyLists)->name('survey.store');
    Route::post('/survey/{list}/{id}', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'save'])->whereIn('list', $surveyLists)->whereNumber('id')->name('survey.update');
    Route::post('/survey/{list}/{id}/toggle', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'toggle'])->whereIn('list', $surveyLists)->whereNumber('id')->name('survey.toggle');
    Route::post('/survey/{list}/{id}/delete', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'delete'])->whereIn('list', $surveyLists)->whereNumber('id')->name('survey.delete');

    // Public Beacon Pool (2026-12-01): the serial the Public beacon numbers start from.
    Route::post('/survey-beacon-start', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'saveBeaconStart'])->name('survey.beacon-start');
    Route::post('/survey-plot-id-start', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'savePlotIdStart'])->name('survey.plot-id-start');

    // Plotting Layer Fields (2026-11-27): the default fields of every plotting layer's Points / Lines / Polygon.
    Route::post('/plotting-fields/{role}', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'savePlottingFields'])
        ->whereIn('role', \App\Services\Survey\PlottingFieldDefaults::ROLES)->name('plotting-fields.save');

    // Survey Versions (2026-11-27): who may create survey map geodatabase versions.
    Route::post('/survey-versions', [\App\Http\Controllers\SystemAdmin\SurveySettingsController::class, 'saveVersionPolicy'])->name('survey-versions.save');

    // Units (CR 30102026 item 34, 2026-11-01): units inside a department, offered on File Movement's Send to.
    Route::post('/units', [\App\Http\Controllers\SystemAdmin\FileMovementUnitsController::class, 'save'])->name('units.store');
    Route::post('/units/{id}', [\App\Http\Controllers\SystemAdmin\FileMovementUnitsController::class, 'save'])->whereNumber('id')->name('units.update');
    Route::post('/units/{id}/toggle', [\App\Http\Controllers\SystemAdmin\FileMovementUnitsController::class, 'toggle'])->whereNumber('id')->name('units.toggle');
    Route::post('/units/{id}/delete', [\App\Http\Controllers\SystemAdmin\FileMovementUnitsController::class, 'delete'])->whereNumber('id')->name('units.delete');

    // Indexing Pay (2026-11-01): the indexing piece-rate card, effective-dated.
    Route::post('/indexing-pay', [\App\Http\Controllers\SystemAdmin\IndexingPaySettingsController::class, 'save'])->name('indexing-pay.save');

    // Cadastral: the official fee sheet's rates and rules, the S.L.N. No. 3 of 1983
    // area schedule, transport bands, numbering, file prefixes / source registries,
    // and who holds each job post. Read back by App\Services\Cadastral\CadastralSettings.
    // Nothing here deletes: schedule rows, bands and officers are switched off.
    Route::post('/cadastral/settings/{group}', [Entries::class, 'saveCadastralSettings'])
        ->whereIn('group', array_keys(Entries::CADASTRAL_SETTING_GROUPS))
        ->name('cadastral.settings');
    Route::post('/cadastral/defaults/{what}', [Entries::class, 'importCadastralDefaults'])
        ->whereIn('what', ['area-schedule', 'transport-bands'])
        ->name('cadastral.defaults');
    Route::post('/cadastral/area-schedule', [Entries::class, 'saveCadastralScheduleRow'])->name('cadastral.schedule.store');
    Route::post('/cadastral/area-schedule/{row}', [Entries::class, 'saveCadastralScheduleRow'])->whereNumber('row')->name('cadastral.schedule.update');
    Route::post('/cadastral/transport-bands', [Entries::class, 'saveCadastralBand'])->name('cadastral.bands.store');
    Route::post('/cadastral/transport-bands/{band}', [Entries::class, 'saveCadastralBand'])->whereNumber('band')->name('cadastral.bands.update');
    Route::post('/cadastral/head-of-unit', [Entries::class, 'saveCadastralHeadOfUnit'])->name('cadastral.head-of-unit');
    Route::post('/cadastral/officers', [Entries::class, 'saveCadastralOfficer'])->name('cadastral.officers.store');
    Route::post('/cadastral/officers/{officer}', [Entries::class, 'saveCadastralOfficer'])->whereNumber('officer')->name('cadastral.officers.update');

    // SPAS Bill Items: the Special Assignment contravention tariff (spa_bill_items).
    // Removed rows are switched off, never deleted -- see App\Services\SpaBillItemTariff.
    Route::post('/spa-bill-items', [Entries::class, 'saveSpaBillItems'])->name('spa-bill-items.save');

    // Bill Settings (KLAES REV-M): a Bill Master type's on/off, accepts-payment and payment methods.
    Route::post('/bill-settings/{code}', [Entries::class, 'saveBillSettingsType'])->where('code', '[a-z_]+')->name('bill-settings.save');

    Route::post('/land-uses',[Entries::class, 'saveLandUse'])->name('land-uses.store');
    Route::post('/land-uses/{landUse}', [Entries::class, 'saveLandUse'])->whereNumber('landUse')->name('land-uses.update');
    Route::post('/districts/{district}/rates', [Entries::class, 'saveDistrictRates'])->whereNumber('district')->name('districts.rates');
    Route::post('/luc-parameters', [Entries::class, 'saveLucParameter'])->name('luc-parameters.store');
    Route::post('/luc-parameters/{parameter}', [Entries::class, 'saveLucParameter'])->whereNumber('parameter')->name('luc-parameters.update');
});
