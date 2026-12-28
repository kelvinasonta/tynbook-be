<?php

namespace Modules\Blog\Actions;

use App\Services\Seo\SeoMetaService;
use Modules\Auth\Models\User;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Services\BlogService;
use Modules\Shared\Services\AuditLogger;

class SeedStarterBlogPostsAction
{
    public function __construct(
        private readonly BlogService $blogService,
        private readonly SeoMetaService $seoMeta,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{seeded_count: int, total_count: int}
     */
    public function execute(User $admin, ?string $ipAddress = null): array
    {
        $starters = [
            [
                'slug' => 'nigeria-2026-vat-and-wht-invoicing-guide',
                'title' => 'Nigeria 2026 Invoicing Guide: 7.5% VAT, WHT Credit Notes & Net Cash',
                'category' => 'Tax & Compliance',
                'author_name' => 'Tax & Compliance Desk',
                'reading_time_minutes' => 5,
                'excerpt' => 'Learn how to structure taxable vs. exempt line items, handle corporate 2%–10% WHT deductions, and avoid missing-TIN penalties when invoicing in Nigeria.',
                'content' => "## Why Corporate Invoices Get Short-Paid\nWhen invoicing Nigerian corporate or institutional clients, the amount hitting your bank account often differs from the gross total on your PDF because the buyer deducts Withholding Tax (WHT) at source.\n\n## Separating 7.5% VAT from WHT Deductions\n- Always calculate Output VAT (7.5% where applicable) on the taxable subtotal.\n- Never treat WHT deducted by your customer as a sales discount. Record it as a WHT Credit Receivable linked to your customer's TIN so your finance team can offset annual income tax.\n- Under the updated WHT regulations, include your valid TIN on every invoice to prevent the 2× double-deduction penalty and verify whether small-vendor exemptions (≤₦2,000,000/month) apply.\n\n## Practical Next Step\nRun your numbers on our free VAT & WHT Calculator before quoting, or automate per-line tax math directly inside {{site_name}}.",
                'meta_title' => 'Nigeria 2026 VAT & WHT Invoicing Guide — {{site_name}}',
                'meta_description' => 'Step-by-step Nigerian SME guide to 7.5% Output VAT, 2024 WHT credit notes, missing-TIN penalties, and accurate cash reconciliation.',
                'meta_keywords' => ['nigeria vat invoicing', 'wht credit note guide', '7.5% vat nigeria', 'missing tin wht penalty'],
            ],
            [
                'slug' => 'nta-2025-small-company-tax-and-paye-changes',
                'title' => 'NTA 2025 Explained: ₦800k Tax-Free PAYE, Rent Relief & 0% Small Company CIT',
                'category' => 'Tax & Compliance',
                'author_name' => 'Finance Editorial Team',
                'reading_time_minutes' => 6,
                'excerpt' => 'A founder-friendly summary of the Nigeria Tax Act 2025 thresholds covering ₦800,000 tax-free salary bands, 20% rent relief, and 0% CIT eligibility.',
                'content' => "## Key Shifts for Nigerian SMEs\nThe Nigeria Tax Act (NTA) 2025 reshapes both personal salary deductions (PAYE) and Corporate Income Tax exemptions.\n\n## 1. Personal Income Tax & Rent Relief\n- The first ₦800,000 of annual chargeable income is tax-free.\n- Consolidated Relief Allowance transitions to Rent Relief equal to 20% of annual rent paid, capped at ₦500,000 per year.\n- Statutory pension (8% employee / 10% employer) remains deductible before calculating PAYE brackets.\n\n## 2. Small Company 0% CIT & 4% Development Levy\nQualifying non-professional companies with annual turnover of ₦100,000,000 or less and fixed assets of ₦250,000,000 or less qualify for 0% Corporate Income Tax and 0% Development Levy—while still needing clean books and annual filings.\n\n## Test Your Numbers\nTry our free 2026 PAYE Calculator and Small Company 0% CIT Checker before month-end.",
                'meta_title' => 'NTA 2025 Small Company CIT & 2026 PAYE Guide — {{site_name}}',
                'meta_description' => 'Understand NTA 2025 ₦800k tax-free PAYE bands, 20% rent relief, and ≤₦100M small company 0% CIT exemption in Nigeria.',
                'meta_keywords' => ['nta 2025 nigeria', 'small company 0% cit', 'paye rent relief 2026'],
            ],
            [
                'slug' => 'how-whatsapp-payment-chasers-cut-overdue-invoices',
                'title' => 'How Automated WhatsApp & SMS Chasers Cut Overdue Receivables by 21+ Days',
                'category' => 'Collections & Cashflow',
                'author_name' => 'Revenue Operations Team',
                'reading_time_minutes' => 4,
                'excerpt' => 'Email reminders easily disappear into crowded inboxes. Structured WhatsApp & SMS follow-up waterfalls turn silent B2B buyers into predictable payers.',
                'content' => "## Why Email-Only Reminders Stall\nIn Nigeria and across West Africa, business owners read WhatsApp far faster than email threads. Waiting until an invoice is 30 days late before sending an awkward manual message creates working-capital strain.\n\n## Building a Polite 3-Step Chaser Waterfall\n1. Three days before due date: send a friendly WhatsApp link to the public payment portal with your bank NUBAN and Paystack button.\n2. On due date +3 days: follow up with line-item summary and one-click transfer proof upload.\n3. At +14 days: escalate cleanly via SMS fallback or flag the customer account for owner approval before extending new credit.\n\n## Track What Trapped Cash Costs You\nUse our Late Invoice Cost Calculator or enable automated chaser rules in {{site_name}}.",
                'meta_title' => 'Automated WhatsApp Invoice Chasers Guide — {{site_name}}',
                'meta_description' => 'Cut overdue B2B invoice days with polite automated WhatsApp and SMS chaser waterfalls plus zero-login transfer proof portals.',
                'meta_keywords' => ['whatsapp invoice reminders', 'debt collection nigeria', 'reduce overdue invoices'],
            ],
            [
                'slug' => 'maker-checker-approvals-for-growing-finance-teams',
                'title' => 'Maker-Checker Approvals: Stopping Invoice Errors & Unapproved Spending Without Slowing Down',
                'category' => 'Finance OS',
                'author_name' => 'Operations & Controls Team',
                'reading_time_minutes' => 4,
                'excerpt' => 'Practical threshold rules for separating invoice drafting, discount overrides, and expense approvals as your team grows past a solo founder.',
                'content' => "## Moving Beyond Informal WhatsApp Approvals\nOnce sales reps draft quotes and operations managers log vendor bills, approving transactions inside chat threads leads to unrecorded discounts, duplicate bills, and missing receipts.\n\n## Start Simple with Two Control Thresholds\n- Require secondary Finance or Owner review on quotes exceeding your standard discount cap or overriding customer credit limits.\n- Keep solo-founder accounts fast with single-step workflows, then switch on multi-stage approvals only when team seats expand.\n- Keep immutable before-and-after audit diffs on every approval so month-end and tax reviews take minutes instead of days.",
                'meta_title' => 'Maker-Checker Finance Approvals for Growing SMEs — {{site_name}}',
                'meta_description' => 'Prevent unapproved discounts and duplicate vendor bills with practical maker-checker approval thresholds and audit trails.',
                'meta_keywords' => ['maker checker approvals', 'expense approval workflow', 'sme internal controls'],
            ],
        ];

        $seeded = 0;
        foreach ($starters as $index => $item) {
            $record = BlogPost::firstOrCreate(
                ['slug' => $item['slug']],
                [
                    ...$item,
                    'is_published' => true,
                    'published_at' => now()->subDays($index * 2),
                    'updated_by' => $admin->id,
                ]
            );
            if ($record->wasRecentlyCreated) {
                $seeded++;
            }
        }

        $this->blogService->forgetCache();
        $this->seoMeta->forgetCache();

        $this->audit->log(null, $admin, 'admin.blog_starters_seeded', null, [
            'seeded_count' => $seeded,
        ], $ipAddress);

        return [
            'seeded_count' => $seeded,
            'total_count' => BlogPost::query()->count(),
        ];
    }
}
