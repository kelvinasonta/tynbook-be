<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\DeleteSeoPageAction;
use App\Actions\Admin\SeedDefaultSeoPagesAction;
use App\Actions\Admin\UpsertSeoPageAction;
use App\Data\Admin\SeoPageData;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SeedDefaultSeoPagesRequest;
use App\Http\Requests\Admin\UpsertSeoPageRequest;
use App\Models\SeoPage;
use App\Services\Seo\SeoMetaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminSeoController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly SeoMetaService $seoMeta,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->seoMeta->adminOverview());
    }

    public function store(UpsertSeoPageRequest $request, UpsertSeoPageAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'page' => $action->execute($admin, SeoPageData::fromRequest($request)),
        ], 201);
    }

    public function update(UpsertSeoPageRequest $request, SeoPage $seoPage, UpsertSeoPageAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'page' => $action->execute($admin, SeoPageData::fromRequest($request), $seoPage),
        ]);
    }

    public function destroy(Request $request, SeoPage $seoPage, DeleteSeoPageAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);
        $action->execute($admin, $seoPage, $request->ip());

        return response()->json(['deleted' => true]);
    }

    public function seedDefaults(SeedDefaultSeoPagesRequest $request, SeedDefaultSeoPagesAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);
        $result = $action->execute($admin, (bool) $request->validated('overwrite', false), $request->ip());

        return response()->json([
            ...$result,
            ...$this->seoMeta->adminOverview(),
        ]);
    }
}
