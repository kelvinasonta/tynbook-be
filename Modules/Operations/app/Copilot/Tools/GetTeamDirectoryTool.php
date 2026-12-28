<?php

namespace Modules\Operations\Copilot\Tools;

use Modules\Operations\Models\EmployeeProfile;
use Modules\Shared\Copilot\Contracts\CopilotReadTool;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;

class GetTeamDirectoryTool implements CopilotReadTool
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    public function name(): string
    {
        return 'get_team_directory';
    }

    public function description(): string
    {
        return 'List staff members, roles, departments, and active or suspended status in the workspace.';
    }

    public function requiredPermissions(): array
    {
        return ['team.view'];
    }

    public function requiredModule(): ?string
    {
        return null;
    }

    public function execute(CopilotContext $ctx, array $args = []): array
    {
        $business = $ctx->business;
        $members = $business->users()
            ->withPivot(['role', 'status'])
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email']);

        $departmentsByUser = $this->tenancy->runForBusiness($business, function (): array {
            if (! \Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('employee_profiles')) {
                return [];
            }

            return EmployeeProfile::with('department:id,name')
                ->get(['user_id', 'department_id', 'job_title'])
                ->keyBy('user_id')
                ->map(fn (EmployeeProfile $p): array => [
                    'department' => $p->department?->name,
                    'job_title' => $p->job_title,
                ])
                ->all();
        });

        $list = $members->map(function ($u) use ($departmentsByUser): array {
            $profile = $departmentsByUser[$u->id] ?? [];

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => (string) ($u->pivot?->role ?? 'staff'),
                'status' => (string) ($u->pivot?->status ?? 'active'),
                'department' => $profile['department'] ?? null,
                'job_title' => $profile['job_title'] ?? null,
            ];
        })->values()->all();

        $activeCount = collect($list)->where('status', 'active')->count();
        $suspendedCount = collect($list)->where('status', 'suspended')->count();

        return [
            'total_members' => count($list),
            'active_count' => $activeCount,
            'suspended_count' => $suspendedCount,
            'members' => array_slice($list, 0, 50),
        ];
    }
}
