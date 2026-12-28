<?php

namespace App\Services\Seo;

use App\Models\SeoPage;
use Illuminate\Support\Facades\Cache;
use Modules\Shared\Contracts\PublicBlogMetaContract;
use Modules\Shared\Services\PlatformBrand;

class SeoMetaService
{
    public const CACHE_KEY = 'platform:seo_pages:manifest:v1';

    /**
     * Private/app/tokenized paths that MUST NEVER be indexed by search engines.
     *
     * @var list<string>
     */
    private const NOINDEX_PREFIXES = [
        '/org',
        '/auth',
        '/login',
        '/forgot-password',
        '/reset-password',
        '/verify-email',
        '/invite',
        '/i/',
        '/c/',
        '/r/',
        '/admin',
        '/api',
    ];

    /**
     * Default SEO definitions for every public marketing route (brand tokens interpolated dynamically).
     *
     * @return list<array<string, mixed>>
     */
    public function defaultDefinitions(): array
    {
        return [
            [
                'route_key' => '/',
                'page_label' => 'Home / Landing Page',
                'meta_title' => '{{site_name}} — {{site_tagline}}',
                'meta_description' => 'Run invoicing, automated payment collection, Finance OS, and AI-powered business operations with {{site_name}}.',
                'meta_keywords' => ['invoicing software', 'business finance OS', 'automated collections', 'online receipts', 'accounting software'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 1.0,
                'sitemap_changefreq' => 'weekly',
                'structured_data_json' => [
                    '@context' => 'https://schema.org',
                    '@type' => 'SoftwareApplication',
                    'name' => '{{site_name}}',
                    'applicationCategory' => 'BusinessApplication',
                    'operatingSystem' => 'Web',
                    'description' => '{{site_tagline}}',
                ],
            ],
            [
                'route_key' => '/product',
                'page_label' => 'Product Overview',
                'meta_title' => 'Product Overview — {{site_name}}',
                'meta_description' => 'Explore {{site_name}} modules for invoicing, Finance OS, automated chasers, customer portals, and AI workspace assistance.',
                'meta_keywords' => ['product overview', 'invoicing platform', 'finance os', 'ai business copilot'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.9,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/product/:slug',
                'page_label' => 'Product Module Detail (Wildcard)',
                'meta_title' => 'Business Modules — {{site_name}}',
                'meta_description' => 'Discover modular billing, collections, finance, and automation tools built into {{site_name}}.',
                'meta_keywords' => ['business modules', 'invoicing', 'finance management', 'collections'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => false,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'monthly',
            ],
            [
                'route_key' => '/features',
                'page_label' => 'Features',
                'meta_title' => 'Features — {{site_name}}',
                'meta_description' => 'VAT & WHT invoicing, multi-gateway checkout, recurring schedules, bank reconciliation, approval workflows, and AI insights.',
                'meta_keywords' => ['invoice features', 'vat wht invoicing', 'recurring invoices', 'approval workflows'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.9,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/pricing',
                'page_label' => 'Pricing',
                'meta_title' => 'Pricing Plans — {{site_name}}',
                'meta_description' => 'Transparent plans for solo founders, growing teams, and multi-entity enterprises on {{site_name}}.',
                'meta_keywords' => ['invoicing pricing', 'accounting software pricing', 'business plan', 'enterprise billing'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.9,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/resources',
                'page_label' => 'Resources, Free Tools & Guides',
                'meta_title' => 'Resources, Free Tools & Guides — {{site_name}}',
                'meta_description' => '10 free Nigerian VAT/WHT, PDF invoice generator, NTA 2025 PAYE, 0% small company CIT, compliance calendar, and cashflow calculators on {{site_name}}.',
                'meta_keywords' => ['vat wht calculator nigeria', 'free invoice generator nigeria', 'paye calculator 2026', 'small company tax checker'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.85,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/blog',
                'page_label' => 'Blog Index',
                'meta_title' => 'Blog & Finance Insights — {{site_name}}',
                'meta_description' => 'Practical articles on Nigerian VAT & WHT invoicing, NTA 2025 tax readiness, WhatsApp collections, and finance operations from {{site_name}}.',
                'meta_keywords' => ['nigeria business blog', 'vat wht guides', 'invoicing tips', 'collections insights'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.9,
                'sitemap_changefreq' => 'daily',
            ],
            [
                'route_key' => '/blog/:slug',
                'page_label' => 'Blog Article Detail (Wildcard)',
                'meta_title' => 'Article — {{site_name}} Blog',
                'meta_description' => 'Read business finance, tax compliance, and collections guides published by {{site_name}}.',
                'meta_keywords' => ['nigeria tax guide', 'invoicing playbook', 'collections strategy'],
                'og_type' => 'article',
                'robots' => 'index, follow',
                'include_in_sitemap' => false,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools',
                'page_label' => 'Free Tools Hub',
                'meta_title' => 'Free Nigerian Tax & Cashflow Calculators — {{site_name}}',
                'meta_description' => 'Calculate 7.5% VAT & WHT, generate printable Naira PDF invoices, compute NTA 2025 PAYE & 0% CIT, and measure overdue invoice drag.',
                'meta_keywords' => ['free nigeria tax tools', 'vat wht calculator', 'paye calculator', 'invoice pdf generator'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.9,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/:slug',
                'page_label' => 'Free Tool Detail (Wildcard)',
                'meta_title' => 'Free Nigerian Business Calculators — {{site_name}}',
                'meta_description' => 'No-signup Nigerian VAT, WHT, PAYE, CIT, invoice PDF, and working-capital calculators powered by {{site_name}}.',
                'meta_keywords' => ['free business calculator', 'nigeria tax tools', 'vat wht paye calculator'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => false,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/vat-wht-calculator',
                'page_label' => 'VAT & WHT Calculator',
                'meta_title' => 'Free Nigerian 7.5% VAT & 2024 WHT Calculator — {{site_name}}',
                'meta_description' => 'Add or extract 7.5% VAT, apply sector WHT rates, check the ₦2M small-business exemption, and test the missing-TIN 2x WHT rule.',
                'meta_keywords' => ['vat calculator nigeria', 'wht calculator nigeria', '7.5% vat', '2024 wht regulations'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.85,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/free-invoice-generator',
                'page_label' => 'Free VAT Invoice Generator',
                'meta_title' => 'Free Nigerian VAT & WHT Invoice PDF Generator — {{site_name}}',
                'meta_description' => 'Create and print branded Naira invoices with TIN, NUBAN bank details, 7.5% VAT, and WHT credit deductions in seconds.',
                'meta_keywords' => ['free invoice generator nigeria', 'naira vat invoice pdf', 'wht invoice template'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.85,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/paye-calculator',
                'page_label' => '2026 PAYE Calculator',
                'meta_title' => 'NTA 2025 Nigeria PAYE & Rent Relief Calculator — {{site_name}}',
                'meta_description' => 'Calculate 2026 Nigerian PAYE, ₦800k tax-free band, 20% rent relief, 8% pension, and net monthly take-home salary.',
                'meta_keywords' => ['nigeria paye calculator 2026', 'nta 2025 paye', 'rent relief tax nigeria'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.85,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/bulk-paye',
                'page_label' => 'Bulk PAYE Schedule Builder',
                'meta_title' => 'Bulk Staff PAYE & Pension CSV Schedule Builder — {{site_name}}',
                'meta_description' => 'Compute monthly PAYE, pension, and net pay for multiple employees and export CSV schedules for State IRS filing.',
                'meta_keywords' => ['bulk paye calculator nigeria', 'paye schedule csv', 'pension schedule'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/small-company-tax-checker',
                'page_label' => 'Small Company 0% CIT Checker',
                'meta_title' => 'NTA 2025 Small Company 0% CIT & Dev Levy Checker — {{site_name}}',
                'meta_description' => 'Check whether your Nigerian business qualifies for 0% Corporate Income Tax and 0% Development Levy under NTA 2025 thresholds.',
                'meta_keywords' => ['small company 0% cit nigeria', 'nta 2025 tax exemption', 'development levy checker'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/compliance-calendar',
                'page_label' => 'Statutory Compliance Calendar',
                'meta_title' => 'Nigerian Tax & Remittance Compliance Calendar — {{site_name}}',
                'meta_description' => 'Live countdown to monthly PenCom pension (7th), State IRS PAYE (10th), and NRS VAT Form 002 & WHT (21st) deadlines.',
                'meta_keywords' => ['nigeria tax calendar', 'vat form 002 deadline', 'paye remittance deadline'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/cashflow-leak-calculator',
                'page_label' => 'Overdue Invoice Cost Calculator',
                'meta_title' => 'Late Invoice & Working-Capital Drag Calculator — {{site_name}}',
                'meta_description' => 'Measure how much Naira cash overdue B2B invoices cost your business and how much automated chasers recover.',
                'meta_keywords' => ['overdue invoice cost calculator', 'dso working capital nigeria', 'collections roi'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/fx-margin-calculator',
                'page_label' => 'FX Import Margin Calculator',
                'meta_title' => 'Naira FX Landed Cost & Gross Margin Calculator — {{site_name}}',
                'meta_description' => 'Convert USD/GBP/EUR supplier costs with clearing and FX fees to protect target Naira gross margins.',
                'meta_keywords' => ['naira fx margin calculator', 'import landed cost nigeria', 'pricing calculator'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/early-discount-calculator',
                'page_label' => 'Early-Payment Discount Checker',
                'meta_title' => 'Early-Payment Discount vs Bank Overdraft Calculator — {{site_name}}',
                'meta_description' => 'Compare offering early-settlement invoice discounts against Nigerian commercial overdraft interest rates.',
                'meta_keywords' => ['early payment discount calculator', 'working capital apr nigeria'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.75,
                'sitemap_changefreq' => 'weekly',
            ],
            [
                'route_key' => '/tools/credit-limit-calculator',
                'page_label' => 'B2B Credit Limit Estimator',
                'meta_title' => 'B2B Customer Credit Limit & Exposure Estimator — {{site_name}}',
                'meta_description' => 'Set safe Naira credit ceilings for wholesale and corporate clients based on order volume, margin, and DSO.',
                'meta_keywords' => ['b2b credit limit calculator', 'customer credit guardrail nigeria'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_changefreq' => 'weekly',
                'sitemap_priority' => 0.75,
            ],
            [
                'route_key' => '/about',
                'page_label' => 'About Us',
                'meta_title' => 'About {{site_name}}',
                'meta_description' => 'Learn about the mission behind {{site_name}} and how we build reliable financial operations software for modern businesses.',
                'meta_keywords' => ['about {{site_name}}', 'fintech company', 'business finance software'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
                'sitemap_changefreq' => 'monthly',
            ],
            [
                'route_key' => '/careers',
                'page_label' => 'Careers',
                'meta_title' => 'Careers at {{site_name}}',
                'meta_description' => 'Join the team building next-generation invoicing, payments, and finance infrastructure at {{site_name}}.',
                'meta_keywords' => ['careers', 'fintech jobs', 'engineering roles'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.7,
                'sitemap_changefreq' => 'monthly',
            ],
            [
                'route_key' => '/contact',
                'page_label' => 'Contact Us',
                'meta_title' => 'Contact {{site_name}}',
                'meta_description' => 'Reach the {{site_name}} team for sales inquiries, enterprise onboarding, partnerships, or customer support.',
                'meta_keywords' => ['contact {{site_name}}', 'sales inquiry', 'customer support'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.7,
                'sitemap_changefreq' => 'monthly',
            ],
            [
                'route_key' => '/security',
                'page_label' => 'Security',
                'meta_title' => 'Security & Tenant Isolation — {{site_name}}',
                'meta_description' => 'How {{site_name}} protects customer financial records with strict tenant isolation, encryption, RBAC, and audit trails.',
                'meta_keywords' => ['data security', 'tenant isolation', 'financial compliance', 'rbac'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.6,
                'sitemap_changefreq' => 'monthly',
            ],
            [
                'route_key' => '/privacy',
                'page_label' => 'Privacy Policy',
                'meta_title' => 'Privacy Policy — {{site_name}}',
                'meta_description' => 'Read how {{site_name}} collects, processes, and protects your business and customer data.',
                'meta_keywords' => ['privacy policy', 'data protection'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.4,
                'sitemap_changefreq' => 'yearly',
            ],
            [
                'route_key' => '/terms',
                'page_label' => 'Terms of Service',
                'meta_title' => 'Terms of Service — {{site_name}}',
                'meta_description' => 'Review the terms governing your use of the {{site_name}} platform and services.',
                'meta_keywords' => ['terms of service', 'user agreement'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.4,
                'sitemap_changefreq' => 'yearly',
            ],
            [
                'route_key' => '/cookies',
                'page_label' => 'Cookie Policy',
                'meta_title' => 'Cookie Policy — {{site_name}}',
                'meta_description' => 'Learn how {{site_name}} uses essential browser storage and cookies.',
                'meta_keywords' => ['cookie policy'],
                'og_type' => 'website',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.3,
                'sitemap_changefreq' => 'yearly',
            ],
        ];
    }

    /**
     * @return array{pages: list<array<string, mixed>>, missing_defaults: list<string>}
     */
    public function adminOverview(): array
    {
        $rows = SeoPage::query()->with('updater:id,name,email')->orderBy('route_key')->get();
        $existingKeys = $rows->pluck('route_key')->all();
        $missing = [];
        foreach ($this->defaultDefinitions() as $def) {
            if (! in_array($def['route_key'], $existingKeys, true)) {
                $missing[] = (string) $def['route_key'];
            }
        }

        return [
            'pages' => $rows->map(fn (SeoPage $page): array => $page->toArray())->values()->all(),
            'missing_defaults' => $missing,
        ];
    }

    /**
     * Cached public manifest of active SEO pages with brand variables interpolated.
     *
     * @return array{brand: array<string, string>, base_url: string, pages: array<string, array<string, mixed>>}
     */
    public function publicManifest(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            $brand = PlatformBrand::get();
            $baseUrl = $this->baseUrl();
            $pages = [];

            foreach (SeoPage::query()->where('is_active', true)->orderBy('route_key')->get() as $page) {
                $pages[$page->route_key] = $this->formatResolvedRecord($page->toArray(), $page->route_key, $brand, $baseUrl);
            }

            foreach ($this->defaultDefinitions() as $def) {
                $key = (string) $def['route_key'];
                if (! isset($pages[$key])) {
                    $pages[$key] = $this->formatResolvedRecord($def, $key, $brand, $baseUrl);
                }
            }

            return [
                'brand' => $brand,
                'base_url' => $baseUrl,
                'pages' => $pages,
            ];
        });
    }

    /**
     * Resolve effective SEO metadata for an incoming path (exact -> wildcard -> default -> noindex guard).
     *
     * @return array<string, mixed>
     */
    public function resolveForPath(string $rawPath): array
    {
        $normalized = SeoPage::normalizeRouteKey($rawPath);
        $manifest = $this->publicManifest();
        $brand = $manifest['brand'];
        $baseUrl = $manifest['base_url'];

        if ($this->isPrivateNoIndexPath($normalized)) {
            return [
                'route_key' => $normalized,
                'page_label' => $brand['site_name'],
                'meta_title' => $brand['site_name'],
                'meta_description' => $brand['site_tagline'],
                'meta_keywords' => [],
                'canonical_url' => null,
                'og_title' => $brand['site_name'],
                'og_description' => $brand['site_tagline'],
                'og_image_url' => null,
                'og_type' => 'website',
                'twitter_card' => 'summary',
                'robots' => 'noindex, nofollow',
                'structured_data_json' => null,
            ];
        }

        if (str_starts_with($normalized, '/blog/') && app()->bound(PublicBlogMetaContract::class)) {
            $slug = substr($normalized, strlen('/blog/'));
            $blogMeta = app(PublicBlogMetaContract::class)->resolvePostMeta($slug, $baseUrl);
            if ($blogMeta !== null) {
                return $blogMeta;
            }
        }

        if (isset($manifest['pages'][$normalized])) {
            return $manifest['pages'][$normalized];
        }

        // Match wildcard definitions such as /product/:slug
        foreach ($manifest['pages'] as $pattern => $record) {
            if (! str_contains($pattern, ':')) {
                continue;
            }
            $regex = '#^'.preg_replace('#:[a-zA-Z0-9_]+#', '[^/]+', preg_quote($pattern, '#')).'$#';
            if (preg_match($regex, $normalized) === 1) {
                $record['route_key'] = $normalized;
                $record['canonical_url'] = $baseUrl.$normalized;

                return $record;
            }
        }

        // Fallback to site default
        return [
            'route_key' => $normalized,
            'page_label' => $brand['site_name'],
            'meta_title' => "{$brand['site_name']} — {$brand['site_tagline']}",
            'meta_description' => $brand['site_tagline'],
            'meta_keywords' => [],
            'canonical_url' => $baseUrl.($normalized === '/' ? '' : $normalized),
            'og_title' => "{$brand['site_name']} — {$brand['site_tagline']}",
            'og_description' => $brand['site_tagline'],
            'og_image_url' => $this->toAbsoluteUrl(PlatformBrand::markUrl(), $baseUrl),
            'og_type' => 'website',
            'twitter_card' => 'summary_large_image',
            'robots' => 'index, follow',
            'structured_data_json' => null,
        ];
    }

    public function isPrivateNoIndexPath(string $normalizedPath): bool
    {
        foreach (self::NOINDEX_PREFIXES as $prefix) {
            $cleanPrefix = rtrim($prefix, '/');
            if ($normalizedPath === $cleanPrefix || str_starts_with($normalizedPath, $cleanPrefix.'/')) {
                return true;
            }
        }

        return false;
    }

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function baseUrl(): string
    {
        $publicUrl = trim((string) config('app.public_url', ''));
        if ($publicUrl !== '') {
            return rtrim($publicUrl, '/');
        }

        return rtrim((string) config('app.frontend_url', 'http://localhost'), '/');
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, string>  $brand
     * @return array<string, mixed>
     */
    private function formatResolvedRecord(array $raw, string $routeKey, array $brand, string $baseUrl): array
    {
        $title = $this->interpolate((string) ($raw['meta_title'] ?? $brand['site_name']), $brand);
        $description = $this->interpolate((string) ($raw['meta_description'] ?? $brand['site_tagline']), $brand);
        $ogTitle = $this->interpolate(! empty($raw['og_title']) ? (string) $raw['og_title'] : $title, $brand);
        $ogDescription = $this->interpolate(! empty($raw['og_description']) ? (string) $raw['og_description'] : $description, $brand);

        $keywords = [];
        if (is_array($raw['meta_keywords'] ?? null)) {
            foreach ($raw['meta_keywords'] as $kw) {
                $clean = trim($this->interpolate((string) $kw, $brand));
                if ($clean !== '') {
                    $keywords[] = $clean;
                }
            }
        }

        $canonicalPath = isset($raw['canonical_path']) && trim((string) $raw['canonical_path']) !== ''
            ? trim((string) $raw['canonical_path'])
            : $routeKey;
        $canonicalUrl = $this->toAbsoluteUrl($canonicalPath, $baseUrl);

        $ogImage = isset($raw['og_image_url']) && trim((string) $raw['og_image_url']) !== ''
            ? $this->toAbsoluteUrl(trim((string) $raw['og_image_url']), $baseUrl)
            : $this->toAbsoluteUrl(PlatformBrand::markUrl(), $baseUrl);

        $structuredData = is_array($raw['structured_data_json'] ?? null)
            ? $this->interpolateRecursive($raw['structured_data_json'], $brand)
            : null;

        return [
            'route_key' => $routeKey,
            'page_label' => $this->interpolate((string) ($raw['page_label'] ?? $title), $brand),
            'meta_title' => $title,
            'meta_description' => $description,
            'meta_keywords' => array_values(array_unique($keywords)),
            'canonical_url' => $canonicalUrl,
            'og_title' => $ogTitle,
            'og_description' => $ogDescription,
            'og_image_url' => $ogImage,
            'og_type' => (string) ($raw['og_type'] ?? 'website'),
            'twitter_card' => (string) ($raw['twitter_card'] ?? 'summary_large_image'),
            'robots' => (string) ($raw['robots'] ?? 'index, follow'),
            'structured_data_json' => $structuredData,
        ];
    }

    /**
     * @param  array<string, string>  $brand
     */
    private function interpolate(string $text, array $brand): string
    {
        return str_replace(
            ['{{site_name}}', '{{site_tagline}}', '{{support_email}}', '{{company_legal_name}}'],
            [$brand['site_name'], $brand['site_tagline'], $brand['support_email'], $brand['company_legal_name']],
            $text,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $brand
     * @return array<string, mixed>
     */
    private function interpolateRecursive(array $data, array $brand): array
    {
        $out = [];
        foreach ($data as $key => $val) {
            if (is_string($val)) {
                $out[$key] = $this->interpolate($val, $brand);
            } elseif (is_array($val)) {
                $out[$key] = $this->interpolateRecursive($val, $brand);
            } else {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    private function toAbsoluteUrl(string $pathOrUrl, string $baseUrl): string
    {
        if (str_starts_with($pathOrUrl, 'http://') || str_starts_with($pathOrUrl, 'https://')) {
            return $pathOrUrl;
        }
        if ($pathOrUrl === '/' || $pathOrUrl === '') {
            return $baseUrl;
        }

        return $baseUrl.'/'.ltrim($pathOrUrl, '/');
    }
}
