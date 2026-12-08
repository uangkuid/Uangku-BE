<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

class FamilyControllerTest extends TestCase
{
    use CryptoFixtures;
    use RefreshDatabase;

    public function test_store_family_requires_authentication(): void
    {
        $response = $this->postJson('/api/family', [
            'name' => 'Test Family',
        ]);

        $response->assertStatus(401);
    }

    public function test_join_family_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/join', [
            'invitation_code' => 'test-code',
        ]);

        $response->assertStatus(401);
    }

    public function test_show_family_requires_authentication(): void
    {
        $response = $this->getJson('/api/family/1');

        $response->assertStatus(401);
    }

    public function test_leave_family_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/1/leave');

        $response->assertStatus(401);
    }

    public function test_get_family_member_requires_authentication(): void
    {
        $response = $this->getJson('/api/family/1/member');

        $response->assertStatus(401);
    }

    public function test_my_key_requires_authentication(): void
    {
        $response = $this->getJson('/api/family/1/my-key');

        $response->assertStatus(401);
    }

    public function test_pending_keys_requires_authentication(): void
    {
        $response = $this->getJson('/api/family/1/pending-keys');

        $response->assertStatus(401);
    }

    public function test_grant_member_key_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/1/member-key', [
            'user_id' => 'test-user-id',
            'wrapped_private_key' => 'ciphertext',
        ]);

        $response->assertStatus(401);
    }

    /** Changed with the contract (docs/encryption.md §9.1): rotate-key was replaced by the rotation routes. */
    public function test_rotation_routes_require_authentication(): void
    {
        $this->postJson('/api/family/1/rotation', ['key_version' => 2])->assertStatus(401);
        $this->getJson('/api/family/1/rotation/records')->assertStatus(401);
        $this->postJson('/api/family/1/rotation/records', ['records' => []])->assertStatus(401);
        $this->postJson('/api/family/1/rotation/commit', ['public_key' => 'test-public-key', 'member_keys' => []])->assertStatus(401);
        $this->deleteJson('/api/family/1/rotation')->assertStatus(401);
    }

    public function test_update_family_requires_authentication(): void
    {
        $response = $this->putJson('/api/family/1', [
            'name' => 'Updated Family',
        ]);

        $response->assertStatus(401);
    }

    public function test_get_family_admin_requires_authentication(): void
    {
        $response = $this->getJson('/api/family/1/admin');

        $response->assertStatus(401);
    }

    public function test_grant_admin_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/1/admin', [
            'user_id' => 1,
        ]);

        $response->assertStatus(401);
    }

    public function test_revoke_admin_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/1/admin/1/revoke');

        $response->assertStatus(401);
    }

    public function test_revoke_member_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/1/member/1/revoke');

        $response->assertStatus(401);
    }

    public function test_invite_member_requires_authentication(): void
    {
        $response = $this->postJson('/api/family/1/invite', [
            'email' => 'test@example.com',
        ]);

        $response->assertStatus(401);
    }
}
