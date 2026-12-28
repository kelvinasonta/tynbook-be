<?php

namespace Modules\Invoicing\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Actions\QueryAiGroundingDataAction;
use Modules\Invoicing\Data\DraftInvoiceAiData;
use Modules\Invoicing\Models\CatalogItem;
use Modules\Invoicing\Models\Invoice;
use Modules\Assistant\Services\AiComplexityClassifier;
use Modules\Assistant\Services\AiGatewayService;
use Modules\Shared\Services\PlatformBrand;
use Modules\Workspace\Models\Business;

class InvoiceAiDraftService
{
    public function __construct(
        private readonly AiGatewayService $ai,
        private readonly QueryAiGroundingDataAction $groundingQueries,
    ) {}

    /**
     * Parse natural language or pasted WhatsApp/email text into a sanitized draft invoice payload.
     *
     * @return array<string, mixed>
     */
    public function draftFromPrompt(
        Business $business,
        DraftInvoiceAiData|string $prompt,
        ?string $defaultDocumentType = null,
        ?string $timezone = null
    ): array {
        $data = $prompt instanceof DraftInvoiceAiData
            ? $prompt
            : new DraftInvoiceAiData(trim($prompt), $defaultDocumentType, $timezone);

        $cleanPrompt = $data->prompt;
        $tz = $this->resolveTimezone($data->timezone);
        $today = Carbon::now($tz)->startOfDay();
        $defaultDocumentType = $data->documentType;

        // Grounding context: ZERO PII (no emails, phones, addresses, TINs, bank details)
        $customers = $this->groundingQueries->customersFor($business);
        $catalogItems = $this->groundingQueries->activeCatalogItemsFor($business);

        $defaultVat = $business->vat_registered
            ? (float) ($business->default_vat_rate ?? 7.5)
            : 0.0;

        $systemPrompt = $this->buildSystemPrompt($today, $tz, $defaultVat, $defaultDocumentType);
        $userPrompt = $this->buildUserPrompt($cleanPrompt, $customers, $catalogItems);

        $draftTier = app(AiComplexityClassifier::class)->classifyDraft($cleanPrompt);
        $llmResponse = $this->ai->generateJson($systemPrompt, $userPrompt, ['tier' => $draftTier]);

        if ($llmResponse !== null) {
            $raw = $llmResponse['data'];
            $source = $llmResponse['provider'];
            $model = $llmResponse['model'];
            $latencyMs = $llmResponse['latency_ms'];
        } else {
            $startedAt = microtime(true);
            $raw = $this->parseLocally($cleanPrompt, $customers, $catalogItems, $today, $tz, $defaultVat, $defaultDocumentType);
            $source = 'local_fallback';
            $model = 'tynbook-local-parser-v1';
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        }

        return $this->sanitizeDraft(
            $raw,
            $customers,
            $catalogItems,
            $today,
            $defaultVat,
            $defaultDocumentType,
            $source,
            $model,
            $latencyMs
        );
    }

