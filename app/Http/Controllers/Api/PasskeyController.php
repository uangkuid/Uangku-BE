<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AuthException;
use App\Exceptions\PasskeyException;
use App\Exceptions\SessionException;
use App\Helpers\WebAuthCookie;
use App\Http\Controllers\Concerns\RespondsWithTokens;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccessToken;
use App\Http\Resources\BaseResponse;
use App\Http\Resources\Models\PasskeyResource;
use App\Models\Passkey;
use App\Rules\SealedBlob;
use App\Services\Passkey\PasskeyService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;

/**
 * Passkeys that sign in and open the data (docs/encryption.md §11.2).
 */
class PasskeyController extends Controller
{
    use RespondsWithTokens;

    /** The PRF result opens the private keys, so a client that sends it by mistake is refused. */
    private const CREDENTIAL_RULES = [
        'challenge_id' => 'required|uuid',
        'credential' => 'required|array',
        'credential.clientExtensionResults.prf.results' => 'prohibited',
    ];

    private const NAME_RULE = 'required|string|max:'.Passkey::NAME_MAX_LENGTH;

    public function __construct(private PasskeyService $passkeyService) {}

    #[OA\Post(
        path: '/auth/passkey/login/options',
        summary: 'Start signing in with a passkey',
        description: 'Returns a challenge for navigator.credentials.get(), valid for 5 minutes and one use. Rate limited to 20 requests/min.',
        tags: ['Passkeys'],
        responses: [
            new OA\Response(response: 200, description: '{ challenge_id, options }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function loginOptions(): JsonResponse
    {
        return $this->respond('Start passkey login', fn () => $this->passkeyService->loginOptions());
    }

    #[OA\Post(
        path: '/auth/passkey/login',
        summary: 'Sign in with a passkey',
        description: 'Answers like /auth/login, plus the private keys sealed for this passkey. With can_unlock false (the client got no PRF result) it only returns the e-mail and starts no session. Web clients get the refresh token as a cookie. Rate limited to 10 requests/min.',
        tags: ['Passkeys'],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ClientType')],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['challenge_id', 'credential', 'can_unlock'],
                properties: [
                    new OA\Property(property: 'challenge_id', type: 'string'),
                    new OA\Property(property: 'credential', type: 'object', description: 'PublicKeyCredential.toJSON() without clientExtensionResults.prf.results'),
                    new OA\Property(property: 'can_unlock', type: 'boolean', description: 'Whether the client got a PRF result'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ id, name, avatar, token, refresh_token, public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key, salt, iterations, passkey_wrapped_private_key, passkey_wrapped_sign_private_key }, or { email }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed, account disabled, or data.reason: passkey_invalid', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: '(Web) origin not allowed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 410, description: 'Not a passkey of any account, or of this one (data.reason: passkey_unknown)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function login(Request $request): JsonResponse
    {
        if ($invalid = $this->invalid($request, 'Passkey login', [...self::CREDENTIAL_RULES, 'can_unlock' => 'required|boolean'])) {
            return $invalid;
        }

        return $this->respond('Passkey login', function () use ($request): array|JsonResponse {
            $data = $this->passkeyService->login(
                challengeId: $request->challenge_id,
                credential: $request->credential,
                canUnlock: $request->boolean('can_unlock'),
                userAgent: $request->userAgent(),
                continueRefreshToken: WebAuthCookie::isWebClient($request) ? WebAuthCookie::read($request) : null,
            );

            return isset($data['refresh_token'])
                ? $this->tokenResponse($request, 200, 'Passkey login success', $data)
                : $data;
        });
    }

    #[OA\Post(
        path: '/auth/passkey/unlock/options',
        summary: 'Start unlocking with a passkey',
        description: 'For a session that is signed in but whose keys are not in memory. Rate limited to 20 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        responses: [
            new OA\Response(response: 200, description: '{ challenge_id, options }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 410, description: 'The account has no passkey (data.reason: passkey_unknown)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function unlockOptions(Request $request): JsonResponse
    {
        return $this->respond('Start passkey unlock', fn () => $this->passkeyService->unlockOptions(
            $request->user(),
            $this->sessionId($request),
        ));
    }

    #[OA\Post(
        path: '/auth/passkey/unlock',
        summary: 'Unlock with a passkey',
        description: 'Returns the wrapped keys; the session and its tokens stay. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['challenge_id', 'credential'],
                properties: [
                    new OA\Property(property: 'challenge_id', type: 'string'),
                    new OA\Property(property: 'credential', type: 'object', description: 'PublicKeyCredential.toJSON() without clientExtensionResults.prf.results'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ public_key, wrapped_private_key, sign_public_key, wrapped_sign_private_key, salt, iterations, passkey_wrapped_private_key, passkey_wrapped_sign_private_key }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed, or data.reason: passkey_invalid', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 410, description: 'Not a passkey of any account, or of this one (data.reason: passkey_unknown)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function unlock(Request $request): JsonResponse
    {
        if ($invalid = $this->invalid($request, 'Passkey unlock', self::CREDENTIAL_RULES)) {
            return $invalid;
        }

        return $this->respond('Passkey unlock', fn () => $this->passkeyService->unlock(
            $request->user(),
            $this->sessionId($request),
            $request->challenge_id,
            $request->credential,
        ));
    }

    #[OA\Get(
        path: '/user/passkeys',
        summary: 'List the passkeys of the account',
        description: 'Oldest first. last_used_at is null while a passkey was never used.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        responses: [
            new OA\Response(response: 200, description: '{ passkeys: [{ id, credential_id, name, created_at, last_used_at }], max }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        return $this->respond('Get passkeys', fn () => [
            'passkeys' => PasskeyResource::collection($this->passkeyService->list($request->user())),
            'max' => config('passkey.max_per_user'),
        ]);
    }

    #[OA\Post(
        path: '/user/passkeys/code',
        summary: 'E-mail the code for adding a passkey',
        description: 'Checks the password (auth_key) first. Call it again to resend: the code before it stops working. Rate limited per account and per IP.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['auth_key'],
                properties: [
                    new OA\Property(property: 'auth_key', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ email, uuid }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed, or data.reason: invalid_credentials', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'data.reason: passkey_limit', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function sendAddCode(Request $request): JsonResponse
    {
        if ($invalid = $this->invalid($request, 'Send passkey code', ['auth_key' => 'required|string'])) {
            return $invalid;
        }

        return $this->respond('Send passkey code', fn () => $this->passkeyService->sendAddCode(
            $request->user(),
            $this->sessionId($request),
            $request->auth_key,
        ));
    }

    #[OA\Post(
        path: '/user/passkeys/options',
        summary: 'Start adding a passkey',
        description: 'Takes otp and uuid, or the grant of an earlier answer: for 5 minutes it allows another try without a new code. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'otp', type: 'string'),
                    new OA\Property(property: 'uuid', type: 'string'),
                    new OA\Property(property: 'grant', type: 'string', description: 'Instead of otp and uuid'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ challenge_id, options, grant }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed, or data.reason: code_invalid, code_expired, code_burned', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'data.reason: passkey_limit', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function creationOptions(Request $request): JsonResponse
    {
        $rules = [
            'grant' => 'nullable|uuid',
            'otp' => 'required_without:grant|string',
            'uuid' => 'required_without:grant|string',
        ];

        if ($invalid = $this->invalid($request, 'Start adding passkey', $rules)) {
            return $invalid;
        }

        return $this->respond('Start adding passkey', fn () => $this->passkeyService->creationOptions(
            $request->user(),
            $this->sessionId($request),
            $request->otp,
            $request->uuid,
            $request->grant,
        ));
    }

    #[OA\Post(
        path: '/user/passkeys',
        summary: 'Add a passkey',
        description: 'Stores the passkey with the private keys sealed for it, and e-mails the owner. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['challenge_id', 'credential', 'name', 'wrapped_private_key', 'wrapped_sign_private_key'],
                properties: [
                    new OA\Property(property: 'challenge_id', type: 'string'),
                    new OA\Property(property: 'credential', type: 'object', description: 'PublicKeyCredential.toJSON() without clientExtensionResults.prf.results'),
                    new OA\Property(property: 'name', type: 'string', description: 'At most 40 characters'),
                    new OA\Property(property: 'wrapped_private_key', type: 'string', description: 'RSA private key sealed with the PRF result'),
                    new OA\Property(property: 'wrapped_sign_private_key', type: 'string', description: 'Signing private key sealed with the PRF result'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ id, credential_id, name, created_at, last_used_at }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed, or data.reason: passkey_invalid, code_expired', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'data.reason: passkey_limit, passkey_exists', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'Passkeys are switched off (data.reason: passkey_unavailable)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $rules = [
            ...self::CREDENTIAL_RULES,
            'name' => self::NAME_RULE,
            'wrapped_private_key' => ['required', new SealedBlob],
            'wrapped_sign_private_key' => ['required', new SealedBlob],
        ];

        if ($invalid = $this->invalid($request, 'Add passkey', $rules)) {
            return $invalid;
        }

        return $this->respond('Add passkey', fn () => new PasskeyResource($this->passkeyService->register(
            user: $request->user(),
            sessionId: $this->sessionId($request),
            challengeId: $request->challenge_id,
            credential: $request->credential,
            name: $request->name,
            wrappedPrivateKey: $request->wrapped_private_key,
            wrappedSignPrivateKey: $request->wrapped_sign_private_key,
            userAgent: $request->userAgent(),
        )));
    }

    #[OA\Put(
        path: '/user/passkeys/{id}',
        summary: 'Rename a passkey',
        description: 'Rate limited to 20 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', description: 'At most 40 characters'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ id, credential_id, name, created_at, last_used_at }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 410, description: 'Not a passkey of any account, or of this one (data.reason: passkey_unknown)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, string $id): JsonResponse
    {
        if ($invalid = $this->invalid($request, 'Rename passkey', ['name' => self::NAME_RULE])) {
            return $invalid;
        }

        return $this->respond('Rename passkey', fn () => new PasskeyResource(
            $this->passkeyService->rename($request->user(), $id, $request->name)
        ));
    }

    #[OA\Post(
        path: '/user/passkeys/{id}/code',
        summary: 'E-mail the code for removing a passkey',
        description: 'The code only works for this passkey. Call it again to resend. Rate limited per account and per IP.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: '{ email, uuid }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 410, description: 'Not a passkey of any account, or of this one (data.reason: passkey_unknown)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function sendRemoveCode(Request $request, string $id): JsonResponse
    {
        return $this->respond('Send passkey code', fn () => $this->passkeyService->sendRemoveCode(
            $request->user(),
            $this->sessionId($request),
            $id,
        ));
    }

    #[OA\Delete(
        path: '/user/passkeys/{id}',
        summary: 'Remove a passkey',
        description: 'Devices that are signed in stay signed in. Succeeds, whatever the code, when the passkey is already gone. Rate limited to 10 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Passkeys'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['otp', 'uuid'],
                properties: [
                    new OA\Property(property: 'otp', type: 'string'),
                    new OA\Property(property: 'uuid', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Remove passkey success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed, or data.reason: code_invalid, code_expired, code_burned', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Request $request, string $id): JsonResponse
    {
        if ($invalid = $this->invalid($request, 'Remove passkey', ['otp' => 'required|string', 'uuid' => 'required|string'])) {
            return $invalid;
        }

        return $this->respond('Remove passkey', function () use ($request, $id): null {
            $this->passkeyService->remove($request->user(), $this->sessionId($request), $id, $request->otp, $request->uuid);

            return null;
        });
    }

    private function sessionId(Request $request): string
    {
        return $request->attributes->get(EnsureAccessToken::SESSION_ID);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function invalid(Request $request, string $action, array $rules): ?JsonResponse
    {
        $validator = validator($request->all(), $rules);

        return $validator->fails()
            ? response()->json(new BaseResponse(400, "{$action} failed", $validator->errors()), 400)
            : null;
    }

    /**
     * @param  callable(): mixed  $handle  returns the data, or a finished response
     */
    private function respond(string $action, callable $handle): JsonResponse
    {
        try {
            $result = $handle();

            return $result instanceof JsonResponse
                ? $result
                : response()->json(new BaseResponse(200, "{$action} success", $result), 200);
        } catch (PasskeyException $e) {
            Log::warning("{$action} refused: {$e->reason}");

            return response()->json(new BaseResponse($e->status, $e->getMessage(), ['reason' => $e->reason]), $e->status);
        } catch (SessionException) {
            return response()->json(new BaseResponse(401, 'Unauthenticated.'), 401);
        } catch (AuthException $e) {
            Log::error("{$action} failed ".$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error("{$action} failed ".$e->getMessage());

            return response()->json(new BaseResponse(500, "{$action} failed"), 500);
        }
    }
}
