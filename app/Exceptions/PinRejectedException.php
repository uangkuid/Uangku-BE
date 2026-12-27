<?php

namespace App\Exceptions;

/**
 * A PIN that was not accepted: wrong, or not looked at because the account's guesses are used up.
 */
class PinRejectedException extends AuthException
{
    public const BLOCKED_MESSAGE = 'Too many invalid PIN attempts, please log in with your password!';

    public function __construct(public readonly int $attemptsLeft)
    {
        parent::__construct($attemptsLeft > 0 ? 'Invalid PIN' : self::BLOCKED_MESSAGE);
    }

    public function isBlocked(): bool
    {
        return $this->attemptsLeft <= 0;
    }
}
