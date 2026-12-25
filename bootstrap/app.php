<?php

use App\Http\Middleware\EnsureAccessToken;
use App\Http\Middleware\EnsureFamilyWritable;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureWebOrigin;
use App\Http\Middleware\FamilyAdminMiddleware;
use App\Http\Middleware\FamilyMiddleware;
use App\Http\Middleware\SecureAuthResponses;
use App\Http\Middleware\TransactionMiddleware;
use App\Http\Middleware\TransferMiddleware;
use App\Http\Middleware\WalletAdminMiddleware;
use App\Http\Middleware\WalletMiddleware;
use App\Http\Resources\BaseResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Paling luar di grup `api` supaya juga mengenai response dari middleware
        // di belakangnya (throttle, auth:api, EnsureUserIsActive).
        $middleware->prependToGroup('api', [
            SecureAuthResponses::class,
        ]);
        // Blokir user suspended/banned di seluruh request API terautentikasi.
        $middleware->appendToGroup('api', [
            EnsureUserIsActive::class,
        ]);
        // JANGAN tambahkan EncryptCookies ke grup `api`: cookie refresh token web
        // tidak dienkripsi, jadi akan diam-diam terbaca null (lihat WebAuthCookie).
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            // Wajib dipasang bersama setiap `auth:api` (dijaga oleh JwtHardeningTest).
            'token.access' => EnsureAccessToken::class,
            // Wajib di setiap route yang membaca cookie refresh token.
            'web.origin' => EnsureWebOrigin::class,
            // Kunci tulis data family selama rotasi key (docs/encryption.md §9).
            'family.writable' => EnsureFamilyWritable::class,
        ]);

        $middleware->appendToGroup('family', [
            FamilyMiddleware::class,
        ]);
        $middleware->appendToGroup('family-admin', [
            FamilyAdminMiddleware::class,
        ]);
        $middleware->appendToGroup('wallet', [
            WalletMiddleware::class,
        ]);
        $middleware->appendToGroup('wallet-admin', [
            WalletAdminMiddleware::class,
        ]);
        $middleware->appendToGroup('transaction', [
            TransactionMiddleware::class,
        ]);
        $middleware->appendToGroup('transfer', [
            TransferMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(new BaseResponse(
                    401,
                    $e->getMessage(),
                    null
                ), 401);
            }
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(new BaseResponse(
                    404,
                    $e->getMessage()
                ), 404);
            }
        });
        $exceptions->render(function (QueryException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(new BaseResponse(
                    500,
                    $e->getMessage()
                ));
            }
        });
    })->create();
