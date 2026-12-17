<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class InvalidVerificationCodeException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'The verification code or link is invalid.',
        int $statusCode = 422,
        string $errorCode = 'INVALID_VERIFICATION_CODE',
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
