@php
  use Modules\Shared\Services\Money;

  $style = $template->style ?? 'modern';
  $primary = $template->primary_color ?: ($business->brand_color ?: '#1B212D');
  $accent = $template->accent_color ?: ($business->accent_color ?: '#C8EE44');
  $displayBizName = $template->custom_business_name ?: $business->name;
  $displayAddress = $template->custom_address ?: $business->address;
  $displayContact = $template->custom_contact ?: trim(($business->email ?: '') . ($business->email && $business->phone ? ' · ' : '') . ($business->phone ?: ''));
  $fallbackDocTitle = $mode === 'receipt'
    ? 'OFFICIAL PAYMENT RECEIPT'
    : (($invoice?->document_type === 'proforma')
        ? 'PROFORMA INVOICE'
        : (($invoice?->document_type === 'quotation') ? 'QUOTATION' : strtoupper($template->type)));
  $docTitle = $template->header_text ?: $fallbackDocTitle;
  $receiptObj = $receipt ?? $payment?->receipt;
  $docNumber = $mode === 'receipt' && $payment
    ? ($receiptObj?->receipt_number ?? 'RCT-' . str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT))
    : ($invoice?->invoice_number ?? 'DOC-0001');
  $docCurrency = $invoice?->currency ?: ($payment?->invoice?->currency ?: ($business->currency ?? 'NGN'));
  $isDarkHeader = in_array($style, ['modern', 'professional'], true);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>{{ $docTitle }} {{ $docNumber }}</title>
  <style>
    * { box-sizing: border-box; }
    body {
      font-family: "DejaVu Sans", sans-serif;
      color: #1B212D;
      font-size: 11px;
      line-height: 1.45;
      margin: 0;
      padding: 28px 32px;
      background: #ffffff;
    }
    .muted { color: #6B7280; }
    .mono { font-family: "DejaVu Sans Mono", monospace; }
    .text-right { text-align: right; }
    .bold { font-weight: 700; }

    /* Visual Style Headers */
    .header-dark {
      background-color: {{ $primary }};
      color: #ffffff;
      border-radius: 10px;
      padding: 18px 22px;
    }
    .header-corporate {
      border-top: 6px solid {{ $primary }};
      border-bottom: 1px solid #E5E7EB;
      padding: 14px 0 16px;
    }
    .header-minimal {
      border-bottom: 1px solid #E5E7EB;
      padding-bottom: 14px;
    }
    .header-elegant {
      background-color: #F8F9FA;
      border-left: 5px solid {{ $primary }};
      border-radius: 6px;
      padding: 16px 20px;
    }
    .header-classic {
      border: 1.5px solid {{ $primary }};
      padding: 16px 18px;
    }

    table { width: 100%; border-collapse: collapse; }
    .meta-box {
      margin-top: 16px;
      background: #F8F9FA;
      border: 1px solid #EBECEE;
      border-radius: 8px;
      padding: 14px 16px;
    }
    .items-table { margin-top: 18px; }
    .items-table th {
      font-size: 9px;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: #6B7280;
      border-bottom: 1.5px solid #EBECEE;
      padding: 8px 6px;
      text-align: left;
    }
    .items-table td {
      padding: 9px 6px;
      border-bottom: 1px solid #F1F2F4;
      vertical-align: top;
    }
    .totals-box { width: 250px; margin-left: auto; margin-top: 16px; }
    .totals-box td { padding: 4px 0; font-size: 11px; }
    .totals-final td {
      border-top: 1.5px solid #EBECEE;
      padding-top: 8px;
      font-size: 13px;
      font-weight: 700;
    }
    .instructions-box {
      margin-top: 20px;
      background: #F8F9FA;
      border: 1px solid #EBECEE;
      border-radius: 8px;
      padding: 12px 14px;
      font-size: 10px;
    }
    .signature-row {
      margin-top: 28px;
      border-top: 1px dashed #D1D5DB;
      padding-top: 10px;
      width: 220px;
    }
    .footer {
      margin-top: 28px;
      border-top: 1px solid #EBECEE;
      padding-top: 10px;
      font-size: 9.5px;
      color: #6B7280;
      text-align: center;
    }
    .badge {
      display: inline-block;
      padding: 2px 8px;
      border-radius: 999px;
      font-size: 9px;
      font-weight: 700;
      text-transform: uppercase;
      background: {{ $accent }};
      color: #1B212D;
    }
  </style>
</head>
<body>
  @php
    $headerClass = match ($style) {
      'corporate' => 'header-corporate',
      'minimal' => 'header-minimal',
      'elegant' => 'header-elegant',
      'classic' => 'header-classic',
      default => 'header-dark',
    };
  @endphp

  <div class="{{ $headerClass }}">
    <table>
      <tr>
        <td style="vertical-align: middle;">
          <table>
            <tr>
              @if($logoDataUri)
                <td style="width: 54px; vertical-align: middle;">
                  <img src="{{ $logoDataUri }}" alt="{{ $displayBizName }}" style="width: 44px; height: 44px; border-radius: 8px; object-fit: cover; background: #fff;">
                </td>
              @endif
              <td style="vertical-align: middle;">
                <div style="font-size: 15px; font-weight: 700; color: {{ $isDarkHeader ? '#ffffff' : $primary }};">
                  {{ $displayBizName }}
                </div>
                @if($template->show_business_details && $displayContact)
                  <div style="font-size: 10px; color: {{ $isDarkHeader ? '#D1D5DB' : '#6B7280' }}; margin-top: 2px;">
                    {{ $displayContact }}
                  </div>
                @endif
                @if($template->show_business_details && $displayAddress)
                  <div style="font-size: 10px; color: {{ $isDarkHeader ? '#B3B9C4' : '#6B7280' }};">
                    {{ $displayAddress }}
                  </div>
                @endif
              </td>
            </tr>
          </table>
        </td>
        <td class="text-right" style="vertical-align: middle;">
          <div style="font-size: 10px; font-weight: 700; letter-spacing: 0.08em; color: {{ $isDarkHeader ? $accent : $primary }};">
            {{ $docTitle }}
          </div>
          <div class="mono bold" style="font-size: 14px; margin-top: 2px; color: {{ $isDarkHeader ? '#ffffff' : '#1B212D' }};">
            {{ $docNumber }}
          </div>
          @if($template->show_business_details && ($business->rc_number || $business->tin))
            <div class="mono" style="font-size: 9px; margin-top: 3px; color: {{ $isDarkHeader ? '#B3B9C4' : '#6B7280' }};">
              {{ $business->rc_number ? 'RC: ' . $business->rc_number : '' }}
              {{ ($business->rc_number && $business->tin) ? ' · ' : '' }}
              {{ $business->tin ? 'TIN: ' . $business->tin : '' }}
            </div>
          @endif
        </td>
      </tr>
    </table>
  </div>

  @if($mode === 'receipt' && $payment)
    @php
      $rCustomer = $receiptObj?->customer ?? $payment->customer;
      $rInvoice = $receiptObj?->invoice ?? $payment->invoice;
      $rInvTotal = $receiptObj?->invoice_total_kobo ?? $rInvoice?->effective_payable_kobo ?? $rInvoice?->net_payable_kobo ?? $payment->amount_kobo;
      $rInvPaidToDate = $receiptObj?->invoice_paid_to_date_kobo ?? $rInvoice?->paid_kobo ?? $payment->amount_kobo;
      $rOutstanding = $receiptObj?->outstanding_balance_kobo ?? max(0, $rInvTotal - $rInvPaidToDate);
    @endphp
    <div class="meta-box">
      <table>
        <tr>
          <td>
            <div class="bold" style="font-size: 11px;">Received From</div>
            <div style="margin-top: 2px; font-weight: 600;">{{ $rCustomer?->company_name ?: ($payment->payer_name ?: $rCustomer?->name) }}</div>
            @if($rCustomer?->company_name && $rCustomer?->name)
              <div class="muted" style="font-size: 10px;">Attn: {{ $rCustomer->name }}</div>
            @endif
            @if($rCustomer?->address)
              <div class="muted" style="font-size: 10px;">{{ $rCustomer->address }}</div>
            @endif
            @if($rCustomer?->tin)
              <div class="mono muted" style="font-size: 9.5px;">TIN: {{ $rCustomer->tin }}</div>
            @endif
            @if($rInvoice)
              <div class="muted" style="font-size: 10px; margin-top: 3px;">Linked Invoice: <span class="mono bold">{{ $rInvoice->invoice_number }}</span></div>
            @endif
          </td>
          <td class="text-right">
            <span class="badge">{{ strtoupper($payment->status) }}</span>
            <div class="muted" style="margin-top: 4px;">Paid On: {{ $payment->paid_at?->format('d M Y') }}</div>
            <div class="muted">Method: {{ strtoupper(str_replace('_', ' ', $payment->method)) }}</div>
            @if($payment->reference)
              <div class="mono muted">Ref: {{ $payment->reference }}</div>
            @endif
          </td>
        </tr>
      </table>
    </div>

    <div style="margin-top: 18px; border: 1.5px solid #CDEFD2; background: #F1FBEF; border-radius: 10px; padding: 18px; text-align: center;">
      <div style="font-size: 10px; font-weight: 700; color: #1E7E45;">CONFIRMED AMOUNT RECEIVED</div>
      <div style="font-size: 22px; font-weight: 700; color: #1B212D; margin-top: 4px;">
        {{ Money::formatCurrency($payment->amount_kobo, $docCurrency) }}
      </div>
      <div style="font-size: 10px; color: #1E7E45; margin-top: 4px;">
        {{ $rOutstanding === 0 ? 'Invoice Settled in Full — Thank You!' : 'Partial Payment Applied — Remaining Balance: ' . Money::formatCurrency($rOutstanding, $docCurrency) }}
      </div>
    </div>

    @if($rInvoice)
      <table class="totals-box" style="margin-top: 14px;">
        <tr>
          <td class="muted">Invoice Total ({{ $rInvoice->invoice_number }})</td>
          <td class="text-right">{{ Money::formatCurrency($rInvTotal, $docCurrency) }}</td>
        </tr>
        <tr>
          <td class="muted">This Payment</td>
          <td class="text-right bold">{{ Money::formatCurrency($payment->amount_kobo, $docCurrency) }}</td>
        </tr>
        <tr>
          <td style="color: #1E7E45;">Cumulative Paid to Date</td>
          <td class="text-right" style="color: #1E7E45;">{{ Money::formatCurrency($rInvPaidToDate, $docCurrency) }}</td>
        </tr>
        <tr class="totals-final">
          <td>Outstanding Balance</td>
          <td class="text-right">{{ Money::formatCurrency($rOutstanding, $docCurrency) }}</td>
        </tr>
      </table>
    @endif
  @elseif($invoice)
    <div class="meta-box">
      <table>
        <tr>
          <td>
            <div class="bold">Billed To</div>
            <div style="margin-top: 2px; font-weight: 600;">
              {{ $invoice->customer?->company_name ?: $invoice->customer?->name }}
            </div>
            @if($invoice->customer?->company_name)
              <div class="muted" style="font-size: 10px;">Attn: {{ $invoice->customer->name }}</div>
            @endif
            @if($invoice->customer?->address)
              <div class="muted" style="font-size: 10px;">{{ $invoice->customer->address }}</div>
            @endif
            @if($invoice->customer?->tin)
              <div class="mono muted" style="font-size: 9.5px;">TIN: {{ $invoice->customer->tin }}</div>
            @endif
          </td>
          <td class="text-right">
            <div class="bold">Document Details</div>
            <div class="muted" style="margin-top: 2px;">Issued: {{ $invoice->issue_date?->format('d M Y') }}</div>
            <div class="muted">{{ in_array($invoice->document_type, ['quotation', 'proforma'], true) ? 'Valid Until' : 'Due' }}: {{ $invoice->due_date?->format('d M Y') }}</div>
            @if($invoice->lpo_number)
              <div class="mono muted" style="font-size: 9.5px;">LPO: {{ $invoice->lpo_number }}</div>
            @endif
            @if($invoice->internal_approval_ref)
              <div class="mono muted" style="font-size: 9.5px;">Approval Ref: {{ $invoice->internal_approval_ref }}</div>
            @endif
            <div style="margin-top: 4px;"><span class="badge">{{ strtoupper($invoice->status) }}</span></div>
          </td>
        </tr>
      </table>
    </div>

    <table class="items-table">
      <thead>
        <tr>
          <th>Description</th>
          <th class="text-right">Qty</th>
          <th class="text-right">Unit Price</th>
          <th class="text-right">Amount</th>
        </tr>
      </thead>
      <tbody>
        @foreach($invoice->items as $item)
          <tr>
            <td>
              <div>{{ $item->description }}</div>
              <div class="muted" style="font-size: 9px;">
                @if(($item->tax_treatment ?? 'taxable') === 'zero_rated')
                  Zero-rated (0% VAT)
                @elseif(($item->tax_treatment ?? 'taxable') === 'exempt')
                  VAT Exempt
                @endif
                @if(! empty($item->hsn_sac_code))
                  {{ ($item->tax_treatment ?? 'taxable') !== 'taxable' ? ' · ' : '' }}HSN/SAC: {{ $item->hsn_sac_code }}
                @endif
                @if(($item->discount_kobo ?? 0) > 0)
                  {{ (($item->tax_treatment ?? 'taxable') !== 'taxable' || ! empty($item->hsn_sac_code)) ? ' · ' : '' }}Line discount: -{{ Money::formatCurrency($item->discount_kobo, $docCurrency) }}
                @endif
              </div>
            </td>
            <td class="text-right">{{ $item->quantity }}</td>
            <td class="text-right">{{ Money::formatCurrency($item->unit_price_kobo, $docCurrency) }}</td>
            <td class="text-right bold">{{ Money::formatCurrency($item->line_total_kobo, $docCurrency) }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>

    <table class="totals-box">
      <tr>
        <td class="muted">Subtotal</td>
        <td class="text-right">{{ Money::formatCurrency($invoice->subtotal_kobo, $docCurrency) }}</td>
      </tr>
      @if(($invoice->discount_kobo ?? 0) > 0)
        <tr>
          <td class="muted">
            Discount{{ $invoice->discount_type === 'percent' && $invoice->discount_value ? ' (' . rtrim(rtrim(number_format((float) $invoice->discount_value, 2), '0'), '.') . '%)' : '' }}
          </td>
          <td class="text-right">-{{ Money::formatCurrency($invoice->discount_kobo, $docCurrency) }}</td>
        </tr>
      @endif
      @if(($invoice->non_taxable_subtotal_kobo ?? 0) > 0 || ($invoice->discount_kobo ?? 0) > 0)
        <tr>
          <td class="muted">Taxable Amount</td>
          <td class="text-right">{{ Money::formatCurrency($invoice->taxable_subtotal_kobo ?? 0, $docCurrency) }}</td>
        </tr>
      @endif
      @if(($invoice->non_taxable_subtotal_kobo ?? 0) > 0)
        <tr>
          <td class="muted">Non-Taxable / Exempt Amount</td>
          <td class="text-right">{{ Money::formatCurrency($invoice->non_taxable_subtotal_kobo, $docCurrency) }}</td>
        </tr>
      @endif
      @if($template->show_tax_breakdown && $invoice->vat_kobo > 0)
        <tr>
          <td class="muted">VAT ({{ $invoice->vat_rate }}%)</td>
          <td class="text-right">+{{ Money::formatCurrency($invoice->vat_kobo, $docCurrency) }}</td>
        </tr>
      @endif
      @if($template->show_tax_breakdown && $invoice->wht_kobo > 0)
        <tr>
          <td class="muted">WHT ({{ $invoice->wht_rate }}%{{ $invoice->wht_category ? ' · ' . $invoice->wht_category : '' }})</td>
          <td class="text-right">-{{ Money::formatCurrency($invoice->wht_kobo, $docCurrency) }}</td>
        </tr>
      @endif
      @php
        $isQuoteLike = in_array($invoice->document_type, ['quotation', 'proforma'], true);
        $earlyDiscountAppliedKobo = (int) ($invoice->early_discount_kobo ?? 0);
        $lateFeeAppliedKobo = (int) ($invoice->late_fee_kobo ?? 0);
        $effectivePayableKobo = (int) ($invoice->effective_payable_kobo
            ?? max(0, (int) $invoice->net_payable_kobo - $earlyDiscountAppliedKobo + $lateFeeAppliedKobo));
        $balanceDueKobo = max(0, $effectivePayableKobo - (int) ($invoice->paid_kobo ?? 0));
        $isPaidInFull = ! $isQuoteLike && ($invoice->status === 'paid' || ((int) ($invoice->paid_kobo ?? 0) > 0 && $balanceDueKobo === 0));

        $earlyDiscountEnabled = (bool) ($invoice->early_discount_enabled ?? false);
        $earlyDiscountRate = (float) ($invoice->early_discount_rate ?? 0);
        $earlyDiscountPotentialKobo = (int) ($invoice->early_discount_potential_kobo
            ?? ($earlyDiscountEnabled && $earlyDiscountRate > 0
                ? Money::percentOf((int) $invoice->net_payable_kobo, $earlyDiscountRate)
                : 0));
        $earlyDiscountPayKobo = max(0, (int) $invoice->net_payable_kobo - $earlyDiscountPotentialKobo);
        $earlyDiscountDeadlineStr = $invoice->early_discount_deadline?->format('d M Y')
            ?? ($invoice->issue_date ? $invoice->issue_date->copy()->addDays((int) ($invoice->early_discount_days ?? 0))->format('d M Y') : null);
        $showEarlyDiscountNote = ! $isQuoteLike
            && $earlyDiscountAppliedKobo === 0
            && $lateFeeAppliedKobo === 0
            && $earlyDiscountEnabled
            && $earlyDiscountPotentialKobo > 0
            && ! in_array($invoice->status, ['paid', 'void'], true);

        $lateFeeEnabled = (bool) ($invoice->late_fee_enabled ?? false);
        $lateFeeType = (string) ($invoice->late_fee_type ?? 'percent');
        $lateFeeValue = (float) ($invoice->late_fee_value ?? 0);
        $lateFeeFixedKobo = (int) ($invoice->late_fee_fixed_kobo ?? 0);
        $lateFeeGraceDays = (int) ($invoice->late_fee_grace_days ?? 0);
        $lateFeeMaxKobo = $invoice->late_fee_max_kobo !== null ? (int) $invoice->late_fee_max_kobo : null;
        $lateFeeLabel = $lateFeeType === 'fixed'
            ? ($lateFeeFixedKobo > 0 ? Money::formatCurrency($lateFeeFixedKobo, $docCurrency) : '')
            : ($lateFeeValue > 0 ? rtrim(rtrim(number_format($lateFeeValue, 2), '0'), '.') . '%' : '');
        $showLateFeeNote = ! $isQuoteLike
            && $lateFeeAppliedKobo === 0
            && $lateFeeEnabled
            && $lateFeeLabel !== ''
            && ! in_array($invoice->status, ['paid', 'void'], true);
      @endphp

      <tr>
        <td class="bold">Net Payable</td>
        <td class="text-right bold">{{ Money::formatCurrency($invoice->net_payable_kobo, $docCurrency) }}</td>
      </tr>
      @if($earlyDiscountAppliedKobo > 0)
        <tr>
          <td style="color: #1E7E45;">Early Payment Discount Applied</td>
          <td class="text-right" style="color: #1E7E45;">-{{ Money::formatCurrency($earlyDiscountAppliedKobo, $docCurrency) }}</td>
        </tr>
      @endif
      @if($lateFeeAppliedKobo > 0)
        <tr>
          <td style="color: #B91C1C;">Overdue Late Fee</td>
          <td class="text-right" style="color: #B91C1C;">+{{ Money::formatCurrency($lateFeeAppliedKobo, $docCurrency) }}</td>
        </tr>
      @endif
      @if($earlyDiscountAppliedKobo > 0 || $lateFeeAppliedKobo > 0)
        <tr>
          <td class="bold">Effective Payable</td>
          <td class="text-right bold">{{ Money::formatCurrency($effectivePayableKobo, $docCurrency) }}</td>
        </tr>
      @endif
      @if($invoice->paid_kobo > 0)
        <tr>
          <td style="color: #1E7E45;">Paid to Date</td>
          <td class="text-right" style="color: #1E7E45;">-{{ Money::formatCurrency($invoice->paid_kobo, $docCurrency) }}</td>
        </tr>
      @endif
      <tr class="totals-final">
        <td>{{ $isQuoteLike ? 'Quoted Total' : 'Balance Due' }}</td>
        <td class="text-right">{{ Money::formatCurrency($balanceDueKobo, $docCurrency) }}</td>
      </tr>
      @if($isPaidInFull)
        <tr>
          <td colspan="2" style="padding-top: 8px;">
            <div style="background: #ECFDF3; border: 1px solid #ABEFC6; border-radius: 6px; padding: 6px 10px; text-align: center; color: #0B5D38; font-weight: 700; font-size: 11px; letter-spacing: 0.06em;">
              PAID IN FULL
            </div>
          </td>
        </tr>
      @endif
    </table>

    @if($showEarlyDiscountNote || $showLateFeeNote)
      <div class="instructions-box" style="margin-top: 12px;">
        @if($showEarlyDiscountNote)
          <div style="color: #1E7E45;">
            Pay by <strong>{{ $earlyDiscountDeadlineStr ?? 'discount deadline' }}</strong> for {{ rtrim(rtrim(number_format($earlyDiscountRate, 2), '0'), '.') }}% early payment discount (Save {{ Money::formatCurrency($earlyDiscountPotentialKobo, $docCurrency) }}, Pay {{ Money::formatCurrency($earlyDiscountPayKobo, $docCurrency) }}).
          </div>
        @endif
        @if($showLateFeeNote)
          <div class="muted" style="{{ $showEarlyDiscountNote ? 'margin-top: 3px;' : '' }}">
            Late fee of {{ $lateFeeLabel }} applies after {{ $lateFeeGraceDays }} grace {{ $lateFeeGraceDays === 1 ? 'day' : 'days' }}{{ ($lateFeeMaxKobo !== null && $lateFeeMaxKobo > 0) ? ' (capped at ' . Money::formatCurrency($lateFeeMaxKobo, $docCurrency) . ')' : '' }}.
          </div>
        @endif
      </div>
    @endif
  @endif

  @if($template->show_payment_instructions)
    <div class="instructions-box">
      <div class="bold" style="margin-bottom: 3px;">Payment Instructions</div>
      @if($business->bank_name || $business->account_number)
        <div>
          Bank: <strong>{{ $business->bank_name ?: '—' }}</strong> ·
          Account: <span class="mono bold">{{ $business->account_number ?: '—' }}</span> ·
          Name: {{ $business->account_name ?: $business->name }}
        </div>
      @endif
      @php
        $instrText = $invoice?->payment_instructions ?: $template->payment_instructions;
      @endphp
      @if($instrText)
        <div class="muted" style="margin-top: 3px;">{{ $instrText }}</div>
      @endif
      @if($invoice?->notes)
        <div class="muted" style="margin-top: 3px;">Note: {{ $invoice->notes }}</div>
      @endif
    </div>
  @endif

  @if($template->show_signature && ($template->signature_name || $template->signature_title))
    <div class="signature-row">
      <div class="bold">{{ $template->signature_name }}</div>
      <div class="muted" style="font-size: 9.5px;">{{ $template->signature_title }}</div>
    </div>
  @endif

  @if(! empty($qrDataUri))
    <div style="margin-top: 16px; border: 1px solid #EBECEE; border-radius: 8px; padding: 10px 12px;">
      <table>
        <tr>
          <td style="width: 72px; vertical-align: middle;">
            <img src="{{ $qrDataUri }}" alt="Verification QR" style="width: 62px; height: 62px; display: block;">
          </td>
          <td style="vertical-align: middle; padding-left: 10px;">
            <div class="bold" style="font-size: 10px;">Document Authenticity Verification</div>
            <div class="muted" style="font-size: 9px; margin-top: 2px;">
              Scan QR code to verify authentic ledger status and tax totals online:
            </div>
            <div class="mono" style="font-size: 8.5px; color: #1B212D; margin-top: 2px;">{{ $verificationUrl ?? '' }}</div>
            @if(! empty($invoice?->einvoice_irn))
              <div class="mono" style="font-size: 8.5px; color: #1E7E45; margin-top: 2px;">IRN: {{ $invoice->einvoice_irn }}</div>
            @endif
          </td>
        </tr>
      </table>
    </div>
  @endif

  @if($template->footer_text)
    <div class="footer">{{ $template->footer_text }}</div>
  @endif
</body>
</html>
