<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // KLAES-CORE Survey Desktop (2026-11-17): stateless, Sanctum tokens with the desktop-api ability.
            Route::middleware('api')
                ->prefix('api/desktop/v1')
                ->group(base_path('routes/desktop.php'));

            Route::middleware(['web', 'XSS'])
                ->prefix('api/mobile')
                ->group(function () {
                    foreach (glob(base_path('routes/mobile/*.php')) ?: [] as $mobileRouteFile) {
                        require $mobileRouteFile;
                    }
                });

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            Route::middleware('web')
                ->group(base_path('routes/apps.php'));
                
            Route::middleware('web')
                ->group(base_path('routes/apps2.php'));

            Route::middleware('web')
                ->group(base_path('routes/app3.php'));

            Route::middleware('web')
                ->group(base_path('routes/survey_module.php'));

            // GIS bridge (2026-12-03): the Digital Map's endpoints for the KAMMA / KADCA apps' copy of the map, cloned
            // from survey_module.php (so it must load after it), without the 'web' group: GisBridge signs the user in.
            Route::group([], base_path('routes/gis_bridge.php'));

            // Cadastral Department: registry, reports, charting/index cards,
            // plan & description. Separate from the legacy cadastral.* screens.
            Route::middleware('web')
                ->group(base_path('routes/cadastral_module.php'));

            // Cadastral Department workflow (config/cadastral_dept.php); desks linked in the Cadastral sidebar.
            Route::middleware('web')
                ->group(base_path('routes/cadastral_dept.php'));

            Route::middleware('web')
                ->group(base_path('routes/phs.php'));

            Route::middleware('web')
                ->group(base_path('routes/online_legal_search.php'));

            Route::middleware('web')
                ->group(base_path('routes/laas.php'));

            Route::middleware('web')
                ->group(base_path('routes/surveyor_portal.php'));

            Route::middleware('web')
                ->group(base_path('routes/bills_api.php'));

            Route::middleware('web')
                ->group(base_path('routes/land_registration.php'));

            Route::middleware('web')
                ->group(base_path('routes/configurable_entries.php'));

            Route::middleware('web')
                ->group(base_path('routes/vfs.php'));

            // KANGIS → Title Deed Plan Management: the back page of the ST CofO.
            Route::middleware('web')
                ->group(base_path('routes/tdp.php'));

            // PageTyping routes removed — file no longer present

            // Survey's Letter of Grant repeats the Lands routes, so this comes after every route file (CR 03112026 item 10).
            \App\Support\SurveyLandRoutes::mirror();
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });
    }
}
