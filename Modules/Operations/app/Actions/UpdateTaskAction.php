<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Project;
use Modules\Shared\Models\Tenant\Task;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Operations\Services\OperationsService;
use Modules\Workspace\Services\WorkflowEngineService;
use Illuminate\Validation\ValidationException;

class UpdateTaskAction
{
    public function __construct(
        private readonly OperationsService $operationsService,
        private readonly InAppNotificationService $notifications,
        private readonly WorkflowEngineService $workflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, int $taskId, array $validated, ?string $ipAddress = null): Task
    {
        $task = Task::findOrFail($taskId);

        if (! empty($validated['project_id']) && ! Project::whereKey((int) $validated['project_id'])->exists()) {
            throw ValidationException::withMessages([
                'project_id' => ['Selected project does not exist.'],
            ]);
        }

        if (! empty($validated['assignee_id'])) {
            $this->operationsService->ensureBusinessMember($business, (int) $validated['assignee_id'], 'assignee_id');
        }

        $wasDone = $task->status === 'done';
        $previousAssignee = $task->assignee_id;

        $updates = $validated;
        if (array_key_exists('status', $updates)) {
            if ($updates['status'] === 'done' && ! $wasDone) {
                $updates['completed_at'] = now();
            } elseif ($updates['status'] !== 'done') {
                $updates['completed_at'] = null;
            }
        }

        $task->update($updates);
        $fresh = $task->fresh('project:id,name,code');

        $this->audit->log($business, $actor, 'operations.task_updated', $fresh, [
            'status' => $fresh->status,
            'assignee_id' => $fresh->assignee_id,
        ], $ipAddress);

        if ($fresh->assignee_id !== null && $fresh->assignee_id !== $previousAssignee) {
            $this->notifications->notify(
                $business,
                'task.assigned',
                "Task Assigned: {$fresh->title}",
                "{$actor->name} assigned you task \"{$fresh->title}\".",
                $fresh->assignee_id,
                $actor->id,
                'info',
                '/operations',
                'Task',
                $fresh->id,
                ['task_id' => $fresh->id]
            );
        }

        if (! $wasDone && $fresh->status === 'done') {
            $this->workflows->trigger($business, 'task.completed', [
                'task_id' => $fresh->id,
                'task_title' => $fresh->title,
                'actor_name' => $actor->name,
                'project_id' => $fresh->project_id,
                'notify_user_id' => $fresh->created_by ?? $business->owner_id,
                'entity_type' => 'Task',
                'entity_id' => $fresh->id,
            ], $actor);

            $this->notifications->pulse($business, 'operations.task_completed', [
                'task_id' => $fresh->id,
                'title' => $fresh->title,
                'completed_by' => $actor->id,
            ]);
        }

        return $fresh;
    }
}
