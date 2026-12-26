<?php

namespace Tests\Unit\Helpers;

use App\Exceptions\EncryptionException;
use App\Exceptions\SecurityException;
use App\Helpers\EncryptionHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

class EncryptionHelperTest extends TestCase
{
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // >= 32 chars: AppServiceProvider::assertMinimumPepperLength() rejects
        // a shorter-but-set value at boot.
        config([
            'uangku.salt_key' => 'test_salt_key_67890_extended_32ch',
            'uangku.system_key' => 'test_system_key_12345_extended_32c',
            'uangku.blind_index_key' => 'test_blind_index_key_abcde_ext32c',
        ]);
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

    public function test_rsa_public_key_requires_base64_pem_spki_with_a_4096_bit_modulus(): void
    {
        $publicKey = self::rsaPublicKey();
        $pem = base64_decode($publicKey);
        $encodedDer = preg_replace('/-----[^-]+-----|\s+/', '', $pem);

        $this->assertTrue(EncryptionHelper::isRsaPublicKey($publicKey));
        $this->assertFalse(EncryptionHelper::isRsaPublicKey($pem), 'Unencoded PEM');
        $this->assertFalse(EncryptionHelper::isRsaPublicKey($encodedDer), 'Base64 SPKI DER');
        $this->assertFalse(EncryptionHelper::isRsaPublicKey(self::rsa2048PublicKey()), 'RSA with a 2048 bit modulus');
    }

    public static function rawSaltInputs(): array
    {
        return [
            '16 raw bytes including null bytes' => [base64_encode(str_repeat("\0", 16)), true],
            '15 raw bytes' => [base64_encode(str_repeat('s', 15)), false],
            '17 raw bytes' => [base64_encode(str_repeat('s', 17)), false],
            'invalid base64 with an otherwise valid decoded length' => [base64_encode(str_repeat('s', 16)).'!', false],
            'array instead of a string' => [['salt'], false],
        ];
    }

    #[DataProvider('rawSaltInputs')]
    public function test_raw_salt_must_be_base64_of_exactly_sixteen_bytes(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, EncryptionHelper::isRawSalt($value));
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

