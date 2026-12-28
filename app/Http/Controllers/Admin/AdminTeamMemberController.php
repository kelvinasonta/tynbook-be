<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\DeleteTeamMemberAction;
use App\Actions\Admin\UpsertTeamMemberAction;
use App\Data\Admin\TeamMemberData;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpsertTeamMemberRequest;
use App\Http\Requests\Admin\UploadTeamMemberPhotoRequest;
use App\Models\TeamMember;
use App\Services\PublicTeamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminTeamMemberController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly PublicTeamService $teamService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([
            'members' => $this->teamService->adminList(),
        ]);
    }

    public function store(UpsertTeamMemberRequest $request, UpsertTeamMemberAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);
        $member = $action->execute($admin, TeamMemberData::fromRequest($request), null, $request->ip());

        return response()->json([
            'member' => [
                ...$member->toArray(),
                'resolved_image_url' => $member->resolvedImageUrl(),
            ],
        ], 201);
    }

    public function update(
        UpsertTeamMemberRequest $request,
        TeamMember $teamMember,
        UpsertTeamMemberAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $member = $action->execute($admin, TeamMemberData::fromRequest($request), $teamMember, $request->ip());

        return response()->json([
            'member' => [
                ...$member->toArray(),
                'resolved_image_url' => $member->resolvedImageUrl(),
            ],
        ]);
    }

    public function uploadPhoto(UploadTeamMemberPhotoRequest $request, TeamMember $teamMember): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);
        $file = $request->file('file');
        $ext = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg'));
        $filename = Str::random(32).".{$ext}";
        $disk = Storage::disk((string) config('filesystems.public_disk', 's3'));

        if (filled($teamMember->image_path)) {
            $disk->delete((string) $teamMember->image_path);
        }

        $storedPath = $disk->putFileAs('team-photos', $file, $filename);
        $teamMember->update([
            'image_path' => $storedPath,
            'image_url' => "/api/public/team/photos/{$filename}",
            'updated_by' => $admin->id,
        ]);

        $this->teamService->forgetCache();

        return response()->json([
            'member' => [
                ...$teamMember->fresh()->toArray(),
                'resolved_image_url' => $teamMember->fresh()->resolvedImageUrl(),
            ],
        ]);
    }

    public function destroy(
        Request $request,
        TeamMember $teamMember,
        DeleteTeamMemberAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $action->execute($admin, $teamMember, $request->ip());

        return response()->json(['deleted' => true]);
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);
        $seeded = 0;

        foreach ($this->teamService->defaultFallbacks() as $item) {
            $existing = TeamMember::where('name', $item['name'])->first();
            if (! $existing) {
                TeamMember::create([
                    'name' => $item['name'],
                    'role' => $item['role'],
                    'bio' => $item['bio'],
                    'image_url' => $item['image_url'],
                    'sort_order' => $item['sort_order'],
                    'is_active' => true,
                    'updated_by' => $admin->id,
                ]);
                $seeded++;
            }
        }

        $this->teamService->forgetCache();

        return response()->json([
            'seeded_count' => $seeded,
            'members' => $this->teamService->adminList(),
        ]);
    }
}
