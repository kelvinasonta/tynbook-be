<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class InvalidCredentials extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Invalid credentials.',
        int $statusCode = 401,
        string $errorCode = 'INVALID_CREDENTIALS',
        array $meta = [],
    ) {
        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
