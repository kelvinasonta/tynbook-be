<?php

use Illuminate\Support\Facades\Route;
use Modules\Documents\Http\Controllers\DocumentTemplateController;
use Modules\Documents\Http\Controllers\DocumentVaultController;
use Modules\Documents\Http\Controllers\SupportTicketController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    Route::get('/templates', [DocumentTemplateController::class, 'index']);
    Route::post('/templates', [DocumentTemplateController::class, 'store']);
    Route::get('/templates/{template}', [DocumentTemplateController::class, 'show']);
    Route::put('/templates/{template}', [DocumentTemplateController::class, 'update']);
    Route::delete('/templates/{template}', [DocumentTemplateController::class, 'destroy']);
    Route::post('/templates/{template}/duplicate', [DocumentTemplateController::class, 'duplicate']);
    Route::post('/templates/{template}/set-default', [DocumentTemplateController::class, 'setDefault']);
    Route::post('/templates/{template}/preview', [DocumentTemplateController::class, 'preview']);

    Route::get('/documents', [DocumentVaultController::class, 'index']);
    Route::post('/documents', [DocumentVaultController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/documents/attach', [DocumentVaultController::class, 'attach']);
    Route::get('/documents/export-all', [DocumentVaultController::class, 'exportAll'])->middleware('throttle:10,1');
    Route::post('/documents/bulk-delete', [DocumentVaultController::class, 'bulkDestroy']);
    Route::delete('/documents/empty', [DocumentVaultController::class, 'empty']);
    Route::get('/documents/{documentId}/download', [DocumentVaultController::class, 'download']);
    Route::delete('/documents/{documentId}', [DocumentVaultController::class, 'destroy']);

    Route::get('/support-tickets', [SupportTicketController::class, 'index']);
    Route::post('/support-tickets', [SupportTicketController::class, 'store']);
    Route::get('/support-tickets/{ticket}', [SupportTicketController::class, 'show']);
    Route::post('/support-tickets/{ticket}/reply', [SupportTicketController::class, 'reply']);
});
