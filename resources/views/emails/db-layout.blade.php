<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{{ $emailSubject }}</title>
</head>
<body style="margin:0;padding:24px;background-color:#F4F5F7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#101828;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #EAECF0;border-radius:14px;overflow:hidden;">
    <tr>
      <td style="padding:20px 28px;background:#1B212D;color:#ffffff;">
        <span style="font-size:16px;font-weight:700;letter-spacing:-0.01em;">{{ $brandName }}</span>
      </td>
    </tr>
    <tr>
      <td style="padding:28px;font-size:14px;line-height:1.6;color:#344054;">
        {!! $renderedBodyHtml !!}
      </td>
    </tr>
    <tr>
      <td style="padding:16px 28px;background:#F9FAFB;border-top:1px solid #EAECF0;font-size:12px;color:#667085;">
        Sent via {{ $platformBrandName ?? \Modules\Shared\Services\PlatformBrand::name() }}.
      </td>
    </tr>
  </table>
</body>
</html>
