<?php

namespace Modules\Blog\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Blog\Models\BlogPost;

class UpsertBlogPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $slugSource = $this->filled('slug')
            ? (string) $this->input('slug')
            : (string) $this->input('title', '');

        if ($slugSource !== '') {
            $this->merge([
                'slug' => BlogPost::normalizeSlug($slugSource),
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
        $existingId = $this->route('blogPost')?->id;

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
                    $fail("The {$attribute} must be a valid relative path or http(s) URL.");
                }

                return;
            }
            $scheme = strtolower((string) parse_url($str, PHP_URL_SCHEME));
            if (! in_array($scheme, ['https', 'http'], true) || filter_var($str, FILTER_VALIDATE_URL) === false) {
                $fail("The {$attribute} must be a relative path starting with / or an http(s) URL.");
            }
        };

        return [
            'title' => ['required', 'string', 'max:220'],
            'slug' => [
                'required',
                'string',
                'max:180',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('blog_posts', 'slug')->ignore($existingId),
            ],
            'excerpt' => ['required', 'string', 'max:1000'],
            'content' => ['required', 'string', 'max:100000'],
            'category' => ['nullable', 'string', 'max:80'],
            'author_name' => ['nullable', 'string', 'max:120'],
            'reading_time_minutes' => ['nullable', 'integer', 'min:1', 'max:60'],
            'cover_image_url' => ['nullable', 'string', 'max:500', $safeUrlRule],
            'meta_title' => ['nullable', 'string', 'max:200'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'meta_keywords' => ['nullable', 'array', 'max:25'],
            'meta_keywords.*' => ['string', 'max:60'],
            'is_published' => ['nullable', 'boolean'],
            'published_at' => ['nullable', 'date'],
        ];
    }
}
