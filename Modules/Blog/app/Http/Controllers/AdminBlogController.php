<?php

namespace Modules\Blog\Http\Controllers;

use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Blog\Actions\DeleteBlogPostAction;
use Modules\Blog\Actions\SeedStarterBlogPostsAction;
use Modules\Blog\Actions\UpsertBlogPostAction;
use Modules\Blog\Data\BlogPostData;
use Modules\Blog\Http\Requests\UpsertBlogPostRequest;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Services\BlogService;

class AdminBlogController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly BlogService $blogService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([
            'posts' => $this->blogService->adminList(
                (string) $request->query('search', ''),
                (string) $request->query('status', ''),
            ),
        ]);
    }

    public function store(UpsertBlogPostRequest $request, UpsertBlogPostAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'post' => $action->execute($admin, BlogPostData::fromRequest($request), null, $request->ip()),
        ], 201);
    }

    public function update(
        UpsertBlogPostRequest $request,
        BlogPost $blogPost,
        UpsertBlogPostAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'post' => $action->execute($admin, BlogPostData::fromRequest($request), $blogPost, $request->ip()),
        ]);
    }

    public function destroy(
        Request $request,
        BlogPost $blogPost,
        DeleteBlogPostAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $action->execute($admin, $blogPost, $request->ip());

        return response()->json(['deleted' => true]);
    }

    public function seedStarters(Request $request, SeedStarterBlogPostsAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);
        $res = $action->execute($admin, $request->ip());

        return response()->json([
            ...$res,
            'posts' => $this->blogService->adminList(),
        ]);
    }
}
