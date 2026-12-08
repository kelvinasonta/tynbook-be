<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Models\Business;
use Modules\Documents\Services\DocumentTemplateService;

class OnboardingService
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
    ) {}

    /**
     * Supported workspace billing currencies (NGN default).
     *
     * @return array<int, array{code: string, symbol: string, label: string}>
     */
    public static function supportedCurrencies(): array
    {
        return [
            ['code' => 'NGN', 'symbol' => '₦', 'label' => 'Nigerian Naira (NGN)'],
            ['code' => 'USD', 'symbol' => '$', 'label' => 'US Dollar (USD)'],
            ['code' => 'GBP', 'symbol' => '£', 'label' => 'British Pound (GBP)'],
            ['code' => 'EUR', 'symbol' => '€', 'label' => 'Euro (EUR)'],
            ['code' => 'GHS', 'symbol' => '₵', 'label' => 'Ghanaian Cedi (GHS)'],
            ['code' => 'KES', 'symbol' => 'KSh', 'label' => 'Kenyan Shilling (KES)'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function statusPayload(Business $business): array
    {
        $this->templates->ensureDefaultTemplates($business);

        return $this->buildPayload($business->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPayload(Business $business): array
    {
        $state = is_array($business->onboarding_state) ? $business->onboarding_state : [];

        $invTemplates = $business->documentTemplates()
            ->where('type', 'invoice')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $recTemplates = $business->documentTemplates()
            ->where('type', 'receipt')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $membersCount = $business->users()->wherePivot('status', 'active')->count();
        $invitationsCount = $business->invitations()->count();
        $customersCount = $business->customers()->count();
        $invoicesCount = $business->invoices()->where('document_type', 'invoice')->count();
        $sentInvoicesCount = $business->invoices()
            ->where('document_type', 'invoice')
            ->where('status', '!=', 'draft')
            ->count();

        $hasBusinessInfo = ! empty($business->name)
            && ! empty($business->email)
            && ! empty($business->phone)
            && ! empty($business->address);
        $hasLogo = ! empty($business->logo_path) || ! empty($state['logo_skipped']);
        $hasCurrencyTax = ! empty($business->currency)
            && ! empty($business->invoice_prefix)
            && (! empty($state['currency_tax_done']) || $business->onboarding_completed_at !== null || $invoicesCount > 0);
        $hasBanking = ! empty($business->bank_name)
            && ! empty($business->account_number)
            && ! empty($business->account_name);
        $hasTemplates = $invTemplates->contains('is_default', true)
            && $recTemplates->contains('is_default', true)
            && (! empty($state['templates_done']) || $business->onboarding_completed_at !== null || $invoicesCount > 0);
        $hasTeam = $membersCount > 1 || $invitationsCount > 0 || ! empty($state['team_skipped']);
        $hasCustomer = $customersCount > 0;
        $hasInvoice = $sentInvoicesCount > 0 || $invoicesCount > 0;

        $steps = [
            ['key' => 'account', 'label' => 'Create business account', 'completed' => true],
            ['key' => 'business_info', 'label' => 'Enter business information', 'completed' => $hasBusinessInfo],
            ['key' => 'logo', 'label' => 'Upload company logo', 'completed' => $hasLogo, 'optional' => true],
            ['key' => 'currency_tax', 'label' => 'Set currency & tax settings', 'completed' => $hasCurrencyTax],
            ['key' => 'banking', 'label' => 'Add bank & payment details', 'completed' => $hasBanking],
            ['key' => 'templates', 'label' => 'Select invoice & receipt templates', 'completed' => $hasTemplates],
            ['key' => 'team', 'label' => 'Invite employees', 'completed' => $hasTeam, 'optional' => true],
            ['key' => 'customer', 'label' => 'Add first customer', 'completed' => $hasCustomer],
            ['key' => 'invoice', 'label' => 'Create & send first invoice', 'completed' => $hasInvoice],
        ];

        $completedCount = collect($steps)->where('completed', true)->count();
        $totalCount = count($steps);

        return [
            'business' => $business,
            'currencies' => self::supportedCurrencies(),
            'steps' => $steps,
            'completed_steps_count' => $completedCount,
            'total_steps_count' => $totalCount,
            'completion_percent' => (int) round(($completedCount / $totalCount) * 100),
            'onboarding_completed' => $business->onboarding_completed_at !== null,
            'onboarding_dismissed' => $business->onboarding_dismissed_at !== null,
            'onboarding_step' => $business->onboarding_step ?: 1,
            'invoice_templates' => $invTemplates,
            'receipt_templates' => $recTemplates,
            'counts' => [
                'members' => $membersCount,
                'invitations' => $invitationsCount,
                'customers' => $customersCount,
                'invoices' => $invoicesCount,
                'sent_invoices' => $sentInvoicesCount,
            ],
            'first_customer' => $business->customers()->orderBy('id')->first(),
            'latest_invoice' => $business->invoices()
                ->where('document_type', 'invoice')
                ->with('customer:id,name,company_name,email,phone')
                ->latest('id')
                ->first(),
        ];
    }
}
