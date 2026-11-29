<?php

namespace Tests\Unit\Helpers;

use App\Helpers\WebAuthCookie;
use DebugBar\Bridge\Symfony\SymfonyRequestCollector;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class WebAuthCookieTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth_web.cookie.name' => '__Host-uangku_rt',
            'auth_web.cookie.secure' => true,
            'auth_web.allowed_origins' => ['https://app.uangku.id'],
            'jwt.refresh_token_ttl_days' => 7,
            // Must not leak into the cookie.
            'session.domain' => '.uangku.id',
        ]);
    }

    public function test_cookie_carries_the_token_with_strict_attributes(): void
    {
        $cookie = WebAuthCookie::make('header.payload.signature');

        $this->assertSame('__Host-uangku_rt', $cookie->getName());
        $this->assertSame('header.payload.signature', $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertEqualsWithDelta(7 * 86400, $cookie->getMaxAge(), 5);
        $this->assertStringContainsString('__Host-uangku_rt=header.payload.signature;', (string) $cookie);
    }

    public function test_secure_follows_the_config(): void
    {
        config(['auth_web.cookie.name' => 'uangku_rt', 'auth_web.cookie.secure' => false]);

        $this->assertFalse(WebAuthCookie::make('token')->isSecure());
        $this->assertFalse(WebAuthCookie::forget()->isSecure());
    }

    public function test_forgetting_uses_the_same_attributes_and_expires_at_once(): void
    {
        $set = WebAuthCookie::make('token');
        $forget = WebAuthCookie::forget();

        $this->assertSame(0, $forget->getMaxAge());
        $this->assertNull($forget->getValue());

        foreach (['getName', 'getPath', 'getDomain', 'isSecure', 'isHttpOnly', 'getSameSite'] as $getter) {
            $this->assertSame($set->{$getter}(), $forget->{$getter}(), $getter);
        }
    }

    public function test_only_a_non_empty_string_is_read_from_the_cookie(): void
    {
        $read = fn (array $cookies) => WebAuthCookie::read(Request::create('/', 'POST', cookies: $cookies));

        $this->assertSame('token', $read(['__Host-uangku_rt' => 'token']));
        $this->assertNull($read([]));
        $this->assertNull($read(['__Host-uangku_rt' => '']));
        $this->assertNull($read(['__Host-uangku_rt' => ['token']]));
        $this->assertNull($read(['another_cookie' => 'token']));
    }

    public function test_web_mode_is_selected_by_the_client_header_only(): void
    {
        $this->assertTrue(WebAuthCookie::isWebClient($this->requestWith(['X-Client-Type' => 'web'])));
        $this->assertTrue(WebAuthCookie::isWebClient($this->requestWith(['X-Client-Type' => 'Web'])));
        $this->assertFalse(WebAuthCookie::isWebClient($this->requestWith(['X-Client-Type' => 'mobile'])));
        $this->assertFalse(WebAuthCookie::isWebClient($this->requestWith([])));
    }

    public function test_origin_must_match_the_allowlist_exactly(): void
    {
        $allowed = fn (array $headers) => WebAuthCookie::isAllowedOrigin($this->requestWith($headers));

        $this->assertTrue($allowed(['Origin' => 'https://app.uangku.id']));
        $this->assertFalse($allowed([]));

        foreach ([
            'null',
            'http://app.uangku.id',
            'https://app.uangku.id:8443',
            'https://app.uangku.id.evil.example',
            'https://evil.uangku.id',
        ] as $origin) {
            $this->assertFalse($allowed(['Origin' => $origin]), $origin);
        }
    }

    /**
     * The debugbar (development only) stores every request on disk. The cookie
     * holds a plaintext refresh token, so config/debugbar.php must mask it.
     */
    public function test_debugbar_masks_cookies(): void
    {
        $token = 'eyJhbGciOiJIUzI1NiJ9.plaintext-refresh-token-payload.signature';
        $request = Request::create('/api/auth/refresh-token', 'POST', cookies: ['uangku_rt' => $token], server: [
            'HTTP_COOKIE' => "uangku_rt={$token}",
        ]);

        // The parent of the Laravel collector, which skips HTTP data when
        // running on the console.
        $collector = new SymfonyRequestCollector($request, response('')->withCookie(WebAuthCookie::make($token)));
        $collector->addMaskedKeys(config('debugbar.options.symfony_request.masked', []));

        $this->assertStringNotContainsString('plaintext-refresh-token', json_encode($collector->collect()));
    }

    /**
     * The debugbar shortens the Authorization header it lists, but PHP keeps a
     * second, untouched copy in the server variables.
     */
    public function test_debugbar_masks_the_authorization_header(): void
    {
        $bearer = 'Bearer eyJhbGciOiJIUzI1NiJ9.plaintext-access-token-payload.signature';
        $request = Request::create('/api/user', server: [
            'HTTP_AUTHORIZATION' => $bearer,
            // What Apache-style rewrites rename it to.
            'REDIRECT_HTTP_AUTHORIZATION' => $bearer,
        ]);

        $collector = new SymfonyRequestCollector($request, response(''));
        $collector->addMaskedKeys(config('debugbar.options.symfony_request.masked', []));

        $this->assertStringNotContainsString('plaintext-access-token', json_encode($collector->collect()));
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function requestWith(array $headers): Request
    {
        $request = Request::create('/', 'POST');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
