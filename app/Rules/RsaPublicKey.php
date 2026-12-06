<?php

namespace App\Rules;

use App\Helpers\EncryptionHelper;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** base64(PEM SPKI) of an RSA-4096 public key, see EncryptionHelper::isRsaPublicKey(). */
class RsaPublicKey implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! EncryptionHelper::isRsaPublicKey($value)) {
            $fail('The :attribute must be a base64-encoded RSA-'.EncryptionHelper::RSA_KEY_BITS.' public key (PEM SPKI).');
        }
    }
}
