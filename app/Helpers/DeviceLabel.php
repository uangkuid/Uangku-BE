<?php

namespace App\Helpers;

/**
 * What a user calls the device behind a User-Agent, e.g. "Chrome on Windows". Only this label is
 * stored: never the User-Agent itself. It is a hint for the user, not an identity, and browsers
 * that claim to be another one (Brave as Chrome, iPad Safari as macOS) are taken at their word.
 */
class DeviceLabel
{
    public const PHONE = 'phone';

    public const TABLET = 'tablet';

    public const COMPUTER = 'computer';

    /** Order matters: most browsers also name the ones they are built on. */
    private const BROWSERS = [
        'Edge' => '#\b(?:Edg|EdgA|EdgiOS|Edge)/#',
        'Opera' => '#\b(?:OPR|OPT)/#',
        'Samsung Internet' => '#\bSamsungBrowser/#',
        'Firefox' => '#\b(?:Firefox|FxiOS)/#',
        'Chrome' => '#\b(?:Chrome|CriOS)/#',
        'Safari' => '#\bVersion/[\d.]+.*\bSafari/#',
    ];

    /**
     * Both are null for a client that names neither a browser nor a system.
     *
     * @return array{name: string|null, type: string|null}
     */
    public static function from(?string $userAgent): array
    {
        $userAgent = (string) $userAgent;

        [$system, $type] = match (true) {
            str_contains($userAgent, 'iPhone') => ['iPhone', self::PHONE],
            str_contains($userAgent, 'iPad') => ['iPad', self::TABLET],
            str_contains($userAgent, 'Android') => ['Android', str_contains($userAgent, 'Mobile') ? self::PHONE : self::TABLET],
            str_contains($userAgent, 'Windows') => ['Windows', self::COMPUTER],
            str_contains($userAgent, 'CrOS') => ['ChromeOS', self::COMPUTER],
            str_contains($userAgent, 'Mac OS X'), str_contains($userAgent, 'Macintosh') => ['macOS', self::COMPUTER],
            str_contains($userAgent, 'Linux') => ['Linux', self::COMPUTER],
            default => [null, null],
        };

        $browser = null;
        foreach (self::BROWSERS as $name => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                $browser = $name;
                break;
            }
        }

        $label = implode(' on ', array_filter([$browser, $system]));

        return ['name' => $label === '' ? null : $label, 'type' => $type];
    }
}
