<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreMailboxAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public static function baseRules(bool $passwordsRequired = true): array
    {
        $passwordRule = $passwordsRequired ? ['required', 'string', 'max:500'] : ['nullable', 'string', 'max:500'];

        return [
            'label' => ['nullable', 'string', 'max:80'],
            'from_name' => ['required', 'string', 'max:120'],
            'from_address' => ['required', 'email', 'max:180'],
            'imap_host' => ['required', 'string', 'max:180'],
            'imap_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'imap_encryption' => ['required', 'in:ssl,tls,none'],
            'imap_username' => ['required', 'string', 'max:180'],
            'imap_password' => $passwordRule,
            'smtp_host' => ['required', 'string', 'max:180'],
            'smtp_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'smtp_encryption' => ['required', 'in:ssl,tls,none'],
            'smtp_username' => ['required', 'string', 'max:180'],
            'smtp_password' => $passwordRule,
            'is_default' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::baseRules(true);
    }
}
