<?php

namespace App\Services;

use App\Models\TeamMember;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class PublicTeamService
{
    public const CACHE_KEY = 'platform:public_team:v1';

    public function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function publicList(): array
    {
        if (! Schema::hasTable('team_members')) {
            return $this->defaultFallbacks();
        }

        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            $rows = TeamMember::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            if ($rows->isEmpty()) {
                return TeamMember::query()->exists() ? [] : $this->defaultFallbacks();
            }

            return $rows->map(static fn (TeamMember $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'role' => $member->role,
                'bio' => $member->bio,
                'image_url' => $member->resolvedImageUrl(),
                'sort_order' => $member->sort_order,
            ])->values()->all();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function adminList(): array
    {
        if (! Schema::hasTable('team_members')) {
            return [];
        }

        return TeamMember::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (TeamMember $member): array => [
                ...$member->toArray(),
                'resolved_image_url' => $member->resolvedImageUrl(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function defaultFallbacks(): array
    {
        return [
            [
                'id' => 0,
                'name' => 'Tunde Adeyemi',
                'role' => 'Founder & CEO',
                'bio' => 'Previously led fintech settlement & SME lending operations across Lagos and Abuja.',
                'image_url' => '/images/team-ceo.jpg',
                'sort_order' => 1,
            ],
            [
                'id' => 0,
                'name' => 'Amaka Okafor',
                'role' => 'Head of Product & Design',
                'bio' => 'Shapes intuitive invoicing, approval, and mobile-first workflows for busy finance teams.',
                'image_url' => '/images/team-product.jpg',
                'sort_order' => 2,
            ],
            [
                'id' => 0,
                'name' => 'Chidi Nwosu',
                'role' => 'Head of Engineering',
                'bio' => 'Architects kobo-exact ledger infrastructure, multi-tenant isolation, and real-time sync.',
                'image_url' => '/images/team-engineering.jpg',
                'sort_order' => 3,
            ],
            [
                'id' => 0,
                'name' => 'Zainab Bello',
                'role' => 'Head of Finance & Compliance',
                'bio' => 'Oversees VAT/WHT accuracy, CAMA retention standards, and statutory audit readiness.',
                'image_url' => '/images/team-finance.jpg',
                'sort_order' => 4,
            ],
        ];
    }
}
