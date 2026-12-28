<?php

namespace Modules\Notifications\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Notifications\Actions\EmailTemplateQueryAction;
use Modules\Notifications\Data\PreviewEmailTemplateData;
use Modules\Notifications\Data\SendTestEmailData;
use Modules\Notifications\Data\UpsertEmailTemplateData;
use Modules\Notifications\Mail\DatabaseTemplateMail;
use Modules\Notifications\Mail\QueuedTemplatedMail;
use Modules\Notifications\Models\EmailLog;
use Modules\Notifications\Models\EmailTemplate;
use Modules\Shared\Services\PlatformBrand;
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
                'subject' => 'You are invited to join {{business_name}} on {{site_name}}',
                'body_html' => '<p>Hello {{invitee_name}},</p><p><strong>{{inviter_name}}</strong> has invited you to join <strong>{{business_name}}</strong> as <strong>{{role_name}}</strong>.</p><p style="margin-top:20px;"><a href="{{accept_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Accept Invitation</a></p><p style="font-size:12px;color:#667085;">This invitation expires on {{expires_at}}.</p>',
                'variables' => ['invitee_name', 'inviter_name', 'business_name', 'role_name', 'accept_url', 'expires_at'],
            ],
            [
                'slug' => 'email_verification',
                'name' => 'Email Verification',
                'category' => 'system',
                'subject' => 'Verify your {{site_name}} email address',
                'body_html' => '<p>Hello {{user_name}},</p><p>Use verification code <strong style="font-size:18px;letter-spacing:2px;">{{code}}</strong> or click the button below to verify your email address.</p><p style="margin-top:20px;"><a href="{{verify_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Verify Email</a></p>',
                'variables' => ['user_name', 'code', 'verify_url'],
            ],
            [
                'slug' => 'password_reset',
                'name' => 'Password Reset',
                'category' => 'system',
                'subject' => 'Reset your {{site_name}} password',
                'body_html' => '<p>Hello {{user_name}},</p><p>We received a request to reset your password. Click below to choose a new password:</p><p style="margin-top:20px;"><a href="{{reset_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Reset Password</a></p><p style="font-size:12px;color:#667085;">If you did not request this, you can safely ignore this email.</p>',
                'variables' => ['user_name', 'reset_url'],
            ],
            [
                'slug' => 'password_changed',
                'name' => 'Password Changed Confirmation',
                'category' => 'system',
                'subject' => 'Your {{site_name}} password was changed',
                'body_html' => '<p>Hello {{user_name}},</p><p>This is a confirmation that the password for your {{site_name}} account was changed on <strong>{{changed_at}}</strong> (IP: <code>{{ip_address}}</code>).</p><p>If you made this change, no further action is needed.</p><p style="margin-top:16px;font-size:13px;color:#B42318;"><strong>Didn&apos;t make this change?</strong> Reset your password immediately to secure your account:</p><p style="margin-top:14px;"><a href="{{reset_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Secure My Account</a></p>',
                'variables' => ['user_name', 'changed_at', 'ip_address', 'reset_url'],
            ],
            [
                'slug' => 'new_device_login',
                'name' => 'New Device Sign-In Alert',
                'category' => 'system',
                'subject' => 'New sign-in detected on your {{site_name}} account',
                'body_html' => '<p>Hello {{user_name}},</p><p>We noticed a sign-in to your account from a new device or IP address:</p><div style="margin:14px 0;padding:12px 14px;background:#F9FAFB;border:1px solid #EAECF0;border-radius:8px;font-size:13px;"><div><strong>Device:</strong> {{device_label}}</div><div><strong>IP Address:</strong> {{ip_address}}</div><div><strong>Time:</strong> {{logged_in_at}}</div></div><p>If this was you, no action is needed. If you do not recognize this sign-in, reset your password immediately:</p><p style="margin-top:14px;"><a href="{{security_url}}" style="display:inline-block;background:#B42318;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Secure My Account</a></p>',
                'variables' => ['user_name', 'device_label', 'ip_address', 'logged_in_at', 'security_url'],
            ],
            [
                'slug' => 'welcome_user',
                'name' => 'Welcome to {{site_name}}',
                'category' => 'system',
                'subject' => 'Welcome to {{site_name}}, {{user_name}}!',
                'body_html' => '<p>Hello {{user_name}},</p><p>Your email address is verified and your {{site_name}} account is ready.</p><p>You can now create or manage your workspace, issue compliant invoices, and track payments in real time.</p><p style="margin-top:20px;"><a href="{{dashboard_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Open Dashboard</a></p>',
                'variables' => ['user_name', 'dashboard_url'],
            ],
            [
                'slug' => 'two_factor_changed',
                'name' => 'Two-Factor Authentication Updated',
                'category' => 'system',
                'subject' => 'Two-factor authentication {{status_label}} on your {{site_name}} account',
                'body_html' => '<p>Hello {{user_name}},</p><p>Two-factor authentication (2FA) was <strong>{{status_label}}</strong> on your {{site_name}} account on <strong>{{changed_at}}</strong> (IP: <code>{{ip_address}}</code>).</p><p>If you did not authorize this change, secure your account immediately:</p><p style="margin-top:14px;"><a href="{{security_url}}" style="display:inline-block;background:#B42318;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Secure My Account</a></p>',
                'variables' => ['user_name', 'status_label', 'changed_at', 'ip_address', 'security_url'],
            ],
            [
                'slug' => 'account_status_changed',
                'name' => 'Account Status Update',
                'category' => 'system',
                'subject' => 'Your {{site_name}} account has been {{status_label}}',
                'body_html' => '<p>Hello {{user_name}},</p><p>Your {{site_name}} account status was updated to <strong>{{status_label}}</strong>.</p><p>{{reason}}</p><p>If you believe this is a mistake, please contact support at <a href="mailto:{{support_email}}">{{support_email}}</a>.</p>',
                'variables' => ['user_name', 'status_label', 'reason', 'support_email'],
            ],
            [
                'slug' => 'approval_decided',
                'name' => 'Approval Decision Notification',
                'category' => 'system',
                'subject' => '{{subject_title}} was {{decision}} · {{business_name}}',
                'body_html' => '<p>Hello {{requester_name}},</p><p>Your approval request for <strong>{{subject_title}}</strong> was <strong>{{decision}}</strong> by <strong>{{decider_name}}</strong>.</p><p>{{decision_note}}</p><p style="margin-top:20px;"><a href="{{approval_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Details</a></p>',
                'variables' => ['requester_name', 'decider_name', 'business_name', 'subject_title', 'decision', 'decision_note', 'approval_url'],
            ],
            [
                'slug' => 'team_invitation_accepted',
                'name' => 'Team Invitation Accepted',
                'category' => 'system',
                'subject' => '{{member_name}} joined {{business_name}} on {{site_name}}',
                'body_html' => '<p>Hello {{owner_name}},</p><p><strong>{{member_name}}</strong> ({{member_email}}) accepted your invitation and joined <strong>{{business_name}}</strong> as <strong>{{role_name}}</strong>.</p><p style="margin-top:20px;"><a href="{{team_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Manage Team</a></p>',
                'variables' => ['owner_name', 'member_name', 'member_email', 'business_name', 'role_name', 'team_url'],
            ],
            [
                'slug' => 'team_member_updated',
                'name' => 'Team Role or Access Updated',
                'category' => 'system',
                'subject' => 'Your access on {{business_name}} was updated',
                'body_html' => '<p>Hello {{member_name}},</p><p><strong>{{actor_name}}</strong> updated your membership on <strong>{{business_name}}</strong>: <strong>{{change_summary}}</strong>.</p><p style="margin-top:20px;"><a href="{{workspace_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Open Workspace</a></p>',
                'variables' => ['member_name', 'actor_name', 'business_name', 'change_summary', 'workspace_url'],
            ],
            [
                'slug' => 'workflow_notification',
                'name' => 'Automated Workflow Alert',
                'category' => 'system',
                'subject' => '[{{business_name}}] Workflow Alert: {{rule_name}}',
                'body_html' => '<p>Hello,</p><p>Automation rule <strong>{{rule_name}}</strong> triggered for event <code>{{event_key}}</code> in <strong>{{business_name}}</strong>:</p><p>{{message}}</p>',
                'variables' => ['business_name', 'rule_name', 'event_key', 'message'],
            ],
            [
                'slug' => 'payment_proof_alert',
                'name' => 'Bank Transfer Proof Alert (Internal)',
                'category' => 'transactional',
                'subject' => 'Verify Transfer Proof: {{invoice_number}} ({{amount}}) · {{business_name}}',
                'body_html' => '<p>Hello {{recipient_name}},</p><p><strong>{{customer_name}}</strong> submitted bank transfer proof of <strong>{{amount}}</strong> (Ref: <strong>{{reference}}</strong>) for invoice <strong>{{invoice_number}}</strong>.</p><p>Please review and verify the settlement in your Payments queue:</p><p style="margin-top:20px;"><a href="{{payments_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Review Payment</a></p>',
                'variables' => ['recipient_name', 'customer_name', 'business_name', 'invoice_number', 'amount', 'reference', 'payments_url'],
            ],
            [
                'slug' => 'payment_failed_or_rejected',
                'name' => 'Payment Failed or Proof Rejected',
                'category' => 'transactional',
                'subject' => 'Action Required: Payment Update for Invoice {{invoice_number}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Your recent payment attempt of <strong>{{amount}}</strong> (Ref: <strong>{{reference}}</strong>) for invoice <strong>{{invoice_number}}</strong> could not be confirmed.</p><p>Reason: {{reason}}</p><p style="margin-top:20px;"><a href="{{payment_link}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Retry Payment</a></p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'reference', 'reason', 'payment_link'],
            ],
            [
                'slug' => 'invoice_voided',
                'name' => 'Invoice Voided Notice',
                'category' => 'transactional',
                'subject' => 'Invoice {{invoice_number}} from {{business_name}} has been voided',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Please note that invoice <strong>{{invoice_number}}</strong> ({{amount}}) from <strong>{{business_name}}</strong> has been voided and no payment is required.</p><p>Reason: {{reason}}</p>',
                'variables' => ['customer_name', 'business_name', 'invoice_number', 'amount', 'reason'],
            ],
            [
                'slug' => 'quote_responded',
                'name' => 'Quotation Response Notification',
                'category' => 'transactional',
                'subject' => 'Quotation {{quote_number}} was {{decision}} by {{customer_name}}',
                'body_html' => '<p>Hello {{owner_name}},</p><p><strong>{{customer_name}}</strong> has <strong>{{decision}}</strong> quotation <strong>{{quote_number}}</strong> ({{amount}}).</p><p>{{note}}</p><p style="margin-top:20px;"><a href="{{quote_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Quotation</a></p>',
                'variables' => ['owner_name', 'customer_name', 'business_name', 'quote_number', 'amount', 'decision', 'note', 'quote_url'],
            ],
            [
                'slug' => 'expense_decided',
                'name' => 'Expense Decision Notification',
                'category' => 'system',
                'subject' => 'Expense {{expense_title}} ({{amount}}) was {{decision}}',
                'body_html' => '<p>Hello {{requester_name}},</p><p>Your expense submission <strong>{{expense_title}}</strong> for <strong>{{amount}}</strong> in <strong>{{business_name}}</strong> was <strong>{{decision}}</strong> by <strong>{{decider_name}}</strong>.</p><p>{{note}}</p><p style="margin-top:20px;"><a href="{{finance_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Expenses</a></p>',
                'variables' => ['requester_name', 'decider_name', 'business_name', 'expense_title', 'amount', 'decision', 'note', 'finance_url'],
            ],
            [
                'slug' => 'subscription_payment_failed',
                'name' => 'Subscription Payment Failed / Grace Period',
                'category' => 'billing',
                'subject' => 'Action Required: {{plan_name}} Subscription Payment Failed · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>We could not process your <strong>{{plan_name}}</strong> subscription payment ({{amount}}) for <strong>{{business_name}}</strong>.</p><p>Your workspace is in a grace period until <strong>{{grace_until}}</strong>. Please update billing to avoid service interruption:</p><p style="margin-top:20px;"><a href="{{billing_url}}" style="display:inline-block;background:#B42318;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Update Billing</a></p>',
                'variables' => ['customer_name', 'business_name', 'plan_name', 'amount', 'grace_until', 'billing_url'],
            ],
            [
                'slug' => 'subscription_trial_ending',
                'name' => 'Subscription Trial Ending Soon',
                'category' => 'billing',
                'subject' => 'Your {{plan_name}} trial ends on {{trial_ends_at}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Your <strong>{{plan_name}}</strong> trial for <strong>{{business_name}}</strong> ends on <strong>{{trial_ends_at}}</strong>.</p><p>Choose a plan to keep all premium features active without interruption:</p><p style="margin-top:20px;"><a href="{{billing_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Manage Subscription</a></p>',
                'variables' => ['customer_name', 'business_name', 'plan_name', 'trial_ends_at', 'billing_url'],
            ],
            [
                'slug' => 'subscription_cancelled',
                'name' => 'Subscription Cancelled',
                'category' => 'billing',
                'subject' => 'Subscription Cancelled · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Your <strong>{{plan_name}}</strong> subscription for <strong>{{business_name}}</strong> has been cancelled and will remain accessible until <strong>{{ends_at}}</strong>.</p><p>You can reactivate anytime from Workspace Billing:</p><p style="margin-top:20px;"><a href="{{billing_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Billing</a></p>',
                'variables' => ['customer_name', 'business_name', 'plan_name', 'ends_at', 'billing_url'],
            ],
            [
                'slug' => 'subscription_downgraded',
                'name' => 'Subscription Plan Downgraded',
                'category' => 'billing',
                'subject' => 'Plan Changed to {{new_plan}} · {{business_name}}',
                'body_html' => '<p>Hello {{customer_name}},</p><p>Your workspace <strong>{{business_name}}</strong> has been moved from <strong>{{old_plan}}</strong> to <strong>{{new_plan}}</strong>.</p><p style="margin-top:20px;"><a href="{{billing_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Billing</a></p>',
                'variables' => ['customer_name', 'business_name', 'old_plan', 'new_plan', 'billing_url'],
            ],
            [
                'slug' => 'support_ticket_created',
                'name' => 'Support Ticket Received',
                'category' => 'system',
                'subject' => '[{{ticket_number}}] We received your support request',
                'body_html' => '<p>Hello {{user_name}},</p><p>We received your support ticket <strong>{{ticket_number}}</strong> (<strong>{{subject}}</strong>) for <strong>{{business_name}}</strong>.</p><p>Our team will review and respond shortly.</p><p style="margin-top:20px;"><a href="{{ticket_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View Ticket</a></p>',
                'variables' => ['user_name', 'business_name', 'ticket_number', 'subject', 'ticket_url'],
            ],
            [
                'slug' => 'support_ticket_replied',
                'name' => 'Support Ticket Reply',
                'category' => 'system',
                'subject' => 'Re: [{{ticket_number}}] {{subject}}',
                'body_html' => '<p>Hello {{recipient_name}},</p><p><strong>{{replier_name}}</strong> replied to support ticket <strong>{{ticket_number}}</strong> (Status: <strong>{{status}}</strong>):</p><blockquote style="margin:14px 0;padding:10px 14px;border-left:3px solid #0B5D38;background:#F9FAFB;">{{reply_message}}</blockquote><p style="margin-top:20px;"><a href="{{ticket_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">View &amp; Reply</a></p>',
                'variables' => ['recipient_name', 'replier_name', 'ticket_number', 'subject', 'status', 'reply_message', 'ticket_url'],
            ],
            [
                'slug' => 'data_export_ready',
                'name' => 'Data Export Ready',
                'category' => 'system',
                'subject' => 'Your {{business_name}} data export is ready',
                'body_html' => '<p>Hello {{user_name}},</p><p>Your workspace data export (<strong>{{filename}}</strong>) is ready for download.</p><p style="margin-top:20px;"><a href="{{download_url}}" style="display:inline-block;background:#0B5D38;color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;">Download Export</a></p>',
                'variables' => ['user_name', 'business_name', 'filename', 'download_url'],
            ],
            [
                'slug' => 'data_export_failed',
                'name' => 'Data Export Failed',
                'category' => 'system',
                'subject' => 'Your {{business_name}} data export failed',
                'body_html' => '<p>Hello {{user_name}},</p><p>We could not complete your workspace data export for <strong>{{business_name}}</strong>.</p><p>Reason: {{error_message}}</p><p>Please try again from Data Ownership &amp; Exports.</p>',
                'variables' => ['user_name', 'business_name', 'error_message'],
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
        $brand = PlatformBrand::get();
        $mergedVariables = array_merge([
            'site_name' => $brand['site_name'],
            'support_email' => $brand['support_email'],
            'security_email' => $brand['security_email'],
        ], $variables);

        $subject = $this->interpolate($template->subject, $mergedVariables, raw: true);
        $bodyHtml = $this->interpolate($template->body_html, $mergedVariables, raw: false, rawKeys: $rawKeys);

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
        $brandName = (string) ($variables['business_name'] ?? PlatformBrand::name());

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
     * Queue a templated email asynchronously and record an EmailLog entry.
     *
     * @param  array<string, mixed>  $variables
     * @param  list<array{bytes: string, filename: string, mime: string}>  $attachments
     * @param  list<string>  $rawKeys
     */
    public function queue(
        string $toEmail,
        string $slug,
        array $variables,
        ?int $businessId = null,
        ?int $userId = null,
        ?string $recipientName = null,
        array $attachments = [],
        array $rawKeys = [],
    ): EmailLog {
        $rendered = $this->render($slug, $variables, $businessId, $rawKeys);
        $brandName = (string) ($variables['business_name'] ?? PlatformBrand::name());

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
            Mail::to($toEmail)->queue(new QueuedTemplatedMail(
                emailSubject: $rendered['subject'],
                renderedBodyHtml: $rendered['body_html'],
                brandName: $brandName,
                customAttachments: $attachments,
                emailLogId: $log->id,
            ));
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
        $brand = PlatformBrand::get();
        $mergedVariables = array_merge([
            'site_name' => $brand['site_name'],
            'support_email' => $brand['support_email'],
        ], $variables);
        $subject = $this->interpolate($subjectTemplate, $mergedVariables, raw: true);
        $interpolatedBody = $this->interpolate($messageBody, $mergedVariables, raw: true);
        $renderedBodyHtml = '<div style="font-size:14px;line-height:1.6;color:#1b212d;">'
            .nl2br(e($interpolatedBody), false)
            .'</div>';
        $brandName = (string) ($mergedVariables['business_name'] ?? $brand['site_name']);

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

    /**
     * @return array<string, mixed>
     */
    public function upsertForWorkspace(int $businessId, int $actorId, string $slug, UpsertEmailTemplateData $data): array
    {
        $this->ensureDefaultsSeeded();
        $default = $this->queryAction()->findDefaultBySlug($slug);

        $template = $this->queryAction()->upsertForBusiness(
            businessId: $businessId,
            actorId: $actorId,
            slug: $slug,
            default: $default,
            name: $data->name,
            subject: $data->subject,
            sanitizedBodyHtml: $this->sanitizeHtml($data->bodyHtml),
            isActive: $data->isActive,
        );

        return $this->formatTemplateResource($template, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function resetForWorkspace(int $businessId, string $slug): array
    {
        $this->queryAction()->deleteOverride($businessId, $slug);

        return $this->formatTemplateResource($this->resolve($slug), false);
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    public function previewForWorkspace(int $businessId, string $businessName, string $actorName, string $slug, PreviewEmailTemplateData $data): array
    {
        $vars = $this->sampleVariables($businessName, $actorName);

        if ($data->subject !== null && $data->bodyHtml !== null) {
            return [
                'subject' => $this->interpolate($data->subject, $vars, raw: true),
                'body_html' => $this->sanitizeHtml($this->interpolate($data->bodyHtml, $vars)),
            ];
        }

        $rendered = $this->render($slug, $vars, $businessId);

        return [
            'subject' => $rendered['subject'],
            'body_html' => $this->sanitizeHtml($rendered['body_html']),
        ];
    }

    public function sendTestForWorkspace(
        int $businessId,
        string $businessName,
        int $actorId,
        string $actorName,
        string $actorEmail,
        string $slug,
        SendTestEmailData $data,
    ): EmailLog {
        return $this->send(
            toEmail: $data->recipientEmail ?? $actorEmail,
            slug: $slug,
            variables: $this->sampleVariables($businessName, $actorName),
            businessId: $businessId,
            userId: $actorId,
            recipientName: $actorName,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTemplateResource(EmailTemplate $template, bool $isCustomized): array
    {
        return [
            'slug' => $template->slug,
            'name' => $template->name,
            'category' => $template->category,
            'subject' => $template->subject,
            'body_html' => $template->body_html,
            'variables' => $template->variables ?? [],
            'is_active' => $template->is_active,
            'is_customized' => $isCustomized,
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sampleVariables(string $businessName, string $userName): array
    {
        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost'), '/');
        $brand = PlatformBrand::get();

        return [
            'site_name' => $brand['site_name'],
            'support_email' => $brand['support_email'],
            'customer_name' => 'Ada Okafor',
            'business_name' => $businessName,
            'invoice_number' => 'INV-2026-0042',
            'quote_number' => 'QT-2026-0014',
            'credit_note_number' => 'CN-2026-0003',
            'receipt_number' => 'RCP-2026-0018',
            'amount' => '₦150,000.00',
            'amount_paid' => '₦75,000.00',
            'balance_due' => '₦75,000.00',
            'due_date' => now()->addDays(14)->format('d M Y'),
            'valid_until' => now()->addDays(14)->format('d M Y'),
            'days_overdue' => 5,
            'reference' => 'TRF-2026-88412',
            'reason' => 'Overpayment adjustment / return',
            'payment_link' => "{$frontendBase}/i/sample-token",
            'quote_link' => "{$frontendBase}/i/sample-quote",
            'receipt_link' => "{$frontendBase}/r/sample-token",
            'statement_link' => "{$frontendBase}/s/sample-token",
            'statement_period' => now()->format('F Y'),
            'total_billed' => '₦450,000.00',
            'total_paid' => '₦300,000.00',
            'billing_cycle' => 'Monthly',
            'plan_name' => 'Growth',
            'renewal_date' => now()->addMonth()->format('d M Y'),
            'custom_message' => 'Thank you for your continued partnership.',
            'offer_headline' => '20% Off Annual Retainers',
            'offer_body' => 'Lock in your annual plan before month-end to enjoy 20% off.',
            'promo_code' => 'SAVE20',
            'expiry_date' => now()->addDays(10)->format('d M Y'),
            'cta_url' => $frontendBase,
            'cta_label' => 'Claim Offer',
            'approver_name' => $userName,
            'requester_name' => 'Tunde Adeyemi',
            'decider_name' => $userName,
            'decision' => 'approved',
            'decision_note' => 'Approved for immediate processing.',
            'subject_title' => 'Invoice INV-2026-0042',
            'approval_url' => "{$frontendBase}/approvals",
            'invitee_name' => 'Chidi Nwosu',
            'inviter_name' => $userName,
            'owner_name' => $userName,
            'member_name' => 'Chidi Nwosu',
            'member_email' => 'chidi@acme.ng',
            'actor_name' => $userName,
            'change_summary' => 'Role updated to Accountant',
            'workspace_url' => "{$frontendBase}/dashboard",
            'team_url' => "{$frontendBase}/team",
            'role_name' => 'Accountant',
            'accept_url' => "{$frontendBase}/accept-invitation/sample",
            'expires_at' => now()->addDays(7)->format('d M Y'),
            'recipient_name' => $userName,
            'payments_url' => "{$frontendBase}/payments",
            'quote_url' => "{$frontendBase}/quotes",
            'expense_title' => 'EXP-2026-0012 (Office Internet)',
            'finance_url' => "{$frontendBase}/expenses",
            'note' => 'No additional notes.',
            'rule_name' => 'High Value Invoice Alert',
            'event_key' => 'invoice.sent',
            'message' => 'An invoice above ₦500,000 was sent.',
            'user_name' => $userName,
            'code' => '482910',
            'verify_url' => "{$frontendBase}/verify",
            'reset_url' => "{$frontendBase}/reset",
        ];
    }
}
