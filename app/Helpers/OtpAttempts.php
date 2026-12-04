<?php

namespace App\Helpers;

use App\Repositories\Redis\RedisRepository;

/**
 * Caps guesses per issued OTP. Route throttles alone only slow guessing down:
 * a 6-digit OTP with an unlimited number of sessions falls to a patient
 * attacker. A session evaluates at most MAX_FAILURES guesses; the one that
 * uses up the budget with a wrong OTP burns it, and the user has to request a
 * new OTP.
 *
 * Every guess, right or wrong, first takes a slot with reserve() (one atomic
 * INCR) and is only compared once it holds one. Concurrency therefore cannot
 * stretch the budget: a sixth request is refused before its OTP is looked at,
 * whatever order the earlier five finish in. Burning and consuming are each
 * one Redis script as well, so a request that read the session before it was
 * burned, consumed or replaced cannot claim it. A burn removes the counter with
 * the session: the claim compares the session itself, so a fresh count against a
 * session that no longer exists can never win.
 */
final class OtpAttempts
{
    public const MAX_FAILURES = 5;

    /** Same lifetime as an OTP session (OtpServiceImplement::$ttl). */
    public const TTL = 300;

    public const BURNED_MESSAGE = 'Too many invalid OTP attempts, please request a new OTP!';

    public const CONSUMED_MESSAGE = 'OTP session expired, please request a new OTP!';

    /**
     * KEYS: session, counter. ARGV: ttl, max. Returns 1 while the guess fits the budget; past
     * it the session is deleted (burned) and 0 is returned.
     */
    private const RESERVE = <<<'LUA'
        local n = redis.call('INCR', KEYS[2])
        if n == 1 then redis.call('EXPIRE', KEYS[2], ARGV[1]) end
        if n > tonumber(ARGV[2]) then
            redis.call('DEL', KEYS[1], KEYS[2])
            return 0
        end
        return 1
        LUA;

    /** KEYS: session, counter. ARGV: max. Burns the session once the budget is used up. */
    private const RECORD_FAILURE = <<<'LUA'
        if tonumber(redis.call('GET', KEYS[2]) or '0') >= tonumber(ARGV[1]) then
            redis.call('DEL', KEYS[1], KEYS[2])
            return 1
        end
        return 0
        LUA;

    /** KEYS: session, counter. ARGV: validated session. Returns 1 when claimed. */
    private const CONSUME = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        redis.call('DEL', KEYS[1], KEYS[2])
        return 1
        LUA;

    public static function key(string $sessionKey): string
    {
        return "{$sessionKey}:attempts";
    }

    /**
     * Take one guess from the session's budget, before comparing the OTP. False means the
     * budget is spent (the session is burned): refuse without looking at the OTP.
     */
    public static function reserve(RedisRepository $redis, string $sessionKey): bool
    {
        return (int) $redis->evalRedis(
            self::RESERVE,
            [$sessionKey, self::key($sessionKey)],
            [self::TTL, self::MAX_FAILURES],
        ) === 1;
    }

    /**
     * A reserved guess turned out wrong. Returns true when it was the last one in the
     * budget, in which case the OTP session has been deleted in the same step.
     */
    public static function recordFailure(RedisRepository $redis, string $sessionKey): bool
    {
        return (int) $redis->evalRedis(
            self::RECORD_FAILURE,
            [$sessionKey, self::key($sessionKey)],
            [self::MAX_FAILURES],
        ) === 1;
    }

    /**
     * Atomically claim the OTP session before anything is written, and only if it still holds
     * $validatedSession (the exact value the OTP was checked against). Only one request can
     * win: a concurrent request with the same OTP, one that read the session before it was
     * burned, or one whose session was replaced by a newer OTP gets false and must not change
     * anything (a replacement session is left untouched).
     */
    public static function consume(RedisRepository $redis, string $sessionKey, string $validatedSession): bool
    {
        return (int) $redis->evalRedis(
            self::CONSUME,
            [$sessionKey, self::key($sessionKey)],
            [$validatedSession],
        ) === 1;
    }

    /** Forget past guesses: a fresh OTP was issued. */
    public static function reset(RedisRepository $redis, string $sessionKey): void
    {
        $redis->deleteRedis(self::key($sessionKey));
    }
}
