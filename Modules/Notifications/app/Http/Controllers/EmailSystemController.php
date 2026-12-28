<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Notifications\Actions\SendCustomEmailAction;
use Modules\Notifications\Data\PreviewEmailTemplateData;
use Modules\Notifications\Data\SendCustomEmailData;
use Modules\Notifications\Data\SendTestEmailData;
use Modules\Notifications\Data\UpsertEmailTemplateData;
use Modules\Notifications\Http\Requests\PreviewEmailTemplateRequest;
use Modules\Notifications\Http\Requests\SendCustomEmailRequest;
use Modules\Notifications\Http\Requests\SendTestEmailRequest;
use Modules\Notifications\Http\Requests\UpsertEmailTemplateRequest;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EmailSystemController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly EmailTemplateService $emailTemplates,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json([
            'templates' => $this->emailTemplates->listForBusiness($business->id),
        ]);
    }

    public function upsert(UpsertEmailTemplateRequest $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.edit');

        return response()->json([
            'template' => $this->emailTemplates->upsertForWorkspace(
                $business->id,
                $request->user()->id,
                $slug,
                UpsertEmailTemplateData::fromRequest($request->validated()),
            ),
        ]);
    }

    public function reset(Request $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.edit');

        return response()->json([
            'template' => $this->emailTemplates->resetForWorkspace($business->id, $slug),
        ]);
    }

    public function preview(PreviewEmailTemplateRequest $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json(
            $this->emailTemplates->previewForWorkspace(
                $business->id,
                $business->name,
                $request->user()->name,
                $slug,
                PreviewEmailTemplateData::fromRequest($request->validated()),
            )
        );
    }

    public function sendTest(SendTestEmailRequest $request, string $slug): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.send');

        $log = $this->emailTemplates->sendTestForWorkspace(
            $business->id,
            $business->name,
            $request->user()->id,
            $request->user()->name,
            $request->user()->email,
            $slug,
            SendTestEmailData::fromRequest($request->validated()),
        );

        return response()->json(['log' => $log]);
    }

    public function sendCustom(SendCustomEmailRequest $request, SendCustomEmailAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.send');

        try {
            $result = $action->execute(
                $business,
                $request->user(),
                SendCustomEmailData::fromRequest($request->validated()),
                $request->ip(),
            );
        } catch (NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function logs(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json([
            'logs' => $this->emailTemplates->queries()->latestLogsForBusiness($business->id),
        ]);
    }
}
