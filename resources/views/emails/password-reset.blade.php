<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Reset Your {{ \Modules\Shared\Services\PlatformBrand::name() }} Password</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #fafafa; color: #1b212d; padding: 32px 16px;">
  <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #ebecee; border-radius: 14px; overflow: hidden;">
    <div style="background: #0F6A37; color: #ffffff; padding: 24px 28px;">
      <div style="font-size: 18px; font-weight: 700;">{{ \Modules\Shared\Services\PlatformBrand::name() }}</div>
      <div style="font-size: 12px; color: #DCEEE3; margin-top: 4px;">Password Reset Request</div>
    </div>
    <div style="padding: 28px;">
      <p style="margin: 0 0 12px; font-size: 14px;">Hello {{ $user->name }},</p>
      <p style="margin: 0 0 18px; font-size: 14px; line-height: 1.6; color: #4b5563;">
        We received a request to reset the password for your {{ \Modules\Shared\Services\PlatformBrand::name() }} account. Enter the 6-digit code below in the app, or tap the button to set a new password.
      </p>
      <div style="margin: 20px 0; padding: 16px; background: #f4f7f5; border: 1px solid #dceee3; border-radius: 10px; text-align: center;">
        <div style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.08em; color: #52635a;">Reset Code</div>
        <div style="margin-top: 6px; font-family: monospace; font-size: 28px; font-weight: 700; letter-spacing: 0.18em; color: #0F6A37;">
          {{ $code }}
        </div>
      </div>
      <div style="margin: 24px 0;">
        <a href="{{ $resetUrl }}" style="display: inline-block; background: #0F6A37; color: #ffffff; font-weight: 700; font-size: 14px; text-decoration: none; padding: 12px 22px; border-radius: 8px;">
          Reset Password
        </a>
      </div>
      <p style="margin: 0; font-size: 12px; color: #787d86;">
        This code and link expire in 60 minutes. If you did not request a password reset, you can safely ignore this email.
      </p>
    </div>
  </div>
</body>
</html>
