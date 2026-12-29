<?php

namespace App\Helpers;

use App\Enums\TokenType;
use App\Models\User;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenInvalidException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPOpenSourceSaver\JWTAuth\Payload;
use PHPOpenSourceSaver\JWTAuth\Token;
use SensitiveParameter;

class TokenHelper
{
    /**
     * Issue an access token (`typ: access`) of one session. EnsureAccessToken only accepts it
     * while that session is active.
     */
    public static function generateAccessToken(User $user, string $sessionId): string
    {
        return self::issue($user, ['sid' => $sessionId]);
    }

    /**
     * Issue a long-lived refresh token (`typ: refresh`). `sid` names the session it belongs to.
     */
    public static function generateRefreshToken(User $user, ?string $sessionId = null): string
    {
        $ttlDays = (int) config('jwt.refresh_token_ttl_days');

        return self::issue($user, array_filter([
            'typ' => TokenType::Refresh->value,
            'exp' => now()->addDays($ttlDays)->timestamp,
            'sid' => $sessionId,
        ]));
    }

    /**
     * Inline claims are merged after JWTSubject::getJWTCustomClaims() (see
     * JWT::getClaimsArray), so a `typ` here wins over the access default.
     *
     * @param  array<string, mixed>  $claims
     */
    private static function issue(User $user, array $claims): string
    {
        try {
            // Decoding a token leaves its claims in the payload factory.
            JWTAuth::factory()->emptyClaims();

            return JWTAuth::claims($claims)->fromUser($user);
        } finally {
            // JWTAuth keeps inline claims on the instance, and its payload factory keeps
            // every claim of the last token. Without both resets the next token issued
            // through them would carry `sid` too.
            JWTAuth::claims([]);
            JWTAuth::factory()->emptyClaims();
        }
    }

    /**
     * Verify signature, expiry and token type.
     *
     * The blacklist is deliberately NOT consulted: refresh-token reuse
     * detection has to recognise a token that was already rotated (and thus
     * blacklisted). Callers must check isBlacklisted() themselves.
     *
     * @throws JWTException TokenExpiredException when expired, otherwise invalid
     */
    public static function decode(#[SensitiveParameter] string $token, TokenType $type): Payload
    {
        $payload = JWTAuth::manager()->decode(new Token($token), false);

        if ($payload->get('typ') !== $type->value) {
            throw new TokenInvalidException('Unexpected token type');
        }

        return $payload;
    }

    public static function isBlacklisted(Payload $payload): bool
    {
        return JWTAuth::manager()->getBlacklist()->has($payload);
    }

    /**
     * Put a still-valid token on the blacklist.
     *
     * @throws JWTException
     */
    public static function invalidate(#[SensitiveParameter] string $token): void
    {
        try {
            JWTAuth::setToken($token)->invalidate();
        } finally {
            JWTAuth::unsetToken();
        }
    }
}
