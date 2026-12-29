<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A passkey credential without the PRF result, wherever the client put it. That result opens the
 * private keys, so a client that sends it by mistake is refused (docs/encryption.md §11.2).
 */
class WithoutPrfResult implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_array($value) && $this->hasPrfResult($value)) {
            $fail('The :attribute must not contain the PRF result.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function hasPrfResult(array $value, bool $insidePrf = false): bool
    {
        foreach ($value as $key => $item) {
            if ($insidePrf && $key === 'results') {
                return true;
            }

            if (is_array($item) && $this->hasPrfResult($item, $insidePrf || $key === 'prf')) {
                return true;
            }
        }

        return false;
    }
}
