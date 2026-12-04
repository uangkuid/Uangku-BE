<?php

namespace App\Repositories\Redis;

use LaravelEasyRepository\Repository;

interface RedisRepository extends Repository
{
    public function storeRedis($key, $value, $expire = 0);

    public function getRedis($key): ?string;

    public function deleteRedis($key);

    /**
     * Atomically increment a counter and return its new value. The expiry is
     * set only when the counter is created, so later increments never extend it.
     */
    public function incrementRedis(string $key, int $expire): int;

    /**
     * Delete a key and report whether this call is the one that removed it.
     * Use it to consume a one-time value (e.g. an invitation) race-free.
     */
    public function claimRedis(string $key): bool;
}
