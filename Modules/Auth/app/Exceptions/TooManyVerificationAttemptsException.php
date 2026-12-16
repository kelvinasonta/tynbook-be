<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class TooManyVerificationAttemptsException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Too many invalid attempts. Please request a new verification code.',
        int $statusCode = 422,
        string $errorCode = 'TOO_MANY_VERIFICATION_ATTEMPTS',
        array $meta = [],
    ) {
        $meta = array_merge([
            'errors' => [
                'code' => [$message],
            ],
        ], $meta);

        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
