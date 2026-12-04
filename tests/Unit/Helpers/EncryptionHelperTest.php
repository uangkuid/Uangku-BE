<?php

namespace Tests\Unit\Helpers;

use App\Exceptions\EncryptionException;
use App\Exceptions\SecurityException;
use App\Helpers\EncryptionHelper;
use Tests\TestCase;

class EncryptionHelperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // >= 32 chars: AppServiceProvider::assertMinimumPepperLength() rejects
        // a shorter-but-set value at boot.
        putenv('MAIN_SALT_KEY=test_salt_key_67890_extended_32ch');
        putenv('MAIN_SYSTEM_KEY=test_system_key_12345_extended_32c');
        putenv('MAIN_BLIND_INDEX_KEY=test_blind_index_key_abcde_ext32c');
    }

    public function test_aes_gcm_encrypt_decrypt_round_trip(): void
    {
        $key = random_bytes(32);
        $plaintext = 'wallet balance payload';

        $ciphertext = EncryptionHelper::aesGcmEncrypt($plaintext, $key);
        $decrypted = EncryptionHelper::aesGcmDecrypt($ciphertext, $key);

        $this->assertNotEquals($plaintext, $ciphertext);
        $this->assertEquals($plaintext, $decrypted);
    }

    public function test_aes_gcm_encrypt_produces_random_iv_each_time(): void
    {
        $key = random_bytes(32);
        $plaintext = 'same plaintext';

        $a = EncryptionHelper::aesGcmEncrypt($plaintext, $key);
        $b = EncryptionHelper::aesGcmEncrypt($plaintext, $key);

        // No static IV: identical plaintext must not produce identical ciphertext.
        $this->assertNotEquals($a, $b);
    }

    public function test_aes_gcm_decrypt_fails_on_tampered_ciphertext(): void
    {
        $key = random_bytes(32);
        $ciphertext = EncryptionHelper::aesGcmEncrypt('integrity check', $key);

        $raw = base64_decode($ciphertext);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0xFF);
        $tampered = base64_encode($raw);

        $this->expectException(SecurityException::class);
        EncryptionHelper::aesGcmDecrypt($tampered, $key);
    }

    public function test_aes_gcm_decrypt_fails_with_wrong_key(): void
    {
        $ciphertext = EncryptionHelper::aesGcmEncrypt('secret', random_bytes(32));

        $this->expectException(SecurityException::class);
        EncryptionHelper::aesGcmDecrypt($ciphertext, random_bytes(32));
    }

    public function test_aes_gcm_rejects_non_32_byte_keys(): void
    {
        $this->expectException(EncryptionException::class);
        EncryptionHelper::aesGcmEncrypt('data', 'too-short-key');
    }

    public function test_pbkdf2_is_deterministic_for_same_inputs(): void
    {
        $salt = random_bytes(16);

        $a = EncryptionHelper::pbkdf2('correct horse battery staple', $salt, 10000, 32);
        $b = EncryptionHelper::pbkdf2('correct horse battery staple', $salt, 10000, 32);

        $this->assertEquals($a, $b);
        $this->assertEquals(32, strlen($a));
    }

    public function test_pbkdf2_differs_for_different_passwords(): void
    {
        $salt = random_bytes(16);

        $a = EncryptionHelper::pbkdf2('password-one', $salt, 10000);
        $b = EncryptionHelper::pbkdf2('password-two', $salt, 10000);

        $this->assertNotEquals($a, $b);
    }

    public function test_hkdf_domain_separation_produces_distinct_keys(): void
    {
        $ikm = random_bytes(32);

        $authKey = EncryptionHelper::hkdf($ikm, EncryptionHelper::INFO_AUTH);
        $secretKey = EncryptionHelper::hkdf($ikm, EncryptionHelper::INFO_SECRET_KEY);

        $this->assertEquals(32, strlen($authKey));
        $this->assertNotEquals($authKey, $secretKey);
    }

    /**
     * Proves the resulting unlockKey requires BOTH the password and the
     * secret key: flipping either factor alone must change the derived key.
     * Calls the canonical EncryptionHelper::deriveUnlockKey() directly — a
     * hand-written copy of the derivation steps here is exactly what caused
     * the seeder to silently diverge from the real contract (see
     * faq-backend.md Blocker #1).
     */
    public function test_two_secret_key_derivation_requires_both_factors(): void
    {
        $salt = random_bytes(16);
        $correctPassword = 'CorrectHorse123!';
        $correctSecret = 'UANGKU-ABC123-DEF456-GHI78-JKL90-MNO12';

        $reference = EncryptionHelper::deriveUnlockKey($correctPassword, $correctSecret, $salt, 1000);
        $wrongPassword = EncryptionHelper::deriveUnlockKey('WrongPassword!', $correctSecret, $salt, 1000);
        $wrongSecret = EncryptionHelper::deriveUnlockKey($correctPassword, 'UANGKU-000000-000000-00000-00000-00000', $salt, 1000);

        $this->assertNotEquals($reference, $wrongPassword);
        $this->assertNotEquals($reference, $wrongSecret);
        $this->assertNotEquals($wrongPassword, $wrongSecret);
    }

    public function test_hash_and_validate_secret_round_trip(): void
    {
        $authKey = base64_encode(random_bytes(32));
        $hashed = EncryptionHelper::hashSecret($authKey);

        $this->assertNotEquals($authKey, $hashed);
        $this->assertTrue(EncryptionHelper::validateSecret($authKey, $hashed));
        $this->assertFalse(EncryptionHelper::validateSecret('wrong-auth-key', $hashed));
    }

    /**
     * Regression test for the bcrypt 72-byte truncation bug: before the HMAC
     * pre-hash fix, a MAIN_SALT_KEY >= 72 bytes made bcrypt's input
     * `$pepper.$secret.$pepper` exceed 72 bytes, so bcrypt silently dropped
     * the secret out of the hash entirely — ANY value (including empty)
     * validated. See faq-backend.md Finding B.
     */
    public function test_hash_secret_rejects_wrong_secret_even_with_long_pepper(): void
    {
        putenv('MAIN_SALT_KEY='.str_repeat('A', 88));

        $hashed = EncryptionHelper::hashSecret('123456');

        $this->assertTrue(EncryptionHelper::validateSecret('123456', $hashed));
        $this->assertFalse(EncryptionHelper::validateSecret('000000', $hashed));
        $this->assertFalse(EncryptionHelper::validateSecret('', $hashed));
    }

    public function test_blind_index_is_deterministic_and_case_insensitive(): void
    {
        $a = EncryptionHelper::blindIndex('User@Example.com');
        $b = EncryptionHelper::blindIndex('user@example.com ');

        $this->assertEquals($a, $b);
        $this->assertEquals(64, strlen($a)); // hex-encoded SHA-256
    }

    public function test_blind_index_differs_for_different_emails(): void
    {
        $a = EncryptionHelper::blindIndex('alice@example.com');
        $b = EncryptionHelper::blindIndex('bob@example.com');

        $this->assertNotEquals($a, $b);
    }

    public function test_encrypt_system_and_decrypt_system_round_trip(): void
    {
        $email = 'support-visible@example.com';
        $encrypted = EncryptionHelper::encryptSystem($email);
        $decrypted = EncryptionHelper::decryptSystem($encrypted);

        $this->assertNotEquals($email, $encrypted);
        $this->assertEquals($email, $decrypted);
    }

    public function test_encrypt_email_produces_different_ciphertext_each_time(): void
    {
        $email = 'same@example.com';

        $a = EncryptionHelper::encryptEmail($email);
        $b = EncryptionHelper::encryptEmail($email);

        // Random IV per encryption: no more static-IV equality leak.
        $this->assertNotEquals($a, $b);
        $this->assertEquals($email, EncryptionHelper::decryptEmail($a));
        $this->assertEquals($email, EncryptionHelper::decryptEmail($b));
    }

    public function test_encrypt_system_throws_when_key_not_configured(): void
    {
        $this->unsetEnv('MAIN_SYSTEM_KEY');

        $this->expectException(EncryptionException::class);
        EncryptionHelper::encryptSystem('data');
    }

    public function test_blind_index_throws_when_key_not_configured(): void
    {
        $this->unsetEnv('MAIN_BLIND_INDEX_KEY');

        $this->expectException(EncryptionException::class);
        EncryptionHelper::blindIndex('someone@example.com');
    }

    public function test_seal_envelope_returns_json_with_v2_ek_ct(): void
    {
        [, $publicPem] = $this->newKeyPair();

        $envelope = json_decode(EncryptionHelper::sealEnvelope('hello', $publicPem), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['v', 'ek', 'ct'], array_keys($envelope));
        $this->assertSame(2, $envelope['v']);
        $this->assertNotFalse(base64_decode($envelope['ek'], true));
        // ek is one RSA block: 2048-bit key -> 256 bytes
        $this->assertSame(256, strlen(base64_decode($envelope['ek'], true)));
        // ct uses the same container as aesGcmEncrypt: ver(0x02)‖iv‖ct‖tag
        $this->assertSame(EncryptionHelper::CIPHER_VERSION_GCM, ord(base64_decode($envelope['ct'], true)[0]));
    }

    public function test_seal_envelope_round_trip(): void
    {
        [$privateKey, $publicPem] = $this->newKeyPair();

        foreach (['0', '150000', "Administrator's Cash", 'Dompet 💰 Utama', str_repeat('x', 2000)] as $plaintext) {
            $envelope = EncryptionHelper::sealEnvelope($plaintext, $publicPem);

            $this->assertSame($plaintext, $this->openEnvelope($envelope, $privateKey));
        }
    }

    public function test_seal_envelope_is_non_deterministic(): void
    {
        [, $publicPem] = $this->newKeyPair();

        $a = json_decode(EncryptionHelper::sealEnvelope('same', $publicPem), true);
        $b = json_decode(EncryptionHelper::sealEnvelope('same', $publicPem), true);

        $this->assertNotSame($a['ek'], $b['ek']);
        $this->assertNotSame($a['ct'], $b['ct']);
    }

    public function test_seal_envelope_uses_oaep_sha256_not_sha1(): void
    {
        [$privateKey, $publicPem] = $this->newKeyPair();
        $envelope = json_decode(EncryptionHelper::sealEnvelope('secret', $publicPem), true);
        $ek = base64_decode($envelope['ek'], true);

        $this->assertTrue(openssl_private_decrypt($ek, $dataKey, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'));
        $this->assertSame(32, strlen($dataKey));
        // The default (SHA-1) OAEP digest used by PHP must NOT be able to open it.
        $this->assertFalse(@openssl_private_decrypt($ek, $unused, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha1'));
    }

    public function test_seal_envelope_wrong_private_key_cannot_open(): void
    {
        [, $publicPem] = $this->newKeyPair();
        [$otherPrivateKey] = $this->newKeyPair();
        $envelope = json_decode(EncryptionHelper::sealEnvelope('secret', $publicPem), true);

        $this->assertFalse(@openssl_private_decrypt(
            base64_decode($envelope['ek'], true), $unused, $otherPrivateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'
        ));
    }

    public function test_seal_envelope_tampered_ciphertext_fails_authentication(): void
    {
        [$privateKey, $publicPem] = $this->newKeyPair();
        $envelope = json_decode(EncryptionHelper::sealEnvelope('secret', $publicPem), true);

        $raw = base64_decode($envelope['ct'], true);
        $raw[20] = $raw[20] ^ "\x01";
        $envelope['ct'] = base64_encode($raw);

        $this->expectException(SecurityException::class);
        $this->openEnvelope(json_encode($envelope), $privateKey);
    }

    public function test_seal_envelope_rejects_invalid_public_key(): void
    {
        $this->expectException(EncryptionException::class);
        EncryptionHelper::sealEnvelope('data', 'not a pem');
    }

    /**
     * Small (2048-bit) keys keep the suite fast; the OAEP/AES logic is key-size independent.
     *
     * @return array{0: \OpenSSLAsymmetricKey, 1: string} private key, public key PEM
     */
    private function newKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        return [$key, openssl_pkey_get_details($key)['key']];
    }

    /** Independent re-implementation of the client's `HybridEnvelopeCryptor.open`. */
    private function openEnvelope(string $envelopeJson, \OpenSSLAsymmetricKey $privateKey): string
    {
        $envelope = json_decode($envelopeJson, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $envelope['v']);

        $this->assertTrue(openssl_private_decrypt(
            base64_decode($envelope['ek'], true), $dataKey, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'
        ));

        return EncryptionHelper::aesGcmDecrypt($envelope['ct'], $dataKey);
    }

    /**
     * putenv() alone doesn't clear $_ENV/$_SERVER, which phpunit.xml <env>
     * values populate — env() checks those first, so all three must be cleared.
     */
    private function unsetEnv(string $key): void
    {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
