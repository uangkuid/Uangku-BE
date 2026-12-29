<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AuthException;
use App\Exceptions\PinException;
use App\Exceptions\PinRejectedException;
use App\Exceptions\PinUnlockGoneException;
use App\Exceptions\SecurityException;
use App\Exceptions\SessionException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccessToken;
use App\Http\Resources\BaseResponse;
use App\Services\Pin\PinService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;

class PinController extends Controller
{
    protected PinService $pinService;

    public function __construct(PinService $pinService)
    {
        $this->pinService = $pinService;
    }

    #[OA\Post(
        path: '/auth/pin',
        summary: 'Create transaction PIN',
        description: 'Creates a 6-digit PIN for the authenticated user: call /auth/pin/init, then /otp/send/pin, then this endpoint. Rate limited to 5 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['pin', 'pin_confirmation', 'uuid', 'otp'],
                properties: [
                    new OA\Property(property: 'pin', type: 'string', example: '123456', description: '6-digit numeric PIN'),
                    new OA\Property(property: 'pin_confirmation', type: 'string', example: '123456'),
                    new OA\Property(property: 'uuid', type: 'string'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Create PIN success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / PIN already enabled / session expired / invalid OTP', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'pin' => 'required|confirmed|numeric|digits:6',
            'uuid' => 'required|string',
            'otp' => 'required|numeric|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed create PIN', $validator->errors()), 400);
        }

        try {
            $isPinEnable = $this->pinService->isPinEnable($request->bearerToken());

            if ($isPinEnable) {
                return response()->json(new BaseResponse(400, 'PIN is already enabled'), 400);
            }

            $this->pinService->createPin(
                token: $request->bearerToken(),
                pin: $request->pin,
                uuid: $request->uuid,
                otp: $request->otp
            );

            return response()->json(new BaseResponse(200, 'Create PIN success'), 200);
        } catch (AuthException|PinException $e) {
            Log::error($e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error($e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed create PIN', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pin/init',
        summary: 'Initialize PIN flow',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        responses: [
            new OA\Response(response: 200, description: 'Init pin success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function init(Request $request): JsonResponse
    {
        try {
            $this->pinService->initPin($request->bearerToken());

            return response()->json(new BaseResponse(200, 'Init pin success'), 200);
        } catch (PinException $e) {
            Log::error('Failed init PIN '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed init PIN '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed init PIN', $e->getMessage()), 500);
        }
    }

    #[OA\Delete(
        path: '/auth/pin',
        summary: 'Delete transaction PIN',
        description: 'Disables the PIN. Requires both the current PIN and an OTP: call /auth/pin/init, then /otp/send/pin, then this endpoint. Rate limited to 5 requests/min, shared with /auth/pin/verify.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['pin', 'uuid', 'otp'],
                properties: [
                    new OA\Property(property: 'pin', type: 'string', example: '123456', description: 'Current 6-digit PIN'),
                    new OA\Property(property: 'uuid', type: 'string', description: 'uuid returned by /otp/send/pin'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Delete PIN success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / PIN already disabled / session expired / invalid OTP or PIN', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'pin' => 'required|numeric|digits:6',
            'uuid' => 'required|string',
            'otp' => 'required|numeric|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed delete PIN', $validator->errors()), 400);
        }

        try {
            $isPinEnable = $this->pinService->isPinEnable($request->bearerToken());

            if (! $isPinEnable) {
                return response()->json(new BaseResponse(400, 'PIN is already disabled'), 400);
            }

            $this->pinService->deletePin(
                token: $request->bearerToken(),
                pin: $request->pin,
                uuid: $request->uuid,
                otp: $request->otp
            );

            return response()->json(new BaseResponse(200, 'Delete PIN success'), 200);
        } catch (PinRejectedException $e) {
            return $this->pinRejected($e);
        } catch (AuthException|SecurityException $e) {
            Log::error('Failed delete PIN '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed delete PIN '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed delete PIN', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pin/forgot',
        summary: 'Forgot PIN (while password known)',
        description: 'Disables/resets PIN state using the current auth_key, for a user who knows their password but forgot their PIN.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['auth_key'],
                properties: [new OA\Property(property: 'auth_key', type: 'string')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Forgot PIN success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / PIN disabled', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function forgot(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'auth_key' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed forgot PIN', $validator->errors()), 400);
        }

        try {
            $isPinEnable = $this->pinService->isPinEnable($request->bearerToken());

            if (! $isPinEnable) {
                return response()->json(new BaseResponse(400, 'PIN is currently disabled'), 400);
            }

            $this->pinService->forgotPin(
                token: $request->bearerToken(),
                authKey: $request->auth_key
            );

            return response()->json(new BaseResponse(200, 'Forgot PIN success'), 200);
        } catch (AuthException|SecurityException $e) {
            Log::error('Failed forgot PIN '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed forgot PIN '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed forgot PIN', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pin/reset',
        summary: 'Reset PIN',
        description: 'Sets a new PIN: call /auth/pin/forgot, then /otp/send/forgot-pin, then this endpoint. Rate limited to 5 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['pin', 'pin_confirmation', 'uuid', 'otp'],
                properties: [
                    new OA\Property(property: 'pin', type: 'string', example: '123456'),
                    new OA\Property(property: 'pin_confirmation', type: 'string', example: '123456'),
                    new OA\Property(property: 'uuid', type: 'string'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Reset PIN success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / PIN disabled / session expired / invalid OTP', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function reset(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'pin' => 'required|confirmed|numeric|digits:6',
            'uuid' => 'required|string',
            'otp' => 'required|numeric|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed reset PIN', $validator->errors()), 400);
        }

        try {
            $isPinEnable = $this->pinService->isPinEnable($request->bearerToken());

            if (! $isPinEnable) {
                return response()->json(new BaseResponse(400, 'PIN is currently disabled'), 400);
            }

            $this->pinService->resetPin(
                token: $request->bearerToken(),
                pin: $request->pin,
                uuid: $request->uuid,
                otp: $request->otp
            );

            return response()->json(new BaseResponse(200, 'Reset PIN success'), 200);
        } catch (AuthException|SecurityException $e) {
            Log::error('Failed reset PIN '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed reset PIN '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed reset PIN', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pin/verify',
        summary: 'Verify PIN',
        description: 'Verifies the given PIN against the authenticated user\'s stored PIN. Five wrong PINs in a row, counted over every PIN endpoint, block the PIN until the next password login. Rate limited to 5 requests/min, shared with DELETE /auth/pin.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['pin'],
                properties: [new OA\Property(property: 'pin', type: 'string', example: '123456')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Verify PIN success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / PIN disabled / incorrect PIN (data.reason: invalid_pin with data.attempts_left, or pin_blocked)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function verify(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'pin' => 'required|numeric|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed verify PIN', $validator->errors()), 400);
        }

        try {
            $isEnable = $this->pinService->isPinEnable($request->bearerToken());

            if (! $isEnable) {
                return response()->json(new BaseResponse(400, 'PIN is currently disabled'), 400);
            }

            $this->pinService->verifyPin(
                token: $request->bearerToken(),
                pin: $request->pin
            );

            return response()->json(new BaseResponse(200, 'Verify PIN success'), 200);
        } catch (PinRejectedException $e) {
            return $this->pinRejected($e);
        } catch (AuthException|SecurityException $e) {
            Log::error('Failed verify PIN '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed verify PIN '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed verify PIN', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pin/devices',
        summary: 'Enrol a device for PIN unlock',
        description: 'Returns the server half of the key that seals the unlockKey on this device. Call it only right after a password login or after setting the PIN. Expires after 30 days. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['pin'],
                properties: [new OA\Property(property: 'pin', type: 'string', example: '123456')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ id, secret, expires_at }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / PIN disabled / incorrect PIN (data.reason: invalid_pin with data.attempts_left, or pin_blocked)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function registerDevice(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'pin' => 'required|numeric|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed enable PIN unlock', $validator->errors()), 400);
        }

        try {
            if (! $this->pinService->isPinEnable($request->bearerToken())) {
                return response()->json(new BaseResponse(400, 'PIN is currently disabled'), 400);
            }

            $device = $this->pinService->registerPinUnlock(
                $request->user(),
                $request->pin,
                $request->attributes->get(EnsureAccessToken::SESSION_ID)
            );

            return response()->json(new BaseResponse(200, 'Enable PIN unlock success', $device), 200);
        } catch (PinRejectedException $e) {
            return $this->pinRejected($e);
        } catch (SessionException) {
            return response()->json(new BaseResponse(401, 'Unauthenticated.'), 401);
        } catch (AuthException $e) {
            Log::error('Failed enable PIN unlock '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed enable PIN unlock '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed enable PIN unlock'), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pin/devices/{id}/unlock',
        summary: 'Unlock with the PIN on an enrolled device',
        description: 'For a correct PIN, returns the device secret and the wrapped keys a login returns. On 410 the client deletes its sealed unlockKey and asks for the password. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['pin'],
                properties: [new OA\Property(property: 'pin', type: 'string', example: '123456')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ secret, public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / incorrect PIN (data.reason: invalid_pin, data.attempts_left)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 410, description: 'Use the password: too many wrong PINs (data.reason: pin_blocked), or the device is unknown, expired or revoked (data.reason: device_gone)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function unlockDevice(Request $request, string $id): JsonResponse
    {
        $validator = validator($request->all(), [
            'pin' => 'required|numeric|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed unlock with PIN', $validator->errors()), 400);
        }

        try {
            $result = $this->pinService->unlockWithPin(
                $request->user(),
                $id,
                $request->pin,
                $request->attributes->get(EnsureAccessToken::SESSION_ID)
            );
            $userKey = $result['user_key'];

            return response()->json(new BaseResponse(200, 'Unlock with PIN success', [
                'secret' => $result['secret'],
                'public_key' => $userKey->public_key,
                'wrapped_private_key' => $userKey->private_key,
                'sign_public_key' => $userKey->sign_public_key,
                'wrapped_sign_private_key' => $userKey->wrapped_sign_private_key,
            ]), 200);
        } catch (PinRejectedException $e) {
            return $this->pinRejected($e, blockedStatus: 410);
        } catch (PinUnlockGoneException $e) {
            return response()->json(new BaseResponse(410, $e->getMessage(), ['reason' => 'device_gone']), 410);
        } catch (SessionException) {
            return response()->json(new BaseResponse(401, 'Unauthenticated.'), 401);
        } catch (AuthException $e) {
            Log::error('Failed unlock with PIN '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed unlock with PIN '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed unlock with PIN'), 500);
        }
    }

    #[OA\Delete(
        path: '/auth/pin/devices/{id}',
        summary: 'Stop a device from unlocking with the PIN',
        description: 'Call it when signing out. Succeeds when the device is already gone.',
        security: [['bearerAuth' => []]],
        tags: ['PIN'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Disable PIN unlock success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function removeDevice(Request $request, string $id): JsonResponse
    {
        try {
            $this->pinService->removePinUnlock($request->user(), $id);

            return response()->json(new BaseResponse(200, 'Disable PIN unlock success'), 200);
        } catch (Exception $e) {
            Log::error('Failed disable PIN unlock '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed disable PIN unlock'), 500);
        }
    }

    private function pinRejected(PinRejectedException $e, int $blockedStatus = 400): JsonResponse
    {
        Log::warning('PIN rejected: '.$e->getMessage());

        $status = $e->isBlocked() ? $blockedStatus : 400;

        return response()->json(new BaseResponse($status, $e->getMessage(), [
            'reason' => $e->isBlocked() ? 'pin_blocked' : 'invalid_pin',
            'attempts_left' => $e->attemptsLeft,
        ]), $status);
    }
}
