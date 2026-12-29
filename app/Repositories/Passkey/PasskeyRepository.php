<?php

namespace App\Repositories\Passkey;

use App\Models\Passkey;
use Illuminate\Support\Collection;
use LaravelEasyRepository\Repository;

interface PasskeyRepository extends Repository
{
    /**
     * The user's passkeys, oldest first.
     *
     * @return Collection<int, Passkey>
     */
    public function listForUser(string $userId): Collection;

    public function countForUser(string $userId): int;

    public function findForUser(string $id, string $userId): ?Passkey;

    /**
     * The passkey with this credential id (raw bytes), its row locked until the transaction ends.
     *
     * @param  string|null  $userId  only a passkey of this user
     */
    public function lockByCredentialId(string $credentialId, ?string $userId = null): ?Passkey;

    /** Whether any account already has this credential id (raw bytes). */
    public function isCredentialRegistered(string $credentialId): bool;

    public function deleteForUser(string $id, string $userId): void;

    /** Drop every passkey of this user: the keys they open have been replaced. */
    public function deleteAllForUser(string $userId): void;
}
