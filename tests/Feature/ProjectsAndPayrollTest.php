<?php

namespace Tests\Feature;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectsAndPayrollTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Business}
     */
    private function bootTenant(string $suffix): array
    {
        if (! \Nwidart\Modules\Facades\Module::isEnabled('Operations')) {
            $this->markTestSkipped('Operations module is disabled for MVP.');
        }

        $res = $this->postJson('/api/auth/register', [
            'name' => "Owner {$suffix}",
            'email' => "pp-{$suffix}@example.com",
            'password' => 'secret1234',
            'business_name' => "PP Co {$suffix}",
        ])->assertCreated();

        $user = User::where('uuid', $res->json('user.id'))->firstOrFail();
        $user->markEmailAsVerified();
        $business = Business::where('uuid', $res->json('business.id'))->firstOrFail();
        $user->forceFill(['plan' => 'scale'])->save();
        $business->forceFill(['plan' => 'scale', 'trial_ends_at' => now()->addDays(14)])->save();

        Sanctum::actingAs($user);

        $this->putJson('/api/modules', [
            'enabled_modules' => ['finance', 'operations', 'workforce'],
        ])->assertOk();

        return [$user, $business];
    }

    public function test_projects_crud_tasks_and_payroll_statutory_lifecycle(): void
    {
        [$user] = $this->bootTenant('lifecycle');

        // 1. Projects lifecycle: assign member, tasks, per-person progress, milestones, time logs, comments
        $projId = $this->postJson('/api/operations/projects', [
            'name' => 'Lagos ERP Rollout',
            'code' => 'PRJ-ERP-01',
            'budget_kobo' => 5_000_000_00,
        ])->assertCreated()->json('project.id');

        $this->postJson("/api/operations/projects/{$projId}/members", [
            'user_id' => $user->id,
            'role' => 'lead',
        ])->assertCreated()->assertJsonPath('project.members.0.user_id', $user->id);

        $taskId = $this->postJson('/api/operations/tasks', [
            'project_id' => $projId,
            'title' => 'Configure Chart of Accounts',
            'assignee_id' => $user->id,
            'priority' => 'high',
        ])->assertCreated()->json('task.id');

        $this->patchJson("/api/operations/tasks/{$taskId}", [
            'status' => 'done',
        ])->assertOk();

        $milestoneId = $this->postJson("/api/operations/projects/{$projId}/milestones", [
            'title' => 'Phase 1 Go-Live',
            'due_date' => '2026-12-15',
        ])->assertCreated()->json('project.milestones.0.id');

        $this->patchJson("/api/operations/projects/{$projId}/milestones/{$milestoneId}", [
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('project.milestones.0.status', 'completed');

        $this->postJson("/api/operations/projects/{$projId}/time-logs", [
            'task_id' => $taskId,
            'hours' => 3.5,
            'is_billable' => true,
            'description' => 'Initial setup',
        ])->assertCreated()->assertJsonPath('project.total_hours_logged', 3.5);

        $this->postJson("/api/operations/projects/{$projId}/comments", [
            'body' => 'Phase 1 completed ahead of schedule.',
        ])->assertCreated()->assertJsonCount(1, 'project.comments');

        $this->getJson("/api/operations/projects/{$projId}")
            ->assertOk()
            ->assertJsonPath('project.name', 'Lagos ERP Rollout')
            ->assertJsonPath('project.progress_percent', 100)
            ->assertJsonPath('project.members.0.progress_percent', 100)
            ->assertJsonPath('project.members.0.hours_logged', 3.5);

        $this->patchJson("/api/operations/projects/{$projId}", [
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('project.status', 'completed');

        // 2. Payroll compensation & Nigerian statutory run
        $this->putJson("/api/payroll/employees/{$user->id}/compensation", [
            'base_salary_kobo' => 300_000_00,
            'housing_allowance_kobo' => 100_000_00,
            'transport_allowance_kobo' => 50_000_00,
            'other_allowance_kobo' => 50_000_00,
            'bank_name' => 'GTBank',
            'bank_account_number' => '0123456789',
            'paye_enabled' => true,
            'pension_enabled' => true,
            'nhf_enabled' => true,
        ])->assertOk();

        $run = $this->postJson('/api/payroll/runs', [
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'pay_date' => '2026-11-28',
        ])->assertCreated()->json('payroll_run');

        $this->assertEquals(500_000_00, $run['total_gross_kobo']);
        // Pension EE = 8% of (300k + 100k + 50k) = 36,000 NGN = 3,600,000 kobo
        $this->assertEquals(3_600_000, $run['total_pension_employee_kobo']);
        $this->assertGreaterThan(0, $run['total_paye_kobo']);
        $this->assertGreaterThan(0, $run['total_net_kobo']);

        $this->postJson("/api/payroll/runs/{$run['id']}/approve")
            ->assertOk()
            ->assertJsonPath('payroll_run.status', 'approved');

        $paid = $this->postJson("/api/payroll/runs/{$run['id']}/pay", ['record_expense' => true])
            ->assertOk()
            ->assertJsonPath('payroll_run.status', 'paid')
            ->json('payroll_run');

        $this->assertNotNull($paid['expense_id']);

        $this->deleteJson("/api/operations/projects/{$projId}")->assertOk();
    }

    public function test_project_role_permissions_notifications_and_csv_import_export(): void
    {
        [$owner, $business] = $this->bootTenant('rbac-csv');

        $projId = $this->postJson('/api/operations/projects', [
            'name' => 'Abuja Cloud Migration',
            'code' => 'PRJ-ABJ-02',
            'budget_kobo' => 2_500_000_00,
        ])->assertCreated()->json('project.id');

        $viewer = User::factory()->create([
            'name' => 'Viewer User',
            'email' => 'viewer-prj@example.com',
        ]);
        $member = User::factory()->create([
            'name' => 'Member User',
            'email' => 'member-prj@example.com',
        ]);
        $lead = User::factory()->create([
            'name' => 'Lead User',
            'email' => 'lead-prj@example.com',
        ]);

        // Attach users to workspace with operations.view/create/edit (without operations.manage)
        $overrides = json_encode(['grant' => ['operations.view', 'operations.create', 'operations.edit'], 'revoke' => []]);
        $business->users()->attach($viewer->id, ['role' => 'staff', 'status' => 'active', 'permission_overrides' => $overrides]);
        $business->users()->attach($member->id, ['role' => 'staff', 'status' => 'active', 'permission_overrides' => $overrides]);
        $business->users()->attach($lead->id, ['role' => 'staff', 'status' => 'active', 'permission_overrides' => $overrides]);

        // Owner assigns roles on the project & triggers assignment notifications
        $this->postJson("/api/operations/projects/{$projId}/members", [
            'user_id' => $viewer->id,
            'role' => 'viewer',
        ])->assertCreated();

        $this->postJson("/api/operations/projects/{$projId}/members", [
            'user_id' => $member->id,
            'role' => 'member',
        ])->assertCreated();

        $this->postJson("/api/operations/projects/{$projId}/members", [
            'user_id' => $lead->id,
            'role' => 'lead',
        ])->assertCreated();

        // Viewer cannot manage members, milestones, or log time, but can comment
        Sanctum::actingAs($viewer);
        $this->getJson("/api/operations/projects/{$projId}")
            ->assertOk()
            ->assertJsonPath('project.permissions.project_role', 'viewer')
            ->assertJsonPath('project.permissions.can_manage_members', false)
            ->assertJsonPath('project.permissions.can_edit_milestones', false)
            ->assertJsonPath('project.permissions.can_log_time', false);

        $this->postJson("/api/operations/projects/{$projId}/milestones", [
            'title' => 'Viewer Blocked Milestone',
        ])->assertForbidden();

        $this->postJson("/api/operations/projects/{$projId}/time-logs", [
            'hours' => 1.5,
        ])->assertForbidden();

        $this->postJson("/api/operations/projects/{$projId}/comments", [
            'body' => 'Viewer status check comment.',
        ])->assertCreated();

        // Member can log time, but cannot create milestones
        Sanctum::actingAs($member);
        $this->postJson("/api/operations/projects/{$projId}/milestones", [
            'title' => 'Member Blocked Milestone',
        ])->assertForbidden();

        $this->postJson("/api/operations/projects/{$projId}/time-logs", [
            'hours' => 2.0,
            'description' => 'Member work',
        ])->assertCreated();

        // Lead can create & complete milestones (which notifies project members)
        Sanctum::actingAs($lead);
        $milestoneId = $this->postJson("/api/operations/projects/{$projId}/milestones", [
            'title' => 'Infra Cutover',
        ])->assertCreated()->json('project.milestones.0.id');

        $this->patchJson("/api/operations/projects/{$projId}/milestones/{$milestoneId}", [
            'status' => 'completed',
        ])->assertOk();

        // CSV Import & Export
        Sanctum::actingAs($owner);
        $csv = "date,email,hours,billable,description\n2026-11-26,member-prj@example.com,4.5,yes,Imported sprint work\n2026-11-26,invalid@example.com,0,yes,Invalid zero hours\n";
        $this->postJson("/api/operations/projects/{$projId}/import/time-logs", [
            'csv' => $csv,
        ])->assertCreated()
            ->assertJsonPath('imported_count', 1)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('project.total_hours_logged', 6.5);

        $membersCsvRes = $this->get("/api/operations/projects/{$projId}/export/members");
        $membersCsvRes->assertOk();
        $this->assertStringContainsString('text/csv', (string) $membersCsvRes->headers->get('content-type'));
        $this->assertStringContainsString('viewer-prj@example.com', $membersCsvRes->streamedContent());

        $timeCsvRes = $this->get("/api/operations/projects/{$projId}/export/time-logs");
        $timeCsvRes->assertOk();
        $this->assertStringContainsString('Imported sprint work', $timeCsvRes->streamedContent());

        // Verify in-app notifications were created in tenant DB
        $this->assertDatabaseHas('in_app_notifications', [
            'type' => 'project.member_assigned',
            'user_id' => $member->id,
        ], 'tenant');
        $this->assertDatabaseHas('in_app_notifications', [
            'type' => 'project.milestone_completed',
            'user_id' => $member->id,
        ], 'tenant');
    }
}
