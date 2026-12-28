<?php

namespace Modules\Assistant\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Auth\Models\User;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Modules\Workspace\Models\Business;

class CopilotSession extends Model
{
    use HasPublicUuid;

    public const CHANNEL_WEB = 'web';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const ACTOR_STAFF = 'staff';

    public const ACTOR_CUSTOMER = 'customer';

    public const STATE_IDLE = 'idle';

    public const STATE_AWAITING_ORG_SWITCH = 'awaiting_org_switch';

    public const STATE_AWAITING_CUSTOMER_SELECTION = 'awaiting_customer_selection';

    public const STATE_AWAITING_MISSING_FIELDS = 'awaiting_missing_fields';

    public const STATE_AWAITING_CONFIRMATION = 'awaiting_confirmation';

    protected $table = 'copilot_sessions';

    protected $fillable = [
        'uuid',
        'channel',
        'channel_identifier',
        'phone',
        'phone_number_id',
        'actor_type',
        'user_id',
        'business_id',
        'state',
        'intent',
        'context_json',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'context_json' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CopilotMessage::class, 'copilot_session_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
