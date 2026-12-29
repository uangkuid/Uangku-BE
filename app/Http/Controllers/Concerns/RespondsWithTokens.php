<?php

namespace App\Http\Controllers\Concerns;

use App\Helpers\WebAuthCookie;
use App\Http\Resources\BaseResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;

trait RespondsWithTokens
{
    /**
     * Respond with a freshly issued token pair. Web clients get the refresh
     * token as an HttpOnly cookie and never in the body.
     *
     * @param  array<string, mixed>  $data  must contain `refresh_token`
     */
    private function tokenResponse(
        Request $request,
        int $status,
        string $message,
        #[SensitiveParameter] array $data
    ): JsonResponse {
        if (! WebAuthCookie::isWebClient($request)) {
            return response()->json(new BaseResponse($status, $message, $data), $status);
        }

        $cookie = WebAuthCookie::make($data['refresh_token']);
        unset($data['refresh_token']);

        return response()->json(new BaseResponse($status, $message, $data), $status)
            ->withCookie($cookie);
    }
}
