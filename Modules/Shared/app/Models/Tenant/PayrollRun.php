<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRun extends TenantModel
{
    protected $table = 'payroll_runs';

    protected $fillable = [
        'run_number',
        'period_start',
        'period_end',
        'pay_date',
        'status',
        'total_gross_kobo',
        'total_deductions_kobo',
        'total_paye_kobo',
        'total_pension_employee_kobo',
        'total_pension_employer_kobo',
        'total_net_kobo',
        'expense_id',
        'created_by',
        'approved_by',
        'approved_at',
        'paid_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'pay_date' => 'date:Y-m-d',
            'total_gross_kobo' => 'integer',
            'total_deductions_kobo' => 'integer',
            'total_paye_kobo' => 'integer',
            'total_pension_employee_kobo' => 'integer',
            'total_pension_employer_kobo' => 'integer',
            'total_net_kobo' => 'integer',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class, 'payroll_run_id');
    }
}
