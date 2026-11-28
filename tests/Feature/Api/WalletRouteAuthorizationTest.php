<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\TestCase;

/**
 * A wallet route is authorized against the wallet in its path, a transaction
 * route against the `wallet` input. Neither may stand in for the other.
 */
class WalletRouteAuthorizationTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    public static function walletRoutes(): array
    {
        $cases = [];

        foreach (['member', 'snapshot', 'transaction'] as $route) {
            foreach (['query', 'body'] as $place) {
                $cases["{$route}, wallet in the {$place}"] = [$route, $place];
            }
        }

        return $cases;
    }

    #[DataProvider('walletRoutes')]
    public function test_wallet_input_does_not_open_another_wallet(string $route, string $place): void
    {
        $victimWallet = $this->createPersonalWallet($this->owner);

        $attacker = $this->createUser();
        $ownWallet = $this->createPersonalWallet($attacker);

        $this->getWithWallet($attacker, "/api/wallet/{$victimWallet->id}/{$route}", $ownWallet->id, $place)
            ->assertStatus(403);
    }

    #[DataProvider('departures')]
    public function test_former_family_member_cannot_read_a_family_wallet_through_their_own(string $departure): void
    {
        $familyWallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $familyWallet);
        $ownWallet = $this->createPersonalWallet($this->member);

        $this->depart($this->member, $departure);

        foreach (['member', 'snapshot'] as $route) {
            $this->asUser($this->member)
                ->getJson("/api/wallet/{$familyWallet->id}/{$route}?wallet={$ownWallet->id}")
                ->assertStatus(403);
        }
    }

    public function test_wallet_input_is_ignored_on_a_wallet_route(): void
    {
        $wallet = $this->createPersonalWallet($this->owner);
        $foreignWallet = $this->createPersonalWallet($this->createUser());

        foreach (['member', 'snapshot'] as $route) {
            $this->asUser($this->owner)
                ->getJson("/api/wallet/{$wallet->id}/{$route}?wallet={$foreignWallet->id}")
                ->assertOk();
        }
    }

    public static function transactionRoutes(): array
    {
        return [
            'create' => ['POST', '/api/transaction'],
            'update' => ['PUT', '/api/transaction/{wallet}'],
            'delete' => ['DELETE', '/api/transaction/{wallet}'],
        ];
    }

    #[DataProvider('transactionRoutes')]
    public function test_transaction_route_rejects_a_wallet_without_access(string $method, string $url): void
    {
        $foreignWallet = $this->createPersonalWallet($this->createUser());
        $ownWallet = $this->createPersonalWallet($this->owner);

        // The id in the path is one the user does have access to: it must not count.
        $this->asUser($this->owner)
            ->json($method, str_replace('{wallet}', $ownWallet->id, $url), ['wallet' => $foreignWallet->id])
            ->assertStatus(403);
    }

    #[DataProvider('transactionRoutes')]
    public function test_transaction_route_requires_the_wallet_input(string $method, string $url): void
    {
        $ownWallet = $this->createPersonalWallet($this->owner);
        $url = str_replace('{wallet}', $ownWallet->id, $url);

        foreach ([[], ['wallet' => ''], ['wallet' => [$ownWallet->id]]] as $payload) {
            $this->asUser($this->owner)
                ->json($method, $url, $payload)
                ->assertStatus(400)
                ->assertJsonPath('message', 'Wallet ID is required!');
        }
    }

    private function createPersonalWallet(User $user): Wallet
    {
        $wallet = $this->createWallet($user);
        $this->giveWalletAccess($user, $wallet, RoleWallet::Admin);

        return $wallet;
    }

    private function getWithWallet(User $user, string $url, string $walletId, string $place): TestResponse
    {
        if ($place === 'query') {
            return $this->asUser($user)->getJson("{$url}?wallet={$walletId}");
        }

        return $this->asUser($user)->json('GET', $url, ['wallet' => $walletId]);
    }
}
