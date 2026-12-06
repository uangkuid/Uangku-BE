<?php

namespace Tests\Feature;

use App\Helpers\EncryptionHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Models\Wallet;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The seeded admin simulates a real client, so its default wallet must be an
 * envelope v3 the client can open with the unwrapped private key and verify
 * with the admin's signing key (docs/encryption.md §4.3) — not plaintext.
 */
class UserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_default_wallet_is_decryptable_like_a_real_client_would(): void
    {
        $this->seed(UserSeeder::class);

        $user = User::query()->firstOrFail();
        $userKey = UserKey::query()->where('users', $user->id)->firstOrFail();
        $wallet = Wallet::query()->where('created_by', $user->id)->firstOrFail();

        // Client login: re-derive unlockKey from password + secret key + salt, unwrap the private key.
        $unlockKey = EncryptionHelper::deriveUnlockKey(
            'Password123',
            env('ADMIN_SECRET_KEY'),
            base64_decode($userKey->salt, true),
            (int) $userKey->iterations,
        );
        $privateKeyPem = EncryptionHelper::aesGcmDecrypt($userKey->private_key, $unlockKey);
        $this->assertStringStartsWith('-----BEGIN PRIVATE KEY-----', $privateKeyPem, 'clients expect PKCS#8');

        $this->assertSame("Administrator's Cash", $this->openEnvelope($wallet, 'name', $privateKeyPem, $userKey));
        $this->assertSame('0', $this->openEnvelope($wallet, 'amount', $privateKeyPem, $userKey));

        // The stored signing key unwraps with the same unlockKey and signs new records.
        $signPrivateKeyDer = EncryptionHelper::aesGcmDecrypt(
            $userKey->wrapped_sign_private_key,
            EncryptionHelper::hkdf($unlockKey, EncryptionHelper::INFO_SIGN_WRAP),
        );
        $message = 'a fresh record';
        $this->assertTrue(EncryptionHelper::ecdsaVerify(
            $message,
            EncryptionHelper::ecdsaSign($message, $signPrivateKeyDer),
            $userKey->sign_public_key,
        ));
    }

    /** The client's open: verify the signature over the context first, then unwrap and decrypt. */
    private function openEnvelope(Wallet $wallet, string $field, string $privateKeyPem, UserKey $userKey): string
    {
        $envelope = json_decode($wallet->{$field}, true);
        $this->assertIsArray($envelope, 'wallet field must be envelope JSON, got plaintext');
        $this->assertSame(3, $envelope['v']);
        $this->assertSame($wallet->created_by, $envelope['kid']);

        $aad = EncryptionHelper::envelopeAad('wallets', $wallet->id, $field, $wallet->id, (int) $wallet->revision);
        $ek = base64_decode($envelope['ek'], true);
        $this->assertTrue(EncryptionHelper::ecdsaVerify(
            EncryptionHelper::envelopeSignedMessage($aad, $envelope['kid'], $ek, base64_decode($envelope['ct'], true)),
            base64_decode($envelope['sig'], true),
            $userKey->sign_public_key,
        ));

        $this->assertTrue(openssl_private_decrypt(
            $ek,
            $dataKey,
            openssl_pkey_get_private($privateKeyPem),
            OPENSSL_PKCS1_OAEP_PADDING,
            'sha256',
        ));

        return EncryptionHelper::aesGcmDecrypt($envelope['ct'], $dataKey, $aad);
    }
}
