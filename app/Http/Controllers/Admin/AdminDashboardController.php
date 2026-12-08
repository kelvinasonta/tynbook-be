<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\SupportTicket;
use Modules\Auth\Models\User;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class AdminDashboardController extends Controller
{
    public function analytics(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $companyAgg = Business::query()
            ->selectRaw(
                "COUNT(*) as total_companies, "
                ."SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_companies, "
                ."SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) as suspended_companies, "
                ."SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) as archived_companies"
            )
            ->first();

        $totalCompanies = (int) ($companyAgg->total_companies ?? 0);
        $activeCompanies = (int) ($companyAgg->active_companies ?? 0);
        $suspendedCompanies = (int) ($companyAgg->suspended_companies ?? 0);
        $archivedCompanies = (int) ($companyAgg->archived_companies ?? 0);

        $userAgg = User::query()
            ->selectRaw(
                'COUNT(*) as total_users, '
                .'SUM(CASE WHEN is_suspended THEN 1 ELSE 0 END) as suspended_users, '
                .'SUM(CASE WHEN is_super_admin THEN 1 ELSE 0 END) as super_admins_count'
            )
            ->first();

        $totalUsers = (int) ($userAgg->total_users ?? 0);
        $suspendedUsers = (int) ($userAgg->suspended_users ?? 0);
        $superAdminsCount = (int) ($userAgg->super_admins_count ?? 0);

        $activePaidByPlan = Business::query()
            ->where('status', 'active')
            ->whereNotIn('subscription_status', ['expired', 'inactive'])
            ->selectRaw('plan, COUNT(*) as total')
            ->groupBy('plan')
            ->pluck('total', 'plan');

        $starterCount = (int) ($activePaidByPlan['starter'] ?? 0);
        $growthCount = (int) ($activePaidByPlan['growth'] ?? 0);
        $businessCount = (int) ($activePaidByPlan['business'] ?? 0);

        $mrrNgn = ($starterCount * 0) + ($growthCount * 15000) + ($businessCount * 45000);
        $mrrKobo = $mrrNgn * 100;

        $subAgg = SubscriptionPayment::query()
            ->where('status', SubscriptionPayment::STATUS_CONFIRMED)
            ->selectRaw('COUNT(*) as confirmed_count, COALESCE(SUM(amount_kobo), 0) as confirmed_volume_kobo')
            ->first();

        $confirmedSubscriptionVolumeKobo = (int) ($subAgg->confirmed_volume_kobo ?? 0);
        $confirmedSubscriptionCount = (int) ($subAgg->confirmed_count ?? 0);

        $invoiceAgg = Invoice::query()
            ->where('document_type', Invoice::DOC_INVOICE)
            ->selectRaw(
                'COUNT(*) as total_invoices_count, '
                .'COALESCE(SUM(CASE WHEN status NOT IN (?, ?) THEN net_payable_kobo ELSE 0 END), 0) as invoice_gmv_kobo',
                [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID]
            )
            ->first();

        $invoiceGmvKobo = (int) ($invoiceAgg->invoice_gmv_kobo ?? 0);
        $totalInvoicesCount = (int) ($invoiceAgg->total_invoices_count ?? 0);

        $paymentAgg = Payment::query()
            ->where('status', Payment::STATUS_CONFIRMED)
            ->selectRaw('COUNT(*) as confirmed_count, COALESCE(SUM(amount_kobo), 0) as confirmed_kobo')
            ->first();

        $confirmedPaymentsKobo = (int) ($paymentAgg->confirmed_kobo ?? 0);
        $confirmedPaymentsCount = (int) ($paymentAgg->confirmed_count ?? 0);

        $ticketAgg = SupportTicket::query()
            ->selectRaw(
                "COUNT(*) as total_tickets, "
                ."SUM(CASE WHEN status IN ('open', 'in_progress') THEN 1 ELSE 0 END) as open_tickets"
            )
            ->first();

        $openSupportTickets = (int) ($ticketAgg->open_tickets ?? 0);
        $totalSupportTickets = (int) ($ticketAgg->total_tickets ?? 0);

        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        $recentCompanies = Business::query()
            ->with('owner:id,name,email')
            ->withCount('users')
            ->latest('id')
            ->limit(8)
            ->get();

        $recentSubscriptionPayments = SubscriptionPayment::query()
            ->with(['business:id,name,slug', 'user:id,name,email'])
            ->latest('id')
            ->limit(8)
            ->get();

        $recentPayments = Payment::query()
            ->with(['business:id,name,slug', 'invoice:id,invoice_number'])
            ->latest('id')
            ->limit(8)
            ->get();

        return response()->json([
            'metrics' => [
                'total_companies' => $totalCompanies,
                'active_companies' => $activeCompanies,
                'suspended_companies' => $suspendedCompanies,
                'archived_companies' => $archivedCompanies,
                'total_users' => $totalUsers,
                'suspended_users' => $suspendedUsers,
                'super_admins_count' => $superAdminsCount,
                'mrr_ngn' => $mrrNgn,
                'mrr_kobo' => $mrrKobo,
                'subscription_revenue_kobo' => $confirmedSubscriptionVolumeKobo,
                'subscription_payments_count' => $confirmedSubscriptionCount,
                'invoice_gmv_kobo' => $invoiceGmvKobo,
                'total_invoices_count' => $totalInvoicesCount,
                'confirmed_payments_kobo' => $confirmedPaymentsKobo,
                'confirmed_payments_count' => $confirmedPaymentsCount,
                'open_support_tickets' => $openSupportTickets,
                'total_support_tickets' => $totalSupportTickets,
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
            ],
            'plan_breakdown' => [
                'starter' => $starterCount,
                'growth' => $growthCount,
                'business' => $businessCount,
            ],
            'recent_companies' => $recentCompanies,
            'recent_subscription_payments' => $recentSubscriptionPayments,
            'recent_payments' => $recentPayments,
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $businessId = $request->query('business_id');
        $action = trim((string) $request->query('action', ''));
        $search = trim((string) $request->query('search', ''));
        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));

        $paginator = AuditLog::query()
            ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
            ->when($action !== '', function ($q) use ($action): void {
                $escapedAction = SecurityHelpers::escapeLike($action);
                $q->whereRaw("action LIKE ? ESCAPE '\\'", ["%{$escapedAction}%"]);
            })
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->whereRaw("action LIKE ? ESCAPE '\\'", ["%{$escaped}%"])
                        ->orWhereRaw("subject_type LIKE ? ESCAPE '\\'", ["%{$escaped}%"])
                        ->orWhereRaw("ip_address LIKE ? ESCAPE '\\'", ["%{$escaped}%"]);
                });
            })
            ->with(['business:id,name,slug', 'user:id,name,email'])
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'audit_logs' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function systemHealth(Request $request, TenantDatabaseManager $tenancy): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $dbConnected = true;
        $dbError = null;
        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $dbConnected = false;
            $dbError = $e->getMessage();
        }

        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobsCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $failedJobs = [];

        if (Schema::hasTable('failed_jobs')) {
            $failedJobs = DB::table('failed_jobs')
                ->orderByDesc('failed_at')
                ->limit(50)
                ->get()
                ->map(function (object $row): array {
                    $payload = json_decode((string) $row->payload, true);
                    $displayName = is_array($payload) ? ($payload['displayName'] ?? null) : null;

                    return [
                        'id' => $row->id,
                        'uuid' => $row->uuid,
                        'connection' => $row->connection,
                        'queue' => $row->queue,
                        'job_name' => $displayName,
                        'exception' => Str::limit((string) $row->exception, 1000),
                        'failed_at' => $row->failed_at,
                    ];
                })
                ->values()
                ->all();
        }

        $maintenanceSetting = Schema::hasTable('platform_settings')
            ? PlatformSetting::where('key', 'maintenance_mode')->first()
            : null;

        return response()->json([
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'environment' => app()->environment(),
            'database' => [
                'connection' => config('database.default'),
                'driver' => DB::connection()->getDriverName(),
                'connected' => $dbConnected,
                'error' => $dbError,
            ],
            'tenancy' => [
                'driver' => $tenancy->defaultDriver(),
            ],
            'broadcasting' => [
                'driver' => config('broadcasting.default'),
                'reverb_configured' => ! empty(config('broadcasting.connections.reverb.key')),
            ],
            'queue' => [
                'driver' => config('queue.default'),
                'pending_jobs' => $pendingJobs,
                'failed_jobs_count' => $failedJobsCount,
                'failed_jobs' => $failedJobs,
            ],
            'maintenance_mode' => [
                'enabled' => (bool) ($maintenanceSetting?->value['enabled'] ?? false),
                'message' => (string) ($maintenanceSetting?->value['message'] ?? 'CollectNG Business OS is undergoing scheduled maintenance. Please try again shortly.'),
            ],
        ]);
    }

    public function retryFailedJob(Request $request, string $id): JsonResponse
    {
        $this->assertSuperAdmin($request);

        abort_if(! Schema::hasTable('failed_jobs'), 404, 'Failed jobs table does not exist.');

        $job = DB::table('failed_jobs')
            ->where('uuid', $id)
            ->when(ctype_digit($id), fn ($q) => $q->orWhere('id', (int) $id))
            ->first();

        abort_if(! $job, 404, 'Failed job not found.');

        $exitCode = Artisan::call('queue:retry', [
            'id' => [$job->uuid ?: (string) $job->id],
        ]);

        return response()->json([
            'message' => 'Failed job queued for retry.',
            'job_id' => $job->uuid ?: $job->id,
            'exit_code' => $exitCode,
        ]);
    }

    public function flushFailedJobs(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $exitCode = Schema::hasTable('failed_jobs')
            ? Artisan::call('queue:flush')
            : 0;

        return response()->json([
            'message' => 'All failed jobs flushed.',
            'exit_code' => $exitCode,
        ]);
    }

    private function assertSuperAdmin(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_if(
            ! $user || ! $user->is_super_admin || $user->is_suspended,
            403,
            'Platform Super Admin privileges are required.'
        );

        return $user;
    }

    /**
     * @return array<string, int|null>
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
