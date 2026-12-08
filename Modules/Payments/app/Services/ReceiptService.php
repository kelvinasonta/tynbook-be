<?php

namespace Modules\Payments\Services;

use Modules\Documents\Services\DocumentTemplateService;
use Modules\Documents\Services\PdfDocumentService;

use Modules\Shared\Services\Money;

use Modules\Shared\Services\AuditLogger;

use Modules\Notifications\Mail\ReceiptEmailMail;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Auth\Models\User;
use Modules\Notifications\Services\NotificationChannelFactory;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class ReceiptService
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly PdfDocumentService $pdfs,
        private readonly NotificationChannelFactory $channels,
        private readonly AuditLogger $audit,
    ) {}

    public function issueForConfirmedPayment(Payment $payment, ?DocumentTemplate $template = null): Receipt
    {
        if ($payment->status !== Payment::STATUS_CONFIRMED) {
            throw new InvalidArgumentException('Receipts can only be issued for verified, confirmed payments.');
        }

        return DB::transaction(function () use ($payment, $template): Receipt {
            $existing = Receipt::where('payment_id', $payment->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing->load(['business', 'customer', 'invoice', 'payment', 'template']);
            }

            $lockedBusiness = Business::where('id', $payment->business_id)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::where('id', $payment->invoice_id)->lockForUpdate()->firstOrFail();

            $resolvedTemplate = $template
                ?? $this->templates->defaultForType($lockedBusiness, DocumentTemplate::TYPE_RECEIPT);

            $invoiceTotal = (int) $invoice->effective_payable_kobo;
            $paidToDate = (int) $invoice->paid_kobo;
            $outstanding = max(0, $invoiceTotal - $paidToDate);

            $receipt = Receipt::create([
                'business_id' => $lockedBusiness->id,
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
                'customer_id' => $payment->customer_id,
                'template_id' => $resolvedTemplate->id,
                'receipt_number' => $this->nextReceiptNumber($lockedBusiness),
                'public_token' => Str::random(32),
                'amount_paid_kobo' => (int) $payment->amount_kobo,
                'invoice_total_kobo' => $invoiceTotal,
                'invoice_paid_to_date_kobo' => $paidToDate,
                'outstanding_balance_kobo' => $outstanding,
                'payment_method' => $payment->method,
                'payment_reference' => $payment->reference,
                'payer_name' => $payment->payer_name,
                'paid_at' => $payment->paid_at ?? now(),
                'issued_at' => now(),
            ]);

            $this->audit->log($lockedBusiness, $payment->verifier, 'receipt.issued', $receipt, [
                'receipt_number' => $receipt->receipt_number,
                'payment_id' => $payment->id,
                'invoice_number' => $invoice->invoice_number,
                'amount_paid_kobo' => $receipt->amount_paid_kobo,
                'outstanding_balance_kobo' => $receipt->outstanding_balance_kobo,
            ]);

            return $receipt->load(['business', 'customer', 'invoice', 'payment', 'template']);
        });
    }

    /**
     * Send thank-you confirmation & receipt details across configured channels.
     *
     * @param  list<string>|null  $requestedChannels
     * @return array<string, mixed>
     */
    public function dispatchConfirmations(
        Receipt $receipt,
        ?array $requestedChannels = null,
        ?string $recipientEmail = null,
        ?string $customMessage = null,
        ?string $frontendBaseUrl = null,
        ?User $actor = null,
        ?string $ipAddress = null
    ): array {
        $receipt->loadMissing(['business', 'customer', 'invoice', 'payment', 'template']);
        $business = $receipt->business;
        $invoice = $receipt->invoice;
        $payment = $receipt->payment;
        $customer = $receipt->customer;

        if (! $payment || $payment->status !== Payment::STATUS_CONFIRMED) {
            throw new InvalidArgumentException('Cannot send confirmation notifications for an unverified payment.');
        }

        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl($frontendBaseUrl);
        $receiptUrl = "{$frontendUrl}/r/{$receipt->public_token}";

        $notifTpl = $this->templates->defaultForType($business, DocumentTemplate::TYPE_CUSTOMER_NOTIFICATION);
        $vars = $this->templates->resolveVariables($business, $invoice, $payment, $frontendUrl);
        $vars['{{receipt_number}}'] = $receipt->receipt_number;
        $vars['{{receipt_link}}'] = $receiptUrl;
        $vars['{{amount_due}}'] = Money::formatNaira($receipt->outstanding_balance_kobo);

        $subject = $this->templates->renderPlainText(
            $notifTpl->email_subject ?: 'Thank you for your payment ({{amount}}) — Receipt {{receipt_number}}',
            $vars
        );

        $defaultBody = $receipt->outstanding_balance_kobo > 0
            ? "Hello {{customer_name}},\n\nThank you for your payment of {{amount}} toward invoice {{invoice_number}}.\n\nReceipt #: {{receipt_number}}\nRemaining Balance: {{amount_due}}\nView Receipt: {{receipt_link}}\n\nWarm regards,\n{{business_name}}"
            : "Hello {{customer_name}},\n\nThank you for your payment of {{amount}}! Invoice {{invoice_number}} is now settled in full.\n\nReceipt #: {{receipt_number}}\nView Receipt: {{receipt_link}}\n\nWarm regards,\n{{business_name}}";

        $bodyTemplate = ($customMessage !== null && trim($customMessage) !== '')
            ? trim($customMessage)
            : ($notifTpl->body_template ? $notifTpl->body_template."\n\nView Receipt: {{receipt_link}}" : $defaultBody);

        $plainMessage = $this->templates->renderPlainText($bodyTemplate, $vars);
        $safeHtmlBody = $this->templates->renderSafeHtml($bodyTemplate, $vars);

        $targetChannels = $requestedChannels ?: ['email', 'whatsapp', 'sms'];
        $results = [];

        if (in_array('email', $targetChannels, true)) {
            $email = trim((string) ($recipientEmail ?: $customer?->email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $pdfBytes = $this->pdfs->generateReceiptPdf($payment, $receipt->template);
                $emailSent = false;
                $status = ChaserLog::STATUS_SENT;
                $error = null;

                try {
                    Mail::to($email)->send(new ReceiptEmailMail(
                        $receipt,
                        $subject,
                        $safeHtmlBody,
                        $receiptUrl,
                        $pdfBytes,
                        strtolower($receipt->receipt_number).'.pdf'
                    ));
                    $emailSent = true;
                    $receipt->forceFill(['email_sent_at' => now()])->save();
                } catch (Throwable $e) {
                    $status = ChaserLog::STATUS_FAILED;
                    $error = Str::limit($e->getMessage(), 200);
                }

                ChaserLog::create([
                    'business_id' => $business->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $invoice->customer_id,
                    'chaser_rule_id' => null,
                    'receipt_id' => $receipt->id,
                    'channel' => 'email',
                    'event_type' => 'receipt_delivery',
                    'recipient' => $email,
                    'message_preview' => $subject,
                    'status' => $status,
                    'provider' => config('mail.default', 'smtp'),
                    'error_message' => $error,
                    'sent_at' => now(),
                ]);

                $results['email'] = ['sent' => $emailSent, 'recipient' => $email, 'status' => $status];
            } else {
                $results['email'] = ['sent' => false, 'status' => 'skipped', 'reason' => 'No valid customer email'];
            }
        }

        if (in_array('whatsapp', $targetChannels, true)) {
            $phone = trim((string) ($customer?->whatsappDigits() ?: $customer?->phone));
            if ($phone !== '') {
                try {
                    $res = $this->channels->forChannel('whatsapp')->send($invoice, $phone, $plainMessage, $receiptUrl);
                    $status = $res->status;
                    $error = $res->errorMessage;
                    $provider = $res->provider;
                    $msgId = $res->providerMessageId;
                    if ($res->success) {
                        $receipt->forceFill(['whatsapp_sent_at' => now()])->save();
                    }
                } catch (Throwable $e) {
                    $status = ChaserLog::STATUS_FAILED;
                    $error = Str::limit($e->getMessage(), 200);
                    $provider = 'whatsapp_cloud';
                    $msgId = null;
                }

                ChaserLog::create([
                    'business_id' => $business->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $invoice->customer_id,
                    'chaser_rule_id' => null,
                    'receipt_id' => $receipt->id,
                    'channel' => 'whatsapp',
                    'event_type' => 'receipt_delivery',
                    'recipient' => $phone,
                    'message_preview' => Str::limit($plainMessage, 240),
                    'status' => $status,
                    'provider' => $provider,
                    'provider_message_id' => $msgId,
                    'error_message' => $error,
                    'sent_at' => now(),
                ]);

                $results['whatsapp'] = [
                    'status' => $status,
                    'provider' => $provider,
                    'whatsapp_url' => 'https://wa.me/'.$phone.'?text='.rawurlencode($plainMessage),
                ];
            } else {
                $results['whatsapp'] = ['status' => 'skipped', 'reason' => 'No customer phone'];
            }
        }

        if (in_array('sms', $targetChannels, true)) {
            $phone = trim((string) ($customer?->whatsappDigits() ?: $customer?->phone));
            if ($phone !== '') {
                $smsText = "Thank you from {$business->name}! Payment of ".Money::formatNaira($receipt->amount_paid_kobo)
                    ." received (Ref: {$receipt->receipt_number}) for {$invoice->invoice_number}. Receipt: {$receiptUrl}";
                try {
                    $res = $this->channels->forChannel('sms')->send($invoice, $phone, $smsText, $receiptUrl);
                    $status = $res->status;
                    $error = $res->errorMessage;
                    $provider = $res->provider;
                    $msgId = $res->providerMessageId;
                    if ($res->success) {
                        $receipt->forceFill(['sms_sent_at' => now()])->save();
                    }
                } catch (Throwable $e) {
                    $status = ChaserLog::STATUS_FAILED;
                    $error = Str::limit($e->getMessage(), 200);
                    $provider = 'termii';
                    $msgId = null;
                }

                ChaserLog::create([
                    'business_id' => $business->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $invoice->customer_id,
                    'chaser_rule_id' => null,
                    'receipt_id' => $receipt->id,
                    'channel' => 'sms',
                    'event_type' => 'receipt_delivery',
                    'recipient' => $phone,
                    'message_preview' => Str::limit($smsText, 240),
                    'status' => $status,
                    'provider' => $provider,
                    'provider_message_id' => $msgId,
                    'error_message' => $error,
                    'sent_at' => now(),
                ]);

                $results['sms'] = [
                    'status' => $status,
                    'provider' => $provider,
                ];
            } else {
                $results['sms'] = ['status' => 'skipped', 'reason' => 'No customer phone'];
            }
        }

        $this->audit->log($business, $actor, 'receipt.confirmation_dispatched', $receipt, [
            'receipt_number' => $receipt->receipt_number,
            'channels' => $targetChannels,
            'results' => $results,
        ], $ipAddress);

        return [
            'receipt' => $receipt->fresh(['business', 'customer', 'invoice', 'payment', 'template']),
            'results' => $results,
            'message' => $plainMessage,
            'receipt_url' => $receiptUrl,
        ];
    }

    public function regenerateShareLink(Receipt $receipt, ?User $actor = null, ?string $ipAddress = null): Receipt
    {
        $receipt->update([
            'public_token' => Str::random(32),
        ]);

        $this->audit->log($receipt->business, $actor, 'receipt.share_link_rotated', $receipt, [
            'receipt_number' => $receipt->receipt_number,
        ], $ipAddress);

        return $receipt->fresh(['business', 'customer', 'invoice', 'payment', 'template']);
    }

    private function nextReceiptNumber(Business $business): string
    {
        $year = now()->format('Y');
        $pattern = "RCT-{$year}-%";

        $existingNumbers = Receipt::where('business_id', $business->id)
            ->where('receipt_number', 'like', $pattern)
            ->pluck('receipt_number');

        $maxSeq = 0;
        foreach ($existingNumbers as $num) {
            if (preg_match('/-(\d+)$/', (string) $num, $matches)) {
                $maxSeq = max($maxSeq, (int) $matches[1]);
            }
        }

        return sprintf('RCT-%s-%04d', $year, $maxSeq + 1);
    }
}
