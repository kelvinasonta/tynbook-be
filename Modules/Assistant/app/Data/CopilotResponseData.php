<?php

namespace Modules\Assistant\Data;

readonly class CopilotResponseData
{
    /**
     * @param  list<array{id: string, title: string}>  $buttons
     * @param  list<array{id: string, title: string, description?: ?string}>  $listItems
     * @param  array<string, mixed>  $structuredPayload
     */
    public function __construct(
        public string $sessionUuid,
        public string $state,
        public string $text,
        public ?string $header = null,
        public ?string $footer = null,
        public array $buttons = [],
        public ?string $listTitle = null,
        public array $listItems = [],
        public array $structuredPayload = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_uuid' => $this->sessionUuid,
            'state' => $this->state,
            'text' => $this->text,
            'header' => $this->header,
            'footer' => $this->footer,
            'buttons' => $this->buttons,
            'list_title' => $this->listTitle,
            'list_items' => $this->listItems,
            'structured_payload' => $this->structuredPayload,
        ];
    }
}
