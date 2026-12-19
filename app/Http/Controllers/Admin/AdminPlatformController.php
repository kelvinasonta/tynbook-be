<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Modules\Workspace\Models\CmsPage;
use Modules\Notifications\Models\GlobalNotificationTemplate;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\PlatformAnnouncement;
use Modules\Subscription\Models\PlatformPlan;
use Modules\Workspace\Models\PlatformSetting;
use Modules\Subscription\Models\SubscriptionPayment;
use Modules\Workspace\Models\SupportTicket;
use Modules\Workspace\Models\SupportTicketReply;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPlatformController extends Controller
{
    // -------------------------------------------------------------------------
    // Subscription Plans
    // -------------------------------------------------------------------------

    public function listPlans(Request $request, EntitlementService $entitlements): JsonResponse
    {
        $this->assertSuperAdmin($request);

        if (! PlatformPlan::query()->exists()) {
            foreach ($entitlements->plans() as $planKey => $def) {
                PlatformPlan::firstOrCreate(
                    ['plan_key' => (string) $planKey],
                    [
                        'name' => (string) ($def['name'] ?? ucfirst((string) $planKey)),
                        'price_kobo' => (int) ($def['price_kobo'] ?? 0),
                        'monthly_invoices_limit' => $def['monthly_invoices_limit'] ?? null,
                        'team_members_limit' => $def['team_members_limit'] ?? null,
                        'modules' => array_keys(config('modules.modules', [])),
                        'features' => $def['features'] ?? [],
                        'is_active' => true,
                    ]
                );
            }
        }

        return response()->json([
            'plans' => PlatformPlan::orderBy('price_kobo')->get(),
        ]);
    }

    public function upsertPlan(Request $request, ?string $planKey = null): JsonResponse
    {
        $this->assertSuperAdmin($request);

        if ($planKey !== null && ! $request->filled('plan_key')) {
            $request->merge(['plan_key' => $planKey]);
        }

        $validated = $request->validate([
            'plan_key' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:80'],
            'price_kobo' => ['required', 'integer', 'min:0'],
            'monthly_invoices_limit' => ['nullable', 'integer', 'min:1'],
            'team_members_limit' => ['nullable', 'integer', 'min:1'],
            'modules' => ['nullable', 'array'],
            'modules.*' => ['string', 'max:40'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $plan = PlatformPlan::updateOrCreate(
            ['plan_key' => $validated['plan_key']],
            [
                'name' => $validated['name'],
                'price_kobo' => $validated['price_kobo'],
                'monthly_invoices_limit' => $validated['monthly_invoices_limit'] ?? null,
                'team_members_limit' => $validated['team_members_limit'] ?? null,
                'modules' => $validated['modules'] ?? null,
                'features' => $validated['features'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]
        );

        return response()->json(['plan' => $plan]);
    }

    // -------------------------------------------------------------------------
    // Platform Users
    // -------------------------------------------------------------------------

    public function listUsers(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $search = trim((string) $request->query('search', ''));
        $isSuperAdmin = $request->query('is_super_admin');
        $isSuspended = $request->query('is_suspended');
        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));

        $paginator = User::query()
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%");
                });
            })
            ->when($isSuperAdmin !== null && $isSuperAdmin !== '', fn ($q) => $q->where('is_super_admin', filter_var($isSuperAdmin, FILTER_VALIDATE_BOOLEAN)))
            ->when($isSuspended !== null && $isSuspended !== '', fn ($q) => $q->where('is_suspended', filter_var($isSuspended, FILTER_VALIDATE_BOOLEAN)))
            ->withCount(['businesses', 'ownedBusinesses'])
            ->with('businesses:id,name,slug,status')
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'users' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'is_suspended' => ['sometimes', 'boolean'],
            'is_super_admin' => ['sometimes', 'boolean'],
        ]);

        if ($admin->id === $user->id) {
            if (array_key_exists('is_super_admin', $validated) && ! $validated['is_super_admin']) {
                return response()->json([
                    'message' => 'You cannot remove your own Super Admin privileges.',
                ], 422);
            }
            if (array_key_exists('is_suspended', $validated) && $validated['is_suspended']) {
                return response()->json([
                    'message' => 'You cannot suspend your own account.',
                ], 422);
            }
        }

        $updates = [];
        if (array_key_exists('name', $validated)) {
            $updates['name'] = $validated['name'];
        }
        if (array_key_exists('is_suspended', $validated)) {
            $updates['is_suspended'] = (bool) $validated['is_suspended'];
        }
        if (array_key_exists('is_super_admin', $validated)) {
            $updates['is_super_admin'] = (bool) $validated['is_super_admin'];
        }

        $wasSuspended = (bool) $user->is_suspended;

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }

        if (
            array_key_exists('is_suspended', $updates)
            && $updates['is_suspended'] !== $wasSuspended
        ) {
            \Modules\Auth\Events\AccountStatusChangedEvent::dispatch($user->fresh(), (bool) $updates['is_suspended']);
        }

        return response()->json([
            'user' => $user->fresh()->loadCount(['businesses', 'ownedBusinesses']),
        ]);
    }

    // -------------------------------------------------------------------------
    // Unified Transactions
    // -------------------------------------------------------------------------

    public function transactions(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $type = trim((string) $request->query('type', 'all'));
        $status = trim((string) $request->query('status', ''));
        $businessId = $request->query('business_id');
        $search = trim((string) $request->query('search', ''));
        $limit = min(100, max(1, (int) $request->integer('limit', 50)));

        $subscriptionPayments = collect();
        if ($type === 'all' || $type === 'subscription') {
            $subscriptionPayments = SubscriptionPayment::query()
                ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
                ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
                ->when($search !== '', function ($q) use ($search): void {
                    $escaped = SecurityHelpers::escapeLike($search);
                    $q->where('reference', 'like', "%{$escaped}%");
                })
                ->with(['business:id,name,slug', 'user:id,name,email'])
                ->latest('id')
                ->limit($limit)
                ->get();
        }

        $invoicePayments = collect();
        if ($type === 'all' || $type === 'invoice_payment') {
            $invoicePayments = Payment::query()
                ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
                ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
                ->when($search !== '', function ($q) use ($search): void {
                    $escaped = SecurityHelpers::escapeLike($search);
                    $q->where(function ($sub) use ($escaped): void {
                        $sub->where('reference', 'like', "%{$escaped}%")
                            ->orWhere('payer_name', 'like', "%{$escaped}%");
                    });
                })
                ->with(['business:id,name,slug', 'invoice:id,invoice_number', 'customer:id,name,company_name'])
                ->latest('id')
                ->limit($limit)
                ->get();
        }

        $unified = collect()
            ->concat($subscriptionPayments->map(fn (SubscriptionPayment $sp): array => [
                'type' => 'subscription',
                'id' => $sp->id,
                'business_id' => $sp->business_id,
                'business' => $sp->business,
                'reference' => $sp->reference,
                'amount_kobo' => $sp->amount_kobo,
                'status' => $sp->status,
                'channel' => $sp->provider,
                'description' => "Plan: {$sp->plan} ({$sp->billing_period})",
                'timestamp' => ($sp->paid_at ?? $sp->created_at)?->toIso8601String(),
                'raw' => $sp,
            ]))
            ->concat($invoicePayments->map(fn (Payment $p): array => [
                'type' => 'invoice_payment',
                'id' => $p->id,
                'business_id' => $p->business_id,
                'business' => $p->business,
                'reference' => $p->reference,
                'amount_kobo' => $p->amount_kobo,
                'status' => $p->status,
                'channel' => $p->method,
                'description' => $p->invoice ? "Invoice {$p->invoice->invoice_number}" : 'Invoice payment',
                'timestamp' => ($p->paid_at ?? $p->created_at)?->toIso8601String(),
                'raw' => $p,
            ]))
            ->sortByDesc('timestamp')
            ->take($limit)
            ->values();

        $subAgg = SubscriptionPayment::query()
            ->selectRaw(
                'COUNT(*) as total_count, COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as confirmed_kobo',
                [SubscriptionPayment::STATUS_CONFIRMED]
            )
            ->first();

        $payAgg = Payment::query()
            ->selectRaw(
                'COUNT(*) as total_count, COALESCE(SUM(CASE WHEN status = ? THEN amount_kobo ELSE 0 END), 0) as confirmed_kobo',
                [Payment::STATUS_CONFIRMED]
            )
            ->first();

        $subConfirmedKobo = (int) ($subAgg->confirmed_kobo ?? 0);
        $invConfirmedKobo = (int) ($payAgg->confirmed_kobo ?? 0);

        return response()->json([
            'summary' => [
                'subscription_confirmed_kobo' => $subConfirmedKobo,
                'invoice_payments_confirmed_kobo' => $invConfirmedKobo,
                'total_confirmed_volume_kobo' => $subConfirmedKobo + $invConfirmedKobo,
                'subscription_payments_count' => (int) ($subAgg->total_count ?? 0),
                'invoice_payments_count' => (int) ($payAgg->total_count ?? 0),
            ],
            'subscription_payments' => $subscriptionPayments->values(),
            'invoice_payments' => $invoicePayments->values(),
            'unified_transactions' => $unified,
        ]);
    }

    // -------------------------------------------------------------------------
    // CMS Pages
    // -------------------------------------------------------------------------

    public function listCmsPages(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([
            'pages' => CmsPage::orderBy('id')->limit(500)->get(),
        ]);
    }

    public function upsertCmsPage(Request $request, ?string $slug = null): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        if ($slug !== null && ! $request->filled('slug')) {
            $request->merge(['slug' => $slug]);
        }

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/'],
            'title' => ['required', 'string', 'max:160'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'metadata' => ['nullable', 'array'],
            'is_published' => ['nullable', 'boolean'],
        ]);

        $page = CmsPage::updateOrCreate(
            ['slug' => $validated['slug']],
            [
                'title' => $validated['title'],
                'subtitle' => $validated['subtitle'] ?? null,
                'content' => $validated['content'],
                'metadata' => $validated['metadata'] ?? null,
                'is_published' => $validated['is_published'] ?? true,
                'updated_by' => $admin->id,
            ]
        );

        return response()->json(['page' => $page]);
    }

    public function deleteCmsPage(Request $request, CmsPage $page): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $page->delete();

        return response()->json(['deleted' => true]);
    }

    // -------------------------------------------------------------------------
    // Platform Announcements
    // -------------------------------------------------------------------------

    public function listAnnouncements(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([
            'announcements' => PlatformAnnouncement::latest('id')->limit(500)->get(),
        ]);
    }

    public function storeAnnouncement(Request $request): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:5000'],
            'audience' => ['nullable', 'string', 'max:32'],
            'severity' => ['nullable', 'in:info,warning,critical'],
            'is_active' => ['nullable', 'boolean'],
            'published_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $announcement = PlatformAnnouncement::create([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'audience' => $validated['audience'] ?? 'all',
            'severity' => $validated['severity'] ?? 'info',
            'is_active' => $validated['is_active'] ?? true,
            'published_at' => $validated['published_at'] ?? now(),
            'expires_at' => $validated['expires_at'] ?? null,
            'created_by' => $admin->id,
        ]);

        return response()->json(['announcement' => $announcement], 201);
    }

    public function toggleAnnouncement(Request $request, PlatformAnnouncement $announcement): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
        ]);

        $next = array_key_exists('is_active', $validated)
            ? (bool) $validated['is_active']
            : ! $announcement->is_active;

        $announcement->update(['is_active' => $next]);

        return response()->json(['announcement' => $announcement->fresh()]);
    }

    public function deleteAnnouncement(Request $request, PlatformAnnouncement $announcement): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $announcement->delete();

        return response()->json(['deleted' => true]);
    }

    // -------------------------------------------------------------------------
    // Global Notification Templates
    // -------------------------------------------------------------------------

    public function listTemplates(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([
            'templates' => GlobalNotificationTemplate::orderBy('id')->limit(500)->get(),
        ]);
    }

    public function upsertTemplate(Request $request, ?string $slug = null): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        if ($slug !== null && ! $request->filled('slug')) {
            $request->merge(['slug' => $slug]);
        }

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9_.-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'channel' => ['required', 'in:email,whatsapp,sms,in_app'],
            'event_key' => ['required', 'string', 'max:80'],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $template = GlobalNotificationTemplate::updateOrCreate(
            ['slug' => $validated['slug']],
            [
                'name' => $validated['name'],
                'channel' => $validated['channel'],
                'event_key' => $validated['event_key'],
                'subject' => $validated['subject'] ?? null,
                'body' => $validated['body'],
                'is_active' => $validated['is_active'] ?? true,
                'updated_by' => $admin->id,
            ]
        );

        return response()->json(['template' => $template]);
    }

    // -------------------------------------------------------------------------
    // Platform Settings & Maintenance Mode
    // -------------------------------------------------------------------------

    public function settings(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $items = PlatformSetting::orderBy('key')->get();
        $map = $items->mapWithKeys(fn (PlatformSetting $s) => [$s->key => $s->value])->all();
        $maintenance = $map['maintenance_mode'] ?? ['enabled' => false, 'message' => 'TynBook Business OS is undergoing scheduled maintenance. Please try again shortly.'];

        $gateways = app(\Modules\Payments\Services\PaymentGatewayManager::class);

        return response()->json([
            'settings' => $map,
            'items' => $items,
            'active_payment_provider' => $gateways->activeProviderKey(),
            'payment_providers' => $gateways->availableProviders(),
            'maintenance_mode' => [
                'enabled' => (bool) ($maintenance['enabled'] ?? false),
                'message' => (string) ($maintenance['message'] ?? 'TynBook Business OS is undergoing scheduled maintenance. Please try again shortly.'),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'key' => ['required_without_all:settings,active_payment_provider', 'nullable', 'string', 'max:80'],
            'value' => ['nullable'],
            'settings' => ['required_without_all:key,active_payment_provider', 'nullable', 'array'],
            'active_payment_provider' => ['nullable', 'in:paystack,bachs,flutterwave'],
        ]);

        if (! empty($validated['active_payment_provider'])) {
            app(\Modules\Payments\Services\PaymentGatewayManager::class)
                ->setActiveProvider((string) $validated['active_payment_provider']);
        }

        if (! empty($validated['key'])) {
            $val = $validated['value'] ?? null;
            PlatformSetting::updateOrCreate(
                ['key' => $validated['key']],
                [
                    'value' => is_array($val) ? $val : ['value' => $val],
                    'updated_by' => $admin->id,
                ]
            );
        }

        if (! empty($validated['settings']) && is_array($validated['settings'])) {
            foreach ($validated['settings'] as $key => $val) {
                $cleanKey = trim((string) $key);
                if ($cleanKey === '' || strlen($cleanKey) > 80) {
                    continue;
                }
                PlatformSetting::updateOrCreate(
                    ['key' => $cleanKey],
                    [
                        'value' => is_array($val) ? $val : ['value' => $val],
                        'updated_by' => $admin->id,
                    ]
                );
            }
        }

        return $this->settings($request);
    }

    public function toggleMaintenance(Request $request): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $existing = PlatformSetting::where('key', 'maintenance_mode')->first();
        $currentEnabled = (bool) ($existing?->value['enabled'] ?? false);
        $nextEnabled = array_key_exists('enabled', $validated) && $validated['enabled'] !== null
            ? (bool) $validated['enabled']
            : ! $currentEnabled;

        $message = $validated['message']
            ?? ($existing?->value['message'] ?? 'TynBook Business OS is undergoing scheduled maintenance. Please try again shortly.');

        $setting = PlatformSetting::updateOrCreate(
            ['key' => 'maintenance_mode'],
            [
                'value' => [
                    'enabled' => $nextEnabled,
                    'message' => $message,
                ],
                'updated_by' => $admin->id,
            ]
        );

        return response()->json([
            'maintenance_mode' => $setting->value,
            'setting' => $setting,
        ]);
    }

    // -------------------------------------------------------------------------
    // Support Tickets Desk
    // -------------------------------------------------------------------------

    public function listTickets(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $status = trim((string) $request->query('status', ''));
        $priority = trim((string) $request->query('priority', ''));
        $businessId = $request->query('business_id');
        $search = trim((string) $request->query('search', ''));
        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));

        $paginator = SupportTicket::query()
            ->when($status !== '' && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($priority !== '' && $priority !== 'all', fn ($q) => $q->where('priority', $priority))
            ->when($businessId !== null && $businessId !== '', fn ($q) => $q->where('business_id', (int) $businessId))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = SecurityHelpers::escapeLike($search);
                $q->where(function ($sub) use ($escaped): void {
                    $sub->where('ticket_number', 'like', "%{$escaped}%")
                        ->orWhere('subject', 'like', "%{$escaped}%")
                        ->orWhere('category', 'like', "%{$escaped}%");
                });
            })
            ->with(['business:id,name,slug', 'user:id,name,email', 'assignee:id,name,email'])
            ->withCount('replies')
            ->latest('last_reply_at')
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'tickets' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function showTicket(Request $request, SupportTicket $ticket): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $ticket->load([
            'business:id,name,slug',
            'user:id,name,email',
            'assignee:id,name,email',
            'replies' => fn ($q) => $q->with('user:id,name,email')->orderBy('id'),
        ]);

        return response()->json(['ticket' => $ticket]);
    }

    public function replyTicket(Request $request, SupportTicket $ticket, AuditLogger $audit): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'status' => ['nullable', 'in:open,in_progress,resolved,closed'],
        ]);

        $reply = DB::transaction(function () use ($ticket, $admin, $validated): SupportTicketReply {
            $reply = SupportTicketReply::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $admin->id,
                'is_admin_reply' => true,
                'message' => $validated['message'],
            ]);

            $nextStatus = $validated['status'] ?? ($ticket->status === 'open' ? 'in_progress' : $ticket->status);

            $ticket->update([
                'assigned_to' => $ticket->assigned_to ?? $admin->id,
                'last_reply_at' => now(),
                'status' => $nextStatus,
                'resolved_at' => in_array($nextStatus, ['resolved', 'closed'], true)
                    ? ($ticket->resolved_at ?? now())
                    : null,
            ]);

            return $reply;
        });

        if ($ticket->business) {
            $audit->log($ticket->business, $admin, 'admin.support_ticket_replied', $ticket, [
                'ticket_number' => $ticket->ticket_number,
                'status' => $ticket->fresh()->status,
            ], $request->ip());
        }

        \Modules\Documents\Events\SupportTicketRepliedEvent::dispatch(
            $ticket->fresh(['business', 'user']),
            $admin,
            $validated['message'],
            true,
        );

        return response()->json([
            'reply' => $reply->load('user:id,name,email'),
            'ticket' => $ticket->fresh()->load([
                'business:id,name,slug',
                'user:id,name,email',
                'assignee:id,name,email',
                'replies' => fn ($q) => $q->with('user:id,name,email')->orderBy('id'),
            ]),
        ], 201);
    }

    public function updateTicketStatus(Request $request, SupportTicket $ticket, AuditLogger $audit): JsonResponse
    {
        $admin = $this->assertSuperAdmin($request);

        $validated = $request->validate([
            'status' => ['required', 'in:open,in_progress,resolved,closed'],
            'priority' => ['nullable', 'in:low,normal,high,urgent'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $updates = [
            'status' => $validated['status'],
            'resolved_at' => in_array($validated['status'], ['resolved', 'closed'], true)
                ? ($ticket->resolved_at ?? now())
                : null,
        ];

        if (array_key_exists('priority', $validated) && $validated['priority'] !== null) {
            $updates['priority'] = $validated['priority'];
        }
        if (array_key_exists('assigned_to', $validated)) {
            $updates['assigned_to'] = $validated['assigned_to'];
        }

        $ticket->update($updates);

        if ($ticket->business) {
            $audit->log($ticket->business, $admin, 'admin.support_ticket_updated', $ticket, [
                'ticket_number' => $ticket->ticket_number,
                'status' => $validated['status'],
            ], $request->ip());
        }

        return response()->json([
            'ticket' => $ticket->fresh()->load(['business:id,name,slug', 'user:id,name,email', 'assignee:id,name,email']),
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
