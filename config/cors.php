<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Without CORS_ALLOWED_ORIGINS this is Laravel's default: any origin, never
| with credentials, so no browser can send the refresh cookie cross-origin.
|
| CORS_ALLOWED_ORIGINS lists the web clients served on another origin of the
| same site (for example https://app.uangku.id calling https://uangku.id/api,
| or http://localhost:5173 calling http://localhost:8000). Only those exact
| origins may then send credentials. See docs/web-auth.md §7.
|
*/

$credentialedOrigins = array_values(array_filter(array_map(
    fn (string $origin): string => rtrim(strtolower(trim($origin)), '/'),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));

$withCredentials = $credentialedOrigins !== [];

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => $withCredentials ? ['GET', 'POST', 'PUT', 'DELETE'] : ['*'],

    'allowed_origins' => $withCredentials ? $credentialedOrigins : ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => $withCredentials
        ? ['Accept', 'Content-Type', 'Authorization', 'X-Client-Type']
        : ['*'],

    // The web client reads the wait of a 429 from Retry-After.
    'exposed_headers' => ['Retry-After'],

    // Chrome caps a cached preflight at two hours.
    'max_age' => $withCredentials ? 7200 : 0,

    'supports_credentials' => $withCredentials,

];
