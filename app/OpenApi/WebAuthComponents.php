<?php

namespace App\OpenApi;

use OpenApi\Attributes as OA;

/**
 * Shared OpenAPI parameters and headers of the web client's cookie transport.
 *
 * Kept apart from Controller: swagger-php nests sibling attributes into one
 * another where it can, which would swallow the schemas declared there.
 */
#[OA\Parameter(
    parameter: 'ClientType',
    name: 'X-Client-Type',
    description: 'Send "web" to receive and send the refresh token as an HttpOnly cookie instead of in the body. '
        .'Omit it for mobile clients. It only selects the transport and grants nothing.',
    in: 'header',
    required: false,
    schema: new OA\Schema(type: 'string', enum: ['web'])
)]
#[OA\Parameter(
    parameter: 'WebOrigin',
    name: 'Origin',
    description: 'Web only, required there: must be listed in AUTH_WEB_ALLOWED_ORIGINS. Browsers set it themselves.',
    in: 'header',
    required: false,
    schema: new OA\Schema(type: 'string', example: 'https://app.uangku.id')
)]
#[OA\Parameter(
    parameter: 'RefreshCookie',
    name: '__Host-uangku_rt',
    description: 'Web only: the refresh token cookie (name set by AUTH_WEB_COOKIE_NAME). Ignored without '
        .'X-Client-Type: web.',
    in: 'cookie',
    required: false,
    schema: new OA\Schema(type: 'string')
)]
#[OA\Header(
    header: 'RefreshCookieSet',
    description: 'Web only. The new refresh token: HttpOnly; SameSite=Strict; Path=/; Secure (per config); '
        .'no Domain; Max-Age = refresh token lifetime.',
    schema: new OA\Schema(
        type: 'string',
        example: '__Host-uangku_rt=eyJ...; Max-Age=604800; path=/; secure; httponly; samesite=strict'
    )
)]
#[OA\Header(
    header: 'RefreshCookieCleared',
    description: 'Web only. Removes the refresh cookie (same attributes, Max-Age=0).',
    schema: new OA\Schema(
        type: 'string',
        example: '__Host-uangku_rt=deleted; Max-Age=0; path=/; secure; httponly; samesite=strict'
    )
)]
class WebAuthComponents
{
    //
}
