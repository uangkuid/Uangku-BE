<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\FamilyConflictException;
use App\Exceptions\FamilyException;
use App\Exceptions\FamilyRotationException;
use App\Exceptions\RecipientKeyChangedException;
use App\Exceptions\RevisionConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Rules\EnvelopeV3;
use App\Rules\RsaPublicKey;
use App\Rules\SealedBlob;
use App\Services\FamilyRotation\FamilyRotationService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Family key rotation that re-seals the family's live data to the new key (docs/encryption.md §9).
 * Every route needs the family-admin role; all but `start` and `abort` are for the admin who started
 * the rotation only (403 otherwise).
 */
class FamilyRotationController extends Controller
{
    /** Re-sealed envelopes accepted per staging request. */
    private const MAX_BATCH = 200;

    /** Smallest plaintext of a secret wrap: an RSA-4096 private key in PKCS#8 DER is ~2.3 KB. */
    public const SECRET_WRAP_MIN_PLAINTEXT = 2048;

    /** Fields that hold envelopes sealed to the family key, per table. */
    private const FIELDS = [
        'families' => ['name'],
        'family_members' => ['display_name'],
        'wallets' => ['name', 'amount'],
        'transactions' => ['amount', 'note'],
        'wallet_snapshots' => ['balance'],
    ];

    public function __construct(private readonly FamilyRotationService $familyRotationService) {}

