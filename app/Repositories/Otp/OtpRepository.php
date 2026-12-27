<?php

namespace App\Repositories\Otp;

use LaravelEasyRepository\Repository;

interface OtpRepository extends Repository
{
    /**
     * Send OTP to the user using email
     *
     * @param  array<string, string>  $inlineImages  PNG file paths keyed by the content id the HTML refers to as `cid:`
     * @return void
     */
    public function sendEmail(
        string $email,
        string $subject,
        string $content,
        array $inlineImages = [],
    );
}
