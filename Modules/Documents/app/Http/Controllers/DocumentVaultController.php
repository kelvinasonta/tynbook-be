<?php

namespace Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Documents\Data\StoreDocumentVaultData;
use Modules\Documents\Http\Requests\AttachDocumentsRequest;
use Modules\Documents\Http\Requests\BulkDeleteDocumentsRequest;
use Modules\Documents\Http\Requests\EmptyVaultRequest;
use Modules\Documents\Http\Requests\StoreDocumentVaultRequest;
use Modules\Documents\Services\DocumentVaultService;
use Modules\Shared\Http\Controllers\Concerns\ResolvesBusiness;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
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
        $entityType = is_string($request->query('entity_type')) ? $request->query('entity_type') : null;
        $rawEntityId = $request->query('entity_id');
        $resolvedEntityId = $this->vaultService->resolveEntityId(
            $business,
            $entityType,
            is_string($rawEntityId) || is_int($rawEntityId) ? $rawEntityId : null,
            false,
        );

        return response()->json(
            $this->vaultService->listForBusiness(
                $business,
                is_string($folder) ? $folder : null,
                $entityType,
                $resolvedEntityId,
                (string) $request->query('search', ''),
            )
        );
    }

    public function store(StoreDocumentVaultRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.create');

        $validated = $request->validated();
        if (isset($validated['entity_id'])) {
            $validated['entity_id'] = $this->vaultService->resolveEntityId(
                $business,
                isset($validated['entity_type']) ? (string) $validated['entity_type'] : null,
                (string) $validated['entity_id'],
                true,
            );
        }

        $document = $this->vaultService->upload(
            $business,
            $request->user(),
            StoreDocumentVaultData::fromRequest($validated),
            $request->ip()
        );

        return response()->json(['document' => $document], 201);
    }

    public function download(Request $request, int $documentId): StreamedResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.view');

        return $this->vaultService->downloadResponse($business, $documentId);
    }

    public function destroy(Request $request, int $documentId): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.delete');

        $this->vaultService->delete($business, $documentId, $request->user(), $request->ip());

        return response()->json(['message' => 'Document deleted.']);
    }

    public function bulkDestroy(BulkDeleteDocumentsRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.delete');

        $deletedCount = $this->vaultService->bulkDelete(
            $business,
            $request->validated('ids', []),
            $request->user(),
            $request->ip()
        );

        return response()->json([
            'message' => "{$deletedCount} document(s) deleted.",
            'deleted_count' => $deletedCount,
        ]);
    }

    public function empty(EmptyVaultRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.delete');

        $deletedCount = $this->vaultService->emptyVault($business, $request->user(), $request->ip());

        return response()->json([
            'message' => "Document vault emptied ({$deletedCount} document(s) removed).",
            'deleted_count' => $deletedCount,
        ]);
    }

    public function attach(AttachDocumentsRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.create');

        $documents = $this->vaultService->attachToEntity(
            $business,
            $request->validated('document_ids', []),
            (string) $request->validated('entity_type'),
            (string) $request->validated('entity_id'),
        );

        return response()->json([
            'documents' => $documents,
        ]);
    }

    public function exportAll(Request $request): BinaryFileResponse
    {
        $business = $this->business($request);
        $this->authorizeModule($business, 'documents');
        $this->authorizePermission($request, $business, 'documents.view');

        return $this->vaultService->exportAllResponse($business, $request->user(), $request->ip());
    }
}
