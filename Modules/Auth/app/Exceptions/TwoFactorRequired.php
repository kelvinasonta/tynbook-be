<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class TwoFactorRequired extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Two-factor authentication code is required.',
        int $statusCode = 403,
        string $errorCode = 'TWO_FACTOR_REQUIRED',
        array $meta = [],
    ) {
        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
