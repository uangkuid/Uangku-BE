<?php

namespace Tests\Unit\Helpers;

use App\Helpers\DeviceLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DeviceLabelTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: ?string, 2: ?string}> */
    public static function userAgents(): array
    {
        $webkit = 'AppleWebKit/537.36 (KHTML, like Gecko)';

        return [
            'Chrome on Windows' => ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$webkit} Chrome/140.0.0.0 Safari/537.36", 'Chrome on Windows', 'computer'],
            'Edge also names Chrome' => ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$webkit} Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0", 'Edge on Windows', 'computer'],
            'Opera also names Chrome' => ["Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) {$webkit} Chrome/140.0.0.0 Safari/537.36 OPR/120.0.0.0", 'Opera on macOS', 'computer'],
            'Firefox on Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:142.0) Gecko/20100101 Firefox/142.0', 'Firefox on Linux', 'computer'],
            'Safari on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15', 'Safari on macOS', 'computer'],
            'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1', 'Safari on iPhone', 'phone'],
            'Chrome on iPad' => ['Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome on iPad', 'tablet'],
            'Android phone' => ["Mozilla/5.0 (Linux; Android 10; K) {$webkit} Chrome/140.0.0.0 Mobile Safari/537.36", 'Chrome on Android', 'phone'],
            'Android tablet' => ["Mozilla/5.0 (Linux; Android 10; K) {$webkit} Chrome/140.0.0.0 Safari/537.36", 'Chrome on Android', 'tablet'],
            'Samsung Internet' => ["Mozilla/5.0 (Linux; Android 10; K) {$webkit} SamsungBrowser/28.0 Chrome/130.0.0.0 Mobile Safari/537.36", 'Samsung Internet on Android', 'phone'],
            'ChromeOS' => ["Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) {$webkit} Chrome/140.0.0.0 Safari/537.36", 'Chrome on ChromeOS', 'computer'],
            'not a browser' => ['okhttp/4.12.0', null, null],
            'empty' => ['', null, null],
            'missing' => [null, null, null],
        ];
    }

    #[DataProvider('userAgents')]
    public function test_names_the_device_from_its_user_agent(?string $userAgent, ?string $name, ?string $type): void
    {
        $this->assertSame(['name' => $name, 'type' => $type], DeviceLabel::from($userAgent));
    }
}
