<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class EmailNotVerified extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'Please verify your email address before signing in.',
        array $meta = [],
    ) {
        parent::__construct(
            message: $message,
            statusCode: 403,
            errorCode: 'EMAIL_NOT_VERIFIED',
            meta: $meta,
        );
    }
}
