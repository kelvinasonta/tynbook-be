<?php

namespace Modules\Customers\Services;

use Modules\Shared\Services\Money;
use Modules\Workspace\Services\RoleService;

use Modules\Auth\Exceptions\CreditLimitException;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;

class CreditLimitService
{
    public const MODE_WARN = 'warn';

    public const MODE_BLOCK = 'block';

    public const MODE_OWNER_APPROVAL = 'owner_approval';

    public const MODES = [
        self::MODE_WARN,
        self::MODE_BLOCK,
        self::MODE_OWNER_APPROVAL,
    ];

    public function __construct(private readonly RoleService $roles) {}

    public function effectiveMode(Business $business, Customer $customer): string
    {
        $custMode = $customer->credit_limit_mode;
        if (is_string($custMode) && in_array($custMode, self::MODES, true)) {
            return $custMode;
        }

        $orgMode = $business->credit_limit_mode ?? self::MODE_BLOCK;

        return in_array($orgMode, self::MODES, true) ? $orgMode : self::MODE_BLOCK;
    }

    public function outstandingExposureKobo(Customer $customer, ?int $excludeInvoiceId = null): int
    {
        $effectiveExpr = 'CASE WHEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0)) > 0 THEN (net_payable_kobo - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0) - COALESCE(credit_note_total_kobo, 0)) ELSE 0 END';

        return (int) Invoice::where('business_id', $customer->business_id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->when($excludeInvoiceId !== null, fn ($q) => $q->where('id', '!=', $excludeInvoiceId))
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$effectiveExpr}) > paid_kobo THEN ({$effectiveExpr}) - paid_kobo ELSE 0 END), 0) as exposure")
            ->value('exposure');
    }

    public function pendingApprovalExposureKobo(Customer $customer, ?int $excludeInvoiceId = null): int
    {
        return (int) Invoice::where('business_id', $customer->business_id)
            ->where('customer_id', $customer->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', Invoice::STATUS_DRAFT)
            ->where('credit_approval_status', Invoice::CREDIT_PENDING)
            ->when($excludeInvoiceId !== null, fn ($q) => $q->where('id', '!=', $excludeInvoiceId))
            ->sum('net_payable_kobo');
    }

    public function isOwner(Business $business, User $user): bool
    {
        return $business->owner_id === $user->id
            || $user->roleInBusiness($business) === 'owner';
    }

    public function canOverrideInMode(Business $business, User $user, string $mode): bool
    {
        $isOwner = $this->isOwner($business, $user);

        if ($mode === self::MODE_OWNER_APPROVAL) {
            return $isOwner;
        }

        return $isOwner || $this->roles->hasPermission($business, $user, 'customers.credit_override');
    }

    /**
     * @return array{
     *   credit_limit_kobo: int,
     *   has_limit: bool,
     *   effective_mode: string,
     *   outstanding_exposure_kobo: int,
     *   pending_approval_kobo: int,
     *   proposed_amount_kobo: int,
     *   projected_exposure_kobo: int,
     *   excess_kobo: int,
     *   available_credit_kobo: int|null,
     *   utilization_percent: float,
     *   exceeds_limit: bool
     * }
     */
    public function evaluate(
        Business $business,
        Customer $customer,
        int $proposedAmountKobo,
        ?int $excludeInvoiceId = null
    ): array {
        $limit = max(0, (int) $customer->credit_limit_kobo);
        $hasLimit = $limit > 0;
        $outstanding = $this->outstandingExposureKobo($customer, $excludeInvoiceId);
        $pendingApproval = $this->pendingApprovalExposureKobo($customer, $excludeInvoiceId);
        $proposed = max(0, $proposedAmountKobo);
        $projected = $outstanding + $proposed;
        $exceeds = $hasLimit && $projected > $limit;
        $excess = $exceeds ? ($projected - $limit) : 0;

        return [
            'credit_limit_kobo' => $limit,
            'has_limit' => $hasLimit,
            'effective_mode' => $this->effectiveMode($business, $customer),
            'outstanding_exposure_kobo' => $outstanding,
            'pending_approval_kobo' => $pendingApproval,
            'proposed_amount_kobo' => $proposed,
            'projected_exposure_kobo' => $projected,
            'excess_kobo' => $excess,
            'available_credit_kobo' => $hasLimit ? max(0, $limit - $outstanding) : null,
            'utilization_percent' => $hasLimit ? round(($projected / $limit) * 100, 1) : 0.0,
            'exceeds_limit' => $exceeds,
        ];
    }

    /**
     * Enforce credit-limit rules for a proposed formal credit invoice.
     * Caller should hold DB transaction locks on $business and $customer.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *   evaluation: array<string, mixed>,
     *   exceeded: bool,
     *   override_used: bool,
     *   hold_for_owner_approval: bool,
     *   warning_only: bool,
     *   reason: string|null
     * }
     */
    public function resolveDecision(
        Business $business,
        Customer $customer,
        int $proposedAmountKobo,
        ?User $actor,
        array $options = [],
        ?int $excludeInvoiceId = null
    ): array {
        $evaluation = $this->evaluate($business, $customer, $proposedAmountKobo, $excludeInvoiceId);

        if (! $evaluation['exceeds_limit']) {
            return [
                'evaluation' => $evaluation,
                'exceeded' => false,
                'override_used' => false,
                'hold_for_owner_approval' => false,
                'warning_only' => false,
                'reason' => null,
            ];
        }

        if ($actor === null) {
            return [
                'evaluation' => $evaluation,
                'exceeded' => true,
                'override_used' => false,
                'hold_for_owner_approval' => false,
                'warning_only' => true,
                'reason' => null,
            ];
        }

        $mode = $evaluation['effective_mode'];
        $canOverride = $this->canOverrideInMode($business, $actor, $mode);
        $wantsOverride = ! empty($options['credit_override']);
        $wantsOwnerApproval = ! empty($options['request_owner_approval']);
        $reason = trim((string) ($options['credit_override_reason'] ?? ''));

        if ($wantsOverride) {
            if (! $canOverride) {
                throw new CreditLimitException(
                    $mode === self::MODE_OWNER_APPROVAL
                        ? 'Owner approval is required to override this customer credit limit.'
                        : 'You do not have permission to override customer credit limits.',
                    403,
                    'CREDIT_OVERRIDE_FORBIDDEN',
                    $evaluation,
                    false,
                    $mode === self::MODE_OWNER_APPROVAL
                );
            }

            if ($reason === '') {
                throw new CreditLimitException(
                    'A reason is required when overriding a customer credit limit.',
                    422,
                    'CREDIT_OVERRIDE_REASON_REQUIRED',
                    $evaluation,
                    true,
                    false
                );
            }

            return [
                'evaluation' => $evaluation,
                'exceeded' => true,
                'override_used' => true,
                'hold_for_owner_approval' => false,
                'warning_only' => false,
                'reason' => $reason,
            ];
        }

        if ($wantsOwnerApproval) {
            if ($reason === '') {
                throw new CreditLimitException(
                    'Please enter a justification reason when requesting owner credit approval.',
                    422,
                    'CREDIT_APPROVAL_REASON_REQUIRED',
                    $evaluation,
                    $canOverride,
                    true
                );
            }

            return [
                'evaluation' => $evaluation,
                'exceeded' => true,
                'override_used' => false,
                'hold_for_owner_approval' => true,
                'warning_only' => false,
                'reason' => $reason,
            ];
        }

        if ($mode === self::MODE_WARN) {
            return [
                'evaluation' => $evaluation,
                'exceeded' => true,
                'override_used' => false,
                'hold_for_owner_approval' => false,
                'warning_only' => true,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        $projectedStr = Money::formatNaira($evaluation['projected_exposure_kobo']);
        $limitStr = Money::formatNaira($evaluation['credit_limit_kobo']);
        $excessStr = Money::formatNaira($evaluation['excess_kobo']);

        throw new CreditLimitException(
            "Credit limit exceeded: projected exposure ({$projectedStr}) exceeds limit ({$limitStr}) by {$excessStr}.",
            422,
            'CREDIT_LIMIT_EXCEEDED',
            $evaluation,
            $canOverride,
            $mode === self::MODE_OWNER_APPROVAL
        );
    }
}
