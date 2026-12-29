<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\FamilyController;
use App\Http\Controllers\Api\FamilyRotationController;
use App\Http\Controllers\Api\FamilySecretController;
use App\Http\Controllers\Api\GeneralController;
use App\Http\Controllers\Api\OtpController;
use App\Http\Controllers\Api\PasskeyController;
use App\Http\Controllers\Api\PinController;
use App\Http\Controllers\Api\SubCategoryController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\TransactionTypeController;
use App\Http\Controllers\Api\TransferController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserSessionController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\WalletDeletionRequestController;
use App\Http\Resources\BaseResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// /**
//  * route "/user"
//  * @method "GET"
//  */
// Route::middleware('auth:api')->get('/user', function (Request $request) {
//     return $request->user();
// });

Route::fallback(function () {
    return response()->json(new BaseResponse(404, 'Data not found', null), 404);
});

Route::middleware('session')->group(function () {});

/**
 * General Controller is Public API
 */
Route::controller(GeneralController::class)->group(function () {
    Route::prefix('general')->group(function () {
        Route::get('feature-status', 'getFeatureStatus');
        Route::get('system-config', 'getSystemConfig');
    });
});

Route::controller(AuthController::class)->prefix('auth')->group(function () {
    Route::post('pre-register', 'preRegister');
    // Public OTP routes use named limiters (AppServiceProvider): per IP and per e-mail.
    Route::post('register', 'store')->middleware('throttle:auth-register');
    Route::post('salt', 'salt')->middleware('throttle:20,1');
    // `web.origin` guards the routes that read the web client's refresh cookie.
    Route::post('login', 'login')->middleware(['throttle:10,1', 'web.origin']);
    // Outside auth:api on purpose: it is used once the access token has expired.
    // The prefix gives it its own rate-limit bucket.
    Route::post('refresh-token', 'refreshToken')
        ->middleware(['throttle:20,1,refresh-token', 'web.origin']);

    Route::post('forgot-password', 'forgotPassword');
    Route::post('reset-password', 'resetPassword')->middleware('throttle:auth-reset-password');

    /**
     * Private API for authenticated users
     */
    Route::middleware(['auth:api', 'token.access'])->group(function () {
        Route::post('logout', 'logout')->middleware('web.origin');

        Route::post('pre-change-password', 'preChangePassword');
        Route::post('change-password', 'changePassword')->middleware('throttle:5,1,change-password');

        /**
         * Pin Controller is Private API, PIN related for authentication
         */
        Route::controller(PinController::class)->group(function () {
            // The prefix gives create and reset their own rate-limit buckets.
            Route::post('pin', 'store')->middleware('throttle:5,1,pin-create');
            Route::post('pin/init', 'init');
            Route::delete('pin', 'destroy')->middleware('throttle:5,1');
            Route::post('pin/verify', 'verify')->middleware('throttle:5,1');
            Route::post('pin/forgot', 'forgot');
            Route::post('pin/reset', 'reset')->middleware('throttle:5,1,pin-reset');

            // Unlock with the PIN on an enrolled device (docs/encryption.md §11.1).
            Route::post('pin/devices', 'registerDevice')->middleware('throttle:10,1,pin-devices');
            Route::post('pin/devices/{id}/unlock', 'unlockDevice')->whereUuid('id')->middleware('throttle:10,1,pin-unlock');
            Route::delete('pin/devices/{id}', 'removeDevice')->whereUuid('id');
        });
    });
});

// Sign in, or unlock a signed-in session, with a passkey (docs/encryption.md §11.2).
Route::controller(PasskeyController::class)->prefix('auth/passkey')->group(function () {
    Route::post('login/options', 'loginOptions')->middleware('throttle:20,1,passkey-login-options');
    Route::post('login', 'login')->middleware(['throttle:10,1,passkey-login', 'web.origin']);

    Route::middleware(['auth:api', 'token.access'])->group(function () {
        Route::post('unlock/options', 'unlockOptions')->middleware('throttle:20,1,passkey-unlock-options');
        Route::post('unlock', 'unlock')->middleware('throttle:10,1,passkey-unlock');
    });
});

