<?php

namespace App\Http\Requests\Admin;

use App\Models\SeoPage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertSeoPageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('route_key') && is_string($this->input('route_key'))) {
            $this->merge([
                'route_key' => SeoPage::normalizeRouteKey($this->input('route_key')),
            ]);
        }

        if ($this->has('meta_keywords') && is_string($this->input('meta_keywords'))) {
            $parts = array_values(array_unique(array_filter(
                array_map('trim', explode(',', (string) $this->input('meta_keywords'))),
                static fn (string $k): bool => $k !== '',
            )));
            $this->merge(['meta_keywords' => $parts]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $safeUrlRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            $str = trim((string) $value);
            if (preg_match('/[\r\n\0]/', $str) === 1) {
                $fail("The {$attribute} contains invalid characters.");

                return;
            }
            if (str_starts_with($str, '/')) {
                if (str_starts_with($str, '//')) {
                    $fail("The {$attribute} must be a valid relative path or https URL.");
                }

                return;
            }
            $scheme = strtolower((string) parse_url($str, PHP_URL_SCHEME));
            if (! in_array($scheme, ['https', 'http'], true) || filter_var($str, FILTER_VALIDATE_URL) === false) {
                $fail("The {$attribute} must be a relative path starting with / or an http(s) URL.");
            }
        };

        return [
            'route_key' => ['required', 'string', 'max:160', 'regex:/^\/[a-z0-9\/:_-]*$/'],
            'page_label' => ['required', 'string', 'max:120'],
            'meta_title' => ['required', 'string', 'max:120'],
            'meta_description' => ['required', 'string', 'max:320'],
            'meta_keywords' => ['nullable', 'array', 'max:30'],
            'meta_keywords.*' => ['string', 'max:60'],
            'canonical_path' => ['nullable', 'string', 'max:255', $safeUrlRule],
            'og_title' => ['nullable', 'string', 'max:120'],
            'og_description' => ['nullable', 'string', 'max:320'],
            'og_image_url' => ['nullable', 'string', 'max:500', $safeUrlRule],
            'og_type' => ['nullable', 'in:website,article,product'],
            'twitter_card' => ['nullable', 'in:summary,summary_large_image'],
            'robots' => ['nullable', Rule::in(['index, follow', 'noindex, follow', 'index, nofollow', 'noindex, nofollow'])],
            'structured_data_json' => ['nullable', 'array'],
            'include_in_sitemap' => ['nullable', 'boolean'],
            'sitemap_priority' => ['nullable', 'numeric', 'min:0.1', 'max:1.0'],
            'sitemap_changefreq' => ['nullable', 'in:always,hourly,daily,weekly,monthly,yearly,never'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
