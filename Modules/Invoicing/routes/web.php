<?php

use Illuminate\Support\Facades\Route;
use Modules\Invoicing\Http\Controllers\InvoicingController;

Route::resource('invoicings', InvoicingController::class)->names('invoicing');
