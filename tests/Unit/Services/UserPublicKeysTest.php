<?php

namespace Tests\Unit\Services;

use App\Exceptions\UserException;
use App\Models\UserKey;
use App\Repositories\S3\S3Repository;
use App\Repositories\User\UserRepository;
use App\Services\Family\FamilyService;
use App\Services\User\UserServiceImplement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserPublicKeysTest extends TestCase
{
    private const CALLER = 'caller-id';

    private const PEER = 'peer-id';

    public static function allowedLookups(): array
    {
        return [
            'own keys' => [self::CALLER],
            'workspace peer keys' => [self::PEER],
        ];
    }

    #[DataProvider('allowedLookups')]
    public function test_an_allowed_lookup_only_returns_public_key_material(string $target): void
    {
        $repository = $this->createMock(UserRepository::class);
        if ($target === self::CALLER) {
            $repository->expects($this->never())->method('sharesWorkspace');
        } else {
            $repository->expects($this->once())->method('sharesWorkspace')->with(self::CALLER, $target)->willReturn(true);
        }
        $repository->expects($this->once())->method('getUserKey')->with($target)->willReturn(new UserKey([
            'public_key' => 'public encryption key',
            'sign_public_key' => 'public signing key',
            'private_key' => 'wrapped encryption key',
            'wrapped_sign_private_key' => 'wrapped signing key',
            'salt' => 'private account salt',
        ]));

        $this->assertSame([
            'id' => $target,
            'public_key' => 'public encryption key',
            'sign_public_key' => 'public signing key',
        ], $this->service($repository)->getPublicKeys(self::CALLER, $target));
    }

    public function test_a_stranger_cannot_trigger_a_key_lookup(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->once())->method('sharesWorkspace')->with(self::CALLER, self::PEER)->willReturn(false);
        $repository->expects($this->never())->method('getUserKey');

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('User not found');

        $this->service($repository)->getPublicKeys(self::CALLER, self::PEER);
    }

    public function test_an_allowed_lookup_without_a_key_record_is_not_found(): void
    {
        $repository = $this->createStub(UserRepository::class);
        $repository->method('sharesWorkspace')->willReturn(true);
        $repository->method('getUserKey')->willReturn(null);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('User not found');

        $this->service($repository)->getPublicKeys(self::CALLER, self::PEER);
    }

    private function service(UserRepository $repository): UserServiceImplement
    {
        return new UserServiceImplement(
            $repository,
            $this->createStub(S3Repository::class),
            $this->createStub(FamilyService::class),
        );
    }
}
