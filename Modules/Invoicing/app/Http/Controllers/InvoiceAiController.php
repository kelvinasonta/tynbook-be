<?php

namespace Modules\Invoicing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Invoicing\Data\DraftInvoiceAiData;
use Modules\Invoicing\Http\Requests\DraftInvoiceAiRequest;
use Modules\Invoicing\Services\InvoiceAiDraftService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;

class InvoiceAiController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly InvoiceAiDraftService $draftService,
        private readonly AuditLogger $audit,
    ) {}

    public function draft(DraftInvoiceAiRequest $request): JsonResponse
    {
        if (! config('services.ai.enabled', false)) {
            return response()->json([
                'code' => 'feature_locked',
                'message' => 'TynBook Invoice AI is currently locked for this release.',
            ], 403);
        }

        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.create', 'quotes.create']);

        $result = $this->draftService->draftFromPrompt(
            $business,
            DraftInvoiceAiData::fromRequest($request->validated()),
        );

        $this->audit->log(
            $business,
            $request->user(),
            'invoice.ai_draft_generated',
            $business,
            [
                'provider' => $result['meta']['provider'] ?? 'unknown',
                'model' => $result['meta']['model'] ?? 'unknown',
                'latency_ms' => $result['meta']['latency_ms'] ?? 0,
                'items_count' => count($result['draft']['items'] ?? []),
                'customer_matched' => ! empty($result['draft']['customer_id']),
            ],
            $request->ip()
        );

        return response()->json($result);
    }
}
