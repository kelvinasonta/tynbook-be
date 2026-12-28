<?php

namespace Modules\Crm\Data;

final readonly class DealFilterData
{
    public function __construct(
        public ?string $stage = null,
        public ?string $customerId = null,
        public ?string $leadId = null,
        public ?string $ownerId = null,
        public string $search = '',
        public int $perPage = 15,
    ) {}
}
