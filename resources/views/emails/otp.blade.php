<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>Your Orata Verification Code</title>
    <!--[if !mso]><!-->
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
    <!--<![endif]-->
    <style>
        @media only screen and (max-width: 600px) {
            .outer { padding: 24px 16px 32px !important; }
            .gap { height: 16px !important; }
            .hero-side { display: none !important; }
            .hero-mobile { display: table-row !important; }
            .hero-text { padding: 0 16px 32px !important; }
            .code-card { padding: 24px 16px !important; }
            .otp-digit { width: 44px !important; height: 56px !important; line-height: 56px !important; font-size: 24px !important; }
        }
        @media only screen and (max-width: 374px) {
            .otp-digit { width: 40px !important; margin: 0 2px !important; }
        }
    </style>
</head>
<body style="margin: 0; padding: 0; background-color: #F7F8FC; font-family: 'Poppins', Arial, sans-serif; -webkit-text-size-adjust: 100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #F7F8FC;">
    <tr>
        <td class="outer" align="center" style="padding: 24px 24px 32px;">
            <!--[if mso]><table role="presentation" width="592" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 592px;">
                <tr>
                    <td align="center">
                        <img src="cid:orata-logo" width="104" height="40" alt="Orata" style="display: block; border: 0; color: #2D9CDB; font-size: 24px; font-weight: 600;">
                    </td>
                </tr>
                <tr><td class="gap" height="20" style="font-size: 0; line-height: 0;">&nbsp;</td></tr>
                <tr>
                    <td>
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#CAE6FF" style="background-color: #CAE6FF; border-radius: 32px;">
                            <tr class="hero-mobile" style="display: none; mso-hide: all;">
                                <td colspan="3" style="font-size: 0; line-height: 0;">
                                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                        <tr>
                                            <td align="left"><img src="cid:orata-hero-left-mobile" width="90" height="80" alt="" style="display: block; border: 0;"></td>
                                            <td align="right"><img src="cid:orata-hero-right-mobile" width="90" height="80" alt="" style="display: block; border: 0; margin-left: auto;"></td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                            <tr>
                                <td class="hero-side" width="160" valign="top" style="width: 160px; font-size: 0; line-height: 0;">
                                    <img src="cid:orata-hero-left" width="160" height="152" alt="" style="display: block; border: 0;">
                                </td>
                                <td class="hero-text" align="center" valign="middle" style="color: #004B6F; text-align: center;">
                                    <p style="margin: 0 0 8px; font-size: 14px; line-height: 20px; font-weight: 600;">Your money. Your rules.</p>
                                    <h1 style="margin: 0; font-size: 36px; line-height: 44px; font-weight: 600;">Hey there 👋</h1>
                                </td>
                                <td class="hero-side" width="160" valign="top" style="width: 160px; font-size: 0; line-height: 0;">
                                    <img src="cid:orata-hero-right" width="160" height="152" alt="" style="display: block; border: 0;">
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                <tr><td class="gap" height="20" style="font-size: 0; line-height: 0;">&nbsp;</td></tr>
                <tr>
                    <td class="code-card" align="center" bgcolor="#FFFFFF" style="background-color: #FFFFFF; border: 1px solid #10212E; border-radius: 32px; padding: 32px 40px; text-align: center;">
                        <p style="margin: 0 0 24px; color: #41474D; font-size: 16px; line-height: 24px;">Here’s your <strong style="font-weight: 600;">Orata</strong> verification code. Enter this code in the app to continue. It’s valid for <strong style="font-weight: 600;">5 minutes</strong> only:</p>
                        {{-- No whitespace between the digits, so selecting the code copies it as one number. --}}
                        <div style="font-size: 0; line-height: 0;">@foreach (str_split($otp) as $digit)<span class="otp-digit" style="display: inline-block; width: 56px; height: 68px; margin: 0 4px; border-radius: 12px; background-color: #CAE6FF; color: #004B6F; font-size: 28px; font-weight: 500; line-height: 68px; text-align: center;">{{ $digit }}</span>@endforeach</div>
                    </td>
                </tr>
                <tr><td class="gap" height="20" style="font-size: 0; line-height: 0;">&nbsp;</td></tr>
                <tr>
                    <td align="center" style="color: #41474D; font-size: 14px; line-height: 20px; text-align: center;">
                        If you didn’t request this, feel free to ignore this email. We’ve got your back.
                    </td>
                </tr>
                <tr><td class="gap" height="20" style="font-size: 0; line-height: 0;">&nbsp;</td></tr>
                <tr>
                    <td align="center" style="color: #41474D; font-size: 12px; line-height: 16px; text-align: center;">
                        &copy; {{ now()->year }} Orata. All rights reserved.
                    </td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
