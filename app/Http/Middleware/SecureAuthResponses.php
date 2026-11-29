<?php

namespace App\Http\Middleware;

use App\Helpers\WebAuthCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response rules for everything under /api/auth. It is prepended to the `api`
 * group so that it also sees the responses of the middleware behind it
 * (throttle, auth:api, EnsureUserIsActive), which never reach a controller.
 *
 * - Nothing under /api/auth may be cached.
 * - A web refresh that is refused drops the refresh cookie, since it is
 *   unusable from then on.
 * - A successful password change or reset drops it too: every session is
 *   revoked, and refreshing with the stale cookie later would be taken for
 *   token reuse and revoke the sessions the user has opened since.
 */
class SecureAuthResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('api/auth/*')) {
            return $response;
        }

        $response->headers->set('Cache-Control', 'no-store');

        if ($this->isRefusedWebRefresh($request, $response) || $this->isRevokingCredentialChange($request, $response)) {
            $response->headers->setCookie(WebAuthCookie::forget());
        }

        return $response;
    }

    /**
     * Keyed on the cookie being present rather than on X-Client-Type, so the
     * client cannot forget to trigger it, while mobile clients (which never
     * hold the cookie) get an unchanged response. The value itself is not used.
     */
    private function isRevokingCredentialChange(Request $request, Response $response): bool
    {
        return $request->is('api/auth/change-password', 'api/auth/reset-password')
            && $response->isSuccessful()
            && WebAuthCookie::read($request) !== null;
    }

    /**
     * Throttling (429) and server errors leave the cookie alone: the session
     * may well still be good. So does a rejected origin, which must not be able
     * to affect the session at all.
     */
    private function isRefusedWebRefresh(Request $request, Response $response): bool
    {
        return $request->is('api/auth/refresh-token')
            && WebAuthCookie::isWebClient($request)
            && WebAuthCookie::isAllowedOrigin($request)
            && in_array($response->getStatusCode(), [401, 403], true);
    }
}
