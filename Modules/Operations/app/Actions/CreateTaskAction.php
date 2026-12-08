<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Project;
use Modules\Shared\Models\Tenant\Task;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Operations\Services\OperationsService;
use Illuminate\Validation\ValidationException;

class CreateTaskAction
{
    public function __construct(
        private readonly OperationsService $operationsService,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Task
    {
        if (! empty($validated['project_id']) && ! Project::whereKey((int) $validated['project_id'])->exists()) {
            throw ValidationException::withMessages([
                'project_id' => ['Selected project does not exist.'],
            ]);
        }

        if (! empty($validated['assignee_id'])) {
            $this->operationsService->ensureBusinessMember($business, (int) $validated['assignee_id'], 'assignee_id');
        }

        $status = $validated['status'] ?? 'todo';

        $task = Task::create([
            'project_id' => $validated['project_id'] ?? null,
            'title' => trim($validated['title']),
            'description' => $validated['description'] ?? null,
            'assignee_id' => $validated['assignee_id'] ?? null,
            'created_by' => $actor->id,
            'status' => $status,
            'priority' => $validated['priority'] ?? 'medium',
            'due_date' => $validated['due_date'] ?? null,
            'completed_at' => $status === 'done' ? now() : null,
        ]);

        $this->audit->log($business, $actor, 'operations.task_created', $task, [
            'title' => $task->title,
            'assignee_id' => $task->assignee_id,
            'priority' => $task->priority,
        ], $ipAddress);

        if ($task->assignee_id !== null) {
            $this->notifications->notify(
                $business,
                'task.assigned',
                "New Task Assigned: {$task->title}",
                "{$actor->name} assigned you task \"{$task->title}\""
                .($task->due_date ? " (due {$task->due_date->format('Y-m-d')})." : '.'),
                $task->assignee_id,
                $actor->id,
                $task->priority === 'urgent' ? 'warning' : 'info',
                '/operations',
                'Task',
                $task->id,
                [
                    'task_id' => $task->id,
                    'priority' => $task->priority,
                    'project_id' => $task->project_id,
                ]
            );
        }

        $this->notifications->pulse($business, 'operations.task_created', [
            'task_id' => $task->id,
            'title' => $task->title,
            'assignee_id' => $task->assignee_id,
        ]);

        return $task->load('project:id,name,code');
    }
}
