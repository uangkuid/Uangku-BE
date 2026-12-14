<?php

namespace App\Helpers;

/**
 * Time-based join codes of a family invitation (docs/encryption.md §9.3), like an authenticator
 * app's: the inviting client shows a QR that changes every STEP seconds and an 8-character code
 * that changes with it. Both come from the same seed, which the inviting client derives and hands
 * to the server; the server checks codes and never learns what the QR carries beyond them.
 *
 * code(step) = Crockford base32 of 5 bytes of HMAC-SHA256(seed, step as 8-byte big-endian),
 * taken at offset (last byte & 0x0f), the RFC 4226 dynamic truncation applied to 40 bits.
 */
final class InviteTotp
{
    public const STEP = 30;

    /** Steps accepted either side of the current one: a code is good for 60 to 90 seconds. */
    public const SKEW = 1;

    public const CODE_LENGTH = 8;

    /** HKDF `info` of the TOTP seed, from the inviting client's invite_secret (salt: none). */
    public const INFO_TOTP = 'uangku-invite-totp-v1';

    /** HKDF `info` of the key that seals the invitation preview (salt: none). */
    public const INFO_PREVIEW = 'uangku-invite-preview-v1';

    /** Prefix of the AAD of the sealed preview and the sealed secret: `uangku-invite-v1|<part>|<invitation id>`. */
    public const AAD_PREFIX = 'uangku-invite-v1';

    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function seed(string $inviteSecret): string
    {
        return EncryptionHelper::hkdf($inviteSecret, self::INFO_TOTP);
    }

    public static function previewKey(string $inviteSecret): string
    {
        return EncryptionHelper::hkdf($inviteSecret, self::INFO_PREVIEW);
    }

    /**
     * @param  'preview'|'secret'  $part
     */
    public static function aad(string $part, string $invitationId): string
    {
        return implode('|', [self::AAD_PREFIX, $part, $invitationId]);
    }

    public static function step(int $timestamp): int
    {
        return intdiv($timestamp, self::STEP);
    }

    public static function code(string $seed, int $step): string
    {
        $mac = hash_hmac('sha256', pack('J', $step), $seed, true);
        $offset = ord($mac[31]) & 0x0F;

        $value = 0;
        foreach (str_split(substr($mac, $offset, 5)) as $byte) {
            $value = ($value << 8) | ord($byte);
        }

        $code = '';
        for ($i = self::CODE_LENGTH - 1; $i >= 0; $i--) {
            $code .= self::ALPHABET[($value >> ($i * 5)) & 0x1F];
        }

        return $code;
    }

    /**
     * A typed code as the server compares it: upper case, without spaces or dashes, with the
     * Crockford look-alikes (I, L → 1; O → 0) folded. Null when it cannot be a code at all.
     */
    public static function normalize(mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }

        $code = strtr(strtoupper(preg_replace('/[\s-]+/', '', $input) ?? ''), ['I' => '1', 'L' => '1', 'O' => '0']);

        return preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/D', $code) === 1 ? $code : null;
    }

    /** Whether $code is the seed's code for a step within SKEW of $timestamp's. */
    public static function verify(string $seed, string $code, int $timestamp): bool
    {
        $current = self::step($timestamp);
        $matched = false;

        // Every candidate is compared, so the time taken does not tell which step matched.
        for ($step = $current - self::SKEW; $step <= $current + self::SKEW; $step++) {
            $matched = hash_equals(self::code($seed, $step), $code) || $matched;
        }

        return $matched;
    }
}
