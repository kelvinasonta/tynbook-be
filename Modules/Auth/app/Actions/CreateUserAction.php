<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Data\RegisterData;
use Modules\Invoicing\Services\ChaserService;
use Modules\Workspace\Services\RoleService;

use Illuminate\Support\Facades\DB;

use Modules\Auth\Models\User;
use Modules\Workspace\Models\Business;




class CreateUserAction
{
    public function execute(RegisterData $data): array
    {

        $chasers = new ChaserService();
        $roleService = new RoleService();

        return DB::transaction(function () use ($data, $chasers, $roleService) {
            $user = User::create([
                'first_name' => $data->first_name,
                'last_name' => $data->last_name,
                'email' => $data->email,
                'timezone' => $data->timezone,
                'password' => $data->password,
            ]);

            $business = Business::create([
                'owner_id' => $user->id,
                'name' => $data->business_name,
                'email' => $data->email,
                'phone' => $data->phone,
                'currency' => $data->currency,
            ]);

            $roleService->ensureDefaultRoles($business);
            $ownerRole = $roleService->resolveRole($business, 'owner');

            $business->users()->attach($user->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);
            $user->forceFill(['active_business_id' => $business->id])->save();
            $chasers->seedDefaultRules($business);

            return [$user->fresh(), $business->fresh()];
        });
    }
}
