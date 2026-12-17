<?php

namespace Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Documents\Data\DocumentTemplateData;
use Modules\Documents\Data\PreviewDocumentTemplateData;
use Modules\Documents\Http\Requests\PreviewDocumentTemplateRequest;
use Modules\Documents\Http\Requests\StoreDocumentTemplateRequest;
use Modules\Documents\Http\Requests\UpdateDocumentTemplateRequest;
use Modules\Documents\Services\DocumentTemplateManagementService;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;

class DocumentTemplateController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly DocumentTemplateManagementService $templateService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.view');

        $type = $request->query('type');

        return response()->json(
            $this->templateService->listForBusiness($business, is_string($type) ? $type : null)
        );
    }

    public function store(StoreDocumentTemplateRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.create');

        $template = $this->templateService->create(
            $business,
            $request->user(),
            DocumentTemplateData::fromRequest($request->validated()),
            $request->ip()
        );

        return response()->json(['template' => $template], 201);
    }

    public function show(Request $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json(['template' => $template]);
    }

    public function update(UpdateDocumentTemplateRequest $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.edit');

        $fresh = $this->templateService->update(
            $business,
            $template,
            $request->user(),
            DocumentTemplateData::fromRequest($request->validated()),
            $request->ip()
        );

        return response()->json(['template' => $fresh]);
    }

    public function duplicate(Request $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.create');

        $copy = $this->templateService->duplicate($business, $template, $request->user(), $request->ip());

        return response()->json(['template' => $copy], 201);
    }

    public function setDefault(Request $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.edit');

        $updated = $this->templateService->setDefault($business, $template, $request->user(), $request->ip());

        return response()->json(['template' => $updated]);
    }

    public function preview(PreviewDocumentTemplateRequest $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json(
            $this->templateService->preview(
                $business,
                $template,
                PreviewDocumentTemplateData::fromRequest($request->validated()),
            )
        );
    }

    public function destroy(Request $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.delete');

        try {
            $this->templateService->delete($business, $template, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Template deleted.']);
    }
}
