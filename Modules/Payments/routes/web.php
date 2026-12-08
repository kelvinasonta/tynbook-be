<?php

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\PaymentsController;

Route::resource('payments', PaymentsController::class)->names('payments');
