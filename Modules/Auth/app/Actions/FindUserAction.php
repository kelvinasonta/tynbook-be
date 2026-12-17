<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Models\User;

class FindUserAction
{
    public function byEmail(string $email): ?User
    {
        return User::where('email', strtolower(trim($email)))->first();
    }

    public function byId(int $id): ?User
    {
        return User::find($id);
    }
}
