<?php

namespace Modules\Notifications\Http\Controllers;

use Modules\Customers\Models\Customer;
use Modules\Notifications\Http\Requests\SendCustomEmailRequest;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;
use App\Http\Controllers\Controller;
use Modules\Notifications\Models\EmailLog;
use Modules\Notifications\Models\EmailTemplate;
use Modules\Notifications\Services\EmailTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function upsert(Request $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.edit');

        $this->emailTemplates->ensureDefaultsSeeded();
        $default = EmailTemplate::whereNull('business_id')->where('slug', $slug)->firstOrFail();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'subject' => ['required', 'string', 'max:200'],
            'body_html' => ['required', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $template = EmailTemplate::updateOrCreate(
            ['business_id' => $business->id, 'slug' => $slug],
            [
                'name' => $data['name'] ?? $default->name,
                'category' => $default->category,
                'subject' => $data['subject'],
                'body_html' => $data['body_html'],
                'variables' => $default->variables,
                'is_active' => $data['is_active'] ?? true,
                'updated_by' => $request->user()->id,
            ]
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

        EmailTemplate::where('business_id', $business->id)->where('slug', $slug)->delete();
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

    public function preview(Request $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:200'],
            'body_html' => ['nullable', 'string'],
        ]);

        $vars = $this->sampleVariables($business->name, $request->user()->name);

        if (! empty($data['subject']) && ! empty($data['body_html'])) {
            return response()->json([
                'subject' => $this->emailTemplates->interpolate($data['subject'], $vars, raw: true),
                'body_html' => $this->emailTemplates->interpolate($data['body_html'], $vars),
            ]);
        }

        $rendered = $this->emailTemplates->render($slug, $vars, $business->id);

        return response()->json([
            'subject' => $rendered['subject'],
            'body_html' => $rendered['body_html'],
        ]);
    }

    public function sendTest(Request $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.send');

        $data = $request->validate([
            'recipient_email' => ['nullable', 'email', 'max:160'],
        ]);

        $toEmail = $data['recipient_email'] ?? $request->user()->email;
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

        $validated = $request->validated();
        $type = (string) $validated['type'];
        $audience = (string) ($validated['audience'] ?? ($type === 'personal' ? 'custom_email' : 'all_customers'));
        $recipients = [];

        if ($type === 'personal') {
            if ($audience === 'single_customer' || ! empty($validated['customer_id'])) {
                $rawCustomerId = trim((string) ($validated['customer_id'] ?? ''));
                $customer = Customer::where('business_id', $business->id)
                    ->where(function ($q) use ($rawCustomerId): void {
                        $q->where('uuid', $rawCustomerId);
                        if (ctype_digit($rawCustomerId)) {
                            $q->orWhere('id', (int) $rawCustomerId);
                        }
                    })
                    ->first();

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
                $email = trim((string) ($validated['recipient_email'] ?? ''));
                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return response()->json(['message' => 'Please provide a valid recipient email address.'], 422);
                }
                $recipients[strtolower($email)] = [
                    'email' => $email,
                    'name' => trim((string) ($validated['recipient_name'] ?? '')) ?: 'Valued Customer',
                ];
            }
        } else {
            if ($audience === 'all_customers') {
                $customers = Customer::where('business_id', $business->id)
                    ->whereNotNull('email')
                    ->where('email', '!=', '')
                    ->orderBy('id')
                    ->limit(200)
                    ->get();
                foreach ($customers as $c) {
                    if (filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($c->email)] = [
                            'email' => $c->email,
                            'name' => $c->name ?: ($c->company_name ?: 'Valued Customer'),
                        ];
                    }
                }
            } elseif ($audience === 'selected_customers') {
                $rawIds = array_values(array_filter((array) ($validated['customer_ids'] ?? [])));
                if ($rawIds === []) {
                    return response()->json(['message' => 'Select at least one customer to send to.'], 422);
                }
                $numericIds = array_values(array_filter($rawIds, fn ($v) => ctype_digit((string) $v)));
                $customers = Customer::where('business_id', $business->id)
                    ->where(function ($q) use ($rawIds, $numericIds): void {
                        $q->whereIn('uuid', $rawIds);
                        if ($numericIds !== []) {
                            $q->orWhereIn('id', array_map('intval', $numericIds));
                        }
                    })
                    ->get();
                foreach ($customers as $c) {
                    if (! empty($c->email) && filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($c->email)] = [
                            'email' => $c->email,
                            'name' => $c->name ?: ($c->company_name ?: 'Valued Customer'),
                        ];
                    }
                }
            } else {
                foreach ((array) ($validated['recipient_emails'] ?? []) as $rawEmail) {
                    $email = trim((string) $rawEmail);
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

        $slug = $type === 'promotional' ? 'promotional_mail' : 'personal_mail';
        $logs = [];
        $sentCount = 0;
        $failedCount = 0;

        foreach ($recipients as $recipient) {
            $log = $this->emailTemplates->sendCustom(
                toEmail: $recipient['email'],
                subjectTemplate: (string) $validated['subject'],
                messageBody: (string) $validated['message'],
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

        $audit->log($business, $request->user(), "email.{$type}_sent", $business, [
            'audience' => $audience,
            'total_recipients' => count($recipients),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'subject' => $validated['subject'],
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

        $logs = EmailLog::where('business_id', $business->id)
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json(['logs' => $logs]);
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
            'receipt_number' => 'RCP-2026-0018',
            'amount' => '₦150,000.00',
            'due_date' => now()->addDays(14)->format('d M Y'),
            'days_overdue' => 5,
            'payment_link' => 'https://collect.ng/i/sample-token',
            'receipt_link' => 'https://collect.ng/r/sample-token',
            'custom_message' => 'Thank you for your continued partnership.',
            'invitee_name' => 'Chidi Nwosu',
            'inviter_name' => $userName,
            'role_name' => 'Accountant',
            'accept_url' => 'https://collect.ng/accept-invitation/sample',
            'expires_at' => now()->addDays(7)->format('d M Y'),
            'user_name' => $userName,
            'code' => '482910',
            'verify_url' => 'https://collect.ng/verify',
            'reset_url' => 'https://collect.ng/reset',
        ];
    }
}
