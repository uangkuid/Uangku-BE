<?php

namespace Tests\Unit\Helpers;

use App\Exceptions\ConfigurationException;
use App\Helpers\WebAuthCookie;
use App\Providers\AppServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebAuthCookieConfigTest extends TestCase
{
    public function test_boot_fails_when_a_host_prefixed_cookie_is_not_secure(): void
    {
        config([
            'auth_web.cookie.name' => '__Host-uangku_rt',
            'auth_web.cookie.secure' => false,
        ]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('__Host- prefix, which requires AUTH_WEB_COOKIE_SECURE=true');

        (new AppServiceProvider($this->app))->boot();
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configuration_is_rejected(array $config): void
    {
        config($config);

        $this->expectException(ConfigurationException::class);

        WebAuthCookie::assertValidConfig();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidConfigurations(): array
    {
        $host = ['auth_web.cookie.name' => '__Host-uangku_rt', 'auth_web.cookie.secure' => true];

        return [
            '__Host- without Secure' => [['auth_web.cookie.secure' => false] + $host],
            '__Host- in another case' => [['auth_web.cookie.name' => '__host-rt', 'auth_web.cookie.secure' => false]],
            '__Host- with a narrower path' => [['auth_web.cookie.path' => '/api'] + $host],
            '__Host- with a domain' => [['auth_web.cookie.domain' => 'uangku.id'] + $host],
            '__Secure- without Secure' => [['auth_web.cookie.name' => '__Secure-rt', 'auth_web.cookie.secure' => false]],
            'empty name' => [['auth_web.cookie.name' => '']],
            'name PHP would rewrite' => [['auth_web.cookie.name' => 'uangku.rt']],
            'wildcard origin' => [['auth_web.allowed_origins' => ['*']]],
            'wildcard subdomain' => [['auth_web.allowed_origins' => ['https://*.uangku.id']]],
            'null origin' => [['auth_web.allowed_origins' => ['null']]],
            'origin without scheme' => [['auth_web.allowed_origins' => ['app.uangku.id']]],
            'origin with a path' => [['auth_web.allowed_origins' => ['https://app.uangku.id/login']]],
        ];
    }

    #[DataProvider('validConfigurations')]
    public function test_valid_configuration_is_accepted(string $name, bool $secure): void
    {
        config([
            'auth_web.cookie.name' => $name,
            'auth_web.cookie.secure' => $secure,
            'auth_web.allowed_origins' => ['https://app.uangku.id', 'http://localhost:5173', 'http://[::1]:5173'],
        ]);

        WebAuthCookie::assertValidConfig();

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function validConfigurations(): array
    {
        return [
            'production' => ['__Host-uangku_rt', true],
            'local http development' => ['uangku_rt', false],
        ];
    }

    public function test_environment_values_are_parsed_safely(): void
    {
        $config = $this->loadConfig([
            'AUTH_WEB_COOKIE_SECURE' => '',
            'AUTH_WEB_ALLOWED_ORIGINS' => ' https://App.Uangku.id/ ,, http://localhost:5173',
        ]);

        $this->assertTrue($config['cookie']['secure'], 'A blank value must not disable Secure');
        $this->assertSame(['https://app.uangku.id', 'http://localhost:5173'], $config['allowed_origins']);

        $this->assertFalse($this->loadConfig(['AUTH_WEB_COOKIE_SECURE' => 'false'])['cookie']['secure']);
    }

    /**
     * Evaluate config/auth_web.php with the given environment variables.
     *
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function loadConfig(array $env): array
    {
        $original = [$_ENV, $_SERVER];

        try {
            foreach ($env as $key => $value) {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }

            return require base_path('config/auth_web.php');
        } finally {
            [$_ENV, $_SERVER] = $original;
        }
    }
}
