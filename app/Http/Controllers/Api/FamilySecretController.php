<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\FamilyConflictException;
use App\Exceptions\FamilyException;
use App\Exceptions\RecipientKeyChangedException;
use App\Exceptions\RevisionConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Rules\EnvelopeV3;
use App\Rules\SealedBlob;
use App\Services\Family\FamilyService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/**
 * Family Secret Key (docs/encryption.md §9.2): a member who holds the secret opens the family key
 * without an admin. The server stores what the clients seal and never sees the secret or the KEK.
 */
class FamilySecretController extends Controller
{
    public function __construct(private readonly FamilyService $familyService) {}

    #[OA\Get(
        path: '/family/{id}/secret-wrap',
        summary: 'Get the Family Secret Key wrap of the family key',
        description: 'Active members only. The current family private key sealed under the key derived from the Family '
            .'Secret Key, with the public key it must match and the key_version and secret_generation of its AAD. '
            .'Only the latest version is ever served. 404 when the family has no Family Secret Key. Rate limited and '
            .'recorded in the family audit log.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: '{ public_key, key_version, secret_generation, secret_wrapped_private_key, secret_kek (admins only) }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 403, description: 'Not an active member', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'The family has no Family Secret Key', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'Too many requests', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function show(string $id): JsonResponse
    {
        return $this->respond('get family secret wrap', function () use ($id) {
            $wrap = $this->familyService->getSecretWrap($id, (string) auth('api')->id());

            if ($wrap === null) {
                return response()->json(new BaseResponse(404, 'This family has no Family Secret Key'), 404);
            }

            return response()->json(new BaseResponse(200, 'Success get family secret wrap.', $wrap));
        });
    }

    #[OA\Post(
        path: '/family/{id}/my-key',
        summary: 'Store my own wrap of the family key',
        description: 'For a pending member of a family with a Family Secret Key, who opened the key with it: an envelope '
            .'v3 written and sealed by the caller to their own public key, context (family_member_keys, caller id, '
            .'wrapped_private_key, family id, key_version). recipient_public_key must be the caller\'s current key (409 '
            .'with data.user_id otherwise), key_version the stored one (409 with data.key_version). 409 with data.reason '
            .'= already_granted for a member who holds a wrap, no_secret_key for a family without a Family Secret Key.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['wrapped_private_key', 'key_version', 'recipient_public_key'],
                properties: [
                    new OA\Property(property: 'wrapped_private_key', type: 'string', description: 'Envelope v3'),
                    new OA\Property(property: 'key_version', type: 'integer'),
                    new OA\Property(property: 'recipient_public_key', type: 'string', description: 'The caller\'s own public key the wrap was sealed to'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Stored', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Stale key_version or recipient key, already granted, or no Family Secret Key', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function selfGrant(Request $request, string $id): JsonResponse
    {
        $caller = (string) auth('api')->id();

        $validator = Validator::make($request->all(), [
            'wrapped_private_key' => ['required', new EnvelopeV3($caller)],
            'key_version' => 'required|integer|min:1',
            'recipient_public_key' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to store family key', $validator->errors()), 400);
        }

        return $this->respond('store family key', function () use ($request, $id, $caller) {
            $this->familyService->selfGrantKey(
                familyId: $id,
                userId: $caller,
                wrappedPrivateKey: $request->wrapped_private_key,
                keyVersion: $request->integer('key_version'),
                recipientPublicKey: $request->string('recipient_public_key')->toString(),
            );

            return response()->json(new BaseResponse(200, 'Success store family key.'));
        });
    }

    #[OA\Put(
        path: '/family/{id}/secret',
        summary: 'Set or change the Family Secret Key',
        description: 'Requires family-admin role. Replaces the secret wrap of the current family key and the sealed KEK; '
            .'the previous Family Secret Key opens nothing afterwards. secret_generation must be the stored one + 1 (409 '
            .'with data.secret_generation otherwise; 1 sets a first secret), key_version the stored one (409 with '
            .'data.key_version). Recommended together with a rotation after a revoke: a revoked member still knows the '
            .'old secret.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['secret_wrapped_private_key', 'secret_kek', 'key_version', 'secret_generation'],
                properties: [
                    new OA\Property(property: 'secret_wrapped_private_key', type: 'string', description: 'Sealed blob, AAD uangku-fsk-v1|family|key_version|secret_generation'),
                    new OA\Property(property: 'secret_kek', type: 'string', description: 'Envelope v3 sealed to the family key of key_version, context (family_keys, family id, secret_kek, family id, secret_generation)'),
                    new OA\Property(property: 'key_version', type: 'integer'),
                    new OA\Property(property: 'secret_generation', type: 'integer', description: 'Stored secret_generation + 1'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ secret_generation }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Stale key_version or secret_generation', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, string $id): JsonResponse
    {
        $caller = (string) auth('api')->id();

        $validator = Validator::make($request->all(), [
            'secret_wrapped_private_key' => ['required', new SealedBlob(FamilyRotationController::SECRET_WRAP_MIN_PLAINTEXT)],
            'secret_kek' => ['required', new EnvelopeV3($caller)],
            'key_version' => 'required|integer|min:1',
            'secret_generation' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to change the Family Secret Key', $validator->errors()), 400);
        }

        return $this->respond('change the Family Secret Key', function () use ($request, $id, $caller) {
            $this->familyService->changeSecretKey(
                familyId: $id,
                userId: $caller,
                secretWrappedPrivateKey: $request->secret_wrapped_private_key,
                secretKek: $request->secret_kek,
                keyVersion: $request->integer('key_version'),
                secretGeneration: $request->integer('secret_generation'),
            );

            return response()->json(new BaseResponse(200, 'Success change the Family Secret Key.', [
                'secret_generation' => $request->integer('secret_generation'),
            ]));
        });
    }

    /**
     * @param  callable(): JsonResponse  $step
     */
    private function respond(string $action, callable $step): JsonResponse
    {
        try {
            return $step();
        } catch (RevisionConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['key_version' => $e->currentRevision]), 409);
        } catch (RecipientKeyChangedException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['user_id' => $e->userId]), 409);
        } catch (FamilyConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), $e->data), 409);
        } catch (FamilyException $e) {
            Log::error("Failed to {$action}: ".$e->getMessage());
            // 403: the caller lost the membership (or admin role) the route checked, before the lock.
            $status = $e->getCode() === 403 ? 403 : 400;

            return response()->json(new BaseResponse($status, $e->getMessage()), $status);
        } catch (Exception $e) {
            Log::error("Failed to {$action}: ".$e->getMessage());

            return response()->json(new BaseResponse(500, "Failed to {$action}", $e->getMessage()), 500);
        }
    }
}
