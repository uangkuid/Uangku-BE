<?php

namespace App\Http\Middleware;

use App\Enums\TokenType;
use App\Http\Resources\BaseResponse;
use App\Services\UserSession\UserSessionService;
use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The JWT guard accepts any token signed with our secret, so on its own it
 * cannot tell a refresh token from an access token. This middleware must sit
 * next to every `auth:api` and only lets `typ: access` through. Tokens
 * without a `typ` claim are rejected as well.
 *
 * It also ends access tokens issued before the user's credentials last changed: every token
 * carries the user's token_version as `tv`, and a password change or reset bumps it
 * (User::revokeAccessTokens()), so an access token from another device stops working at once
 * instead of at expiry.
 *
 * The same goes for a signed-out device: the token names its session in `sid`, and only an
 * active session is let through.
 */
class EnsureAccessToken
{
    /** Request attribute holding the `sid` of the session that made the request. */
    public const SESSION_ID = 'session_id';

    public function __construct(private UserSessionService $userSessionService) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            // Inspect the very token the guard authenticated with.
            $payload = auth('api')->payload();
            $type = $payload->get('typ');
            $version = $payload->get('tv');
            $sessionId = $payload->get('sid');
        } catch (JWTException) {
            $type = null;
            $version = null;
            $sessionId = null;
        }

        $user = auth('api')->user();

        if (
            $user === null
            || $type !== TokenType::Access->value
            || ! is_int($version)
            || $version !== (int) ($user->token_version ?? 1)
            || ! is_string($sessionId)
            || ! $this->userSessionService->useSession($user, $sessionId)
        ) {
            return response()->json(new BaseResponse(401, 'Unauthenticated.', null), 401);
        }

        $request->attributes->set(self::SESSION_ID, $sessionId);

        return $next($request);
    }
}
