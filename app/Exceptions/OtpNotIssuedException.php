<?php

namespace App\Exceptions;

/**
 * The OTP session exists but no OTP has been sent for it yet.
 */
class OtpNotIssuedException extends AuthException
{
    //
}
