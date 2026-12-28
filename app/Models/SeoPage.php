<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Auth\Models\User;

class SeoPage extends Model
{
    protected $table = 'seo_pages';

    protected $fillable = [
        'route_key',
        'page_label',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'canonical_path',
        'og_title',
        'og_description',
        'og_image_url',
        'og_type',
        'twitter_card',
        'robots',
        'structured_data_json',
        'include_in_sitemap',
        'sitemap_priority',
        'sitemap_changefreq',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'meta_keywords' => 'array',
            'structured_data_json' => 'array',
            'include_in_sitemap' => 'boolean',
            'sitemap_priority' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public static function normalizeRouteKey(string $path): string
    {
        $clean = parse_url(trim($path), PHP_URL_PATH);
        $clean = is_string($clean) ? strtolower(trim($clean)) : '/';
        if ($clean === '' || $clean === '/') {
            return '/';
        }

        $clean = '/'.ltrim($clean, '/');
        $clean = preg_replace('#/+#', '/', $clean) ?? $clean;

        return rtrim($clean, '/') ?: '/';
    }

    public function setRouteKeyAttribute(string $value): void
    {
        $this->attributes['route_key'] = self::normalizeRouteKey($value);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
