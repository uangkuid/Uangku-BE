<?php

namespace Tests\Unit\Services;

use App\Exceptions\GeneralException;
use App\Models\WalletSnapshot;
use App\Repositories\FamilyKey\FamilyKeyRepository;
use App\Repositories\FamilyMember\FamilyMemberRepository;
use App\Repositories\User\UserRepository;
use App\Repositories\Wallet\WalletRepository;
use App\Repositories\WalletAccess\WalletAccessRepository;
use App\Repositories\WalletSnapshot\WalletSnapshotRepository;
use App\Repositories\WalletTransaction\WalletTransactionRepository;
use App\Services\Wallet\WalletServiceImplement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WalletSnapshotTest extends TestCase
{
    private const WALLET = 'wallet-id';

    private const TRANSACTION = 'wallet-transaction-id';

    private const LATEST = 'latest-snapshot-id';

    private const BALANCE = 'client-supplied balance envelope';

    public function test_a_write_with_the_latest_snapshot_stores_the_client_balance_at_the_next_revision(): void
    {
        $repository = $this->createMock(WalletSnapshotRepository::class);
        $repository->expects($this->once())->method('getLastSnapshot')->with(self::WALLET)->willReturn($this->latestSnapshot());
        $created = new WalletSnapshot(['balance' => self::BALANCE, 'revision' => 8]);
        $repository->expects($this->once())->method('createWalletSnapshot')
            ->with(self::WALLET, self::TRANSACTION, self::BALANCE, 8)
            ->willReturn($created);

        $this->assertSame($created, $this->service($repository)->createWalletSnapshot(
            self::WALLET,
            self::TRANSACTION,
            self::BALANCE,
            self::LATEST,
        ));
    }

    public static function outdatedSnapshotIds(): array
    {
        return [
            'omitted snapshot id' => [null],
            'older snapshot id' => ['older-snapshot-id'],
        ];
    }

    #[DataProvider('outdatedSnapshotIds')]
    public function test_a_write_cannot_append_to_an_existing_wallet_without_its_latest_snapshot(?string $snapshotId): void
    {
        $repository = $this->createMock(WalletSnapshotRepository::class);
        $repository->expects($this->once())->method('getLastSnapshot')->with(self::WALLET)->willReturn($this->latestSnapshot());
        $repository->expects($this->never())->method('createWalletSnapshot');

        $this->expectException(GeneralException::class);
        $this->expectExceptionMessage('Snapshot not found or does not match the last snapshot');

        $this->service($repository)->createWalletSnapshot(self::WALLET, self::TRANSACTION, self::BALANCE, $snapshotId);
    }

    private function latestSnapshot(): WalletSnapshot
    {
        return (new WalletSnapshot(['revision' => 7]))->forceFill(['id' => self::LATEST]);
    }

    private function service(WalletSnapshotRepository $repository): WalletServiceImplement
    {
        return new WalletServiceImplement(
            $this->createStub(WalletRepository::class),
            $this->createStub(WalletAccessRepository::class),
            $this->createStub(FamilyKeyRepository::class),
            $this->createStub(FamilyMemberRepository::class),
            $this->createStub(UserRepository::class),
            $this->createStub(WalletTransactionRepository::class),
            $repository,
        );
    }
}
