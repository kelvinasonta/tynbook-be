<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\DecideApprovalAction;
use Modules\Workspace\Actions\InitiateApprovalAction;
use Modules\Workspace\Actions\UpdateApprovalPolicyAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\DecideApprovalRequest;
use Modules\Workspace\Http\Requests\InitiateApprovalRequest;
use Modules\Workspace\Http\Requests\UpdateApprovalPolicyRequest;
use Modules\Workspace\Services\ApprovalWorkflowService;
use Modules\Workspace\Services\ApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalWorkflowController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ApprovalService $approvalService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, [
            'operations.view',
            'invoices.view',
            'quotes.view',
            'payments.view',
            'settings.manage',
        ]);

        return response()->json(
            $this->approvalService->listOverview(
                $business,
                $request->user(),
                $request->query('status'),
                $request->query('subject_type'),
                $request->query('subject_id'),
            )
        );
    }

    public function updatePolicy(
        UpdateApprovalPolicyRequest $request,
        string $actionKey,
        UpdateApprovalPolicyAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.manage', 'team.manage']);

        $policy = $action->execute($business, $request->user(), $actionKey, $request->validated(), $request->ip());

        return response()->json(['policy' => $policy]);
    }

    public function initiateRequest(
        InitiateApprovalRequest $request,
        InitiateApprovalAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $validated = $request->validated();

        $catalogEntry = collect(ApprovalWorkflowService::actionCatalog())
            ->firstWhere('action_key', $validated['action_key']);

        if (! $catalogEntry || $catalogEntry['subject_type'] !== $validated['subject_type']) {
            return response()->json([
                'message' => 'Approval subject_type does not match the requested action_key.',
            ], 422);
        }

        $requiredPermissions = match ($validated['action_key']) {
            'invoice.send' => ['invoices.create', 'invoices.edit', 'invoices.send', 'invoices.approve'],
            'quote.convert' => ['quotes.create', 'quotes.edit', 'quotes.send', 'quotes.approve'],
            'payment.record' => ['payments.create', 'payments.approve'],
            'invoice.void' => ['invoices.delete', 'invoices.edit', 'invoices.approve'],
            'expense.approve' => ['expenses.create', 'expenses.edit', 'expenses.approve'],
            'purchase_order.issue' => ['inventory.create', 'inventory.edit', 'inventory.manage'],
            default => ['operations.create', 'operations.approve', 'settings.manage'],
        };

        $this->authorizeAnyPermission($request, $business, $requiredPermissions);

        if ($validated['subject_type'] === 'purchase_order') {
            $this->authorizeModule($business, 'inventory');
        } elseif ($validated['subject_type'] === 'expense') {
            $this->authorizeModule($business, 'finance');
        }

        $enriched = $action->execute($business, $request->user(), $validated, $request->ip());

        return response()->json(['approval' => $enriched], 201);
    }

    public function decide(
        DecideApprovalRequest $request,
        int $id,
        DecideApprovalAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        $enriched = $action->execute($business, $request->user(), $id, $request->validated(), $request->ip());

        return response()->json(['approval' => $enriched]);
    }
}
