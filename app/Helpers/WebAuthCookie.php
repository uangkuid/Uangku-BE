<?php

namespace App\Helpers;

use App\Exceptions\ConfigurationException;

/**
 * Refresh-token transport for the web client. See docs/web-auth.md.
 */
class WebAuthCookie
{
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
}
