<?php

namespace Tests\Feature;

use App\Mail\ContactReplyMail;
use App\Mail\ContactSubmissionNotificationMail;
use App\Models\ContactSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Auth\Models\User;
use Tests\TestCase;

class ContactPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_contact_submission_persists_queues_alert_and_supports_admin_workflow(): void
    {
        Mail::fake();

        // Validation rejects incomplete payload
        $this->postJson('/api/public/contact', [
            'name' => 'A',
            'email' => 'not-an-email',
            'subject' => 'Hi',
            'message' => 'Too short',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'subject', 'message']);

        // Honeypot silently absorbs bots without creating DB rows
        $this->postJson('/api/public/contact', [
            'name' => 'Spam Bot',
            'email' => 'bot@spam.example',
            'subject' => 'Buy cheap links now',
            'message' => 'This is automated spam content trying to bypass filters.',
            'website' => 'https://spam.example',
        ])->assertCreated();

        $this->assertDatabaseCount('contact_submissions', 0);

        // Valid inquiry persists and queues notification mail
        $submitRes = $this->postJson('/api/public/contact', [
            'name' => 'Amaka Okafor',
            'email' => 'amaka@lagostrade.ng',
            'company_name' => 'Lagos Trade Logistics Ltd',
            'phone' => '+2348031234567',
            'topic' => 'sales',
            'subject' => 'Enterprise Multi-Entity Demo Request',
            'message' => 'We manage 4 subsidiaries in Lagos and would like a demo of invoicing and Finance OS.',
        ])->assertCreated();

        $uuid = (string) $submitRes->json('reference');
        $this->assertNotEmpty($uuid);
        $this->assertDatabaseHas('contact_submissions', [
            'uuid' => $uuid,
            'email' => 'amaka@lagostrade.ng',
            'topic' => 'sales',
            'status' => ContactSubmission::STATUS_NEW,
        ]);

        Mail::assertQueued(ContactSubmissionNotificationMail::class);

        // Non-super-admin cannot inspect contact inbox
        $regular = User::factory()->create(['is_super_admin' => false, 'email_verified_at' => now()]);
        $regularToken = $regular->createToken('regular')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$regularToken}")
            ->getJson('/api/admin/contact-messages')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        // Super admin lists, opens (marks read), updates notes, replies, and deletes
        $admin = User::factory()->create(['is_super_admin' => true, 'email_verified_at' => now()]);
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson('/api/admin/contact-messages')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('submissions.0.uuid', $uuid);

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/admin/contact-messages/{$uuid}")
            ->assertOk()
            ->assertJsonPath('submission.status', ContactSubmission::STATUS_READ);

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("/api/admin/contact-messages/{$uuid}", [
                'admin_notes' => 'High-intent Enterprise lead — schedule demo.',
            ])
            ->assertOk()
            ->assertJsonPath('submission.admin_notes', 'High-intent Enterprise lead — schedule demo.');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("/api/admin/contact-messages/{$uuid}/reply", [
                'body' => 'Hi Amaka, thank you for reaching out! Are you available Tuesday at 11am WAT?',
            ])
            ->assertStatus(202)
            ->assertJsonPath('submission.status', ContactSubmission::STATUS_REPLIED);

        Mail::assertQueued(ContactReplyMail::class, function (ContactReplyMail $mail): bool {
            return $mail->hasTo('amaka@lagostrade.ng');
        });

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->deleteJson("/api/admin/contact-messages/{$uuid}")
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('contact_submissions', ['uuid' => $uuid]);
    }
}
