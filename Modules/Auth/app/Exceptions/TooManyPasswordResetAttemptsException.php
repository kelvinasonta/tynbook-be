<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class TooManyPasswordResetAttemptsException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Too many invalid attempts. Please request a new password reset link.',
        int $statusCode = 429,
        string $errorCode = 'TOO_MANY_PASSWORD_RESET_ATTEMPTS',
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
