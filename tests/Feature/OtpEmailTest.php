<?php

namespace Tests\Feature;

use App\Repositories\Otp\OtpRepository;
use App\Repositories\Redis\RedisRepository;
use App\Services\Otp\OtpService;
use Tests\TestCase;

class OtpEmailTest extends TestCase
{
    public function test_otp_email_embeds_every_image_it_references_and_shows_the_code(): void
    {
        $this->withoutDefer();

        $session = [];
        $redis = $this->mock(RedisRepository::class);
        $redis->shouldReceive('getRedis')->andReturn('{}');
        $redis->shouldReceive('deleteRedis');
        $redis->shouldReceive('storeRedis')->andReturnUsing(function (string $key, string $value) use (&$session): void {
            $session = json_decode($value, true);
        });

        $mail = [];
        $this->mock(OtpRepository::class)->shouldReceive('sendEmail')->once()->andReturnUsing(
            function (string $email, string $subject, string $content, array $inlineImages) use (&$mail): void {
                $mail = ['content' => $content, 'images' => $inlineImages];
            }
        );

        app(OtpService::class)->sendRegister('someone@example.com');

        preg_match_all('/src="cid:([^"]+)"/', $mail['content'], $matches);
        $this->assertEqualsCanonicalizing($matches[1], array_keys($mail['images']));
        foreach ($mail['images'] as $path) {
            $this->assertFileExists($path);
        }
        $this->assertStringContainsString($session['otp'], strip_tags($mail['content']));
    }
}
