<?php

namespace Modules\Operations\Copilot\Tools;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Operations\Models\Project;
use Modules\Operations\Models\TaskItem;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\ApprovalRequest;

class GetWorkspaceOperationsSummaryTool implements CopilotReadTool
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    public function name(): string
    {
        return 'get_workspace_operations_summary';
    }

    public function description(): string
    {
        return 'Summarize open tasks, pending approvals, and workload distribution.';
    }

    public function requiredPermissions(): array
    {
        return ['operations.view'];
    }

    public function requiredModule(): ?string
    {
        return 'operations';
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        $business = $ctx->business;
        $includeProjects = $ctx->isModuleEnabled('projects') && $ctx->hasPermission('projects.view');

        return $this->tenancy->runForBusiness($business, function () use ($includeProjects): array {
            $openTasks = 0;
            $overdueTasks = 0;
            $projectsByStatus = [];
            $pendingApprovals = 0;
            $tasksByAssignee = [];

            if (Schema::connection('tenant')->hasTable('task_items')) {
                $openTasks = TaskItem::whereNotIn('status', ['done', 'completed', 'cancelled'])->count();
                $overdueTasks = TaskItem::whereNotIn('status', ['done', 'completed', 'cancelled'])
                    ->whereNotNull('due_date')
                    ->whereDate('due_date', '<', now()->toDateString())
                    ->count();

                $tasksByAssignee = DB::connection('tenant')->table('task_items')
                    ->whereNotIn('status', ['done', 'completed', 'cancelled'])
                    ->whereNotNull('assigned_to')
                    ->groupBy('assigned_to')
                    ->selectRaw('assigned_to as user_id, COUNT(*) as open_tasks_count')
                    ->orderByDesc('open_tasks_count')
                    ->limit(10)
                    ->get()
                    ->map(fn (object $r): array => [
                        'user_id' => (int) $r->user_id,
                        'open_tasks_count' => (int) $r->open_tasks_count,
                    ])
                    ->all();
            }

            if ($includeProjects && Schema::connection('tenant')->hasTable('projects')) {
                $projectsByStatus = Project::query()
                    ->groupBy('status')
                    ->selectRaw('status, COUNT(*) as total')
                    ->pluck('total', 'status')
                    ->all();
            }

            if (Schema::connection('tenant')->hasTable('approval_requests')) {
                $pendingApprovals = ApprovalRequest::where('status', 'pending')->count();
            }

            $result = [
                'open_tasks_count' => $openTasks,
                'overdue_tasks_count' => $overdueTasks,
                'pending_approvals_count' => $pendingApprovals,
                'top_assignees_by_open_tasks' => $tasksByAssignee,
            ];

            if ($includeProjects) {
                $result['projects_by_status'] = $projectsByStatus;
            }

            return $result;
        });
    }
}
