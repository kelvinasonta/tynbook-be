<?php

namespace Modules\Documents\Http\Controllers;

use Modules\Documents\Actions\DeleteCompanyDocumentAction;
use Modules\Documents\Actions\UploadCompanyDocumentAction;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use Modules\Documents\Http\Requests\StoreDocumentVaultRequest;
use Modules\Documents\Services\DocumentVaultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentVaultController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly DocumentVaultService $vaultService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.view');

        $folder = $request->query('folder');
        $entityType = $request->query('entity_type');
        $entityId = $request->query('entity_id');

        return response()->json(
            $this->vaultService->listForBusiness(
                is_string($folder) ? $folder : null,
                is_string($entityType) ? $entityType : null,
                $entityId !== null && $entityId !== '' ? (int) $entityId : null,
                (string) $request->query('search', ''),
            )
        );
    }

    public function store(StoreDocumentVaultRequest $request, UploadCompanyDocumentAction $action): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.create');

        $document = $action->execute($business, $request->user(), $request->validated(), $request->ip());

        return response()->json(['document' => $document], 201);
    }

    public function download(Request $request, int $documentId): StreamedResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.view');

        return $this->vaultService->downloadResponse($business, $documentId);
    }

    public function destroy(
        Request $request,
        int $documentId,
        DeleteCompanyDocumentAction $action,
    ): JsonResponse {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.delete');

        $action->execute($business, $documentId, $request->user(), $request->ip());

        return response()->json(['message' => 'Document deleted.']);
    }
}
