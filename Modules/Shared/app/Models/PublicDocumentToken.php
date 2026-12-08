<?php

namespace Modules\Shared\Models;

use Modules\Workspace\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PublicDocumentToken extends Model
{
    protected $fillable = [
        'business_id',
        'document_type',
        'document_id',
        'token',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
