<?php

namespace Modules\Shared\Models;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantBackup extends Model
{
    use HasPublicUuid;
    protected $fillable = [
        'business_id',
        'created_by',
        'driver',
        'disk_path',
        'size_bytes',
        'tables_count',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'tables_count' => 'integer',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
