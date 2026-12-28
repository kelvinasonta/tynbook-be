<?php

namespace Modules\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TwoFactorChallengeRequest extends FormRequest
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
            'two_factor_token' => ['required', 'string', 'min:16', 'max:128'],
            'code' => ['required', 'string', 'min:6', 'max:16'],
        ];
    }
}
