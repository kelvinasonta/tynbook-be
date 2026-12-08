<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Department;
use Modules\Shared\Models\Tenant\EmployeeProfile;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

class UpsertEmployeeProfileAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, int $userId, array $validated, ?string $ipAddress = null): EmployeeProfile
    {
        $belongs = $business->owner_id === $userId
            || $business->users()->where('users.id', $userId)->exists();
        abort_if(! $belongs, 404, 'User does not belong to this organization.');

        if (! empty($validated['department_id']) && ! Department::whereKey((int) $validated['department_id'])->exists()) {
            throw ValidationException::withMessages([
                'department_id' => ['Selected department does not exist.'],
            ]);
        }

        $profile = EmployeeProfile::updateOrCreate(
            ['user_id' => $userId],
            [
                'department_id' => $validated['department_id'] ?? null,
                'job_title' => $validated['job_title'] ?? null,
                'employee_code' => $validated['employee_code'] ?? null,
                'employment_type' => $validated['employment_type'] ?? 'full_time',
                'phone' => $validated['phone'] ?? null,
                'joined_at' => $validated['joined_at'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]
        );

        $this->audit->log($business, $actor, 'operations.employee_profile_updated', $profile, [
            'user_id' => $userId,
            'department_id' => $profile->department_id,
            'job_title' => $profile->job_title,
        ], $ipAddress);

        return $profile->fresh('department:id,name,code');
    }
}
