<?php

namespace Modules\Crm\Data;

final readonly class ActivityFilterData
{
    public function __construct(
        public ?string $entityType = null,
        public ?string $entityId = null,
        public ?string $activityType = null,
        public bool $pendingOnly = false,
        public string $search = '',
        public int $perPage = 15,
    ) {}
}
