<?php

use App\Http\Controllers\PublicSeoController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::withoutMiddleware('web')->group(function () {
    Route::get('/sitemap.xml', [PublicSeoController::class, 'sitemap']);
    Route::get('/robots.txt', [PublicSeoController::class, 'robots']);
    Route::get('/seo-shell', [PublicSeoController::class, 'shell']);
});
