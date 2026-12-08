<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class CreditLimitException extends DomainException
{
    /**
     * @param  array<string, mixed>  $creditCheck
     */
    public function __construct(
        string $message,
        int $statusCode = 422,
        string $errorCode = 'CREDIT_LIMIT_EXCEEDED',
        public readonly array $creditCheck = [],
        public readonly bool $canOverride = false,
        public readonly bool $requiresOwnerApproval = false
    ) {
        parent::__construct($message, $statusCode, $errorCode);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'credit_check' => $this->creditCheck,
            'can_override' => $this->canOverride,
            'requires_owner_approval' => $this->requiresOwnerApproval,
        ];
    }
}
