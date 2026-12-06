<?php

namespace App\Repositories\Redis;

use Illuminate\Support\Facades\Redis;
use LaravelEasyRepository\Implementations\Eloquent;

class RedisRepositoryImplement extends Eloquent implements RedisRepository
{
    public function storeRedis($key, $value, $expire = 0)
    {
        Redis::command('set', [$key, $value, 'EX', $expire]);
    }

    public function getRedis($key): ?string
    {
        return Redis::get($key);
    }

    public function deleteRedis($key)
    {
        Redis::del($key);
    }

    public function incrementRedis(string $key, int $expire): int
    {
        $value = (int) Redis::incr($key);

        if ($value === 1) {
            Redis::expire($key, $expire);
        }

        return $value;
    }

    public function claimRedis(string $key, string $expected): bool
    {
        $script = <<<'LUA'
            if redis.call('GET', KEYS[1]) == ARGV[1] then
                return redis.call('DEL', KEYS[1])
            end
            return 0
            LUA;

        return (int) $this->evalRedis($script, [$key], [$expected]) === 1;
    }

    public function evalRedis(string $script, array $keys, array $args = []): mixed
    {
        return Redis::eval($script, count($keys), ...$keys, ...$args);
    }
}
