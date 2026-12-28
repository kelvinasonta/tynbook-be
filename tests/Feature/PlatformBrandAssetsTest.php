<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Shared\Services\PlatformBrand;
use Tests\TestCase;

class PlatformBrandAssetsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PlatformBrand::forgetCache();
        Storage::fake((string) config('filesystems.public_disk', 's3'));
    }

    public function test_super_admin_can_upload_serve_preserve_and_reset_logo_and_favicon(): void
    {
        $regular = User::factory()->create(['is_super_admin' => false, 'email_verified_at' => now()]);
        $regularToken = $regular->createToken('user-token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$regularToken}")
            ->post('/api/admin/brand/assets/logo', [
                'file' => UploadedFile::fake()->image('logo.png', 200, 60),
            ])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $admin = User::factory()->create(['is_super_admin' => true, 'email_verified_at' => now()]);
        $token = $admin->createToken('admin-token')->plainTextToken;

        // Upload PNG site logo
        $logoRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->post('/api/admin/brand/assets/logo', [
                'file' => UploadedFile::fake()->image('brand-logo.png', 240, 64),
            ])
            ->assertOk();

        $logoUrl = (string) $logoRes->json('brand.logo_url');
        $this->assertStringStartsWith('/api/public/brand/assets/logo?v=', $logoUrl);
        $this->assertTrue((bool) $logoRes->json('brand.has_custom_logo'));
        // Dark logo falls back to uploaded primary logo when no separate dark logo is uploaded
        $this->assertSame($logoUrl, $logoRes->json('brand.logo_dark_url'));

        // Public asset endpoint serves the uploaded logo with nosniff
        $this->get($logoUrl)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Upload clean SVG favicon
        $safeSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" fill="#0B5D38"/></svg>';
        $favRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->post('/api/admin/brand/assets/favicon', [
                'file' => UploadedFile::fake()->createWithContent('favicon.svg', $safeSvg),
            ])
            ->assertOk();

        $favUrl = (string) $favRes->json('brand.favicon_url');
        $this->assertStringStartsWith('/api/public/brand/assets/favicon?v=', $favUrl);
        $this->assertTrue((bool) $favRes->json('brand.has_custom_favicon'));

        $this->get($favUrl)
            ->assertOk()
            ->assertHeader('Content-Security-Policy', 'sandbox');

        // Malicious SVG with <script> is rejected with 422
        $evilSvg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/brand/assets/favicon', [
                'file' => UploadedFile::fake()->createWithContent('evil.svg', $evilSvg),
            ])
            ->assertUnprocessable();

        // Saving text branding via PUT /api/admin/settings preserves uploaded logo & favicon
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/admin/settings', [
                'settings' => [
                    'branding' => [
                        'site_name' => 'NovaBook',
                        'site_tagline' => 'Fast Finance OS',
                        'support_email' => 'hello@novabook.test',
                        'security_email' => 'security@novabook.test',
                        'company_legal_name' => 'NovaBook Ltd',
                    ],
                ],
            ])
            ->assertOk();

        $cms = $this->getJson('/api/public/cms')->assertOk();
        $this->assertSame('NovaBook', $cms->json('brand.site_name'));
        $this->assertSame($logoUrl, $cms->json('brand.logo_url'));
        $this->assertSame($favUrl, $cms->json('brand.favicon_url'));

        // Reset logo back to default
        $resetRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson('/api/admin/brand/assets/logo')
            ->assertOk();

        $this->assertSame(PlatformBrand::DEFAULT_LOGO_URL, $resetRes->json('brand.logo_url'));
        $this->assertFalse((bool) $resetRes->json('brand.has_custom_logo'));
    }
}
