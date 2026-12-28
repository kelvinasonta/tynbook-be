<?php

namespace App\Actions\PublicContact;

use App\Data\PublicContact\ContactSubmissionData;
use App\Mail\ContactSubmissionNotificationMail;
use App\Models\ContactSubmission;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Shared\Services\PlatformBrand;
use Throwable;

class SubmitContactMessageAction
{
    /**
     * Persist a public contact submission and queue the admin alert email.
     *
     * @return array{reference: string, message: string, ignored?: bool}
     */
    public function execute(ContactSubmissionData $data): array
    {
        // Silently absorb obvious bot submissions that fill the hidden honeypot field
        if ($data->isHoneypotTriggered) {
            return [
                'reference' => Str::uuid()->toString(),
                'message' => 'Thank you for reaching out. Our team will get back to you shortly.',
                'ignored' => true,
            ];
        }

        $submission = ContactSubmission::create([
            'name' => $data->name,
            'email' => $data->email,
            'company_name' => $data->companyName,
            'phone' => $data->phone,
            'topic' => $data->topic,
            'subject' => $data->subject,
            'message' => $data->message,
            'status' => ContactSubmission::STATUS_NEW,
            'ip_address' => $data->ipAddress,
            'user_agent' => $data->userAgent,
        ]);

        $supportEmail = PlatformBrand::get()['support_email'] ?? null;
        if (is_string($supportEmail) && filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($supportEmail)->queue(new ContactSubmissionNotificationMail($submission));
            } catch (Throwable $e) {
                Log::warning('Failed to queue contact submission notification email', [
                    'submission_uuid' => $submission->uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'reference' => $submission->uuid,
            'message' => 'Thank you for reaching out. Our team has received your message and will respond shortly.',
        ];
    }
}
