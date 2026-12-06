<?php

namespace App\Rules;

use App\Helpers\EncryptionHelper;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** base64 of the 16 raw salt bytes, see EncryptionHelper::isRawSalt(). */
class RawSalt implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! EncryptionHelper::isRawSalt($value)) {
            $fail('The :attribute must be '.EncryptionHelper::SALT_BYTES.' random bytes, base64-encoded.');
        }
    }
}
