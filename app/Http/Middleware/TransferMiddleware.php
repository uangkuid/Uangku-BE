<?php

namespace App\Http\Middleware;

use App\Http\Resources\BaseResponse;
use App\Services\User\UserService;
use App\Services\Wallet\WalletService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the routes that write a transfer: the caller needs access to both wallets, named in the
 * `out.wallet` and `in.wallet` inputs.
 */
class TransferMiddleware
{
    public function __construct(
        private readonly WalletService $walletService,
        private readonly UserService $userService,
    ) {}

    /**
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->userService->getUserByToken($request->bearerToken());

        foreach (['out.wallet', 'in.wallet'] as $input) {
            $walletId = $request->input($input);

            if (! is_string($walletId) || ! Str::isUuid($walletId)) {
                return response()->json(new BaseResponse(400, 'A valid Wallet ID is required!'), 400);
            }

            if (! $this->walletService->isHasAccess(walletId: $walletId, userId: $user->id)) {
                return response()->json(new BaseResponse(403, 'You not authorized to do this action!'), 403);
            }
        }

        return $next($request);
    }
}
