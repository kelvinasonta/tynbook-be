<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Workspace Invitation</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #fafafa; color: #1b212d; padding: 32px 16px;">
  <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #ebecee; border-radius: 14px; overflow: hidden;">
    <div style="background: #1b212d; color: #ffffff; padding: 24px 28px;">
      <div style="font-size: 18px; font-weight: 700;">{{ $orgName }}</div>
      <div style="font-size: 12px; color: #b3b9c4; margin-top: 4px;">{{ \Modules\Shared\Services\PlatformBrand::name() }} Workspace Invitation</div>
    </div>
    <div style="padding: 28px;">
      <p style="margin: 0 0 12px; font-size: 14px;">Hello {{ $invitation->name }},</p>
      <p style="margin: 0 0 18px; font-size: 14px; line-height: 1.6; color: #4b5563;">
        <strong>{{ $inviterName }}</strong> has invited you to join <strong>{{ $orgName }}</strong> on {{ \Modules\Shared\Services\PlatformBrand::name() }} with the
        <strong style="text-transform: capitalize;">{{ $invitation->role }}</strong> role.
      </p>
      <div style="margin: 24px 0;">
        <a href="{{ $acceptUrl }}" style="display: inline-block; background: #c8ee44; color: #1b212d; font-weight: 700; font-size: 14px; text-decoration: none; padding: 12px 22px; border-radius: 8px;">
          Accept Invitation &amp; Join Workspace
        </a>
      </div>
      <p style="margin: 0; font-size: 12px; color: #787d86;">
        This invitation expires on {{ $invitation->expires_at->format('d M Y') }}. If you did not expect this email, you can safely ignore it.
      </p>
    </div>
  </div>
</body>
</html>
