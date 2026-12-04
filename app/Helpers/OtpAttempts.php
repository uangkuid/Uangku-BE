<?php

namespace App\Helpers;

use App\Repositories\Redis\RedisRepository;

/**
 * Caps wrong guesses per issued OTP. Route throttles alone only slow guessing
 * down: a 6-digit OTP with an unlimited number of sessions falls to a patient
 * attacker. After MAX_FAILURES wrong OTP/uuid submissions the session is
 * burned and the user has to request a new OTP.
 *
 * The counter lives in its own Redis key so it can be incremented atomically
 * (concurrent guesses cannot all slip under the limit).
 */
final class OtpAttempts
{
    public const MAX_FAILURES = 5;

    /** Same lifetime as an OTP session (OtpServiceImplement::$ttl). */
    public const TTL = 300;

    public const BURNED_MESSAGE = 'Too many invalid OTP attempts, please request a new OTP!';

    public static function key(string $sessionKey): string
    {
        return "{$sessionKey}:attempts";
    }

    /**
     * Count one wrong guess. Returns true when this guess used up the budget,
     * in which case the OTP session has been deleted.
     */
    public static function recordFailure(RedisRepository $redis, string $sessionKey): bool
    {
        if ($redis->incrementRedis(self::key($sessionKey), self::TTL) < self::MAX_FAILURES) {
            return false;
        }

        $redis->deleteRedis($sessionKey);
        $redis->deleteRedis(self::key($sessionKey));

        return true;
    }

    public const CONSUMED_MESSAGE = 'OTP session expired, please request a new OTP!';

    /**
     * Atomically claim the OTP session before anything is written, and only if it still holds
     * $validatedSession (the exact value the OTP was checked against). Only one request can
     * win: a concurrent request with the same OTP, one that read the session before a fifth
     * wrong guess burned it, or one whose session was replaced by a newer OTP gets false and
     * must not change anything (a replacement session is left untouched).
     */
    public static function consume(RedisRepository $redis, string $sessionKey, string $validatedSession): bool
    {
        if (! $redis->claimRedis($sessionKey, $validatedSession)) {
            return false;
        }

        self::reset($redis, $sessionKey);

        return true;
    }

    /** Forget past failures: a fresh OTP was issued, or the session was consumed. */
    public static function reset(RedisRepository $redis, string $sessionKey): void
    {
        $redis->deleteRedis(self::key($sessionKey));
    }
}
