<?php

/*
|--------------------------------------------------------------------------
| Server-held keys (docs/encryption.md §4, §10)
|--------------------------------------------------------------------------
|
| Read through config() rather than env() so they keep working once the
| configuration is cached (`php artisan config:cache` makes env() return
| null outside config files). AppServiceProvider rejects a value that is
| set but shorter than 32 characters.
|
*/

return [
    // Pepper for the authKey and PIN verifiers (EncryptionHelper::hashSecret()).
    'salt_key' => env('MAIN_SALT_KEY'),

    // AES-256-GCM key for the system-readable fields (email, category names).
    'system_key' => env('MAIN_SYSTEM_KEY'),

    // HMAC key for the email blind index and the /auth/salt decoy.
    'blind_index_key' => env('MAIN_BLIND_INDEX_KEY'),
];
