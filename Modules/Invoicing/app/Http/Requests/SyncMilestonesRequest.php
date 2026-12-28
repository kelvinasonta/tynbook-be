<?php

namespace Modules\Invoicing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncMilestonesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'milestones' => ['required', 'array', 'max:12'],
            'milestones.*.title' => ['required', 'string', 'max:160'],
            'milestones.*.percentage' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'milestones.*.amount_kobo' => ['nullable', 'integer', 'min:1'],
            'milestones.*.due_date' => ['nullable', 'date'],
        ];
    }
}
