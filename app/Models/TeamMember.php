<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TeamMember extends Model
{
    protected $fillable = [
        'name',
        'role',
        'bio',
        'image_url',
        'image_path',
        'sort_order',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function resolvedImageUrl(): string
    {
        if (filled($this->image_path)) {
            $filename = basename((string) $this->image_path);

            return "/api/public/team/photos/{$filename}";
        }

        return filled($this->image_url) ? (string) $this->image_url : '/images/team-ceo.jpg';
    }
}
