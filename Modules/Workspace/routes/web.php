<?php

use Illuminate\Support\Facades\Route;
use Modules\Workspace\Http\Controllers\WorkspaceController;

Route::resource('workspaces', WorkspaceController::class)->names('workspace');
