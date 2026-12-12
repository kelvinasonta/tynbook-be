<?php

namespace Modules\Shared\Exceptions;

class FeatureDisabledException extends DomainException
{
    public function __construct(
        string $message = 'This feature is temporarily disabled.',
    ) {
        parent::__construct(
            message: $message,
            statusCode: 503,
            errorCode: 'FEATURE_DISABLED',
        );
    }
}
