<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class InvalidUserException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Invalid user.',
        int $statusCode = 402,
        string $errorCode = 'INVALID_USER',
        array $meta = [],
    ) {
        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
