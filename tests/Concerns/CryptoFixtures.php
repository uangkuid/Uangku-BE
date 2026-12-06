<?php

namespace Tests\Concerns;

use App\Helpers\EncryptionHelper;
use Illuminate\Support\Str;

/**
 * Real key material for requests that the server shape-checks
 * (App\Rules\RsaPublicKey, App\Rules\RawSalt). The PEM files in
 * tests/Fixtures are public keys only; no private key is kept.
 */
trait CryptoFixtures
{
    /** base64(PEM SPKI) of an RSA-4096 public key, the format clients upload. Variants: 'a', 'b'. */
    protected static function rsaPublicKey(string $variant = 'a'): string
    {
        return base64_encode(file_get_contents(base_path("tests/Fixtures/rsa4096-{$variant}.pub.pem")));
    }

    /** A well-formed RSA public key of the wrong size. */
    protected static function rsa2048PublicKey(): string
    {
        return base64_encode(file_get_contents(base_path('tests/Fixtures/rsa2048.pub.pem')));
    }

    protected static function rawSalt(): string
    {
        return base64_encode(random_bytes(16));
    }

    /** base64(SPKI DER) of a fresh ECDSA P-256 public key, the `sign_public_key` format. */
    protected static function ecPublicKey(): string
    {
        return EncryptionHelper::generateSigningKeyPair()['public_key'];
    }

    /**
     * An envelope v3 (JSON string) written by $kid. Everything is real — GCM under the context
     * AAD, ECDSA signature — except `ek`, which is random bytes of RSA-4096 size: PHP cannot
     * produce RSA-OAEP-SHA256, and the server only checks shape anyway.
     */
    protected static function envelope(string $kid, string $plaintext = 'ciphertext', ?string $aad = null): string
    {
        static $signingKey = null;
        $signingKey ??= EncryptionHelper::generateSigningKeyPair();

        $aad ??= EncryptionHelper::envelopeAad('wallets', '00000000-0000-4000-8000-000000000000', 'name', '00000000-0000-4000-8000-000000000000', 1);

        return json_encode(EncryptionHelper::sealEnvelope(
            $plaintext,
            random_bytes(32),
            random_bytes(512),
            $aad,
            $kid,
            $signingKey['private_key_der'],
        ));
    }

    /** A fresh client-generated record id, in the canonical lowercase form. */
    protected static function clientId(): string
    {
        return (string) Str::uuid();
    }
}
