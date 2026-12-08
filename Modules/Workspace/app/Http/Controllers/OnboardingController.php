<?php

namespace Modules\Workspace\Http\Controllers;

use Modules\Workspace\Actions\CompleteOnboardingAction;
use Modules\Workspace\Actions\DismissOnboardingAction;
use Modules\Workspace\Actions\UpdateOnboardingStepAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Workspace\Http\Requests\UpdateOnboardingStepRequest;
use Modules\Workspace\Services\OnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class OnboardingController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly OnboardingService $onboardingService,
    ) {}

    /**
     * @return array<int, array{code: string, symbol: string, label: string}>
     */
    public static function supportedCurrencies(): array
    {
        return OnboardingService::supportedCurrencies();
    }

    public function status(Request $request): JsonResponse
    {
        $business = $this->business($request);

        return response()->json($this->onboardingService->statusPayload($business));
    }

    public function updateStep(
        UpdateOnboardingStepRequest $request,
        UpdateOnboardingStepAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.edit', 'settings.manage']);

        $step = (string) $request->input('step', '');
        if ($step === 'templates') {
            $this->authorizePermission($request, $business, 'templates.edit');
        }

        try {
            $fresh = $action->execute(
                $business,
                $request->user(),
                $step,
                $request->validated(),
                $request->integer('wizard_step', $business->onboarding_step ?: 1),
                $request->ip(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $payload = $this->onboardingService->buildPayload($fresh);
        $payload['organizations'] = $this->userOrganizationsPayload($request->user(), $fresh);

        return response()->json($payload);
    }

    public function complete(Request $request, CompleteOnboardingAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.edit', 'settings.manage']);

        $fresh = $action->execute($business, $request->user(), $request->ip());

        $payload = $this->onboardingService->buildPayload($fresh);
        $payload['organizations'] = $this->userOrganizationsPayload($request->user(), $fresh);

        return response()->json($payload);
    }

    public function dismiss(Request $request, DismissOnboardingAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeAnyPermission($request, $business, ['settings.edit', 'settings.manage']);

        $fresh = $action->execute($business);

        $payload = $this->onboardingService->buildPayload($fresh);
        $payload['organizations'] = $this->userOrganizationsPayload($request->user(), $fresh);

        return response()->json($payload);
    }
}
