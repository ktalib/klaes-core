<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class DisableWhenSurveyMobileAppsDisabled
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('survey_mobile.enabled', false), 404);

        return $next($request);
    }
}
