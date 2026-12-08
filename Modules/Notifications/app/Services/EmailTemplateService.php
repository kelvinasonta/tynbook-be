<?php

namespace Modules\Notifications\Services;

use Modules\Notifications\Mail\DatabaseTemplateMail;
use Modules\Notifications\Models\EmailLog;
use Modules\Notifications\Models\EmailTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

class EmailTemplateService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function defaultDefinitions(): array
    {
        return [
            [
                'slug' => 'invoice_issued',
                'name' => 'Invoice Issued',
                'category' => 'transactional',
                'subject' => 'Invoice {{invoice_number}} from {{business_name}} ({{amount}})',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Please find attached invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong>, due on <strong>{{due_date}}</strong>.</p><p>{{custom_message}}</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#027A48;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View &amp; Pay Invoice</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'due_date', 'payment_link', 'custom_message'],
            ],
            [
                'slug' => 'receipt_confirmed',
                'name' => 'Payment Receipt Confirmed',
                'category' => 'transactional',
                'subject' => 'Payment Receipt {{receipt_number}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>We have received your payment of <strong>{{amount}}</strong> for invoice <strong>{{invoice_number}}</strong>.</p><p>Your official receipt (<strong>{{receipt_number}}</strong>) is attached for your records.</p><p style="margin-top:20px;"><a href="{{receipt_link}}" style="display:inline-block;background:#1B212D;color:#C8EE44;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Receipt</a></p>',
                'variables' => ['customer_name', 'business_name', 'receipt_number', 'invoice_number', 'amount', 'receipt_link'],
            ],
            [
                'slug' => 'invoice_chaser',
                'name' => 'Payment Reminder (Chaser)',
                'category' => 'reminder',
                'subject' => 'Payment Reminder: Invoice {{invoice_number}} ({{amount}}) is {{days_overdue}} day(s) overdue',
                'body_html' => '<p>Hello {{customer_name}},</p><p>This is a friendly reminder that invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong> (due {{due_date}}) is currently <strong>{{days_overdue}} day(s)</strong> overdue.</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#027A48;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Pay Now</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'due_date', 'days_overdue', 'payment_link'],
            ],
            [
                'slug' => 'team_invitation',
                'name' => 'Team Member Invitation',
                'category' => 'system',
                'subject' => 'You are invited to join {{business_name}} on CollectNG',
                'body_html' => '<p>Hello {{invitee_name}},</p><p><strong>{{inviter_name}}</strong> has invited you to join <strong>{{business_name}}</strong> as <strong>{{role_name}}</strong>.</p><p style="margin-top:20px;"><a href="{{accept_url}}" style="display:inline-block;background:#027A48;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Accept Invitation</a></p><p style="font-size:12px;color:#667085;">This invitation expires on {{expires_at}}.</p>',
                'variables' => ['invitee_name', 'inviter_name', 'business_name', 'role_name', 'accept_url', 'expires_at'],
            ],
            [
                'slug' => 'email_verification',
                'name' => 'Email Verification',
                'category' => 'system',
                'subject' => 'Verify your CollectNG email address',
                'body_html' => '<p>Hello {{user_name}},</p><p>Use verification code <strong style="font-size:18px;letter-spacing:2px;">{{code}}</strong> or click the button below to verify your email address.</p><p style="margin-top:20px;"><a href="{{verify_url}}" style="display:inline-block;background:#027A48;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Verify Email</a></p>',
                'variables' => ['user_name', 'code', 'verify_url'],
            ],
            [
                'slug' => 'password_reset',
                'name' => 'Password Reset',
                'category' => 'system',
                'subject' => 'Reset your CollectNG password',
                'body_html' => '<p>Hello {{user_name}},</p><p>We received a request to reset your password. Click below to choose a new password:</p><p style="margin-top:20px;"><a href="{{reset_url}}" style="display:inline-block;background:#1B212D;color:#C8EE44;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Reset Password</a></p><p style="font-size:12px;color:#667085;">If you did not request this, you can safely ignore this email.</p>',
                'variables' => ['user_name', 'reset_url'],
            ],
        ];
    }

    public function ensureDefaultsSeeded(): void
    {
        foreach ($this->defaultDefinitions() as $def) {
            EmailTemplate::firstOrCreate(
                ['business_id' => null, 'slug' => $def['slug']],
                [
                    'name' => $def['name'],
                    'category' => $def['category'],
                    'subject' => $def['subject'],
                    'body_html' => $def['body_html'],
                    'variables' => $def['variables'],
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * List templates for a workspace, merging workspace overrides with platform defaults.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listForBusiness(int $businessId, bool $includeSystem = false): Collection
    {
        $this->ensureDefaultsSeeded();

        $defaults = EmailTemplate::whereNull('business_id')
            ->when(! $includeSystem, fn ($q) => $q->whereIn('category', ['transactional', 'reminder', 'system'])->whereNotIn('slug', ['email_verification', 'password_reset']))
            ->orderBy('id')
            ->get()
            ->keyBy('slug');

        $overrides = EmailTemplate::where('business_id', $businessId)
            ->get()
            ->keyBy('slug');

        return $defaults->map(function (EmailTemplate $def) use ($overrides): array {
            $override = $overrides->get($def->slug);
            $active = $override ?? $def;

            return [
                'slug' => $def->slug,
                'name' => $active->name,
                'category' => $active->category,
                'subject' => $active->subject,
                'body_html' => $active->body_html,
                'variables' => $def->variables ?? [],
                'is_active' => $active->is_active,
                'is_customized' => $override !== null,
                'updated_at' => $active->updated_at?->toIso8601String(),
            ];
        })->values();
    }

    public function resolve(string $slug, ?int $businessId = null): EmailTemplate
    {
        $this->ensureDefaultsSeeded();

        if ($businessId !== null) {
            $override = EmailTemplate::where('business_id', $businessId)
                ->where('slug', $slug)
                ->where('is_active', true)
                ->first();
            if ($override) {
                return $override;
            }
        }

        return EmailTemplate::whereNull('business_id')
            ->where('slug', $slug)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $variables
     * @param  list<string>  $rawKeys
     * @return array{subject: string, body_html: string, template: EmailTemplate}
     */
    public function render(string $slug, array $variables, ?int $businessId = null, array $rawKeys = []): array
    {
        $template = $this->resolve($slug, $businessId);

        $subject = $this->interpolate($template->subject, $variables, raw: true);
        $bodyHtml = $this->interpolate($template->body_html, $variables, raw: false, rawKeys: $rawKeys);

        return [
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'template' => $template,
        ];
    }

    /**
     * @param  array<string, mixed>  $variables
     * @param  list<array{bytes: string, filename: string, mime: string}>  $attachments
     */
    public function send(
        string $toEmail,
        string $slug,
        array $variables,
        ?int $businessId = null,
        ?int $userId = null,
        ?string $recipientName = null,
        array $attachments = [],
    ): EmailLog {
        $rendered = $this->render($slug, $variables, $businessId);
        $brandName = (string) ($variables['business_name'] ?? config('app.name', 'CollectNG'));

        $log = EmailLog::create([
            'business_id' => $businessId,
            'user_id' => $userId,
            'template_slug' => $slug,
            'recipient_email' => $toEmail,
            'recipient_name' => $recipientName,
            'subject' => $rendered['subject'],
            'status' => 'queued',
        ]);

        try {
            Mail::to($toEmail)->send(new DatabaseTemplateMail(
                emailSubject: $rendered['subject'],
                renderedBodyHtml: $rendered['body_html'],
                brandName: $brandName,
                customAttachments: $attachments,
            ));

            $log->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $log->forceFill([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ])->save();
        }

        return $log->fresh();
    }

    /**
     * Send a personal or promotional email directly and record an EmailLog entry.
     *
     * @param  array<string, mixed>  $variables
     */
    public function sendCustom(
        string $toEmail,
        string $subjectTemplate,
        string $messageBody,
        string $slug = 'personal_mail',
        array $variables = [],
        ?int $businessId = null,
        ?int $userId = null,
        ?string $recipientName = null,
    ): EmailLog {
        $subject = $this->interpolate($subjectTemplate, $variables, raw: true);
        $interpolatedBody = $this->interpolate($messageBody, $variables, raw: true);
        $renderedBodyHtml = '<div style="font-size:14px;line-height:1.6;color:#1b212d;">'
            .nl2br(e($interpolatedBody), false)
            .'</div>';
        $brandName = (string) ($variables['business_name'] ?? config('app.name', 'TynBook'));

        $log = EmailLog::create([
            'business_id' => $businessId,
            'user_id' => $userId,
            'template_slug' => $slug,
            'recipient_email' => $toEmail,
            'recipient_name' => $recipientName,
            'subject' => $subject,
            'status' => 'queued',
        ]);

        try {
            Mail::to($toEmail)->send(new DatabaseTemplateMail(
                emailSubject: $subject,
                renderedBodyHtml: $renderedBodyHtml,
                brandName: $brandName,
            ));

            $log->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $log->forceFill([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ])->save();
        }

        return $log->fresh();
    }

    /**
     * @param  array<string, mixed>  $variables
     * @param  list<string>  $rawKeys
     */
    public function interpolate(string $text, array $variables, bool $raw = false, array $rawKeys = []): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', function (array $m) use ($variables, $raw, $rawKeys): string {
            $key = $m[1];
            if (! array_key_exists($key, $variables)) {
                return '';
            }
            $val = (string) ($variables[$key] ?? '');
            if ($raw || in_array($key, $rawKeys, true)) {
                return $val;
            }

            return e($val);
        }, $text);
    }
}
