<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Department;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Operations\Services\OperationsService;
use Illuminate\Validation\ValidationException;

class CreateDepartmentAction
{
    public function __construct(
        private readonly OperationsService $operationsService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Department
    {
        if (! empty($validated['manager_id'])) {
            $this->operationsService->ensureBusinessMember($business, (int) $validated['manager_id'], 'manager_id');
        }

        $code = isset($validated['code']) && trim($validated['code']) !== ''
            ? strtoupper(trim($validated['code']))
            : $this->operationsService->generateUniqueDepartmentCode($validated['name']);

        if (Department::where('code', $code)->exists()) {
            throw ValidationException::withMessages([
                'code' => ['A department with this code already exists.'],
            ]);
        }

        $department = Department::create([
            'name' => trim($validated['name']),
            'code' => $code,
            'manager_id' => $validated['manager_id'] ?? null,
            'description' => $validated['description'] ?? null,
        ]);

        $this->audit->log($business, $actor, 'operations.department_created', $department, [
            'name' => $department->name,
            'code' => $department->code,
        ], $ipAddress);

        return $department;
    }
}
