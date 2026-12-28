<?php

use Illuminate\Support\Facades\Route;
use Modules\Crm\Http\Controllers\CrmController;
use Modules\Crm\Http\Controllers\SalesOrderController;

Route::middleware(['auth:sanctum', 'verified_api'])->group(function (): void {
    // CRM Pipeline & Sales Orders
    Route::get('/crm/overview', [CrmController::class, 'overview']);
    Route::get('/crm/leads', [CrmController::class, 'indexLeads']);
    Route::get('/crm/leads/{leadId}', [CrmController::class, 'showLead']);
    Route::post('/crm/leads', [CrmController::class, 'storeLead']);
    Route::patch('/crm/leads/{leadId}', [CrmController::class, 'updateLead']);
    Route::delete('/crm/leads/{leadId}', [CrmController::class, 'deleteLead']);
    Route::post('/crm/leads/{leadId}/convert', [CrmController::class, 'convertLeadToCustomer']);
    Route::get('/crm/deals', [CrmController::class, 'indexDeals']);
    Route::get('/crm/deals/{dealId}', [CrmController::class, 'showDeal']);
    Route::post('/crm/deals', [CrmController::class, 'storeDeal']);
    Route::patch('/crm/deals/{dealId}', [CrmController::class, 'updateDeal']);
    Route::delete('/crm/deals/{dealId}', [CrmController::class, 'deleteDeal']);
    Route::get('/crm/activities', [CrmController::class, 'indexActivities']);
    Route::post('/crm/activities', [CrmController::class, 'storeActivity']);
    Route::post('/crm/activities/{activityId}/complete', [CrmController::class, 'completeActivity']);
    Route::get('/crm/customers/{customer}/statement', [CrmController::class, 'customerStatement']);

    Route::get('/sales-orders', [SalesOrderController::class, 'index']);
    Route::post('/sales-orders', [SalesOrderController::class, 'store']);
    Route::get('/sales-orders/{id}', [SalesOrderController::class, 'show']);
    Route::post('/sales-orders/{id}/confirm', [SalesOrderController::class, 'confirm']);
    Route::post('/sales-orders/{id}/cancel', [SalesOrderController::class, 'cancel']);
    Route::post('/sales-orders/{id}/fulfil', [SalesOrderController::class, 'fulfil']);
    Route::post('/sales-orders/{id}/convert-to-invoice', [SalesOrderController::class, 'convertToInvoice']);
});
