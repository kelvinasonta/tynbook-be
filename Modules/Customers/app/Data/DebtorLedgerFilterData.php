<?php

namespace Modules\Customers\Data;

final readonly class DebtorLedgerFilterData
{
    public function __construct(
        public string $search = '',
        public string $bucket = 'all',
        public string $sort = 'overdue_desc',
        public int $perPage = 15,
        public int $page = 1,
    ) {}
}
