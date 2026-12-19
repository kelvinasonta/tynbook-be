<?php

namespace Modules\Invoicing\Services;

use Modules\Shared\Services\Money;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Customers\Services\CreditLimitService;
use Modules\Documents\Services\PdfDocumentService;
use Modules\Documents\Services\DocumentTemplateService;

use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Invoicing\Jobs\GenerateRecurringInvoiceJob;
use Modules\Notifications\Mail\InvoiceEmailMail;
use Modules\Workspace\Models\Business;
use Modules\Notifications\Models\ChaserLog;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Auth\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class RecurringInvoiceService
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly CreditLimitService $creditLimits,
        private readonly DocumentTemplateService $templates,
        private readonly PdfDocumentService $pdfService,
        private readonly AuditLogger $audit,
        private readonly EntitlementService $entitlements,
    ) {}

    public function computeNextBillingDate(
        Carbon $currentBillingDate,
        string $frequency,
        ?int $customDays = null
    ): Carbon {
        $base = $currentBillingDate->copy()->startOfDay();

        return match ($frequency) {
            RecurringInvoice::FREQ_WEEKLY => $base->addWeek(),
            RecurringInvoice::FREQ_MONTHLY => $base->addMonthNoOverflow(),
            RecurringInvoice::FREQ_QUARTERLY => $base->addMonthsNoOverflow(3),
            RecurringInvoice::FREQ_YEARLY => $base->addYearNoOverflow(),
            RecurringInvoice::FREQ_CUSTOM => $base->addDays(max(1, $customDays ?? 30)),
            default => $base->addMonthNoOverflow(),
        };
    }

    public function billingPeriodKey(RecurringInvoice $schedule, Carbon $billingDate): string
    {
        return sprintf('%d:%s', $schedule->id, $billingDate->toDateString());
    }

    public function generateNextInvoice(
        RecurringInvoice $schedule,
        ?User $actor = null,
        ?string $frontendUrl = null,
        bool $forceNow = false
    ): ?Invoice {
        /** @var array{invoice: Invoice|null, created: bool, period_key: string|null} $outcome */
        $outcome = DB::transaction(function () use ($schedule, $actor, $forceNow): array {
            $locked = RecurringInvoice::where('id', $schedule->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RecurringInvoice::STATUS_ACTIVE) {
                return ['invoice' => null, 'created' => false, 'period_key' => null];
            }

            $billingDate = Carbon::parse($locked->next_billing_date)->startOfDay();
            $today = now()->startOfDay();

            if ($locked->end_date !== null && $billingDate->gt(Carbon::parse($locked->end_date)->startOfDay())) {
                $locked->update([
                    'status' => RecurringInvoice::STATUS_COMPLETED,
                ]);

                return ['invoice' => null, 'created' => false, 'period_key' => null];
            }

            if (! $forceNow && $billingDate->gt($today)) {
                return ['invoice' => null, 'created' => false, 'period_key' => null];
            }

            $periodKey = $this->billingPeriodKey($locked, $billingDate);

            $existing = Invoice::where('recurring_invoice_id', $locked->id)
                ->where('billing_period_key', $periodKey)
                ->first();

            if ($existing) {
                return ['invoice' => $existing, 'created' => false, 'period_key' => $periodKey];
            }

            $business = Business::where('id', $locked->business_id)->firstOrFail();
            $customer = Customer::where('id', $locked->customer_id)->firstOrFail();
            $effectiveActor = $actor ?? $business->owner;

            $payload = [
                'template_id' => $locked->template_id,
                'document_type' => Invoice::DOC_INVOICE,
                'issue_date' => $billingDate->toDateString(),
                'due_date' => $billingDate->copy()->addDays(max(1, (int) $locked->due_days))->toDateString(),
                'vat_rate' => $locked->vat_rate,
                'wht_rate' => $locked->wht_rate,
                'wht_category' => $locked->wht_category,
                'discount_type' => $locked->discount_type ?: 'none',
                'discount_value' => (float) ($locked->discount_value ?? 0),
                'discount_kobo' => (int) ($locked->discount_fixed_kobo ?? 0),
                'mark_sent' => true,
                'notes' => $locked->notes,
                'payment_instructions' => $locked->payment_instructions,
                'recurring_invoice_id' => $locked->id,
                'billing_period_key' => $periodKey,
                'items' => is_array($locked->items) ? $locked->items : [],
            ];

            $effectiveMode = $this->creditLimits->effectiveMode($business, $customer);
            if ($effectiveMode === CreditLimitService::MODE_WARN) {
                if ($effectiveActor && $this->creditLimits->canOverrideInMode($business, $effectiveActor, $effectiveMode)) {
                    $payload['credit_override'] = true;
                    $payload['credit_override_reason'] = 'Automated recurring billing (warn mode)';
                }
            } elseif ($effectiveMode === CreditLimitService::MODE_OWNER_APPROVAL) {
                $payload['request_owner_approval'] = true;
                $payload['credit_override_reason'] = 'Recurring billing exceeded customer credit limit; awaiting owner approval';
            }

            if (! $this->entitlements->canUseRecurringInvoices($business)) {
                $planName = (string) ($this->entitlements->planFor($business)['name'] ?? 'current');
                $locked->update([
                    'last_error' => "Recurring invoices are not available on your {$planName} plan.",
                ]);

                return ['invoice' => null, 'created' => false, 'period_key' => $periodKey];
            }

            if (! $this->entitlements->canCreateInvoice($business)) {
                $planName = (string) ($this->entitlements->planFor($business)['name'] ?? 'current');
                $locked->update([
                    'last_error' => "Monthly invoice limit reached on your {$planName} plan.",
                ]);

                return ['invoice' => null, 'created' => false, 'period_key' => $periodKey];
            }

            try {
                $invoice = $this->invoiceService->create($business, $customer, $payload, $effectiveActor);
            } catch (CreditLimitException $e) {
                $locked->update([
                    'last_error' => Str::limit($e->getMessage(), 500),
                ]);

                return ['invoice' => null, 'created' => false, 'period_key' => $periodKey];
            }

            $earlyDiscountDeadline = ($locked->early_discount_enabled && (int) $locked->early_discount_days > 0)
                ? $billingDate->copy()->addDays((int) $locked->early_discount_days)->toDateString()
                : null;

            $invoice->update([
                'recurring_invoice_id' => $locked->id,
                'billing_period_key' => $periodKey,
                'early_discount_enabled' => (bool) $locked->early_discount_enabled,
                'early_discount_rate' => (float) ($locked->early_discount_rate ?? 0),
                'early_discount_days' => (int) ($locked->early_discount_days ?? 0),
                'early_discount_deadline' => $earlyDiscountDeadline,
                'late_fee_enabled' => (bool) $locked->late_fee_enabled,
                'late_fee_type' => $locked->late_fee_type ?: 'percent',
                'late_fee_value' => (float) ($locked->late_fee_value ?? 0),
                'late_fee_fixed_kobo' => (int) ($locked->late_fee_fixed_kobo ?? 0),
                'late_fee_grace_days' => (int) ($locked->late_fee_grace_days ?? 0),
                'late_fee_max_kobo' => $locked->late_fee_max_kobo !== null ? (int) $locked->late_fee_max_kobo : null,
            ]);

            $nextBillingDate = $this->computeNextBillingDate(
                $billingDate,
                $locked->frequency,
                $locked->custom_interval_days
            );
            $isCompleted = $locked->end_date !== null
                && $nextBillingDate->gt(Carbon::parse($locked->end_date)->startOfDay());

            $scheduleUpdate = [
                'last_billed_at' => now(),
                'generated_count' => (int) $locked->generated_count + 1,
                'last_error' => null,
            ];

            if ($isCompleted) {
                $scheduleUpdate['status'] = RecurringInvoice::STATUS_COMPLETED;
            } else {
                $scheduleUpdate['next_billing_date'] = $nextBillingDate->toDateString();
            }

            $locked->update($scheduleUpdate);

            $this->audit->log($business, $effectiveActor, 'recurring_invoice.generated', $invoice, [
                'recurring_invoice_id' => $locked->id,
                'recurring_title' => $locked->title,
                'billing_period_key' => $periodKey,
                'invoice_number' => $invoice->invoice_number,
                'net_payable_kobo' => $invoice->net_payable_kobo,
            ]);

            return [
                'invoice' => $invoice->fresh(['customer', 'template', 'items', 'payments']),
                'created' => true,
                'period_key' => $periodKey,
            ];
        });

        $invoice = $outcome['invoice'];
        if (! $invoice) {
            return null;
        }

        if ($outcome['created'] && $outcome['period_key'] !== null) {
            $freshSchedule = $schedule->fresh();
            if ($freshSchedule && $freshSchedule->auto_send_email) {
                $this->deliverInvoiceEmail($freshSchedule, $invoice, $outcome['period_key'], $frontendUrl);
            }
        }

        return $invoice;
    }

    public function pause(RecurringInvoice $schedule, ?User $actor = null, ?string $ipAddress = null): RecurringInvoice
    {
        if ($schedule->status === RecurringInvoice::STATUS_PAUSED) {
            return $schedule->fresh(['customer', 'template']);
        }

        if ($schedule->status !== RecurringInvoice::STATUS_ACTIVE) {
            throw new InvalidArgumentException('Only active recurring schedules can be paused.');
        }

        $schedule->update([
            'status' => RecurringInvoice::STATUS_PAUSED,
            'paused_at' => now(),
        ]);

        $this->audit->log($schedule->business, $actor, 'recurring_invoice.paused', $schedule, [
            'title' => $schedule->title,
        ], $ipAddress);

        return $schedule->fresh(['customer', 'template']);
    }

    public function resume(RecurringInvoice $schedule, ?User $actor = null, ?string $ipAddress = null): RecurringInvoice
    {
        if ($schedule->status === RecurringInvoice::STATUS_ACTIVE) {
            return $schedule->fresh(['customer', 'template']);
        }

        if ($schedule->status !== RecurringInvoice::STATUS_PAUSED) {
            throw new InvalidArgumentException('Only paused recurring schedules can be resumed.');
        }

        if ($schedule->end_date !== null && Carbon::parse($schedule->next_billing_date)->startOfDay()->gt(Carbon::parse($schedule->end_date)->startOfDay())) {
            throw new InvalidArgumentException('Cannot resume a recurring schedule whose next billing date exceeds its end date.');
        }

        $schedule->update([
            'status' => RecurringInvoice::STATUS_ACTIVE,
            'paused_at' => null,
            'last_error' => null,
        ]);

        $this->audit->log($schedule->business, $actor, 'recurring_invoice.resumed', $schedule, [
            'title' => $schedule->title,
        ], $ipAddress);

        return $schedule->fresh(['customer', 'template']);
    }

    public function cancel(RecurringInvoice $schedule, ?User $actor = null, ?string $ipAddress = null): RecurringInvoice
    {
        if ($schedule->status === RecurringInvoice::STATUS_CANCELLED) {
            return $schedule->fresh(['customer', 'template']);
        }

        if ($schedule->status === RecurringInvoice::STATUS_COMPLETED) {
            throw new InvalidArgumentException('Completed recurring schedules cannot be cancelled.');
        }

        $schedule->update([
            'status' => RecurringInvoice::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);

        $this->audit->log($schedule->business, $actor, 'recurring_invoice.cancelled', $schedule, [
            'title' => $schedule->title,
        ], $ipAddress);

        return $schedule->fresh(['customer', 'template']);
    }

    public function runDueSchedules(?Business $business = null, ?string $frontendUrl = null, bool $sync = false): int
    {
        $today = now()->toDateString();

        $query = RecurringInvoice::query()
            ->where('status', RecurringInvoice::STATUS_ACTIVE)
            ->whereDate('next_billing_date', '<=', $today)
            ->orderBy('next_billing_date')
            ->orderBy('id');

        if ($business !== null) {
            $query->where('business_id', $business->id);
        }

        $schedules = $query->get();
        $processed = 0;

        foreach ($schedules as $schedule) {
            if ($sync) {
                $invoice = $this->generateNextInvoice($schedule, null, $frontendUrl);
                if ($invoice !== null) {
                    $processed++;
                }
            } else {
                GenerateRecurringInvoiceJob::dispatch($schedule->id, $frontendUrl);
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * Estimate subtotal, VAT, WHT, and net payable kobo for a recurring schedule template.
     *
     * @return array{subtotal_kobo: int, vat_kobo: int, wht_kobo: int, net_payable_kobo: int, monthly_equivalent_kobo: int}
     */
    public function estimateScheduleTotals(RecurringInvoice $schedule): array
    {
        $items = is_array($schedule->items) ? $schedule->items : [];
        $subtotalKobo = 0;
        $taxableGrossKobo = 0;
        $nonTaxableGrossKobo = 0;

        foreach ($items as $raw) {
            $qty = (float) ($raw['quantity'] ?? 0);
            $unitPrice = (int) ($raw['unit_price_kobo'] ?? 0);
            $grossLine = (int) round($qty * $unitPrice);
            $lineDiscount = min($grossLine, max(0, (int) ($raw['discount_kobo'] ?? 0)));
            $lineTotal = max(0, $grossLine - $lineDiscount);

            $subtotalKobo += $lineTotal;
            $treatment = (string) ($raw['tax_treatment'] ?? Invoice::TAX_TAXABLE);
            if ($treatment === Invoice::TAX_ZERO_RATED || $treatment === Invoice::TAX_EXEMPT) {
                $nonTaxableGrossKobo += $lineTotal;
            } else {
                $taxableGrossKobo += $lineTotal;
            }
        }

        $discountKobo = 0;
        $discountType = (string) ($schedule->discount_type ?? 'none');
        $discountValue = max(0.0, (float) ($schedule->discount_value ?? 0));
        $discountFixed = max(0, (int) ($schedule->discount_fixed_kobo ?? 0));

        if ($discountType === 'percent' && $discountValue > 0) {
            $discountKobo = min($subtotalKobo, Money::percentOf($subtotalKobo, min(100.0, $discountValue)));
        } elseif ($discountType === 'fixed') {
            $rawFixed = $discountFixed > 0 ? $discountFixed : (int) round($discountValue * 100);
            $discountKobo = min($subtotalKobo, max(0, $rawFixed));
        }

        $discountOnTaxable = $subtotalKobo > 0 && $discountKobo > 0
            ? min($taxableGrossKobo, (int) round($discountKobo * ($taxableGrossKobo / $subtotalKobo)))
            : 0;
        $discountOnNonTaxable = min($nonTaxableGrossKobo, max(0, $discountKobo - $discountOnTaxable));

        $taxableSubtotalKobo = max(0, $taxableGrossKobo - $discountOnTaxable);
        $nonTaxableSubtotalKobo = max(0, $nonTaxableGrossKobo - $discountOnNonTaxable);
        $discountedSubtotalKobo = $taxableSubtotalKobo + $nonTaxableSubtotalKobo;

        $vatKobo = Money::percentOf($taxableSubtotalKobo, (float) ($schedule->vat_rate ?? 0));
        $whtKobo = Money::percentOf($discountedSubtotalKobo, (float) ($schedule->wht_rate ?? 0));
        $netPayableKobo = max(0, $discountedSubtotalKobo + $vatKobo - $whtKobo);

        $monthlyEquivalent = match ($schedule->frequency) {
            RecurringInvoice::FREQ_WEEKLY => (int) round(($netPayableKobo * 52) / 12),
            RecurringInvoice::FREQ_MONTHLY => $netPayableKobo,
            RecurringInvoice::FREQ_QUARTERLY => (int) round($netPayableKobo / 3),
            RecurringInvoice::FREQ_YEARLY => (int) round($netPayableKobo / 12),
            RecurringInvoice::FREQ_CUSTOM => (int) round(($netPayableKobo * 30) / max(1, (int) ($schedule->custom_interval_days ?? 30))),
            default => $netPayableKobo,
        };

        return [
            'subtotal_kobo' => $subtotalKobo,
            'vat_kobo' => $vatKobo,
            'wht_kobo' => $whtKobo,
            'net_payable_kobo' => $netPayableKobo,
            'monthly_equivalent_kobo' => $monthlyEquivalent,
        ];
    }

    public function hydrateComputed(RecurringInvoice $schedule): RecurringInvoice
    {
        $estimates = $this->estimateScheduleTotals($schedule);
        $schedule->setAttribute('estimated_subtotal_kobo', $estimates['subtotal_kobo']);
        $schedule->setAttribute('estimated_vat_kobo', $estimates['vat_kobo']);
        $schedule->setAttribute('estimated_wht_kobo', $estimates['wht_kobo']);
        $schedule->setAttribute('estimated_net_payable_kobo', $estimates['net_payable_kobo']);
        $schedule->setAttribute('estimated_monthly_kobo', $estimates['monthly_equivalent_kobo']);

        return $schedule;
    }

    private function deliverInvoiceEmail(
        RecurringInvoice $schedule,
        Invoice $invoice,
        string $periodKey,
        ?string $frontendUrl = null
    ): void {
        if ($invoice->status === Invoice::STATUS_DRAFT || $invoice->credit_approval_status === Invoice::CREDIT_PENDING) {
            return;
        }

        $invoice->loadMissing(['customer', 'business', 'template', 'items']);
        $business = $invoice->business;
        $recipient = trim((string) ($invoice->customer?->email ?? ''));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $idempotencyKey = sprintf('recurring-delivery:%d:%s', $schedule->id, $periodKey);
        if (ChaserLog::where('business_id', $business->id)->where('idempotency_key', $idempotencyKey)->exists()) {
            return;
        }

        $baseUrl = $frontendUrl ?: (string) config('app.frontend_url', 'http://localhost:5173');
        $emailTpl = $this->templates->defaultForType($business, DocumentTemplate::TYPE_EMAIL);
        $vars = $this->templates->resolveVariables($business, $invoice, null, $baseUrl);

        $subject = $this->templates->renderPlainText(
            $emailTpl->email_subject ?: 'Invoice {{invoice_number}} from {{business_name}}',
            $vars
        );
        $bodyTemplate = $emailTpl->body_template ?: 'Hello {{customer_name}}, please find attached {{invoice_number}} for {{amount_due}}. View online: {{payment_link}}';
        $safeBody = $this->templates->renderSafeHtml($bodyTemplate, $vars);

        $mailStatus = ChaserLog::STATUS_SENT;
        $errorMessage = null;

        try {
            $pdfBytes = $this->pdfService->generateInvoicePdf($invoice);
            Mail::to($recipient)->send(new InvoiceEmailMail(
                $invoice,
                $subject,
                $safeBody,
                $pdfBytes,
                strtolower($invoice->invoice_number).'.pdf',
                'recurring_invoice_notice',
                ['billing_cycle' => ucfirst((string) ($schedule->frequency ?? 'recurring'))],
            ));
        } catch (Throwable $e) {
            $mailStatus = ChaserLog::STATUS_FAILED;
            $errorMessage = Str::limit($e->getMessage(), 200);
            $schedule->update([
                'last_error' => 'Email delivery failed: '.Str::limit($e->getMessage(), 300),
            ]);
        }

        ChaserLog::create([
            'business_id' => $business->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'chaser_rule_id' => null,
            'channel' => 'email',
            'event_type' => 'invoice_delivery',
            'idempotency_key' => $idempotencyKey,
            'recipient' => $recipient,
            'message_preview' => $subject,
            'status' => $mailStatus,
            'provider' => config('mail.default', 'smtp'),
            'error_message' => $errorMessage,
            'metadata' => [
                'recurring_invoice_id' => $schedule->id,
                'billing_period_key' => $periodKey,
            ],
            'sent_at' => now(),
        ]);
    }
}
