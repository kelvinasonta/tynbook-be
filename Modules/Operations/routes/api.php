<?php

use Illuminate\Support\Facades\Route;
use Modules\Operations\Http\Controllers\OperationsController;
use Modules\Operations\Http\Controllers\PayrollController;
use Modules\Operations\Http\Controllers\ProjectManagementController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // Workforce, Business Operations & Calendar
    Route::get('/operations/overview', [OperationsController::class, 'overview']);
    Route::get('/operations/departments', [OperationsController::class, 'listDepartments']);
    Route::post('/operations/departments', [OperationsController::class, 'storeDepartment']);
    Route::get('/operations/employees', [OperationsController::class, 'listEmployees']);
    Route::put('/operations/employees/{userId}', [OperationsController::class, 'upsertEmployeeProfile']);
    Route::get('/operations/projects', [OperationsController::class, 'listProjects']);
    Route::post('/operations/projects', [OperationsController::class, 'storeProject']);
    Route::get('/operations/projects/{projectId}', [OperationsController::class, 'showProject']);
    Route::patch('/operations/projects/{projectId}', [OperationsController::class, 'updateProject']);
    Route::delete('/operations/projects/{projectId}', [OperationsController::class, 'destroyProject']);
    Route::post('/operations/projects/{projectId}/members', [ProjectManagementController::class, 'assignMember']);
    Route::delete('/operations/projects/{projectId}/members/{userId}', [ProjectManagementController::class, 'removeMember']);
    Route::post('/operations/projects/{projectId}/milestones', [ProjectManagementController::class, 'storeMilestone']);
    Route::patch('/operations/projects/{projectId}/milestones/{milestoneId}', [ProjectManagementController::class, 'updateMilestone']);
    Route::delete('/operations/projects/{projectId}/milestones/{milestoneId}', [ProjectManagementController::class, 'destroyMilestone']);
    Route::post('/operations/projects/{projectId}/time-logs', [ProjectManagementController::class, 'storeTimeLog']);
    Route::delete('/operations/projects/{projectId}/time-logs/{timeLogId}', [ProjectManagementController::class, 'destroyTimeLog']);
    Route::post('/operations/projects/{projectId}/comments', [ProjectManagementController::class, 'storeComment']);
    Route::get('/operations/projects/{projectId}/export/time-logs', [ProjectManagementController::class, 'exportTimeLogs']);
    Route::get('/operations/projects/{projectId}/export/members', [ProjectManagementController::class, 'exportMembers']);
    Route::post('/operations/projects/{projectId}/import/time-logs', [ProjectManagementController::class, 'importTimeLogs']);

    // Payroll
    Route::get('/payroll', [PayrollController::class, 'index']);
    Route::put('/payroll/employees/{userId}/compensation', [PayrollController::class, 'updateCompensation']);
    Route::post('/payroll/runs', [PayrollController::class, 'storeRun']);
    Route::patch('/payroll/runs/{runId}/items/{itemId}', [PayrollController::class, 'updateItem']);
    Route::post('/payroll/runs/{runId}/approve', [PayrollController::class, 'approveRun']);
    Route::post('/payroll/runs/{runId}/pay', [PayrollController::class, 'markPaid']);
    Route::get('/payroll/runs/{runId}/export', [PayrollController::class, 'exportRun']);
    Route::delete('/payroll/runs/{runId}', [PayrollController::class, 'destroyRun']);

    Route::get('/operations/tasks', [OperationsController::class, 'listTasks']);
    Route::post('/operations/tasks', [OperationsController::class, 'storeTask']);
    Route::patch('/operations/tasks/{taskId}', [OperationsController::class, 'updateTask']);
    Route::delete('/operations/tasks/{taskId}', [OperationsController::class, 'destroyTask']);
    Route::get('/operations/approvals', [OperationsController::class, 'listApprovals']);
    Route::post('/operations/approvals', [OperationsController::class, 'storeApproval']);
    Route::post('/operations/approvals/{id}/decide', [OperationsController::class, 'decideApproval']);
    Route::get('/operations/announcements', [OperationsController::class, 'listAnnouncements']);
    Route::post('/operations/announcements', [OperationsController::class, 'storeAnnouncement']);
    Route::get('/operations/notes', [OperationsController::class, 'listNotes']);
    Route::post('/operations/notes', [OperationsController::class, 'storeNote']);
    Route::get('/operations/calendar', [OperationsController::class, 'calendar']);
});