    /**
     * Pinned from docs/test-vectors/kdf-vectors.json Set A. A change that alters these bytes (a
     * renamed `info` label, a rewritten prefix) locks out every account that holds such a key.
     */
    #[DataProvider('secretKeysOfBothPrefixes')]
    public function test_auth_key_of_a_secret_key_never_changes(string $secretKey, string $expectedAuthKey): void
    {
        $authKey = EncryptionHelper::deriveAuthKey('CorrectHorse123!', $secretKey, hex2bin('496521b2a9f8f171b29a966a24bb501c'));

        $this->assertSame($expectedAuthKey, $authKey);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function secretKeysOfBothPrefixes(): array
    {
        return [
            'issued before the rebrand' => ['UANGKU-ABC123-DEF456-GHI78-JKL90-MNO12', 'cMW8WnwMr6O5rYL1MSolmZa+j8GsAq3OuRVJ1bZksBU='],
            'issued after the rebrand' => ['ORATA-ABC123-DEF456-GHI78-JKL90-MNO12', 'ohEbGvCTB4KqoHpMKOjfZJLu/6wrGDupgcWC6vIJTG8='],
        ];
    }

    public function test_hash_and_validate_secret_round_trip(): void
    {
        $authKey = base64_encode(random_bytes(32));
        $hashed = EncryptionHelper::hashSecret($authKey);

        $this->assertNotEquals($authKey, $hashed);
        $this->assertTrue(EncryptionHelper::validateSecret($authKey, $hashed));
        $this->assertFalse(EncryptionHelper::validateSecret('wrong-auth-key', $hashed));
    }

    public function test_the_secret_kek_context_binds_the_secret_generation(): void
    {
        $family = '9b8a7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d';

        $this->assertSame(
            "uangku-env-v3|family_keys|{$family}|secret_kek|{$family}|2",
            EncryptionHelper::familySecretKekAad($family, 2),
        );
        $this->assertNotSame(EncryptionHelper::familySecretKekAad($family, 1), EncryptionHelper::familySecretKekAad($family, 2));

        $this->expectException(\InvalidArgumentException::class);
        EncryptionHelper::familySecretKekAad($family, 0);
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
        config(['uangku.salt_key' => str_repeat('A', 88)]);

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
        config(['uangku.system_key' => null]);

        $this->expectException(EncryptionException::class);
        EncryptionHelper::encryptSystem('data');
    }

    public function test_blind_index_throws_when_key_not_configured(): void
    {
        config(['uangku.blind_index_key' => null]);

        $this->expectException(EncryptionException::class);
        EncryptionHelper::blindIndex('someone@example.com');
    }

    public function test_rsa_oaep_wrap_uses_sha256_not_sha1(): void
    {
        [$privateKey, $publicPem] = $this->newKeyPair();
        $dataKey = random_bytes(32);
        $ek = EncryptionHelper::rsaOaepWrap($dataKey, $publicPem);

        // ek is one RSA block: 2048-bit key -> 256 bytes
        $this->assertSame(256, strlen($ek));
        $this->assertTrue(openssl_private_decrypt($ek, $opened, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'));
        $this->assertSame($dataKey, $opened);
        // The default (SHA-1) OAEP digest used by PHP must NOT be able to open it.
        $this->assertFalse(@openssl_private_decrypt($ek, $unused, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha1'));
    }

    public function test_rsa_oaep_wrap_is_non_deterministic(): void
    {
        [, $publicPem] = $this->newKeyPair();
        $dataKey = random_bytes(32);

        $this->assertNotSame(EncryptionHelper::rsaOaepWrap($dataKey, $publicPem), EncryptionHelper::rsaOaepWrap($dataKey, $publicPem));
    }

    public function test_rsa_oaep_wrap_wrong_private_key_cannot_open(): void
    {
        [, $publicPem] = $this->newKeyPair();
        [$otherPrivateKey] = $this->newKeyPair();
        $ek = EncryptionHelper::rsaOaepWrap(random_bytes(32), $publicPem);

        $this->assertFalse(@openssl_private_decrypt($ek, $unused, $otherPrivateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'));
    }

    public function test_rsa_oaep_wrap_rejects_invalid_public_key(): void
    {
        $this->expectException(EncryptionException::class);
        EncryptionHelper::rsaOaepWrap(random_bytes(32), 'not a pem');
    }

    /** A v3 envelope with a real ek opens the way a client opens it: unwrap, then GCM with the AAD. */
    public function test_seal_envelope_with_a_real_wrap_round_trips(): void
    {
        // RSA-4096 like real clients, so the envelope is one the API accepts (ek of 512 bytes).
        [$privateKey, $publicPem] = $this->newKeyPair(EncryptionHelper::RSA_KEY_BITS);
        $signing = EncryptionHelper::generateSigningKeyPair();
        $id = '11111111-1111-4111-8111-111111111111';
        $aad = EncryptionHelper::envelopeAad('wallets', $id, 'name', $id, 1);

        foreach (['0', '150000', "Administrator's Cash", 'Dompet 💰 Utama', str_repeat('x', 2000)] as $plaintext) {
            $dataKey = random_bytes(32);
            $envelope = EncryptionHelper::sealEnvelope(
                $plaintext, $dataKey, EncryptionHelper::rsaOaepWrap($dataKey, $publicPem), $aad, $id, $signing['private_key_der']
            );

            $this->assertTrue(EncryptionHelper::isEnvelopeV3(json_encode($envelope), $id));
            $this->assertTrue(openssl_private_decrypt(
                base64_decode($envelope['ek'], true), $opened, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'
            ));
            $this->assertSame($plaintext, EncryptionHelper::aesGcmDecrypt($envelope['ct'], $opened, $aad));
        }
    }

    /**
     * Small (2048-bit) keys keep the suite fast; the OAEP logic is key-size independent.
     *
     * @return array{0: \OpenSSLAsymmetricKey, 1: string} private key, public key PEM
     */
    private function newKeyPair(int $bits = 2048): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        return [$key, openssl_pkey_get_details($key)['key']];
    }
}
