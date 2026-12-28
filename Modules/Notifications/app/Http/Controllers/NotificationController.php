<?php

namespace Modules\Notifications\Http\Controllers;

use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Notifications\Services\NotificationInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly NotificationInboxService $inboxService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        return response()->json(
            $this->inboxService->listForUser($business, $request->user()->id)
        );
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        return response()->json([
            'notification' => $this->inboxService->markRead($id, $request->user()->id),
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->roleInBusiness($request, $business);

        return response()->json([
            'marked_count' => $this->inboxService->markAllRead($request->user()->id),
        ]);
    }

    public function testPulse(Request $request, InAppNotificationService $service): JsonResponse
    {
        abort_unless(app()->environment('local', 'testing'), 404);

        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['dashboard.view', 'settings.manage']);

        $notification = $service->notify(
            $business,
            'system.ping',
            'Real-Time Reverb Connected',
            'Live workspace notifications and dashboard updates are active.',
            $request->user()->id,
            $request->user()->id,
            'success',
            '/'
        );

        return response()->json(['notification' => $notification]);
    }
}
