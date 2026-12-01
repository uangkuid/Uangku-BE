<?php

namespace App\Http\Middleware;

use App\Helpers\WebAuthCookie;
use App\Http\Resources\BaseResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSRF guard for the routes that read the refresh cookie. It must sit on every
 * such route. The layers, none of which should be relied on alone:
 *
 * 1. the cookie is SameSite=Strict;
 * 2. the cookie is only read when `X-Client-Type: web` is sent, and a custom
 *    header forces a CORS preflight that allows credentials only for the exact
 *    origins in CORS_ALLOWED_ORIGINS (none by default, see config/cors.php);
 * 3. here: the Origin header must be present and on the allowlist.
 *
 * Mobile requests (no client header) pass through: they never read the cookie.
 */
class EnsureWebOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (WebAuthCookie::isWebClient($request) && ! WebAuthCookie::isAllowedOrigin($request)) {
            Log::warning('Rejected a web auth request from a disallowed origin', [
                'origin' => $request->headers->get('Origin'),
            ]);

            // Neither the session nor the cookie is touched.
            return response()->json(new BaseResponse(403, 'Origin not allowed', null), 403);
        }

        return $next($request);
    }
}
