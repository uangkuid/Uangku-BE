<?php

namespace App\Exceptions;

use Exception;

/**
 * A family key wrap names the recipient public key it was sealed to, and that is no longer the
 * member's key (they reset their credentials in the meantime). Their new private key could never
 * open it, so the grant (or the whole rotation) is refused with 409 naming the member: the admin
 * fetches the member's key again and verifies the new fingerprint before wrapping to it.
 */
class RecipientKeyChangedException extends Exception
{
    public function __construct(public readonly string $userId)
    {
        parent::__construct("The member's public key has changed: fetch their key again and verify it before wrapping the family key to it.");
    }
}
