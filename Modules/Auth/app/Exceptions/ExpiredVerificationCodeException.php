<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class ExpiredVerificationCodeException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Verification code has expired. Please request a new one.',
        int $statusCode = 422,
        string $errorCode = 'EXPIRED_VERIFICATION_CODE',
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
