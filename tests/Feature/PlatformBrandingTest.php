<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Models\User;
use Modules\Notifications\Mail\EmailVerificationMail;
use Modules\Shared\Services\PlatformBrand;
use Tests\TestCase;

class PlatformBrandingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PlatformBrand::forgetCache();
        parent::tearDown();
    }

    public function test_super_admin_can_customize_platform_branding_across_public_and_mail_surfaces(): void
    {
        $regularUser = User::factory()->create([
            'email' => 'owner@example.test',
            'is_super_admin' => false,
        ]);

        Sanctum::actingAs($regularUser);
        $this->putJson('/api/admin/settings', [
            'settings' => [
                'branding' => ['site_name' => 'ForbiddenBrand'],
            ],
        ])->assertForbidden();

        $superAdmin = User::factory()->create([
            'email' => 'super@example.test',
            'is_super_admin' => true,
        ]);
        Sanctum::actingAs($superAdmin);

        $this->putJson('/api/admin/settings', [
            'settings' => [
                'branding' => [
                    'site_name' => 'NairaFlow',
                    'site_tagline' => 'Automated Invoicing & Treasury OS',
                    'support_email' => 'care@nairaflow.ng',
                    'security_email' => 'sec@nairaflow.ng',
                    'company_legal_name' => 'NairaFlow Systems Ltd',
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('brand.site_name', 'NairaFlow')
            ->assertJsonPath('brand.support_email', 'care@nairaflow.ng')
            ->assertJsonPath('brand.company_legal_name', 'NairaFlow Systems Ltd');

        $this->getJson('/api/public/cms')
            ->assertOk()
            ->assertJsonPath('brand.site_name', 'NairaFlow')
            ->assertJsonPath('brand.site_tagline', 'Automated Invoicing & Treasury OS');

        $this->getJson('/api/features')
            ->assertOk()
            ->assertJsonPath('brand.site_name', 'NairaFlow');

        $mail = new EmailVerificationMail($regularUser, '654321', 'https://nairaflow.ng/verify');
        $this->assertSame('Verify your NairaFlow email address', $mail->envelope()->subject);
        $this->assertSame('NairaFlow', $mail->content()->with['brandName']);
    }
}
