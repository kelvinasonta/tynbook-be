<?php

namespace Modules\Workspace\Services;

use Modules\Notifications\Services\InAppNotificationService;

use Modules\Shared\Services\AuditLogger;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalPolicy;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\ApprovalStep;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Auth\Models\User;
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

        $actorRole = strtolower((string) ($actor->roleInBusiness($business) ?? ''));
        $isOwner = $actorRole === 'owner' || (int) $business->owner_id === (int) $actor->id;
        if ($isOwner) {
            $actorRole = 'owner';
        }

        $result = $this->tenancy->runForBusiness($business, function () use (
            $approvalRequestId,
            $actor,
            $actorRole,
            $decision,
            $note
        ): array {
            return DB::connection('tenant')->transaction(function () use (
                $approvalRequestId,
                $actor,
                $actorRole,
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

                $requireMakerChecker = $policy ? (bool) $policy->require_maker_checker : true;
                if ($requireMakerChecker && (int) $actor->id === (int) $approval->requested_by) {
                    abort(403, 'Separation of duties: the requester cannot approve or reject their own request.');
                }

                /** @var ApprovalStep|null $currentStep */
                $currentStep = ApprovalStep::where('approval_request_id', $approval->id)
                    ->where('step_order', $approval->current_step_order)
                    ->lockForUpdate()
                    ->first();

                if ($currentStep) {
                    if ($currentStep->required_user_id && (int) $currentStep->required_user_id !== (int) $actor->id) {
                        abort(403, 'This stage is assigned to a specific designated approver.');
                    }

                    if (! empty($currentStep->required_role_slug)) {
                        $requiredRole = strtolower($currentStep->required_role_slug);
                        if ($actorRole !== $requiredRole) {
                            abort(403, "Stage {$currentStep->step_order} ({$currentStep->label}) requires the '{$requiredRole}' role.");
                        }
                    }

                    $currentStep->forceFill([
                        'status' => $decision,
                        'acted_by' => $actor->id,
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
                    ->get(['id', 'require_maker_checker'])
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

        $actorRole = strtolower((string) ($actor->roleInBusiness($business) ?? ''));
        if ((int) $business->owner_id === (int) $actor->id) {
            $actorRole = 'owner';
        }

        return $requests->map(function (ApprovalRequest $req) use ($users, $policies, $actor, $actorRole): array {
            $policy = $req->policy_id ? $policies->get($req->policy_id) : null;
            $requireMakerChecker = $policy ? (bool) $policy->require_maker_checker : true;
            $activeStep = $req->steps->firstWhere('step_order', (int) $req->current_step_order);

            $canAct = false;
            $blockReason = null;

            if ($req->status !== 'pending') {
                $blockReason = 'Already finalized.';
            } elseif ($requireMakerChecker && (int) $req->requested_by === (int) $actor->id) {
                $blockReason = 'Waiting on another team member (separation of duties).';
            } elseif ($activeStep) {
                if ($activeStep->required_user_id && (int) $activeStep->required_user_id !== (int) $actor->id) {
                    $assigned = $users->get((int) $activeStep->required_user_id);
                    $blockReason = 'Assigned to '.($assigned?->name ?? 'designated user').'.';
                } elseif (! empty($activeStep->required_role_slug) && strtolower($activeStep->required_role_slug) !== $actorRole) {
                    $blockReason = "Requires '{$activeStep->required_role_slug}' role for Stage {$activeStep->step_order}.";
                } else {
                    $canAct = true;
                }
            } else {
                $canAct = $actorRole === 'owner' || $actorRole === 'manager' || $actorRole === 'administrator';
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
            $stepRows[] = [
                'approval_request_id' => $approval->id,
                'step_order' => $order,
                'label' => trim((string) ($stage['label'] ?? "Stage {$order}")),
                'required_role_slug' => ! empty($stage['role_slug']) ? strtolower((string) $stage['role_slug']) : null,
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

        $targets = collect();
        if ($step->required_user_id) {
            $targets->push((int) $step->required_user_id);
        } elseif (! empty($step->required_role_slug)) {
            $roleSlug = strtolower($step->required_role_slug);
            $members = $business->users()
                ->wherePivot('status', 'active')
                ->wherePivot('role', $roleSlug)
                ->pluck('users.id');
            $targets = $targets->merge($members);
            if ($roleSlug === 'owner') {
                $targets->push((int) $business->owner_id);
            }
        } else {
            $targets->push((int) $business->owner_id);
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
}
