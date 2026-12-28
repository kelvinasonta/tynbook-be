<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\ReplySupportTicketAction;
use App\Actions\Admin\StoreAnnouncementAction;
use App\Actions\Admin\ToggleAnnouncementAction;
use App\Actions\Admin\ToggleMaintenanceModeAction;
use App\Actions\Admin\UpdatePlatformSettingsAction;
use App\Actions\Admin\UpdatePlatformUserAction;
use App\Actions\Admin\UpdateTicketStatusAction;
use App\Actions\Admin\UpsertCmsPageAction;
use App\Actions\Admin\UpsertGlobalTemplateAction;
use App\Actions\Admin\UpsertPlatformPlanAction;
use App\Data\Admin\ReplySupportTicketData;
use App\Data\Admin\StoreAnnouncementData;
use App\Data\Admin\ToggleMaintenanceData;
use App\Data\Admin\UpdatePlatformSettingsData;
use App\Data\Admin\UpdatePlatformUserData;
use App\Data\Admin\UpdateTicketStatusData;
use App\Data\Admin\UpsertCmsPageData;
use App\Data\Admin\UpsertGlobalTemplateData;
use App\Data\Admin\UpsertPlatformPlanData;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplySupportTicketRequest;
use App\Http\Requests\Admin\StoreAnnouncementRequest;
use App\Http\Requests\Admin\ToggleAnnouncementRequest;
use App\Http\Requests\Admin\ToggleMaintenanceRequest;
use App\Http\Requests\Admin\UpdatePlatformSettingsRequest;
use App\Http\Requests\Admin\UpdatePlatformUserRequest;
use App\Http\Requests\Admin\UpdateTicketStatusRequest;
use App\Http\Requests\Admin\UpsertCmsPageRequest;
use App\Http\Requests\Admin\UpsertGlobalTemplateRequest;
use App\Http\Requests\Admin\UpsertPlatformPlanRequest;
use App\Services\Admin\AdminPlatformService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Workspace\Models\CmsPage;
use Modules\Workspace\Models\PlatformAnnouncement;
use Modules\Workspace\Models\SupportTicket;

class AdminPlatformController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly AdminPlatformService $platform,
    ) {}

    public function listPlans(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json(['plans' => $this->platform->listPlans()]);
    }

    public function upsertPlan(
        UpsertPlatformPlanRequest $request,
        UpsertPlatformPlanAction $action,
        ?string $planKey = null,
    ): JsonResponse {
        $this->assertSuperAdmin($request);

        return response()->json([
            'plan' => $action->execute(UpsertPlatformPlanData::fromRequest($request)),
        ]);
    }

    public function listUsers(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $isSuperAdmin = $request->query('is_super_admin');
        $isSuspended = $request->query('is_suspended');

        $paginator = $this->platform->paginateUsers(
            trim((string) $request->query('search', '')),
            is_string($isSuperAdmin) ? $isSuperAdmin : null,
            is_string($isSuspended) ? $isSuspended : null,
            $request->integer('per_page', 25),
        );

        return response()->json([
            'users' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function updateUser(
        UpdatePlatformUserRequest $request,
        User $user,
        UpdatePlatformUserAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        try {
            $updated = $action->execute($admin, $user, UpdatePlatformUserData::fromRequest($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['user' => $updated]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $businessId = $request->query('business_id');

        return response()->json($this->platform->transactions(
            trim((string) $request->query('type', 'all')),
            trim((string) $request->query('status', '')),
            is_string($businessId) || is_int($businessId) ? (string) $businessId : null,
            trim((string) $request->query('search', '')),
            $request->integer('limit', 50),
        ));
    }

    public function listCmsPages(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json(['pages' => $this->platform->listCmsPages()]);
    }

    public function upsertCmsPage(
        UpsertCmsPageRequest $request,
        UpsertCmsPageAction $action,
        ?string $slug = null,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'page' => $action->execute($admin, UpsertCmsPageData::fromRequest($request)),
        ]);
    }

    public function deleteCmsPage(Request $request, CmsPage $page, UpsertCmsPageAction $action): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $action->delete($page);

        return response()->json(['deleted' => true]);
    }

    public function listAnnouncements(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json(['announcements' => $this->platform->listAnnouncements()]);
    }

    public function storeAnnouncement(
        StoreAnnouncementRequest $request,
        StoreAnnouncementAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'announcement' => $action->execute($admin, StoreAnnouncementData::fromRequest($request)),
        ], 201);
    }

    public function toggleAnnouncement(
        ToggleAnnouncementRequest $request,
        PlatformAnnouncement $announcement,
        ToggleAnnouncementAction $action,
    ): JsonResponse {
        $this->assertSuperAdmin($request);
        $validated = $request->validated();

        return response()->json([
            'announcement' => $action->execute(
                $announcement,
                array_key_exists('is_active', $validated),
                array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : null,
            ),
        ]);
    }

    public function deleteAnnouncement(
        Request $request,
        PlatformAnnouncement $announcement,
        ToggleAnnouncementAction $action,
    ): JsonResponse {
        $this->assertSuperAdmin($request);
        $action->delete($announcement);

        return response()->json(['deleted' => true]);
    }

    public function listTemplates(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json(['templates' => $this->platform->listTemplates()]);
    }

    public function upsertTemplate(
        UpsertGlobalTemplateRequest $request,
        UpsertGlobalTemplateAction $action,
        ?string $slug = null,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'template' => $action->execute($admin, UpsertGlobalTemplateData::fromRequest($request)),
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->platform->settingsPayload());
    }

    public function updateSettings(
        UpdatePlatformSettingsRequest $request,
        UpdatePlatformSettingsAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $action->execute($admin, UpdatePlatformSettingsData::fromRequest($request));

        return response()->json($this->platform->settingsPayload());
    }

    public function toggleMaintenance(
        ToggleMaintenanceRequest $request,
        ToggleMaintenanceModeAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $setting = $action->execute($admin, ToggleMaintenanceData::fromRequest($request));

        return response()->json([
            'maintenance_mode' => $setting->value,
            'setting' => $setting,
        ]);
    }

    public function listTickets(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $businessId = $request->query('business_id');
        $paginator = $this->platform->paginateTickets(
            trim((string) $request->query('status', '')),
            trim((string) $request->query('priority', '')),
            is_string($businessId) || is_int($businessId) ? (string) $businessId : null,
            trim((string) $request->query('search', '')),
            $request->integer('per_page', 25),
        );

        return response()->json([
            'tickets' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function showTicket(Request $request, SupportTicket $ticket): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json(['ticket' => $this->platform->loadTicketDetail($ticket)]);
    }

    public function replyTicket(
        ReplySupportTicketRequest $request,
        SupportTicket $ticket,
        ReplySupportTicketAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json(
            $action->execute($admin, $ticket, ReplySupportTicketData::fromRequest($request)),
            201,
        );
    }

    public function updateTicketStatus(
        UpdateTicketStatusRequest $request,
        SupportTicket $ticket,
        UpdateTicketStatusAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'ticket' => $action->execute($admin, $ticket, UpdateTicketStatusData::fromRequest($request)),
        ]);
    }
}
