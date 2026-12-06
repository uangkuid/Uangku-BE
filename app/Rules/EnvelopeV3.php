<?php

namespace App\Rules;

use App\Helpers\EncryptionHelper;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A client envelope v3 written by $writerId (docs/encryption.md §4.3). Shape only: the server
 * holds no keys, so whether the signature verifies is for the reading clients to check.
 */
class EnvelopeV3 implements ValidationRule
{
    public function __construct(private readonly string $writerId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! EncryptionHelper::isEnvelopeV3($value, $this->writerId)) {
            $fail('The :attribute must be an envelope v3 signed by the requesting user.');
        }
    }
}
