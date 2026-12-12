<?php

namespace Modules\Invoicing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceAiDraftService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\AuditLogger;

class InvoiceAiController extends Controller
{
    use ResolvesBusiness;

    public function draft(
        Request $request,
        InvoiceAiDraftService $draftService,
        AuditLogger $audit
    ): JsonResponse {
        if (! config('services.ai.enabled', false)) {
            return response()->json([
                'code' => 'feature_locked',
                'message' => 'TynBook Invoice AI is currently locked for this release.',
            ], 403);
        }

        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['invoices.create', 'quotes.create']);

        $validated = $request->validate([
            'prompt' => ['required', 'string', 'min:4', 'max:3000'],
            'document_type' => ['nullable', 'in:'.Invoice::DOC_INVOICE.','.Invoice::DOC_QUOTATION.','.Invoice::DOC_PROFORMA],
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $draftService->draftFromPrompt(
            $business,
            (string) $validated['prompt'],
            $validated['document_type'] ?? null,
            $validated['timezone'] ?? null
        );

        $audit->log(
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
