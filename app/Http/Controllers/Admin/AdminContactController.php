<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\DeleteContactSubmissionAction;
use App\Actions\Admin\ReplyContactSubmissionAction;
use App\Actions\Admin\UpdateContactSubmissionAction;
use App\Data\Admin\ReplyContactSubmissionData;
use App\Data\Admin\UpdateContactSubmissionData;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplyContactSubmissionRequest;
use App\Http\Requests\Admin\UpdateContactSubmissionRequest;
use App\Models\ContactSubmission;
use App\Services\Admin\AdminContactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminContactController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly AdminContactService $contacts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $paginator = $this->contacts->paginate(
            trim((string) $request->query('status', '')),
            trim((string) $request->query('topic', '')),
            trim((string) $request->query('search', '')),
            $request->integer('per_page', 25),
        );

        return response()->json([
            'submissions' => $paginator->items(),
            'unread_count' => $this->contacts->unreadCount(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function show(Request $request, ContactSubmission $contactSubmission): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([
            'submission' => $this->contacts->showAndMarkRead($contactSubmission),
        ]);
    }

    public function update(
        UpdateContactSubmissionRequest $request,
        ContactSubmission $contactSubmission,
        UpdateContactSubmissionAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'submission' => $action->execute($admin, $contactSubmission, UpdateContactSubmissionData::fromRequest($request)),
        ]);
    }

    public function reply(
        ReplyContactSubmissionRequest $request,
        ContactSubmission $contactSubmission,
        ReplyContactSubmissionAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json(
            $action->execute($admin, $contactSubmission, ReplyContactSubmissionData::fromRequest($request)),
            202,
        );
    }

    public function destroy(
        Request $request,
        ContactSubmission $contactSubmission,
        DeleteContactSubmissionAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $action->execute($admin, $contactSubmission, $request->ip());

        return response()->json(['deleted' => true]);
    }
}
