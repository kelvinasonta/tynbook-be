<?php

namespace App\Services\Seo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Shared\Services\PlatformBrand;
use Throwable;

class SeoHtmlShellService
{
    public const START_MARKER = '<!-- SEO_HEAD_START -->';
    public const END_MARKER = '<!-- SEO_HEAD_END -->';

    public function __construct(
        private readonly SeoMetaService $seoMeta,
    ) {}

    public function renderForPath(string $path, ?string $customHtmlTemplate = null): string
    {
        $meta = $this->seoMeta->resolveForPath($path);
        $headTags = $this->buildHeadHtml($meta);
        $template = $customHtmlTemplate ?? $this->loadTemplateHtml();

        $faviconUrl = PlatformBrand::faviconUrl();
        if ($faviconUrl !== PlatformBrand::DEFAULT_FAVICON_URL) {
            $escapedFavicon = e($faviconUrl);
            $template = preg_replace(
                '/<link\s+rel="icon"[^>]*>/i',
                "<link rel=\"icon\" href=\"{$escapedFavicon}\" />",
                $template,
                1,
            ) ?? $template;
        }

        $startPos = strpos($template, self::START_MARKER);
        $endPos = strpos($template, self::END_MARKER);

        if ($startPos !== false && $endPos !== false && $endPos > $startPos) {
            $before = substr($template, 0, $startPos + strlen(self::START_MARKER));
            $after = substr($template, $endPos);

            return $before."\n".$headTags."\n    ".$after;
        }

        $headClose = stripos($template, '</head>');
        if ($headClose !== false) {
            return substr($template, 0, $headClose).$headTags."\n  ".substr($template, $headClose);
        }

        return $headTags."\n".$template;
    }

    /**
     * Build strictly escaped SEO <head> HTML tags with XSS-safe JSON-LD encoding.
     *
     * @param  array<string, mixed>  $meta
     */
    public function buildHeadHtml(array $meta): string
    {
        $lines = [];
        $title = e((string) ($meta['meta_title'] ?? ''));
        $description = e((string) ($meta['meta_description'] ?? ''));
        $robots = e((string) ($meta['robots'] ?? 'index, follow'));

        $lines[] = "    <title>{$title}</title>";
        $lines[] = "    <meta name=\"description\" content=\"{$description}\" />";

        $keywords = is_array($meta['meta_keywords'] ?? null) ? $meta['meta_keywords'] : [];
        if ($keywords !== []) {
            $kwStr = e(implode(', ', array_map('strval', $keywords)));
            $lines[] = "    <meta name=\"keywords\" content=\"{$kwStr}\" />";
        }

        $lines[] = "    <meta name=\"robots\" content=\"{$robots}\" />";

        if (! empty($meta['canonical_url'])) {
            $canonical = e((string) $meta['canonical_url']);
            $lines[] = "    <link rel=\"canonical\" href=\"{$canonical}\" />";
            $lines[] = "    <meta property=\"og:url\" content=\"{$canonical}\" />";
        }

        $ogTitle = e((string) ($meta['og_title'] ?? $meta['meta_title'] ?? ''));
        $ogDesc = e((string) ($meta['og_description'] ?? $meta['meta_description'] ?? ''));
        $ogType = e((string) ($meta['og_type'] ?? 'website'));
        $twitterCard = e((string) ($meta['twitter_card'] ?? 'summary_large_image'));

        $lines[] = "    <meta property=\"og:type\" content=\"{$ogType}\" />";
        $lines[] = "    <meta property=\"og:title\" content=\"{$ogTitle}\" />";
        $lines[] = "    <meta property=\"og:description\" content=\"{$ogDesc}\" />";
        $lines[] = "    <meta name=\"twitter:card\" content=\"{$twitterCard}\" />";
        $lines[] = "    <meta name=\"twitter:title\" content=\"{$ogTitle}\" />";
        $lines[] = "    <meta name=\"twitter:description\" content=\"{$ogDesc}\" />";

        if (! empty($meta['og_image_url'])) {
            $ogImg = e((string) $meta['og_image_url']);
            $lines[] = "    <meta property=\"og:image\" content=\"{$ogImg}\" />";
            $lines[] = "    <meta name=\"twitter:image\" content=\"{$ogImg}\" />";
        }

        if (is_array($meta['structured_data_json'] ?? null) && $meta['structured_data_json'] !== []) {
            $json = json_encode(
                $meta['structured_data_json'],
                JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            );
            if ($json !== false) {
                $lines[] = "    <script type=\"application/ld+json\">{$json}</script>";
            }
        }

        return implode("\n", $lines);
    }

    private function loadTemplateHtml(): string
    {
        $configuredPath = trim((string) config('services.seo.spa_index_path', ''));
        $candidates = array_filter([
            $configuredPath,
            public_path('spa/index.html'),
            base_path('../frontend/dist/index.html'),
            base_path('../frontend/index.html'),
        ]);

        foreach ($candidates as $file) {
            if (is_file($file) && is_readable($file)) {
                $contents = file_get_contents($file);
                if (is_string($contents) && $contents !== '') {
                    return $contents;
                }
            }
        }

        $configuredUrl = trim((string) config('services.seo.spa_index_url', ''));
        if ($configuredUrl !== '' && (str_starts_with($configuredUrl, 'http://') || str_starts_with($configuredUrl, 'https://'))) {
            $cached = Cache::remember('platform:seo_spa_index_html:v1', 120, function () use ($configuredUrl): string {
                try {
                    $resp = Http::timeout(2)->get($configuredUrl);
                    if ($resp->successful() && str_contains($resp->body(), '<html')) {
                        return $resp->body();
                    }
                } catch (Throwable) {
                    // Fall through to minimal HTML shell
                }

                return '';
            });

            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        return "<!doctype html>\n<html lang=\"en\">\n  <head>\n    <meta charset=\"UTF-8\" />\n    ".self::START_MARKER."\n    ".self::END_MARKER."\n  </head>\n  <body><div id=\"root\"></div></body>\n</html>";
    }
}
