<?php

namespace App\Http\Controllers\Api;

use App\Enums\FamilyMemberStatus;
use App\Exceptions\FamilyConflictException;
use App\Exceptions\FamilyException;
use App\Exceptions\FamilyRotationException;
use App\Exceptions\RecipientKeyChangedException;
use App\Exceptions\RevisionConflictException;
use App\Helpers\EncryptionHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Http\Resources\PaginationResponse;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Rules\Base64Bytes;
use App\Rules\EnvelopeV3;
use App\Rules\RsaPublicKey;
use App\Rules\SealedBlob;
use App\Services\Family\FamilyService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class FamilyController extends Controller
{
    /** Upper bound of a sealed invitation preview (two short names and their framing). */
    private const SEALED_PREVIEW_MAX_BYTES = 2048;

    protected FamilyService $familyService;

    public function __construct(FamilyService $familyService)
    {
        $this->familyService = $familyService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    #[OA\Post(
        path: '/family',
        summary: 'Create a family',
        description: 'Creates a family owned by the authenticated user. A user can be an active member of at most '
            .'one family; ended memberships do not count. '
            .'public_key/wrapped_private_key are the family\'s own keypair, generated client-side. name and '
            .'wrapped_private_key are envelopes v3 signed by the caller (docs/encryption.md §4.3); the client picks '
            .'the family id up front because it is part of their context. secret_wrapped_private_key and secret_kek '
            .'(both or neither) set the Family Secret Key (docs/encryption.md §9.2).',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['id', 'name', 'public_key', 'wrapped_private_key'],
                properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Client-generated family id (lowercase UUID)'),
                    new OA\Property(property: 'name', type: 'string', description: 'Envelope v3, context (families, id, name, id, 1)'),
                    new OA\Property(property: 'public_key', type: 'string'),
                    new OA\Property(property: 'wrapped_private_key', type: 'string', description: 'Envelope v3, context (family_member_keys, caller id, wrapped_private_key, id, 1)'),
                    new OA\Property(property: 'secret_wrapped_private_key', type: 'string', description: 'Sealed blob: the private key under the Family Secret Key KEK, AAD uangku-fsk-v1|id|1|1'),
                    new OA\Property(property: 'secret_kek', type: 'string', description: 'Envelope v3 of the KEK, sealed to the new family key, context (family_keys, id, secret_kek, id, secret_generation = 1)'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Family created successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $current_user = $request->user();

        $validator = Validator::make($request->all(), [
            'id' => ['required', 'string', 'regex:'.EncryptionHelper::UUID_PATTERN, 'unique:families,id'],
            'name' => ['required', new EnvelopeV3($current_user->id)],
            'public_key' => ['required', 'string', new RsaPublicKey],
            'wrapped_private_key' => ['required', new EnvelopeV3($current_user->id)],
            'secret_wrapped_private_key' => ['nullable', 'required_with:secret_kek', new SealedBlob(FamilyRotationController::SECRET_WRAP_MIN_PLAINTEXT)],
            'secret_kek' => ['nullable', 'required_with:secret_wrapped_private_key', new EnvelopeV3($current_user->id)],
        ]);

        // if validation fails
        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to create families', $validator->errors()), 400);
        }

        $familyMember = FamilyMember::where('user', $current_user->id)
            ->where('status', FamilyMemberStatus::Active);

        if ($familyMember->count() > 0) {
            return response()->json(new BaseResponse(400, 'Users cannot create more than one family.'), 400);
        }

        try {
            DB::beginTransaction();

            $families = $this->familyService->createFamily(
                token: $request->bearerToken(),
                id: $request->id,
                name: $request->name,
                publicKey: $request->public_key,
                wrappedPrivateKey: $request->wrapped_private_key,
                secretWrappedPrivateKey: $request->input('secret_wrapped_private_key'),
                secretKek: $request->input('secret_kek'),
            );

            DB::commit();

            return response()->json(new BaseResponse(
                201,
                'Family created successfully.',
                $families
            ), 201);
        } catch (FamilyException $e) {
            DB::rollBack();
            Log::error('Failed to create family: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Failed to create family: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to create families', $e->getMessage()), 500);
        }
    }

    /**
     * Display the specified resource.
     */
    #[OA\Get(
        path: '/family/{id}',
        summary: 'Get family summary',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Success get family', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Business error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function show(Request $request, string $id)
    {
        try {
            $family = $this->familyService->getFamilySummary(
                familyId: $id,
            );

            return response()->json(new BaseResponse(
                200,
                'Success get family.',
                $family
            ));
        } catch (FamilyException $e) {
            Log::error('Failed to get family: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to get family: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to get family', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/family/{id}/leave',
        summary: 'Leave family',
        description: 'Also removes the wrapped family key, deactivates access to the family wallets and cancels '
            .'the open invitation. An admin role is not kept. The last active admin (the owner counts as one) cannot '
            .'leave while other active members remain: 409 with data.reason = last_admin; promote someone first. '
            .'Leaving drops a rotation in progress, and flags the family as needing one (rotation_required_at).',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Success leave family', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Business error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The caller is the last admin while other members remain (data.reason = last_admin)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function leave(Request $request, string $id): JsonResponse
    {
        try {
            $this->familyService->leave($id, $request->bearerToken());

            return response()->json(new BaseResponse(200, 'Success leave family'));
        } catch (FamilyConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), $e->data), 409);
        } catch (FamilyException $e) {
            Log::error('Failed to leave family: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to leave family: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to leave family', $e->getMessage()), 500);
        }
    }

    #[OA\Get(
        path: '/family/{id}/member',
        summary: 'List family members',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Success get family member', content: new OA\JsonContent(ref: '#/components/schemas/PaginationResponse')),
        ]
    )]
    public function getFamilyMember(Request $request, string $id): JsonResponse
    {
        $resource = $this->familyService->getMember($id); // AnonymousResourceCollection

        return response()->json(new PaginationResponse(
            status: 200,
            message: 'Success get family member.',
            page: $resource->currentPage(),
            totalPage: $resource->lastPage(),
            totalData: $resource->total(),
            resource: $resource,
        ), 200);
    }

    #[OA\Get(
        path: '/family/{id}/admin',
        summary: 'List family admins',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Success get family admin', content: new OA\JsonContent(ref: '#/components/schemas/PaginationResponse')),
        ]
    )]
    public function getFamilyAdmin(Request $request, string $id): JsonResponse
    {
        $resource = $this->familyService->getAdmin($id); // AnonymousResourceCollection

        return response()->json(new PaginationResponse(
            status: 200,
            message: 'Success get family admin.',
            page: $resource->currentPage(),
            totalPage: $resource->lastPage(),
            totalData: $resource->total(),
            resource: $resource,
        ), 200);
    }

    /**
     * Update the specified resource in storage.
     */
    #[OA\Put(
        path: '/family/{id}',
        summary: 'Update family',
        description: 'Requires family-admin role. name is an envelope v3 signed by the caller for context '
            .'(families, id, name, id, revision); revision must be the stored revision + 1.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'revision', 'key_version'],
                properties: [
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'revision', type: 'integer', description: 'Stored revision + 1'),
                    new OA\Property(property: 'key_version', type: 'integer', description: 'The family key version name was sealed for (the stored one)'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success update family', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Revision is not stored + 1 (data.revision is the stored one); or '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', new EnvelopeV3((string) auth('api')->id())],
            'revision' => 'required|integer|min:2',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update family', $validator->errors()), 400);
        }

        try {
            $this->familyService->updateFamily(familyId: $id, name: $request->name, revision: $request->integer('revision'));

            return response()->json(new BaseResponse(200, 'Success update family', ['id' => $id, 'revision' => $request->integer('revision')]));
        } catch (RevisionConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['revision' => $e->currentRevision]), 409);
        } catch (FamilyException $e) {
            Log::error('Failed to update family: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to update family: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to update family', $e->getMessage()), 500);
        }
    }

    #[OA\Put(
        path: '/family/{id}/profile',
        summary: 'Set my name in the family',
        description: 'Active members. display_name is an envelope v3 written by the caller and sealed to the family key, '
            .'context (family_members, caller id, display_name, family id, revision); revision must be the stored '
            .'display_name_revision + 1 (409 with data.revision otherwise). Member lists return it as display_name. '
            .'It is cleared when the member leaves or is revoked, and re-sealed by key rotations.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['display_name', 'revision', 'key_version'],
                properties: [
                    new OA\Property(property: 'display_name', type: 'string', description: 'Envelope v3'),
                    new OA\Property(property: 'revision', type: 'integer', description: 'Stored display_name_revision + 1'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ revision }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Revision is not stored + 1 (data.revision); or '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function updateProfile(Request $request, string $id): JsonResponse
    {
        $caller = (string) auth('api')->id();

        $validator = Validator::make($request->all(), [
            'display_name' => ['required', new EnvelopeV3($caller)],
            'revision' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update family profile', $validator->errors()), 400);
        }

        try {
            $this->familyService->updateDisplayName($id, $caller, $request->display_name, $request->integer('revision'));

            return response()->json(new BaseResponse(200, 'Success update family profile', ['revision' => $request->integer('revision')]));
        } catch (RevisionConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['revision' => $e->currentRevision]), 409);
        } catch (Exception $e) {
            Log::error('Failed to update family profile: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to update family profile', $e->getMessage()), 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    /**
     * The current user's own wrapped family private key. 404-like "pending"
     * status if an admin hasn't wrapped it for them yet (see getPendingKeys).
     */
    #[OA\Get(
        path: '/family/{id}/my-key',
        summary: 'Get my wrapped family key',
        description: "The current user's own wrapped family private key. Indicates a pending state if an admin "
            .'has not wrapped it for them yet (see /family/{id}/pending-keys).',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Success get family key', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Business error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function myKey(Request $request, string $id): JsonResponse
    {
        try {
            $memberKey = $this->familyService->getMyMemberKey(
                familyId: $id,
                token: $request->bearerToken()
            );

            return response()->json(new BaseResponse(200, 'Success get family key.', $memberKey));
        } catch (FamilyException $e) {
            Log::error('Failed to get family key: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to get family key: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to get family key', $e->getMessage()), 500);
        }
    }

    /**
     * Members who joined but don't have a wrapped family key yet, with their
     * public key so the admin's client can wrap the family private key for them.
     */
    #[OA\Get(
        path: '/family/{id}/pending-keys',
        summary: 'List members pending a wrapped family key',
        description: 'Requires family-admin role. Returns members who joined but do not have a wrapped family key '
            .'yet, with their public key so the admin can wrap the family private key for them.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Success get pending family members', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function pendingKeys(Request $request, string $id): JsonResponse
    {
        try {
            $pending = $this->familyService->getPendingMembers($id);

            return response()->json(new BaseResponse(200, 'Success get pending family members.', $pending));
        } catch (Exception $e) {
            Log::error('Failed to get pending family members: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to get pending family members', $e->getMessage()), 500);
        }
    }

    /**
     * Admin uploads a wrapped family private key for a specific pending member.
     */
    #[OA\Post(
        path: '/family/{id}/member-key',
        summary: 'Grant member a wrapped family key',
        description: 'Requires family-admin role. Uploads a wrapped family private key for a specific pending member, '
            .'as an envelope v3 signed by the caller with context (family_member_keys, user_id, wrapped_private_key, '
            .'family id, key_version). Wrap only to a public key whose fingerprint the admin verified. key_version '
            .'names the family key the wrap was sealed for; if a rotation got there first the answer is 409 with '
            .'data.key_version, and the admin re-wraps the current key. recipient_public_key is the member public '
            .'key (from pending-keys) the wrap was sealed to; if the member has replaced it since (credential reset), '
            .'the answer is 409 with data.user_id instead, and the admin fetches pending-keys and verifies the new key.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_id', 'wrapped_private_key', 'key_version', 'recipient_public_key'],
                properties: [
                    new OA\Property(property: 'user_id', type: 'string'),
                    new OA\Property(property: 'wrapped_private_key', type: 'string', description: 'Envelope v3'),
                    new OA\Property(property: 'key_version', type: 'integer', description: 'The family key version the wrap was sealed for (the stored one)'),
                    new OA\Property(property: 'recipient_public_key', type: 'string', description: 'The member public key the wrap was sealed to, exactly as pending-keys returned it'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success grant family key', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'key_version is not the stored one (data.key_version is the stored one), recipient_public_key is no longer the member key (data.user_id), or the member already holds the key (data.reason = already_granted; only a rotation replaces a wrap)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function grantMemberKey(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|string',
            'wrapped_private_key' => ['required', new EnvelopeV3((string) auth('api')->id())],
            'key_version' => 'required|integer|min:1',
            'recipient_public_key' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to grant family key', $validator->errors()), 400);
        }

        try {
            $this->familyService->grantMemberKey(
                familyId: $id,
                userId: $request->user_id,
                wrappedPrivateKey: $request->wrapped_private_key,
                keyVersion: $request->integer('key_version'),
                recipientPublicKey: $request->string('recipient_public_key')->toString(),
                token: $request->bearerToken()
            );

            return response()->json(new BaseResponse(200, 'Success grant family key.'));
        } catch (RevisionConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['key_version' => $e->currentRevision]), 409);
        } catch (RecipientKeyChangedException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['user_id' => $e->userId]), 409);
        } catch (FamilyConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), $e->data + ['reason' => 'already_granted']), 409);
        } catch (FamilyException $e) {
            Log::error('Failed to grant family key: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to grant family key: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to grant family key', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/family/{id}/invite',
        summary: 'Invite a member to the family',
        description: 'Requires family-admin role. Replaces the family\'s previous invitation; it lives 300 seconds and '
            .'admits one person. With totp_seed, unseal_key and sealed_preview (all three or none) it is a time-based '
            .'invitation (docs/encryption.md §9.3): joining needs the current code, and only the member who joins is '
            .'handed unseal_key. The server never sees the invite secret, the preview key or the Family Secret Key.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Client-generated invitation id (lowercase UUID), required with the fields below: it is part of their AAD. 409 if taken'),
                    new OA\Property(property: 'totp_seed', type: 'string', description: '32 bytes base64: HKDF(invite_secret, "uangku-invite-totp-v1")'),
                    new OA\Property(property: 'unseal_key', type: 'string', description: '32 bytes base64: the random key that sealed the Family Secret Key in the QR'),
                    new OA\Property(property: 'sealed_preview', type: 'string', description: 'Sealed blob under HKDF(invite_secret, "uangku-invite-preview-v1"), AAD uangku-invite-v1|preview|<id>'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ id, family, inviter_id, time_based, expired_at_datetime, expired_at_timestamp }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many requests', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function inviteMember(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id' => ['nullable', 'required_with:totp_seed', 'string', 'regex:'.EncryptionHelper::UUID_PATTERN],
            'totp_seed' => ['nullable', 'required_with:id,unseal_key,sealed_preview', new Base64Bytes(32)],
            'unseal_key' => ['nullable', 'required_with:totp_seed,sealed_preview', new Base64Bytes(32)],
            'sealed_preview' => ['nullable', 'required_with:totp_seed,unseal_key', new SealedBlob(1, self::SEALED_PREVIEW_MAX_BYTES)],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to invite family member', $validator->errors()), 400);
        }

        try {
            $familyInvitation = $this->familyService->inviteMember(
                familyId: $id,
                token: $request->bearerToken(),
                timeBased: $request->filled('totp_seed') ? $request->only(['id', 'totp_seed', 'unseal_key', 'sealed_preview']) : null,
            );

            return response()->json(new BaseResponse(200, 'Success invite family member', $familyInvitation), 200);
        } catch (FamilyConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), $e->data), 409);
        } catch (FamilyException $e) {
            Log::error('Failed to invite family member: '.$e->getMessage());
            // 403: the caller stopped being an admin after the route check.
            $status = $e->getCode() === 403 ? 403 : 400;

            return response()->json(new BaseResponse($status, $e->getMessage()), $status);
        } catch (Exception $e) {
            Log::error('Failed to invite family member: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to invite family member', $e->getMessage()), 500);
        }
    }

    #[OA\Get(
        path: '/family/invite/{invitation_id}/preview',
        summary: 'Preview a time-based family invitation',
        description: 'For anyone signed in who holds the invitation id (from the QR). Returns the preview the inviting '
            .'client sealed (family name, inviter name; opened with the preview key from the QR), the number of active '
            .'members and when the invitation expires. 404 for an unknown, used or expired invitation, and for one '
            .'that is not time-based.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'invitation_id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: '{ id, family, sealed_preview, member_count, expires_at }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 404, description: 'No such invitation', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many requests', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function invitationPreview(string $invitationId): JsonResponse
    {
        $preview = $this->familyService->getInvitationPreview($invitationId);

        if ($preview === null) {
            return response()->json(new BaseResponse(404, 'Family invitation not found'), 404);
        }

        return response()->json(new BaseResponse(200, 'Success get family invitation preview.', $preview));
    }

    #[OA\Post(
        path: '/family/join',
        summary: 'Respond to a family invitation',
        description: 'Rejected (400) while the user is an active member of a family. Former members of any family '
            .'may join; returning to a family restores neither the old admin role nor the old wallet access. '
            .'An invitation is found by invitation_id + family_id, by invitation_id alone (QR) or by code alone '
            .'(typed). A time-based invitation needs code, its current 8-character join code (Crockford base32; '
            .'I/L/O, spaces and dashes are folded), and admits 5 wrong codes before it is burned; the member who '
            .'joins it gets unseal_key. Returns { id, family, role, public_key, key_version, key_status, '
            .'has_secret_key, unseal_key? }.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'invitation_id', type: 'string'),
                    new OA\Property(property: 'family_id', type: 'string'),
                    new OA\Property(property: 'code', type: 'string', example: '7K3M-9QXA'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success response family invitation', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Too many requests', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function responseInvitation(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'invitation_id' => 'required_without:code|string',
            'family_id' => 'sometimes|string',
            'code' => 'required_without:invitation_id|string|max:32',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to response family invitation', $validator->errors()), 400);
        }

        try {
            $responseInvitation = $this->familyService->responseInvitation(
                input: $request->only(['invitation_id', 'family_id', 'code']),
                token: $request->bearerToken(),
            );

            return response()->json(new BaseResponse(
                200,
                'Success response family invitation.',
                $responseInvitation
            ));
        } catch (FamilyRotationException $e) {
            return response()->json(new BaseResponse($e->status, $e->getMessage(), $e->data), $e->status);
        } catch (FamilyException $e) {
            Log::error('Failed to response family invitation: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to response family invitation: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to response family invitation', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/family/{id}/admin',
        summary: 'Grant admin role to a family member',
        description: 'Requires family-admin role. The target must be an active member (400 otherwise).',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_id'],
                properties: [new OA\Property(property: 'user_id', type: 'string')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Success grant admin family', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function grantAdmin(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to grant admin family', $validator->errors()), 400);
        }

        try {
            $this->familyService->grantAdmin(
                familyId: $id,
                userId: $request->user_id,
                token: $request->bearerToken()
            );

            return response()->json(new BaseResponse(
                200,
                'Success grant admin family.'
            ));
        } catch (FamilyException $e) {
            Log::error('Failed to grant admin family: '.$e->getMessage());
            $status = $e->getCode() === 403 ? 403 : 400;

            return response()->json(new BaseResponse($status, $e->getMessage()), $status);
        } catch (Exception $e) {
            Log::error('Failed to grant admin family: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to grant admin family', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/family/{id}/member/{userId}/revoke',
        summary: 'Revoke a family member',
        description: 'Requires family-admin role. Also removes the wrapped family key, deactivates access to the '
            .'family wallets and cancels the open invitation; an admin role is not kept. The owner cannot be '
            .'revoked (400).',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Success revoke family member', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Business error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function revokeMember(Request $request, string $id, string $userId): JsonResponse
    {
        try {
            $this->familyService->revokeMember(
                familyId: $id,
                userId: $userId,
                token: $request->bearerToken()
            );

            return response()->json(new BaseResponse(
                200,
                'Success revoke family member.'
            ));
        } catch (FamilyException $e) {
            Log::error('Failed to revoke family member: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to revoke family member: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to revoke family member', $e->getMessage()), 500);
        }
    }

    #[OA\Post(
        path: '/family/{id}/admin/{userId}/revoke',
        summary: 'Revoke admin role from a family member',
        description: 'Requires family-admin role.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Success revoke family admin', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Business error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function revokeAdmin(Request $request, string $id, string $userId): JsonResponse
    {
        try {
            $this->familyService->revokeAdmin(
                familyId: $id,
                userId: $userId,
                token: $request->bearerToken()
            );

            return response()->json(new BaseResponse(
                200,
                'Success revoke family admin.'
            ));
        } catch (FamilyException $e) {
            Log::error('Failed to revoke family admin: '.$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error('Failed to revoke family admin: '.$e->getMessage());

            return response()->json(new BaseResponse(500, 'Failed to revoke family admin', $e->getMessage()), 500);
        }
    }
}
