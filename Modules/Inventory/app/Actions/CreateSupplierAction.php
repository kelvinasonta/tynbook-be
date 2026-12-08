<?php

namespace Modules\Inventory\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\Supplier;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class CreateSupplierAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): Supplier
    {
        $supplier = Supplier::create([
            'name' => trim($validated['name']),
            'contact_name' => $validated['contact_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'tin' => $validated['tin'] ?? null,
            'payment_terms_days' => $validated['payment_terms_days'] ?? 14,
            'notes' => $validated['notes'] ?? null,
        ]);

        $this->audit->log($business, $actor, 'inventory.supplier_created', $supplier, [
            'name' => $supplier->name,
        ], $ipAddress);

        return $supplier;
    }
}
