<?php

namespace Modules\Documents\Http\Controllers;

use Modules\Documents\Actions\CreateDocumentTemplateAction;
use Modules\Documents\Actions\DeleteDocumentTemplateAction;
use Modules\Documents\Actions\DuplicateDocumentTemplateAction;
use Modules\Documents\Actions\SetDefaultDocumentTemplateAction;
use Modules\Documents\Actions\UpdateDocumentTemplateAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Documents\Http\Requests\StoreDocumentTemplateRequest;
use Modules\Documents\Http\Requests\UpdateDocumentTemplateRequest;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Invoicing\Models\Invoice;
use Modules\Documents\Services\DocumentTemplateManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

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

    public function store(StoreDocumentTemplateRequest $request, CreateDocumentTemplateAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizePermission($request, $business, 'templates.create');

        $template = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['template' => $template], 201);
    }

    public function show(Request $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.view');

        return response()->json(['template' => $template]);
    }

    public function update(
        UpdateDocumentTemplateRequest $request,
        DocumentTemplate $template,
        UpdateDocumentTemplateAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.edit');

        $fresh = $action->execute($business, $template, $request->user(), $request->validated(), $request->ip());

        return response()->json(['template' => $fresh]);
    }

    public function duplicate(
        Request $request,
        DocumentTemplate $template,
        DuplicateDocumentTemplateAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.create');

        $copy = $action->execute($business, $template, $request->user(), $request->ip());

        return response()->json(['template' => $copy], 201);
    }

    public function setDefault(
        Request $request,
        DocumentTemplate $template,
        SetDefaultDocumentTemplateAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.edit');

        $updated = $action->execute($business, $template, $request->user(), $request->ip());

        return response()->json(['template' => $updated]);
    }

    public function preview(Request $request, DocumentTemplate $template): JsonResponse
    {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.view');

        $invoice = null;
        if ($request->filled('invoice_id')) {
            $invoice = Invoice::findOrFail($request->integer('invoice_id'));
            $this->assertBelongsToBusiness($invoice->business_id, $business);
        }

        return response()->json(
            $this->templateService->preview(
                $business,
                $template,
                $invoice,
                $request->has('email_subject') ? (string) $request->input('email_subject') : null,
                $request->has('body_template') ? (string) $request->input('body_template') : null,
            )
        );
    }

    public function destroy(
        Request $request,
        DocumentTemplate $template,
        DeleteDocumentTemplateAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->assertBelongsToBusiness($template->business_id, $business);
        $this->authorizePermission($request, $business, 'templates.delete');

        try {
            $action->execute($business, $template, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Template deleted.']);
    }
}
