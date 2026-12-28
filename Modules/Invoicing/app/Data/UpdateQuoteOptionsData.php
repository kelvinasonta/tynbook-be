<?php

namespace Modules\Invoicing\Data;

use Modules\Invoicing\Http\Requests\UpdateQuoteOptionsRequest;

readonly class UpdateQuoteOptionsData
{
    /**
     * @param  list<int>  $selectedItemIds
     */
    public function __construct(
        public array $selectedItemIds,
    ) {}

    public static function fromRequest(UpdateQuoteOptionsRequest $request): self
    {
        $ids = $request->validated('selected_item_ids', []);

        return new self(
            selectedItemIds: array_values(array_map('intval', is_array($ids) ? $ids : [])),
        );
    }
}
