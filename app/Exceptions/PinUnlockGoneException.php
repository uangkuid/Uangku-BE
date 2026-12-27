<?php

namespace App\Exceptions;

/**
 * The device cannot unlock with the PIN (any more): unknown, expired or revoked.
 */
class PinUnlockGoneException extends PinException
{
    public function __construct()
    {
        parent::__construct('PIN unlock is not available on this device, please log in with your password!');
    }
}
