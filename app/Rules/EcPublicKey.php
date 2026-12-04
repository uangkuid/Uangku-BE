<?php

namespace App\Rules;

use App\Helpers\EncryptionHelper;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** base64(SPKI DER) of an ECDSA P-256 public key (`sign_public_key`), see EncryptionHelper::isEcPublicKey(). */
class EcPublicKey implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! EncryptionHelper::isEcPublicKey($value)) {
            $fail('The :attribute must be a base64-encoded ECDSA P-256 public key (SPKI DER).');
        }
    }
}
