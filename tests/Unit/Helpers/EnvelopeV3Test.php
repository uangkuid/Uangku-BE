<?php

namespace Tests\Unit\Helpers;

use App\Exceptions\SecurityException;
use App\Helpers\EncryptionHelper;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The PHP side of envelope v3 (docs/encryption.md §4.3): the canonical context, the signed
 * message, ECDSA P-256 in the raw r‖s encoding clients use, and the server's shape check.
 */
class EnvelopeV3Test extends TestCase
{
    private const WALLET = '5d2c1f0e-3b4a-4f6e-8d7c-9a0b1c2d3e4f';

    private const USER = '3f1e2d3c-4b5a-4697-8877-665544332211';

    public function test_the_context_has_the_documented_canonical_form(): void
    {
        $this->assertSame(
            'uangku-env-v3|wallets|'.self::WALLET.'|amount|'.self::WALLET.'|7',
            EncryptionHelper::envelopeAad('wallets', self::WALLET, 'amount', self::WALLET, 7)
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: int, 5: string}>
     */
    public static function invalidContextParts(): array
    {
        $id = self::WALLET;

        return [
            'table with a separator' => ['wallets|x', $id, 'amount', $id, 1, 'table'],
            'table in upper case' => ['Wallets', $id, 'amount', $id, 1, 'table'],
            'empty table' => ['', $id, 'amount', $id, 1, 'table'],
            'record id in upper case' => ['wallets', strtoupper($id), 'amount', $id, 1, 'record_id'],
            'record id that is not a uuid' => ['wallets', 'not-a-uuid', 'amount', $id, 1, 'record_id'],
            'record id with a trailing newline' => ['wallets', $id."\n", 'amount', $id, 1, 'record_id'],
            'field with a separator' => ['wallets', $id, 'amount|x', $id, 1, 'field'],
            'field starting with a digit' => ['wallets', $id, '1amount', $id, 1, 'field'],
            'scope that is not a uuid' => ['wallets', $id, 'amount', 'family', 1, 'scope'],
            'revision zero' => ['wallets', $id, 'amount', $id, 0, 'revision'],
            'negative revision' => ['wallets', $id, 'amount', $id, -1, 'revision'],
        ];
    }

    #[DataProvider('invalidContextParts')]
    public function test_a_context_part_that_breaks_its_rule_is_refused(
        string $table, string $recordId, string $field, string $scope, int $revision, string $part
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid envelope context part: {$part}");

        EncryptionHelper::envelopeAad($table, $recordId, $field, $scope, $revision);
    }

    public function test_the_signed_message_length_prefixes_every_part(): void
    {
        $message = EncryptionHelper::envelopeSignedMessage('aad', 'kid', "\x01\x02", '');

        $this->assertSame(
            "uangku-sig-v3\0"."\0\0\0\x03aad"."\0\0\0\x03kid"."\0\0\0\x02\x01\x02"."\0\0\0\0",
            $message
        );
    }

    /** Without the prefixes, moving a byte from one part to the next would keep the signature valid. */
    public function test_moving_bytes_between_parts_changes_the_signed_message(): void
    {
        $this->assertNotSame(
            EncryptionHelper::envelopeSignedMessage('ab', 'c', 'ek', 'ct'),
            EncryptionHelper::envelopeSignedMessage('a', 'bc', 'ek', 'ct')
        );
    }

    public function test_a_signing_key_pair_signs_and_verifies_in_the_raw_encoding(): void
    {
        $pair = EncryptionHelper::generateSigningKeyPair();

        $this->assertTrue(EncryptionHelper::isEcPublicKey($pair['public_key']));

        // Many signatures, so r or s with a leading zero byte (DER drops it) come up too.
        for ($i = 0; $i < 32; $i++) {
            $message = "message {$i}";
            $signature = EncryptionHelper::ecdsaSign($message, $pair['private_key_der']);

            $this->assertSame(EncryptionHelper::SIGNATURE_BYTES, strlen($signature));
            $this->assertTrue(EncryptionHelper::ecdsaVerify($message, $signature, $pair['public_key']));
            $this->assertFalse(EncryptionHelper::ecdsaVerify($message.'!', $signature, $pair['public_key']));
        }
    }

    public function test_a_signature_does_not_verify_under_another_key_or_in_another_shape(): void
    {
        $pair = EncryptionHelper::generateSigningKeyPair();
        $other = EncryptionHelper::generateSigningKeyPair();
        $signature = EncryptionHelper::ecdsaSign('message', $pair['private_key_der']);

        $this->assertFalse(EncryptionHelper::ecdsaVerify('message', $signature, $other['public_key']));
        $this->assertFalse(EncryptionHelper::ecdsaVerify('message', substr($signature, 1), $pair['public_key']));
        $this->assertFalse(EncryptionHelper::ecdsaVerify('message', $signature, 'not base64!'));
    }

    public function test_the_wrapped_signing_key_opens_only_under_its_own_hkdf_key(): void
    {
        $pair = EncryptionHelper::generateSigningKeyPair();
        $unlockKey = random_bytes(32);

        $wrapped = EncryptionHelper::wrapSigningKey($pair['private_key_der'], $unlockKey);

        $this->assertSame(
            $pair['private_key_der'],
            EncryptionHelper::aesGcmDecrypt($wrapped, EncryptionHelper::hkdf($unlockKey, EncryptionHelper::INFO_SIGN_WRAP))
        );

        // Not under the unlockKey itself, which wraps the RSA private key.
        $this->expectException(SecurityException::class);
        EncryptionHelper::aesGcmDecrypt($wrapped, $unlockKey);
    }

    public function test_a_sealed_envelope_is_bound_to_its_context(): void
    {
        $pair = EncryptionHelper::generateSigningKeyPair();
        $dataKey = random_bytes(32);
        $ek = random_bytes(512);
        $aad = EncryptionHelper::envelopeAad('wallets', self::WALLET, 'amount', self::WALLET, 1);

        $envelope = EncryptionHelper::sealEnvelope('150000', $dataKey, $ek, $aad, self::USER, $pair['private_key_der']);

        $this->assertSame(['v', 'kid', 'ek', 'ct', 'sig'], array_keys($envelope));
        $this->assertSame(3, $envelope['v']);
        $this->assertSame($ek, base64_decode($envelope['ek']));

        $signed = EncryptionHelper::envelopeSignedMessage($aad, self::USER, $ek, base64_decode($envelope['ct']));
        $this->assertTrue(EncryptionHelper::ecdsaVerify($signed, base64_decode($envelope['sig']), $pair['public_key']));
        $this->assertSame('150000', EncryptionHelper::aesGcmDecrypt($envelope['ct'], $dataKey, $aad));

        // The same ciphertext under the next revision (a rollback or a moved copy) does not open.
        $this->expectException(SecurityException::class);
        EncryptionHelper::aesGcmDecrypt(
            $envelope['ct'],
            $dataKey,
            EncryptionHelper::envelopeAad('wallets', self::WALLET, 'amount', self::WALLET, 2)
        );
    }

    public static function signedParts(): array
    {
        return [
            'context' => ['aad'],
            'writer' => ['kid'],
            'wrapped data key' => ['ek'],
            'ciphertext' => ['ct'],
        ];
    }

    #[DataProvider('signedParts')]
    public function test_each_envelope_part_is_bound_to_the_signature(string $part): void
    {
        $pair = EncryptionHelper::generateSigningKeyPair();
        $aad = EncryptionHelper::envelopeAad('wallets', self::WALLET, 'amount', self::WALLET, 1);
        $envelope = EncryptionHelper::sealEnvelope(
            '150000',
            random_bytes(32),
            random_bytes(512),
            $aad,
            self::USER,
            $pair['private_key_der'],
        );
        $parts = [
            'aad' => $aad,
            'kid' => $envelope['kid'],
            'ek' => base64_decode($envelope['ek']),
            'ct' => base64_decode($envelope['ct']),
        ];
        $signature = base64_decode($envelope['sig']);

        $this->assertTrue(EncryptionHelper::ecdsaVerify(
            EncryptionHelper::envelopeSignedMessage(...array_values($parts)),
            $signature,
            $pair['public_key'],
        ));

        // Change one byte without changing the length of the signed part.
        $offset = strlen($parts[$part]) - 1;
        $parts[$part][$offset] = $parts[$part][$offset] ^ "\x01";

        $this->assertFalse(EncryptionHelper::ecdsaVerify(
            EncryptionHelper::envelopeSignedMessage(...array_values($parts)),
            $signature,
            $pair['public_key'],
        ));
    }

    public function test_the_shape_check_accepts_a_sealed_envelope_of_the_writer_only(): void
    {
        $json = json_encode($this->sealed());

        $this->assertTrue(EncryptionHelper::isEnvelopeV3($json, self::USER));
        $this->assertFalse(EncryptionHelper::isEnvelopeV3($json, '00000000-0000-4000-8000-000000000000'));
    }

    public function test_an_envelope_for_empty_plaintext_has_a_valid_gcm_container(): void
    {
        $this->assertTrue(EncryptionHelper::isEnvelopeV3(json_encode($this->sealed('')), self::USER));
    }

    public function test_the_envelope_limit_counts_the_entire_json_string(): void
    {
        // Add JSON whitespace so the only difference is the encoded length.
        $atLimit = str_pad(json_encode($this->sealed()), EncryptionHelper::ENVELOPE_MAX_LENGTH);

        $this->assertTrue(EncryptionHelper::isEnvelopeV3($atLimit, self::USER));
        $this->assertFalse(EncryptionHelper::isEnvelopeV3($atLimit.' ', self::USER));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedEnvelopes(): array
    {
        return [
            // As sent: not merged into a sealed envelope.
            'not a string' => [3],
            'not json' => ['ciphertext'],
            'a json list' => ['[3]'],
            // Changes to a sealed envelope (null drops the part).
            'version 2' => [['v' => 2]],
            'version as a string' => [['v' => '3']],
            'no kid' => [['kid' => null]],
            'ek of the wrong size' => [['ek' => base64_encode(random_bytes(256))]],
            'ek that is not base64' => [['ek' => '!!!']],
            'missing ek (the v2 envelope had it nullable)' => [['ek' => null]],
            'ct as a list' => [['ct' => ['ciphertext']]],
            'ct without the GCM version byte' => [['ct' => base64_encode("\x01".random_bytes(40))]],
            'ct too short for iv and tag' => [['ct' => base64_encode("\x02".random_bytes(20))]],
            'missing sig' => [['sig' => null]],
            'sig with an invalid base64 character' => [['sig' => base64_encode(str_repeat('a', 64)).'!']],
            'sig of the wrong size' => [['sig' => base64_encode(random_bytes(72))]],
            'oversized' => [['pad' => str_repeat('A', EncryptionHelper::ENVELOPE_MAX_LENGTH)]],
        ];
    }

    #[DataProvider('malformedEnvelopes')]
    public function test_the_shape_check_rejects_a_malformed_envelope(mixed $change): void
    {
        $value = is_array($change)
            ? json_encode(array_filter([...$this->sealed(), ...$change], fn ($part) => $part !== null))
            : $change;

        $this->assertFalse(EncryptionHelper::isEnvelopeV3($value, self::USER));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function notSigningKeys(): array
    {
        return [
            'not a string' => [null],
            'not base64' => ['not base64!'],
            'not a key' => [base64_encode('fake-sign-key')],
            'too long' => [str_repeat('A', 516)],
        ];
    }

    #[DataProvider('notSigningKeys')]
    public function test_a_value_that_is_not_a_p256_key_is_no_signing_key(mixed $value): void
    {
        $this->assertFalse(EncryptionHelper::isEcPublicKey($value));
    }

    public function test_keys_of_another_type_or_curve_are_no_signing_key(): void
    {
        $spki = static fn ($key): string => preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);

        $p384 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);

        $this->assertFalse(EncryptionHelper::isEcPublicKey($spki($p384)));
        $this->assertFalse(EncryptionHelper::isEcPublicKey($spki($rsa)));
    }

    /**
     * @return array{v: int, kid: string, ek: string, ct: string, sig: string}
     */
    private function sealed(string $plaintext = 'x'): array
    {
        return EncryptionHelper::sealEnvelope(
            $plaintext,
            random_bytes(32),
            random_bytes(512),
            EncryptionHelper::envelopeAad('wallets', self::WALLET, 'name', self::WALLET, 1),
            self::USER,
            EncryptionHelper::generateSigningKeyPair()['private_key_der'],
        );
    }
}
