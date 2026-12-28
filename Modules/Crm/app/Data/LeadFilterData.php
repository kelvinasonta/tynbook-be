<?php

namespace Modules\Crm\Data;

final readonly class LeadFilterData
{
    public function __construct(
        public ?string $stage = null,
        public ?string $source = null,
        public ?string $assignedTo = null,
        public bool $hasConverted = false,
        public bool $converted = false,
        public string $search = '',
        public int $perPage = 15,
    ) {}
}
