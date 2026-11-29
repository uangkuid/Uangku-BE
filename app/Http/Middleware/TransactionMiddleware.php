<?php

namespace App\Http\Middleware;

use App\Http\Resources\BaseResponse;
use App\Services\User\UserService;
use App\Services\Wallet\WalletService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the routes that write transactions: the caller needs access to the
 * wallet named in the `wallet` input. `{id}` on these routes is a transaction,
 * so the controller still has to check that it is recorded in that wallet.
 */
class TransactionMiddleware
{
    protected WalletService $walletService;

    protected UserService $userService;

    public function __construct(WalletService $walletService, UserService $userService)
    {
        $this->walletService = $walletService;
        $this->userService = $userService;
    }

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->userService->getUserByToken($request->bearerToken());

        $walletId = $request->input('wallet');

        if (! is_string($walletId) || $walletId === '') {
            return response()->json(new BaseResponse(400, 'Wallet ID is required!'), 400);
        }

        if (! $this->walletService->isHasAccess(walletId: $walletId, userId: $user->id)) {
            return response()->json(new BaseResponse(403, 'You not authorized to do this action!'), 403);
        }

        return $next($request);
    }
}
