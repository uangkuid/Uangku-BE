<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GeneralException;
use App\Helpers\EncryptionHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Rules\EnvelopeV3;
use App\Services\Transfer\TransferService;
use Exception;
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
class TransferController extends Controller
{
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
            new OA\Response(response: 400, description: 'Validation or business error, e.g. the same wallet twice or an outdated snapshot. `data.transfer_id` means this transfer is already recorded.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to one of the wallets', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Family wallet: '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $writer = (string) auth('api')->id();
        $uuid = ['required', 'string', 'regex:'.EncryptionHelper::UUID_PATTERN];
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
        } catch (UniqueConstraintViolationException) {
            // The same request, sent twice at once: the other one passed the validation too.
            return response()->json(new BaseResponse(400, 'Failed to create transfer', [
                'transfer_id' => ['The transfer id has already been taken.'],
            ]), 400);
        } catch (GeneralException $e) {
            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            return response()->json(new BaseResponse(500, 'Failed to create transfer', $e->getMessage()), 500);
        }
    }
}
