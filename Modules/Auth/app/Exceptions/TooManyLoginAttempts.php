<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class TooManyLoginAttempts extends DomainException
{
    public function __construct(
        int $retryAfter,
    ) {
        parent::__construct(
            message: "Too many login attempts. Please try again in {$retryAfter} seconds.",
            statusCode: 429,
            errorCode: 'TOO_MANY_ATTEMPTS',
            meta: ['retry_after' => $retryAfter],
        );
    }
}
