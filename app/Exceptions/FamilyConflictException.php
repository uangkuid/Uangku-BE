<?php

namespace App\Exceptions;

/**
 * A family request that conflicts with the family's current state, answered `409` with `data`
 * telling the client what is in the way: the last admin leaving while members remain, a wrap
 * for a member who already holds the key, a self-grant from someone who is not pending.
 */
class FamilyConflictException extends FamilyException
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(string $message, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
