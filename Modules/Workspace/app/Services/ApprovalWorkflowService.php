<?php

namespace Modules\Workspace\Services;

use Modules\Notifications\Services\InAppNotificationService;

use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;

use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\ApprovalPolicy;
use Modules\Workspace\Models\ApprovalRequest;
use Modules\Workspace\Models\ApprovalStep;
use Modules\Finance\Models\Expense;
use Modules\Auth\Models\User;
use Modules\Workspace\Services\RoleService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ApprovalWorkflowService
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
        private readonly InAppNotificationService $notifications,
        private readonly EntitlementService $entitlements,
        private readonly RoleService $roleService,
    ) {}

    /**
     * Sensitive operations that support configurable multi-stage approvals.
     *
     * @return list<array{
     *     action_key: string,
     *     name: string,
     *     description: string,
     *     subject_type: string,
     *     default_stages: list<array{order: int, label: string, role_slug: string, user_id: ?int}>
     * }>
     */
    public static function actionCatalog(): array
    {
        return [
            [
                'action_key' => 'invoice.send',
                'name' => 'Send / Issue Invoice to Customer',
                'description' => 'Require multi-stage review & sign-off before a draft invoice can be issued or emailed (e.g. Sales creates -> Manager reviews -> Owner approves).',
                'subject_type' => 'invoice',
                'default_stages' => [
                    ['order' => 1, 'label' => 'Manager Review', 'role_slug' => 'manager', 'user_id' => null],
                    ['order' => 2, 'label' => 'Owner Final Approval', 'role_slug' => 'owner', 'user_id' => null],
                ],
            ],
            [
                'action_key' => 'quote.convert',
                'name' => 'Convert Quote / Proforma to Invoice',
                'description' => 'Require internal review before converting an approved quotation or proforma into an official receivable invoice.',
                'subject_type' => 'quote',
                'default_stages' => [
                    ['order' => 1, 'label' => 'Manager / Finance Review', 'role_slug' => 'manager', 'user_id' => null],
                    ['order' => 2, 'label' => 'Owner Sign-off', 'role_slug' => 'owner', 'user_id' => null],
                ],
            ],
            [
                'action_key' => 'payment.record',
                'name' => 'Record Manual Payment Settlement',
                'description' => 'Require Finance / Accountant verification before a manual settlement creates an official customer receipt.',
                'subject_type' => 'invoice',
                'default_stages' => [
                    ['order' => 1, 'label' => 'Finance Verification', 'role_slug' => 'finance', 'user_id' => null],
                ],
            ],
            [
                'action_key' => 'invoice.void',
                'name' => 'Void / Cancel Issued Invoice',
                'description' => 'Prevent unilateral invoice cancellation by requiring senior management or owner approval.',
                'subject_type' => 'invoice',
                'default_stages' => [
                    ['order' => 1, 'label' => 'Accountant Review', 'role_slug' => 'accountant', 'user_id' => null],
                    ['order' => 2, 'label' => 'Owner Approval', 'role_slug' => 'owner', 'user_id' => null],
                ],
            ],
            [
                'action_key' => 'expense.approve',
                'name' => 'Approve Operating Expense',
                'description' => 'Route submitted company expenses through multi-tier financial and leadership approval.',
                'subject_type' => 'expense',
                'default_stages' => [
                    ['order' => 1, 'label' => 'Finance Check', 'role_slug' => 'finance', 'user_id' => null],
                    ['order' => 2, 'label' => 'Owner Authorization', 'role_slug' => 'owner', 'user_id' => null],
                ],
            ],
            [
                'action_key' => 'purchase_order.issue',
                'name' => 'Issue Supplier Purchase Order',
                'description' => 'Require budget/procurement approval before issuing a supplier PO.',
                'subject_type' => 'purchase_order',
                'default_stages' => [
                    ['order' => 1, 'label' => 'Operations / Manager Review', 'role_slug' => 'manager', 'user_id' => null],
                    ['order' => 2, 'label' => 'Owner Sign-off', 'role_slug' => 'owner', 'user_id' => null],
                ],
            ],
        ];
    }

    public function seedDefaultPolicies(Business $business): void
    {
        $this->tenancy->ensureProvisioned($business);

        $this->tenancy->runForBusiness($business, function (): void {
            if (! Schema::connection('tenant')->hasTable('approval_policies')) {
                return;
            }

            $existingKeys = ApprovalPolicy::query()->pluck('action_key')->flip();
            $now = now();
            $rowsToInsert = [];

            foreach (self::actionCatalog() as $item) {
                if ($existingKeys->has($item['action_key'])) {
                    continue;
                }

                $rowsToInsert[] = [
                    'uuid' => (string) Str::uuid(),
                    'action_key' => $item['action_key'],
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'is_active' => false,
                    'min_amount_kobo' => 0,
                    'require_maker_checker' => true,
                    'solo_fallback_enabled' => true,
                    'min_approvers_for_dual_control' => 2,
                    'stages' => json_encode($item['default_stages'], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($rowsToInsert !== []) {
                ApprovalPolicy::insert($rowsToInsert);
            }
        });
    }

    public function findActivePolicy(Business $business, string $actionKey, int $amountKobo = 0): ?ApprovalPolicy
    {
        if (! $this->entitlements->canUseApprovals($business)) {
            return null;
        }

        $this->tenancy->ensureProvisioned($business);

        return $this->tenancy->runForBusiness($business, function () use ($actionKey, $amountKobo): ?ApprovalPolicy {
            if (! Schema::connection('tenant')->hasTable('approval_policies')) {
                return null;
            }

            $policy = ApprovalPolicy::where('action_key', $actionKey)
                ->where('is_active', true)
                ->first();

            if (! $policy || empty($policy->stages)) {
                return null;
            }

            if ($amountKobo < (int) $policy->min_amount_kobo) {
                return null;
            }

            return $policy;
        });
    }

    /**
     * Evaluate whether a sensitive action is gated by an active approval policy.
     * If gated and not yet approved, creates/returns the active multi-stage ApprovalRequest.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{
     *     blocked: bool,
     *     already_pending: bool,
     *     policy: ?ApprovalPolicy,
     *     approval_request: ?ApprovalRequest,
     *     message: ?string
     * }
     */
    public function evaluateGate(
        Business $business,
        User $actor,
        string $actionKey,
        string $subjectType,
        int $subjectId,
        string $title,
        int $amountKobo = 0,
        ?string $description = null,
        array $metadata = [],
        ?string $ipAddress = null
    ): array {
        $policy = $this->findActivePolicy($business, $actionKey, $amountKobo);

        if (! $policy) {
            return [
                'blocked' => false,
                'already_pending' => false,
                'policy' => null,
                'approval_request' => null,
                'message' => null,
            ];
        }

        $outcome = $this->tenancy->runForBusiness($business, function () use (
            $policy,
            $actor,
            $actionKey,
            $subjectType,
            $subjectId,
            $title,
            $amountKobo,
            $description,
            $metadata
        ): array {
            /** @var ApprovalRequest|null $latest */
            $latest = ApprovalRequest::query()
                ->where('action_key', $actionKey)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->with('steps')
                ->latest('id')
                ->first();

            if ($latest && $latest->status === 'approved') {
                return [
                    'blocked' => false,
                    'already_pending' => false,
                    'approval_request' => $latest,
                    'created_new' => false,
                ];
            }

            if ($latest && $latest->status === 'pending') {
                return [
                    'blocked' => true,
                    'already_pending' => true,
                    'approval_request' => $latest,
                    'created_new' => false,
                ];
            }

            $created = $this->persistApprovalChain(
                $policy,
                $actor,
                $actionKey,
                $subjectType,
                $subjectId,
                $title,
                $amountKobo,
                $description,
                $metadata
            );

            return [
                'blocked' => true,
                'already_pending' => false,
                'approval_request' => $created,
                'created_new' => true,
            ];
        });

        /** @var ApprovalRequest $approvalRequest */
        $approvalRequest = $outcome['approval_request'];

        if (! empty($outcome['created_new'])) {
            $this->audit->log($business, $actor, 'approval.chain_started', null, [
                'approval_request_id' => $approvalRequest->id,
                'action_key' => $actionKey,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'total_steps' => $approvalRequest->total_steps,
                'amount_kobo' => $amountKobo,
            ], $ipAddress);

            $this->notifyStageApprovers($business, $approvalRequest, $actor);
        }

        $currentStep = $approvalRequest->steps
            ->firstWhere('step_order', (int) $approvalRequest->current_step_order);

        $stepHint = $currentStep
            ? "Stage {$currentStep->step_order} of {$approvalRequest->total_steps}: {$currentStep->label}"
                .($currentStep->required_role_slug ? " ({$currentStep->required_role_slug})" : '')
            : 'Pending approval';

        $message = $outcome['blocked']
            ? "Approval required for '{$policy->name}'. Waiting on {$stepHint}."
            : null;

        return [
            'blocked' => (bool) $outcome['blocked'],
            'already_pending' => (bool) $outcome['already_pending'],
            'policy' => $policy,
            'approval_request' => $approvalRequest,
            'message' => $message,
        ];
    }

    /**
     * Explicitly initiate an approval chain for an entity (e.g., Sales clicks "Submit for Approval").
     *
     * @param  array<string, mixed>  $metadata
     */
    public function initiateChain(
        Business $business,
        User $actor,
        string $actionKey,
        string $subjectType,
        int $subjectId,
        string $title,
        int $amountKobo = 0,
        ?string $description = null,
        array $metadata = [],
        ?string $ipAddress = null
    ): ApprovalRequest {
        $this->seedDefaultPolicies($business);

        $approval = $this->tenancy->runForBusiness($business, function () use (
            $actor,
            $actionKey,
            $subjectType,
            $subjectId,
            $title,
            $amountKobo,
            $description,
            $metadata
        ): ApprovalRequest {
            $existing = ApprovalRequest::query()
                ->where('action_key', $actionKey)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->where('status', 'pending')
                ->with('steps')
                ->latest('id')
                ->first();

            if ($existing) {
                return $existing;
            }

            /** @var ApprovalPolicy|null $policy */
            $policy = ApprovalPolicy::where('action_key', $actionKey)->first();

            if (! $policy || empty($policy->stages)) {
                return $this->persistAdHocSingleStep(
                    $actor,
                    $actionKey,
                    $subjectType,
                    $subjectId,
                    $title,
                    $amountKobo,
                    $description,
                    $metadata
                );
            }

            return $this->persistApprovalChain(
                $policy,
                $actor,
                $actionKey,
                $subjectType,
                $subjectId,
                $title,
                $amountKobo,
                $description,
                $metadata
            );
        });

        $this->audit->log($business, $actor, 'approval.chain_started', null, [
            'approval_request_id' => $approval->id,
            'action_key' => $actionKey,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'total_steps' => $approval->total_steps,
        ], $ipAddress);

        $this->notifyStageApprovers($business, $approval, $actor);

        return $approval;
    }

    public function decideStep(
        Business $business,
        int $approvalRequestId,
        User $actor,
        string $decision,
        ?string $note = null,
        ?string $ipAddress = null
    ): ApprovalRequest {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Decision must be approved or rejected.');
        }

        $this->tenancy->ensureProvisioned($business);

        $activeMembers = $this->loadActiveWorkspaceMembers($business);
        $actorMember = $activeMembers->firstWhere('id', (int) $actor->id);
        $actorRole = $actorMember['role'] ?? strtolower((string) ($actor->roleInBusiness($business) ?? ''));
        if ((int) $business->owner_id === (int) $actor->id) {
            $actorRole = 'owner';
        }
        $actorPermissions = $actorMember['permissions'] ?? $this->roleService->effectivePermissions($business, $actor);

        $result = $this->tenancy->runForBusiness($business, function () use (
            $business,
            $approvalRequestId,
            $actor,
            $actorRole,
            $actorPermissions,
            $activeMembers,
            $decision,
            $note
        ): array {
            return DB::connection('tenant')->transaction(function () use (
                $business,
                $approvalRequestId,
                $actor,
                $actorRole,
                $actorPermissions,
                $activeMembers,
                $decision,
                $note
            ): array {
                /** @var ApprovalRequest|null $approval */
                $approval = ApprovalRequest::whereKey($approvalRequestId)->lockForUpdate()->first();
                if (! $approval) {
                    abort(404, 'Approval request not found.');
                }

                if ($approval->status !== 'pending') {
                    abort(422, 'This approval request has already been finalized.');
                }

                $policy = $approval->policy_id
                    ? ApprovalPolicy::find($approval->policy_id)
                    : null;

                /** @var ApprovalStep|null $currentStep */
                $currentStep = ApprovalStep::where('approval_request_id', $approval->id)
                    ->where('step_order', $approval->current_step_order)
                    ->lockForUpdate()
                    ->first();

                if ($currentStep) {
                    $denial = $this->stepEligibilityDenial($actor->id, $actorRole, $actorPermissions, $currentStep);
                    if ($denial !== null) {
                        abort(403, $denial);
                    }
                } elseif (! in_array($actorRole, ['owner', 'manager', 'administrator'], true)) {
                    abort(403, 'Requires an owner, manager, or administrator role to decide this approval.');
                }

                $makerCheck = $this->evaluateMakerChecker(
                    $policy,
                    $currentStep,
                    (int) $approval->requested_by,
                    (int) $actor->id,
                    $activeMembers,
                    $business,
                );
                if (! $makerCheck['allowed']) {
                    abort(403, $makerCheck['reason']);
                }

                if ($currentStep) {
                    $currentStep->forceFill([
                        'status' => $decision,
                        'acted_by' => $actor->id,
                        'solo_fallback_used' => $makerCheck['solo_fallback'],
                        'decision_note' => $note,
                        'acted_at' => now(),
                    ])->save();
                }

                $finalized = false;
                $nextStep = null;

                if ($decision === 'rejected') {
                    $approval->forceFill([
                        'status' => 'rejected',
                        'reviewer_id' => $actor->id,
                        'decision_note' => $note,
                        'reviewed_at' => now(),
                    ])->save();
                    $finalized = true;
                } else {
                    /** @var ApprovalStep|null $nextStep */
                    $nextStep = ApprovalStep::where('approval_request_id', $approval->id)
                        ->where('step_order', '>', $approval->current_step_order)
                        ->orderBy('step_order')
                        ->lockForUpdate()
                        ->first();

                    if ($nextStep) {
                        $nextStep->forceFill(['status' => 'pending'])->save();
                        $approval->forceFill([
                            'current_step_order' => $nextStep->step_order,
                            'reviewer_id' => $actor->id,
                            'decision_note' => $note,
                            'reviewed_at' => now(),
                        ])->save();
                    } else {
                        $approval->forceFill([
                            'status' => 'approved',
                            'reviewer_id' => $actor->id,
                            'decision_note' => $note,
                            'reviewed_at' => now(),
                            'approved_at' => now(),
                        ])->save();
                        $finalized = true;
                    }
                }

                if ($finalized && $approval->subject_type === 'expense') {
                    $expense = Expense::whereKey($approval->subject_id)->lockForUpdate()->first();
                    if ($expense) {
                        $expense->forceFill([
                            'status' => $decision === 'approved' ? Expense::STATUS_APPROVED : Expense::STATUS_REJECTED,
                            'approved_by' => $decision === 'approved' ? $actor->id : $expense->approved_by,
                            'approved_at' => $decision === 'approved' ? now() : $expense->approved_at,
                        ])->save();
                    }
                }

                return [
                    'approval' => $approval->fresh('steps'),
                    'current_step' => $currentStep?->fresh(),
                    'next_step' => $nextStep?->fresh(),
                    'finalized' => $finalized,
                    'solo_fallback_used' => $makerCheck['solo_fallback'],
                ];
            });
        });

        /** @var ApprovalRequest $updated */
        $updated = $result['approval'];

        $this->audit->log($business, $actor, "approval.step_{$decision}", null, [
            'approval_request_id' => $updated->id,
            'action_key' => $updated->action_key,
            'subject_type' => $updated->subject_type,
            'subject_id' => $updated->subject_id,
            'step_order' => $result['current_step']?->step_order ?? 1,
            'finalized' => $result['finalized'],
            'solo_fallback_used' => (bool) ($result['solo_fallback_used'] ?? false),
            'note' => $note,
        ], $ipAddress);

        if ($result['finalized']) {
            $actionLabel = $updated->action_key ?: $updated->subject_type;
            $this->notifications->notify(
                $business,
                "approval.{$decision}",
                'Approval '.ucfirst($decision).": {$updated->title}",
                $decision === 'approved'
                    ? "All approval stages passed for {$actionLabel}. You may now proceed."
                    : "{$actor->name} rejected the request".($note ? ": {$note}" : '.'),
                $updated->requested_by,
                $actor->id,
                $decision === 'approved' ? 'success' : 'warning',
                '/approvals',
                'ApprovalRequest',
                $updated->id,
                ['subject_type' => $updated->subject_type, 'subject_id' => $updated->subject_id]
            );

            $requester = $updated->requested_by ? User::find($updated->requested_by) : null;
            if ($requester) {
                \Modules\Workspace\Events\ApprovalDecidedEvent::dispatch(
                    $business,
                    (string) $updated->title,
                    $actor,
                    $requester,
                    $decision,
                    $note,
                );
            }
        } elseif ($result['next_step']) {
            $this->notifyStageApprovers($business, $updated, $actor);
        }

        $this->notifications->pulse($business, "approval.step_{$decision}", [
            'approval_request_id' => $updated->id,
            'status' => $updated->status,
            'current_step_order' => $updated->current_step_order,
        ]);

        return $updated;
    }

    /**
     * Enrich requests with requester details and whether the given user can act on the active stage.
     *
     * @param  Collection<int, ApprovalRequest>  $requests
     * @return Collection<int, array<string, mixed>>
     */
    public function enrichRequests(Business $business, User $actor, Collection $requests): Collection
    {
        if ($requests->isEmpty()) {
            return collect();
        }

        $missingSteps = $requests->contains(fn (ApprovalRequest $req): bool => ! $req->relationLoaded('steps'));
        $policyIds = $requests->pluck('policy_id')->filter()->unique()->values()->all();

        $policies = ($missingSteps || $policyIds !== [])
            ? $this->tenancy->runForBusiness($business, function () use ($requests, $missingSteps, $policyIds): Collection {
                if ($missingSteps) {
                    $requests->loadMissing('steps');
                }

                if ($policyIds === [] || ! Schema::connection('tenant')->hasTable('approval_policies')) {
                    return collect();
                }

                return ApprovalPolicy::whereIn('id', $policyIds)
                    ->get([
                        'id',
                        'require_maker_checker',
                        'solo_fallback_enabled',
                        'min_approvers_for_dual_control',
                    ])
                    ->keyBy('id');
            })
            : collect();

        $userIds = collect();
        foreach ($requests as $req) {
            if ($req->requested_by) {
                $userIds->push((int) $req->requested_by);
            }
            if ($req->reviewer_id) {
                $userIds->push((int) $req->reviewer_id);
            }
            foreach ($req->steps as $step) {
                if ($step->acted_by) {
                    $userIds->push((int) $step->acted_by);
                }
                if ($step->required_user_id) {
                    $userIds->push((int) $step->required_user_id);
                }
            }
        }

        $users = $userIds->isNotEmpty()
            ? User::whereIn('id', $userIds->unique()->values())->get(['id', 'name', 'email'])->keyBy('id')
            : collect();

        $activeMembers = $this->loadActiveWorkspaceMembers($business);
        $actorMember = $activeMembers->firstWhere('id', (int) $actor->id);
        $actorRole = $actorMember['role'] ?? strtolower((string) ($actor->roleInBusiness($business) ?? ''));
        if ((int) $business->owner_id === (int) $actor->id) {
            $actorRole = 'owner';
        }
        $actorPermissions = $actorMember['permissions'] ?? $this->roleService->effectivePermissions($business, $actor);

        return $requests->map(function (ApprovalRequest $req) use ($business, $users, $policies, $actor, $actorRole, $actorPermissions, $activeMembers): array {
            $policy = $req->policy_id ? $policies->get($req->policy_id) : null;
            $requireMakerChecker = $policy ? (bool) $policy->require_maker_checker : true;
            $soloFallbackEnabled = $policy ? (bool) ($policy->solo_fallback_enabled ?? true) : true;
            $minApproversForDualControl = $policy ? max(2, (int) ($policy->min_approvers_for_dual_control ?? 2)) : 2;
            $activeStep = $req->steps->firstWhere('step_order', (int) $req->current_step_order);

            $makerCheck = $this->evaluateMakerChecker(
                $policy,
                $activeStep,
                (int) $req->requested_by,
                (int) $actor->id,
                $activeMembers,
                $business,
            );

            $canAct = false;
            $blockReason = null;

            if ($req->status !== 'pending') {
                $blockReason = 'Already finalized.';
            } elseif ($activeStep) {
                $denial = $this->stepEligibilityDenial($actor->id, $actorRole, $actorPermissions, $activeStep, $users);
                if ($denial !== null) {
                    $blockReason = $denial;
                } elseif (! $makerCheck['allowed']) {
                    $blockReason = $makerCheck['reason'];
                } else {
                    $canAct = true;
                }
            } elseif (! in_array($actorRole, ['owner', 'manager', 'administrator'], true)) {
                $blockReason = 'Requires an owner, manager, or administrator role.';
            } elseif (! $makerCheck['allowed']) {
                $blockReason = $makerCheck['reason'];
            } else {
                $canAct = true;
            }

            $stepsPayload = $req->steps->map(function (ApprovalStep $s) use ($users): array {
                return [
                    ...$s->toArray(),
                    'actor' => $s->acted_by ? $users->get((int) $s->acted_by) : null,
                    'required_user' => $s->required_user_id ? $users->get((int) $s->required_user_id) : null,
                ];
            })->values()->all();

            return [
                ...$req->toArray(),
                'requester' => $req->requested_by ? $users->get((int) $req->requested_by) : null,
                'reviewer' => $req->reviewer_id ? $users->get((int) $req->reviewer_id) : null,
                'steps' => $stepsPayload,
                'current_step' => $activeStep,
                'can_current_user_act' => $canAct,
                'cannot_act_reason' => $blockReason,
                'require_maker_checker' => $requireMakerChecker,
                'solo_fallback_enabled' => $soloFallbackEnabled,
                'min_approvers_for_dual_control' => $minApproversForDualControl,
                'solo_fallback_active' => $makerCheck['solo_fallback'],
            ];
        })->values();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function persistApprovalChain(
        ApprovalPolicy $policy,
        User $actor,
        string $actionKey,
        string $subjectType,
        int $subjectId,
        string $title,
        int $amountKobo,
        ?string $description,
        array $metadata
    ): ApprovalRequest {
        $stages = collect($policy->stages ?? [])
            ->sortBy('order')
            ->values();

        if ($stages->isEmpty()) {
            return $this->persistAdHocSingleStep($actor, $actionKey, $subjectType, $subjectId, $title, $amountKobo, $description, $metadata);
        }

        $approval = ApprovalRequest::create([
            'policy_id' => $policy->id,
            'action_key' => $actionKey,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'title' => $title,
            'description' => $description,
            'amount_kobo' => $amountKobo,
            'status' => 'pending',
            'current_step_order' => 1,
            'total_steps' => $stages->count(),
            'requested_by' => $actor->id,
            'metadata' => $metadata,
        ]);

        $now = now();
        $stepRows = [];
        foreach ($stages as $index => $stage) {
            $order = $index + 1;
            $roleSlugs = $this->extractStageRoleSlugs($stage);
            $requiredPermission = ! empty($stage['required_permission']) ? trim((string) $stage['required_permission']) : null;
            $stepRows[] = [
                'approval_request_id' => $approval->id,
                'step_order' => $order,
                'label' => trim((string) ($stage['label'] ?? "Stage {$order}")),
                'required_role_slug' => $roleSlugs[0] ?? null,
                'required_role_slugs' => $roleSlugs !== [] ? json_encode($roleSlugs, JSON_THROW_ON_ERROR) : null,
                'required_permission' => $requiredPermission,
                'required_user_id' => ! empty($stage['user_id']) ? (int) $stage['user_id'] : null,
                'status' => $order === 1 ? 'pending' : 'waiting',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($stepRows !== []) {
            ApprovalStep::insert($stepRows);
        }

        return $approval->fresh('steps');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function persistAdHocSingleStep(
        User $actor,
        string $actionKey,
        string $subjectType,
        int $subjectId,
        string $title,
        int $amountKobo,
        ?string $description,
        array $metadata
    ): ApprovalRequest {
        $approval = ApprovalRequest::create([
            'policy_id' => null,
            'action_key' => $actionKey,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'title' => $title,
            'description' => $description,
            'amount_kobo' => $amountKobo,
            'status' => 'pending',
            'current_step_order' => 1,
            'total_steps' => 1,
            'requested_by' => $actor->id,
            'metadata' => $metadata,
        ]);

        ApprovalStep::create([
            'approval_request_id' => $approval->id,
            'step_order' => 1,
            'label' => 'Owner / Manager Approval',
            'required_role_slug' => 'owner',
            'status' => 'pending',
        ]);

        return $approval->fresh('steps');
    }

    private function notifyStageApprovers(Business $business, ApprovalRequest $approval, User $actor): void
    {
        $step = $approval->steps->firstWhere('step_order', (int) $approval->current_step_order);
        if (! $step) {
            return;
        }

        $activeMembers = $this->loadActiveWorkspaceMembers($business);
        $targets = collect();
        foreach ($activeMembers as $member) {
            if ($this->stepEligibilityDenial($member['id'], $member['role'], $member['permissions'], $step) === null) {
                $targets->push($member['id']);
            }
        }

        $targets = $targets->unique()->reject(fn ($id) => (int) $id === (int) $approval->requested_by);
        if ($targets->isEmpty()) {
            $targets = collect([(int) $business->owner_id]);
        }

        $approvers = User::whereIn('id', $targets->all())->get()->keyBy('id');

        foreach ($targets as $targetId) {
            $this->notifications->notify(
                $business,
                'approval.stage_pending',
                "Approval Needed (Stage {$step->step_order}/{$approval->total_steps}): {$approval->title}",
                "{$step->label} requested by {$actor->name}.",
                (int) $targetId,
                $actor->id,
                'warning',
                '/approvals',
                'ApprovalRequest',
                $approval->id,
                [
                    'action_key' => $approval->action_key,
                    'subject_type' => $approval->subject_type,
                    'subject_id' => $approval->subject_id,
                    'step_order' => $step->step_order,
                ]
            );

            $approver = $approvers->get((int) $targetId);
            if ($approver) {
                \Modules\Workspace\Events\ApprovalStagePendingEvent::dispatch(
                    $business,
                    (string) $approval->title,
                    $approval->amount_kobo !== null ? (int) $approval->amount_kobo : null,
                    $actor,
                    $approver,
                );
            }
        }
    }

    /**
     * @return Collection<int, array{id: int, role: string, permissions: list<string>}>
     */
    private function loadActiveWorkspaceMembers(Business $business): Collection
    {
        $members = collect();

        $pivotUsers = $business->users()
            ->wherePivot('status', 'active')
            ->get(['users.id', 'users.name', 'users.email']);

        foreach ($pivotUsers as $memberUser) {
            $roleSlug = (int) $business->owner_id === (int) $memberUser->id
                ? 'owner'
                : strtolower((string) ($memberUser->pivot?->role ?? ''));

            $members->put((int) $memberUser->id, [
                'id' => (int) $memberUser->id,
                'role' => $roleSlug,
                'permissions' => $this->roleService->effectivePermissions($business, $memberUser),
            ]);
        }

        if ($business->owner_id && ! $members->has((int) $business->owner_id)) {
            $ownerUser = User::find($business->owner_id);
            if ($ownerUser) {
                $members->put((int) $ownerUser->id, [
                    'id' => (int) $ownerUser->id,
                    'role' => 'owner',
                    'permissions' => $this->roleService->effectivePermissions($business, $ownerUser),
                ]);
            }
        }

        return $members->values();
    }

    /**
     * @param  array<string, mixed>  $stage
     * @return list<string>
     */
    private function extractStageRoleSlugs(array $stage): array
    {
        $raw = [];
        if (! empty($stage['role_slugs']) && is_array($stage['role_slugs'])) {
            $raw = $stage['role_slugs'];
        } elseif (! empty($stage['role_slug'])) {
            $raw = [$stage['role_slug']];
        }

        return collect($raw)
            ->map(fn ($slug): string => strtolower(trim((string) $slug)))
            ->filter(fn (string $slug): bool => $slug !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function stepAllowedRoles(ApprovalStep $step): array
    {
        $raw = is_array($step->required_role_slugs) && $step->required_role_slugs !== []
            ? $step->required_role_slugs
            : (! empty($step->required_role_slug) ? [$step->required_role_slug] : []);

        return collect($raw)
            ->map(fn ($slug): string => strtolower(trim((string) $slug)))
            ->filter(fn (string $slug): bool => $slug !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $actorPermissions
     * @param  Collection<int, User>|null  $users
     */
    private function stepEligibilityDenial(
        int $actorId,
        string $actorRole,
        array $actorPermissions,
        ApprovalStep $step,
        ?Collection $users = null,
    ): ?string {
        if ($step->required_user_id && (int) $step->required_user_id !== $actorId) {
            $assigned = $users?->get((int) $step->required_user_id);

            return $assigned
                ? "Assigned to {$assigned->name}."
                : 'This stage is assigned to a specific designated approver.';
        }

        $allowedRoles = $this->stepAllowedRoles($step);
        if ($allowedRoles !== [] && ! in_array($actorRole, $allowedRoles, true)) {
            if (count($allowedRoles) === 1) {
                return "Stage {$step->step_order} ({$step->label}) requires the '{$allowedRoles[0]}' role.";
            }

            return "Stage {$step->step_order} ({$step->label}) requires one of these roles: ".implode(', ', $allowedRoles).'.';
        }

        $requiredPermission = ! empty($step->required_permission) ? trim((string) $step->required_permission) : null;
        if ($requiredPermission !== null && ! in_array($requiredPermission, $actorPermissions, true)) {
            return "Stage {$step->step_order} ({$step->label}) requires the '{$requiredPermission}' permission.";
        }

        return null;
    }

    /**
     * Evaluate separation of duties with automatic solo-founder / low-headcount fallback.
     *
     * @param  Collection<int, array{id: int, role: string, permissions: list<string>}>  $activeMembers
     * @return array{allowed: bool, solo_fallback: bool, reason: ?string}
     */
    private function evaluateMakerChecker(
        ?ApprovalPolicy $policy,
        ?ApprovalStep $step,
        int $requestedBy,
        int $actorId,
        Collection $activeMembers,
        Business $business,
    ): array {
        $requireMakerChecker = $policy ? (bool) $policy->require_maker_checker : true;
        if (! $requireMakerChecker || $actorId !== $requestedBy) {
            return ['allowed' => true, 'solo_fallback' => false, 'reason' => null];
        }

        $soloFallbackEnabled = $policy ? (bool) ($policy->solo_fallback_enabled ?? true) : true;
        $minApprovers = $policy ? max(2, (int) ($policy->min_approvers_for_dual_control ?? 2)) : 2;

        if (! $soloFallbackEnabled) {
            return [
                'allowed' => false,
                'solo_fallback' => false,
                'reason' => 'Separation of duties: strict dual control blocks self-approval even on solo workspaces.',
            ];
        }

        $otherEligible = $activeMembers->filter(function (array $member) use ($requestedBy, $step): bool {
            if ($member['id'] === $requestedBy) {
                return false;
            }
            if ($step) {
                return $this->stepEligibilityDenial($member['id'], $member['role'], $member['permissions'], $step) === null;
            }

            return in_array($member['role'], ['owner', 'manager', 'administrator'], true);
        });

        if ($otherEligible->isEmpty()) {
            return [
                'allowed' => true,
                'solo_fallback' => true,
                'reason' => 'Solo-approver fallback: no other eligible approver exists for this stage.',
            ];
        }

        $teamSize = max(1, $activeMembers->count());
        if ($teamSize < $minApprovers) {
            return [
                'allowed' => true,
                'solo_fallback' => true,
                'reason' => "Team threshold fallback: {$teamSize} active member(s), below the dual-control threshold of {$minApprovers}.",
            ];
        }

        return [
            'allowed' => false,
            'solo_fallback' => false,
            'reason' => "Waiting on another eligible team member (separation of duties: {$otherEligible->count()} other approver(s) available).",
        ];
    }

    /**
     * Find pending approval requests stalled past $staleHours and emit `approval.overdue`
     * into Automation Workflows at most once every 24 hours per request.
     */
    public function escalateOverdueApprovals(Business $business, int $staleHours = 24): int
    {
        if (! $this->entitlements->canUseApprovals($business)) {
            return 0;
        }

        $this->tenancy->ensureProvisioned($business);
        $cutoff = now()->subHours(max(1, $staleHours));
        $reEscalationCutoff = now()->subHours(24);

        /** @var Collection<int, ApprovalRequest> $candidates */
        $candidates = $this->tenancy->runForBusiness($business, function () use ($cutoff): Collection {
            if (! Schema::connection('tenant')->hasTable('approval_requests')) {
                return collect();
            }

            return ApprovalRequest::query()
                ->with('steps')
                ->where('status', 'pending')
                ->where(function ($q) use ($cutoff): void {
                    $q->where('reviewed_at', '<=', $cutoff)
                        ->orWhere(function ($q2) use ($cutoff): void {
                            $q2->whereNull('reviewed_at')->where('created_at', '<=', $cutoff);
                        });
                })
                ->limit(100)
                ->get();
        });

        if ($candidates->isEmpty()) {
            return 0;
        }

        $engine = app(WorkflowEngineService::class);
        $requesterIds = $candidates->pluck('requested_by')->filter()->unique()->values()->all();
        $requesters = $requesterIds !== []
            ? User::whereIn('id', $requesterIds)->get()->keyBy('id')
            : collect();

        $escalated = 0;

        foreach ($candidates as $approval) {
            $meta = is_array($approval->metadata) ? $approval->metadata : [];
            $lastEscalatedRaw = $meta['last_escalated_at'] ?? null;
            if (is_string($lastEscalatedRaw) && $lastEscalatedRaw !== '') {
                try {
                    if (\Illuminate\Support\Carbon::parse($lastEscalatedRaw)->gt($reEscalationCutoff)) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Proceed if timestamp could not be parsed cleanly.
                }
            }

            $activeStep = $approval->steps->firstWhere('step_order', (int) $approval->current_step_order);
            $stageStart = $approval->reviewed_at ?? $approval->created_at ?? now();
            $hoursPending = max(1, (int) $stageStart->diffInHours(now()));
            $requester = $approval->requested_by ? $requesters->get((int) $approval->requested_by) : null;
            $currency = strtoupper((string) ($business->currency ?: 'NGN'));
            $amountFormatted = \Modules\Shared\Services\Money::formatCurrency((int) ($approval->amount_kobo ?? 0), $currency);

            $engine->trigger($business, 'approval.overdue', [
                'entity_type' => 'ApprovalRequest',
                'entity_id' => $approval->id,
                'title' => $approval->title,
                'reference' => (string) ($meta['invoice_number'] ?? $meta['reference'] ?? "APR-{$approval->id}"),
                'amount_kobo' => (int) ($approval->amount_kobo ?? 0),
                'amount' => $amountFormatted,
                'currency' => $currency,
                'actor_name' => $requester?->name ?? 'Team Member',
                'stage_label' => $activeStep?->label ?? "Stage {$approval->current_step_order}",
                'hours_pending' => $hoursPending,
                'notify_user_id' => (int) $business->owner_id,
            ], $requester);

            $this->tenancy->runForBusiness($business, function () use ($approval, $meta): void {
                $meta['last_escalated_at'] = now()->toIso8601String();
                ApprovalRequest::whereKey($approval->id)->update([
                    'metadata' => json_encode($meta, JSON_THROW_ON_ERROR),
                ]);
            });

            $this->audit->log($business, $requester, 'approval.stage_overdue_escalated', null, [
                'approval_request_id' => $approval->id,
                'action_key' => $approval->action_key,
                'stage_label' => $activeStep?->label,
                'hours_pending' => $hoursPending,
            ]);

            $escalated++;
        }

        return $escalated;
    }
}