Route::controller(OtpController::class)->prefix('otp')->group(function () {
    /**
     * Public API OTP don't need authentication
     */
    Route::post('send/register', 'sendRegister')->middleware('throttle:otp-send-register');
    Route::post('send/forgot-password', 'sendForgotPassword')->middleware('throttle:otp-send-forgot-password');

    Route::middleware(['auth:api', 'token.access'])->group(function () {
        // The prefix gives every OTP e-mail route its own rate-limit bucket.
        Route::post('send/change-password', 'sendChangePassword')->middleware('throttle:5,1,otp-change-password');
        Route::post('send/pin', 'sendPin')->middleware('throttle:5,1,otp-pin');
        Route::post('send/forgot-pin', 'sendForgotPin')->middleware('throttle:5,1,otp-forgot-pin');
    });
});

Route::controller(UserController::class)->prefix('user')->middleware(['auth:api', 'token.access'])->group(function () {
    Route::get('/', 'getProfile');
    Route::put('/', 'updateProfile');
    Route::put('date', 'updateDate');
    Route::post('avatar', 'updateAvatar');
    Route::get('{id}/keys', 'getKeys');
});

// The devices signed in to the account.
Route::controller(UserSessionController::class)->prefix('user/sessions')->middleware(['auth:api', 'token.access'])->group(function () {
    Route::get('/', 'index');
    Route::delete('/', 'destroyOthers')->middleware('throttle:10,1,sessions-revoke-others');
    Route::delete('{id}', 'destroy')->whereUuid('id')->middleware('throttle:20,1,sessions-revoke');
});

// The passkeys of the account. Adding needs the password and an e-mailed code, removing the code.
Route::controller(PasskeyController::class)->prefix('user/passkeys')->middleware(['auth:api', 'token.access'])->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store')->middleware('throttle:10,1,passkey-add');
    Route::post('code', 'sendAddCode')->middleware('throttle:passkey-code');
    Route::post('options', 'creationOptions')->middleware('throttle:10,1,passkey-add-options');
    Route::put('{id}', 'update')->whereUuid('id')->middleware('throttle:20,1,passkey-rename');
    Route::post('{id}/code', 'sendRemoveCode')->whereUuid('id')->middleware('throttle:passkey-code');
    Route::delete('{id}', 'destroy')->whereUuid('id')->middleware('throttle:10,1,passkey-remove');
});

Route::controller(CategoryController::class)->group(function () {
    Route::get('categories', 'getCategories');
});

Route::controller(SubCategoryController::class)->middleware(['auth:api', 'token.access'])->group(function () {
    Route::get('categories/{id}', 'getSubCategories');
    Route::post('categories/{id}', 'store');
    Route::put('categories/{categoryId}/{id}', 'update');
    Route::delete('categories/{categoryId}/{id}', 'destroy');
});

Route::controller(TransactionTypeController::class)->group(function () {
    Route::get('transaction-type', 'index');
    Route::middleware(['auth:api', 'token.access'])->group(function () {});
});

