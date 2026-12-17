<?php

namespace Modules\Workspace\Services;

use Modules\Workspace\Actions\UpdateInvoicePreferencesAction;
use Modules\Workspace\Data\InvoicePreferencesData;
use Modules\Workspace\Models\Business;

class OrganizationService
{
    public function __construct(
        private readonly UpdateInvoicePreferencesAction $updateInvoicePreferences,
    ) {}

    public function updateInvoicePreferences(Business $organization, InvoicePreferencesData $data): Business
    {
        return $this->updateInvoicePreferences->execute($organization, $data->toArray());
    }
}
