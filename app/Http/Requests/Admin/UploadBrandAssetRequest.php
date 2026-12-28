<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Shared\Services\PlatformBrand;

class UploadBrandAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $asset = $this->route('asset');
        if ($asset !== null && ! $this->filled('asset')) {
            $this->merge(['asset' => strtolower((string) $asset)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asset' => ['required', 'string', Rule::in(PlatformBrand::ASSET_KEYS)],
            'file' => [
                'required',
                'file',
                'max:2048',
                'mimes:png,jpg,jpeg,webp,ico,svg',
            ],
        ];
    }
}
