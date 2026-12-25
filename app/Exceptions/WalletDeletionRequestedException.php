<?php

namespace App\Exceptions;

use Exception;

/**
 * The wallet is waiting to be deleted: nothing may be recorded in it and it cannot be requested
 * again. Answer 409.
 */
class WalletDeletionRequestedException extends Exception
{
    public function __construct(string $message = 'This wallet is waiting to be deleted')
    {
        parent::__construct($message);
    }
}