    /**
     * Snap-to-Invoice: extract structured invoice/quote fields from an uploaded LPO PDF or order photo.
     *
     * @return array<string, mixed>
     */
    public function draftFromDocument(
        Business $business,
        string $bytes,
        string $mimeType,
        ?string $promptHint = null,
        ?string $defaultDocumentType = null,
        ?string $timezone = null,
    ): array {
        $tz = $this->resolveTimezone($timezone);
        $today = Carbon::now($tz)->startOfDay();
        $customers = $this->groundingQueries->customersFor($business);
        $catalogItems = $this->groundingQueries->activeCatalogItemsFor($business);
        $defaultVat = $business->vat_registered ? (float) ($business->default_vat_rate ?? 7.5) : 0.0;

        $systemPrompt = $this->buildSystemPrompt($today, $tz, $defaultVat, $defaultDocumentType)
            ."\nThis input is an uploaded image or PDF of an LPO, order, or quote. Extract the buyer/customer, LPO number, line items, quantities, unit prices, and due date.";
        $hint = trim((string) ($promptHint ?? '')) ?: 'Extract invoice/order details from this attached document.';
        $userPrompt = $this->buildUserPrompt($hint, $customers, $catalogItems);

        $llmResponse = $this->ai->generateJsonFromMedia(
            $bytes,
            $mimeType,
            $systemPrompt,
            $userPrompt,
            30,
            ['tier' => AiGatewayService::TIER_HIGH],
        );
        if ($llmResponse !== null) {
            $raw = $llmResponse['data'];
            $source = $llmResponse['provider'];
            $model = $llmResponse['model'];
            $latencyMs = $llmResponse['latency_ms'];
        } else {
            $raw = $this->parseLocally($hint, $customers, $catalogItems, $today, $tz, $defaultVat, $defaultDocumentType);
            $source = 'local_fallback';
            $model = 'tynbook-local-parser-v1';
            $latencyMs = 0;
        }

        return $this->sanitizeDraft(
            $raw,
            $customers,
            $catalogItems,
            $today,
            $defaultVat,
            $defaultDocumentType,
            $source,
            $model,
            $latencyMs
        );
    }

