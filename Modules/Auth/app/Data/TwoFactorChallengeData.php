<?php

namespace Modules\Auth\Data;

use Modules\Auth\Http\Requests\TwoFactorChallengeRequest;
use Modules\Shared\Data\RequestContextData;

readonly class TwoFactorChallengeData
{
    public function __construct(
        public string $twoFactorToken,
        public string $code,
        public RequestContextData $context,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(TwoFactorChallengeRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            twoFactorToken: (string) $validated['two_factor_token'],
            code: (string) $validated['code'],
            context: RequestContextData::fromRequest($request),
            ipAddress: $request->ip(),
        );
    }
}
