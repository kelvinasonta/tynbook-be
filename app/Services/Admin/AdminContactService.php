<?php

namespace App\Services\Admin;

use App\Models\ContactSubmission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Shared\Support\SecurityHelpers;

class AdminContactService
{
    public function paginate(string $status, string $topic, string $search, int $perPage): LengthAwarePaginator
    {
        return ContactSubmission::query()
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($topic !== '' && $topic !== 'all', fn ($q) => $q->where('topic', $topic))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%")
                        ->orWhere('company_name', 'like', "%{$escaped}%")
                        ->orWhere('subject', 'like', "%{$escaped}%")
                        ->orWhere('uuid', 'like', "%{$escaped}%");
                });
            })
            ->with('replier:id,name,email')
            ->latest('id')
            ->paginate(min(100, max(1, $perPage)));
    }

    public function unreadCount(): int
    {
        return ContactSubmission::query()
            ->where('status', ContactSubmission::STATUS_NEW)
            ->count();
    }

    public function showAndMarkRead(ContactSubmission $submission): ContactSubmission
    {
        if ($submission->status === ContactSubmission::STATUS_NEW) {
            $submission->update(['status' => ContactSubmission::STATUS_READ]);
        }

        return $submission->fresh('replier:id,name,email');
    }
}
