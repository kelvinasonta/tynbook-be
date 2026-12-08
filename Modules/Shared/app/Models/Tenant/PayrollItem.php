<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollItem extends TenantModel
{
    protected $table = 'payroll_items';

    protected $fillable = [
        'payroll_run_id',
        'user_id',
        'employee_name',
        'employee_code',
        'job_title',
        'base_salary_kobo',
        'allowances_kobo',
        'bonus_kobo',
        'gross_pay_kobo',
        'paye_tax_kobo',
        'pension_employee_kobo',
        'pension_employer_kobo',
        'nhf_kobo',
        'other_deductions_kobo',
        'total_deductions_kobo',
        'net_pay_kobo',
        'bank_name',
        'bank_account_number',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'base_salary_kobo' => 'integer',
            'allowances_kobo' => 'integer',
            'bonus_kobo' => 'integer',
            'gross_pay_kobo' => 'integer',
            'paye_tax_kobo' => 'integer',
            'pension_employee_kobo' => 'integer',
            'pension_employer_kobo' => 'integer',
            'nhf_kobo' => 'integer',
            'other_deductions_kobo' => 'integer',
            'total_deductions_kobo' => 'integer',
            'net_pay_kobo' => 'integer',
        ];
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }
}
