<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Services\ModuleManager;

use Modules\Notifications\Services\InAppNotificationService;

use Modules\Notifications\Mail\InvoiceChaserMail;
use Modules\Workspace\Models\Business;
use Modules\Crm\Models\CrmActivity;
use Modules\Operations\Models\Task;
use Modules\Operations\Models\WorkflowRule;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Actions\RecordWorkflowExecutionAction;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

class WorkflowEngineService
{
    public const SUPPORTED_TRIGGERS = [
        'invoice.created',
        'invoice.sent',
        'invoice.paid',
        'invoice.overdue',
        'invoice.disputed',
        'payment.confirmed',
        'quote.approved',
        'credit_note.issued',
        'recurring_invoice.generated',
        'customer.created',
        'expense.approval_requested',
        'expense.approved',
        'expense.paid',
        'inventory.low_stock',
        'sales_order.confirmed',
        'task.completed',
        'approval.overdue',
        'lead.created',
        'deal.won',
    ];

    /**
     * Structured metadata describing every supported automation trigger.
     *
     * @return list<array{event: string, label: string, group: string, description: string, placeholders: list<string>}>
     */
    public static function triggerCatalog(): array
    {
        return [
            ['event' => 'invoice.created', 'label' => 'Invoice Created', 'group' => 'Invoicing', 'description' => 'Fires whenever a new draft or sent invoice is created.', 'placeholders' => ['invoice_number', 'title', 'amount', 'currency', 'customer_name']],
            ['event' => 'invoice.sent', 'label' => 'Invoice Sent', 'group' => 'Invoicing', 'description' => 'Fires when an invoice is issued or emailed to a client.', 'placeholders' => ['invoice_number', 'amount', 'currency', 'customer_name', 'recipient_email']],
            ['event' => 'invoice.paid', 'label' => 'Invoice Paid in Full', 'group' => 'Invoicing', 'description' => 'Fires when an invoice reaches zero balance.', 'placeholders' => ['invoice_number', 'amount', 'currency', 'customer_name', 'payment_method']],
            ['event' => 'invoice.overdue', 'label' => 'Invoice Overdue', 'group' => 'Invoicing', 'description' => 'Fires when an unpaid invoice passes its due date.', 'placeholders' => ['invoice_number', 'amount', 'days_overdue', 'customer_name', 'recipient_email']],
            ['event' => 'invoice.disputed', 'label' => 'Invoice Disputed', 'group' => 'Invoicing', 'description' => 'Fires when a customer or team member flags a billing dispute.', 'placeholders' => ['invoice_number', 'title', 'customer_name']],
            ['event' => 'payment.confirmed', 'label' => 'Payment Confirmed', 'group' => 'Finance', 'description' => 'Fires whenever a bank transfer or gateway payment is confirmed.', 'placeholders' => ['reference', 'amount', 'currency', 'invoice_number', 'payment_method']],
            ['event' => 'quote.approved', 'label' => 'Quote / Proforma Approved', 'group' => 'Invoicing', 'description' => 'Fires when a customer or manager approves a quotation/proforma.', 'placeholders' => ['invoice_number', 'title', 'amount', 'customer_name']],
            ['event' => 'credit_note.issued', 'label' => 'Credit Note Issued', 'group' => 'Invoicing', 'description' => 'Fires when a credit note reduces an invoice receivable.', 'placeholders' => ['reference', 'invoice_number', 'amount', 'customer_name']],
            ['event' => 'recurring_invoice.generated', 'label' => 'Recurring Invoice Generated', 'group' => 'Invoicing', 'description' => 'Fires when a retainer schedule automatically creates an invoice.', 'placeholders' => ['title', 'invoice_number', 'amount', 'customer_name']],
            ['event' => 'customer.created', 'label' => 'Customer Added', 'group' => 'Customers & CRM', 'description' => 'Fires when a new customer profile is added to the directory.', 'placeholders' => ['customer_name', 'title', 'recipient_email']],
            ['event' => 'expense.approval_requested', 'label' => 'Expense Approval Requested', 'group' => 'Finance', 'description' => 'Fires when staff submit an expense or bill for approval.', 'placeholders' => ['title', 'reference', 'amount', 'category', 'vendor_name']],
            ['event' => 'expense.approved', 'label' => 'Expense / Bill Approved', 'group' => 'Finance', 'description' => 'Fires when an expense or supplier bill is approved.', 'placeholders' => ['title', 'reference', 'amount', 'category', 'actor_name']],
            ['event' => 'expense.paid', 'label' => 'Expense / Bill Paid', 'group' => 'Finance', 'description' => 'Fires when an approved expense or bill is marked paid.', 'placeholders' => ['title', 'reference', 'amount', 'category', 'payment_method']],
            ['event' => 'inventory.low_stock', 'label' => 'Low Stock Alert', 'group' => 'Inventory', 'description' => 'Fires when stock falls below a product reorder point.', 'placeholders' => ['item_name', 'sku', 'quantity', 'reorder_level']],
            ['event' => 'sales_order.confirmed', 'label' => 'Sales Order Confirmed', 'group' => 'Sales', 'description' => 'Fires when a sales order moves to confirmed fulfilment.', 'placeholders' => ['reference', 'amount', 'customer_name']],
            ['event' => 'task.completed', 'label' => 'Task Completed', 'group' => 'Operations', 'description' => 'Fires when an operational task is marked completed.', 'placeholders' => ['task_title', 'actor_name']],
            ['event' => 'approval.overdue', 'label' => 'Pending Approval Overdue', 'group' => 'Operations', 'description' => 'Fires when a pending approval stage sits unreviewed past the configured delay threshold.', 'placeholders' => ['title', 'reference', 'amount', 'currency', 'actor_name', 'stage_label', 'hours_pending']],
            ['event' => 'lead.created', 'label' => 'CRM Lead Created', 'group' => 'Customers & CRM', 'description' => 'Fires when a new lead enters the CRM pipeline.', 'placeholders' => ['title', 'stage', 'customer_name']],
            ['event' => 'deal.won', 'label' => 'CRM Deal Won', 'group' => 'Customers & CRM', 'description' => 'Fires when a pipeline opportunity closes as won.', 'placeholders' => ['title', 'amount', 'stage', 'customer_name']],
        ];
    }

    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly InAppNotificationService $notifications,
    ) {}

    public function seedDefaults(Business $business): void
    {
        $this->tenancy->runForBusiness($business, function (): void {
            if (WorkflowRule::count() > 0) {
                return;
            }

            $defaults = [
                [
                    'name' => 'Notify Manager on Expense Approval Request',
                    'trigger_event' => 'expense.approval_requested',
                    'conditions' => ['min_amount_kobo' => 0],
                    'actions' => [
                        [
                            'type' => 'send_in_app_notification',
                            'title' => 'Expense Approval Needed',
                            'body' => 'An expense ({{title}}) for {{amount}} awaits review.',
                            'severity' => 'warning',
                            'action_url' => '/finance',
                        ],
                    ],
                ],
                [
                    'name' => 'Low Stock Alert & Restock Task',
                    'trigger_event' => 'inventory.low_stock',
                    'conditions' => [],
                    'actions' => [
                        [
                            'type' => 'send_in_app_notification',
                            'title' => 'Low Stock Alert: {{item_name}}',
                            'body' => 'SKU {{sku}} dropped to {{quantity}} unit(s) (reorder threshold: {{reorder_level}}).',
                            'severity' => 'critical',
                            'action_url' => '/inventory',
                        ],
                        [
                            'type' => 'create_task',
                            'title' => 'Reorder {{item_name}} ({{sku}})',
                            'priority' => 'high',
                        ],
                    ],
                ],
                [
                    'name' => 'Celebrate Confirmed Payment',
                    'trigger_event' => 'payment.confirmed',
                    'conditions' => [],
                    'actions' => [
                        [
                            'type' => 'send_in_app_notification',
                            'title' => 'Payment Confirmed',
                            'body' => 'Payment {{reference}} ({{amount}}) confirmed for {{invoice_number}}.',
                            'severity' => 'success',
                            'action_url' => '/payments',
                        ],
                    ],
                ],
                [
                    'name' => 'Notify Creator on Task Completion',
                    'trigger_event' => 'task.completed',
                    'conditions' => [],
                    'actions' => [
                        [
                            'type' => 'send_in_app_notification',
                            'title' => 'Task Completed: {{task_title}}',
                            'body' => '{{actor_name}} marked task "{{task_title}}" complete.',
                            'severity' => 'info',
                            'action_url' => '/operations',
                        ],
                    ],
                ],
            ];

            foreach ($defaults as $rule) {
                WorkflowRule::create($rule + ['is_active' => true]);
            }
        });
    }

    /**
     * Execute matching tenant automation rules for a Business OS domain event.
     *
     * @param  array<string, mixed>  $context
     */
    public function trigger(Business $business, string $event, array $context = [], ?User $actor = null): int
    {
        if (! app(ModuleManager::class)->isEnabled($business, 'workflows')) {
            return 0;
        }

        $modules = app(ModuleManager::class);

        return $this->tenancy->runForBusiness($business, function () use ($business, $event, $context, $actor, $modules): int {
            $rules = WorkflowRule::where('trigger_event', $event)
                ->where('is_active', true)
                ->get();

            $executed = 0;

            foreach ($rules as $rule) {
                if (! $this->matchesConditions($rule->conditions ?? [], $context)) {
                    continue;
                }

                $summaries = [];
                foreach ((array) $rule->actions as $action) {
                    $type = (string) ($action['type'] ?? '');
                    if ($type === 'send_in_app_notification') {
                        $title = $this->interpolate((string) ($action['title'] ?? $rule->name), $context);
                        $body = $this->interpolate((string) ($action['body'] ?? "Triggered {$event}"), $context);
                        $targetUserId = isset($action['user_id'])
                            ? (int) $action['user_id']
                            : (isset($context['notify_user_id']) ? (int) $context['notify_user_id'] : $business->owner_id);

                        $this->notifications->notify(
                            $business,
                            $event,
                            $title,
                            $body,
                            $targetUserId,
                            $actor?->id,
                            (string) ($action['severity'] ?? 'info'),
                            isset($action['action_url']) ? (string) $action['action_url'] : null,
                            isset($context['entity_type']) ? (string) $context['entity_type'] : null,
                            isset($context['entity_id']) ? (int) $context['entity_id'] : null,
                            $context
                        );
                        $summaries[] = "in_app:{$title}";
                    } elseif ($type === 'create_task') {
                        if (! $modules->isEnabled($business, 'operations')) {
                            $summaries[] = 'task:skipped_module_disabled';
                            continue;
                        }
                        $taskTitle = $this->interpolate((string) ($action['title'] ?? 'Follow up'), $context);
                        $assigneeId = isset($action['assignee_id'])
                            ? (int) $action['assignee_id']
                            : (isset($context['notify_user_id']) ? (int) $context['notify_user_id'] : $business->owner_id);
                        $dueDays = max(1, min(90, (int) ($action['due_days'] ?? 2)));

                        Task::create([
                            'title' => mb_substr($taskTitle, 0, 180),
                            'description' => $this->interpolate((string) ($action['description'] ?? "Auto-created by workflow '{$rule->name}'"), $context),
                            'assignee_id' => $assigneeId,
                            'created_by' => $actor?->id ?? $business->owner_id,
                            'status' => 'todo',
                            'priority' => (string) ($action['priority'] ?? 'medium'),
                            'due_date' => now()->addDays($dueDays)->toDateString(),
                        ]);
                        $summaries[] = "task:{$taskTitle}";
                    } elseif ($type === 'log_activity' && isset($context['entity_type'], $context['entity_id'])) {
                        if (! $modules->isEnabled($business, 'crm')) {
                            $summaries[] = 'crm_activity:skipped_module_disabled';
                            continue;
                        }
                        $subject = $this->interpolate((string) ($action['subject'] ?? $rule->name), $context);
                        CrmActivity::create([
                            'entity_type' => (string) $context['entity_type'],
                            'entity_id' => (int) $context['entity_id'],
                            'activity_type' => (string) ($action['activity_type'] ?? 'follow_up'),
                            'subject' => mb_substr($subject, 0, 180),
                            'body' => $this->interpolate((string) ($action['body'] ?? ''), $context),
                            'user_id' => $actor?->id ?? $business->owner_id,
                        ]);
                        $summaries[] = "crm_activity:{$subject}";
                    } elseif ($type === 'send_email') {
                        $to = trim((string) ($action['recipient_email'] ?? $context['recipient_email'] ?? ''));
                        if ($to !== '') {
                            try {
                                if (filter_var($to, FILTER_VALIDATE_EMAIL)) {
                                    $subject = $this->interpolate((string) ($action['subject'] ?? $action['title'] ?? $rule->name), $context);
                                    $msg = $this->interpolate((string) ($action['body'] ?? "Automated notice from {$business->name}"), $context);
                                    \Modules\Workspace\Events\WorkflowEmailRequestedEvent::dispatch(
                                        $business,
                                        $to,
                                        $subject,
                                        $event,
                                        $msg,
                                    );
                                    $summaries[] = "email:{$to}";
                                }
                            } catch (Throwable) {
                                $summaries[] = 'email:skipped';
                            }
                        }
                    } elseif ($type === 'send_webhook' && ! empty($action['webhook_url'])) {
                        try {
                            $url = SecurityHelpers::assertSafeOutboundUrl((string) $action['webhook_url']);
                            $payload = [
                                'event' => $event,
                                'rule_id' => $rule->id,
                                'rule_name' => $rule->name,
                                'business_uuid' => $business->uuid,
                                'message' => $this->interpolate((string) ($action['body'] ?? $rule->name), $context),
                                'context' => $context,
                                'triggered_at' => now()->toIso8601String(),
                            ];
                            $resp = Http::withOptions(['allow_redirects' => false])
                                ->timeout(5)
                                ->post($url, $payload);
                            $summaries[] = $resp->successful()
                                ? 'webhook:ok'
                                : 'webhook:http_'.$resp->status();
                        } catch (Throwable) {
                            $summaries[] = 'webhook:failed';
                        }
                    }
                }

                app(RecordWorkflowExecutionAction::class)->execute($rule, $event, $context, $summaries);
                $executed++;
            }

            return $executed;
        });
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @param  array<string, mixed>  $context
     */
    public function matchesConditions(array $conditions, array $context): bool
    {
        if (isset($conditions['min_amount_kobo'])) {
            $amt = (int) ($context['amount_kobo'] ?? 0);
            if ($amt < (int) $conditions['min_amount_kobo']) {
                return false;
            }
        }

        if (isset($conditions['max_amount_kobo'])) {
            $amt = (int) ($context['amount_kobo'] ?? 0);
            if ($amt > (int) $conditions['max_amount_kobo']) {
                return false;
            }
        }

        if (! empty($conditions['category'])) {
            if (mb_strtolower((string) ($context['category'] ?? '')) !== mb_strtolower((string) $conditions['category'])) {
                return false;
            }
        }

        if (! empty($conditions['stage'])) {
            if (mb_strtolower((string) ($context['stage'] ?? '')) !== mb_strtolower((string) $conditions['stage'])) {
                return false;
            }
        }

        if (! empty($conditions['currency'])) {
            $ctxCurrency = strtoupper((string) ($context['currency'] ?? ''));
            if ($ctxCurrency !== strtoupper((string) $conditions['currency'])) {
                return false;
            }
        }

        if (! empty($conditions['payment_method'])) {
            if (mb_strtolower((string) ($context['payment_method'] ?? '')) !== mb_strtolower((string) $conditions['payment_method'])) {
                return false;
            }
        }

        if (isset($conditions['min_days_overdue'])) {
            $days = (int) ($context['days_overdue'] ?? 0);
            if ($days < (int) $conditions['min_days_overdue']) {
                return false;
            }
        }

        if (! empty($conditions['contains_text'])) {
            $needle = mb_strtolower(trim((string) $conditions['contains_text']));
            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    (string) ($context['title'] ?? ''),
                    (string) ($context['reference'] ?? ''),
                    (string) ($context['invoice_number'] ?? ''),
                    (string) ($context['customer_name'] ?? ''),
                    (string) ($context['vendor_name'] ?? ''),
                    (string) ($context['item_name'] ?? ''),
                    (string) ($context['description'] ?? ''),
                ])));
                if ($haystack === '' || ! str_contains($haystack, $needle)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function interpolate(string $template, array $context): string
    {
        $replacements = [];
        foreach ($context as $key => $val) {
            if (is_scalar($val)) {
                $replacements['{{'.$key.'}}'] = (string) $val;
            }
        }

        return strtr($template, $replacements);
    }
}
