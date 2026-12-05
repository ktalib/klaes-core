<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * GIS bridge (user, 2026-12-03): a request from the KAMMA / KADCA app server for its copy of the Digital Map.
 *
 * Accepted only from this machine, signed with the app's key (config/gis_bridge.php):
 *   X-Gis-Bridge-App   kamma | kadca
 *   X-Gis-Bridge-User  the KLAES user id signed in to that app
 *   X-Gis-Bridge-Ts    unix time
 *   X-Gis-Bridge-Sig   hex HMAC-SHA256 of "app|user|ts|METHOD|path-with-query" with the app's key
 * The request then runs as that user, stateless (array session), with its map area forced to the app's own area,
 * so it can only reach that department's layers (GisAreas).
 */
class GisBridge
{
    public function handle(Request $request, Closure $next)
    {
        if (! in_array($request->ip(), (array) config('gis_bridge.allowed_ips', []), true)) {
            abort(403, 'GIS bridge: not from this server.');
        }

        $app = strtolower((string) $request->header('X-Gis-Bridge-App', ''));
        $cfg = config('gis_bridge.apps.' . $app);
        $secret = (string) ($cfg['secret'] ?? '');
        abort_if(! $cfg || strlen($secret) < 32, 403, 'GIS bridge: unknown app.');

        $userId = (string) $request->header('X-Gis-Bridge-User', '');
        $ts = (string) $request->header('X-Gis-Bridge-Ts', '');
        abort_unless(ctype_digit($userId) && ctype_digit($ts) && abs(time() - (int) $ts) <= (int) config('gis_bridge.max_skew', 120), 403, 'GIS bridge: bad or stale signature.');

        // The path as the app asked for it: /gis-bridge/<map path>?<query>.
        $target = '/' . ltrim($request->path(), '/') . ($request->getQueryString() !== null ? '?' . $request->getQueryString() : '');
        $want = hash_hmac('sha256', implode('|', [$app, $userId, $ts, strtoupper($request->method()), $target]), $secret);
        abort_unless(hash_equals($want, (string) $request->header('X-Gis-Bridge-Sig', '')), 403, 'GIS bridge: bad or stale signature.');

        $user = User::find((int) $userId);
        abort_unless($user && (int) ($user->is_active ?? 1) === 1, 403, 'GIS bridge: user not found or inactive.');

        // Stateless: no cookie, no CSRF; an in-memory session for code that asks for one.
        config(['session.driver' => 'array']);
        Auth::onceUsingId($user->id);
        Auth::shouldUse('web');

        // The app's own map only.
        $area = (string) $cfg['area'];
        $request->headers->set('X-GIS-Area', $area);
        $request->attributes->set('gis_bridge', $area);

        return $next($request);
    }
}
