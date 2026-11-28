<?php

/*
|--------------------------------------------------------------------------
| Web client authentication
|--------------------------------------------------------------------------
|
| Clients that send `X-Client-Type: web` receive the refresh token in an
| HttpOnly cookie instead of the response body. See docs/web-auth.md.
|
| The combination is validated at boot (WebAuthCookie::assertValidConfig).
| The cookie lifetime follows `jwt.refresh_token_ttl_days`.
|
*/

return [

    'cookie' => [
        'name' => env('AUTH_WEB_COOKIE_NAME', '__Host-uangku_rt'),

        // Only an explicit false switches Secure off. A blank or mistyped
        // value keeps it on.
        'secure' => ! in_array(env('AUTH_WEB_COOKIE_SECURE', true), [false, 'false', '0', 0], true),

        // Deliberately not configurable through the environment: both are
        // required by the `__Host-` prefix.
        'path' => '/',
        'domain' => null,
    ],

    /*
    | Exact origins (scheme://host[:port]) that may use the refresh cookie on
    | /auth/refresh-token and /auth/logout. Comma separated. Empty means no
    | web client can refresh or log out.
    */
    'allowed_origins' => array_values(array_filter(array_map(
        fn (string $origin): string => rtrim(strtolower(trim($origin)), '/'),
        explode(',', (string) env('AUTH_WEB_ALLOWED_ORIGINS', ''))
    ))),

];
