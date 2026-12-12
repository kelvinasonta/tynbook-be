<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\ApprovalRequest;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DeleteExpenseAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Business $business, int $expenseId, User $actor, ?string $ipAddress = null): JsonResponse
    {
        $expense = Expense::whereKey($expenseId)->firstOrFail();

        abort_if(
            $expense->status === Expense::STATUS_DRAFT && (int) $expense->created_by !== (int) $actor->id,
            403,
            'This draft belongs to another team member.'
        );

        if (! in_array($expense->status, [Expense::STATUS_DRAFT, Expense::STATUS_REJECTED], true)) {
            return response()->json([
                'message' => 'Only draft or rejected expenses can be deleted.',
            ], 422);
        }

        $expenseNumber = $expense->expense_number;
        $attachmentPath = $expense->attachment_path;

        DB::connection('tenant')->transaction(function () use ($expense): void {
            ApprovalRequest::where('subject_type', 'expense')
                ->where('subject_id', $expense->id)
                ->delete();

            $expense->delete();
        });

        if ($attachmentPath) {
            $disk = (string) config('filesystems.private_disk', 's3');
            if (Storage::disk($disk)->exists($attachmentPath)) {
                Storage::disk($disk)->delete($attachmentPath);
            }
        }

        $this->audit->log($business, $actor, 'expense.deleted', null, [
            'expense_id' => $expenseId,
            'expense_number' => $expenseNumber,
        ], $ipAddress);

        return response()->json([
            'message' => 'Expense deleted.',
        ]);
    }
}
