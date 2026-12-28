<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;

class ContactSubmission extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_READ = 'read';
    public const STATUS_REPLIED = 'replied';
    public const STATUS_ARCHIVED = 'archived';
    public const STATUS_SPAM = 'spam';

    public const TOPICS = [
        'general',
        'sales',
        'support',
        'partnership',
        'billing',
    ];

    public const STATUSES = [
        self::STATUS_NEW,
        self::STATUS_READ,
        self::STATUS_REPLIED,
        self::STATUS_ARCHIVED,
        self::STATUS_SPAM,
    ];

    protected $table = 'contact_submissions';

    protected $fillable = [
        'uuid',
        'name',
        'email',
        'company_name',
        'phone',
        'topic',
        'subject',
        'message',
        'status',
        'admin_notes',
        'replied_at',
        'replied_by',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'replied_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ContactSubmission $submission): void {
            if (empty($submission->uuid)) {
                $submission->uuid = Str::uuid()->toString();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function replier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }
}
