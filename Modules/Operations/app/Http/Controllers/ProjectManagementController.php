<?php

namespace Modules\Operations\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Operations\Services\ProjectManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectManagementController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ProjectManagementService $pm,
    ) {}

    public function assignMember(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'role' => ['nullable', 'in:lead,member,viewer'],
            'hourly_rate_kobo' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json([
            'project' => $this->pm->assignMember($business, $request->user(), $projectId, $data, $request->ip()),
        ], 201);
    }

    public function removeMember(Request $request, int $projectId, int $userId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        return response()->json([
            'project' => $this->pm->removeMember($business, $request->user(), $projectId, $userId),
        ]);
    }

    public function storeMilestone(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'due_date' => ['nullable', 'date'],
        ]);

        return response()->json([
            'project' => $this->pm->createMilestone($business, $request->user(), $projectId, $data),
        ], 201);
    }

    public function updateMilestone(Request $request, int $projectId, int $milestoneId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = $request->validate([
            'status' => ['required', 'in:open,completed'],
        ]);

        return response()->json([
            'project' => $this->pm->toggleMilestone($business, $request->user(), $projectId, $milestoneId, $data['status']),
        ]);
    }

    public function destroyMilestone(Request $request, int $projectId, int $milestoneId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        return response()->json([
            'project' => $this->pm->deleteMilestone($business, $request->user(), $projectId, $milestoneId),
        ]);
    }

    public function storeTimeLog(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = $request->validate([
            'task_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'hours' => ['required', 'numeric', 'gt:0', 'max:24'],
            'logged_date' => ['nullable', 'date'],
            'is_billable' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'project' => $this->pm->logTime($business, $request->user(), $projectId, $data),
        ], 201);
    }

    public function destroyTimeLog(Request $request, int $projectId, int $timeLogId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        return response()->json([
            'project' => $this->pm->deleteTimeLog($business, $request->user(), $projectId, $timeLogId),
        ]);
    }

    public function storeComment(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.create');

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'project' => $this->pm->addComment($business, $request->user(), $projectId, $data['body']),
        ], 201);
    }

    public function exportTimeLogs(Request $request, int $projectId): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        return $this->pm->exportTimeLogsCsv($business, $request->user(), $projectId, $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function exportMembers(Request $request, int $projectId): StreamedResponse|BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.view');

        return $this->pm->exportMembersCsv($business, $request->user(), $projectId, $request->ip(), (string) $request->query('format', 'csv'));
    }

    public function importTimeLogs(Request $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $request->validate([
            'file' => ['required_without:csv', 'file', 'max:2048'],
            'csv' => ['required_without:file', 'string', 'max:500000'],
        ]);

        $csvContent = $request->hasFile('file')
            ? (string) file_get_contents((string) $request->file('file')->getRealPath())
            : (string) $request->input('csv', '');

        $result = $this->pm->importTimeLogsCsv($business, $request->user(), $projectId, $csvContent, $request->ip());

        return response()->json($result, 201);
    }
}
