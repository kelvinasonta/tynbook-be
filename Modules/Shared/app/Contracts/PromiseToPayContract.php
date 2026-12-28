<?php

namespace Modules\Shared\Contracts;

use Modules\Workspace\Models\Business;

interface PromiseToPayContract
{
    public function execute(
        Business $business,
        mixed $invoice,
        string $rawDate,
        ?string $note = null,
    ): mixed;
}
