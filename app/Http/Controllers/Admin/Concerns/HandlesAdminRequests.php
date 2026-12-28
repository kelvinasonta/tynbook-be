<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Modules\Auth\Models\User;

trait HandlesAdminRequests
{
    protected function assertSuperAdmin(Request $request, string $message = 'Platform Super Admin privileges are required.'): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_if(
            ! $user || ! $user->is_super_admin || $user->is_suspended,
            403,
            $message,
        );

        return $user;
    }

    /**
     * @return array<string, int|null>
     */
    protected function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
