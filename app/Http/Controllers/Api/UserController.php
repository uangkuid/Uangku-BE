<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\EncryptionException;
use App\Exceptions\UserException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Services\Passkey\PasskeyService;
use App\Services\User\UserService;
use App\Services\UserConfig\UserConfigService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class UserController extends Controller
{
    private UserService $userService;

    private UserConfigService $userConfig;

    private PasskeyService $passkeyService;

    public function __construct(UserService $userService, UserConfigService $userConfig, PasskeyService $passkeyService)
    {
        $this->passkeyService = $passkeyService;
        $this->userService = $userService;
        $this->userConfig = $userConfig;
    }

    /**
     * Rotating the password and/or the Secret Key are the same
     * operation from the server's perspective (both just swap salt/verifier/
     * wrapped-private-key) — see AuthController::preChangePassword /
     * AuthController::changePassword.
     */
    #[OA\Get(
        path: '/user',
        summary: 'Get authenticated user profile',
        security: [['bearerAuth' => []]],
        tags: ['User'],
        responses: [
            new OA\Response(response: 200, description: 'Success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function getProfile(Request $request): JsonResponse
    {
        try {
            $user = $this->userService->getProfile($request->bearerToken());
            $userConfig = $this->userConfig->getConfigByUserId($user['id']);
            $userConfig?->setAttribute('passkey_count', $this->passkeyService->count($user['id']));

            if ($user['family'] == null) {
                return response()->json(new BaseResponse(
                    status: 200,
                    message: 'Success to get user profile',
                    resource: [
                        'id' => $user['id'],
                        'name' => $user['name'],
                        'email' => $user['email'],
                        'avatar' => $user['avatar'],
                        'config' => $userConfig,
                        'family' => null,
                    ]
                ));
            }

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Success to get user profile',
                resource: [
                    'id' => $user['id'],
                    'name' => $user['name'],
                    'email' => $user['email'],
                    'avatar' => $user['avatar'],
                    'config' => $userConfig,
                    'family' => [
                        'id' => $user['family']['family'],
                        'role' => $user['family']['role'],
                    ],
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('Failed to get user profile : '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to get user profile', $e->getMessage()), 500);
        }
    }

    #[OA\Put(
        path: '/user',
        summary: 'Update authenticated user profile',
        security: [['bearerAuth' => []]],
        tags: ['User'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [new OA\Property(property: 'name', type: 'string')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function updateProfile(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required'],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update user profile', $validator->errors()), 400);
        }

        try {
            $this->userService->updateProfile(
                token: $request->bearerToken(),
                name: $request->name
            );

            return response()->json(new BaseResponse(200, 'Success to update user profile', $request->all()), 200);
        } catch (Exception $e) {
            Log::error('Failed to update user profile : '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to update user profile : '.$e->getMessage()), 500);
        }
    }

    #[OA\Put(
        path: '/user/date',
        summary: 'Update user\'s finance-month start date',
        security: [['bearerAuth' => []]],
        tags: ['User'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['date'],
                properties: [new OA\Property(property: 'date', type: 'string')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function updateDate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'date' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update user date', $validator->errors()), 400);
        }

        try {
            $this->userConfig->setDate(
                token: $request->bearerToken(),
                date: $request->date
            );

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Success to update user date',
                resource: null
            ), 200);
        } catch (UserException|EncryptionException $e) {
            Log::error('Failed to update user date : '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to update user date : '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to update user date : '.$e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/user/avatar',
        summary: 'Update user avatar',
        security: [['bearerAuth' => []]],
        tags: ['User'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['avatar'],
                    properties: [
                        new OA\Property(property: 'avatar', type: 'string', format: 'binary', description: 'jpeg, png, jpg, gif or svg, max 2MB'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function updateAvatar(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'avatar' => ['required', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update user avatar', $validator->errors()), 400);
        }

        try {

            $url = $this->userService->updateAvatar(
                token: $request->bearerToken(),
                avatar: $request->file('avatar')
            );

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Success to update user avatar',
                resource: [
                    'avatar' => $url,
                ]
            ), 200);
        } catch (Exception $e) {
            Log::error('Failed to update user avatar : '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to update user avatar : '.$e->getMessage()), 500);
        }
    }

    #[OA\Get(
        path: '/user/{id}/keys',
        summary: "Get a user's public keys",
        description: 'public_key (RSA, for wrapping) and sign_public_key (ECDSA P-256, for verifying the envelopes '
            .'whose kid is this user) of the caller or of someone sharing a family or a wallet with the caller. '
            .'Anyone else answers 404 like an unknown id. Check both keys against the fingerprint pinned for this '
            .'user before trusting them (docs/encryption.md §4.3).',
        security: [['bearerAuth' => []]],
        tags: ['User'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 404, description: 'Unknown user, or one the caller shares nothing with', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function getKeys(Request $request, string $id): JsonResponse
    {
        try {
            $keys = $this->userService->getPublicKeys((string) auth('api')->id(), $id);

            return response()->json(new BaseResponse(200, 'Success get user keys', $keys));
        } catch (UserException $e) {
            return response()->json(new BaseResponse(404, $e->getMessage()), 404);
        }
    }
}
