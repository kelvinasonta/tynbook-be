<?php

namespace Modules\Workspace\Data;

final readonly class UpdateWorkspaceFocusData
{
    public function __construct(
        public string $focus_mode,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            focus_mode: (string) $data['focus_mode'],
        );
    }
}
