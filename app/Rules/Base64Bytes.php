<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Exactly $length raw bytes, standard base64 (a client-generated key or seed). */
class Base64Bytes implements ValidationRule
{
    public function __construct(private readonly int $length = 32) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = is_string($value) ? base64_decode($value, true) : false;

        if ($raw === false || strlen($raw) !== $this->length) {
            $fail("The :attribute must be {$this->length} bytes, base64 encoded.");
        }
    }
}