Route::controller(FamilyController::class)->prefix('family')->middleware(['auth:api', 'token.access'])->group(function () {
    Route::post('/', 'store');

    // Throttles come before the write lock, so a refused request never holds the family key row.
    Route::post('join', 'responseInvitation')->middleware(['throttle:family-join', 'family.writable:invitation']);
    Route::get('invite/{invitationId}/preview', 'invitationPreview')->middleware('throttle:family-invite-preview');

    Route::middleware(['family'])->group(function () {
        Route::post('{id}/leave', 'leave')->middleware('family.writable:family,supersedes');
        Route::get('{id}', 'show');
        Route::get('{id}/member', 'getFamilyMember');
        Route::get('{id}/my-key', 'myKey');
        Route::put('{id}/profile', 'updateProfile')->middleware('family.writable:family,versioned');
    });

    Route::middleware(['family', 'family-admin'])->group(function () {
        Route::put('{id}', 'update')->middleware('family.writable:family,versioned');
        //        Route::delete('family/{id}', 'destroy');
        Route::get('{id}/admin', 'getFamilyAdmin');
        Route::post('{id}/admin', 'grantAdmin');

        Route::middleware('family.writable:family,supersedes,admin')->group(function () {
            Route::post('{id}/admin/{userId}/revoke', 'revokeAdmin');
            Route::post('{id}/member/{userId}/revoke', 'revokeMember');
        });

        Route::post('{id}/invite', 'inviteMember')->middleware(['throttle:family-invite', 'family.writable:family']);
        Route::post('{id}/member-key', 'grantMemberKey')->middleware(['throttle:family-member-key', 'family.writable:family']);

        Route::get('{id}/pending-keys', 'pendingKeys');
    });
});

// Family Secret Key: anggota membuka family key sendiri tanpa admin (docs/encryption.md §9.2).
Route::controller(FamilySecretController::class)->prefix('family')->middleware(['auth:api', 'token.access', 'family'])->group(function () {
    Route::get('{id}/secret-wrap', 'show')->middleware('throttle:family-secret-wrap');
    Route::post('{id}/my-key', 'selfGrant')->middleware(['throttle:family-member-key', 'family.writable:family']);
    Route::put('{id}/secret', 'update')->middleware(['family-admin', 'throttle:family-member-key', 'family.writable:family']);
});

// Rotasi family key yang menyegel ulang data family ke key baru (docs/encryption.md §9).
Route::controller(FamilyRotationController::class)->prefix('family')->middleware(['auth:api', 'token.access', 'family', 'family-admin'])->group(function () {
    Route::post('{id}/rotation', 'start');
    Route::get('{id}/rotation/records', 'records');
    Route::post('{id}/rotation/records', 'stage');
    Route::post('{id}/rotation/commit', 'commit');
    Route::delete('{id}/rotation', 'abort');
});

Route::controller(WalletController::class)->middleware(['auth:api', 'token.access'])->group(function () {
    Route::get('wallet', 'index');
    Route::post('wallet', 'store')->middleware('family.writable:input-family,versioned,member');

    Route::middleware('wallet')->group(function () {
        Route::get('wallet/{id}/member', 'getMember');
        Route::get('wallet/{id}/snapshot', 'getSnapshot');
        Route::get('wallet/{id}/transaction', 'getTransaction');
    });

    Route::middleware('wallet-admin')->group(function () {
        Route::put('wallet/{id}', 'update')->middleware('family.writable:wallet,versioned');
        Route::post('wallet/{id}/status', 'updateStatus')->middleware('family.writable:wallet');
        Route::post('wallet/{id}/delete-request', [WalletDeletionRequestController::class, 'store'])
            ->middleware('family.writable:wallet');
        Route::post('wallet/{id}/member', 'addMember');
        Route::get('wallet/{id}/family', 'getFamilyMember');
        Route::post('wallet/{id}/member/{userId}/revoke', 'revokeMember');
    });
});

Route::controller(TransactionController::class)->middleware(['auth:api', 'token.access'])->group(function () {
    Route::get('transaction', 'index');

    Route::middleware(['transaction', 'family.writable:input-wallet,versioned'])->group(function () {
        Route::post('transaction', 'store');
        Route::put('transaction/{id}', 'update');
        Route::delete('transaction/{id}', 'destroy');
    });
});

// Transfer antar wallet: satu transaksi di tiap wallet, ditulis bersamaan.
Route::controller(TransferController::class)->prefix('transaction/transfer')->middleware(['auth:api', 'token.access'])->group(function () {
    Route::middleware(['transfer', 'family.writable:input-transfer,versioned'])->group(function () {
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });
});
