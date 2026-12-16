<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Models\User;

class UpdateAccountAction
{
    /**
     * @param  array{first_name?: ?string, last_name?: ?string, name?: ?string, timezone?: ?string}  $data
     */
    public function execute(User $user, array $data): User
    {
        $firstName = isset($data['first_name']) ? trim($data['first_name']) : $user->first_name;
        $lastName = isset($data['last_name']) ? trim($data['last_name']) : $user->last_name;
        $composed = trim(($firstName ?? '') . ' ' . ($lastName ?? ''));
        $name = isset($data['name']) && trim($data['name']) !== ''
            ? trim($data['name'])
            : ($composed !== '' ? $composed : $user->name);

        $user->update([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'name' => $name,
            'timezone' => $data['timezone'] ?? $user->timezone,
        ]);

        return $user->fresh();
    }
}
