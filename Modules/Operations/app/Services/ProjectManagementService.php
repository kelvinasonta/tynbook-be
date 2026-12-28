<?php

namespace Modules\Operations\Services;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Project;
use Modules\Shared\Models\Tenant\ProjectComment;
use Modules\Shared\Models\Tenant\ProjectMember;
use Modules\Shared\Models\Tenant\ProjectMilestone;
use Modules\Shared\Models\Tenant\ProjectTimeLog;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectManagementService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly InAppNotificationService $notifications,
        private readonly RoleService $roles,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function workspaceUsers(Business $business): Collection
    {
        $owner = User::whereKey($business->owner_id)->get(['id', 'name', 'email']);
        $members = $business->users()->get(['users.id', 'users.name', 'users.email']);

        return $owner->concat($members)
            ->unique('id')
            ->sortBy('name')
            ->values()
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
            ]);
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return Collection<int, array<string, mixed>>
     */
    public function hydrateProjectList(Business $business, Collection $projects): Collection
    {
        $users = $this->workspaceUsers($business)->keyBy('id');

        return $projects->map(function (Project $p) use ($users): array {
            $tasks = $p->tasks;
            $totalTasks = $tasks->count();
            $doneTasks = $tasks->where('status', 'done')->count();
            $progress = $totalTasks > 0
                ? (int) round(($doneTasks / $totalTasks) * 100)
                : ($p->status === 'completed' ? 100 : 0);

            $members = $p->members->map(function (ProjectMember $m) use ($users): array {
                $u = $users->get($m->user_id);

                return [
                    'id' => $m->id,
                    'user_id' => $m->user_id,
                    'name' => $u['name'] ?? "User #{$m->user_id}",
                    'email' => $u['email'] ?? '',
                    'role' => $m->role,
                ];
            })->values();

            $hours = round((float) $p->timeLogs->sum('hours'), 2);

            return [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $p->code,
                'department_id' => $p->department_id,
                'status' => $p->status,
                'budget_kobo' => $p->budget_kobo,
                'start_date' => $p->start_date?->toDateString(),
                'due_date' => $p->due_date?->toDateString(),
                'description' => $p->description,
                'tasks_count' => $totalTasks,
                'done_tasks_count' => $doneTasks,
                'progress_percent' => $progress,
                'total_hours_logged' => $hours,
                'members' => $members,
            ];
        })->values();
    }

    /**
     * Resolve project-scoped capabilities for a user.
     *
     * @return array{project_role: ?string, can_manage_members: bool, can_edit_milestones: bool, can_log_time: bool, can_comment: bool}
     */
    public function resolveProjectCapabilities(Business $business, User $actor, Project $project): array
    {
        if ($business->owner_id === $actor->id || $this->roles->hasPermission($business, $actor, 'operations.manage')) {
            return [
                'project_role' => 'admin',
                'can_manage_members' => true,
                'can_edit_milestones' => true,
                'can_log_time' => true,
                'can_comment' => true,
            ];
        }

        $membership = $project->relationLoaded('members')
            ? $project->members->firstWhere('user_id', $actor->id)
            : ProjectMember::where('project_id', $project->id)->where('user_id', $actor->id)->first();

        if (! $membership) {
            return [
                'project_role' => null,
                'can_manage_members' => false,
                'can_edit_milestones' => false,
                'can_log_time' => false,
                'can_comment' => false,
            ];
        }

        return match ($membership->role) {
            'lead' => [
                'project_role' => 'lead',
                'can_manage_members' => true,
                'can_edit_milestones' => true,
                'can_log_time' => true,
                'can_comment' => true,
            ],
            'member' => [
                'project_role' => 'member',
                'can_manage_members' => false,
                'can_edit_milestones' => false,
                'can_log_time' => true,
                'can_comment' => true,
            ],
            'viewer' => [
                'project_role' => 'viewer',
                'can_manage_members' => false,
                'can_edit_milestones' => false,
                'can_log_time' => false,
                'can_comment' => true,
            ],
            default => [
                'project_role' => $membership->role,
                'can_manage_members' => false,
                'can_edit_milestones' => false,
                'can_log_time' => false,
                'can_comment' => true,
            ],
        };
    }

    private function assertProjectCapability(Business $business, User $actor, Project $project, string $capability, string $message): void
    {
        $caps = $this->resolveProjectCapabilities($business, $actor, $project);
        if (! ($caps[$capability] ?? false)) {
            throw new AuthorizationException($message);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function hydrateProjectDetail(Business $business, Project $project, ?User $actor = null): array
    {
        $project->load(['tasks', 'members', 'milestones', 'timeLogs', 'comments']);
        $users = $this->workspaceUsers($business)->keyBy('id');

        $tasks = $project->tasks->sortByDesc('id')->values()->map(function ($t) use ($users): array {
            $assignee = $t->assignee_id ? $users->get($t->assignee_id) : null;

            return [
                'id' => $t->id,
                'project_id' => $t->project_id,
                'title' => $t->title,
                'description' => $t->description,
                'assignee_id' => $t->assignee_id,
                'assignee_name' => $assignee['name'] ?? null,
                'status' => $t->status,
                'priority' => $t->priority,
                'due_date' => $t->due_date?->toDateString(),
                'completed_at' => $t->completed_at?->toIso8601String(),
            ];
        });

        $totalTasks = $tasks->count();
        $doneTasks = $tasks->where('status', 'done')->count();
        $progress = $totalTasks > 0
            ? (int) round(($doneTasks / $totalTasks) * 100)
            : ($project->status === 'completed' ? 100 : 0);

        $members = $project->members->map(function (ProjectMember $m) use ($users, $tasks, $project): array {
            $u = $users->get($m->user_id);
            $assigned = $tasks->where('assignee_id', $m->user_id);
            $assignedCount = $assigned->count();
            $completedCount = $assigned->where('status', 'done')->count();
            $memberProgress = $assignedCount > 0 ? (int) round(($completedCount / $assignedCount) * 100) : 0;
            $hours = round((float) $project->timeLogs->where('user_id', $m->user_id)->sum('hours'), 2);

            return [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'name' => $u['name'] ?? "User #{$m->user_id}",
                'email' => $u['email'] ?? '',
                'role' => $m->role,
                'hourly_rate_kobo' => $m->hourly_rate_kobo,
                'tasks_assigned' => $assignedCount,
                'tasks_completed' => $completedCount,
                'progress_percent' => $memberProgress,
                'hours_logged' => $hours,
            ];
        })->values();

        $taskTitleMap = $tasks->pluck('title', 'id');
        $timeLogs = $project->timeLogs->sortByDesc('id')->values()->map(function (ProjectTimeLog $tl) use ($users, $taskTitleMap): array {
            $u = $users->get($tl->user_id);

            return [
                'id' => $tl->id,
                'user_id' => $tl->user_id,
                'user_name' => $u['name'] ?? "User #{$tl->user_id}",
                'task_id' => $tl->task_id,
                'task_title' => $tl->task_id ? ($taskTitleMap->get($tl->task_id) ?? null) : null,
                'hours' => $tl->hours,
                'logged_date' => $tl->logged_date?->toDateString(),
                'is_billable' => $tl->is_billable,
                'description' => $tl->description,
            ];
        });

        $comments = $project->comments->sortByDesc('id')->values()->map(function (ProjectComment $c) use ($users): array {
            $u = $users->get($c->user_id);

            return [
                'id' => $c->id,
                'user_id' => $c->user_id,
                'user_name' => $u['name'] ?? "User #{$c->user_id}",
                'body' => $c->body,
                'created_at' => $c->created_at?->toIso8601String(),
            ];
        });

        $memberRateMap = $project->members->pluck('hourly_rate_kobo', 'user_id');
        $billableHours = round((float) $project->timeLogs->where('is_billable', true)->sum('hours'), 2);
        $estimatedLaborCostKobo = (int) round(
            $project->timeLogs
                ->where('is_billable', true)
                ->sum(fn (ProjectTimeLog $tl): float => ((float) $tl->hours) * (int) ($memberRateMap->get($tl->user_id) ?? 0))
        );

        return [
            'id' => $project->id,
            'name' => $project->name,
            'code' => $project->code,
            'department_id' => $project->department_id,
            'status' => $project->status,
            'budget_kobo' => $project->budget_kobo,
            'start_date' => $project->start_date?->toDateString(),
            'due_date' => $project->due_date?->toDateString(),
            'description' => $project->description,
            'tasks_count' => $totalTasks,
            'done_tasks_count' => $doneTasks,
            'progress_percent' => $progress,
            'total_hours_logged' => round((float) $project->timeLogs->sum('hours'), 2),
            'billable_hours' => $billableHours,
            'estimated_labor_cost_kobo' => $estimatedLaborCostKobo,
            'tasks' => $tasks,
            'members' => $members,
            'milestones' => $project->milestones->sortBy('due_date')->values(),
            'time_logs' => $timeLogs,
            'comments' => $comments,
            'team_members' => $users->values(),
            'permissions' => $actor ? $this->resolveProjectCapabilities($business, $actor, $project) : [
                'project_role' => null,
                'can_manage_members' => true,
                'can_edit_milestones' => true,
                'can_log_time' => true,
                'can_comment' => true,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function assignMember(Business $business, User $actor, int $projectId, array $data, ?string $ip = null): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_manage_members', 'Only project leads or admins can manage project members.');

        $targetUserId = (int) $data['user_id'];
        $isMember = $business->owner_id === $targetUserId || $business->users()->where('users.id', $targetUserId)->exists();
        if (! $isMember) {
            throw ValidationException::withMessages([
                'user_id' => ['Selected user does not belong to this workspace.'],
            ]);
        }

        $role = $data['role'] ?? 'member';

        ProjectMember::updateOrCreate(
            ['project_id' => $project->id, 'user_id' => $targetUserId],
            [
                'role' => $role,
                'hourly_rate_kobo' => (int) ($data['hourly_rate_kobo'] ?? 0),
            ]
        );

        $this->audit->log($business, $actor, 'project.member_assigned', $project, [
            'target_user_id' => $targetUserId,
            'role' => $role,
        ], $ip);

        if ($targetUserId !== $actor->id) {
            $this->notifications->notify(
                $business,
                'project.member_assigned',
                "Assigned to {$project->name}",
                "{$actor->name} assigned you to {$project->name} as {$role}.",
                $targetUserId,
                $actor->id,
                'info',
                '/projects',
                'project',
                $project->id,
                ['role' => $role]
            );
        }

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    public function removeMember(Business $business, User $actor, int $projectId, int $userId): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_manage_members', 'Only project leads or admins can remove project members.');

        ProjectMember::where('project_id', $project->id)->where('user_id', $userId)->delete();

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createMilestone(Business $business, User $actor, int $projectId, array $data): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_edit_milestones', 'Only project leads or admins can create milestones.');

        ProjectMilestone::create([
            'project_id' => $project->id,
            'title' => trim((string) $data['title']),
            'due_date' => $data['due_date'] ?? null,
            'status' => 'open',
        ]);

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    public function toggleMilestone(Business $business, User $actor, int $projectId, int $milestoneId, string $status): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_edit_milestones', 'Only project leads or admins can update milestones.');

        $milestone = ProjectMilestone::where('project_id', $project->id)->whereKey($milestoneId)->firstOrFail();
        $milestone->update([
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);

        if ($status === 'completed') {
            $memberIds = ProjectMember::where('project_id', $project->id)
                ->pluck('user_id')
                ->filter(fn (int $id): bool => $id !== $actor->id)
                ->unique()
                ->values();

            foreach ($memberIds as $memberId) {
                $this->notifications->notify(
                    $business,
                    'project.milestone_completed',
                    "Milestone completed: {$milestone->title}",
                    "{$actor->name} marked '{$milestone->title}' on {$project->name} as completed.",
                    $memberId,
                    $actor->id,
                    'success',
                    '/projects',
                    'project',
                    $project->id,
                    ['milestone_id' => $milestone->id]
                );
            }
        }

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    public function deleteMilestone(Business $business, User $actor, int $projectId, int $milestoneId): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_edit_milestones', 'Only project leads or admins can delete milestones.');

        ProjectMilestone::where('project_id', $project->id)->whereKey($milestoneId)->firstOrFail()->delete();

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function logTime(Business $business, User $actor, int $projectId, array $data): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_log_time', 'Viewers cannot log time on this project.');

        ProjectTimeLog::create([
            'project_id' => $project->id,
            'task_id' => $data['task_id'] ?? null,
            'user_id' => (int) ($data['user_id'] ?? $actor->id),
            'hours' => round((float) $data['hours'], 2),
            'logged_date' => $data['logged_date'] ?? now()->toDateString(),
            'is_billable' => (bool) ($data['is_billable'] ?? true),
            'description' => $data['description'] ?? null,
        ]);

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    public function deleteTimeLog(Business $business, User $actor, int $projectId, int $timeLogId): array
    {
        $project = Project::findOrFail($projectId);
        $log = ProjectTimeLog::where('project_id', $project->id)->whereKey($timeLogId)->firstOrFail();

        $caps = $this->resolveProjectCapabilities($business, $actor, $project);
        if ($log->user_id !== $actor->id && ! ($caps['can_manage_members'] ?? false)) {
            throw new AuthorizationException('You can only delete your own time logs unless you are a project lead or admin.');
        }

        $log->delete();

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    public function addComment(Business $business, User $actor, int $projectId, string $body): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_comment', 'You do not have permission to comment on this project.');

        ProjectComment::create([
            'project_id' => $project->id,
            'user_id' => $actor->id,
            'body' => trim($body),
        ]);

        return $this->hydrateProjectDetail($business, $project, $actor);
    }

    public function exportTimeLogsCsv(Business $business, User $actor, int $projectId, ?string $ip = null, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $project = Project::with(['tasks', 'timeLogs'])->findOrFail($projectId);
        $users = $this->workspaceUsers($business)->keyBy('id');
        $taskTitles = $project->tasks->pluck('title', 'id');

        $this->audit->log($business, $actor, 'project.export_time_logs_csv', $project, ['format' => $format], $ip);

        $baseFilename = 'project-'.($project->code ?: $project->id).'-time-logs';

        return SpreadsheetExporter::downloadFromCsvWriter($baseFilename, 'Time Logs', $format, function ($out) use ($project, $users, $taskTitles): void {
            fputcsv($out, ['Date', 'Member', 'Email', 'Task', 'Hours', 'Billable', 'Description']);
            foreach ($project->timeLogs->sortByDesc('id') as $tl) {
                $u = $users->get($tl->user_id);
                fputcsv($out, [
                    $tl->logged_date?->toDateString() ?? '',
                    SecurityHelpers::sanitizeCsvCell($u['name'] ?? "User #{$tl->user_id}"),
                    SecurityHelpers::sanitizeCsvCell($u['email'] ?? ''),
                    SecurityHelpers::sanitizeCsvCell($tl->task_id ? ($taskTitles->get($tl->task_id) ?? '') : ''),
                    $tl->hours,
                    $tl->is_billable ? 'Yes' : 'No',
                    SecurityHelpers::sanitizeCsvCell($tl->description ?? ''),
                ]);
            }
        });
    }

    public function exportMembersCsv(Business $business, User $actor, int $projectId, ?string $ip = null, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $detail = $this->hydrateProjectDetail($business, Project::findOrFail($projectId), $actor);
        $this->audit->log($business, $actor, 'project.export_members_csv', null, ['project_id' => $projectId, 'format' => $format], $ip);

        $baseFilename = 'project-'.($detail['code'] ?: $detail['id']).'-members';

        return SpreadsheetExporter::downloadFromCsvWriter($baseFilename, 'Project Members', $format, function ($out) use ($detail): void {
            fputcsv($out, ['Name', 'Email', 'Role', 'Hourly Rate (NGN)', 'Tasks Assigned', 'Tasks Completed', 'Progress %', 'Hours Logged']);
            foreach ($detail['members'] as $m) {
                fputcsv($out, [
                    SecurityHelpers::sanitizeCsvCell($m['name']),
                    SecurityHelpers::sanitizeCsvCell($m['email']),
                    SecurityHelpers::sanitizeCsvCell($m['role']),
                    number_format(((int) ($m['hourly_rate_kobo'] ?? 0)) / 100, 2, '.', ''),
                    $m['tasks_assigned'],
                    $m['tasks_completed'],
                    $m['progress_percent'],
                    $m['hours_logged'],
                ]);
            }
        });
    }

    /**
     * @return array{imported_count: int, skipped_count: int, project: array<string, mixed>}
     */
    public function importTimeLogsCsv(Business $business, User $actor, int $projectId, string $csvContent, ?string $ip = null): array
    {
        $project = Project::findOrFail($projectId);
        $this->assertProjectCapability($business, $actor, $project, 'can_log_time', 'Viewers cannot import time logs on this project.');

        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent)) ?: [];
        if (count($lines) < 2) {
            throw ValidationException::withMessages([
                'csv' => ['CSV must contain a header row and at least one time-log row.'],
            ]);
        }

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), str_getcsv((string) array_shift($lines)));
        $usersByEmail = $this->workspaceUsers($business)->keyBy(fn (array $u) => strtolower((string) $u['email']));

        $imported = 0;
        $skipped = 0;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = str_getcsv($line);
            $assoc = [];
            foreach ($header as $idx => $col) {
                $assoc[$col] = isset($row[$idx]) ? trim((string) $row[$idx]) : '';
            }

            $hours = (float) ($assoc['hours'] ?? 0);
            if ($hours <= 0 || $hours > 24) {
                $skipped++;
                continue;
            }

            $email = strtolower((string) ($assoc['email'] ?? $assoc['user_email'] ?? ''));
            $matchedUser = $email !== '' ? $usersByEmail->get($email) : null;
            $userId = $matchedUser ? (int) $matchedUser['id'] : $actor->id;

            $billableRaw = strtolower((string) ($assoc['billable'] ?? $assoc['is_billable'] ?? 'yes'));
            $isBillable = ! in_array($billableRaw, ['0', 'false', 'no', 'n'], true);

            $loggedDate = $assoc['date'] ?? $assoc['logged_date'] ?? '';
            if ($loggedDate === '' || strtotime($loggedDate) === false) {
                $loggedDate = now()->toDateString();
            }

            ProjectTimeLog::create([
                'project_id' => $project->id,
                'user_id' => $userId,
                'hours' => round($hours, 2),
                'logged_date' => date('Y-m-d', (int) strtotime($loggedDate)),
                'is_billable' => $isBillable,
                'description' => ($assoc['description'] ?? '') !== '' ? $assoc['description'] : 'Imported via CSV',
            ]);
            $imported++;
        }

        $this->audit->log($business, $actor, 'project.import_time_logs_csv', $project, [
            'imported_count' => $imported,
            'skipped_count' => $skipped,
        ], $ip);

        return [
            'imported_count' => $imported,
            'skipped_count' => $skipped,
            'project' => $this->hydrateProjectDetail($business, $project, $actor),
        ];
    }
}
