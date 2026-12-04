<?php

namespace App\Exceptions;

use Exception;

/**
 * A family key wrap names the recipient public key it was sealed to, and that is no longer the
 * member's key (they reset their credentials in the meantime). Their new private key could never
 * open it, so the grant is refused with 409: the admin fetches pending-keys again and verifies
 * the new key's fingerprint before wrapping to it.
 */
class RecipientKeyChangedException extends Exception
{
    public function __construct()
    {
        parent::__construct("The member's public key has changed: fetch pending-keys and verify the new key before granting again.");
    }
}
