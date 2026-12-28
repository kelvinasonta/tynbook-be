<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\CreateCompanyAction;
use App\Actions\Admin\DeleteCompanyAction;
use App\Actions\Admin\TriggerCompanyBackupAction;
use App\Actions\Admin\TriggerCompanyMigrateAction;
use App\Actions\Admin\UpdateCompanyStatusAction;
use App\Actions\Admin\UpdateCompanySubscriptionAction;
use App\Data\Admin\StoreCompanyData;
use App\Data\Admin\UpdateCompanySubscriptionData;
use App\Http\Controllers\Admin\Concerns\HandlesAdminRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCompanyRequest;
use App\Http\Requests\Admin\TriggerCompanyBackupRequest;
use App\Http\Requests\Admin\UpdateCompanyStatusRequest;
use App\Http\Requests\Admin\UpdateCompanySubscriptionRequest;
use App\Services\Admin\AdminCompanyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Workspace\Models\Business;

class AdminCompanyController extends Controller
{
    use HandlesAdminRequests;

    public function __construct(
        private readonly AdminCompanyService $companies,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $paginator = $this->companies->paginateCompanies(
            trim((string) $request->query('search', '')),
            trim((string) $request->query('status', '')),
            trim((string) $request->query('plan', '')),
            trim((string) $request->query('industry', '')),
            $request->integer('per_page', 20),
        );

        return response()->json([
            'companies' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function store(StoreCompanyRequest $request, CreateCompanyAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        return response()->json(
            $action->execute($admin, StoreCompanyData::fromRequest($request)),
            201,
        );
    }

    public function show(Request $request, Business $business): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json($this->companies->showDetail($business));
    }

    public function updateStatus(
        UpdateCompanyStatusRequest $request,
        Business $business,
        UpdateCompanyStatusAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);
        $validated = $request->validated();

        return response()->json([
            'company' => $action->execute(
                $admin,
                $business,
                (string) $validated['status'],
                $validated['reason'] ?? null,
                $request->ip(),
            ),
        ]);
    }

    public function destroy(Request $request, Business $business, DeleteCompanyAction $action): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        return response()->json($action->execute(
            $admin,
            $business,
            $request->boolean('force') || $request->boolean('permanent'),
            $request->ip(),
        ));
    }

    public function updateSubscriptionAndModules(
        UpdateCompanySubscriptionRequest $request,
        Business $business,
        UpdateCompanySubscriptionAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json(
            $action->execute($admin, $business, UpdateCompanySubscriptionData::fromRequest($request))
        );
    }

    public function triggerBackup(
        TriggerCompanyBackupRequest $request,
        Business $business,
        TriggerCompanyBackupAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json([
            'backup' => $action->execute(
                $admin,
                $business,
                $request->validated('notes'),
                $request->ip(),
            ),
        ], 201);
    }

    public function triggerMigrate(
        Request $request,
        Business $business,
        TriggerCompanyMigrateAction $action,
    ): JsonResponse {
        $admin = $this->assertSuperAdmin($request);

        return response()->json($action->execute($admin, $business, $request->ip()));
    }
}