    #[OA\Post(
        path: '/family/{id}/rotation',
        summary: 'Start a family key rotation',
        description: 'Requires family-admin role. Opens a rotation to key_version (stored + 1) and locks the family\'s '
            .'data for writing: family, wallet and transaction writes answer 423 with data.expires_at until the commit, '
            .'an abort, or 15 minutes without activity from the admin who started it. 409 with data.expires_at if a '
            .'rotation is already in progress; 409 with data.key_version if key_version is not stored + 1.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['key_version'],
                properties: [new OA\Property(property: 'key_version', type: 'integer', description: 'Stored key_version + 1')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Rotation started: { id, key_version, expires_at }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 409, description: 'Already in progress, or wrong key_version', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
        ]
    )]
    public function start(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'key_version' => 'required|integer|min:2',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to start family key rotation', $validator->errors()), 400);
        }

        return $this->respond('start family key rotation', function () use ($request, $id) {
            $rotation = $this->familyRotationService->start($id, (string) auth('api')->id(), $request->integer('key_version'));

            return response()->json(new BaseResponse(200, 'Family key rotation started.', [
                'id' => $rotation->id,
                'key_version' => $rotation->key_version,
                'expires_at' => $rotation->toArray()['expires_at'],
            ]));
        });
    }

    #[OA\Get(
        path: '/family/{id}/rotation/records',
        summary: 'Family data to re-seal',
        description: 'For the admin who started the rotation. One page of every envelope of the family\'s live data: '
            .'the family name, its wallets, the live transactions of those wallets and the latest snapshot of each '
            .'wallet. Each item is { table, record_id, field, scope, revision, envelope }; re-seal it to the new key '
            .'for revision + 1. Extends the rotation.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', maximum: 200)),
        ],
        responses: [
            new OA\Response(response: 200, description: '{ data: [...], meta: { current_page, last_page, per_page, total } }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 403, description: 'Not the admin who started the rotation', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 404, description: 'No rotation in progress', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
        ]
    )]
    public function records(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:'.self::MAX_BATCH,
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to get rotation records', $validator->errors()), 400);
        }

        return $this->respond('get rotation records', function () use ($request, $id) {
            $page = $this->familyRotationService->records(
                familyId: $id,
                userId: (string) auth('api')->id(),
                page: (int) $request->query('page', 1),
                perPage: (int) $request->query('per_page', self::MAX_BATCH),
            );

            return response()->json(new BaseResponse(200, 'Success get rotation records.', $page));
        });
    }

    #[OA\Post(
        path: '/family/{id}/rotation/records',
        summary: 'Stage re-sealed family data',
        description: 'For the admin who started the rotation. Up to 200 records, each { table, record_id, field, '
            .'revision, envelope } with revision = stored + 1 and an envelope v3 signed by the caller. The batch is '
            .'rejected as a whole: 400 with the record if it is not live data of this family, 409 with the record and '
            .'data.revision (stored) if the record changed. Staging the same field again replaces it. Nothing is '
            .'written to the family\'s data before the commit. Extends the rotation. Send rotation_id, the id the start '
            .'returned: 409 with data.reason = rotation_replaced when another rotation has been started since.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['records'],
                properties: [
                    new OA\Property(property: 'rotation_id', type: 'string', description: 'The id the rotation start returned; checked when sent'),
                    new OA\Property(
                        property: 'records',
                        type: 'array',
                        items: new OA\Items(
                            required: ['table', 'record_id', 'field', 'revision', 'envelope'],
                            properties: [
                                new OA\Property(property: 'table', type: 'string', enum: ['families', 'wallets', 'transactions', 'wallet_snapshots', 'family_members']),
                                new OA\Property(property: 'record_id', type: 'string'),
                                new OA\Property(property: 'field', type: 'string'),
                                new OA\Property(property: 'revision', type: 'integer'),
                                new OA\Property(property: 'envelope', type: 'string'),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ staged }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 409, description: 'A record changed since the manifest', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
        ]
    )]
    public function stage(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'rotation_id' => 'nullable|uuid',
            'records' => 'required|array|min:1|max:'.self::MAX_BATCH,
            'records.*.table' => ['required', 'string', Rule::in(array_keys(self::FIELDS))],
            'records.*.record_id' => 'required|string|uuid',
            'records.*.field' => 'required|string',
            'records.*.revision' => 'required|integer|min:2',
            'records.*.envelope' => ['required', new EnvelopeV3((string) auth('api')->id())],
        ]);

        $validator->after(function ($validator) use ($request) {
            foreach ((array) $request->input('records', []) as $index => $record) {
                $table = $record['table'] ?? null;
                $field = $record['field'] ?? null;

                if (is_string($table) && isset(self::FIELDS[$table]) && ! in_array($field, self::FIELDS[$table], true)) {
                    $validator->errors()->add("records.{$index}.field", 'The field is not an envelope of this table.');
                }
            }
        });

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to stage rotation records', $validator->errors()), 400);
        }

        return $this->respond('stage rotation records', function () use ($request, $id) {
            $staged = $this->familyRotationService->stage($id, (string) auth('api')->id(), $request->input('records'), $request->input('rotation_id'));

            return response()->json(new BaseResponse(200, 'Success stage rotation records.', ['staged' => $staged]));
        });
    }

    #[OA\Post(
        path: '/family/{id}/rotation/commit',
        summary: 'Commit a family key rotation',
        description: 'For the admin who started the rotation. In one transaction: every live record of the family must '
            .'have a staged envelope for its stored revision + 1 (409 with data.missing otherwise; the rotation stays '
            .'open), the staged envelopes replace the family\'s data (a snapshot balance becomes a new snapshot), and '
            .'the family keypair is replaced. member_keys must cover every member holding the key (400 otherwise); each '
            .'wrapped_private_key is an envelope v3 signed by the caller for context (family_member_keys, user_id, '
            .'wrapped_private_key, family id, key_version), sealed to recipient_public_key (409 with data.user_id if '
            .'that member has replaced their key). key_version must be the rotation\'s (409 with data.key_version). '
            .'A family with a Family Secret Key also needs secret_wrapped_private_key and secret_kek for the new key '
            .'(docs/encryption.md §9.2), plus secret_generation, the generation the wrap was sealed for: 409 with '
            .'data.reason = secret_wrap_required without them, secret_generation_changed (with data.secret_generation) '
            .'when the secret changed since, and no_secret_key when they are sent for a family that has none. '
            .'secret_change = true replaces the Family Secret Key in the same commit: the secret fields are then '
            .'sealed under a new secret for secret_generation = stored + 1 (409 secret_generation_changed otherwise). '
            .'It requires rotation_id, the id the start returned: 409 with data.reason = rotation_replaced when another '
            .'rotation has been started since.',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['public_key', 'key_version', 'member_keys'],
                properties: [
                    new OA\Property(property: 'public_key', type: 'string'),
                    new OA\Property(property: 'key_version', type: 'integer', description: 'The rotation\'s key_version (stored + 1)'),
                    new OA\Property(
                        property: 'member_keys',
                        type: 'array',
                        items: new OA\Items(
                            required: ['user_id', 'wrapped_private_key', 'recipient_public_key'],
                            properties: [
                                new OA\Property(property: 'user_id', type: 'string'),
                                new OA\Property(property: 'wrapped_private_key', type: 'string'),
                                new OA\Property(property: 'recipient_public_key', type: 'string', description: 'The member public key this wrap was sealed to'),
                            ],
                            type: 'object'
                        )
                    ),
                    new OA\Property(property: 'secret_wrapped_private_key', type: 'string', description: 'Sealed blob: the new private key under the Family Secret Key KEK, AAD uangku-fsk-v1|family|key_version|secret_generation'),
                    new OA\Property(property: 'secret_kek', type: 'string', description: 'Envelope v3 of the KEK sealed to the new family key, context (family_keys, family id, secret_kek, family id, secret_generation)'),
                    new OA\Property(property: 'secret_generation', type: 'integer', description: 'The secret_generation the wrap was sealed for; required with the secret fields'),
                    new OA\Property(property: 'secret_change', type: 'boolean', description: 'The secret fields hold a new Family Secret Key (secret_generation = stored + 1). Default false: the current one is carried over'),
                    new OA\Property(property: 'rotation_id', type: 'string', description: 'The id the rotation start returned; required with secret_change, checked whenever it is sent'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: '{ key_version }', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Missing records, stale key_version, a replaced member key, or a missing/unexpected secret wrap (data.reason)', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
        ]
    )]
    public function commit(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'public_key' => ['required', 'string', new RsaPublicKey],
            'key_version' => 'required|integer|min:2',
            'member_keys' => 'required|array|min:1',
            'member_keys.*.user_id' => 'required|string|distinct',
            'member_keys.*.wrapped_private_key' => ['required', new EnvelopeV3((string) auth('api')->id())],
            'member_keys.*.recipient_public_key' => 'required|string',
            'secret_wrapped_private_key' => ['nullable', 'required_with:secret_kek', 'required_if_accepted:secret_change', new SealedBlob(self::SECRET_WRAP_MIN_PLAINTEXT)],
            'secret_kek' => ['nullable', 'required_with:secret_wrapped_private_key', new EnvelopeV3((string) auth('api')->id())],
            'secret_generation' => 'nullable|required_with:secret_wrapped_private_key|integer|min:1',
            'secret_change' => 'sometimes|boolean',
            'rotation_id' => 'nullable|required_if_accepted:secret_change|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to rotate family key', $validator->errors()), 400);
        }

        return $this->respond('rotate family key', function () use ($request, $id) {
            $this->familyRotationService->commit(
                familyId: $id,
                userId: (string) auth('api')->id(),
                publicKey: $request->public_key,
                keyVersion: $request->integer('key_version'),
                memberKeys: $request->member_keys,
                secretWrappedPrivateKey: $request->input('secret_wrapped_private_key'),
                secretKek: $request->input('secret_kek'),
                secretGeneration: $request->filled('secret_generation') ? $request->integer('secret_generation') : null,
                changesSecret: $request->boolean('secret_change'),
                rotationId: $request->input('rotation_id'),
            );

            return response()->json(new BaseResponse(200, 'Success rotate family key.', ['key_version' => $request->integer('key_version')]));
        });
    }

    #[OA\Delete(
        path: '/family/{id}/rotation',
        summary: 'Abort a family key rotation',
        description: 'Requires family-admin role. Drops the rotation in progress and everything staged for it, '
            .'and releases the write lock. The family\'s data and key are unchanged. 404 when no rotation is in progress '
            .'(none was started, it expired, or a commit landed first).',
        security: [['bearerAuth' => []]],
        tags: ['Family'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Rotation aborted', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 404, description: 'No family key rotation in progress', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
        ]
    )]
    public function abort(string $id): JsonResponse
    {
        return $this->respond('abort family key rotation', function () use ($id) {
            $this->familyRotationService->abort($id, (string) auth('api')->id());

            return response()->json(new BaseResponse(200, 'Family key rotation aborted.'));
        });
    }

    /**
     * Run a rotation step and map its refusals onto the status codes of the contract.
     *
     * @param  callable(): JsonResponse  $step
     */
    private function respond(string $action, callable $step): JsonResponse
    {
        try {
            return $step();
        } catch (FamilyRotationException $e) {
            return response()->json(new BaseResponse($e->status, $e->getMessage(), $e->data ?: null), $e->status);
        } catch (RevisionConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['key_version' => $e->currentRevision]), 409);
        } catch (RecipientKeyChangedException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['user_id' => $e->userId]), 409);
        } catch (FamilyConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), $e->data), 409);
        } catch (FamilyException $e) {
            Log::error("Failed to {$action}: ".$e->getMessage());

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            Log::error("Failed to {$action}: ".$e->getMessage());

            return response()->json(new BaseResponse(500, "Failed to {$action}", $e->getMessage()), 500);
        }
    }
}
