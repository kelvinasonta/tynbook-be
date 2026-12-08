<?php

namespace Modules\Operations\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Models\Tenant\Announcement;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\Department;
use Modules\Shared\Models\Tenant\EmployeeProfile;
use Modules\Shared\Models\Tenant\InternalNote;
use Modules\Shared\Models\Tenant\Lead;
use Modules\Shared\Models\Tenant\Project;
use Modules\Shared\Models\Tenant\Task;
use Modules\Auth\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class OperationsService
{
    /**
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $pinnedAnnouncements = Announcement::query()
            ->where('pinned', true)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'summary' => [
                'departments_count' => Department::count(),
                'active_projects_count' => Project::where('status', 'active')->count(),
                'open_tasks_count' => Task::where('status', '!=', 'done')->count(),
                'my_open_tasks_count' => Task::where('assignee_id', $user->id)
                    ->where('status', '!=', 'done')
                    ->count(),
                'pending_approvals_count' => ApprovalRequest::where('status', 'pending')->count(),
                'pinned_announcements_count' => Announcement::where('pinned', true)->count(),
            ],
            'pinned_announcements' => $pinnedAnnouncements,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function listDepartments(): Collection
    {
        $departments = Department::orderBy('name')->get();
        $memberCounts = EmployeeProfile::query()
            ->whereNotNull('department_id')
            ->selectRaw('department_id, COUNT(*) as aggregate')
            ->groupBy('department_id')
            ->pluck('aggregate', 'department_id');

        $managerIds = $departments->pluck('manager_id')->filter()->unique()->values();
        $managers = $managerIds->isNotEmpty()
            ? User::whereIn('id', $managerIds)->get(['id', 'name', 'email'])->keyBy('id')
            : collect();

        return $departments->map(function (Department $dept) use ($memberCounts, $managers): array {
            return [
                ...$dept->toArray(),
                'employees_count' => (int) ($memberCounts->get($dept->id) ?? 0),
                'manager' => $dept->manager_id ? $managers->get($dept->manager_id) : null,
            ];
        })->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function listEmployees(Business $business): Collection
    {
        $members = $business->users()
            ->select('users.id', 'users.name', 'users.email')
            ->orderBy('users.name')
            ->get();

        if ($business->owner_id && ! $members->contains('id', $business->owner_id)) {
            $owner = $business->owner()->select('id', 'name', 'email')->first();
            if ($owner) {
                $members->prepend($owner);
            }
        }

        $profiles = EmployeeProfile::with('department:id,name,code')
            ->get()
            ->keyBy('user_id');

        return $members->map(function (User $member) use ($business, $profiles): array {
            /** @var EmployeeProfile|null $profile */
            $profile = $profiles->get($member->id);
            $role = $member->id === $business->owner_id
                ? 'owner'
                : (string) ($member->pivot?->role ?? 'staff');

            return [
                'id' => $member->id,
                'user_id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $role,
                'status' => $member->pivot?->status ?? 'active',
                'is_owner' => $member->id === $business->owner_id,
                'department_id' => $profile?->department_id,
                'department' => $profile?->department,
                'job_title' => $profile?->job_title,
                'employee_code' => $profile?->employee_code,
                'employment_type' => $profile?->employment_type ?? 'full_time',
                'phone' => $profile?->phone,
                'joined_at' => $profile?->joined_at?->format('Y-m-d'),
                'notes' => $profile?->notes,
                'profile' => $profile,
            ];
        })->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return EloquentCollection<int, Project>
     */
    public function listProjects(array $filters): EloquentCollection
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = $filters['status'] ?? null;
        $departmentId = $filters['department_id'] ?? null;

        return Project::query()
            ->withCount('tasks')
            ->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($departmentId !== null && $departmentId !== '', fn ($q) => $q->where('department_id', (int) $departmentId))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->latest('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return EloquentCollection<int, Task>
     */
    public function listTasks(array $filters): EloquentCollection
    {
        $projectId = $filters['project_id'] ?? null;
        $assigneeId = $filters['assignee_id'] ?? null;
        $status = $filters['status'] ?? null;
        $priority = $filters['priority'] ?? null;

        return Task::query()
            ->with('project:id,name,code')
            ->when($projectId !== null && $projectId !== '', fn ($q) => $q->where('project_id', (int) $projectId))
            ->when($assigneeId !== null && $assigneeId !== '', fn ($q) => $q->where('assignee_id', (int) $assigneeId))
            ->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($priority !== null && $priority !== '', fn ($q) => $q->where('priority', $priority))
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->latest('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return EloquentCollection<int, ApprovalRequest>
     */
    public function listApprovals(array $filters): EloquentCollection
    {
        $status = $filters['status'] ?? null;
        $subjectType = $filters['subject_type'] ?? null;
        $reviewerId = $filters['reviewer_id'] ?? null;

        return ApprovalRequest::query()
            ->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->when($subjectType !== null && $subjectType !== '', fn ($q) => $q->where('subject_type', $subjectType))
            ->when($reviewerId !== null && $reviewerId !== '', fn ($q) => $q->where('reviewer_id', (int) $reviewerId))
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function listAnnouncements(): Collection
    {
        $announcements = Announcement::query()
            ->orderByDesc('pinned')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        $authorIds = $announcements->pluck('author_id')->filter()->unique()->values();
        $authors = $authorIds->isNotEmpty()
            ? User::whereIn('id', $authorIds)->get(['id', 'name', 'email'])->keyBy('id')
            : collect();

        return $announcements->map(fn (Announcement $a) => [
            ...$a->toArray(),
            'author' => $a->author_id ? $authors->get($a->author_id) : null,
        ])->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function listNotes(array $filters): Collection
    {
        $entityType = $filters['entity_type'] ?? null;
        $entityId = $filters['entity_id'] ?? null;

        $notes = InternalNote::query()
            ->when($entityType !== null && $entityType !== '', fn ($q) => $q->where('entity_type', $entityType))
            ->when($entityId !== null && $entityId !== '', fn ($q) => $q->where('entity_id', (int) $entityId))
            ->latest('id')
            ->get();

        $authorIds = $notes->pluck('author_id')->filter()->unique()->values();
        $authors = $authorIds->isNotEmpty()
            ? User::whereIn('id', $authorIds)->get(['id', 'name', 'email'])->keyBy('id')
            : collect();

        return $notes->map(fn (InternalNote $note) => [
            ...$note->toArray(),
            'author' => $authors->get($note->author_id),
        ])->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function calendar(Business $business, ?string $fromDate, ?string $toDate): array
    {
        $from = $fromDate !== null
            ? Carbon::parse($fromDate)->startOfDay()
            : now()->subDays(7)->startOfDay();
        $to = $toDate !== null
            ? Carbon::parse($toDate)->endOfDay()
            : now()->addDays(60)->endOfDay();

        $events = new Collection();

        $tasks = Task::query()
            ->whereNotNull('due_date')
            ->where('status', '!=', 'done')
            ->whereBetween('due_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('due_date')
            ->get();

        foreach ($tasks as $task) {
            $events->push([
                'id' => "task-{$task->id}",
                'type' => 'task',
                'entity_id' => $task->id,
                'title' => $task->title,
                'date' => $task->due_date->format('Y-m-d'),
                'datetime' => $task->due_date->startOfDay()->toIso8601String(),
                'status' => $task->status,
                'priority' => $task->priority,
                'meta' => [
                    'project_id' => $task->project_id,
                    'assignee_id' => $task->assignee_id,
                ],
            ]);
        }

        $approvals = ApprovalRequest::query()
            ->where('status', 'pending')
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('created_at')
            ->get();

        foreach ($approvals as $approval) {
            $events->push([
                'id' => "approval-{$approval->id}",
                'type' => 'approval',
                'entity_id' => $approval->id,
                'title' => $approval->title,
                'date' => $approval->created_at->format('Y-m-d'),
                'datetime' => $approval->created_at->toIso8601String(),
                'status' => $approval->status,
                'priority' => 'high',
                'meta' => [
                    'subject_type' => $approval->subject_type,
                    'subject_id' => $approval->subject_id,
                    'amount_kobo' => $approval->amount_kobo,
                ],
            ]);
        }

        $leads = Lead::query()
            ->whereNotNull('follow_up_at')
            ->whereBetween('follow_up_at', [$from, $to])
            ->orderBy('follow_up_at')
            ->get();

        foreach ($leads as $lead) {
            $events->push([
                'id' => "lead-{$lead->id}",
                'type' => 'lead_follow_up',
                'entity_id' => $lead->id,
                'title' => "Follow up: {$lead->name}".($lead->company_name ? " ({$lead->company_name})" : ''),
                'date' => $lead->follow_up_at->format('Y-m-d'),
                'datetime' => $lead->follow_up_at->toIso8601String(),
                'status' => $lead->stage,
                'priority' => 'medium',
                'meta' => [
                    'assigned_to' => $lead->assigned_to,
                    'estimated_value_kobo' => $lead->estimated_value_kobo,
                ],
            ]);
        }

        $invoices = Invoice::query()
            ->where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_PAID, Invoice::STATUS_VOID])
            ->whereNotNull('due_date')
            ->whereBetween('due_date', [$from->toDateString(), $to->toDateString()])
            ->with('customer:id,name,company_name')
            ->orderBy('due_date')
            ->get();

        foreach ($invoices as $invoice) {
            $customerName = $invoice->customer?->company_name ?: $invoice->customer?->name;
            $events->push([
                'id' => "invoice-{$invoice->id}",
                'type' => 'invoice',
                'entity_id' => $invoice->id,
                'title' => "Invoice {$invoice->invoice_number} due".($customerName ? " — {$customerName}" : ''),
                'date' => $invoice->due_date->format('Y-m-d'),
                'datetime' => $invoice->due_date->startOfDay()->toIso8601String(),
                'status' => $invoice->status,
                'priority' => $invoice->status === Invoice::STATUS_OVERDUE ? 'urgent' : 'medium',
                'meta' => [
                    'invoice_number' => $invoice->invoice_number,
                    'balance_kobo' => $invoice->balance_kobo,
                    'customer_id' => $invoice->customer_id,
                ],
            ]);
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'events' => $events->sortBy('datetime')->values(),
        ];
    }

    public function ensureBusinessMember(Business $business, int $userId, string $field): void
    {
        $isMember = $business->owner_id === $userId
            || $business->users()->where('users.id', $userId)->exists();

        if (! $isMember) {
            throw ValidationException::withMessages([
                $field => ['Selected user does not belong to this organization.'],
            ]);
        }
    }

    public function generateUniqueDepartmentCode(string $name): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'DEPT', 0, 4));
        $seq = Department::count() + 1;
        do {
            $candidate = sprintf('%s-%02d', $prefix, $seq);
            $seq++;
        } while (Department::where('code', $candidate)->exists());

        return $candidate;
    }
}
