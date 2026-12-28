<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Services\BlogService;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\PlatformSetting;
use Tests\TestCase;

class BlogAndTeamTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PlatformBrand::forgetCache();
        app(BlogService::class)->forgetCache();
        app(\App\Services\Seo\SeoMetaService::class)->forgetCache();
        parent::tearDown();
    }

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

    public function test_blog_module_crud_publishing_seo_and_brand_interpolation(): void
    {
        $regular = $this->createRegularUser();
        $regularToken = $regular->createToken('user-token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$regularToken}")
            ->getJson('/api/admin/blog-posts')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('admin-token')->plainTextToken;

        // Custom branding interpolation check
        PlatformSetting::updateOrCreate(
            ['key' => 'branding'],
            ['value' => [
                'site_name' => 'FinStack',
                'site_tagline' => 'Automated Finance OS',
                'support_email' => 'hello@finstack.test',
                'security_email' => 'security@finstack.test',
                'company_legal_name' => 'FinStack Ltd',
            ]],
        );
        PlatformBrand::forgetCache();

        // Seed starter posts
        $seedRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/blog-posts/seed-starters')
            ->assertOk();

        $this->assertGreaterThanOrEqual(4, (int) $seedRes->json('seeded_count'));

        // Create a draft post (must remain hidden from public endpoints and sitemap)
        $draftRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/blog-posts', [
                'title' => 'Internal Draft Guide on {{site_name}}',
                'slug' => 'internal-draft-guide',
                'excerpt' => 'Should stay private while unpublished.',
                'content' => "## Secret Draft\nOnly admins see this on {{site_name}}.",
                'category' => 'Tax & Compliance',
                'is_published' => false,
            ])
            ->assertCreated();

        $draftId = (int) $draftRes->json('post.id');

        $this->getJson('/api/public/blog/internal-draft-guide')->assertNotFound();

        $sitemapBefore = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/blog/internal-draft-guide', (string) $sitemapBefore);
        $this->assertStringContainsString('/blog/nigeria-2026-vat-and-wht-invoicing-guide', (string) $sitemapBefore);

        // Publish draft and verify public + SEO resolve + brand token replacement
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/admin/blog-posts/{$draftId}", [
                'title' => 'Published Cashflow Guide on {{site_name}}',
                'slug' => 'internal-draft-guide',
                'excerpt' => 'Now live for {{site_name}} readers.',
                'content' => "## Cashflow Clarity\nTrack collections with {{site_name}}.",
                'category' => 'Collections & Cashflow',
                'meta_title' => 'Cashflow Guide — {{site_name}}',
                'meta_keywords' => ['cashflow nigeria', 'collections'],
                'is_published' => true,
            ])
            ->assertOk();

        $publicShow = $this->getJson('/api/public/blog/internal-draft-guide')->assertOk();
        $publicShow->assertJsonPath('post.title', 'Published Cashflow Guide on FinStack');

        $seoResolve = $this->getJson('/api/public/seo/resolve?path=/blog/internal-draft-guide')->assertOk();
        $seoResolve->assertJsonPath('seo.meta_title', 'Cashflow Guide — FinStack');
        $seoResolve->assertJsonPath('seo.og_type', 'article');

        $sitemapAfter = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/blog/internal-draft-guide', (string) $sitemapAfter);

        // Delete post
        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/admin/blog-posts/{$draftId}")
            ->assertOk();

        $this->assertDatabaseMissing('blog_posts', ['id' => $draftId]);
        $this->assertSame(4, BlogPost::count());
    }

    public function test_admin_can_manage_dynamic_about_us_team_members_and_photos(): void
    {
        Storage::fake('public');
        config()->set('filesystems.public_disk', 'public');

        $regular = $this->createRegularUser();
        $regularToken = $regular->createToken('user-token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$regularToken}")
            ->getJson('/api/admin/team-members')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('admin-token')->plainTextToken;

        // Public returns default fallback list before any DB records exist
        $this->flushHeaders();
        $this->getJson('/api/public/team')
            ->assertOk()
            ->assertJsonCount(4, 'members');

        $this->app['auth']->forgetGuards();

        // Seed defaults + create custom active & hidden member
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/team-members/seed-defaults')
            ->assertOk()
            ->assertJsonPath('seeded_count', 4);

        $created = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/team-members', [
                'name' => 'Ibrahim Musa',
                'role' => 'Head of Partnerships',
                'bio' => 'Leads enterprise onboarding across Northern Nigeria.',
                'sort_order' => 5,
                'is_active' => true,
            ])
            ->assertCreated();

        $memberId = (int) $created->json('member.id');

        $photoRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/admin/team-members/{$memberId}/photo", [
                'file' => UploadedFile::fake()->image('ibrahim.jpg', 400, 400),
            ])
            ->assertOk();

        $resolvedUrl = (string) $photoRes->json('member.resolved_image_url');
        $this->assertStringStartsWith('/api/public/team/photos/', $resolvedUrl);

        $this->get($resolvedUrl)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Hidden member should not appear on /api/public/team
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/admin/team-members/{$memberId}", [
                'name' => 'Ibrahim Musa',
                'role' => 'Head of Partnerships',
                'bio' => 'Leads enterprise onboarding across Northern Nigeria.',
                'sort_order' => 5,
                'is_active' => false,
            ])
            ->assertOk();

        $publicTeam = $this->getJson('/api/public/team')->assertOk();
        $names = collect($publicTeam->json('members'))->pluck('name')->all();
        $this->assertNotContains('Ibrahim Musa', $names);
        $this->assertCount(4, $names);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/admin/team-members/{$memberId}")
            ->assertOk();
    }
}
