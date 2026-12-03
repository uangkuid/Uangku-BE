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
 * The seeded admin simulates a real client, so its default wallet must be a
 * hybrid envelope the client can open with the unwrapped private key
 * (docs/encryption.md §4.1) — not plaintext.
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

        $this->assertSame("Administrator's Cash", $this->openEnvelope($wallet->name, $privateKeyPem));
        $this->assertSame('0', $this->openEnvelope($wallet->amount, $privateKeyPem));
    }

    private function openEnvelope(string $json, string $privateKeyPem): string
    {
        $envelope = json_decode($json, true);
        $this->assertIsArray($envelope, 'wallet field must be envelope JSON, got plaintext');
        $this->assertSame(2, $envelope['v']);

        $this->assertTrue(openssl_private_decrypt(
            base64_decode($envelope['ek'], true),
            $dataKey,
            openssl_pkey_get_private($privateKeyPem),
            OPENSSL_PKCS1_OAEP_PADDING,
            'sha256',
        ));

        return EncryptionHelper::aesGcmDecrypt($envelope['ct'], $dataKey);
    }
}
