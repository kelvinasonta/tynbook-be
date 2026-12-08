<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Services\ModuleManager;

use Modules\Notifications\Services\InAppNotificationService;

use Modules\Notifications\Mail\InvoiceChaserMail;
use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\CrmActivity;
use Modules\Shared\Models\Tenant\Task;
use Modules\Shared\Models\Tenant\WorkflowLog;
use Modules\Shared\Models\Tenant\WorkflowRule;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\Mail;
use Throwable;

class WorkflowEngineService
{
    public const SUPPORTED_TRIGGERS = [
        'invoice.overdue',
        'payment.confirmed',
        'inventory.low_stock',
        'quote.approved',
        'customer.created',
        'expense.approval_requested',
        'task.completed',
        'lead.created',
        'deal.won',
        'sales_order.confirmed',
    ];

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

        return $this->tenancy->runForBusiness($business, function () use ($business, $event, $context, $actor): int {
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
                        $taskTitle = $this->interpolate((string) ($action['title'] ?? 'Follow up'), $context);
                        $assigneeId = isset($action['assignee_id'])
                            ? (int) $action['assignee_id']
                            : (isset($context['notify_user_id']) ? (int) $context['notify_user_id'] : $business->owner_id);

                        Task::create([
                            'title' => mb_substr($taskTitle, 0, 180),
                            'description' => $this->interpolate((string) ($action['description'] ?? "Auto-created by workflow '{$rule->name}'"), $context),
                            'assignee_id' => $assigneeId,
                            'created_by' => $actor?->id ?? $business->owner_id,
                            'status' => 'todo',
                            'priority' => (string) ($action['priority'] ?? 'medium'),
                            'due_date' => now()->addDays(2)->toDateString(),
                        ]);
                        $summaries[] = "task:{$taskTitle}";
                    } elseif ($type === 'log_activity' && isset($context['entity_type'], $context['entity_id'])) {
                        $subject = $this->interpolate((string) ($action['subject'] ?? $rule->name), $context);
                        CrmActivity::create([
                            'entity_type' => (string) $context['entity_type'],
                            'entity_id' => (int) $context['entity_id'],
                            'activity_type' => 'follow_up',
                            'subject' => mb_substr($subject, 0, 180),
                            'body' => $this->interpolate((string) ($action['body'] ?? ''), $context),
                            'user_id' => $actor?->id ?? $business->owner_id,
                        ]);
                        $summaries[] = "crm_activity:{$subject}";
                    } elseif ($type === 'send_email' && ! empty($context['recipient_email'])) {
                        try {
                            $to = (string) $context['recipient_email'];
                            if (filter_var($to, FILTER_VALIDATE_EMAIL)) {
                                $msg = $this->interpolate((string) ($action['body'] ?? "Automated notice from {$business->name}"), $context);
                                Mail::raw($msg, function ($mail) use ($to, $rule): void {
                                    $mail->to($to)->subject($rule->name);
                                });
                                $summaries[] = "email:{$to}";
                            }
                        } catch (Throwable) {
                            $summaries[] = 'email:skipped';
                        }
                    }
                }

                WorkflowLog::create([
                    'workflow_rule_id' => $rule->id,
                    'trigger_event' => $event,
                    'subject_type' => isset($context['entity_type']) ? (string) $context['entity_type'] : null,
                    'subject_id' => isset($context['entity_id']) ? (int) $context['entity_id'] : null,
                    'status' => 'executed',
                    'summary' => implode(', ', $summaries) ?: 'Matched with no actions',
                    'payload' => $context,
                    'executed_at' => now(),
                ]);

                $rule->increment('executions_count');
                $rule->forceFill(['last_triggered_at' => now()])->save();
                $executed++;
            }

            return $executed;
        });
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @param  array<string, mixed>  $context
     */
    private function matchesConditions(array $conditions, array $context): bool
    {
        if (isset($conditions['min_amount_kobo'])) {
            $amt = (int) ($context['amount_kobo'] ?? 0);
            if ($amt < (int) $conditions['min_amount_kobo']) {
                return false;
            }
        }

        if (! empty($conditions['category'])) {
            if ((string) ($context['category'] ?? '') !== (string) $conditions['category']) {
                return false;
            }
        }

        if (! empty($conditions['stage'])) {
            if ((string) ($context['stage'] ?? '') !== (string) $conditions['stage']) {
                return false;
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
