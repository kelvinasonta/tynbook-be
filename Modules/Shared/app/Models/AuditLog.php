<?php

namespace Modules\Shared\Models;

use Modules\Auth\Models\User;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Workspace\Models\Business;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    use HasFactory, HasPublicUuid;

    protected $hidden = [
        'business_id',
        'user_id',
        'subject_id',
    ];

    protected $fillable = [
        'business_id',
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'metadata',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
