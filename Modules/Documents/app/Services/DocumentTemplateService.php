<?php

namespace Modules\Documents\Services;

use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\DB;

class DocumentTemplateService
{
    /**
     * @return list<array{id: string, label: string, category: string, description: string}>
     */
    public static function typeMetadata(): array
    {
        return [
            ['id' => DocumentTemplate::TYPE_INVOICE, 'label' => 'Invoices', 'category' => 'document', 'description' => 'Tax-compliant B2B/B2C invoices with line items, VAT/WHT, and bank payout details.'],
            ['id' => DocumentTemplate::TYPE_RECEIPT, 'label' => 'Receipts', 'category' => 'document', 'description' => 'Official confirmed payment receipts for settled transfers and Paystack inflows.'],
            ['id' => DocumentTemplate::TYPE_QUOTATION, 'label' => 'Quotations', 'category' => 'document', 'description' => 'Formal price quotations and commercial proposals before invoicing.'],
            ['id' => DocumentTemplate::TYPE_PROFORMA, 'label' => 'Proforma Invoices', 'category' => 'document', 'description' => 'Advance proforma invoices for procurement and PO approvals.'],
            ['id' => DocumentTemplate::TYPE_EMAIL, 'label' => 'Emails', 'category' => 'message', 'description' => 'Transactional email templates for sending invoices and receipts.'],
            ['id' => DocumentTemplate::TYPE_PAYMENT_REMINDER, 'label' => 'Payment Reminders', 'category' => 'message', 'description' => 'Automated overdue & pre-due reminder templates across WhatsApp, SMS, and Email.'],
            ['id' => DocumentTemplate::TYPE_CUSTOMER_NOTIFICATION, 'label' => 'Customer Notifications', 'category' => 'message', 'description' => 'Client confirmations for payment receipts, dispute updates, and onboarding.'],
        ];
    }

    /**
     * @return list<array{id: string, label: string, description: string}>
     */
    public static function styleMetadata(): array
    {
        return [
            ['id' => 'modern', 'label' => 'Modern', 'description' => 'Obsidian dark header card, crisp neutral metadata strip, and high-contrast accent pills.'],
            ['id' => 'minimal', 'label' => 'Minimal', 'description' => 'Airy monochrome typography with hairline rules and distraction-free alignment.'],
            ['id' => 'corporate', 'label' => 'Corporate', 'description' => 'Structured top accent bar, formal grid blocks, and executive tax breakdown.'],
            ['id' => 'elegant', 'label' => 'Elegant', 'description' => 'Refined editorial framing with soft tonal header and balanced whitespace.'],
            ['id' => 'classic', 'label' => 'Classic', 'description' => 'Traditional bordered ledger layout familiar to Nigerian procurement desks.'],
            ['id' => 'professional', 'label' => 'Professional', 'description' => 'Clean two-tone finance sheet built for quick auditing and PDF archiving.'],
        ];
    }

    /**
     * @return list<array{token: string, label: string, example: string}>
     */
    public static function variableCatalog(): array
    {
        return [
            ['token' => '{{customer_name}}', 'label' => 'Customer Name', 'example' => 'EkoPrime Supermarket Ltd'],
            ['token' => '{{business_name}}', 'label' => 'Business Name', 'example' => 'Zest & Co. Supply Ltd'],
            ['token' => '{{invoice_number}}', 'label' => 'Invoice / Ref #', 'example' => 'INV-2026-0001'],
            ['token' => '{{receipt_number}}', 'label' => 'Receipt #', 'example' => 'RCT-00014'],
            ['token' => '{{amount}}', 'label' => 'Invoice / Payment Amount', 'example' => '₦1,660,500.00'],
            ['token' => '{{amount_due}}', 'label' => 'Outstanding Balance', 'example' => '₦1,660,500.00'],
            ['token' => '{{due_date}}', 'label' => 'Due Date', 'example' => '15 Dec 2026'],
            ['token' => '{{issue_date}}', 'label' => 'Issue Date', 'example' => '01 Dec 2026'],
            ['token' => '{{payment_link}}', 'label' => 'Client Payment Link', 'example' => 'https://app.tynbook.ng/i/sample'],
            ['token' => '{{receipt_link}}', 'label' => 'Official Receipt Link', 'example' => 'https://app.tynbook.ng/r/sample'],
            ['token' => '{{bank_name}}', 'label' => 'Payout Bank', 'example' => 'GTBank'],
            ['token' => '{{account_number}}', 'label' => 'NUBAN Account #', 'example' => '0123456789'],
        ];
    }

