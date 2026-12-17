<?php

namespace Modules\Customers\Data;

final readonly class ExportCustomersData
{
    /**
     * @param  list<string>|null  $columns
     */
    public function __construct(
        public string $format = 'csv',
        public string $segment = 'all',
        public ?int $limit = null,
        public string $sort = 'newest',
        public ?array $columns = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            format: ($data['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv',
            segment: (string) ($data['segment'] ?? 'all'),
            limit: isset($data['limit']) ? (int) $data['limit'] : null,
            sort: (string) ($data['sort'] ?? 'newest'),
            columns: isset($data['columns']) && is_array($data['columns']) ? array_values($data['columns']) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'format' => $this->format,
            'segment' => $this->segment,
            'limit' => $this->limit,
            'sort' => $this->sort,
            'columns' => $this->columns,
        ], static fn ($v) => $v !== null);
    }
}
