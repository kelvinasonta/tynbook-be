<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class ExpiredPasswordResetTokenException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'This password reset link has expired. Please request a new one.',
        int $statusCode = 422,
        string $errorCode = 'EXPIRED_PASSWORD_RESET_TOKEN',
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
