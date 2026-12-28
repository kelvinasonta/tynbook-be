<?php

namespace Modules\Assistant\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Assistant\Data\CopilotWebMessageData;
use Modules\Assistant\Http\Requests\SendCopilotMessageRequest;
use Modules\Assistant\Services\CopilotOrchestratorService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Modules\Shared\Services\FeatureFlagService;

class CopilotController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly CopilotOrchestratorService $copilot,
        private readonly FeatureFlagService $featureFlags,
    ) {}

    public function show(Request $request): JsonResponse
    {
        if (! $this->featureFlags->isEnabled('copilot')) {
            return response()->json(['message' => 'Assistant is currently disabled.'], 403);
        }

        $business = $this->business($request);

        return response()->json($this->copilot->getWebThread($request->user(), $business));
    }

    public function message(SendCopilotMessageRequest $request): JsonResponse
    {
        if (! $this->featureFlags->isEnabled('copilot')) {
            return response()->json(['message' => 'Assistant is currently disabled.'], 403);
        }

        $business = $this->business($request);

        try {
            $result = $this->copilot->processWebMessage(
                $request->user(),
                $business,
                CopilotWebMessageData::fromRequest($request),
            );
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function reset(Request $request): JsonResponse
    {
        if (! $this->featureFlags->isEnabled('copilot')) {
            return response()->json(['message' => 'Assistant is currently disabled.'], 403);
        }

        $business = $this->business($request);
        $this->copilot->resetWebThread($request->user(), $business);

        return response()->json($this->copilot->getWebThread($request->user(), $business));
    }
}
