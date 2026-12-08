<?php

namespace Modules\Shared\Services;

class PermissionCatalog
{
    /**
     * @return list<array{group: string, label: string, description: string, permissions: list<array{key: string, action: string, label: string}>}>
     */
    public static function catalog(): array
    {
        return [
            [
                'group' => 'dashboard',
                'label' => 'Dashboard',
                'description' => 'Receivables overview, debtor aging summary, and priority queue.',
                'permissions' => [
                    ['key' => 'dashboard.view', 'action' => 'view', 'label' => 'View dashboard & aging KPIs'],
                ],
            ],
            [
                'group' => 'customers',
                'label' => 'Customers',
                'description' => 'Client directory, billing contacts, payment terms, and credit limit guardrails.',
                'permissions' => [
                    ['key' => 'customers.view', 'action' => 'view', 'label' => 'View customers'],
                    ['key' => 'customers.create', 'action' => 'create', 'label' => 'Create customers'],
                    ['key' => 'customers.edit', 'action' => 'edit', 'label' => 'Edit customers'],
                    ['key' => 'customers.credit_override', 'action' => 'manage', 'label' => 'Override customer credit limits with reason'],
                    ['key' => 'customers.delete', 'action' => 'delete', 'label' => 'Delete customers'],
                    ['key' => 'customers.export', 'action' => 'export', 'label' => 'Export customer ledger'],
                ],
            ],
            [
                'group' => 'invoices',
                'label' => 'Invoices',
                'description' => 'VAT/WHT invoicing, sending, disputes, credit notes, and voiding.',
                'permissions' => [
                    ['key' => 'invoices.view', 'action' => 'view', 'label' => 'View invoices'],
                    ['key' => 'invoices.create', 'action' => 'create', 'label' => 'Create invoices'],
                    ['key' => 'invoices.edit', 'action' => 'edit', 'label' => 'Edit disputes & WHT notes'],
                    ['key' => 'invoices.delete', 'action' => 'delete', 'label' => 'Void invoices'],
                    ['key' => 'invoices.send', 'action' => 'send', 'label' => 'Send invoices & WhatsApp links'],
                    ['key' => 'invoices.approve', 'action' => 'approve', 'label' => 'Approve invoices'],
                    ['key' => 'invoices.export', 'action' => 'export', 'label' => 'Export invoices CSV'],
                ],
            ],
            [
                'group' => 'quotes',
                'label' => 'Quotes',
                'description' => 'Draft proformas and converting estimates into active invoices.',
                'permissions' => [
                    ['key' => 'quotes.view', 'action' => 'view', 'label' => 'View quotes'],
                    ['key' => 'quotes.create', 'action' => 'create', 'label' => 'Create draft quotes'],
                    ['key' => 'quotes.edit', 'action' => 'edit', 'label' => 'Edit quotes'],
                    ['key' => 'quotes.delete', 'action' => 'delete', 'label' => 'Delete / void quotes'],
                    ['key' => 'quotes.send', 'action' => 'send', 'label' => 'Send & convert quotes'],
                    ['key' => 'quotes.approve', 'action' => 'approve', 'label' => 'Approve quotes'],
                ],
            ],
            [
                'group' => 'receipts',
                'label' => 'Receipts',
                'description' => 'Confirmed official payment receipts and PDF printing.',
                'permissions' => [
                    ['key' => 'receipts.view', 'action' => 'view', 'label' => 'View confirmed receipts'],
                    ['key' => 'receipts.export', 'action' => 'export', 'label' => 'Print / export receipts'],
                ],
            ],
            [
                'group' => 'payments',
                'label' => 'Payments',
                'description' => 'Recording settlements and verifying customer bank transfer proofs.',
                'permissions' => [
                    ['key' => 'payments.view', 'action' => 'view', 'label' => 'View payments ledger'],
                    ['key' => 'payments.create', 'action' => 'create', 'label' => 'Record manual payments'],
                    ['key' => 'payments.approve', 'action' => 'approve', 'label' => 'Confirm or reject transfer proofs'],
                    ['key' => 'payments.export', 'action' => 'export', 'label' => 'Export payments'],
                ],
            ],
            [
                'group' => 'reports',
                'label' => 'Reports',
                'description' => 'Financial aging, VAT/WHT compliance, and payment channel analytics.',
                'permissions' => [
                    ['key' => 'reports.view', 'action' => 'view', 'label' => 'View financial reports'],
                    ['key' => 'reports.export', 'action' => 'export', 'label' => 'Export accountant reports'],
                ],
            ],
            [
                'group' => 'team',
                'label' => 'Team Management',
                'description' => 'Invitations, member status, custom roles, and permission overrides.',
                'permissions' => [
                    ['key' => 'team.view', 'action' => 'view', 'label' => 'View team, roles & audit logs'],
                    ['key' => 'team.create', 'action' => 'create', 'label' => 'Invite members & resend invites'],
                    ['key' => 'team.edit', 'action' => 'edit', 'label' => 'Edit member roles'],
                    ['key' => 'team.delete', 'action' => 'delete', 'label' => 'Revoke invites & remove members'],
                    ['key' => 'team.manage', 'action' => 'manage', 'label' => 'Manage custom roles & permissions'],
                ],
            ],
            [
                'group' => 'templates',
                'label' => 'Templates',
                'description' => 'Automated WhatsApp, SMS, and Email chaser rules and triggers.',
                'permissions' => [
                    ['key' => 'templates.view', 'action' => 'view', 'label' => 'View chaser templates & logs'],
                    ['key' => 'templates.create', 'action' => 'create', 'label' => 'Create chaser templates'],
                    ['key' => 'templates.edit', 'action' => 'edit', 'label' => 'Toggle & edit templates'],
                    ['key' => 'templates.delete', 'action' => 'delete', 'label' => 'Delete templates'],
                    ['key' => 'templates.send', 'action' => 'send', 'label' => 'Trigger manual chaser runs'],
                ],
            ],
            [
                'group' => 'settings',
                'label' => 'Settings',
                'description' => 'Organization profile, logo, brand colors, and tax defaults.',
                'permissions' => [
                    ['key' => 'settings.view', 'action' => 'view', 'label' => 'View organization settings'],
                    ['key' => 'settings.edit', 'action' => 'edit', 'label' => 'Edit profile & tax defaults'],
                    ['key' => 'settings.manage', 'action' => 'manage', 'label' => 'Manage branding & payout accounts'],
                ],
            ],
            [
                'group' => 'integrations',
                'label' => 'Integrations',
                'description' => 'Paystack payment links, webhook secrets, and messaging channels.',
                'permissions' => [
                    ['key' => 'integrations.view', 'action' => 'view', 'label' => 'View integration settings'],
                    ['key' => 'integrations.manage', 'action' => 'manage', 'label' => 'Manage Paystack & channel keys'],
                ],
            ],
            [
                'group' => 'billing',
                'label' => 'Billing',
                'description' => 'SaaS subscription tiers, Paystack checkout, and plan history.',
                'permissions' => [
                    ['key' => 'billing.view', 'action' => 'view', 'label' => 'View plan usage & invoices'],
                    ['key' => 'billing.manage', 'action' => 'manage', 'label' => 'Upgrade or change subscription plan'],
                ],
            ],
            [
                'group' => 'expenses',
                'label' => 'Expenses & Reconciliation',
                'description' => 'Operating expenses, income entries, virtual accounts, and bank reconciliation.',
                'permissions' => [
                    ['key' => 'expenses.view', 'action' => 'view', 'label' => 'View expenses, income & bank transactions'],
                    ['key' => 'expenses.create', 'action' => 'create', 'label' => 'Create expenses & record bank entries'],
                    ['key' => 'expenses.edit', 'action' => 'edit', 'label' => 'Edit & reconcile transactions'],
                    ['key' => 'expenses.approve', 'action' => 'approve', 'label' => 'Approve expense payouts'],
                    ['key' => 'expenses.delete', 'action' => 'delete', 'label' => 'Delete draft expenses'],
                ],
            ],
            [
                'group' => 'crm',
                'label' => 'CRM & Pipeline',
                'description' => 'Leads, prospects, sales deals pipeline, and customer follow-up activities.',
                'permissions' => [
                    ['key' => 'crm.view', 'action' => 'view', 'label' => 'View leads, deals & timelines'],
                    ['key' => 'crm.create', 'action' => 'create', 'label' => 'Create leads, deals & activities'],
                    ['key' => 'crm.edit', 'action' => 'edit', 'label' => 'Move pipeline stages & convert leads'],
                    ['key' => 'crm.delete', 'action' => 'delete', 'label' => 'Delete leads or deals'],
                ],
            ],
            [
                'group' => 'orders',
                'label' => 'Sales Orders',
                'description' => 'Order processing, fulfilment, and converting orders into formal invoices.',
                'permissions' => [
                    ['key' => 'orders.view', 'action' => 'view', 'label' => 'View sales orders'],
                    ['key' => 'orders.create', 'action' => 'create', 'label' => 'Create sales orders'],
                    ['key' => 'orders.edit', 'action' => 'edit', 'label' => 'Fulfil & update sales orders'],
                    ['key' => 'orders.approve', 'action' => 'approve', 'label' => 'Approve & convert sales orders'],
                ],
            ],
            [
                'group' => 'inventory',
                'label' => 'Inventory & Procurement',
                'description' => 'Warehouses, stock levels, movements, transfers, cycle counts, suppliers, and purchase orders.',
                'permissions' => [
                    ['key' => 'inventory.view', 'action' => 'view', 'label' => 'View warehouses, stock & POs'],
                    ['key' => 'inventory.create', 'action' => 'create', 'label' => 'Create items, suppliers & POs'],
                    ['key' => 'inventory.edit', 'action' => 'edit', 'label' => 'Adjust stock & receive goods'],
                    ['key' => 'inventory.manage', 'action' => 'manage', 'label' => 'Manage warehouses & inventory settings'],
                    ['key' => 'inventory.manage_items', 'action' => 'manage_items', 'label' => 'Manage SKUs, kits, UoMs & reorder rules'],
                    ['key' => 'inventory.adjust_stock', 'action' => 'adjust_stock', 'label' => 'Post stock adjustments & reason codes'],
                    ['key' => 'inventory.approve_counts', 'action' => 'approve_counts', 'label' => 'Approve cycle counts & stock takes'],
                    ['key' => 'inventory.transfer', 'action' => 'transfer', 'label' => 'Create & receive inter-warehouse transfers'],
                    ['key' => 'purchase_orders.approve', 'action' => 'po_approve', 'label' => 'Approve purchase orders'],
                    ['key' => 'purchase_orders.receive', 'action' => 'po_receive', 'label' => 'Receive goods against purchase orders'],
                ],
            ],
            [
                'group' => 'operations',
                'label' => 'Workforce & Operations',
                'description' => 'Departments, employee profiles, projects, tasks, approvals, notes & announcements.',
                'permissions' => [
                    ['key' => 'operations.view', 'action' => 'view', 'label' => 'View departments, projects & tasks'],
                    ['key' => 'operations.create', 'action' => 'create', 'label' => 'Create tasks, projects & notes'],
                    ['key' => 'operations.edit', 'action' => 'edit', 'label' => 'Update tasks & project status'],
                    ['key' => 'operations.approve', 'action' => 'approve', 'label' => 'Review internal approval requests'],
                    ['key' => 'operations.manage', 'action' => 'manage', 'label' => 'Manage departments, staff profiles & announcements'],
                ],
            ],
            [
                'group' => 'payroll',
                'label' => 'Payroll & Compensation',
                'description' => 'Employee salaries, statutory PAYE/pension deductions, and payroll runs.',
                'permissions' => [
                    ['key' => 'payroll.view', 'action' => 'view', 'label' => 'View payroll runs & compensation'],
                    ['key' => 'payroll.create', 'action' => 'create', 'label' => 'Create & edit draft payroll runs'],
                    ['key' => 'payroll.approve', 'action' => 'approve', 'label' => 'Approve payroll runs'],
                    ['key' => 'payroll.pay', 'action' => 'pay', 'label' => 'Mark payroll runs as paid & record expense'],
                ],
            ],
            [
                'group' => 'documents',
                'label' => 'Document Vault',
                'description' => 'Private company document storage, contracts, and compliance files.',
                'permissions' => [
                    ['key' => 'documents.view', 'action' => 'view', 'label' => 'View & download company documents'],
                    ['key' => 'documents.create', 'action' => 'create', 'label' => 'Upload company documents'],
                    ['key' => 'documents.delete', 'action' => 'delete', 'label' => 'Delete company documents'],
                ],
            ],
            [
                'group' => 'workflows',
                'label' => 'Workflows & Automation',
                'description' => 'Configurable trigger-condition-action business rules.',
                'permissions' => [
                    ['key' => 'workflows.view', 'action' => 'view', 'label' => 'View workflow rules & execution logs'],
                    ['key' => 'workflows.manage', 'action' => 'manage', 'label' => 'Create, toggle & trigger automation workflows'],
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function allKeys(): array
    {
        $keys = [];
        foreach (self::catalog() as $group) {
            foreach ($group['permissions'] as $perm) {
                $keys[] = $perm['key'];
            }
        }

        return $keys;
    }

    public static function isValidKey(string $key): bool
    {
        return in_array($key, self::allKeys(), true);
    }

    /**
     * @return list<array{slug: string, name: string, description: string, is_system: bool, permissions: list<string>}>
     */
    public static function defaultRoles(): array
    {
        $all = self::allKeys();

        return [
            [
                'slug' => 'owner',
                'name' => 'Owner',
                'description' => 'Unrestricted organization owner with full billing, team, and financial control.',
                'is_system' => true,
                'permissions' => $all,
            ],
            [
                'slug' => 'administrator',
                'name' => 'Administrator',
                'description' => 'Full operational, team, settings, and integration management without ownership transfer.',
                'is_system' => true,
                'permissions' => array_values(array_diff($all, ['billing.manage'])),
            ],
            [
                'slug' => 'manager',
                'name' => 'Manager',
                'description' => 'Oversees customers, invoices, quotes, payment approvals, and financial reports.',
                'is_system' => true,
                'permissions' => [
                    'dashboard.view',
                    'customers.view', 'customers.create', 'customers.edit', 'customers.export',
                    'invoices.view', 'invoices.create', 'invoices.edit', 'invoices.send', 'invoices.approve', 'invoices.export',
                    'quotes.view', 'quotes.create', 'quotes.edit', 'quotes.send', 'quotes.approve',
                    'receipts.view', 'receipts.export',
                    'payments.view', 'payments.create', 'payments.approve', 'payments.export',
                    'reports.view', 'reports.export',
                    'templates.view', 'templates.create', 'templates.edit', 'templates.send',
                    'team.view', 'settings.view', 'integrations.view',
                    'expenses.view', 'expenses.create', 'expenses.edit', 'expenses.approve',
                    'payroll.view', 'payroll.create', 'payroll.approve', 'payroll.pay',
                    'crm.view', 'crm.create', 'crm.edit',
                    'orders.view', 'orders.create', 'orders.edit', 'orders.approve',
                    'inventory.view', 'inventory.create', 'inventory.edit',
                    'inventory.manage_items', 'inventory.adjust_stock', 'inventory.approve_counts', 'inventory.transfer',
                    'purchase_orders.approve', 'purchase_orders.receive',
                    'operations.view', 'operations.create', 'operations.edit', 'operations.approve', 'operations.manage',
                    'payroll.view', 'payroll.create', 'payroll.approve', 'payroll.pay',
                    'documents.view', 'documents.create',
                    'workflows.view', 'workflows.manage',
                ],
            ],
            [
                'slug' => 'accountant',
                'name' => 'Accountant',
                'description' => 'Reconciles payments, tracks WHT credit notes, exports CSV ledgers, and reviews reports.',
                'is_system' => true,
                'permissions' => [
                    'dashboard.view',
                    'customers.view', 'customers.export',
                    'invoices.view', 'invoices.edit', 'invoices.approve', 'invoices.export',
                    'quotes.view',
                    'receipts.view', 'receipts.export',
                    'payments.view', 'payments.create', 'payments.approve', 'payments.export',
                    'reports.view', 'reports.export',
                    'expenses.view', 'expenses.create', 'expenses.edit', 'expenses.approve',
                    'payroll.view', 'payroll.create', 'payroll.approve', 'payroll.pay',
                    'documents.view', 'documents.create',
                    'billing.view', 'settings.view',
                ],
            ],
            [
                'slug' => 'finance',
                'name' => 'Finance',
                'description' => 'Handles billing, collections, transfer proof approvals, and automated chasers.',
                'is_system' => true,
                'permissions' => [
                    'dashboard.view',
                    'customers.view', 'customers.create', 'customers.edit', 'customers.credit_override',
                    'invoices.view', 'invoices.create', 'invoices.edit', 'invoices.delete', 'invoices.send', 'invoices.approve', 'invoices.export',
                    'quotes.view', 'quotes.create', 'quotes.edit', 'quotes.send', 'quotes.approve',
                    'receipts.view', 'receipts.export',
                    'payments.view', 'payments.create', 'payments.approve', 'payments.export',
                    'reports.view', 'reports.export',
                    'expenses.view', 'expenses.create', 'expenses.edit', 'expenses.approve',
                    'payroll.view', 'payroll.create', 'payroll.approve', 'payroll.pay',
                    'orders.view', 'documents.view',
                    'templates.view', 'templates.send',
                    'billing.view',
                ],
            ],
            [
                'slug' => 'sales',
                'name' => 'Sales',
                'description' => 'Manages clients, creates draft quotes, and sends customer invoices.',
                'is_system' => true,
                'permissions' => [
                    'dashboard.view',
                    'customers.view', 'customers.create', 'customers.edit',
                    'invoices.view', 'invoices.create', 'invoices.send',
                    'quotes.view', 'quotes.create', 'quotes.edit', 'quotes.send',
                    'crm.view', 'crm.create', 'crm.edit',
                    'orders.view', 'orders.create', 'orders.edit',
                    'inventory.view',
                    'operations.view', 'operations.create',
                    'receipts.view',
                    'templates.view',
                ],
            ],
            [
                'slug' => 'staff',
                'name' => 'Staff',
                'description' => 'Standard workspace member with view and drafting access.',
                'is_system' => true,
                'permissions' => [
                    'dashboard.view',
                    'customers.view', 'customers.create',
                    'invoices.view', 'invoices.create',
                    'quotes.view', 'quotes.create',
                    'crm.view', 'crm.create',
                    'orders.view',
                    'operations.view', 'operations.create', 'operations.edit',
                    'documents.view',
                    'receipts.view',
                    'payments.view',
                ],
            ],
        ];
    }
}
