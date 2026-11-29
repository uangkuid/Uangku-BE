<?php

namespace App\Helpers;

use App\Exceptions\ConfigurationException;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Refresh-token transport for the web client: an HttpOnly cookie that
 * JavaScript cannot read. The only place that reads, sets or expires it.
 * See docs/web-auth.md.
 *
 * The cookie value is the signed refresh JWT as-is. Do NOT add EncryptCookies
 * to the `api` group: it would fail to decrypt this value and silently replace
 * it with null, so every web refresh would end in a 401 with no error logged.
 *
 * Attach the returned cookie to the response itself. Cookie::queue() does
 * nothing here, as the `api` group has no AddQueuedCookiesToResponse.
 */
class WebAuthCookie
{
    public const CLIENT_HEADER = 'X-Client-Type';

    private const WEB_CLIENT = 'web';

    /**
     * Whether the caller asked for the cookie transport. This only selects how
     * the refresh token travels: never use it for an authorization decision.
     */
    public static function isWebClient(Request $request): bool
    {
        return strtolower(trim((string) $request->headers->get(self::CLIENT_HEADER))) === self::WEB_CLIENT;
    }

    /**
     * Whether the Origin header is present and exactly matches the allowlist.
     */
    public static function isAllowedOrigin(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        return $origin !== null && in_array($origin, (array) config('auth_web.allowed_origins'), true);
    }

    public static function read(Request $request): ?string
    {
        // Not $request->cookie(): a crafted `name[]=` cookie yields an array.
        $value = $request->cookies->all()[config('auth_web.cookie.name')] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function make(#[SensitiveParameter] string $refreshToken): Cookie
    {
        $lifetime = (int) config('jwt.refresh_token_ttl_days') * 86400;

        // Real time on purpose: Symfony derives Max-Age from time().
        return self::build($refreshToken, time() + $lifetime);
    }

    /**
     * A cookie that makes the browser drop the stored one (Max-Age=0).
     */
    public static function forget(): Cookie
    {
        return self::build(null, 1);
    }

    /**
     * Reject a cookie or origin configuration that browsers would silently
     * refuse (the web client would just never stay logged in) or that would
     * weaken the origin check.
     *
     * @throws ConfigurationException
     */
    public static function assertValidConfig(): void
    {
        $name = (string) config('auth_web.cookie.name');
        $secure = config('auth_web.cookie.secure') === true;

        // PHP rewrites dots and spaces in incoming cookie names, so such a
        // cookie could be set but never read back.
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new ConfigurationException(
                'AUTH_WEB_COOKIE_NAME must be non-empty and contain only letters, digits, "_" and "-".'
            );
        }

        // Browsers match the prefixes case-insensitively.
        if (stripos($name, '__Host-') === 0 && (
            ! $secure
            || config('auth_web.cookie.path') !== '/'
            || ! empty(config('auth_web.cookie.domain'))
        )) {
            throw new ConfigurationException(
                "Cookie \"{$name}\" uses the __Host- prefix, which requires AUTH_WEB_COOKIE_SECURE=true, "
                .'path "/" and no domain. For local development over http, use a name without the prefix.'
            );
        }

        if (stripos($name, '__Secure-') === 0 && ! $secure) {
            throw new ConfigurationException(
                "Cookie \"{$name}\" uses the __Secure- prefix, which requires AUTH_WEB_COOKIE_SECURE=true."
            );
        }

        foreach ((array) config('auth_web.allowed_origins') as $origin) {
            // No wildcards, no paths, and never the literal "null" origin that
            // sandboxed documents send.
            if (! preg_match('#^https?://[^/\s*?\#@]+$#', $origin)) {
                throw new ConfigurationException(
                    "AUTH_WEB_ALLOWED_ORIGINS contains \"{$origin}\", expected scheme://host[:port]."
                );
            }
        }
    }

    private static function build(#[SensitiveParameter] ?string $value, int $expiresAt): Cookie
    {
        // Built directly rather than with the cookie() helper, which would fill
        // in the domain and other attributes from the session config.
        return new Cookie(
            name: config('auth_web.cookie.name'),
            value: $value,
            expire: $expiresAt,
            path: config('auth_web.cookie.path'),
            domain: config('auth_web.cookie.domain'),
            secure: config('auth_web.cookie.secure'),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }
}