    public function ensureDefaultTemplates(Business $business): void
    {
        $existingTypes = $business->documentTemplates()->pluck('type')->unique()->all();

        $defaults = [
            [
                'name' => 'Modern Obsidian Invoice',
                'type' => DocumentTemplate::TYPE_INVOICE,
                'style' => 'modern',
                'is_default' => true,
                'header_text' => 'INVOICE',
                'payment_instructions' => 'Please transfer the net payable amount to the NUBAN account above and submit your session reference via the payment link.',
                'footer_text' => 'Thank you for your business. Kindly include the invoice number as transfer narration.',
                'show_signature' => false,
            ],
            [
                'name' => 'Corporate Executive Invoice',
                'type' => DocumentTemplate::TYPE_INVOICE,
                'style' => 'corporate',
                'is_default' => false,
                'header_text' => 'TAX INVOICE',
                'payment_instructions' => 'Remit via NIP/NIBSS bank transfer or Paystack checkout before the due date.',
                'footer_text' => 'All Withholding Tax (WHT) credit notes should be forwarded to our finance desk.',
                'show_signature' => true,
                'signature_name' => 'Finance Controller',
                'signature_title' => 'Authorized Signatory',
            ],
            [
                'name' => 'Minimal Clean Invoice',
                'type' => DocumentTemplate::TYPE_INVOICE,
                'style' => 'minimal',
                'is_default' => false,
                'header_text' => 'INVOICE',
                'payment_instructions' => 'Settle via bank transfer or online link prior to due date.',
                'footer_text' => 'Generated with '.PlatformBrand::name().'.',
            ],
            [
                'name' => 'Professional Official Receipt',
                'type' => DocumentTemplate::TYPE_RECEIPT,
                'style' => 'professional',
                'is_default' => true,
                'header_text' => 'OFFICIAL PAYMENT RECEIPT',
                'payment_instructions' => 'Confirmed inflow credited against your customer ledger balance.',
                'footer_text' => 'This receipt is electronically verified and valid without physical stamp.',
                'show_signature' => true,
                'signature_name' => 'Accounts Receivable',
                'signature_title' => 'Verified Receipt',
            ],
            [
                'name' => 'Elegant Receipt',
                'type' => DocumentTemplate::TYPE_RECEIPT,
                'style' => 'elegant',
                'is_default' => false,
                'header_text' => 'PAYMENT RECEIPT',
                'footer_text' => 'We appreciate your prompt payment.',
            ],
            [
                'name' => 'Classic Commercial Quotation',
                'type' => DocumentTemplate::TYPE_QUOTATION,
                'style' => 'classic',
                'is_default' => true,
                'header_text' => 'QUOTATION',
                'payment_instructions' => 'Valid for 14 days from issue date. Confirm PO to convert to tax invoice.',
                'footer_text' => 'Prices include applicable VAT as itemized above.',
                'show_signature' => true,
                'signature_name' => 'Commercial Desk',
                'signature_title' => 'Prepared By',
            ],
            [
                'name' => 'Corporate Proforma Invoice',
                'type' => DocumentTemplate::TYPE_PROFORMA,
                'style' => 'corporate',
                'is_default' => true,
                'header_text' => 'PROFORMA INVOICE',
                'payment_instructions' => 'Advance settlement required prior to dispatch.',
                'footer_text' => 'Proforma document for payment processing & internal approval.',
            ],
            [
                'name' => 'Standard Invoice Dispatch Email',
                'type' => DocumentTemplate::TYPE_EMAIL,
                'style' => 'modern',
                'is_default' => true,
                'email_subject' => 'Invoice {{invoice_number}} ({{amount_due}}) from {{business_name}}',
                'body_template' => "Hello {{customer_name}},\n\nPlease find your invoice {{invoice_number}} for {{amount_due}}, due on {{due_date}}.\n\nYou can view the itemized sheet and submit your bank transfer proof or pay online at:\n{{payment_link}}\n\nBank: {{bank_name}} · Account: {{account_number}}\n\nThank you,\n{{business_name}}",
                'footer_text' => 'Reply directly to this email if you require a revised PO reference.',
            ],
            [
                'name' => 'Polite Payment Reminder',
                'type' => DocumentTemplate::TYPE_PAYMENT_REMINDER,
                'style' => 'professional',
                'is_default' => true,
                'email_subject' => 'Payment Reminder: {{invoice_number}} ({{amount_due}}) — {{business_name}}',
                'body_template' => "Hello {{customer_name}},\n\nThis is a friendly reminder regarding invoice {{invoice_number}} for {{amount_due}} due on {{due_date}}.\n\nView invoice & upload transfer proof: {{payment_link}}\n\nBest regards,\n{{business_name}}",
                'footer_text' => 'If payment has already been made, please upload your session reference.',
            ],
            [
                'name' => 'Payment Confirmed Notification',
                'type' => DocumentTemplate::TYPE_CUSTOMER_NOTIFICATION,
                'style' => 'minimal',
                'is_default' => true,
                'email_subject' => 'Payment Received ({{amount}}) — Receipt {{receipt_number}}',
                'body_template' => "Hello {{customer_name}},\n\nWe have confirmed your payment of {{amount}} toward invoice {{invoice_number}}.\n\nReceipt Reference: {{receipt_number}}\nRemaining Balance: {{amount_due}}\n\nThank you for your prompt settlement,\n{{business_name}}",
                'footer_text' => 'Automated confirmation from {{business_name}}.',
            ],
        ];

        $needsAny = array_diff(DocumentTemplate::TYPES, $existingTypes);
        if ($needsAny === []) {
            return;
        }

        foreach ($defaults as $def) {
            if (in_array($def['type'], $existingTypes, true)) {
                continue;
            }

            $business->documentTemplates()->create([
                'primary_color' => $business->brand_color ?: '#1B212D',
                'accent_color' => $business->accent_color ?: '#C8EE44',
                'show_logo' => true,
                'show_business_details' => true,
                'show_tax_breakdown' => true,
                'show_payment_instructions' => true,
                ...$def,
            ]);
        }
    }

