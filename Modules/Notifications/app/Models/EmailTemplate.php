<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

class EmailTemplate extends Model
{
    protected $fillable = [
        'business_id',
        'slug',
        'name',
        'category',
        'subject',
        'body_html',
        'body_text',
        'variables',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'variables' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
