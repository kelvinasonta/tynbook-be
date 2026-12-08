<?php

use Illuminate\Support\Facades\Route;
use Modules\Subscription\Http\Controllers\SubscriptionController;

Route::resource('subscriptions', SubscriptionController::class)->names('subscription');
