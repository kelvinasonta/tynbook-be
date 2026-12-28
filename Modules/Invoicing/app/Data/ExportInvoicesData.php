<?php

namespace Modules\Invoicing\Data;

use Modules\Invoicing\Http\Requests\ExportInvoicesRequest;

readonly class ExportInvoicesData
{
    public function __construct(
        public string $format = 'csv',
        public string $status = 'all',
        public ?string $search = null,
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        public string $sort = 'newest',
    ) {}

    public static function fromRequest(ExportInvoicesRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            format: (string) ($validated['format'] ?? 'csv'),
            status: (string) ($validated['status'] ?? 'all'),
            search: isset($validated['search']) ? (string) $validated['search'] : null,
            dateFrom: isset($validated['date_from']) ? (string) $validated['date_from'] : null,
            dateTo: isset($validated['date_to']) ? (string) $validated['date_to'] : null,
            sort: (string) ($validated['sort'] ?? 'newest'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'format' => $this->format,
            'status' => $this->status,
            'search' => $this->search,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'sort' => $this->sort,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
