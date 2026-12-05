<?php

/*
| GIS bridge (user, 2026-12-03): the Digital Map's own endpoints, for the KAMMA / KADCA apps' copy of the map.
| Every KLAES route the map's script calls (config('gis_bridge.paths'), under survey-module/survey-plans/) is
| cloned here under /gis-bridge/... with the same controller, parameters and constraints, so the list stays in
| step with KLAES by itself. Loaded by RouteServiceProvider after survey_module.php, without the 'web' group:
| App\Http\Middleware\GisBridge signs the user in (stateless) and keeps the request to the app's map area.
*/

use Illuminate\Support\Facades\Route;

$bridgeStack = [\App\Http\Middleware\GisBridge::class, \Illuminate\Session\Middleware\StartSession::class, \Illuminate\Routing\Middleware\SubstituteBindings::class];
$pattern = (string) config('gis_bridge.paths');
if ($pattern === '') {
    return;   // config not (re)cached yet: no bridge, never a broken app
}

foreach (iterator_to_array(app('router')->getRoutes()) as $route) {
    $uri = $route->uri();
    if (! preg_match($pattern, $uri)) {
        continue;
    }
    $clone = Route::match($route->methods(), 'gis-bridge/' . $uri, $route->getAction('uses'))
        ->middleware($bridgeStack)
        ->where($route->wheres);
    if ($route->getName()) {
        $clone->name('gis-bridge.' . $route->getName());
    }
}

// What the copied map page needs from KLAES (the user's name, Super Admin, plot colours, the area's label).
Route::get('gis-bridge/page-config', [\App\Http\Controllers\Survey\GisBridgeController::class, 'config'])
    ->middleware($bridgeStack)->name('gis-bridge.page-config');
