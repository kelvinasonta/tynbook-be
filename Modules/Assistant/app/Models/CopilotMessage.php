<?php

namespace Modules\Assistant\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;

class CopilotMessage extends Model
{
    protected $table = 'copilot_messages';

    public $timestamps = false;

    protected $fillable = [
        'copilot_session_id',
        'business_id',
        'user_id',
        'channel',
        'role',
        'content',
        'structured_payload',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'structured_payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CopilotSession::class, 'copilot_session_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
