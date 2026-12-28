<?php

namespace Modules\Notifications\Models;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChaserRule extends Model
{
    use HasFactory, HasPublicUuid;

    protected $fillable = [
        'business_id',
        'name',
        'event_type',
        'trigger_days_offset',
        'channel',
        'template_body',
        'whatsapp_template_name',
        'whatsapp_template_language',
        'is_active',
        'fallback_enabled',
        'fallback_after_hours',
        'fallback_channel',
        'bundle_overdue_statements',
        'use_adaptive_timing',
    ];

    protected function casts(): array
    {
        return [
            'trigger_days_offset' => 'integer',
            'is_active' => 'boolean',
            'fallback_enabled' => 'boolean',
            'fallback_after_hours' => 'integer',
            'bundle_overdue_statements' => 'boolean',
            'use_adaptive_timing' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ChaserLog::class);
    }
}
