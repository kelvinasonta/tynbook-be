<?php

namespace App\Services\Admin;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\Business;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Workspace\Models\SupportTicket;
use Modules\Auth\Models\User;
use Throwable;

class AdminDashboardService
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function analytics(): array
    {
        $companyAgg = Business::query()
            ->selectRaw(
                "COUNT(*) as total_companies, "
                ."SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_companies, "
                ."SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) as suspended_companies, "
                ."SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) as archived_companies"
            )
            ->first();

        $userAgg = User::query()
            ->selectRaw(
                'COUNT(*) as total_users, '
                .'SUM(CASE WHEN is_suspended THEN 1 ELSE 0 END) as suspended_users, '
                .'SUM(CASE WHEN is_super_admin THEN 1 ELSE 0 END) as super_admins_count'
            )
            ->first();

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

        $subAgg = SubscriptionPayment::query()
            ->where('status', SubscriptionPayment::STATUS_CONFIRMED)
            ->selectRaw('COUNT(*) as confirmed_count, COALESCE(SUM(amount_kobo), 0) as confirmed_volume_kobo')
            ->first();

        $invoiceAgg = Invoice::query()
            ->where('document_type', Invoice::DOC_INVOICE)
            ->selectRaw(
                'COUNT(*) as total_invoices_count, '
                .'COALESCE(SUM(CASE WHEN status NOT IN (?, ?) THEN net_payable_kobo ELSE 0 END), 0) as invoice_gmv_kobo',
                [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID]
            )
            ->first();

        $paymentAgg = Payment::query()
            ->where('status', Payment::STATUS_CONFIRMED)
            ->selectRaw('COUNT(*) as confirmed_count, COALESCE(SUM(amount_kobo), 0) as confirmed_kobo')
            ->first();

        $ticketAgg = SupportTicket::query()
            ->selectRaw(
                "COUNT(*) as total_tickets, "
                ."SUM(CASE WHEN status IN ('open', 'in_progress') THEN 1 ELSE 0 END) as open_tickets"
            )
            ->first();

        return [
            'metrics' => [
                'total_companies' => (int) ($companyAgg->total_companies ?? 0),
                'active_companies' => (int) ($companyAgg->active_companies ?? 0),
                'suspended_companies' => (int) ($companyAgg->suspended_companies ?? 0),
                'archived_companies' => (int) ($companyAgg->archived_companies ?? 0),
                'total_users' => (int) ($userAgg->total_users ?? 0),
                'suspended_users' => (int) ($userAgg->suspended_users ?? 0),
                'super_admins_count' => (int) ($userAgg->super_admins_count ?? 0),
                'mrr_ngn' => $mrrNgn,
                'mrr_kobo' => $mrrNgn * 100,
                'subscription_revenue_kobo' => (int) ($subAgg->confirmed_volume_kobo ?? 0),
                'subscription_payments_count' => (int) ($subAgg->confirmed_count ?? 0),
                'invoice_gmv_kobo' => (int) ($invoiceAgg->invoice_gmv_kobo ?? 0),
                'total_invoices_count' => (int) ($invoiceAgg->total_invoices_count ?? 0),
                'confirmed_payments_kobo' => (int) ($paymentAgg->confirmed_kobo ?? 0),
                'confirmed_payments_count' => (int) ($paymentAgg->confirmed_count ?? 0),
                'open_support_tickets' => (int) ($ticketAgg->open_tickets ?? 0),
                'total_support_tickets' => (int) ($ticketAgg->total_tickets ?? 0),
                'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
                'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            ],
            'plan_breakdown' => [
                'starter' => $starterCount,
                'growth' => $growthCount,
                'business' => $businessCount,
            ],
            'recent_companies' => Business::query()
                ->with('owner:id,name,email')
                ->withCount('users')
                ->latest('id')
                ->limit(8)
                ->get(),
            'recent_subscription_payments' => SubscriptionPayment::query()
                ->with(['business:id,name,slug', 'user:id,name,email'])
                ->latest('id')
                ->limit(8)
                ->get(),
            'recent_payments' => Payment::query()
                ->with(['business:id,name,slug', 'invoice:id,invoice_number'])
                ->latest('id')
                ->limit(8)
                ->get(),
        ];
    }

    public function paginateAuditLogs(?string $businessId, string $action, string $search, int $perPage): LengthAwarePaginator
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $likeClause = static fn (string $col): string => $isSqlite
            ? "{$col} LIKE ? ESCAPE '\\'"
            : "{$col} LIKE ?";

        return AuditLog::query()
            ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
            ->when($action !== '', function ($q) use ($action, $likeClause): void {
                $escapedAction = SecurityHelpers::escapeLike($action);
                $q->whereRaw($likeClause('action'), ["%{$escapedAction}%"]);
            })
            ->when($search !== '', function ($q) use ($search, $likeClause): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped, $likeClause): void {
                    $sub->whereRaw($likeClause('action'), ["%{$escaped}%"])
                        ->orWhereRaw($likeClause('subject_type'), ["%{$escaped}%"])
                        ->orWhereRaw($likeClause('ip_address'), ["%{$escaped}%"]);
                });
            })
            ->with(['business:id,name,slug', 'user:id,name,email'])
            ->latest('id')
            ->paginate(min(100, max(1, $perPage)));
    }

    /**
     * @return array<string, mixed>
     */
    public function systemHealth(): array
    {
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

                    return [
                        'id' => $row->id,
                        'uuid' => $row->uuid,
                        'connection' => $row->connection,
                        'queue' => $row->queue,
                        'job_name' => is_array($payload) ? ($payload['displayName'] ?? null) : null,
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

        return [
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
                'driver' => $this->tenancy->defaultDriver(),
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
                'message' => (string) ($maintenanceSetting?->value['message'] ?? PlatformBrand::name().' Business OS is undergoing scheduled maintenance. Please try again shortly.'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function retryFailedJob(string $id): array
    {
        abort_if(! Schema::hasTable('failed_jobs'), 404, 'Failed jobs table does not exist.');

        $job = DB::table('failed_jobs')
            ->where('uuid', $id)
            ->when(ctype_digit($id), fn ($q) => $q->orWhere('id', (int) $id))
            ->first();

        abort_if(! $job, 404, 'Failed job not found.');

        $exitCode = Artisan::call('queue:retry', [
            'id' => [$job->uuid ?: (string) $job->id],
        ]);

        return [
            'message' => 'Failed job queued for retry.',
            'job_id' => $job->uuid ?: $job->id,
            'exit_code' => $exitCode,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function flushFailedJobs(): array
    {
        $exitCode = Schema::hasTable('failed_jobs')
            ? Artisan::call('queue:flush')
            : 0;

        return [
            'message' => 'All failed jobs flushed.',
            'exit_code' => $exitCode,
        ];
    }
}
