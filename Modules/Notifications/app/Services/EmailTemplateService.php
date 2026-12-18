<?php

namespace Modules\Notifications\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Notifications\Actions\EmailTemplateQueryAction;
use Modules\Notifications\Mail\DatabaseTemplateMail;
use Modules\Notifications\Models\EmailLog;
use Modules\Notifications\Models\EmailTemplate;
use Modules\Shared\Support\SecurityHelpers;
use Throwable;

class EmailTemplateService
{
    public function __construct(
        private readonly ?EmailTemplateQueryAction $queries = null,
    ) {}

    private function queryAction(): EmailTemplateQueryAction
    {
        return $this->queries ?? app(EmailTemplateQueryAction::class);
    }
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
                'body_html' => '<p>Hello {{customer_name}},</p><p>Please find attached invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong>, due on <strong>{{due_date}}</strong>.</p><p>{{custom_message}}</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View &amp; Pay Invoice</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'due_date', 'payment_link', 'custom_message'],
            ],
            [
                'slug' => 'receipt_confirmed',
                'name' => 'Payment Receipt Confirmed',
                'category' => 'transactional',
                'subject' => 'Payment Receipt {{receipt_number}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>We have received your payment of <strong>{{amount}}</strong> for invoice <strong>{{invoice_number}}</strong>.</p><p>Your official receipt (<strong>{{receipt_number}}</strong>) is attached for your records.</p><p style="margin-top:20px;"><a href="{{receipt_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Official Receipt</a></p>',
                'variables' => ['customer_name', 'business_name', 'receipt_number', 'invoice_number', 'amount', 'receipt_link'],
            ],
            [
                'slug' => 'partial_payment_received',
                'name' => 'Partial Payment Received',
                'category' => 'transactional',
                'subject' => 'Partial Payment Recorded for Invoice {{invoice_number}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Thank you for your payment of <strong>{{amount_paid}}</strong> toward invoice <strong>{{invoice_number}}</strong>.</p><p>Your remaining balance is <strong>{{balance_due}}</strong>, due on <strong>{{due_date}}</strong>.</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Pay Remaining Balance</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount_paid', 'balance_due', 'due_date', 'payment_link'],
            ],
            [
                'slug' => 'payment_proof_submitted',
                'name' => 'Bank Transfer Proof Received',
                'category' => 'transactional',
                'subject' => 'Transfer Proof Received for Invoice {{invoice_number}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>We have received your bank transfer proof of <strong>{{amount}}</strong> (Ref: <strong>{{reference}}</strong>) for invoice <strong>{{invoice_number}}</strong>.</p><p>Our finance team is verifying the settlement and will send your official receipt as soon as it is confirmed.</p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'reference'],
            ],
            [
                'slug' => 'quote_sent',
                'name' => 'Quotation / Proforma Sent',
                'category' => 'transactional',
                'subject' => 'Quotation {{quote_number}} from {{business_name}} ({{amount}})',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Please review quotation <strong>{{quote_number}}</strong> for <strong>{{amount}}</strong>, valid until <strong>{{valid_until}}</strong>.</p><p>{{custom_message}}</p><p style="margin-top:20px;"><a href="{{quote_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Review &amp; Approve Quote</a></p>',
                'variables' => ['customer_name', 'business_name', 'quote_number', 'amount', 'valid_until', 'quote_link', 'custom_message'],
            ],
            [
                'slug' => 'credit_note_issued',
                'name' => 'Credit Note Issued',
                'category' => 'transactional',
                'subject' => 'Credit Note {{credit_note_number}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>A credit note (<strong>{{credit_note_number}}</strong>) for <strong>{{amount}}</strong> has been issued against invoice <strong>{{invoice_number}}</strong>.</p><p>Reason: {{reason}}</p><p>This credit has been applied to your account ledger.</p>',
                'variables' => ['customer_name', 'business_name', 'credit_note_number', 'invoice_number', 'amount', 'reason'],
            ],
            [
                'slug' => 'invoice_due_soon',
                'name' => 'Upcoming Due Date Reminder',
                'category' => 'reminder',
                'subject' => 'Friendly Reminder: Invoice {{invoice_number}} ({{amount}}) is due on {{due_date}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>This is a quick heads-up that invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong> is due on <strong>{{due_date}}</strong>.</p><p>You can view the invoice and settle via bank transfer or card using the link below.</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View &amp; Pay Invoice</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'due_date', 'payment_link'],
            ],
            [
                'slug' => 'invoice_chaser',
                'name' => 'Payment Reminder (Chaser)',
                'category' => 'reminder',
                'subject' => 'Payment Reminder: Invoice {{invoice_number}} ({{amount}}) is {{days_overdue}} day(s) overdue',
                'body_html' => '<p>Hello {{customer_name}},</p><p>This is a friendly reminder that invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong> (due {{due_date}}) is currently <strong>{{days_overdue}} day(s)</strong> overdue.</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Pay Now</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'due_date', 'days_overdue', 'payment_link'],
            ],
            [
                'slug' => 'invoice_final_notice',
                'name' => 'Final Overdue Notice',
                'category' => 'reminder',
                'subject' => 'Final Notice: Overdue Invoice {{invoice_number}} ({{amount}})',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Our records show that invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong> remains unpaid <strong>{{days_overdue}} day(s)</strong> past its due date ({{due_date}}).</p><p>Please arrange immediate settlement or reply with your payment schedule to avoid service interruption.</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#B42318;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Settle Overdue Invoice</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'due_date', 'days_overdue', 'payment_link'],
            ],
            [
                'slug' => 'monthly_statement',
                'name' => 'Monthly Account Statement',
                'category' => 'billing',
                'subject' => 'Statement of Account ({{statement_period}}) · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Here is your account summary with <strong>{{business_name}}</strong> for <strong>{{statement_period}}</strong>:</p><ul><li>Total Billed: <strong>{{total_billed}}</strong></li><li>Total Paid: <strong>{{total_paid}}</strong></li><li>Closing Balance Due: <strong>{{balance_due}}</strong></li></ul><p style="margin-top:20px;"><a href="{{statement_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Full Statement</a></p>',
                'variables' => ['customer_name', 'business_name', 'statement_period', 'total_billed', 'total_paid', 'balance_due', 'statement_link'],
            ],
            [
                'slug' => 'recurring_invoice_notice',
                'name' => 'Recurring Invoice Generated',
                'category' => 'billing',
                'subject' => 'Recurring Invoice {{invoice_number}} Generated · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Your scheduled recurring invoice <strong>{{invoice_number}}</strong> for <strong>{{amount}}</strong> ({{billing_cycle}}) has been issued and is due on <strong>{{due_date}}</strong>.</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View &amp; Pay Invoice</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'billing_cycle', 'due_date', 'payment_link'],
            ],
            [
                'slug' => 'subscription_renewal',
                'name' => 'Subscription Plan Confirmation',
                'category' => 'billing',
                'subject' => 'Your {{plan_name}} Plan is Active · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Thank you! Your <strong>{{plan_name}}</strong> subscription ({{amount}}) is active and renews on <strong>{{renewal_date}}</strong>.</p><p>You can manage billing details and download invoices anytime from your workspace settings.</p>',
                'variables' => ['customer_name', 'business_name', 'plan_name', 'amount', 'renewal_date'],
            ],
            [
                'slug' => 'customer_welcome',
                'name' => 'Welcome New Client',
                'category' => 'marketing',
                'subject' => 'Welcome to {{business_name}}, {{customer_name}}!',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Welcome onboard! We are excited to work with you at <strong>{{business_name}}</strong>.</p><p>You will receive invoices, official payment receipts, and account statements directly to this email address. Reply anytime if you need assistance.</p><p style="margin-top:16px;">Warm regards,<br/><strong>{{business_name}}</strong></p>',
                'variables' => ['customer_name', 'business_name'],
            ],
            [
                'slug' => 'promotional_offer',
                'name' => 'Promotional Announcement',
                'category' => 'marketing',
                'subject' => '{{offer_headline}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>{{offer_body}}</p><p>Use code <strong>{{promo_code}}</strong> before <strong>{{expiry_date}}</strong> to enjoy this offer.</p><p style="margin-top:20px;"><a href="{{cta_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">{{cta_label}}</a></p>',
                'variables' => ['customer_name', 'business_name', 'offer_headline', 'offer_body', 'promo_code', 'expiry_date', 'cta_url', 'cta_label'],
            ],
            [
                'slug' => 'approval_request',
                'name' => 'Approval Sign-off Required',
                'category' => 'system',
                'subject' => 'Action Required: Approve {{subject_title}} ({{amount}})',
                'body_html' => '<p>Hello {{approver_name}},</p><p><strong>{{requester_name}}</strong> submitted <strong>{{subject_title}}</strong> for <strong>{{amount}}</strong> and requires your sign-off.</p><p style="margin-top:20px;"><a href="{{approval_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Review &amp; Decide</a></p>',
                'variables' => ['approver_name', 'requester_name', 'business_name', 'subject_title', 'amount', 'approval_url'],
            ],
            [
                'slug' => 'team_invitation',
                'name' => 'Team Member Invitation',
                'category' => 'system',
                'subject' => 'You are invited to join {{business_name}} on TynBook',
                'body_html' => '<p>Hello {{invitee_name}},</p><p><strong>{{inviter_name}}</strong> has invited you to join <strong>{{business_name}}</strong> as <strong>{{role_name}}</strong>.</p><p style="margin-top:20px;"><a href="{{accept_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Accept Invitation</a></p><p style="font-size:12px;color:#667085;">This invitation expires on {{expires_at}}.</p>',
                'variables' => ['invitee_name', 'inviter_name', 'business_name', 'role_name', 'accept_url', 'expires_at'],
            ],
            [
                'slug' => 'email_verification',
                'name' => 'Email Verification',
                'category' => 'system',
                'subject' => 'Verify your TynBook email address',
                'body_html' => '<p>Hello {{user_name}},</p><p>Use verification code <strong style="font-size:18px;letter-spacing:2px;">{{code}}</strong> or click the button below to verify your email address.</p><p style="margin-top:20px;"><a href="{{verify_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Verify Email</a></p>',
                'variables' => ['user_name', 'code', 'verify_url'],
            ],
            [
                'slug' => 'password_reset',
                'name' => 'Password Reset',
                'category' => 'system',
                'subject' => 'Reset your TynBook password',
                'body_html' => '<p>Hello {{user_name}},</p><p>We received a request to reset your password. Click below to choose a new password:</p><p style="margin-top:20px;"><a href="{{reset_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Reset Password</a></p><p style="font-size:12px;color:#667085;">If you did not request this, you can safely ignore this email.</p>',
                'variables' => ['user_name', 'reset_url'],
            ],
            [
                'slug' => 'password_changed',
                'name' => 'Password Changed Confirmation',
                'category' => 'system',
                'subject' => 'Your TynBook password was changed',
                'body_html' => '<p>Hello {{user_name}},</p><p>This is a confirmation that the password for your TynBook account was changed on <strong>{{changed_at}}</strong> (IP: <code>{{ip_address}}</code>).</p><p>If you made this change, no further action is needed.</p><p style="margin-top:16px;font-size:13px;color:#B42318;"><strong>Didn&apos;t make this change?</strong> Reset your password immediately to secure your account:</p><p style="margin-top:14px;"><a href="{{reset_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Secure My Account</a></p>',
                'variables' => ['user_name', 'changed_at', 'ip_address', 'reset_url'],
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
            ->when(! $includeSystem, fn ($q) => $q->whereIn('category', ['transactional', 'reminder', 'billing', 'marketing', 'system'])->whereNotIn('slug', ['email_verification', 'password_reset', 'password_changed']))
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
        $brandName = (string) ($variables['business_name'] ?? config('app.name', 'TynBook'));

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
                'error_message' => Str::limit(
                    SecurityHelpers::redactSecrets($e->getMessage(), [
                        (string) config('mail.mailers.smtp.password'),
                    ]),
                    500
                ),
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
                'error_message' => Str::limit(
                    SecurityHelpers::redactSecrets($e->getMessage(), [
                        (string) config('mail.mailers.smtp.password'),
                    ]),
                    500
                ),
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

    public function sanitizeHtml(string $html): string
    {
        $clean = preg_replace('/<\s*(script|iframe|object|embed|form)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $html) ?? $html;
        $clean = preg_replace('/<\s*(script|iframe|object|embed|form|meta|base)\b[^>]*\/?>/is', '', $clean) ?? $clean;
        $clean = preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/is', '', $clean) ?? $clean;
        $clean = preg_replace('/\b(href|src)\s*=\s*(["\'])\s*(?:javascript|vbscript|data:text\/html):[^"\']*\2/is', '$1="#"', $clean) ?? $clean;

        return $clean;
    }

    public function queries(): EmailTemplateQueryAction
    {
        return $this->queryAction();
    }
}
