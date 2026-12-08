<?php

namespace Modules\Auth\Actions;

use Modules\Shared\Data\RequestContextData;

class LoginAttemptAction
{
    public function execute(
        string $email,
        bool $successful,
        RequestContextData $context = new RequestContextData(),
    ): void {}
}
