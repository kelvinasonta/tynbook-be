<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminMailboxService;
use Illuminate\Foundation\Http\FormRequest;

class UpsertMailboxSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(AdminMailboxService $mailbox): array
    {
        $existing = $mailbox->resolveAccount(
            is_string($this->input('account_id')) ? $this->input('account_id') : null
        );
        $hasExisting = $existing !== null && ! empty($existing['id']);

        return StoreMailboxAccountRequest::baseRules(! $hasExisting);
    }
}
