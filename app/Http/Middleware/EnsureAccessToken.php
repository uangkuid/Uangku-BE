<?php

namespace App\Http\Middleware;

use App\Enums\TokenType;
use App\Http\Resources\BaseResponse;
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
 */
class EnsureAccessToken
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            // Inspect the very token the guard authenticated with.
            $payload = auth('api')->payload();
            $type = $payload->get('typ');
            $version = $payload->get('tv');
        } catch (JWTException) {
            $type = null;
            $version = null;
        }

        $user = auth('api')->user();
        $current = (int) ($user?->token_version ?? 1);

        if ($type !== TokenType::Access->value || ! is_int($version) || $version !== $current) {
            return response()->json(new BaseResponse(401, 'Unauthenticated.', null), 401);
        }

        return $next($request);
    }
}
