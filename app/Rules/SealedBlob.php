<?php

namespace App\Rules;

use App\Helpers\EncryptionHelper;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A client-sealed AES-GCM blob (`0x02‖iv‖ct‖tag`, base64): the Family Secret Key wrap and the
 * sealed parts of an invitation (docs/encryption.md §9.2, §9.3). Shape only, like EnvelopeV3.
 */
class SealedBlob implements ValidationRule
{
    public function __construct(
        private readonly int $minPlaintext = 1,
        private readonly int $maxBytes = EncryptionHelper::SEALED_BLOB_MAX_BYTES,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! EncryptionHelper::isSealedBlob($value, $this->minPlaintext, $this->maxBytes)) {
            $fail('The :attribute must be a sealed AES-GCM blob (version 2) of the expected size.');
        }
    }
}
