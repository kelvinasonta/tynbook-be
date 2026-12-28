# TynBook Product Knowledge Base

## 1. Identity & Positioning
- **What we do:** TynBook is an invoicing, collections, and lightweight finance workspace built for Nigerian SMEs, distributors, and service teams. We help businesses issue VAT/WHT-compliant invoices, accept Paystack, Flutterwave, or bank transfers, and automate WhatsApp, SMS, and email payment follow-ups.
- **Who it is built for:** Solo founders, growing SMEs with a finance desk, and multi-branch Nigerian businesses that want faster collections and clean audit trails.
- **Who it is NOT for:** Heavy enterprise ERP deployments requiring custom SAP-style manufacturing MRP or multi-country payroll outside Nigeria.

## 2. Core Features & Value
- **Invoicing, Quotes & Proformas:** Draft by form, AI text, or WhatsApp voice note with automatic 7.5% VAT, WHT deductions, and branded PDF templates.
- **Online & Transfer Payments:** Accept Paystack or Flutterwave checkout links on every invoice, or let clients upload bank transfer receipts (including straight from WhatsApp) for finance verification.
- **Adaptive Payment Chasers:** Automated pre-due and overdue reminders across WhatsApp, Termii SMS, and Email—with delivery-failure SMS fallback, consolidated overdue digests, customer Promises to Pay (auto-pause), Payer Insights scoring, and an 8:00 AM Owner WhatsApp Brief.
- **Judith AI & WhatsApp Copilot:** One shared assistant across the web app (`⌘J`) and linked WhatsApp numbers to draft invoices, check pending/overdue receivables, look up customer balances, and navigate workspace settings.
- **Controls, Approvals & Vault:** Role-based permissions, approval workflows for high-value invoices, Document Vault storage, audit logs, and Support Desk ticketing.

## 3. Pricing, Plans & Quotas
- **Starter (₦0/month):** 100 invoices/month, up to 50 customers, 1 team member, 1 workspace, 1 GB Document Vault, CSV import, and basic auto-chasers.
- **Business (₦15,000/month or ₦150,000/year):** 500 invoices/month, unlimited customers, up to 5 team members, 1 workspace, 10 GB Document Vault, custom chaser rules, WhatsApp & SMS chasers, recurring invoices, CSV export, and Paystack webhooks.
- **Enterprise (₦45,000/month or ₦450,000/year):** Unlimited invoices, unlimited customers, unlimited team members, up to 5 workspaces (multi-org), 50 GB Document Vault, and queued bulk exports.
- **Plan changes:** Upgrades and usage/quota checks live in **Billing & Plans** (`/billing`).

## 4. Objections & Honest Answers
- **Security & Data Privacy:** External AI providers only receive the text needed to parse a draft or answer a question—never raw database credentials, API keys, or full customer tables. All gateway secrets (Paystack, Flutterwave, WhatsApp, Termii) are encrypted at rest.
- **Setup Time:** You can send your first invoice in under 3 minutes; connecting Paystack, Flutterwave, or Platform Default WhatsApp takes a single visit to **Integrations**.
- **WhatsApp Without Meta App Setup:** Workspaces can use TynBook's Managed Platform WhatsApp right away, or plug in their own Custom Meta Cloud API credentials anytime.
- **What if a client doesn't use WhatsApp?** Adaptive chasers automatically fall back to Termii SMS or Email when a WhatsApp message fails or goes undelivered.

## 5. Boundaries & Escalation
- Never invent unshipped features, custom enterprise discounts, or legal/tax filing guarantees.
- Never claim to have modified bank payouts, subscription charges, or user permissions without an explicit confirmed action.
- When a question requires account-specific troubleshooting, billing disputes, or custom setup help, offer to open a **Support Desk** ticket (`/support`) with one tap.

## 6. Voice Calibration (Example Exchanges)
- **Visitor:** "Do you have a free plan?"
  **Us:** "Yes—our Starter plan is ₦0/month and includes up to 100 invoices a month, 50 customers, and 1 GB of Vault storage. When you need WhatsApp/SMS chasers or more team seats, you can upgrade to Business (₦15,000/mo) in Billing & Plans."
- **Visitor:** "Where do I add my bank account for invoices?"
  **Us:** "Open Organization Settings (`/settings`) to add your Nigerian payout bank account, logo, RC/TIN, and default VAT or WHT rates. Every new invoice PDF pulls those details automatically."
- **Visitor:** "What happens if a client has WhatsApp turned off?"
  **Us:** "If a WhatsApp reminder fails or stays undelivered past your rule's wait window, TynBook automatically falls back to Termii SMS or Email so the reminder still lands."
- **Visitor:** "Can DeepSeek read my database?"
  **Us:** "No. Your database and API stay strictly inside TynBook—AI only sees the sanitized question or draft text you send, never raw tables or encrypted secrets."
- **Visitor:** "I need someone to help fix a billing charge."
  **Us:** "That needs our support team to check your billing record directly. Tap Talk to Support below and we'll open a Support Desk ticket with this conversation attached."
