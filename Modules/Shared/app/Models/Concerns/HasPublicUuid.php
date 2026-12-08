<?php

namespace Modules\Shared\Models\Concerns;

use Illuminate\Support\Str;

trait HasPublicUuid
{
    public function toArray(): array
    {
        $data = parent::toArray();

        if (array_key_exists('id', $data)) {
            if (! empty($this->attributes['uuid'])) {
                $data['id'] = $this->attributes['uuid'];
            } else {
                unset($data['id']);
            }
        }

        unset($data['uuid']);

        return $data;
    }

    protected static function bootHasPublicUuid(): void
    {
        static::creating(function ($model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });

        static::replicating(function ($model): void {
            $model->uuid = (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $column = $field ?? $this->getRouteKeyName();
        $raw = (string) $value;

        if ($column === 'uuid' && ! (Str::isUuid($raw) || Str::isUlid($raw))) {
            return null;
        }

        return $this->where($column, $raw)->first();
    }
}
