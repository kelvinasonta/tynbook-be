<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class SameAsOldPasswordException extends DomainException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message = 'New password must be different from your current password.',
        int $statusCode = 422,
        string $errorCode = 'SAME_AS_OLD_PASSWORD',
        string $field = 'new_password',
        array $meta = [],
    ) {
        $meta = array_merge([
            'errors' => [
                $field => [$message],
            ],
        ], $meta);

        parent::__construct($message, $statusCode, $errorCode, $meta);
    }
}
