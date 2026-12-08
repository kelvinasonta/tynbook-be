<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeProfile extends TenantModel
{
    use SoftDeletes;

    protected $table = 'employee_profiles';

    protected $fillable = [
        'user_id',
        'department_id',
        'job_title',
        'employee_code',
        'employment_type',
        'base_salary_kobo',
        'housing_allowance_kobo',
        'transport_allowance_kobo',
        'other_allowance_kobo',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
        'tax_id',
        'pension_pin',
        'paye_enabled',
        'pension_enabled',
        'nhf_enabled',
        'phone',
        'joined_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'date:Y-m-d',
            'base_salary_kobo' => 'integer',
            'housing_allowance_kobo' => 'integer',
            'transport_allowance_kobo' => 'integer',
            'other_allowance_kobo' => 'integer',
            'paye_enabled' => 'boolean',
            'pension_enabled' => 'boolean',
            'nhf_enabled' => 'boolean',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
}
