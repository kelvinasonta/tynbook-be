<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class AccountNotFoundException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Unable to locate an account for this email address.',
        int $statusCode = 422,
        string $errorCode = 'ACCOUNT_NOT_FOUND',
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
