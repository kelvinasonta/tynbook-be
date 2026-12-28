<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\CreateWorkflowRuleAction;
use Modules\Workspace\Actions\DeleteWorkflowRuleAction;
use Modules\Workspace\Actions\TestWorkflowTriggerAction;
use Modules\Workspace\Actions\ToggleWorkflowRuleAction;
use Modules\Workspace\Actions\UpdateWorkflowRuleAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\StoreWorkflowRuleRequest;
use Modules\Workspace\Http\Requests\TestWorkflowTriggerRequest;
use Modules\Workspace\Http\Requests\ToggleWorkflowRuleRequest;
use Modules\Workspace\Services\WorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkflowController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly WorkflowService $workflowService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workflows');
        $this->authorizePermission($request, $business, 'workflows.view');

        return response()->json($this->workflowService->listRulesAndLogs($business));
    }

    public function store(StoreWorkflowRuleRequest $request, CreateWorkflowRuleAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workflows');
        $this->authorizePermission($request, $business, 'workflows.manage');

        $rule = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['rule' => $rule], 201);
    }

    public function update(
        StoreWorkflowRuleRequest $request,
        int $ruleId,
        UpdateWorkflowRuleAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workflows');
        $this->authorizePermission($request, $business, 'workflows.manage');

        $rule = $action->execute($business, $request->user(), $ruleId, $request->validated(), $request->ip());

        return response()->json(['rule' => $rule]);
    }

    public function toggle(
        ToggleWorkflowRuleRequest $request,
        int $ruleId,
        ToggleWorkflowRuleAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workflows');
        $this->authorizePermission($request, $business, 'workflows.manage');

        $rule = $action->execute($business, $request->user(), $ruleId, $request->validated(), $request->ip());

        return response()->json(['rule' => $rule]);
    }

    public function destroy(Request $request, int $ruleId, DeleteWorkflowRuleAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workflows');
        $this->authorizePermission($request, $business, 'workflows.manage');

        $action->execute($business, $request->user(), $ruleId, $request->ip());

        return response()->json(['message' => 'Workflow rule deleted.']);
    }

    public function testTrigger(TestWorkflowTriggerRequest $request, TestWorkflowTriggerAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'workflows');
        $this->authorizePermission($request, $business, 'workflows.manage');

        return response()->json(
            $action->execute($business, $request->user(), $request->validated(), $request->ip())
        );
    }
}
