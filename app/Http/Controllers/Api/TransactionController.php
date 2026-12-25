<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\FamilyException;
use App\Exceptions\GeneralException;
use App\Exceptions\RevisionConflictException;
use App\Exceptions\WalletDeletionRequestedException;
use App\Helpers\EncryptionHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Http\Resources\PaginationResponse;
use App\Rules\EnvelopeV3;
use App\Services\Transaction\TransactionService;
use App\Services\User\UserService;
use App\Services\Wallet\WalletService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class TransactionController extends Controller
{
    /** A calendar day; the lower bound keeps out years the databases cannot store. */
    public const TRANSACTION_DATE_RULES = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1970-01-01'];

    protected TransactionService $transactionService;

    protected UserService $userService;

    protected WalletService $walletService;

    public function __construct(
        TransactionService $transactionService,
        UserService $userService,
        WalletService $walletService
    ) {
        $this->transactionService = $transactionService;
        $this->userService = $userService;
        $this->walletService = $walletService;
    }

    /**
     * Display a listing of the resource.
     */
    #[OA\Get(
        path: '/transaction',
        summary: 'List transactions',
        description: '`start_date` and `end_date` are inclusive and compared with `transaction_date`. Newest date first, then newest recorded. Without `family_id`: what the caller recorded, in every wallet they can use. With it: what anyone recorded in that family\'s wallets the caller has access to. `recorded_by` is who created the transaction, `users` who last created or edited it, which a key rotation does not change: the signer of the envelopes is their `kid`. `sub_categories` is null when there is none, or when it is one the caller has no access to. `wallet.family_id` and `wallet.key_version` (the family key version of the envelopes) are null for a personal wallet. `transfer` is null unless the transaction is one side of a transfer: `{ id, direction (out or in), counterpart: { transaction_id, wallet_id } }`, with `counterpart` null when the caller has no access to the other wallet.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        parameters: [
            new OA\Parameter(name: 'start_date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'end_date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'family_id', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'category_id', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'transaction_type_id', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'wallet_id', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 10, maximum: 100)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Success get transaction', content: new OA\JsonContent(ref: '#/components/schemas/PaginationResponse')),
            new OA\Response(response: 400, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ]
    )]
    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to get transaction', $validator->errors()), 400);
        }

        $user = $this->userService->getUserByToken(request()->bearerToken());
        $resource = $this->transactionService->getTransactionPaging(
            userId: $user->id,
            startDate: request()->get('start_date'),
            endDate: request()->get('end_date'),
            familyId: request()->get('family_id'),
            search: request()->get('search'),
            categoryId: request()->get('category_id'),
            transactionTypeId: request()->get('transaction_type_id'),
            walletId: request()->get('wallet_id'),
            // The validated value: request()->get() would prefer a query string over the body that was checked.
            perPage: (int) ($validator->validated()['per_page'] ?? 10),
        );

        return response()->json(new PaginationResponse(
            status: 200,
            message: 'Success get transaction.',
            page: $resource->currentPage(),
            totalPage: $resource->lastPage(),
            totalData: $resource->total(),
            resource: $resource,
        ), 200);
    }

    /**
     * Store a newly created resource in storage.
     */
    #[OA\Post(
        path: '/transaction',
        summary: 'Create transaction',
        description: 'Creates a transaction, its wallet transaction, and a wallet balance snapshot in one call. Requires wallet membership. `family_id` is optional; when sent it must be the family that owns `wallet`.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['transaction_id', 'category', 'wallet', 'transaction_type', 'amount', 'balance'],
                properties: [
                    new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid', description: 'Client-generated transaction id (lowercase UUID); part of the envelope context'),
                    new OA\Property(property: 'category', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'wallet', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'transaction_type', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'amount', type: 'string', description: 'Envelope v3, context (transactions, transaction_id, amount, wallet, 1)'),
                    new OA\Property(property: 'snapshot_id', type: 'string', nullable: true, description: 'The wallet\'s last snapshot; required once the wallet has one'),
                    new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Envelope v3, context (transactions, transaction_id, note, wallet, 1)'),
                    new OA\Property(property: 'family_id', type: 'string', nullable: true, description: 'Family that owns `wallet`. Omit it for a personal wallet.'),
                    new OA\Property(property: 'sub_category_id', type: 'string', nullable: true),
                    new OA\Property(property: 'transaction_date', type: 'string', format: 'date', nullable: true, description: 'Day the transaction happened (Y-m-d). Defaults to today in Asia/Jakarta.'),
                    new OA\Property(property: 'balance', type: 'string', description: 'Envelope v3 of the new balance, context (wallet_snapshots, wallet, balance, wallet, last snapshot revision + 1)'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Transaction created successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error, e.g. `family_id` is not the family of the wallet, or the snapshot is missing or outdated', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to the wallet', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Family wallet: '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request)
    {
        $writer = (string) auth('api')->id();

        $validator = Validator::make($request->all(), [
            'transaction_id' => ['required', 'string', 'regex:'.EncryptionHelper::UUID_PATTERN, 'unique:transactions,id'],
            'category' => 'required|uuid',
            'wallet' => 'required|uuid',
            'transaction_type' => 'required|uuid',
            'amount' => ['required', new EnvelopeV3($writer)],
            'description' => ['nullable', new EnvelopeV3($writer)],
            'transaction_date' => self::TRANSACTION_DATE_RULES,
            'balance' => ['required', new EnvelopeV3($writer)],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to create transaction', $validator->errors()), 400);
        }

        try {
            DB::beginTransaction();
            $user = $this->userService->getUserByToken($request->bearerToken());

            // Create Transaction
            $transaction = $this->transactionService->createTransaction(
                userId: $user->id,
                categoryId: $request->category,
                walletId: $request->wallet,
                transactionTypeId: $request->transaction_type,
                amount: $request->amount,
                snapshotId: $request->get('snapshot_id'),
                description: $request->get('description'),
                family: $request->get('family_id'),
                subCategoryId: $request->get('sub_category_id'),
                transactionId: $request->transaction_id,
                transactionDate: $request->input('transaction_date')
            );

            // Create Wallet Transaction
            $walletTransaction = $this->walletService->createWalletTransaction(
                userId: $user->id,
                walletId: $request->wallet,
                amount: $request->amount,
                transactionTypeId: $request->transaction_type,
                transactionId: $transaction->id,
                family: $request->get('family_id'),
            );

            // Create Wallet Snapshot
            $snapshot = $this->walletService->createWalletSnapshot(
                wallet: $request->wallet,
                walletTransaction: $walletTransaction->id,
                balance: $request->balance,
                snapshotId: $request->get('snapshot_id')
            );

            DB::commit();

            return response()->json(new BaseResponse(201, 'Transaction created successfully', [
                ...$transaction->toArray(),
                'revision' => 1,
                'snapshot' => ['id' => $snapshot->id, 'revision' => $snapshot->revision],
            ]), 201);
        } catch (WalletDeletionRequestedException $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(409, $e->getMessage()), 409);
        } catch (FamilyException|GeneralException $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(500, 'Failed to create transaction', $e->getMessage()), 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    #[OA\Put(
        path: '/transaction/{id}',
        summary: 'Update transaction',
        description: 'Updates the transaction, its wallet transaction, and adds a new wallet balance snapshot. Requires membership of `wallet`, and the transaction must be recorded in that wallet. One side of a transfer is refused (400): use `/transaction/transfer/{id}`.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['category', 'wallet', 'snapshot_id', 'amount', 'balance', 'revision'],
                properties: [
                    new OA\Property(property: 'category', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'wallet', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'snapshot_id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'revision', type: 'integer', description: 'Stored transaction revision + 1 (409 otherwise)'),
                    new OA\Property(property: 'amount', type: 'string', description: 'Envelope v3 for that revision'),
                    new OA\Property(property: 'balance', type: 'string', description: 'Envelope v3 of the new balance for the next snapshot revision'),
                    new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Envelope v3 for that revision; omitted or null clears the note'),
                    new OA\Property(property: 'sub_category_id', type: 'string', nullable: true, description: 'Omitted keeps the stored subcategory; null clears it.'),
                    new OA\Property(property: 'transaction_date', type: 'string', format: 'date', nullable: true, description: 'Day the transaction happened (Y-m-d). Omitted or null keeps the stored date.'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Transaction updated successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error, e.g. the transaction is not found in `wallet`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to the wallet', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Revision is not stored + 1 (data.revision is the stored one); or, family wallet, '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, string $id)
    {
        $writer = (string) auth('api')->id();

        $validator = Validator::make($request->all(), [
            'category' => 'required|uuid',
            'wallet' => 'required|uuid',
            'snapshot_id' => 'required|uuid',
            'revision' => 'required|integer|min:2',
            'amount' => ['required', new EnvelopeV3($writer)],
            'description' => ['nullable', new EnvelopeV3($writer)],
            'transaction_date' => self::TRANSACTION_DATE_RULES,
            'balance' => ['required', new EnvelopeV3($writer)],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to update transaction', $validator->errors()), 400);
        }

        try {
            DB::beginTransaction();
            $user = $this->userService->getUserByToken($request->bearerToken());
            $walletTransaction = $this->walletService->getDetailWalletTransactionByTransactionId(
                transactionId: $id,
                walletId: $request->wallet,
            );

            if (! $walletTransaction) {
                throw new GeneralException('Wallet transaction not found');
            }

            // Update Wallet Transaction
            $this->walletService->updateWalletTransaction(
                id: $walletTransaction->id,
                amount: $request->amount,
                userId: $user->id,
            );

            // Update Transaction
            $this->transactionService->updateTransaction(
                id: $id,
                userId: $user->id,
                categoryId: $request->category,
                walletId: $request->wallet,
                amount: $request->amount,
                snapshotId: $request->snapshot_id,
                revision: $request->integer('revision'),
                description: $request->get('description'),
                subCategoryId: $request->get('sub_category_id'),
                transactionDate: $request->input('transaction_date'),
                clearSubCategory: $request->has('sub_category_id'),
            );

            // Add wallet snapshot
            $this->walletService->createWalletSnapshot(
                wallet: $request->wallet,
                walletTransaction: $walletTransaction->id,
                balance: $request->balance,
                snapshotId: $request->snapshot_id
            );

            // Get the updated transaction details
            $transaction = $this->transactionService->getDetailTransaction($id);

            DB::commit();

            return response()->json(new BaseResponse(200, 'Transaction updated successfully', $transaction), 200);
        } catch (RevisionConflictException $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(409, $e->getMessage(), ['revision' => $e->currentRevision]), 409);
        } catch (GeneralException $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(500, 'Failed to update transaction', $e->getMessage()), 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    #[OA\Delete(
        path: '/transaction/{id}',
        summary: 'Delete transaction',
        description: 'Deletes the transaction and its wallet transaction, then adds a new wallet balance snapshot reflecting the reversal. Requires membership of `wallet`, and the transaction must be recorded in that wallet. One side of a transfer is refused (400): use `/transaction/transfer/{id}`.',
        security: [['bearerAuth' => []]],
        tags: ['Transaction'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['wallet', 'snapshot_id', 'balance'],
                properties: [
                    new OA\Property(property: 'wallet', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'snapshot_id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'balance', type: 'string'),
                    new OA\Property(property: 'key_version', type: 'integer', description: self::KEY_VERSION_DOC),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Transaction deleted successfully', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'Validation or business error, e.g. the transaction is not found in `wallet`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 403, description: 'No access to the wallet', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Family wallet: '.self::KEY_VERSION_409_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: self::ROTATION_423_DOC, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 500, description: 'Server error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Request $request, string $id)
    {
        $validator = Validator::make($request->all(), [
            'wallet' => 'required|uuid',
            'snapshot_id' => 'required|uuid',
            'balance' => ['required', new EnvelopeV3((string) auth('api')->id())],
        ]);

        if ($validator->fails()) {
            return response()->json(new BaseResponse(400, 'Failed to delete transaction', $validator->errors()), 400);
        }

        try {
            DB::beginTransaction();

            $user = $this->userService->getUserByToken($request->bearerToken());
            $transaction = $this->transactionService->getDetailTransaction($id);
            $walletTransaction = $this->walletService->getDetailWalletTransactionByTransactionId(
                transactionId: $id,
                walletId: $request->wallet,
            );

            // One message for both, so a transaction of another wallet cannot be
            // told apart from one that does not exist.
            if (! $transaction || ! $walletTransaction) {
                throw new GeneralException('Transaction not found');
            }

            $this->transactionService->deleteTransaction(
                id: $id,
                walletId: $request->wallet,
                snapshotId: $request->snapshot_id
            );

            // Delete Wallet Transaction
            $this->walletService->deleteWalletTransaction(
                id: $walletTransaction->id,
                userId: $user->id
            );

            // Create Wallet Snapshot
            $this->walletService->createWalletSnapshot(
                wallet: $request->wallet,
                walletTransaction: $walletTransaction->id,
                balance: $request->balance,
                snapshotId: $request->snapshot_id
            );

            DB::commit();

            return response()->json(new BaseResponse(200, 'Transaction deleted successfully'), 200);
        } catch (GeneralException $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json(new BaseResponse(500, 'Failed to delete transaction', $e->getMessage()), 500);
        }
    }
}
