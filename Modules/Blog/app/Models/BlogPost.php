<?php

namespace Modules\Blog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BlogPost extends Model
{
    protected $fillable = [
        'slug',
        'title',
        'excerpt',
        'content',
        'category',
        'author_name',
        'reading_time_minutes',
        'cover_image_url',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'is_published',
        'published_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'meta_keywords' => 'array',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'reading_time_minutes' => 'integer',
        ];
    }

    public static function normalizeSlug(string $raw): string
    {
        $clean = trim(Str::slug($raw));

        return $clean !== '' ? mb_substr($clean, 0, 180) : 'post-'.Str::lower(Str::random(6));
    }
}