    public function defaultForType(Business $business, string $type): DocumentTemplate
    {
        $this->ensureDefaultTemplates($business);

        return $business->documentTemplates()
            ->where('type', $type)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->firstOrFail();
    }

    public function setDefault(DocumentTemplate $template): DocumentTemplate
    {
        return DB::transaction(function () use ($template) {
            DocumentTemplate::where('business_id', $template->business_id)
                ->where('type', $template->type)
                ->where('id', '!=', $template->id)
                ->update(['is_default' => false]);

            $template->update(['is_default' => true]);

            return $template->fresh();
        });
    }

    public function duplicate(DocumentTemplate $source): DocumentTemplate
    {
        $copy = $source->replicate(['is_default']);
        $copy->name = mb_substr($source->name.' (Copy)', 0, 120);
        $copy->is_default = false;
        $copy->save();

        return $copy->fresh();
    }

    /**
     * @return array<string, string>
     */
    public function resolveVariables(
        Business $business,
        ?Invoice $invoice = null,
        ?Payment $payment = null,
        string $frontendBaseUrl = 'http://localhost:5173'
    ): array {
        if (! $invoice) {
            return [
                '{{customer_name}}' => 'EkoPrime Supermarket Ltd',
                '{{business_name}}' => $business->name,
                '{{invoice_number}}' => ($business->invoice_prefix ?: 'INV').'-2026-0001',
                '{{receipt_number}}' => 'RCT-00001',
                '{{amount}}' => '₦1,660,500.00',
                '{{amount_due}}' => '₦1,660,500.00',
                '{{total_amount}}' => '₦1,660,500.00',
                '{{due_date}}' => now()->addDays(14)->format('d M Y'),
                '{{issue_date}}' => now()->format('d M Y'),
                '{{payment_link}}' => rtrim($frontendBaseUrl, '/').'/i/sample-preview',
                '{{receipt_link}}' => rtrim($frontendBaseUrl, '/').'/r/sample-receipt',
                '{{bank_name}}' => $business->bank_name ?: 'GTBank',
                '{{account_number}}' => $business->account_number ?: '0123456789',
            ];
        }

        $invoice->loadMissing(['customer', 'business']);
        $payment?->loadMissing('receipt');
        $receipt = $payment?->receipt;

        return [
            '{{customer_name}}' => (string) ($invoice->customer?->company_name ?: $invoice->customer?->name ?: 'Customer'),
            '{{business_name}}' => (string) $business->name,
            '{{invoice_number}}' => (string) $invoice->invoice_number,
            '{{receipt_number}}' => $receipt?->receipt_number
                ?? ($payment ? 'RCT-'.str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT) : 'RCT-00000'),
            '{{amount}}' => Money::formatNaira($payment ? $payment->amount_kobo : $invoice->net_payable_kobo),
            '{{amount_due}}' => Money::formatNaira($receipt ? $receipt->outstanding_balance_kobo : $invoice->balance_kobo),
            '{{total_amount}}' => Money::formatNaira($invoice->net_payable_kobo),
            '{{due_date}}' => $invoice->due_date?->format('d M Y') ?? '—',
            '{{issue_date}}' => $invoice->issue_date?->format('d M Y') ?? '—',
            '{{payment_link}}' => rtrim($frontendBaseUrl, '/').'/i/'.$invoice->public_token,
            '{{receipt_link}}' => $receipt
                ? rtrim($frontendBaseUrl, '/').'/r/'.$receipt->public_token
                : rtrim($frontendBaseUrl, '/').'/i/'.$invoice->public_token,
            '{{bank_name}}' => (string) ($business->bank_name ?: '—'),
            '{{account_number}}' => (string) ($business->account_number ?: '—'),
        ];
    }

    /**
     * Render plain text safely (strips HTML tags so raw scripts cannot be injected).
     *
     * @param  array<string, string>  $variables
     */
    public function renderPlainText(string $template, array $variables): string
    {
        $sanitizedVars = array_map(
            fn (string $v) => strip_tags($v),
            $variables
        );

        return strip_tags(strtr($template, $sanitizedVars));
    }

    /**
     * Render safe HTML email body: escapes HTML in BOTH template text and variable values before line-break formatting.
     *
     * @param  array<string, string>  $variables
     */
    public function renderSafeHtml(string $template, array $variables): string
    {
        $escapedTemplate = htmlspecialchars($template, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedVars = [];
        foreach ($variables as $token => $value) {
            $escapedVars[$token] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return nl2br(strtr($escapedTemplate, $escapedVars), false);
    }
}
