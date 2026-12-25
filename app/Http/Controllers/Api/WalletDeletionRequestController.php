<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GeneralException;
use App\Exceptions\WalletDeletionRequestedException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaseResponse;
use App\Services\WalletDeletionRequest\WalletDeletionRequestService;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class WalletDeletionRequestController extends Controller
{
    public function __construct(private readonly WalletDeletionRequestService $walletDeletionRequestService) {}

    #[OA\Post(
        path: '/wallet/{id}/delete-request',
        summary: 'Request wallet deletion',
        description: 'Requires wallet-admin role. Only for a sleeping (inactive) wallet with no transactions; '
            .'staff approves or rejects it. While requested, new transactions in the wallet are refused (409), '
            .'and waking the wallet cancels the request.',
        security: [['bearerAuth' => []]],
        tags: ['Wallet'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 201, description: 'Deletion requested', content: new OA\JsonContent(ref: '#/components/schemas/BaseResponse')),
            new OA\Response(response: 400, description: 'The wallet is not asleep or has transactions', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Not an admin of the wallet', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Already requested', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 423, description: 'The family key is being rotated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(string $id): JsonResponse
    {
        try {
            $deletionRequest = $this->walletDeletionRequestService->requestDeletion($id, (string) auth('api')->id());

            return response()->json(new BaseResponse(201, 'Wallet deletion requested.', [
                'id' => $deletionRequest->id,
                'wallet' => $id,
                'status' => $deletionRequest->status->value,
            ]), 201);
        } catch (WalletDeletionRequestedException $e) {
            return response()->json(new BaseResponse(409, $e->getMessage()), 409);
        } catch (GeneralException $e) {
            return response()->json(new BaseResponse(400, $e->getMessage()), 400);
        }
    }
}
