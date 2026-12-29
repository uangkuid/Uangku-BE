<?php

namespace App\Services\Pin;

use App\Exceptions\AuthException;
use App\Exceptions\PinException;
use App\Exceptions\PinRejectedException;
use App\Exceptions\PinUnlockGoneException;
use App\Exceptions\SecurityException;
use App\Exceptions\SessionException;
use App\Models\User;
use App\Models\UserKey;
use LaravelEasyRepository\BaseService;

interface PinService extends BaseService
{
    /**
     * Check if pin is enabled for the user
     */
    public function isPinEnable(string $token): bool;

    /**
     * Init PIN session for the user, active for 5 minutes and automatically deleted when expired
     *
     * @throws SecurityException
     *                           * @throws PinException
     */
    public function initPin(string $token): void;

    /**
     * Create Pin for the user and enable PIN for the user
     *
     * @throws SecurityException|AuthException
     */
    public function createPin(
        string $token,
        string $pin,
        string $uuid,
        string $otp
    ): void;

    /**
     * Delete Pin and disable PIN for the user. Requires both the e-mailed OTP
     * (with its uuid) and the current PIN.
     *
     * @throws AuthException|SecurityException
     */
    public function deletePin(
        string $token,
        string $pin,
        string $uuid,
        string $otp
    ): void;

    /**
     * Forgot Pin for the user, active for 5 minutes and automatically deleted when expired.
     * $authKey proves the caller currently holds valid password+secret-key
     * credentials (users.password stores bcrypt(authKey), not a raw password).
     *
     * @throws PinException|SecurityException|AuthException
     */
    public function forgotPin(
        string $token,
        string $authKey,
    ): void;

    /**
     * Reset Pin for the user
     */
    public function resetPin(
        string $token,
        string $pin,
        string $uuid,
        string $otp
    ): void;

    /**
     * Verify Pin for the user
     *
     * @throws PinRejectedException|AuthException
     */
    public function verifyPin(
        string $token,
        string $pin,
    ): void;

    /**
     * Let a device unlock with the PIN.
     *
     * @param  string  $sessionId  the session enrolling it; signing that out ends the enrolment
     * @return array{id: string, secret: string, expires_at: string}
     *
     * @throws PinRejectedException|AuthException|SessionException the session was signed out meanwhile
     */
    public function registerPinUnlock(User $user, string $pin, string $sessionId): array;

    /**
     * Hand a device its secret and the user's wrapped keys for a correct PIN.
     *
     * @param  string  $sessionId  the session unlocking; the enrolment now belongs to it
     * @return array{secret: string, user_key: UserKey}
     *
     * @throws PinRejectedException|PinUnlockGoneException|AuthException|SessionException
     */
    public function unlockWithPin(User $user, string $deviceId, string $pin, string $sessionId): array;

    /** Stop a device from unlocking with the PIN. Does nothing when it is already gone. */
    public function removePinUnlock(User $user, string $deviceId): void;
}
