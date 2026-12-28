<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Notifications\Data\PreviewEmailTemplateData;
use Modules\Notifications\Data\SendCustomEmailData;
use Modules\Notifications\Data\SendTestEmailData;
use Modules\Notifications\Data\UpsertEmailTemplateData;
use Modules\Notifications\Http\Requests\PreviewEmailTemplateRequest;
use Modules\Notifications\Http\Requests\SendCustomEmailRequest;
use Modules\Notifications\Http\Requests\SendTestEmailRequest;
use Modules\Notifications\Http\Requests\UpsertEmailTemplateRequest;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;

class EmailSystemController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly EmailTemplateService $emailTemplates,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json([
            'templates' => $this->emailTemplates->listForBusiness($business->id),
        ]);
    }

    public function upsert(UpsertEmailTemplateRequest $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.edit');

        $this->emailTemplates->ensureDefaultsSeeded();
        $default = $this->emailTemplates->queries()->findDefaultBySlug($slug);
        $data = UpsertEmailTemplateData::fromRequest($request->validated());

        $template = $this->emailTemplates->queries()->upsertForBusiness(
            businessId: $business->id,
            actorId: $request->user()->id,
            slug: $slug,
            default: $default,
            name: $data->name,
            subject: $data->subject,
            sanitizedBodyHtml: $this->emailTemplates->sanitizeHtml($data->bodyHtml),
            isActive: $data->isActive,
        );

        return response()->json([
            'template' => [
                'slug' => $template->slug,
                'name' => $template->name,
                'category' => $template->category,
                'subject' => $template->subject,
                'body_html' => $template->body_html,
                'variables' => $template->variables ?? [],
                'is_active' => $template->is_active,
                'is_customized' => true,
                'updated_at' => $template->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function reset(Request $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.edit');

        $this->emailTemplates->queries()->deleteOverride($business->id, $slug);
        $default = $this->emailTemplates->resolve($slug);

        return response()->json([
            'template' => [
                'slug' => $default->slug,
                'name' => $default->name,
                'category' => $default->category,
                'subject' => $default->subject,
                'body_html' => $default->body_html,
                'variables' => $default->variables ?? [],
                'is_active' => $default->is_active,
                'is_customized' => false,
                'updated_at' => $default->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function preview(PreviewEmailTemplateRequest $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        $data = PreviewEmailTemplateData::fromRequest($request->validated());
        $vars = $this->sampleVariables($business->name, $request->user()->name);

        if ($data->subject !== null && $data->bodyHtml !== null) {
            return response()->json([
                'subject' => $this->emailTemplates->interpolate($data->subject, $vars, raw: true),
                'body_html' => $this->emailTemplates->sanitizeHtml(
                    $this->emailTemplates->interpolate($data->bodyHtml, $vars)
                ),
            ]);
        }

        $rendered = $this->emailTemplates->render($slug, $vars, $business->id);

        return response()->json([
            'subject' => $rendered['subject'],
            'body_html' => $this->emailTemplates->sanitizeHtml($rendered['body_html']),
        ]);
    }

    public function sendTest(SendTestEmailRequest $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.send');

        $data = SendTestEmailData::fromRequest($request->validated());
        $toEmail = $data->recipientEmail ?? $request->user()->email;
        $vars = $this->sampleVariables($business->name, $request->user()->name);

        $log = $this->emailTemplates->send(
            toEmail: $toEmail,
            slug: $slug,
            variables: $vars,
            businessId: $business->id,
            userId: $request->user()->id,
            recipientName: $request->user()->name,
        );

        return response()->json(['log' => $log]);
    }

    public function sendCustom(SendCustomEmailRequest $request, AuditLogger $audit): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.send');

        $data = SendCustomEmailData::fromRequest($request->validated());
        $queries = $this->emailTemplates->queries();
        $recipients = [];

        if ($data->type === 'personal') {
            if ($data->audience === 'single_customer' || $data->customerId !== null) {
                $customer = $queries->findCustomerForBusiness($business, (string) $data->customerId);
                if (! $customer) {
                    return response()->json(['message' => 'Customer not found in this workspace.'], 404);
                }
                if (empty($customer->email) || ! filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
                    return response()->json(['message' => 'Selected customer does not have a valid email address.'], 422);
                }
                $recipients[strtolower($customer->email)] = [
                    'email' => $customer->email,
                    'name' => $customer->name ?: ($customer->company_name ?: 'Valued Customer'),
                ];
            } else {
                $email = (string) ($data->recipientEmail ?? '');
                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return response()->json(['message' => 'Please provide a valid recipient email address.'], 422);
                }
                $recipients[strtolower($email)] = [
                    'email' => $email,
                    'name' => $data->recipientName ?: 'Valued Customer',
                ];
            }
        } else {
            if ($data->audience === 'all_customers') {
                foreach ($queries->allEmailCustomersForBusiness($business) as $c) {
                    if (filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($c->email)] = [
                            'email' => $c->email,
                            'name' => $c->name ?: ($c->company_name ?: 'Valued Customer'),
                        ];
                    }
                }
            } elseif ($data->audience === 'selected_customers') {
                if ($data->customerIds === []) {
                    return response()->json(['message' => 'Select at least one customer to send to.'], 422);
                }
                foreach ($queries->selectedCustomersForBusiness($business, $data->customerIds) as $c) {
                    if (! empty($c->email) && filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($c->email)] = [
                            'email' => $c->email,
                            'name' => $c->name ?: ($c->company_name ?: 'Valued Customer'),
                        ];
                    }
                }
            } else {
                foreach ($data->recipientEmails as $rawEmail) {
                    $email = trim($rawEmail);
                    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($email)] = [
                            'email' => $email,
                            'name' => 'Valued Customer',
                        ];
                    }
                }
            }
        }

        if ($recipients === []) {
            return response()->json(['message' => 'No valid recipient email addresses found for this selection.'], 422);
        }

        $slug = $data->type === 'promotional' ? 'promotional_mail' : 'personal_mail';
        $logs = [];
        $sentCount = 0;
        $failedCount = 0;

        foreach ($recipients as $recipient) {
            $log = $this->emailTemplates->sendCustom(
                toEmail: $recipient['email'],
                subjectTemplate: $data->subject,
                messageBody: $data->message,
                slug: $slug,
                variables: [
                    'customer_name' => $recipient['name'],
                    'business_name' => $business->name,
                ],
                businessId: $business->id,
                userId: $request->user()->id,
                recipientName: $recipient['name'],
            );
            $logs[] = $log;
            if ($log->status === 'sent') {
                $sentCount++;
            } else {
                $failedCount++;
            }
        }

        $audit->log($business, $request->user(), "email.{$data->type}_sent", $business, [
            'audience' => $data->audience,
            'total_recipients' => count($recipients),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'subject' => $data->subject,
        ], $request->ip());

        return response()->json([
            'status' => $failedCount === 0 ? 'sent' : ($sentCount > 0 ? 'partial' : 'failed'),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'total' => count($recipients),
            'logs' => $logs,
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json([
            'logs' => $this->emailTemplates->queries()->latestLogsForBusiness($business->id),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleVariables(string $businessName, string $userName): array
    {
        return [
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
            'payment_link' => 'https://tynbook.ng/i/sample-token',
            'quote_link' => 'https://tynbook.ng/i/sample-quote',
            'receipt_link' => 'https://tynbook.ng/r/sample-token',
            'statement_link' => 'https://tynbook.ng/s/sample-token',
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
            'cta_url' => 'https://tynbook.ng',
            'cta_label' => 'Claim Offer',
            'approver_name' => $userName,
            'requester_name' => 'Tunde Adeyemi',
            'decider_name' => $userName,
            'decision' => 'approved',
            'decision_note' => 'Approved for immediate processing.',
            'subject_title' => 'Invoice INV-2026-0042',
            'approval_url' => 'https://tynbook.ng/approvals',
            'invitee_name' => 'Chidi Nwosu',
            'inviter_name' => $userName,
            'owner_name' => $userName,
            'member_name' => 'Chidi Nwosu',
            'member_email' => 'chidi@acme.ng',
            'actor_name' => $userName,
            'change_summary' => 'Role updated to Accountant',
            'workspace_url' => 'https://tynbook.ng/dashboard',
            'team_url' => 'https://tynbook.ng/team',
            'role_name' => 'Accountant',
            'accept_url' => 'https://tynbook.ng/accept-invitation/sample',
            'expires_at' => now()->addDays(7)->format('d M Y'),
            'recipient_name' => $userName,
            'payments_url' => 'https://tynbook.ng/payments',
            'quote_url' => 'https://tynbook.ng/quotes',
            'expense_title' => 'EXP-2026-0012 (Office Internet)',
            'finance_url' => 'https://tynbook.ng/expenses',
            'note' => 'No additional notes.',
            'rule_name' => 'High Value Invoice Alert',
            'event_key' => 'invoice.sent',
            'message' => 'An invoice above ₦500,000 was sent.',
            'user_name' => $userName,
            'code' => '482910',
            'verify_url' => 'https://tynbook.ng/verify',
            'reset_url' => 'https://tynbook.ng/reset',
        ];
    }
}
