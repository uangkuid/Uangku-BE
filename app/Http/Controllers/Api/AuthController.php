<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AuthException;
use App\Exceptions\OtpNotIssuedException;
use App\Exceptions\SecurityException;
use App\Exceptions\SessionException;
use App\Exceptions\SessionOwnershipException;
use App\Helpers\EncryptionHelper;
use App\Helpers\WebAuthCookie;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Rules\EcPublicKey;
use App\Rules\RawSalt;
use App\Rules\RsaPublicKey;
use App\Services\Auth\AuthService;
use App\Services\UserConfig\UserConfigService;
use App\Services\UserSession\UserSessionService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenExpiredException;
use SensitiveParameter;

class AuthController extends Controller
{
    /**
     * Only the current default is accepted. /auth/salt answers an unknown email
     * with the default, so any other per-user value would tell real accounts
     * apart from decoys. Raise PBKDF2_ITERATIONS (and this rule with it) to
     * strengthen new accounts.
     */
    private const ITERATIONS_RULE = 'nullable|integer|in:'.EncryptionHelper::PBKDF2_ITERATIONS;

    /** A wrapped RSA-4096 PKCS#8 key is ~4.5 KB of base64; anything far larger is not one. */
    private const WRAPPED_KEY_RULE = 'required|string|max:16384';

    private AuthService $authService;

    private UserSessionService $userSessionService;

    private UserConfigService $userConfigService;

    public function __construct(
        AuthService $authService,
        UserSessionService $userSessionService,
        UserConfigService $userConfigService
    ) {
        $this->authService = $authService;
        $this->userSessionService = $userSessionService;
        $this->userConfigService = $userConfigService;
    }

