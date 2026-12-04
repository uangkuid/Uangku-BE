<?php

namespace App\Helpers;

use App\Repositories\Redis\RedisRepository;

/**
 * Caps wrong guesses per issued OTP. Route throttles alone only slow guessing
 * down: a 6-digit OTP with an unlimited number of sessions falls to a patient
 * attacker. After MAX_FAILURES wrong OTP/uuid submissions the session is
 * burned and the user has to request a new OTP.
 *
 * Counting a failure (and burning the session on the last one) and consuming
 * the session on success are each one Redis script, so they never interleave:
 * once the fifth wrong guess is counted the session is already gone, and no
 * request that read it earlier can still claim it. A correct guess never
 * touches the counter before its claim.
 */
final class OtpAttempts
{
    public const MAX_FAILURES = 5;

    /** Same lifetime as an OTP session (OtpServiceImplement::$ttl). */
    public const TTL = 300;

    public const BURNED_MESSAGE = 'Too many invalid OTP attempts, please request a new OTP!';

    public const CONSUMED_MESSAGE = 'OTP session expired, please request a new OTP!';

    /** KEYS: session, counter. ARGV: ttl, max failures. Returns 1 when this failure burned the session. */
    private const RECORD_FAILURE = <<<'LUA'
        local n = redis.call('INCR', KEYS[2])
        if n == 1 then redis.call('EXPIRE', KEYS[2], ARGV[1]) end
        if n >= tonumber(ARGV[2]) then
            redis.call('DEL', KEYS[1], KEYS[2])
            return 1
        end
        return 0
        LUA;

    /** KEYS: session, counter. ARGV: validated session, max failures. Returns 1 when claimed. */
    private const CONSUME = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        if tonumber(redis.call('GET', KEYS[2]) or '0') >= tonumber(ARGV[2]) then return 0 end
        redis.call('DEL', KEYS[1], KEYS[2])
        return 1
        LUA;

    public static function key(string $sessionKey): string
    {
        return "{$sessionKey}:attempts";
    }

    /**
     * Count one wrong guess. Returns true when this guess used up the budget,
     * in which case the OTP session has been deleted in the same step.
     */
    public static function recordFailure(RedisRepository $redis, string $sessionKey): bool
    {
        return (int) $redis->evalRedis(
            self::RECORD_FAILURE,
            [$sessionKey, self::key($sessionKey)],
            [self::TTL, self::MAX_FAILURES],
        ) === 1;
    }

    /**
     * Atomically claim the OTP session before anything is written, and only if it still holds
     * $validatedSession (the exact value the OTP was checked against) and has not used up its
     * guesses. Only one request can win: a concurrent request with the same OTP, one that read
     * the session before a fifth wrong guess burned it, or one whose session was replaced by a
     * newer OTP gets false and must not change anything (a replacement session is left untouched).
     */
    public static function consume(RedisRepository $redis, string $sessionKey, string $validatedSession): bool
    {
        return (int) $redis->evalRedis(
            self::CONSUME,
            [$sessionKey, self::key($sessionKey)],
            [$validatedSession, self::MAX_FAILURES],
        ) === 1;
    }

    /** Forget past failures: a fresh OTP was issued. */
    public static function reset(RedisRepository $redis, string $sessionKey): void
    {
        $redis->deleteRedis(self::key($sessionKey));
    }
}
