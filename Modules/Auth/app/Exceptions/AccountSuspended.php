<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class AccountSuspended extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Account Suspended.',
        int $statusCode = 401,
        string $errorCode = 'ACCOUNT_SUSPENDED',
        array $meta = [],
    ) {
        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
