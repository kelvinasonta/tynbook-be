<?php

namespace App\Http\Controllers;

use App\Services\Seo\SeoHtmlShellService;
use App\Services\Seo\SeoMetaService;
use App\Services\Seo\SitemapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PublicSeoController extends Controller
{
    public function __construct(
        private readonly SeoMetaService $seoMeta,
        private readonly SeoHtmlShellService $htmlShell,
        private readonly SitemapService $sitemap,
    ) {}

    public function manifest(): JsonResponse
    {
        return response()->json($this->seoMeta->publicManifest());
    }

    public function resolve(Request $request): JsonResponse
    {
        $path = (string) $request->query('path', '/');

        return response()->json([
            'seo' => $this->seoMeta->resolveForPath($path),
        ]);
    }

    public function sitemap(): Response
    {
        return response($this->sitemap->generateXml(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function robots(): Response
    {
        return response($this->sitemap->generateRobotsTxt(), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function shell(Request $request): Response
    {
        $path = (string) $request->query('path', '/');

        return response($this->htmlShell->renderForPath($path), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'public, max-age=120',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
