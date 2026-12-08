<?php

namespace Modules\Shared\Models\Tenant;

use Modules\Shared\Models\Tenant\TenantModel;

use Illuminate\Database\Eloquent\SoftDeletes;

class CompanyDocument extends TenantModel
{
    use SoftDeletes;

    protected $table = 'company_documents';

    protected $fillable = [
        'title',
        'folder',
        'original_name',
        'mime_type',
        'size_bytes',
        'storage_path',
        'entity_type',
        'entity_id',
        'uploaded_by',
    ];

    protected $hidden = [
        'storage_path',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }
}
