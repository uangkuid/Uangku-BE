<?php

namespace Tests\Concerns;

use App\Enums\RoleFamily;
use App\Enums\RoleWallet;
use App\Enums\WalletType;
use App\Models\Family;
use App\Models\FamilyKey;
use App\Models\FamilyMember;
use App\Models\User;
use App\Models\UserKey;
use App\Models\Wallet;
use App\Models\WalletAccess;
use Illuminate\Support\Facades\Facade;

/**
 * Fixtures for feature tests about families. The using test sets $owner and
 * $family before calling depart().
 */
trait BuildsFamilies
{
    private User $owner;

    private User $member;

    private Family $family;

    /**
     * How a member stops being active, as seen through the API.
     */
    public static function departures(): array
    {
        return [
            'revoked by an admin' => ['revoke'],
            'left on their own' => ['leave'],
        ];
    }

    /**
     * A family with an owner and one plain member.
     */
    private function setUpFamily(): void
    {
        $this->owner = $this->createUser();
        $this->member = $this->createUser();

        $this->family = $this->createFamily($this->owner);
        $this->addToFamily($this->member, $this->family);
    }

    /**
     * Authenticate the next request as $user. The guard and the JWT singletons
     * remember the previous user between requests of the same test.
     */
    private function asUser(User $user): static
    {
        $this->app['auth']->forgetGuards();

        foreach (['auth.driver', 'tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.provider.auth'] as $binding) {
            $this->app->forgetInstance($binding);
        }

        Facade::clearResolvedInstances();

        return $this->withHeader('Authorization', 'Bearer '.auth('api')->login($user));
    }

    private function createUser(): User
    {
        return User::factory()->create();
    }

    /** The public key a family key wrap for $user is sealed to (their current one). */
    private function recipientKey(User $user): string
    {
        return (string) (UserKey::where('users', $user->id)->value('public_key')
            ?? UserKey::factory()->create(['users' => $user->id])->public_key);
    }

    private function createFamily(User $owner): Family
    {
        $family = Family::create(['name' => 'ciphertext-family', 'created_by' => $owner->id]);

        FamilyKey::create(['family' => $family->id, 'public_key' => 'family-public-key']);

        $this->addToFamily($owner, $family, RoleFamily::Owner);

        return $family;
    }

    private function addToFamily(User $user, Family $family, RoleFamily $role = RoleFamily::Member): void
    {
        FamilyMember::create(['user' => $user->id, 'family' => $family->id, 'role' => $role->value]);
    }

    private function depart(User $user, string $departure): void
    {
        if ($departure === 'revoke') {
            $this->asUser($this->owner)
                ->postJson("/api/family/{$this->family->id}/member/{$user->id}/revoke")
                ->assertOk();

            return;
        }

        $this->asUser($user)
            ->postJson("/api/family/{$this->family->id}/leave")
            ->assertOk();
    }

    /**
     * A personal wallet without any access, or a family wallet with $creator as
     * its wallet admin (a family wallet always has one).
     */
    private function createWallet(User $creator, ?Family $family = null): Wallet
    {
        $wallet = Wallet::create([
            'name' => 'ciphertext-wallet',
            'amount' => 'ciphertext-amount',
            'created_by' => $creator->id,
            'families' => $family?->id,
            'type' => $family ? WalletType::Family->value : WalletType::Personal->value,
            'status' => 'active',
        ]);

        if ($family) {
            $this->giveWalletAccess($creator, $wallet, RoleWallet::Admin);
        }

        return $wallet;
    }

    private function giveWalletAccess(User $user, Wallet $wallet, RoleWallet $role = RoleWallet::Member): WalletAccess
    {
        return WalletAccess::create([
            'users' => $user->id,
            'wallets' => $wallet->id,
            'role' => $role->value,
            'is_active' => true,
        ]);
    }
}
