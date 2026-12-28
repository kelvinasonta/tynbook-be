<?php

namespace Modules\Shared\Contracts;

interface InventoryCostingContract
{
    public function getSettings(): mixed;

    public function getOrCreateBalance(mixed $item, int $warehouseId, ?int $binId = null): mixed;

    /**
     * @return array<string, mixed>
     */
    public function recordOutbound(
        mixed $item,
        int $warehouseId,
        float $qty,
        string $movementType,
        string $reasonCode,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?int $binId = null,
        ?int $lotId = null,
        bool $releaseCommitted = false,
        bool $allowNegative = false,
    ): array;
}