    /**
     * Store a newly created resource in storage.
     *
     * Zero-Knowledge contract: the client has already generated the secret key,
     * derived the 2SKD unlockKey/authKey, generated the RSA keypair, and wrapped
     * the private key. The server never sees the password, the secret key, or
     * the private key in plaintext. See docs/encryption.md.
     */
    #[OA\Post(
        path: '/auth/register',
        summary: 'Register a new account',
        description: 'Zero-knowledge registration: the client has already generated the secret key, derived the '
            .'2SKD unlockKey/authKey, generated the RSA keypair, and wrapped the private key. Requires an OTP '
            .'obtained from /otp/send/register. Optionally creates a first wallet. With X-Client-Type: web the '
            .'refresh token is sent only as an HttpOnly cookie, not in the body. Rate limited to 10 requests/min '
            .'per IP address and 5 requests/min per email.',
        tags: ['Auth'],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ClientType')],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'email', 'otp', 'uuid', 'salt', 'auth_key', 'public_key', 'wrapped_private_key', 'sign_public_key', 'wrapped_sign_private_key'],
                properties: [
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                    new OA\Property(property: 'uuid', type: 'string'),
                    new OA\Property(property: 'salt', type: 'string', description: 'Client-generated KDF salt'),
                    new OA\Property(property: 'iterations', type: 'integer', nullable: true, description: 'PBKDF2 iterations used with salt (defaults to the server minimum if omitted)'),
                    new OA\Property(property: 'auth_key', type: 'string', description: 'Client-derived authentication key (never the raw password)'),
                    new OA\Property(property: 'public_key', type: 'string', description: 'Client-generated RSA public key'),
                    new OA\Property(property: 'wrapped_private_key', type: 'string', description: 'RSA private key wrapped under the unlockKey'),
                    new OA\Property(property: 'sign_public_key', type: 'string', description: 'Client-generated ECDSA P-256 public key, base64 SPKI DER (envelope v3 signatures)'),
                    new OA\Property(property: 'wrapped_sign_private_key', type: 'string', description: 'Signing private key wrapped under HKDF(unlockKey, "uangku-sign-wrap-v1")'),
                    new OA\Property(property: 'start_date_month', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Account created successfully',
                headers: [new OA\Header(header: 'Set-Cookie', ref: '#/components/headers/RefreshCookieSet')],
                content: new OA\JsonContent(ref: '#/components/schemas/TokenResponse')
            ),
            new OA\Response(response: 400, description: 'Validation failed / no OTP sent for this session yet', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Wrong OTP or uuid / session expired / account already exists / registration failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required',
            'email' => 'required|email',
            'otp' => 'required|numeric|digits:6',
            'uuid' => 'required|string',
            'salt' => ['required', 'string', new RawSalt],
            'iterations' => self::ITERATIONS_RULE,
            'auth_key' => 'required|string',
            'public_key' => ['required', 'string', new RsaPublicKey],
            'wrapped_private_key' => self::WRAPPED_KEY_RULE,
            'sign_public_key' => ['required', 'string', new EcPublicKey],
            'wrapped_sign_private_key' => self::WRAPPED_KEY_RULE,
            'start_date_month' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to create account', $validator->errors()), 400);
        }

        try {
            DB::beginTransaction();

            $registerResult = $this->authService->register(
                name: $request->name,
                email: $request->email,
                authKey: $request->auth_key,
                salt: $request->salt,
                publicKey: $request->public_key,
                wrappedPrivateKey: $request->wrapped_private_key,
                signPublicKey: $request->sign_public_key,
                wrappedSignPrivateKey: $request->wrapped_sign_private_key,
                otp: $request->otp,
                uuid: $request->uuid,
                iterations: $request->integer('iterations') ?: EncryptionHelper::PBKDF2_ITERATIONS,
            );

            $user = $registerResult['user'];

            $this->userConfigService->create([
                'users' => $user->id,
                'is_pin_enabled' => false,
                'start_date_month' => $request->start_date_month,
            ]);

            // No first wallet here any more: its envelope must be signed by the user
            // (kid = user id), which the client only learns from this response. It
            // creates the wallet with POST /wallet right after.

            $tokens = $this->userSessionService->startSession($user, $request->userAgent());

            DB::commit();

            return $this->tokenResponse($request, 201, 'Account created successfully', [
                'id' => $user->id,
                'token' => $tokens['token'],
                'refresh_token' => $tokens['refresh_token'],
            ]);
        } catch (OtpNotIssuedException $e) {
            DB::rollBack();
            Log::error('Failed create account '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (AuthException $e) {
            DB::rollBack();
            Log::error('Failed create account '.$e->getMessage());

            return response()->json(new BaseResponse(409, $e->getMessage(), null), 409);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Failed create account '.$e->getMessage());

            return response()->json(new BaseResponse(409, 'Failed to create account '.$e->getMessage(), null), 409);
        }
    }

    /**
     * Challenge-based login: client derives authKey locally from email + salt
     * (fetched via /auth/salt) + password + secret key. The server never
     * receives the password or the secret key.
     */
    #[OA\Post(
        path: '/auth/login',
        summary: 'Login',
        description: 'Challenge-based login: the client derives auth_key locally from email + salt (fetched via '
            .'/auth/salt) + password + secret key. Rate limited to 10 requests/min. With X-Client-Type: web the '
            .'refresh token is sent only as an HttpOnly cookie, not in the body, the Origin header must be on the '
            .'allowlist, and a browser that still holds the cookie of an active session of this user continues '
            .'that session instead of adding one.',
        tags: ['Auth'],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ClientType')],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'auth_key'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                    new OA\Property(property: 'auth_key', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Login successful',
                headers: [new OA\Header(header: 'Set-Cookie', ref: '#/components/headers/RefreshCookieSet')],
                content: new OA\JsonContent(ref: '#/components/schemas/TokenResponse')
            ),
            new OA\Response(response: 400, description: 'Validation failed / invalid credentials', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: '(Web) origin not allowed, or account suspended/banned', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required',
            'auth_key' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to login', $validator->errors()), 400);
        }

        try {
            $loginResult = $this->authService->login(
                email: $request->email,
                authKey: $request->auth_key
            );
            $user = $loginResult['user'];
            $userKey = $loginResult['user_key'];

            // A browser that signs in again, e.g. to unlock after a reload, still sends its
            // cookie: that session goes on instead of the device being listed twice.
            $tokens = $this->userSessionService->startSession(
                user: $user,
                userAgent: $request->userAgent(),
                continueRefreshToken: WebAuthCookie::isWebClient($request) ? WebAuthCookie::read($request) : null,
            );

            return $this->tokenResponse($request, 200, 'Login successful', [
                'id' => $user->id,
                'name' => $user->name,
                'avatar' => $loginResult['avatar'],
                'token' => $tokens['token'],
                'refresh_token' => $tokens['refresh_token'],
                'public_key' => $userKey->public_key,
                'wrapped_private_key' => $userKey->private_key,
                'sign_public_key' => $userKey->sign_public_key,
                'wrapped_sign_private_key' => $userKey->wrapped_sign_private_key,
            ]);
        } catch (AuthException $e) {
            Log::error('Failed to login '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (Exception $e) {
            Log::error('Failed to login '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to login '.$e->getMessage(), null), 500);
        }
    }

    /**
     * Return the salt (and KDF iteration count) a client needs to derive its
     * authKey for a given email, without revealing whether the account exists.
     */
    #[OA\Post(
        path: '/auth/salt',
        summary: 'Get login salt',
        description: 'Returns the salt (and KDF iteration count) needed to derive auth_key for a given email, '
            .'without revealing whether the account exists. Rate limited to 20 requests/min.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email'],
                properties: [new OA\Property(property: 'email', type: 'string', format: 'email')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function salt(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to get salt', $validator->errors()), 400);
        }

        try {
            $result = $this->authService->getSalt($request->email);

            return response()->json(new BaseResponse(200, 'Success', $result), 200);
        } catch (Exception $e) {
            Log::error('Failed to get salt '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to get salt', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/auth/logout',
        summary: 'Logout',
        description: 'Revokes the given refresh token and blacklists it together with the current access token. '
            .'Requires an access token (typ=access) in the Authorization header; a refresh token is rejected there. '
            .'The refresh token must belong to the same user, otherwise nothing is revoked. Mobile clients send it '
            .'in the body. With X-Client-Type: web it is read from the cookie only, the Origin header must be '
            .'allowlisted, and a successful response clears the cookie.',
        security: [['bearerAuth' => []]],
        tags: ['Auth'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ClientType'),
            new OA\Parameter(ref: '#/components/parameters/WebOrigin'),
            new OA\Parameter(ref: '#/components/parameters/RefreshCookie'),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'refresh_token', type: 'string', description: 'Mobile: required, read from the request body only. Web: must not be sent.')]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Logout successful',
                headers: [new OA\Header(header: 'Set-Cookie', ref: '#/components/headers/RefreshCookieCleared')],
                content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')
            ),
            new OA\Response(response: 400, description: 'Validation failed (mobile: refresh_token missing; web: refresh_token sent in the body)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 401, description: 'Missing/invalid access token, or missing (web cookie), invalid, expired or revoked refresh token', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Refresh token belongs to another user, account suspended/banned, or (web) origin not allowed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Logout failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function logout(Request $request): JsonResponse
    {
        $refreshToken = $this->resolveRefreshToken($request, 'Failed to logout');

        if ($refreshToken instanceof JsonResponse) {
            return $refreshToken;
        }

        try {

            // Checks ownership first: nothing is revoked for someone else's token.
            $this->userSessionService->revokeSession($request->user(), $refreshToken);

            $logout = $this->authService->logout(
                token: $request->bearerToken(),
                refreshToken: $refreshToken
            );

            if ($logout) {
                $response = response()->json(
                    new BaseResponse(
                        200,
                        'Logout has been successfully',
                        null
                    )
                );

                return WebAuthCookie::isWebClient($request)
                    ? $response->withCookie(WebAuthCookie::forget())
                    : $response;
            } else {
                return response()->json(
                    new BaseResponse(
                        500,
                        'Logout failed',
                        null
                    ),
                    500
                );
            }
        } catch (SessionOwnershipException $e) {
            Log::warning('Failed to logout '.$e->getMessage(), ['user_id' => $request->user()->id]);

            return response()->json(new BaseResponse(403, $e->getMessage(), null), 403);
        } catch (SessionException $e) {
            Log::error('Failed to logout '.$e->getMessage());

            return response()->json(new BaseResponse(401, $e->getMessage(), null), 401);
        } catch (TokenExpiredException $e) {
            Log::error('Failed to logout '.$e->getMessage());

            return response()->json(new BaseResponse(401, 'Refresh token expired'), 401);
        } catch (JWTException $e) {
            Log::error('Failed to logout '.$e->getMessage());

            return response()->json(new BaseResponse(401, 'Invalid refresh token'), 401);
        } catch (Exception $e) {
            Log::error('Failed to logout '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to logout '.$e->getMessage(), null), 500);
        }
    }

    #[OA\Post(
        path: '/auth/refresh-token',
        summary: 'Refresh access token',
        description: 'Exchanges a refresh token (typ=refresh) for a new access + refresh token pair, revoking the '
            .'old session and blacklisting the old refresh token. No access token is required; if a valid access '
            .'token of the same user is sent in the Authorization header it is blacklisted too. Each refresh token '
            .'works once: presenting an already used one revokes ALL sessions of the user, so clients must '
            .'not run refreshes in parallel and must always store the newest token. Only a client that missed the '
            .'answer may send the same token again, within the grace period set on the server (60 seconds by '
            .'default, 0 turns it off) and before the new one was used; it gets another pair and the missed one '
            .'stops working. Rate limited to 20 requests/min. '
            .'Mobile clients send the token in the body and get both tokens back. With X-Client-Type: web it is read '
            .'from the cookie only, the Origin header must be allowlisted, the new refresh token is set as a cookie, '
            .'and a 401 or an account 403 clears the cookie.',
        tags: ['Auth'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ClientType'),
            new OA\Parameter(ref: '#/components/parameters/WebOrigin'),
            new OA\Parameter(ref: '#/components/parameters/RefreshCookie'),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'refresh_token', type: 'string', description: 'Mobile: required, read from the request body only. Web: must not be sent.')]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Refresh token successful',
                headers: [new OA\Header(header: 'Set-Cookie', ref: '#/components/headers/RefreshCookieSet')],
                content: new OA\JsonContent(ref: '#/components/schemas/TokenResponse')
            ),
            new OA\Response(response: 400, description: 'Validation failed (mobile: refresh_token missing; web: refresh_token sent in the body)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(
                response: 401,
                description: 'Refresh token missing (web cookie), expired, invalid, revoked or reused',
                headers: [new OA\Header(header: 'Set-Cookie', ref: '#/components/headers/RefreshCookieCleared')],
                content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
            ),
            new OA\Response(response: 403, description: 'Account suspended/banned (web: cookie cleared), or (web) origin not allowed (cookie untouched)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many requests'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function refreshToken(Request $request): JsonResponse
    {
        $refreshToken = $this->resolveRefreshToken($request, 'Failed to refresh token');

        if ($refreshToken instanceof JsonResponse) {
            return $refreshToken;
        }

        try {
            $tokens = $this->userSessionService->rotateSession(
                refreshToken: $refreshToken,
                accessToken: $request->bearerToken(),
                userAgent: $request->userAgent()
            );

            return $this->tokenResponse($request, 200, 'Refresh token successful', $tokens);
        } catch (TokenExpiredException $e) {
            Log::error('Failed to refresh token '.$e->getMessage());

            return response()->json(new BaseResponse(401, 'Refresh token expired'), 401);
        } catch (JWTException $e) {
            Log::error('Failed to refresh token '.$e->getMessage());

            return response()->json(new BaseResponse(401, 'Invalid refresh token'), 401);
        } catch (SessionException $e) {
            Log::error('Failed to refresh token '.$e->getMessage());

            return response()->json(new BaseResponse(401, $e->getMessage(), null), 401);
        } catch (AuthException $e) {
            Log::error('Failed to refresh token '.$e->getMessage());

            return response()->json(new BaseResponse(403, $e->getMessage(), null), 403);
        } catch (Exception $e) {
            Log::error('Failed to refresh token '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to refresh token '.$e->getMessage(), null), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pre-register',
        summary: 'Pre-register email check',
        description: 'Checks whether an email is eligible for registration, before sending the registration OTP.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email'],
                properties: [new OA\Property(property: 'email', type: 'string', format: 'email')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Pre-register success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / email not eligible', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function preRegister(Request $request): JsonResponse
    {
        // set validation
        $validator = Validator::make($request->all(), [
            'email' => 'required',
        ]);

        // if validation fails
        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to pre-register', $validator->errors()), 400);
        }

        try {
            $this->authService->preRegister($request->email);

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Pre-register success',
                resource: [
                    'email' => $request->email,
                ]
            ));
        } catch (AuthException $e) {
            Log::error('Failed to pre-register '.$e->getMessage(), [
                'email' => $request->email,
            ]);

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (Exception $e) {
            Log::error('Failed to pre-register '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to pre-register '.$e->getMessage(), null), 500);
        }
    }

    #[OA\Post(
        path: '/auth/pre-change-password',
        summary: 'Pre-change-password check',
        description: 'Security pre-check before sending the change-password OTP (see /otp/send/change-password).',
        security: [['bearerAuth' => []]],
        tags: ['Auth'],
        responses: [
            new OA\Response(response: 200, description: 'Pre-change password success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: 'Locked (security check failed)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function preChangePassword(Request $request): JsonResponse
    {
        try {
            $this->authService->preChangeCredentials($request->bearerToken());

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Pre-change password success',
            ));
        } catch (AuthException $e) {
            Log::error('Failed to change password '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (SecurityException $e) {
            Log::error('Failed to change password '.$e->getMessage());

            return response()->json(new BaseResponse(423, $e->getMessage(), null), 423);
        } catch (Exception $e) {
            Log::error('Failed to change password '.$e->getMessage());

            return response()->json(new BaseResponse(409, 'Failed to change password '.$e->getMessage(), null), 409);
        }
    }

    /**
     * Change password and/or secret key while authenticated. The client still
     * holds the old unlockKey, decrypts the existing private key locally, and
     * re-wraps it under the new unlockKey — no data loss.
     */
    #[OA\Post(
        path: '/auth/change-password',
        summary: 'Change password / secret key',
        description: 'Changes password and/or secret key while authenticated. The client decrypts the existing '
            .'private key locally with the old unlockKey and re-wraps it under the new unlockKey. Requires an OTP '
            .'obtained from /otp/send/change-password. Revokes all sessions on success and, if the request carries the '
            .'web refresh cookie, clears it. Rate limited to 5 requests/min.',
        security: [['bearerAuth' => []]],
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['old_auth_key', 'new_salt', 'new_auth_key', 'new_wrapped_private_key', 'new_wrapped_sign_private_key', 'otp', 'uuid'],
                properties: [
                    new OA\Property(property: 'old_auth_key', type: 'string'),
                    new OA\Property(property: 'new_salt', type: 'string'),
                    new OA\Property(property: 'new_iterations', type: 'integer', nullable: true, description: 'PBKDF2 iterations used with new_salt (defaults to the server minimum if omitted)'),
                    new OA\Property(property: 'new_auth_key', type: 'string'),
                    new OA\Property(property: 'new_wrapped_private_key', type: 'string'),
                    new OA\Property(property: 'new_wrapped_sign_private_key', type: 'string', description: 'The unchanged signing key, re-wrapped under the new unlockKey'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                    new OA\Property(property: 'uuid', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Change password success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / wrong current credentials / session expired / invalid or not yet sent OTP', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Failed to change credentials', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
        ]
    )]
    public function changePassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'old_auth_key' => 'required|string',
            'new_salt' => ['required', 'string', new RawSalt],
            'new_iterations' => self::ITERATIONS_RULE,
            'new_auth_key' => 'required|string',
            'new_wrapped_private_key' => self::WRAPPED_KEY_RULE,
            'new_wrapped_sign_private_key' => self::WRAPPED_KEY_RULE,
            'otp' => 'required|numeric|digits:6',
            'uuid' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to change credentials', $validator->errors()), 400);
        }

        try {
            $this->authService->changeCredentials(
                token: $request->bearerToken(),
                oldAuthKey: $request->old_auth_key,
                newSalt: $request->new_salt,
                newAuthKey: $request->new_auth_key,
                newWrappedPrivateKey: $request->new_wrapped_private_key,
                newWrappedSignPrivateKey: $request->new_wrapped_sign_private_key,
                otp: $request->otp,
                uuid: $request->uuid,
                newIterations: $request->integer('new_iterations') ?: EncryptionHelper::PBKDF2_ITERATIONS,
            );

            // Every session was ended inside the credential change (AuthService).

            return response()->json(new BaseResponse(
                200,
                'Change password success',
            ));
        } catch (AuthException $e) {
            Log::error('Failed to change password '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (Exception $e) {
            Log::error('Failed to change password '.$e->getMessage());

            return response()->json(new BaseResponse(409, 'Failed to change password '.$e->getMessage(), null), 409);
        }
    }

    #[OA\Post(
        path: '/auth/forgot-password',
        summary: 'Request password reset',
        description: 'Triggers the forgot-password flow for the given email. Follow with /otp/send/forgot-password then /auth/reset-password.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email'],
                properties: [new OA\Property(property: 'email', type: 'string', format: 'email')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Forgot password success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function forgotPassword(Request $request): JsonResponse
    {
        // set validation
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        // if validation fails
        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to forgot password', $validator->errors()), 400);
        }

        try {
            $this->authService->forgotPassword($request->email);

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Forgot password success',
                resource: [
                    'email' => $request->email,
                ]
            ));
        } catch (AuthException $e) {
            Log::error('Failed to forgot password '.$e->getMessage(), [
                'email' => $request->email,
            ]);

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (Exception $e) {
            Log::error('Failed to forgot password '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to forgot password '.$e->getMessage(), null), 500);
        }
    }

    /**
     * Recover account access after a forgotten password. Since the client
     * cannot unwrap the old private key without the old password, this
     * replaces the account's key material with a brand new keypair — any
     * data encrypted under the old key becomes unreadable afterwards.
     */
    #[OA\Post(
        path: '/auth/reset-password',
        summary: 'Reset password (forgot password recovery)',
        description: 'Recovers account access after a forgotten password. Since the client cannot unwrap the old '
            .'private key, this replaces the account key material with a brand new keypair — data encrypted under '
            .'the old key becomes unreadable afterwards. Requires an OTP obtained from /otp/send/forgot-password. '
            .'Revokes all sessions on success and, if the request carries the web refresh cookie, clears it. '
            .'Rate limited to 10 requests/min per IP address and 5 requests/min '
            .'per email.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'otp', 'uuid', 'new_salt', 'new_auth_key', 'new_public_key', 'new_wrapped_private_key', 'new_sign_public_key', 'new_wrapped_sign_private_key'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                    new OA\Property(property: 'otp', type: 'string', example: '123456'),
                    new OA\Property(property: 'uuid', type: 'string'),
                    new OA\Property(property: 'new_salt', type: 'string'),
                    new OA\Property(property: 'new_iterations', type: 'integer', nullable: true, description: 'PBKDF2 iterations used with new_salt (defaults to the server minimum if omitted)'),
                    new OA\Property(property: 'new_auth_key', type: 'string'),
                    new OA\Property(property: 'new_public_key', type: 'string'),
                    new OA\Property(property: 'new_wrapped_private_key', type: 'string'),
                    new OA\Property(property: 'new_sign_public_key', type: 'string', description: 'Fresh ECDSA P-256 public key, base64 SPKI DER'),
                    new OA\Property(property: 'new_wrapped_sign_private_key', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Reset password success', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation failed / session expired / invalid or not yet sent OTP', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Too many attempts'),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function resetPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'otp' => 'required|numeric|digits:6',
            'uuid' => 'required|string',
            'new_salt' => ['required', 'string', new RawSalt],
            'new_iterations' => self::ITERATIONS_RULE,
            'new_auth_key' => 'required|string',
            'new_public_key' => ['required', 'string', new RsaPublicKey],
            'new_wrapped_private_key' => self::WRAPPED_KEY_RULE,
            'new_sign_public_key' => ['required', 'string', new EcPublicKey],
            'new_wrapped_sign_private_key' => self::WRAPPED_KEY_RULE,
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to reset password', $validator->errors()), 400);
        }

        try {
            $this->authService->resetCredentials(
                email: $request->email,
                newSalt: $request->new_salt,
                newAuthKey: $request->new_auth_key,
                newPublicKey: $request->new_public_key,
                newWrappedPrivateKey: $request->new_wrapped_private_key,
                newSignPublicKey: $request->new_sign_public_key,
                newWrappedSignPrivateKey: $request->new_wrapped_sign_private_key,
                otp: $request->otp,
                uuid: $request->uuid,
                newIterations: $request->integer('new_iterations') ?: EncryptionHelper::PBKDF2_ITERATIONS,
            );

            // Every session was ended inside the reset (AuthService).

            return response()->json(new BaseResponse(
                status: 200,
                message: 'Reset password success',
                resource: null
            ));
        } catch (AuthException $e) {
            Log::error('Failed to reset password '.$e->getMessage(), [
                'email' => $request->email,
            ]);

            return response()->json(new BaseResponse(400, $e->getMessage(), null), 400);
        } catch (Exception $e) {
            Log::error('Failed to reset password '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to reset password '.$e->getMessage(), null), 500);
        }
    }

    /**
     * The refresh token to act on: from the cookie for web clients, from the
     * request body for everyone else. There is never a fallback between the
     * two, so a cookie alone cannot be turned into a token in a response body.
     *
     * @return string|JsonResponse the token, or the response to return instead
     */
    private function resolveRefreshToken(Request $request, string $failureMessage): string|JsonResponse
    {
        if (! WebAuthCookie::isWebClient($request)) {
            $validator = Validator::make($request->post(), [
                'refresh_token' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(new BaseResponse(400, $failureMessage, $validator->errors()), 400);
            }

            return $request->post('refresh_token');
        }

        if (array_key_exists('refresh_token', $request->post())) {
            return response()->json(new BaseResponse(400, $failureMessage, [
                'refresh_token' => ['Web clients must not send refresh_token in the body; it is read from the cookie.'],
            ]), 400);
        }

        // 401 rather than 400: for a web client this simply means "not logged in".
        return WebAuthCookie::read($request)
            ?? response()->json(new BaseResponse(401, 'Invalid refresh token', null), 401);
    }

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