    private function buildSystemPrompt(Carbon $today, string $tz, float $defaultVat, ?string $defaultDocumentType): string
    {
        $docDefault = in_array($defaultDocumentType, [Invoice::DOC_INVOICE, Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)
            ? $defaultDocumentType
            : Invoice::DOC_INVOICE;
        $brandName = PlatformBrand::name();

        return <<<PROMPT
You are {$brandName} Invoice AI, a structured data extraction engine for Nigerian and African B2B SMEs.
Convert the user's natural language or pasted WhatsApp/email message into a strict JSON object for a draft invoice, quotation, or proforma.

Reference context:
- Today's date: {$today->toDateString()} (Timezone: {$tz})
- Business default VAT rate: {$defaultVat}%
- Default document_type if unspecified: {$docDefault}
- Currency: Nigerian Naira (NGN). Convert all monetary unit prices to integer KOBO (1 NGN = 100 kobo). Examples: ₦450k = 45000000 kobo, 1.2m = 120000000 kobo, ₦5,000 = 500000 kobo.

Rules:
1. Match customer_id ONLY from the provided customers list (use the exact integer id). If no customer matches, set customer_id to null and populate suggested_customer_name.
2. Match catalog_item_id ONLY from the provided catalog_items list when clearly matching an item. If matched and no explicit price is mentioned in the prompt, use the catalog item's unit_price_kobo.
3. Extract every billable line item cleanly into items[]. If quantity is omitted, default to 1.
4. For VAT: use business default VAT ({$defaultVat}) unless the prompt says "no VAT"/"0% VAT"/"VAT exempt" (0) or specifies a rate (e.g. 7.5).
5. For WHT: default to 0 unless explicitly mentioned (e.g. "5% WHT", "10% WHT consultancy").
6. If the user says "no reminders", "pause chasers", or "don't chase", set chaser_paused to true.
7. If the user asks to schedule sending (e.g. "send tomorrow at 9am"), return scheduled_send_at in ISO-8601 UTC format; otherwise null.
8. Include short, helpful warnings[] for any ambiguity (unmatched customer, missing price, foreign currency mention).

Return ONLY a valid JSON object matching this exact schema:
{
  "customer_id": integer|null,
  "suggested_customer_name": string|null,
  "document_type": "invoice"|"quotation"|"proforma",
  "issue_date": "YYYY-MM-DD",
  "due_date": "YYYY-MM-DD",
  "vat_rate": number,
  "wht_rate": number,
  "wht_category": string|null,
  "discount_type": "none"|"percent"|"fixed",
  "discount_value": number,
  "lpo_number": string|null,
  "notes": string|null,
  "payment_instructions": string|null,
  "chaser_paused": boolean,
  "scheduled_send_at": string|null,
  "items": [
    {
      "catalog_item_id": integer|null,
      "description": string,
      "quantity": number,
      "unit_price_kobo": integer,
      "tax_treatment": "taxable"|"zero_rated"|"exempt"|"non_taxable",
      "discount_kobo": integer
    }
  ],
  "warnings": [string]
}
PROMPT;
    }

    /**
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, CatalogItem>  $catalogItems
     */
    private function buildUserPrompt(string $prompt, Collection $customers, Collection $catalogItems): string
    {
        $customerHints = $customers->map(fn (Customer $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'company_name' => $c->company_name,
            'payment_terms_days' => (int) ($c->payment_terms_days ?? 14),
        ])->values()->all();

        $catalogHints = $catalogItems->map(fn (CatalogItem $item) => [
            'id' => $item->id,
            'name' => $item->name,
            'unit_price_kobo' => (int) $item->unit_price_kobo,
            'tax_treatment' => $item->tax_treatment ?? 'taxable',
        ])->values()->all();

        return json_encode([
            'user_prompt' => $prompt,
            'customers' => $customerHints,
            'catalog_items' => $catalogHints,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $prompt;
    }

    /**
     * Deterministic Nigerian-aware fallback parser when no external LLM key is configured.
     *
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, CatalogItem>  $catalogItems
     * @return array<string, mixed>
     */
    private function parseLocally(
        string $prompt,
        Collection $customers,
        Collection $catalogItems,
        Carbon $today,
        string $tz,
        float $defaultVat,
        ?string $defaultDocumentType
    ): array {
        $lower = mb_strtolower($prompt);
        $warnings = [];

        // 1. Document type
        $docType = in_array($defaultDocumentType, [Invoice::DOC_INVOICE, Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA], true)
            ? $defaultDocumentType
            : Invoice::DOC_INVOICE;
        if (preg_match('/\b(pro-?forma)\b/i', $prompt)) {
            $docType = Invoice::DOC_PROFORMA;
        } elseif (preg_match('/\b(quotation|quote|estimate)\b/i', $prompt)) {
            $docType = Invoice::DOC_QUOTATION;
        }

        // 2. Match customer from workspace directory
        $matchedCustomer = $this->matchCustomerLocally($prompt, $customers);
        $suggestedCustomerName = null;
        if (! $matchedCustomer) {
            if (preg_match('/(?:\b(?:bill|invoice|quote|quotation|pro-?forma)(?:\s+(?:for|to))?|\b(?:for|to))\s+([A-Z][A-Za-z0-9&\.\-\s]{1,50}?)(?=\s+(?:for\b|₦|ngn\b|\d+|on\b|with\b|due\b|at\b|@|lpo\b|net\b)|\s*[,:\-\n]|$)/iu', $prompt, $m)) {
                $candidate = trim($m[1]);
                if ($candidate !== '' && ! preg_match('/^(me|us|this|that|today|tomorrow|\d+)$/i', $candidate)) {
                    $suggestedCustomerName = $candidate;
                }
            }
        }

        // 3. VAT & WHT
        $vatRate = $defaultVat;
        if (preg_match('/\b(?:no\s+vat|without\s+vat|vat\s+exempt|0%\s*vat)\b/i', $prompt)) {
            $vatRate = 0.0;
        } elseif (preg_match('/(\d+(?:\.\d+)?)\s*%\s*vat\b/i', $prompt, $m)) {
            $vatRate = (float) $m[1];
        } elseif (preg_match('/\bvat\s*(?:at|@|of)?\s*(\d+(?:\.\d+)?)\s*%/i', $prompt, $m)) {
            $vatRate = (float) $m[1];
        } elseif (preg_match('/(?:\+|plus|with)\s+vat\b/i', $prompt)) {
            $vatRate = $defaultVat > 0 ? $defaultVat : 7.5;
        }

        $whtRate = 0.0;
        $whtCategory = null;
        if (preg_match('/(\d+(?:\.\d+)?)\s*%\s*wht\b/i', $prompt, $m) || preg_match('/\bwht\s*(?:at|@|of)?\s*(\d+(?:\.\d+)?)\s*%/i', $prompt, $m)) {
            $whtRate = (float) $m[1];
            if (preg_match('/\b(consultancy|consulting|professional|technical|management|contract|supply|rent|commission)\b/i', $prompt, $cat)) {
                $whtCategory = ucfirst(strtolower($cat[1]));
            }
        }

        // 4. Discount
        $discountType = 'none';
        $discountValue = 0.0;
        if (preg_match('/(\d+(?:\.\d+)?)\s*%\s*(?:discount|off)\b/i', $prompt, $m)) {
            $discountType = 'percent';
            $discountValue = (float) $m[1];
        } elseif (preg_match('/(?:₦|NGN|N)\s*([\d,.]+\s*[km]?)\s*(?:discount|off)\b/i', $prompt, $m)) {
            $discountType = 'fixed';
            $discountValue = $this->parseNairaAmountToKobo($m[1]) / 100;
        }

        // 5. Due date
        $dueDays = (int) ($matchedCustomer?->payment_terms_days ?? 14);
        $dueDate = $today->copy()->addDays($dueDays);
        if (preg_match('/\b(?:due\s+in|net)\s*(\d{1,3})\s*(?:days?)?\b/i', $prompt, $m)) {
            $dueDate = $today->copy()->addDays(max(0, min(365, (int) $m[1])));
        } elseif (preg_match('/\bdue\s+tomorrow\b/i', $prompt)) {
            $dueDate = $today->copy()->addDay();
        } elseif (preg_match('/\bdue\s+(?:on\s+)?(\d{4}-\d{2}-\d{2})\b/i', $prompt, $m)) {
            try {
                $dueDate = Carbon::parse($m[1], $tz);
            } catch (\Throwable) {
                // keep default
            }
        }

        // 6. LPO Number
        $lpoNumber = null;
        if (preg_match('/\b(?:lpo|po)\s*(?:#|no\.?|number)?\s*[:\-]?\s*([A-Z0-9][A-Z0-9\-\/]{2,30})\b/i', $prompt, $m)) {
            $lpoNumber = strtoupper(trim($m[1]));
        }

        // 7. Chaser paused
        $chaserPaused = (bool) preg_match('/\b(no\s+reminders?|pause\s+chasers?|don\'?t\s+chase|reminders?\s+off|chasers?\s+off)\b/i', $lower);

        // 8. Scheduled send
        $scheduledSendAt = null;
        if (preg_match('/\b(?:schedule|send)\s+(?:for\s+)?tomorrow(?:\s+at\s+(\d{1,2})(?::(\d{2}))?\s*(am|pm)?)?/i', $prompt, $m)) {
            $hour = isset($m[1]) ? (int) $m[1] : 9;
            $minute = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
            $ampm = strtolower($m[3] ?? '');
            if ($ampm === 'pm' && $hour < 12) {
                $hour += 12;
            } elseif ($ampm === 'am' && $hour === 12) {
                $hour = 0;
            }
            $scheduledSendAt = $today->copy()->addDay()->setTime(min(23, $hour), min(59, $minute))->utc()->toIso8601String();
        }

        // 9. Line items extraction
        $items = $this->extractLineItemsLocally($prompt, $catalogItems);
        if (count($items) === 0) {
            $items[] = [
                'catalog_item_id' => null,
                'description' => Str::limit(trim($prompt), 120),
                'quantity' => 1,
                'unit_price_kobo' => 0,
                'tax_treatment' => 'taxable',
                'discount_kobo' => 0,
            ];
            $warnings[] = 'Could not detect a clear unit price — please review the line item amount.';
        }

        return [
            'customer_id' => $matchedCustomer?->id,
            'suggested_customer_name' => $suggestedCustomerName,
            'document_type' => $docType,
            'issue_date' => $today->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'vat_rate' => $vatRate,
            'wht_rate' => $whtRate,
            'wht_category' => $whtCategory,
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'lpo_number' => $lpoNumber,
            'notes' => null,
            'payment_instructions' => null,
            'chaser_paused' => $chaserPaused,
            'scheduled_send_at' => $scheduledSendAt,
            'items' => $items,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  Collection<int, Customer>  $customers
     */
    private function matchCustomerLocally(string $prompt, Collection $customers): ?Customer
    {
        $haystack = mb_strtolower($prompt);
        $best = null;
        $bestScore = 0;

        foreach ($customers as $customer) {
            $candidates = array_filter([
                trim((string) ($customer->company_name ?? '')),
                trim((string) $customer->name),
            ]);

            foreach ($candidates as $label) {
                $needle = mb_strtolower($label);
                if (mb_strlen($needle) < 2) {
                    continue;
                }
                if (str_contains($haystack, $needle)) {
                    $score = mb_strlen($needle) * 10;
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $best = $customer;
                    }
                } else {
                    // Check first significant token (e.g. "Dangote" matching "Dangote Cement Plc")
                    $firstWord = preg_split('/\s+/', $needle)[0] ?? '';
                    if (mb_strlen($firstWord) >= 4 && preg_match('/\b'.preg_quote($firstWord, '/').'\b/i', $haystack)) {
                        $score = mb_strlen($firstWord) * 5;
                        if ($score > $bestScore) {
                            $bestScore = $score;
                            $best = $customer;
                        }
                    }
                }
            }
        }

        return $best;
    }

    /**
     * @param  Collection<int, CatalogItem>  $catalogItems
     * @return array<int, array<string, mixed>>
     */
    private function extractLineItemsLocally(string $prompt, Collection $catalogItems): array
    {
        $items = [];

        // Split on newlines, semicolons, or " and " when followed by a quantity
        $segments = preg_split('/[\r\n;]+|(?:\s+and\s+(?=\d))/', $prompt) ?: [$prompt];

        foreach ($segments as $segment) {
            $seg = trim($segment);
            if ($seg === '') {
                continue;
            }

            // Pattern A: "<qty> [x] <description> (at|@|for) <amount>"
            if (preg_match('/(?:^|\b)(\d+(?:\.\d+)?)\s*(?:x|units?\s+of|pcs\s+of)?\s+([A-Za-z][A-Za-z0-9\s\-\/&()]{1,90}?)\s+(?:at|@|for)\s+(?:₦|NGN|N)?\s*([\d,.]+\s*[km]?)\b/i', $seg, $m)) {
                $qty = max(0.01, (float) $m[1]);
                $desc = trim(preg_replace('/^(?:for|of)\s+/i', '', trim($m[2])) ?? trim($m[2]));
                $unitKobo = $this->parseNairaAmountToKobo($m[3]);
                $matchedCat = $this->matchCatalogItemLocally($desc, $catalogItems);
                $items[] = [
                    'catalog_item_id' => $matchedCat?->id,
                    'description' => $matchedCat ? $matchedCat->name : ucfirst($desc),
                    'quantity' => $qty,
                    'unit_price_kobo' => $unitKobo > 0 ? $unitKobo : (int) ($matchedCat?->unit_price_kobo ?? 0),
                    'tax_treatment' => $matchedCat?->tax_treatment ?? 'taxable',
                    'discount_kobo' => 0,
                ];
                continue;
            }

            // Pattern B: "<description> (at|@|for|-|:) ₦<amount>" (no explicit qty)
            if (preg_match('/([A-Za-z][A-Za-z0-9\s\-\/&()]{2,80}?)\s*(?:at|@|for|[:\-])\s*(?:₦|NGN|N)\s*([\d,.]+\s*[km]?)\b/i', $seg, $m)) {
                $desc = trim(preg_replace('/^(?:bill|invoice|quote|proforma)\s+.*?\s+(?:for)\s+/i', '', trim($m[1])) ?? trim($m[1]));
                $unitKobo = $this->parseNairaAmountToKobo($m[2]);
                if ($unitKobo > 0 && ! preg_match('/\b(discount|off|vat|wht)\b/i', $desc)) {
                    $matchedCat = $this->matchCatalogItemLocally($desc, $catalogItems);
                    $items[] = [
                        'catalog_item_id' => $matchedCat?->id,
                        'description' => $matchedCat ? $matchedCat->name : ucfirst($desc),
                        'quantity' => 1,
                        'unit_price_kobo' => $unitKobo,
                        'tax_treatment' => $matchedCat?->tax_treatment ?? 'taxable',
                        'discount_kobo' => 0,
                    ];
                    continue;
                }
            }

            // Pattern B2: "<amount> for <description>" (e.g. "₦500k for turbine audit" or "120k for cold storage rental")
            if (preg_match('/(?:(?:₦|NGN|N)\s*([\d,.]+(?:\s*[km])?)|\b([\d,.]+\s*[km]))\s+for\s+([A-Za-z][A-Za-z0-9\s\-\/&()]{2,80}?)(?=\s*(?:,\s*(?:vat|wht|due|with|plus|\+)|due\b|with\s+vat\b|\+\s*vat\b|$))/i', $seg, $m)) {
                $amtRaw = trim($m[1] !== '' ? $m[1] : $m[2]);
                $desc = trim($m[3]);
                $unitKobo = $this->parseNairaAmountToKobo($amtRaw);
                if ($unitKobo > 0 && $desc !== '' && ! preg_match('/\b(discount|off|vat|wht)\b/i', $desc)) {
                    $matchedCat = $this->matchCatalogItemLocally($desc, $catalogItems);
                    $items[] = [
                        'catalog_item_id' => $matchedCat?->id,
                        'description' => $matchedCat ? $matchedCat->name : ucfirst($desc),
                        'quantity' => 1,
                        'unit_price_kobo' => $unitKobo,
                        'tax_treatment' => $matchedCat?->tax_treatment ?? 'taxable',
                        'discount_kobo' => 0,
                    ];
                    continue;
                }
            }

            // Pattern C: Catalog item matched directly with optional quantity
            $matchedCat = $this->matchCatalogItemLocally($seg, $catalogItems);
            if ($matchedCat) {
                $qty = 1.0;
                if (preg_match('/\b(\d+(?:\.\d+)?)\s*(?:x|units?\s+of)?\s*'.preg_quote($matchedCat->name, '/').'/i', $seg, $qm)) {
                    $qty = max(0.01, (float) $qm[1]);
                }
                $items[] = [
                    'catalog_item_id' => $matchedCat->id,
                    'description' => $matchedCat->name,
                    'quantity' => $qty,
                    'unit_price_kobo' => (int) $matchedCat->unit_price_kobo,
                    'tax_treatment' => $matchedCat->tax_treatment ?? 'taxable',
                    'discount_kobo' => 0,
                ];
            }
        }

        return $items;
    }

    /**
     * @param  Collection<int, CatalogItem>  $catalogItems
     */
    private function matchCatalogItemLocally(string $text, Collection $catalogItems): ?CatalogItem
    {
        $haystack = mb_strtolower($text);
        $best = null;
        $bestLen = 0;

        foreach ($catalogItems as $item) {
            $name = mb_strtolower(trim($item->name));
            if (mb_strlen($name) >= 3 && str_contains($haystack, $name) && mb_strlen($name) > $bestLen) {
                $best = $item;
                $bestLen = mb_strlen($name);
            }
        }

        return $best;
    }

    private function parseNairaAmountToKobo(string $raw): int
    {
        $clean = strtolower(str_replace([',', ' '], '', trim($raw)));
        $multiplier = 1.0;
        if (str_ends_with($clean, 'm')) {
            $multiplier = 1_000_000.0;
            $clean = substr($clean, 0, -1);
        } elseif (str_ends_with($clean, 'k')) {
            $multiplier = 1_000.0;
            $clean = substr($clean, 0, -1);
        }

        $naira = (float) $clean * $multiplier;
        if (! is_finite($naira) || $naira < 0) {
            return 0;
        }

        return (int) round($naira * 100);
    }

    /**
     * Sanitize and verify every AI-returned field against tenant boundaries and schema constraints.
     *
     * @param  array<string, mixed>  $raw
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, CatalogItem>  $catalogItems
     * @return array<string, mixed>
     */
    private function sanitizeDraft(
        array $raw,
        Collection $customers,
        Collection $catalogItems,
        Carbon $today,
        float $defaultVat,
        ?string $defaultDocumentType,
        string $source,
        string $model,
        int $latencyMs
    ): array {
        $warnings = [];
        if (isset($raw['warnings']) && is_array($raw['warnings'])) {
            foreach ($raw['warnings'] as $w) {
                if (is_string($w) && trim($w) !== '') {
                    $warnings[] = Str::limit(trim($w), 200);
                }
            }
        }

        $customersById = $customers->keyBy('id');
        $catalogById = $catalogItems->keyBy('id');

        $customerId = isset($raw['customer_id']) && is_numeric($raw['customer_id'])
            ? (int) $raw['customer_id']
            : null;
        $matchedCustomer = $customerId !== null ? $customersById->get($customerId) : null;
        if ($customerId !== null && ! $matchedCustomer) {
            // Tenant-isolation guard: reject any ID not belonging to this business
            $customerId = null;
        }

        $suggestedCustomerName = ! $matchedCustomer && isset($raw['suggested_customer_name']) && is_string($raw['suggested_customer_name'])
            ? Str::limit(trim($raw['suggested_customer_name']), 120)
            : null;

        if (! $matchedCustomer && $suggestedCustomerName) {
            $warnings[] = "Customer \"{$suggestedCustomerName}\" was not found in your directory — select an existing customer or quick-add them.";
        }

        $allowedDocTypes = [Invoice::DOC_INVOICE, Invoice::DOC_QUOTATION, Invoice::DOC_PROFORMA];
        $docType = isset($raw['document_type']) && in_array($raw['document_type'], $allowedDocTypes, true)
            ? $raw['document_type']
            : (in_array($defaultDocumentType, $allowedDocTypes, true) ? $defaultDocumentType : Invoice::DOC_INVOICE);

        $issueDate = $this->sanitizeDate($raw['issue_date'] ?? null, $today);
        $defaultDue = $issueDate->copy()->addDays((int) ($matchedCustomer?->payment_terms_days ?? 14));
        $dueDate = $this->sanitizeDate($raw['due_date'] ?? null, $defaultDue);
        if ($dueDate->lt($issueDate)) {
            $dueDate = $issueDate->copy();
        }

        $vatRate = isset($raw['vat_rate']) && is_numeric($raw['vat_rate'])
            ? max(0.0, min(100.0, round((float) $raw['vat_rate'], 2)))
            : $defaultVat;
        $whtRate = isset($raw['wht_rate']) && is_numeric($raw['wht_rate'])
            ? max(0.0, min(100.0, round((float) $raw['wht_rate'], 2)))
            : 0.0;
        $whtCategory = isset($raw['wht_category']) && is_string($raw['wht_category']) && trim($raw['wht_category']) !== ''
            ? Str::limit(trim($raw['wht_category']), 100)
            : null;

        $rawDiscountType = (string) ($raw['discount_type'] ?? 'none');
        $discountType = in_array($rawDiscountType, ['none', 'percent', 'fixed'], true)
            ? $rawDiscountType
            : 'none';
        $discountValue = isset($raw['discount_value']) && is_numeric($raw['discount_value'])
            ? max(0.0, (float) $raw['discount_value'])
            : 0.0;
        if ($discountType === 'percent') {
            $discountValue = min(100.0, $discountValue);
        } elseif ($discountType === 'none') {
            $discountValue = 0.0;
        }

        $allowedTaxTreatments = ['taxable', 'zero_rated', 'exempt', 'non_taxable'];
        $sanitizedItems = [];
        $rawItems = isset($raw['items']) && is_array($raw['items']) ? $raw['items'] : [];

        foreach (array_slice($rawItems, 0, 50) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $desc = isset($item['description']) && is_string($item['description']) ? trim($item['description']) : '';
            if ($desc === '') {
                continue;
            }

            $catId = isset($item['catalog_item_id']) && is_numeric($item['catalog_item_id'])
                ? (int) $item['catalog_item_id']
                : null;
            $matchedCat = $catId !== null ? $catalogById->get($catId) : null;
            if ($catId !== null && ! $matchedCat) {
                $catId = null;
            }

            $qty = isset($item['quantity']) && is_numeric($item['quantity'])
                ? max(0.01, round((float) $item['quantity'], 2))
                : 1.0;
            $unitKobo = isset($item['unit_price_kobo']) && is_numeric($item['unit_price_kobo'])
                ? max(0, (int) round((float) $item['unit_price_kobo']))
                : (int) ($matchedCat?->unit_price_kobo ?? 0);
            $taxTreatment = isset($item['tax_treatment']) && in_array($item['tax_treatment'], $allowedTaxTreatments, true)
                ? (string) $item['tax_treatment']
                : ($matchedCat?->tax_treatment ?? 'taxable');
            $discKobo = isset($item['discount_kobo']) && is_numeric($item['discount_kobo'])
                ? max(0, (int) round((float) $item['discount_kobo']))
                : 0;

            $sanitizedItems[] = [
                'catalog_item_id' => $matchedCat?->uuid,
                'description' => Str::limit($desc, 255),
                'quantity' => $qty,
                'unit_price_kobo' => $unitKobo,
                'tax_treatment' => $taxTreatment,
                'discount_kobo' => $discKobo,
            ];
        }

        $scheduledSendAt = null;
        if (! empty($raw['scheduled_send_at']) && is_string($raw['scheduled_send_at'])) {
            try {
                $parsedSchedule = Carbon::parse($raw['scheduled_send_at'])->utc();
                if ($parsedSchedule->isFuture()) {
                    $scheduledSendAt = $parsedSchedule->toIso8601String();
                }
            } catch (\Throwable) {
                $scheduledSendAt = null;
            }
        }

        return [
            'draft' => [
                'customer_id' => $matchedCustomer?->uuid,
                'matched_customer' => $matchedCustomer ? [
                    'id' => $matchedCustomer->uuid,
                    'uuid' => $matchedCustomer->uuid,
                    'name' => $matchedCustomer->name,
                    'company_name' => $matchedCustomer->company_name,
                ] : null,
                'suggested_customer_name' => $suggestedCustomerName,
                'document_type' => $docType,
                'issue_date' => $issueDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'vat_rate' => $vatRate,
                'wht_rate' => $whtRate,
                'wht_category' => $whtCategory,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'lpo_number' => isset($raw['lpo_number']) && is_string($raw['lpo_number']) && trim($raw['lpo_number']) !== ''
                    ? Str::limit(trim($raw['lpo_number']), 100)
                    : null,
                'notes' => isset($raw['notes']) && is_string($raw['notes']) && trim($raw['notes']) !== ''
                    ? Str::limit(trim($raw['notes']), 2000)
                    : null,
                'payment_instructions' => isset($raw['payment_instructions']) && is_string($raw['payment_instructions']) && trim($raw['payment_instructions']) !== ''
                    ? Str::limit(trim($raw['payment_instructions']), 1000)
                    : null,
                'chaser_paused' => (bool) ($raw['chaser_paused'] ?? false),
                'scheduled_send_at' => $scheduledSendAt,
                'items' => $sanitizedItems,
            ],
            'warnings' => array_values(array_unique($warnings)),
            'meta' => [
                'provider' => $source,
                'model' => $model,
                'latency_ms' => $latencyMs,
                'external_ai_configured' => $this->ai->hasExternalProvider(),
            ],
        ];
    }

    private function sanitizeDate(mixed $value, Carbon $fallback): Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return $fallback->copy();
        }
        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return $fallback->copy();
        }
    }

    private function resolveTimezone(?string $timezone): string
    {
        if ($timezone && in_array($timezone, timezone_identifiers_list(), true)) {
            return $timezone;
        }

        return 'Africa/Lagos';
    }
}
