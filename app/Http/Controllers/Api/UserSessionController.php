<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccessToken;
use App\Http\Resources\BaseResponse;
use App\Http\Resources\Models\UserSessionResource;
use App\Services\UserSession\UserSessionService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;

/**
 * The devices signed in to the account. Under /user rather than /auth, so that clients renew an
 * expired access token here as on any other endpoint.
 */
class UserSessionController extends Controller
{
    public function __construct(private UserSessionService $userSessionService) {}

    #[OA\Get(
        path: '/user/sessions',
        summary: 'List signed-in devices',
        description: 'The active sessions of the account: this one first, then the most recently used.',
        security: [['bearerAuth' => []]],
        tags: ['Sessions'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Success',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'status', type: 'integer', example: 200),
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'device_name', type: 'string', nullable: true, example: 'Chrome on Windows'),
                        new OA\Property(property: 'device_type', type: 'string', nullable: true, enum: ['phone', 'tablet', 'computer']),
                        new OA\Property(property: 'is_current', type: 'boolean'),
                        new OA\Property(property: 'signed_in_at', type: 'string', format: 'date-time'),
                        new OA\Property(property: 'last_active_at', type: 'string', format: 'date-time', description: 'Accurate to about 5 minutes'),
                    ])),
                ])
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        try {
            $currentSessionId = $request->attributes->get(EnsureAccessToken::SESSION_ID);

            // A stable sort: the other devices keep their most-recently-used order.
            $sessions = $this->userSessionService->listSessions($request->user())
                ->sortByDesc(fn ($session) => $session->session_id === $currentSessionId)
                ->values();

            return response()->json(
                new BaseResponse(200, 'Success get sessions', UserSessionResource::collection($sessions)),
                200
            );
        } catch (Exception $e) {
            Log::error('Failed get sessions '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed get sessions'), 500);
        }
    }

    #[OA\Delete(
        path: '/user/sessions/{id}',
        summary: 'Sign a device out',
        description: 'Its access and refresh tokens stop working and it can no longer unlock with the PIN. Succeeds '
            .'when there is nothing to sign out. This device signs out with /auth/logout instead. Rate limited to '
            .'20 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Sessions'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Signed out', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'The id is this device', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Request $request, string $id): JsonResponse
    {
        // Ids are stored in lower case; the database would match either, this comparison would not.
        $id = strtolower($id);

        if ($id === $request->attributes->get(EnsureAccessToken::SESSION_ID)) {
            return response()->json(new BaseResponse(400, 'Use logout to sign out this device'), 400);
        }

        try {
            $this->userSessionService->signOutSession($request->user(), $id);

            return response()->json(new BaseResponse(200, 'Sign out device success'), 200);
        } catch (Exception $e) {
            Log::error('Failed sign out device '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed sign out device'), 500);
        }
    }

    #[OA\Delete(
        path: '/user/sessions',
        summary: 'Sign out all other devices',
        description: 'Signs out every device but this one. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Sessions'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Signed out',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'status', type: 'integer', example: 200),
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'data', properties: [
                        new OA\Property(property: 'revoked', type: 'integer', example: 2),
                    ], type: 'object'),
                ])
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroyOthers(Request $request): JsonResponse
    {
        try {
            $revoked = $this->userSessionService->signOutOtherSessions(
                $request->user(),
                $request->attributes->get(EnsureAccessToken::SESSION_ID)
            );

            return response()->json(
                new BaseResponse(200, 'Sign out other devices success', ['revoked' => $revoked]),
                200
            );
        } catch (Exception $e) {
            Log::error('Failed sign out other devices '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed sign out other devices'), 500);
        }
    }
}
