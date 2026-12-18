<?php

namespace Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Operations\Data\OperationsPayloadData;
use Modules\Operations\Http\Requests\AssignProjectMemberRequest;
use Modules\Operations\Http\Requests\ImportProjectTimeLogsRequest;
use Modules\Operations\Http\Requests\StoreProjectCommentRequest;
use Modules\Operations\Http\Requests\StoreProjectMilestoneRequest;
use Modules\Operations\Http\Requests\StoreProjectTimeLogRequest;
use Modules\Operations\Http\Requests\UpdateProjectMilestoneRequest;
use Modules\Operations\Services\ProjectManagementService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectManagementController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ProjectManagementService $pm,
    ) {}

    public function assignMember(AssignProjectMemberRequest $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = OperationsPayloadData::fromRequest($request->validated());

        return response()->json([
            'project' => $this->pm->assignMember($business, $request->user(), $projectId, $data->attributes, $request->ip()),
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

    public function storeMilestone(StoreProjectMilestoneRequest $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = OperationsPayloadData::fromRequest($request->validated());

        return response()->json([
            'project' => $this->pm->createMilestone($business, $request->user(), $projectId, $data->attributes),
        ], 201);
    }

    public function updateMilestone(UpdateProjectMilestoneRequest $request, int $projectId, int $milestoneId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = OperationsPayloadData::fromRequest($request->validated());

        return response()->json([
            'project' => $this->pm->toggleMilestone($business, $request->user(), $projectId, $milestoneId, (string) $data->attributes['status']),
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

    public function storeTimeLog(StoreProjectTimeLogRequest $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $data = OperationsPayloadData::fromRequest($request->validated());

        return response()->json([
            'project' => $this->pm->logTime($business, $request->user(), $projectId, $data->attributes),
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

    public function storeComment(StoreProjectCommentRequest $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.create');

        $data = OperationsPayloadData::fromRequest($request->validated());

        return response()->json([
            'project' => $this->pm->addComment($business, $request->user(), $projectId, (string) $data->attributes['body']),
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

    public function importTimeLogs(ImportProjectTimeLogsRequest $request, int $projectId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'operations');
        $this->authorizePermission($request, $business, 'operations.edit');

        $validated = $request->validated();
        $csvContent = isset($validated['file'])
            ? (string) file_get_contents((string) $validated['file']->getRealPath())
            : (string) ($validated['csv'] ?? '');

        $result = $this->pm->importTimeLogsCsv($business, $request->user(), $projectId, $csvContent, $request->ip());

        return response()->json($result, 201);
    }
}
