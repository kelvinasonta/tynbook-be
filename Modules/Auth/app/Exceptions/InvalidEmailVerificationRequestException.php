<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class InvalidEmailVerificationRequestException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Unable to verify this email address. Please check your code or sign in.',
        int $statusCode = 422,
        string $errorCode = 'INVALID_EMAIL_VERIFICATION_REQUEST',
        array $meta = [],
    ) {
        $meta = array_merge([
            'errors' => [
                'email' => [$message],
            ],
        ], $meta);

        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
