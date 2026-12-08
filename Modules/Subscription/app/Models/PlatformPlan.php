<?php

namespace Modules\Subscription\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformPlan extends Model
{
    protected $fillable = [
        'plan_key',
        'name',
        'price_kobo',
        'monthly_invoices_limit',
        'team_members_limit',
        'modules',
        'features',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price_kobo' => 'integer',
            'monthly_invoices_limit' => 'integer',
            'team_members_limit' => 'integer',
            'modules' => 'array',
            'features' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
