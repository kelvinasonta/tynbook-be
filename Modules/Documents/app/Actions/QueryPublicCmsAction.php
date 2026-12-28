<?php

namespace Modules\Documents\Actions;

use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\CmsPage;
use Modules\Workspace\Models\PlatformAnnouncement;
use Modules\Workspace\Models\PlatformSetting;

class QueryPublicCmsAction
{
    /**
     * @return array<string, mixed>
     */
    public function pagesAndAnnouncements(string $audience = ''): array
    {
        $this->ensureDefaultPages();

        $pages = CmsPage::query()
            ->select(['id', 'slug', 'title', 'subtitle', 'content', 'metadata', 'updated_at'])
            ->where('is_published', true)
            ->orderBy('id')
            ->get();

        $audience = trim($audience);

        $announcements = PlatformAnnouncement::query()
            ->select(['id', 'title', 'body', 'audience', 'severity', 'published_at', 'expires_at'])
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->whereNull('published_at')->orWhere('published_at', '<=', now());
            })
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->when($audience !== '', fn ($q) => $q->whereIn('audience', ['all', $audience]))
            ->latest('published_at')
            ->latest('id')
            ->get();

        $maintenanceSetting = PlatformSetting::where('key', 'maintenance_mode')->first();
        $brand = PlatformBrand::get();
        $brandName = $brand['site_name'];

        return [
            'pages' => $pages,
            'announcements' => $announcements,
            'brand' => $brand,
            'maintenance_mode' => [
                'enabled' => (bool) ($maintenanceSetting?->value['enabled'] ?? false),
                'message' => (string) ($maintenanceSetting?->value['message'] ?? "{$brandName} Business OS is undergoing scheduled maintenance. Please try again shortly."),
            ],
        ];
    }

    public function findPublishedPage(string $slug): CmsPage
    {
        $this->ensureDefaultPages();

        $page = CmsPage::query()
            ->select(['id', 'slug', 'title', 'subtitle', 'content', 'metadata', 'updated_at'])
            ->where('slug', $slug)
            ->where('is_published', true)
            ->first();

        abort_if(! $page, 404, 'CMS page not found.');

        return $page;
    }

    public function ensureDefaultPages(): void
    {
        if (CmsPage::query()->exists()) {
            return;
        }

        $brandName = PlatformBrand::name();

        $defaults = [
            [
                'slug' => 'welcome',
                'title' => "{$brandName} Business OS",
                'subtitle' => 'Automated invoicing, receivables, Nigerian tax readiness, and modular operations for growing teams.',
                'content' => "{$brandName} Business OS unifies invoicing, automated WhatsApp/SMS/Email payment chasers, Paystack reconciliation, VAT & WHT tax reporting, CRM, and tenant-isolated business operations in one Nigerian-first platform.\n\nCreate your workspace in seconds, customize branded PDF invoices & receipts, and keep every customer account crystal clear.",
                'metadata' => [
                    'badge' => 'Built for Nigerian SMEs & Enterprises',
                    'primary_cta' => 'Start Free Workspace',
                ],
                'is_published' => true,
            ],
            [
                'slug' => 'pricing',
                'title' => 'Transparent Pricing in Naira',
                'subtitle' => 'Start on Starter for ₦0/month and upgrade only when your team and volume scale.',
                'content' => "Starter (₦0/month): Up to 100 invoices/month, up to 50 customers, 1 workspace seat, 1 GB Document Vault, branded PDFs, and automated payment reminders.\n\nBusiness / Growth (₦15,000/month): Up to 500 invoices/month, unlimited customers, up to 5 team members with custom RBAC, 10 GB Document Vault, recurring billing, and Paystack webhook reconciliation.\n\nEnterprise (₦45,000/month): Unlimited invoices & seats, up to 5 multi-org workspaces, 50 GB Document Vault, VAT/WHT tax reports, e-invoice readiness, and priority platform support.",
                'metadata' => [
                    'currency' => 'NGN',
                    'plans' => [
                        ['key' => 'starter', 'name' => 'Starter', 'price_ngn' => 0],
                        ['key' => 'business', 'name' => 'Business', 'price_ngn' => 15000],
                        ['key' => 'enterprise', 'name' => 'Enterprise', 'price_ngn' => 45000],
                    ],
                ],
                'is_published' => true,
            ],
        ];

        foreach ($defaults as $item) {
            CmsPage::firstOrCreate(
                ['slug' => $item['slug']],
                $item
            );
        }
    }
}
