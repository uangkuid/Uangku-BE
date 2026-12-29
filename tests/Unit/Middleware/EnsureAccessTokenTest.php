<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\EnsureAccessToken;
use App\Models\User;
use App\Services\UserSession\UserSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PHPOpenSourceSaver\JWTAuth\Factory;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class EnsureAccessTokenTest extends TestCase
{
    private const CURRENT_VERSION = 3;

    public function test_a_token_at_the_current_version_reaches_the_route(): void
    {
        $this->authenticateWithVersion(self::CURRENT_VERSION);
        $routeResponse = new Response('route response');

        $response = $this->middleware()->handle(Request::create('/'), fn () => $routeResponse);

        $this->assertSame($routeResponse, $response);
    }

    public static function invalidVersions(): array
    {
        return [
            'previous version' => [2],
            'future version' => [4],
            'missing claim' => [null],
            'numeric string' => ['3'],
            'float' => [3.0],
        ];
    }

    #[DataProvider('invalidVersions')]
    public function test_an_access_token_requires_the_current_integer_version(mixed $version): void
    {
        $this->authenticateWithVersion($version);

        $response = $this->middleware()->handle(
            Request::create('/'),
            fn () => $this->fail('An access token with an invalid version reached the route.'),
        );

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertJsonStringEqualsJsonString(
            '{"status":401,"message":"Unauthenticated.","data":null}',
            $response->getContent(),
        );
    }

    /** The session is active: these tests are about the version alone. */
    private function middleware(): EnsureAccessToken
    {
        $sessions = $this->createStub(UserSessionService::class);
        $sessions->method('useSession')->willReturn(true);

        return new EnsureAccessToken($sessions);
    }

    private function authenticateWithVersion(mixed $version): void
    {
        $claims = ['sub' => 'user-id', 'typ' => 'access', 'sid' => 'session-id'];
        if ($version !== null) {
            $claims['tv'] = $version;
        }

        $payload = $this->app->make(Factory::class)->customClaims($claims)->make();
        $user = new User;
        $user->token_version = self::CURRENT_VERSION;

        $guard = $this->createStub(JWTGuard::class);
        $guard->method('payload')->willReturn($payload);
        $guard->method('user')->willReturn($user);

        Auth::shouldReceive('guard')->with('api')->andReturn($guard);
    }
}
