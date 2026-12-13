<?php

namespace Modules\Auth\Actions;

use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Modules\Invoicing\Services\ChaserService;
use Modules\Workspace\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FindOrCreateSocialUserAction
{
    public function __construct(
        private readonly ChaserService $chasers,
        private readonly RoleService $roleService,
    ) {}

    /**
     * @return array{0: User, 1: Business|null, 2: bool}
     */
    public function execute(
        string $provider,
        string $providerId,
        string $email,
        string $name,
        ?string $avatarUrl,
    ): array {
        return DB::transaction(function () use ($provider, $providerId, $email, $name, $avatarUrl) {
            $user = User::where('oauth_provider', $provider)
                ->where('oauth_provider_id', $providerId)
                ->first();

            if ($user) {
                if ($user->is_suspended) {
                    return [$user, null, false];
                }

                $user->forceFill([
                    'avatar_url' => $avatarUrl ?: $user->avatar_url,
                    'last_login_at' => now(),
                ])->save();

                return [$user->fresh(), null, false];
            }

            $existingByEmail = User::whereRaw('LOWER(email) = ?', [$email])->first();
            if ($existingByEmail) {
                if ($existingByEmail->is_suspended) {
                    return [$existingByEmail, null, false];
                }

                if ($existingByEmail->email_verified_at === null) {
                    throw new \DomainException('An unverified account exists for this email. Please verify your email before linking social sign-in.');
                }

                $existingByEmail->forceFill([
                    'oauth_provider' => $existingByEmail->oauth_provider ?: $provider,
                    'oauth_provider_id' => $existingByEmail->oauth_provider_id ?: $providerId,
                    'avatar_url' => $avatarUrl ?: $existingByEmail->avatar_url,
                    'last_login_at' => now(),
                ])->save();

                $existingByEmail->tokens()->where('name', 'like', 'verify-email-token%')->delete();

                return [$existingByEmail->fresh(), null, false];
            }

            $user = User::create([
                'name' => $name,
                'email' => $email,
                'email_verified_at' => now(),
                'password' => null,
                'oauth_provider' => $provider,
                'oauth_provider_id' => $providerId,
                'avatar_url' => $avatarUrl,
            ]);
            $user->forceFill(['last_login_at' => now()])->save();

            $firstWord = Str::of($name)->explode(' ')->first() ?: 'My';
            $businessName = Str::limit("{$firstWord}'s Business", 250, '');

            $business = Business::create([
                'owner_id' => $user->id,
                'name' => $businessName,
                'email' => $email,
                'account_name' => $businessName,
                'default_vat_rate' => 7.50,
                'default_wht_rate' => 0.00,
                'invoice_prefix' => 'INV',
                'currency' => 'NGN',
            ]);

            $this->roleService->ensureDefaultRoles($business);
            $ownerRole = $this->roleService->resolveRole($business, 'owner');

            $business->users()->attach($user->id, [
                'role' => 'owner',
                'role_id' => $ownerRole?->id,
                'status' => 'active',
            ]);
            $user->forceFill(['active_business_id' => $business->id])->save();
            $this->chasers->seedDefaultRules($business);

            return [$user->fresh(), $business->fresh(), true];
        });
    }
}
