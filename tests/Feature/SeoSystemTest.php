<?php

namespace Tests\Feature;

use App\Models\SeoPage;
use App\Services\Seo\SeoHtmlShellService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\PlatformSetting;
use Tests\TestCase;

class SeoSystemTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        return User::factory()->create([
            'is_super_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function createRegularUser(): User
    {
        return User::factory()->create([
            'is_super_admin' => false,
            'email_verified_at' => now(),
        ]);
    }

    public function test_super_admin_can_seed_crud_and_resolve_dynamic_seo_pages(): void
    {
        $regular = $this->createRegularUser();
        $regularToken = $regular->createToken('user-token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$regularToken}")
            ->getJson('/api/admin/seo-pages')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('admin-token')->plainTextToken;

        // Seed defaults
        $seedRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/seo-pages/seed-defaults')
            ->assertOk();

        $this->assertGreaterThanOrEqual(10, (int) $seedRes->json('seeded_count'));
        $this->assertSame([], $seedRes->json('missing_defaults'));

        // Custom brand interpolation
        PlatformSetting::updateOrCreate(
            ['key' => 'branding'],
            ['value' => [
                'site_name' => 'NovaLedger',
                'site_tagline' => 'Modern Business OS',
                'support_email' => 'hello@novaledger.test',
                'security_email' => 'security@novaledger.test',
                'company_legal_name' => 'NovaLedger Ltd',
            ]],
        );
        \Modules\Shared\Services\PlatformBrand::forgetCache();

        // Update /about with custom keywords and structured data
        $aboutPage = SeoPage::where('route_key', '/about')->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/admin/seo-pages/{$aboutPage->id}", [
                'route_key' => '/about',
                'page_label' => 'About Page',
                'meta_title' => 'About {{site_name}} — Built for Speed',
                'meta_description' => 'Discover how {{site_name}} simplifies invoicing and Finance OS.',
                'meta_keywords' => ['nigeria invoicing', 'finance os', 'b2b billing'],
                'og_image_url' => '/images/about-og.png',
                'robots' => 'index, follow',
                'structured_data_json' => [
                    '@context' => 'https://schema.org',
                    '@type' => 'Organization',
                    'name' => '{{site_name}}',
                ],
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.9,
                'sitemap_changefreq' => 'monthly',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('page.route_key', '/about');

        // Public resolve returns brand-interpolated values
        $this->getJson('/api/public/seo/resolve?path=/about')
            ->assertOk()
            ->assertJsonPath('seo.meta_title', 'About NovaLedger — Built for Speed')
            ->assertJsonPath('seo.meta_keywords', ['nigeria invoicing', 'finance os', 'b2b billing'])
            ->assertJsonPath('seo.structured_data_json.name', 'NovaLedger');

        // Public manifest exposes cached active routes
        $this->getJson('/api/public/seo/manifest')
            ->assertOk()
            ->assertJsonPath('pages./about.meta_title', 'About NovaLedger — Built for Speed');

        // Delete works
        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/admin/seo-pages/{$aboutPage->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true);
    }

    public function test_html_shell_escapes_xss_and_forces_noindex_on_private_paths(): void
    {
        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('admin-token')->plainTextToken;

        // Rejects javascript: URLs in og_image_url / canonical_path
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/seo-pages', [
                'route_key' => '/pricing',
                'page_label' => 'Pricing',
                'meta_title' => 'Pricing',
                'meta_description' => 'Pricing description',
                'og_image_url' => 'javascript:alert(1)',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['og_image_url']);

        // Escapes script breakout attempts in meta title & JSON-LD
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/seo-pages', [
                'route_key' => '/pricing',
                'page_label' => 'Pricing',
                'meta_title' => 'Pricing "><script>alert(1)</script>',
                'meta_description' => 'Safe & transparent pricing',
                'meta_keywords' => ['pricing', 'plans'],
                'structured_data_json' => [
                    '@context' => 'https://schema.org',
                    'name' => '</script><script>alert(2)</script>',
                ],
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
            ])
            ->assertCreated();

        $shell = app(SeoHtmlShellService::class)->renderForPath(
            '/pricing',
            "<!doctype html><html><head><!-- SEO_HEAD_START --><title>Init</title><!-- SEO_HEAD_END --></head><body></body></html>",
        );

        $this->assertStringNotContainsString('<script>alert(1)</script>', $shell);
        $this->assertStringNotContainsString('</script><script>alert(2)</script>', $shell);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $shell);
        $this->assertStringContainsString('\u003C\/script\u003E', str_replace('/', '\/', $shell));
        $this->assertStringContainsString('meta name="keywords" content="pricing, plans"', $shell);

        // Private / tokenized paths ALWAYS receive noindex, nofollow
        foreach (['/org/1234/invoices', '/auth', '/i/secret-token', '/c/portal-token', '/r/receipt-token'] as $privatePath) {
            $res = $this->get("/seo-shell?path={$privatePath}")->assertOk();
            $res->assertSee('meta name="robots" content="noindex, nofollow"', false);
        }
    }

    public function test_sitemap_xml_and_robots_txt_are_generated_dynamically(): void
    {
        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('admin-token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/seo-pages', [
                'route_key' => '/about',
                'page_label' => 'About',
                'meta_title' => 'About Us',
                'meta_description' => 'About our business OS',
                'robots' => 'index, follow',
                'include_in_sitemap' => true,
                'sitemap_priority' => 0.8,
            ])
            ->assertCreated();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/seo-pages', [
                'route_key' => '/hidden-promo',
                'page_label' => 'Hidden Promo',
                'meta_title' => 'Hidden',
                'meta_description' => 'Hidden promo page',
                'robots' => 'noindex, nofollow',
                'include_in_sitemap' => true,
            ])
            ->assertCreated();

        $sitemapRes = $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

        $sitemapRes->assertSee('/about', false);
        $sitemapRes->assertDontSee('/hidden-promo', false);
        $sitemapRes->assertDontSee('/product/:slug', false);

        $robotsRes = $this->get('/robots.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        $robotsRes->assertSee('Disallow: /org/', false);
        $robotsRes->assertSee('Disallow: /i/', false);
        $robotsRes->assertSee('Sitemap:', false);
    }

    public function test_split_public_url_drives_canonical_sitemap_and_robots_independently_of_app_url(): void
    {
        config([
            'app.public_url' => 'https://tynbook.com',
            'app.frontend_url' => 'https://app.tynbook.com',
        ]);

        $this->getJson('/api/public/seo/resolve?path=/pricing')
            ->assertOk()
            ->assertJsonPath('seo.canonical_url', 'https://tynbook.com/pricing');

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('<loc>https://tynbook.com/pricing</loc>', false)
            ->assertDontSee('https://app.tynbook.com', false);

        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('Sitemap: https://tynbook.com/sitemap.xml', false);
    }
}
