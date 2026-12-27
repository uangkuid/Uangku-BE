<?php

namespace App\Repositories\Otp;

use App\Models\Otp;
use LaravelEasyRepository\Implementations\Eloquent;
use Resend\Laravel\Facades\Resend;

class OtpRepositoryImplement extends Eloquent implements OtpRepository
{
    /**
     * Send OTP to the user using email
     *
     * @param  array<string, string>  $inlineImages
     * @return void
     */
    public function sendEmail(string $email, string $subject, string $content, array $inlineImages = [])
    {
        $senderName = env('MAIL_FROM_NAME') ?? 'Orata';
        $senderEmail = env('MAIL_FROM_ADDRESS') ?? 'oratakashi.com';

        $attachments = [];
        foreach ($inlineImages as $contentId => $path) {
            $attachments[] = [
                'filename' => basename($path),
                'content' => base64_encode(file_get_contents($path)),
                'content_id' => $contentId,
            ];
        }

        Resend::emails()->send([
            'from' => "{$senderName} <{$senderEmail}>",
            'to' => [$email],
            'subject' => $subject,
            'html' => $content,
            ...($attachments ? ['attachments' => $attachments] : []),
        ]);
    }
}
