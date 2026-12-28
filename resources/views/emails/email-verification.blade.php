<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Verify Your {{ \Modules\Shared\Services\PlatformBrand::name() }} Email</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #fafafa; color: #1b212d; padding: 32px 16px;">
  <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #ebecee; border-radius: 14px; overflow: hidden;">
    <div style="background: #0F6A37; color: #ffffff; padding: 24px 28px;">
      <div style="font-size: 18px; font-weight: 700;">{{ \Modules\Shared\Services\PlatformBrand::name() }}</div>
      <div style="font-size: 12px; color: #DCEEE3; margin-top: 4px;">Email Verification</div>
    </div>
    <div style="padding: 28px;">
      <p style="margin: 0 0 12px; font-size: 14px;">Hello {{ $user->name }},</p>
      <p style="margin: 0 0 18px; font-size: 14px; line-height: 1.6; color: #4b5563;">
        Confirm your email address to keep your {{ \Modules\Shared\Services\PlatformBrand::name() }} workspace secure. Enter the 6-digit code in the app or tap the button below.
      </p>
      <div style="margin: 20px 0; padding: 16px; background: #f4f7f5; border: 1px solid #dceee3; border-radius: 10px; text-align: center;">
        <div style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.08em; color: #52635a;">Verification Code</div>
        <div style="margin-top: 6px; font-family: monospace; font-size: 28px; font-weight: 700; letter-spacing: 0.18em; color: #0F6A37;">
          {{ $code }}
        </div>
      </div>
      <div style="margin: 24px 0;">
        <a href="{{ $verifyUrl }}" style="display: inline-block; background: #F5C443; color: #111827; font-weight: 700; font-size: 14px; text-decoration: none; padding: 12px 22px; border-radius: 8px;">
          Verify Email Address
        </a>
      </div>
      <p style="margin: 0; font-size: 12px; color: #787d86;">
        The verification code expires in 30 minutes. If you did not create this account, you can safely ignore this message.
      </p>
    </div>
  </div>
</body>
</html>
