<?php

namespace Modules\Finance\Actions;

use Illuminate\Support\Facades\Storage;
use Modules\Auth\Models\User;
use Modules\Finance\Models\Expense;
use Modules\Workspace\Models\Business;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseAttachmentAction
{
    public function download(Business $business, User $actor, Expense $expense): StreamedResponse
    {
        abort_if(
            $expense->status === Expense::STATUS_DRAFT && (int) $expense->created_by !== (int) $actor->id,
            403,
            'This draft belongs to another team member.'
        );

        $disk = (string) config('filesystems.private_disk', 's3');
        $expectedPrefix = "tenants/{$business->id}/expense-attachments/";

        abort_if(
            ! $expense->attachment_path
            || ! str_starts_with($expense->attachment_path, $expectedPrefix)
            || ! Storage::disk($disk)->exists($expense->attachment_path),
            404,
            'Attachment not found.'
        );

        $downloadName = str_replace(['"', "\r", "\n", '\\', '/'], '_', $expense->attachment_name ?: "{$expense->expense_number}.pdf");

        return Storage::disk($disk)->download(
            $expense->attachment_path,
            $downloadName,
            ['X-Content-Type-Options' => 'nosniff']
        );
    }

    public function delete(User $actor, Expense $expense): Expense
    {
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

        $disk = (string) config('filesystems.private_disk', 's3');
        if ($expense->attachment_path && Storage::disk($disk)->exists($expense->attachment_path)) {
            Storage::disk($disk)->delete($expense->attachment_path);
        }

        $expense->update([
            'attachment_path' => null,
            'attachment_name' => null,
        ]);

        return $expense->fresh();
    }
}
