<?php

/*
|--------------------------------------------------------------------------
| Passkeys (docs/encryption.md §11.2)
|--------------------------------------------------------------------------
|
| Validated at boot (App\Helpers\WebAuthn::assertValidConfig).
|
*/

return [

    /*
    | The domain every passkey is bound to. Changing it after release makes all
    | existing passkeys unusable.
    */
    'rp_id' => strtolower(trim((string) env('PASSKEY_RP_ID', 'orata.id'))),

    'rp_name' => 'Orata',

    /*
    | Exact origins (scheme://host[:port]) that may create and use passkeys.
    | Comma separated. Empty means passkeys are switched off.
    */
    'allowed_origins' => array_values(array_filter(array_map(
        fn (string $origin): string => rtrim(strtolower(trim($origin)), '/'),
        explode(',', (string) env('PASSKEY_ALLOWED_ORIGINS', ''))
    ))),

    // Seconds a challenge can be answered, and a verified e-mail code still allows another try.
    'challenge_ttl' => 300,

    'max_per_user' => 10,

];
