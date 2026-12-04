<?php

namespace App\Helpers;

use App\Repositories\Redis\RedisRepository;

/**
 * Caps guesses per issued OTP. Route throttles alone only slow guessing down:
 * a 6-digit OTP with an unlimited number of sessions falls to a patient
 * attacker. A session evaluates at most MAX_FAILURES guesses; a wrong guess in
 * the last slot burns it, and the user has to request a new OTP.
 *
 * Every guess, right or wrong, first takes a numbered slot with reserve() (one
 * atomic INCR) and is only compared once it holds one. Concurrency therefore
 * cannot stretch the budget: a sixth request is refused before its OTP is looked
 * at, whatever order the earlier five finish in. Only the guess that holds the
 * last slot can burn the session, so a late failure from an earlier slot never
 * burns a session that a correct guess in the last slot is about to claim.
 *
 * The budget belongs to one issued session: its counter is named after a hash of
 * the session value. A new OTP therefore starts with a fresh counter the moment
 * it is stored (no separate reset to race with), and every script first checks
 * that the session still holds the value the request read. A request that read
 * an older session can neither charge nor burn its replacement, and one that
 * read a session since burned, consumed or replaced cannot claim it.
 *
 * deletePin() needs a second factor after the OTP (the current PIN). Its PIN
 * guesses have their own budget (KIND_PIN) on the same session, and a correct OTP
 * hands its slot back (release()), so mistyping the PIN does not eat the OTP
 * budget while the PIN guesses stay bounded.
 */
final class OtpAttempts
{
    public const MAX_FAILURES = 5;

    /** Same lifetime as an OTP session (OtpServiceImplement::$ttl). */
    public const TTL = 300;

    public const KIND_OTP = 'otp';

    public const KIND_PIN = 'pin';

    public const BURNED_MESSAGE = 'Too many invalid OTP attempts, please request a new OTP!';

    public const PIN_BURNED_MESSAGE = 'Too many invalid PIN attempts, please request a new OTP!';

    public const CONSUMED_MESSAGE = 'OTP session expired, please request a new OTP!';

    /** reserve(): the session no longer holds the value the request read. */
    public const STALE = -1;

    /** reserve(): the budget is spent and the session has been burned. */
    public const BURNED = 0;

    /**
     * KEYS: session, counter. ARGV: expected session, ttl, max. Returns the slot taken (1..max);
     * past the budget the session is burned and 0 is returned; -1 when the session is stale.
     */
    private const RESERVE = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return -1 end
        local n = redis.call('INCR', KEYS[2])
        if n == 1 then redis.call('EXPIRE', KEYS[2], ARGV[2]) end
        if n > tonumber(ARGV[3]) then
            redis.call('DEL', KEYS[1], KEYS[2])
            return 0
        end
        return n
        LUA;

    /**
     * KEYS: session, counter. ARGV: expected session, slot, max. Burns the session only for a
     * wrong guess in the last slot, and only while the session is the one that was guessed at.
     */
    private const RECORD_FAILURE = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        if tonumber(ARGV[2]) >= tonumber(ARGV[3]) then
            redis.call('DEL', KEYS[1], KEYS[2])
            return 1
        end
        return 0
        LUA;

    /** KEYS: session, counter. ARGV: expected session. Hands a slot back. */
    private const RELEASE = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        if tonumber(redis.call('GET', KEYS[2]) or '0') > 0 then
            redis.call('DECR', KEYS[2])
            return 1
        end
        return 0
        LUA;

    /** KEYS: session, counters... ARGV: validated session. Returns 1 when claimed. */
    private const CONSUME = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        redis.call('DEL', unpack(KEYS))
        return 1
        LUA;

    /** The counter of one issued session: a new OTP never shares it. */
    public static function key(string $sessionKey, string $session, string $kind = self::KIND_OTP): string
    {
        return "{$sessionKey}:attempts:{$kind}:".hash('sha256', $session);
    }

    /**
     * Take one guess from the session's budget, before comparing anything. Returns the slot
     * (1..MAX_FAILURES); BURNED means the budget is spent and the session was burned, STALE
     * that $session is no longer the stored session. Refuse without comparing unless > 0.
     */
    public static function reserve(
        RedisRepository $redis,
        string $sessionKey,
        string $session,
        string $kind = self::KIND_OTP,
    ): int {
        return (int) $redis->evalRedis(
            self::RESERVE,
            [$sessionKey, self::key($sessionKey, $session, $kind)],
            [$session, self::TTL, self::MAX_FAILURES],
        );
    }

    /**
     * The guess in $slot turned out wrong. Returns true when it held the last slot, in which
     * case the session has been deleted in the same step.
     */
    public static function recordFailure(
        RedisRepository $redis,
        string $sessionKey,
        string $session,
        int $slot,
        string $kind = self::KIND_OTP,
    ): bool {
        return (int) $redis->evalRedis(
            self::RECORD_FAILURE,
            [$sessionKey, self::key($sessionKey, $session, $kind)],
            [$session, $slot, self::MAX_FAILURES],
        ) === 1;
    }

    /** Hand a reserved slot back: the guess in it was right. */
    public static function release(
        RedisRepository $redis,
        string $sessionKey,
        string $session,
        string $kind = self::KIND_OTP,
    ): void {
        $redis->evalRedis(self::RELEASE, [$sessionKey, self::key($sessionKey, $session, $kind)], [$session]);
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
            [
                $sessionKey,
                self::key($sessionKey, $validatedSession, self::KIND_OTP),
                self::key($sessionKey, $validatedSession, self::KIND_PIN),
            ],
            [$validatedSession],
        ) === 1;
    }
}
