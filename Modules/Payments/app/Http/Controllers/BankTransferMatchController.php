<?php

namespace Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Payments\Data\ApplyBankTransferMatchesData;
use Modules\Payments\Data\ParseBankTransferData;
use Modules\Payments\Http\Requests\ApplyBankTransferMatchesRequest;
use Modules\Payments\Http\Requests\ParseBankTransferRequest;
use Modules\Payments\Services\BankTransferMatcherService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;

class BankTransferMatchController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly BankTransferMatcherService $matcher,
    ) {}

    public function parse(ParseBankTransferRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['payments.create', 'payments.approve']);

        $dto = ParseBankTransferData::fromRequest($request->validated(), $request->file('statement_csv'));
        $results = $this->matcher->parseAndMatch($business, $dto->statement_csv, $dto->alerts_text);

        return response()->json([
            'credits' => $results,
            'matched_count' => collect($results)->filter(fn (array $r) => $r['match'] !== null)->count(),
        ]);
    }

    public function apply(ApplyBankTransferMatchesRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['payments.create', 'payments.approve']);

        $dto = ApplyBankTransferMatchesData::fromRequest($request->validated());
        $recorded = $this->matcher->applyMatches(
            $business,
            $request->user(),
            $dto->matches,
            $request->ip()
        );

        return response()->json([
            'recorded_count' => count($recorded),
            'payments' => $recorded,
        ], 201);
    }
}
