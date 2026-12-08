<?php

use Illuminate\Support\Facades\Route;
use Modules\Documents\Http\Controllers\DocumentsController;

Route::resource('documents', DocumentsController::class)->names('documents');
