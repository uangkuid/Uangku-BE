<?php

namespace App\Exceptions;

use Exception;

/**
 * A refused passkey request. `reason` is part of the API (docs/encryption.md §11.2).
 */
class PasskeyException extends Exception
{
    private function __construct(public readonly string $reason, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }

    /** 410 rather than 401: a signed-in client would take a 401 for an expired token and retry. */
    public static function unknown(): self
    {
        return new self('passkey_unknown', 410, 'This passkey is not on any account.');
    }

    public static function invalid(): self
    {
        return new self('passkey_invalid', 400, 'The passkey could not be verified, please try again!');
    }

    public static function limitReached(): self
    {
        return new self('passkey_limit', 409, 'You have reached the maximum number of passkeys.');
    }

    public static function alreadyRegistered(): self
    {
        return new self('passkey_exists', 409, 'This passkey is already registered.');
    }

    public static function unavailable(): self
    {
        return new self('passkey_unavailable', 503, 'Passkeys are not available.');
    }

    public static function wrongCredentials(): self
    {
        return new self('invalid_credentials', 400, 'Wrong password or secret key!');
    }

    public static function wrongCode(): self
    {
        return new self('code_invalid', 400, 'Invalid OTP!');
    }

    public static function codeExpired(): self
    {
        return new self('code_expired', 400, 'The code has expired, please request a new one!');
    }

    public static function codeBurned(): self
    {
        return new self('code_burned', 400, 'Too many invalid OTP attempts, please request a new OTP!');
    }
}
