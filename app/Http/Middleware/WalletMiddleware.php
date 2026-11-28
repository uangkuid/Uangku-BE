<?php

namespace App\Http\Middleware;

use App\Http\Resources\BaseResponse;
use App\Services\User\UserService;
use App\Services\Wallet\WalletService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards `wallet/{id}` routes. Only the path decides which wallet is checked,
 * because that is the one the controller works on: never read the query string
 * or the body here. Routes that name the wallet in the input use
 * TransactionMiddleware.
 */
class WalletMiddleware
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

        $id = $request->route('id');

        if ($id == null || $id == '') {
            return response()->json(new BaseResponse(400, 'Wallet ID is required!'), 400);
        }

        if (! $this->walletService->isHasAccess(walletId: $id, userId: $user->id)) {
            return response()->json(new BaseResponse(403, 'You not authorized to do this action!'), 403);
        }

        return $next($request);
    }
}
