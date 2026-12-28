<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>{{ $invoice->invoice_number }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #fafafa; color: #1b212d; padding: 28px 16px;">
  <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #ebecee; border-radius: 14px; overflow: hidden;">
    <div style="background: {{ $invoice->business?->brand_color ?: '#1b212d' }}; color: #ffffff; padding: 22px 26px;">
      <div style="font-size: 16px; font-weight: 700;">{{ $invoice->business?->name ?? \Modules\Shared\Services\PlatformBrand::name() }}</div>
      <div style="font-size: 12px; color: #d1d5db; margin-top: 4px;">{{ strtoupper($invoice->document_type ?? 'invoice') }} · {{ $invoice->invoice_number }}</div>
    </div>
    <div style="padding: 26px; font-size: 14px; line-height: 1.6; color: #1b212d;">
      {!! $safeHtmlBody !!}
    </div>
  </div>
</body>
</html>
