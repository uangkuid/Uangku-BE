<?php

namespace App\Repositories\PinUnlock;

use App\Models\PinUnlock;
use LaravelEasyRepository\Repository;

interface PinUnlockRepository extends Repository
{
    /** The user's device, unless it has expired. */
    public function findActive(string $id, string $userId): ?PinUnlock;

    public function deleteForUser(string $id, string $userId): void;

    public function deleteExpiredForUser(string $userId): void;

    /** Drop the devices that last enrolled or unlocked in this session. */
    public function deleteForSession(string $userId, string $sessionId): void;

    /** Drop every device not known to belong to this session. */
    public function deleteForOtherSessions(string $userId, string $sessionId): void;

    /** Drop every device of this user: each of them needs the password again. */
    public function deleteAllForUser(string $userId): void;
}
