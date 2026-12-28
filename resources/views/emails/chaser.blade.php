<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Payment Reminder — {{ $invoice->invoice_number }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: #0f172a; background-color: #f8fafc; margin: 0; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 28px;">
        <div style="font-size: 16px; font-weight: 700; color: #047857; margin-bottom: 16px;">
            {{ $invoice->business?->name ?? \Modules\Shared\Services\PlatformBrand::name() }}
        </div>

        <p style="font-size: 14px; line-height: 1.6; color: #334155; margin: 0 0 20px;">
            {{ $messageBody }}
        </p>

        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px; margin-bottom: 20px; font-size: 13px;">
            <div><strong>Invoice:</strong> {{ $invoice->invoice_number }}</div>
            <div><strong>Balance Due:</strong> {{ $balanceFormatted }}</div>
            <div><strong>Due Date:</strong> {{ $invoice->due_date->format('d M Y') }}</div>
            @if ($invoice->business?->bank_name && $invoice->business?->account_number)
                <div style="margin-top: 8px;">
                    <strong>Bank Transfer:</strong>
                    {{ $invoice->business->bank_name }} · {{ $invoice->business->account_number }} ({{ $invoice->business->account_name }})
                </div>
            @endif
        </div>

        <a href="{{ $paymentLink }}" style="display: inline-block; background: #059669; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px; padding: 10px 18px; border-radius: 8px;">
            View Invoice &amp; Pay Online
        </a>

        <p style="font-size: 11px; color: #94a3b8; margin-top: 24px;">
            Sent via {{ \Modules\Shared\Services\PlatformBrand::name() }}
        </p>
    </div>
</body>
</html>
