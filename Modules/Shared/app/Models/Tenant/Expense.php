<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

class Expense extends TenantModel
{
    protected $table = 'expenses';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending_approval';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PAID = 'paid';

    protected $hidden = [
        'attachment_path',
    ];

    protected $fillable = [
        'expense_number',
        'entry_type',
        'title',
        'category',
        'vendor_name',
        'supplier_id',
        'customer_id',
        'is_billable',
        'billed_invoice_id',
        'department_id',
        'project_id',
        'amount_kobo',
        'tax_kobo',
        'wht_kobo',
        'wht_rate_bps',
        'expense_date',
        'due_date',
        'payment_method',
        'reference',
        'attachment_path',
        'attachment_name',
        'status',
        'approved_by',
        'approved_at',
        'paid_at',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'is_billable' => 'boolean',
            'billed_invoice_id' => 'integer',
            'amount_kobo' => 'integer',
            'tax_kobo' => 'integer',
            'wht_kobo' => 'integer',
            'wht_rate_bps' => 'integer',
            'expense_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }
}
