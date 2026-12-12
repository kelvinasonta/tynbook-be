<?php

namespace Modules\Operations\Http\Controllers;

use Modules\Operations\Actions\CreateAnnouncementAction;
use Modules\Operations\Actions\CreateApprovalAction;
use Modules\Operations\Actions\CreateDepartmentAction;
use Modules\Operations\Actions\CreateNoteAction;
use Modules\Operations\Actions\CreateProjectAction;
use Modules\Operations\Actions\CreateTaskAction;
use Modules\Operations\Actions\DecideApprovalAction;
use Modules\Operations\Actions\UpdateTaskAction;
use Modules\Operations\Actions\UpsertEmployeeProfileAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Operations\Http\Requests\CalendarRequest;
use Modules\Operations\Http\Requests\DecideApprovalRequest;
use Modules\Operations\Http\Requests\StoreAnnouncementRequest;
use Modules\Operations\Http\Requests\StoreApprovalRequest;
use Modules\Operations\Http\Requests\StoreDepartmentRequest;
use Modules\Operations\Http\Requests\StoreNoteRequest;
use Modules\Operations\Http\Requests\StoreProjectRequest;
use Modules\Operations\Http\Requests\StoreTaskRequest;
use Modules\Operations\Http\Requests\UpdateTaskRequest;
use Modules\Operations\Http\Requests\UpsertEmployeeProfileRequest;
use Modules\Operations\Services\OperationsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationsController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly OperationsService $operationsService,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        return response()->json($this->operationsService->overview($request->user()));
    }

    public function listDepartments(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workforce');
        $this->authorizePermission($request, $business, 'operations.view');

        return response()->json(['departments' => $this->operationsService->listDepartments()]);
    }

    public function storeDepartment(StoreDepartmentRequest $request, CreateDepartmentAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workforce');
        $this->authorizePermission($request, $business, 'operations.manage');

        $department = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['department' => $department], 201);
    }

    public function listEmployees(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workforce');
        $this->authorizePermission($request, $business, 'operations.view');

        return response()->json(['employees' => $this->operationsService->listEmployees($business)]);
    }

    public function upsertEmployeeProfile(
        UpsertEmployeeProfileRequest $request,
        int $userId,
        UpsertEmployeeProfileAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workforce');
        $this->authorizePermission($request, $business, 'operations.manage');

        $profile = $action->execute($business, $request->user(), $userId, $request->validated(), $request->ip());

        return response()->json(['profile' => $profile]);
    }

    public function listProjects(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        $projects = $this->operationsService->listProjects([
            'search' => $request->query('search', ''),
            'status' => $request->query('status'),
            'department_id' => $request->query('department_id'),
        ])->load(['tasks', 'members', 'timeLogs']);

        $pm = app(\Modules\Operations\Services\ProjectManagementService::class);

        return response()->json([
            'projects' => $pm->hydrateProjectList($business, $projects),
            'team_members' => $pm->workspaceUsers($business),
        ]);
    }

    public function storeProject(StoreProjectRequest $request, CreateProjectAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.create');

        $project = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['project' => $project], 201);
    }

    public function showProject(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        $project = \Modules\Shared\Models\Tenant\Project::findOrFail($projectId);
        $pm = app(\Modules\Operations\Services\ProjectManagementService::class);

        return response()->json(['project' => $pm->hydrateProjectDetail($business, $project, $request->user())]);
    }

    public function updateProject(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'code' => ['nullable', 'string', 'max:40'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:planning,active,on_hold,completed,cancelled'],
            'budget_kobo' => ['sometimes', 'integer', 'min:0'],
            'start_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $project = \Modules\Shared\Models\Tenant\Project::findOrFail($projectId);
        $project->update($data);

        $pm = app(\Modules\Operations\Services\ProjectManagementService::class);

        return response()->json(['project' => $pm->hydrateProjectDetail($business, $project->fresh(), $request->user())]);
    }

    public function destroyProject(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.manage');

        $project = \Modules\Shared\Models\Tenant\Project::findOrFail($projectId);
        $project->delete();

        return response()->json(['message' => 'Project deleted.']);
    }

    public function listTasks(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        $tasks = $this->operationsService->listTasks([
            'project_id' => $request->query('project_id'),
            'assignee_id' => $request->query('assignee_id'),
            'status' => $request->query('status'),
            'priority' => $request->query('priority'),
        ]);

        return response()->json(['tasks' => $tasks]);
    }

    public function storeTask(StoreTaskRequest $request, CreateTaskAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.create');

        $task = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['task' => $task], 201);
    }

    public function updateTask(UpdateTaskRequest $request, int $taskId, UpdateTaskAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $task = $action->execute($business, $request->user(), $taskId, $request->validated(), $request->ip());

        return response()->json(['task' => $task]);
    }

    public function destroyTask(Request $request, int $taskId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $task = \Modules\Shared\Models\Tenant\Task::findOrFail($taskId);
        $task->delete();

        return response()->json(['message' => 'Task deleted.']);
    }

    public function listApprovals(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        $approvals = $this->operationsService->listApprovals([
            'status' => $request->query('status'),
            'subject_type' => $request->query('subject_type'),
            'reviewer_id' => $request->query('reviewer_id'),
        ]);

        return response()->json(['approvals' => $approvals]);
    }

    public function storeApproval(StoreApprovalRequest $request, CreateApprovalAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.create');

        $approval = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['approval' => $approval], 201);
    }

    public function decideApproval(DecideApprovalRequest $request, int $id, DecideApprovalAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.approve');

        $result = $action->execute($business, $request->user(), $id, $request->validated(), $request->ip());

        if ($result['error'] !== null) {
            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json([
            'approval' => $result['approval'],
            'expense' => $result['expense'],
        ]);
    }

    public function listAnnouncements(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        return response()->json(['announcements' => $this->operationsService->listAnnouncements()]);
    }

    public function storeAnnouncement(StoreAnnouncementRequest $request, CreateAnnouncementAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.manage');

        $announcement = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['announcement' => $announcement], 201);
    }

    public function listNotes(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        $notes = $this->operationsService->listNotes([
            'entity_type' => $request->query('entity_type'),
            'entity_id' => $request->query('entity_id'),
        ]);

        return response()->json(['notes' => $notes]);
    }

    public function storeNote(StoreNoteRequest $request, CreateNoteAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.create');

        $note = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['note' => $note], 201);
    }

    public function calendar(CalendarRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        $validated = $request->validated();

        return response()->json(
            $this->operationsService->calendar(
                $business,
                $validated['from'] ?? null,
                $validated['to'] ?? null,
            )
        );
    }
}
