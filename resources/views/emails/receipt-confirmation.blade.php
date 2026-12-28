@php
  use Modules\Shared\Services\Money;
  $biz = $receipt->business;
  $brandColor = $biz?->brand_color ?: '#1B212D';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Payment Receipt {{ $receipt->receipt_number }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #fafafa; color: #1b212d; padding: 28px 16px;">
  <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #ebecee; border-radius: 14px; overflow: hidden;">
    <div style="background: {{ $brandColor }}; color: #ffffff; padding: 22px 26px;">
      <div style="font-size: 16px; font-weight: 700;">{{ $biz?->name ?? \Modules\Shared\Services\PlatformBrand::name() }}</div>
      <div style="font-size: 12px; color: #d1d5db; margin-top: 4px;">
        OFFICIAL PAYMENT RECEIPT · {{ $receipt->receipt_number }}
      </div>
    </div>

    <div style="padding: 26px; font-size: 14px; line-height: 1.6; color: #1b212d;">
      <div style="background: #f1fbef; border: 1px solid #cdefd2; border-radius: 10px; padding: 14px 16px; margin-bottom: 18px;">
        <div style="font-size: 11px; font-weight: 700; color: #1e7e45; text-transform: uppercase;">Verified Payment Received</div>
        <div style="font-size: 20px; font-weight: 800; color: #1b212d; margin-top: 2px;">
          {{ Money::formatNaira($receipt->amount_paid_kobo) }}
        </div>
        <div style="font-size: 12px; color: #4b5563; margin-top: 4px;">
          Invoice: <strong>{{ $receipt->invoice?->invoice_number }}</strong> ·
          Outstanding Balance: <strong>{{ Money::formatNaira($receipt->outstanding_balance_kobo) }}</strong>
        </div>
      </div>

      {!! $safeHtmlBody !!}

      <div style="margin-top: 22px;">
        <a href="{{ $receiptUrl }}" style="display: inline-block; background: #c8ee44; color: #1b212d; text-decoration: none; font-weight: 700; font-size: 13px; padding: 10px 18px; border-radius: 8px;">
          View Official Receipt Online
        </a>
      </div>
    </div>
  </div>
</body>
</html>
