<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GeneralException;
use App\Exceptions\TransferConflictException;
use App\Exceptions\WalletDeletionRequestedException;
use App\Helpers\EncryptionHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Rules\EnvelopeV3;
use App\Services\Transfer\TransferService;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'TransferSide',
    required: ['transaction_id', 'wallet', 'amount', 'balance'],
    properties: [
        new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid', description: 'Client-generated id (lowercase UUID) of this side\'s transaction; part of the envelope context'),
        new OA\Property(property: 'wallet', type: 'string', format: 'uuid', description: 'Lowercase UUID'),
        new OA\Property(property: 'amount', type: 'string', description: 'Envelope v3 of the positive amount, context (transactions, transaction_id, amount, wallet, 1)'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Envelope v3, context (transactions, transaction_id, note, wallet, 1)'),
        new OA\Property(property: 'snapshot_id', type: 'string', nullable: true, description: 'The wallet\'s last snapshot; required once the wallet has one'),
        new OA\Property(property: 'balance', type: 'string', description: 'Envelope v3 of the wallet\'s new balance, context (wallet_snapshots, wallet, balance, wallet, last snapshot revision + 1)'),
    ]
)]
#[OA\Schema(
    schema: 'TransferSideUpdate',
    required: ['wallet', 'amount', 'revision', 'snapshot_id', 'balance'],
    properties: [
        new OA\Property(property: 'wallet', type: 'string', format: 'uuid', description: 'The wallet this side was recorded in (lowercase UUID)'),
        new OA\Property(property: 'amount', type: 'string', description: 'Envelope v3 for that revision'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Envelope v3 for that revision; omitted or null clears the note'),
        new OA\Property(property: 'revision', type: 'integer', description: 'This side\'s stored revision + 1 (409 otherwise). The two sides can differ.'),
        new OA\Property(property: 'snapshot_id', type: 'string', format: 'uuid', description: 'The wallet\'s last snapshot'),
        new OA\Property(property: 'balance', type: 'string', description: 'Envelope v3 of the wallet\'s new balance for the next snapshot revision'),
    ]
)]
#[OA\Schema(
    schema: 'TransferSideDelete',
    required: ['wallet', 'revision', 'snapshot_id', 'balance'],
    properties: [
        new OA\Property(property: 'wallet', type: 'string', format: 'uuid', description: 'The wallet this side was recorded in (lowercase UUID)'),
        new OA\Property(property: 'revision', type: 'integer', description: 'This side\'s stored revision, not + 1 (409 otherwise)'),
        new OA\Property(property: 'snapshot_id', type: 'string', format: 'uuid', description: 'The wallet\'s last snapshot'),
        new OA\Property(property: 'balance', type: 'string', description: 'Envelope v3 of the balance without the transfer, for the next snapshot revision'),
    ]
)]
class TransferController extends Controller
{
    private const UUID_RULES = ['required', 'string', 'regex:'.EncryptionHelper::UUID_PATTERN];

    private const CONFLICT_DOC = 'The transfer was changed meanwhile: `data.revisions` has the stored `{ out, in }`. Family wallet: ';

    public function __construct(private readonly TransferService $transferService) {}

