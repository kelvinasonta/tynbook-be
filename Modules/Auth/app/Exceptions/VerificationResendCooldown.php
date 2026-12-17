<?php

namespace Modules\Auth\Exceptions;

use Modules\Shared\Exceptions\DomainException;

class VerificationResendCooldown extends DomainException
{
    public function __construct(int $retryAfter)
    {
        $minutes = (int) ceil($retryAfter / 60);
        $unit = $minutes === 1 ? 'minute' : 'minutes';

        parent::__construct(
            message: "Please wait {$minutes} {$unit} before requesting another verification email.",
            statusCode: 429,
            errorCode: 'VERIFICATION_RESEND_COOLDOWN',
            meta: ['retry_after' => $retryAfter],
        );
    }
}
