<?php

namespace Modules\Invoicing\Http\Controllers;

use Modules\Invoicing\Actions\CreateChaserRuleAction;
use Modules\Invoicing\Actions\DeleteChaserRuleAction;
use Modules\Invoicing\Actions\UpdateChaserChannelSettingsAction;
use Modules\Invoicing\Actions\UpdateChaserRuleAction;
use Modules\Customers\Actions\UpdateCustomerCommunicationPreferencesAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Invoicing\Http\Requests\StoreChaserRuleRequest;
use Modules\Invoicing\Http\Requests\UpdateChaserChannelSettingsRequest;
use Modules\Invoicing\Http\Requests\UpdateChaserRuleRequest;
use Modules\Customers\Http\Requests\UpdateCustomerCommunicationPreferencesRequest;
use Modules\Notifications\Models\ChaserLog;
use Modules\Notifications\Models\ChaserRule;
use Modules\Customers\Models\Customer;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\ChaserService;
use Modules\Subscription\Services\EntitlementService;
use Modules\Notifications\Services\MessagingDispatchService;
use Modules\Invoicing\Services\ChaserQueryService;
use Modules\Shared\Support\SecurityHelpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ChaserController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly ChaserQueryService $chaserQuery,
    ) {}

    public function rules(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json([
            'rules' => $this->chaserQuery->listRules($business),
        ]);
    }

    public function storeRule(
        StoreChaserRuleRequest $request,
        CreateChaserRuleAction $action,
        EntitlementService $entitlements
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.create');

        if (! $entitlements->canCreateCustomChaserRules($business)) {
            return response()->json([
                'message' => 'Custom chaser rules require the Growth or Business plan.',
                'upgrade_required' => true,
            ], 402);
        }

        $validated = $request->validated();
        $isActivating = ! empty($validated['is_active']);

        if (
            in_array($validated['channel'] ?? null, ['whatsapp', 'sms'], true)
            && ! $entitlements->canUseWhatsappSmsChasers($business)
        ) {
            return response()->json([
                'message' => 'WhatsApp and SMS chasers require the Growth or Business plan.',
                'upgrade_required' => true,
            ], 402);
        }

        $rule = $action->execute($business, $validated);

        return response()->json(['rule' => $rule], 201);
    }

    public function updateRule(
        UpdateChaserRuleRequest $request,
        ChaserRule $chaserRule,
        UpdateChaserRuleAction $action,
        EntitlementService $entitlements
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($chaserRule->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.edit');

        $validated = $request->validated();
        $isActivating = ! empty($validated['is_active']);

        if (! $entitlements->canCreateCustomChaserRules($business)) {
            if (array_diff(array_keys($validated), ['is_active']) !== []) {
                return response()->json([
                    'message' => 'Custom chaser rules require the Growth or Business plan.',
                    'upgrade_required' => true,
                ], 402);
            }

            if (
                ! empty($validated['is_active'])
                && in_array($chaserRule->channel, ['whatsapp', 'sms'], true)
                && ! $entitlements->canUseWhatsappSmsChasers($business)
            ) {
                return response()->json([
                    'message' => 'WhatsApp and SMS chasers require the Growth or Business plan.',
                    'upgrade_required' => true,
                ], 402);
            }
        } elseif (
            in_array($validated['channel'] ?? $chaserRule->channel, ['whatsapp', 'sms'], true)
            && ($isActivating || array_key_exists('channel', $validated))
            && ! $entitlements->canUseWhatsappSmsChasers($business)
        ) {
            return response()->json([
                'message' => 'WhatsApp and SMS chasers require the Growth or Business plan.',
                'upgrade_required' => true,
            ], 402);
        }

        return response()->json([
            'rule' => $action->execute($chaserRule, $validated),
        ]);
    }

    public function deleteRule(
        Request $request,
        ChaserRule $chaserRule,
        DeleteChaserRuleAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($chaserRule->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.edit');

        $action->execute($business, $chaserRule, $request->user(), $request->ip());

        return response()->json(['message' => 'Chaser rule deleted.']);
    }

    public function upcoming(Request $request, ChaserService $chasers): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl((string) $request->query('frontend_url', ''));

        $items = $chasers->previewUpcomingChasers($business, $frontendUrl);

        return response()->json([
            'upcoming' => $items,
            'count' => count($items),
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        $paginator = $this->chaserQuery->paginateLogs(
            $business,
            is_string($request->query('status')) ? $request->query('status') : null,
            is_string($request->query('channel')) ? $request->query('channel') : null,
            is_string($request->query('event_type')) ? $request->query('event_type') : null,
            is_string($request->query('search')) ? $request->query('search') : null,
            $this->perPage($request, 10),
        );

        return response()->json([
            'logs' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function promises(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.view', 'templates.view']);

        $paginator = $this->chaserQuery->paginatePromises(
            $business,
            is_string($request->query('state')) ? $request->query('state') : null,
            $this->perPage($request, 10),
        );

        return response()->json([
            'promises' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function payerProfiles(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.view', 'templates.view']);

        $paginator = $this->chaserQuery->paginatePayerProfiles(
            $business,
            is_string($request->query('tier')) ? $request->query('tier') : null,
            $this->perPage($request, 10),
        );

        return response()->json([
            'profiles' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function runNow(Request $request, ChaserService $chasers): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.send');
        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl((string) $request->input('frontend_url', ''));

        $dispatched = $chasers->runAutomatedChasers($business, $frontendUrl);

        return response()->json([
            'dispatched_count' => $dispatched,
            'message' => $dispatched > 0
                ? "Queued {$dispatched} automated reminder(s) for delivery."
                : 'No new reminders due right now.',
        ]);
    }

    public function channelSettings(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.view', 'settings.manage', 'templates.view', 'integrations.view']);

        $payload = $this->chaserQuery->formatChannelSettings($business);

        return response()->json([
            'settings' => $payload,
            ...$payload,
        ]);
    }

    public function updateChannelSettings(
        UpdateChaserChannelSettingsRequest $request,
        UpdateChaserChannelSettingsAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.manage', 'integrations.manage']);

        $payload = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json([
            'settings' => $payload,
            ...$payload,
        ]);
    }

    public function retryLog(
        Request $request,
        ChaserLog $chaserLog,
        MessagingDispatchService $dispatcher,
        AuditLogger $audit,
        EntitlementService $entitlements
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($chaserLog->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.send');

        if (
            in_array($chaserLog->channel, ['whatsapp', 'sms'], true)
            && ! $entitlements->canUseWhatsappSmsChasers($business)
        ) {
            return response()->json([
                'message' => 'WhatsApp and SMS chasers require the Growth or Business plan.',
                'upgrade_required' => true,
            ], 402);
        }

        $frontendUrl = SecurityHelpers::resolveTrustedFrontendUrl((string) $request->input('frontend_url', ''));

        try {
            $updated = $dispatcher->retryLog($chaserLog, $frontendUrl);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $audit->log($business, $request->user(), 'messaging.log_retried', $updated, [
            'channel' => $updated->channel,
            'event_type' => $updated->event_type,
            'status' => $updated->status,
        ], $request->ip());

        return response()->json(['log' => $updated]);
    }

    public function customerHistory(Request $request, Customer $customer): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.view');

        $paginator = $this->chaserQuery->paginateCustomerHistory($business, $customer, $this->perPage($request, 10));

        return response()->json([
            'customer_id' => $customer->id,
            'communication_preferences' => MessagingDispatchService::normalizeCustomerPreferences($customer->communication_preferences),
            'logs' => $paginator->items(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function updateCustomerPreferences(
        UpdateCustomerCommunicationPreferencesRequest $request,
        Customer $customer,
        UpdateCustomerCommunicationPreferencesAction $action
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($customer->business_id, $business);
        $this->authorizePermission($request, $business, 'customers.edit');

        $result = $action->execute($business, $customer, $request->user(), $request->validated(), $request->ip());

        return response()->json($result);
    }
}
