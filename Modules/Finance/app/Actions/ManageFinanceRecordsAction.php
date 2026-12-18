<?php

namespace Modules\Finance\Actions;

use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Finance\Data\ExpenseAttachmentData;
use Modules\Finance\Data\FinancePayloadData;
use Modules\Shared\Models\Tenant\Expense;
use Modules\Shared\Models\Tenant\RecurringBill;
use Modules\Workspace\Models\Business;

class ManageFinanceRecordsAction
{
    public function uploadExpenseAttachment(
        Business $business,
        User $actor,
        Expense $expense,
        ExpenseAttachmentData $data,
    ): Expense {
        abort_if(
            $expense->status === Expense::STATUS_DRAFT && (int) $expense->created_by !== (int) $actor->id,
            403,
            'This draft belongs to another team member.'
        );
        abort_if(
            in_array($expense->status, [Expense::STATUS_PAID, Expense::STATUS_REJECTED], true),
            422,
            'Cannot modify attachments on a paid or rejected record.'
        );

        $diskName = (string) config('filesystems.private_disk', 's3');
        $prefix = "tenants/{$business->id}/expense-attachments";
        $storagePath = Storage::disk($diskName)->putFile($prefix, $data->file);
        abort_if($storagePath === false, 500, 'Unable to store attachment.');

        if ($expense->attachment_path && str_starts_with($expense->attachment_path, $prefix.'/') && Storage::disk($diskName)->exists($expense->attachment_path)) {
            Storage::disk($diskName)->delete($expense->attachment_path);
        }

        $expense->update([
            'attachment_path' => $storagePath,
            'attachment_name' => mb_substr(basename($data->file->getClientOriginalName()), 0, 255),
        ]);

        return $expense->fresh();
    }

    public function createRecurringBill(User $actor, FinancePayloadData $data): RecurringBill
    {
        $validated = $data->attributes;

        return RecurringBill::create([
            ...$validated,
            'tax_kobo' => (int) ($validated['tax_kobo'] ?? 0),
            'wht_kobo' => (int) ($validated['wht_kobo'] ?? 0),
            'wht_rate_bps' => (int) ($validated['wht_rate_bps'] ?? 0),
            'is_active' => true,
            'created_by' => $actor->id,
        ]);
    }

    public function updateRecurringBill(RecurringBill $bill, FinancePayloadData $data): RecurringBill
    {
        $validated = $data->attributes;

        $bill->update([
            ...$validated,
            'tax_kobo' => array_key_exists('tax_kobo', $validated) ? (int) ($validated['tax_kobo'] ?? 0) : $bill->tax_kobo,
            'wht_kobo' => array_key_exists('wht_kobo', $validated) ? (int) ($validated['wht_kobo'] ?? 0) : $bill->wht_kobo,
            'wht_rate_bps' => array_key_exists('wht_rate_bps', $validated) ? (int) ($validated['wht_rate_bps'] ?? 0) : $bill->wht_rate_bps,
        ]);

        return $bill->fresh();
    }
}
