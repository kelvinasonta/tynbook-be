<?php

namespace Modules\Crm\Data;

final readonly class SalesOrderFilterData
{
    public function __construct(
        public ?string $status = null,
        public ?string $customerId = null,
        public string $search = '',
        public int $perPage = 15,
    ) {}
}
