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
     * Delete $key only while it still holds $expected (one atomic compare-and-delete), and
     * report whether this call removed it. Use it to consume the one-time value that was
     * validated (an OTP session, an invitation): a replacement written in the meantime is
     * left alone, and of two concurrent claims only one wins.
     */
    public function claimRedis(string $key, string $expected): bool;

    /**
     * Run a Lua script atomically: no other Redis command runs between its steps.
     *
     * @param  list<string>  $keys
     * @param  list<string|int>  $args
     */
    public function evalRedis(string $script, array $keys, array $args = []): mixed;
}
