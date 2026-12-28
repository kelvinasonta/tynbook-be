<?php

namespace Modules\Blog\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Blog\Services\BlogService;

class PublicBlogController extends Controller
{
    public function __construct(
        private readonly BlogService $blogService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $posts = $this->blogService->publishedPosts(
            (string) $request->query('category', ''),
            (string) $request->query('search', ''),
        );

        $categories = array_values(array_unique(array_filter(array_map(
            static fn (array $p): string => (string) ($p['category'] ?? ''),
            $this->blogService->publishedPosts(),
        ))));

        return response()->json([
            'posts' => $posts,
            'categories' => $categories,
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $post = $this->blogService->findPublishedBySlug($slug);
        abort_if($post === null, 404, 'Article not found.');

        $related = array_values(array_filter(
            $this->blogService->publishedPosts(),
            static fn (array $item): bool => ($item['slug'] ?? '') !== ($post['slug'] ?? ''),
        ));

        return response()->json([
            'post' => $post,
            'related' => array_slice($related, 0, 3),
        ]);
    }
}
