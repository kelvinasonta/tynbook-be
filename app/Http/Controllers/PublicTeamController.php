<?php

namespace App\Http\Controllers;

use App\Services\PublicTeamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicTeamController extends Controller
{
    public function __construct(
        private readonly PublicTeamService $teamService,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'members' => $this->teamService->publicList(),
        ]);
    }

    public function photo(string $filename): StreamedResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/', $filename) === 1, 404);

        $path = "team-photos/{$filename}";
        $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
