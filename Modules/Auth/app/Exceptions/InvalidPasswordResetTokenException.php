<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class InvalidPasswordResetTokenException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'This password reset link is invalid or has already been used.',
        int $statusCode = 422,
        string $errorCode = 'INVALID_PASSWORD_RESET_TOKEN',
        array $meta = [],
    ) {
        $meta = array_merge([
            'errors' => [
                'token' => [$message],
            ],
        ], $meta);

        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