    #[OA\Post(
        path: '/transaction/transfer',
        summary: 'Transfer between two wallets',
        description: 'Records a transfer as two transactions sharing a `transfer_id`, `out` in the source wallet and `in` in the destination, each with its wallet\'s next balance snapshot; all or nothing. Requires access to both wallets. Each side is sealed to the key of its own wallet\'s owner. The server cannot check that both amounts are equal: the client must seal the same one.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['transfer_id', 'out', 'in'],
                properties: [
                    new OA\Property(property: 'transfer_id', type: 'string', format: 'uuid', description: 'Client-generated id (lowercase UUID). Keep it when trying again, so a transfer is never recorded twice.'),
                    new OA\Property(property: 'transaction_date', type: 'string', format: 'date', nullable: true, description: 'Day the transfer happened (Y-m-d). Defaults to today in Asia/Jakarta.'),
                    new OA\Property(property: 'out', ref: '#/components/schemas/TransferSide'),
                    new OA\Property(property: 'in', ref: '#/components/schemas/TransferSide'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Transfer created successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error, e.g. the same wallet twice or an outdated snapshot. `data.transfer_id` only means that an id is taken, not that this transfer is recorded: look for it in `GET /transaction`.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to one of the wallets', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Family wallet: '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $writer = (string) auth('api')->id();
        $uuid = self::UUID_RULES;
        $envelope = new EnvelopeV3($writer);

        $rules = [
            'transfer_id' => [...$uuid, 'unique:transactions,transfer_id'],
            'transaction_date' => TransactionController::TRANSACTION_DATE_RULES,
        ];

        foreach (['out', 'in'] as $side) {
            $rules += [
                "{$side}.transaction_id" => [...$uuid, 'unique:transactions,id'],
                "{$side}.wallet" => $uuid,
                "{$side}.amount" => ['required', $envelope],
                "{$side}.description" => ['nullable', $envelope],
                "{$side}.snapshot_id" => ['nullable', 'uuid'],
                "{$side}.balance" => ['required', $envelope],
            ];
        }

        $rules['in.transaction_id'][] = 'different:out.transaction_id';
        $rules['in.wallet'][] = 'different:out.wallet';

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to create transfer', $validator->errors()), 400);
        }

        try {
            $transfer = $this->transferService->createTransfer(
                userId: $writer,
                transferId: $request->input('transfer_id'),
                out: $request->input('out'),
                in: $request->input('in'),
                transactionDate: $request->input('transaction_date'),
            );

            return response()->json(new BaseResponse(201, 'Transfer created successfully', $transfer), 201);
        } catch (WalletDeletionRequestedException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage()), 409);
        } catch (UniqueConstraintViolationException) {
            // Taken since the validation, usually by the same request sent twice at once.
            return response()->json(new BaseResponse(400, 'Failed to create transfer', [
                'transfer_id' => ['The transfer id or a transaction id has already been taken.'],
            ]), 400);
        } catch (AuthorizationException $e) {
            return response()->json(new BaseResponse(403, $e->getMessage()), 403);
        } catch (GeneralException $e) {
            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            return response()->json(new BaseResponse(500, 'Failed to create transfer', $e->getMessage()), 500);
        }
    }

    #[OA\Put(
        path: '/transaction/transfer/{id}',
        summary: 'Update transfer',
        description: 'Changes both sides of a transfer and adds a balance snapshot to each wallet; all or nothing. Requires access to both wallets, which must be the ones it was recorded in: they cannot be changed.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'The `transfer_id`', schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['out', 'in'],
                properties: [
                    new OA\Property(property: 'transaction_date', type: 'string', format: 'date', nullable: true, description: 'Omitted or null keeps the stored date.'),
                    new OA\Property(property: 'out', ref: '#/components/schemas/TransferSideUpdate'),
                    new OA\Property(property: 'in', ref: '#/components/schemas/TransferSideUpdate'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Transfer updated successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error, e.g. an outdated snapshot, or no such transfer between these wallets', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to one of the wallets', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: self::CONFLICT_DOC.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, string $id): JsonResponse
    {
        $envelope = new EnvelopeV3((string) auth('api')->id());

        $rules = ['transaction_date' => TransactionController::TRANSACTION_DATE_RULES];

        foreach (['out', 'in'] as $side) {
            $rules += [
                "{$side}.wallet" => self::UUID_RULES,
                "{$side}.amount" => ['required', $envelope],
                "{$side}.description" => ['nullable', $envelope],
                "{$side}.revision" => ['required', 'integer', 'min:2'],
                "{$side}.snapshot_id" => ['required', 'uuid'],
                "{$side}.balance" => ['required', $envelope],
            ];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update transfer', $validator->errors()), 400);
        }

        try {
            $transfer = $this->transferService->updateTransfer(
                userId: (string) auth('api')->id(),
                transferId: $id,
                out: $request->input('out'),
                in: $request->input('in'),
                transactionDate: $request->input('transaction_date'),
            );

            return response()->json(new BaseResponse(200, 'Transfer updated successfully', $transfer), 200);
        } catch (TransferConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['revisions' => $e->currentRevisions]), 409);
        } catch (AuthorizationException $e) {
            return response()->json(new BaseResponse(403, $e->getMessage()), 403);
        } catch (GeneralException $e) {
            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            return response()->json(new BaseResponse(500, 'Failed to update transfer', $e->getMessage()), 500);
        }
    }

    #[OA\Delete(
        path: '/transaction/transfer/{id}',
        summary: 'Delete transfer',
        description: 'Deletes both sides of a transfer and adds a snapshot of the reversed balance to each wallet; all or nothing. Requires access to both wallets, which must be the ones it was recorded in.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'The `transfer_id`', schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['out', 'in'],
                properties: [
                    new OA\Property(property: 'out', ref: '#/components/schemas/TransferSideDelete'),
                    new OA\Property(property: 'in', ref: '#/components/schemas/TransferSideDelete'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Transfer deleted successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error, e.g. an outdated snapshot, or no such transfer between these wallets', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to one of the wallets', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: self::CONFLICT_DOC.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Request $request, string $id): JsonResponse
    {
        $envelope = new EnvelopeV3((string) auth('api')->id());
        $rules = [];

        foreach (['out', 'in'] as $side) {
            $rules += [
                "{$side}.wallet" => self::UUID_RULES,
                "{$side}.revision" => ['required', 'integer', 'min:1'],
                "{$side}.snapshot_id" => ['required', 'uuid'],
                "{$side}.balance" => ['required', $envelope],
            ];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to delete transfer', $validator->errors()), 400);
        }

        try {
            $this->transferService->deleteTransfer(
                userId: (string) auth('api')->id(),
                transferId: $id,
                out: $request->input('out'),
                in: $request->input('in'),
            );

            return response()->json(new BaseResponse(200, 'Transfer deleted successfully'), 200);
        } catch (TransferConflictException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage(), ['revisions' => $e->currentRevisions]), 409);
        } catch (AuthorizationException $e) {
            return response()->json(new BaseResponse(403, $e->getMessage()), 403);
        } catch (GeneralException $e) {
            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            return response()->json(new BaseResponse(500, 'Failed to delete transfer', $e->getMessage()), 500);
        }
    }
}
