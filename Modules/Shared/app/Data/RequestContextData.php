<?php

namespace Modules\Shared\Data;

use Illuminate\Http\Request;

final readonly class RequestContextData
{
    public function __construct(
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $ua = $request->userAgent();

        return new self(
            ipAddress: $request->ip(),
            userAgent: $ua !== null ? mb_substr($ua, 0, 500) : null,
        );
    }

    public static function toArray(Request $request): array
    {
        return [
            'ipAddress' => $request->ip(),
            'userAgent' => $request->userAgent()
        ];
    }
}
