# Tynbook Backend API

Modular Laravel backend powering **Tynbook** — multi-tenant business OS, invoicing, receivables, and workspace management.

## Architecture

- **Framework**: Laravel (PHP 8.4) with Sanctum API authentication
- **Modular Domains (`Modules/`)**:
  - `Auth` — login, registration, OAuth, rate limiting, Sanctum token issuance (`RequestContextData`), `UserResource`
  - `Workspace` — businesses/organizations, RBAC roles & permissions, onboarding, `BusinessResource`
  - `Receivables` — customers, invoices, quotes, payments, receipts, Paystack webhooks
  - `Shared` — `DomainException` base error handling, `AuditLogger`, `FeatureFlagService`, `TenantDatabaseManager`
- **Multi-Tenant Isolation**: Per-business isolated databases (`db_{workspace}_{7chars}`) supporting MySQL, PostgreSQL, and SQLite.

## Local Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

## Tenant Commands

```bash
php artisan tynbook:tenants-provision
php artisan tynbook:tenants-migrate
php artisan tynbook:tenants-backup
```

## Testing

```bash
php artisan test
```

## License, Contributions & Security

**Tynbook** is proprietary source-available software owned and operated by **Keviloq**. Public visibility of this repository does not grant permission to deploy, host, or use Tynbook in any production, commercial, or organizational setting.

- **License:** You may view this code on GitHub and clone it strictly for private, local evaluation or Pull Request preparation under the terms of the [LICENSE](./LICENSE). All other uses and distributions are prohibited.
- **Contributions:** By submitting an issue, suggestion, or Pull Request, you agree to the inbound commercial license grant in [CONTRIBUTING.md](./CONTRIBUTING.md).
- **Security:** Do not open public issues for security vulnerabilities. Report them privately in accordance with [SECURITY.md](./SECURITY.md).
