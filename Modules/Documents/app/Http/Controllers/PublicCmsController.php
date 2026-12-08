<?php

namespace Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Documents\Services\PublicCmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicCmsController extends Controller
{
    public function __construct(
        private readonly PublicCmsService $cmsService,
    ) {}

    public function pages(Request $request): JsonResponse
    {
        return response()->json(
            $this->cmsService->pagesAndAnnouncements((string) $request->query('audience', ''))
        );
    }

    public function showPage(string $slug): JsonResponse
    {
        return response()->json([
            'page' => $this->cmsService->findPublishedPage($slug),
        ]);
    }
}
