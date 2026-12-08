<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Shared\Models\Tenant\Department;
use Modules\Shared\Models\Tenant\Project;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Operations\Services\OperationsService;
use Illuminate\Validation\ValidationException;

class CreateProjectAction
{
    public function __construct(
        private readonly OperationsService $operationsService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Project
    {
        if (! empty($validated['customer_id'])) {
            $customerExists = Customer::where('business_id', $business->id)
                ->whereKey((int) $validated['customer_id'])
                ->exists();
            if (! $customerExists) {
                throw ValidationException::withMessages([
                    'customer_id' => ['Selected customer does not belong to this organization.'],
                ]);
            }
        }

        if (! empty($validated['department_id']) && ! Department::whereKey((int) $validated['department_id'])->exists()) {
            throw ValidationException::withMessages([
                'department_id' => ['Selected department does not exist.'],
            ]);
        }

        if (! empty($validated['owner_id'])) {
            $this->operationsService->ensureBusinessMember($business, (int) $validated['owner_id'], 'owner_id');
        }

        $project = Project::create([
            'name' => trim($validated['name']),
            'code' => $validated['code'] ?? null,
            'customer_id' => $validated['customer_id'] ?? null,
            'department_id' => $validated['department_id'] ?? null,
            'owner_id' => $validated['owner_id'] ?? $actor->id,
            'status' => $validated['status'] ?? 'active',
            'budget_kobo' => (int) ($validated['budget_kobo'] ?? 0),
            'start_date' => $validated['start_date'] ?? null,
            'due_date' => $validated['due_date'] ?? null,
            'description' => $validated['description'] ?? null,
        ]);

        $this->audit->log($business, $actor, 'operations.project_created', $project, [
            'name' => $project->name,
            'status' => $project->status,
        ], $ipAddress);

        return $project;
    }
}
