<?php

use Illuminate\Support\Facades\Route;
use Modules\Blog\Http\Controllers\AdminBlogController;
use Modules\Blog\Http\Controllers\PublicBlogController;

Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/public/blog', [PublicBlogController::class, 'index']);
    Route::get('/public/blog/{slug}', [PublicBlogController::class, 'show']);
});

Route::prefix('admin')
    ->middleware(['auth:sanctum', 'verified_api', 'super_admin'])
    ->group(function (): void {
        Route::get('/blog-posts', [AdminBlogController::class, 'index']);
        Route::post('/blog-posts', [AdminBlogController::class, 'store']);
        Route::put('/blog-posts/{blogPost}', [AdminBlogController::class, 'update']);
        Route::delete('/blog-posts/{blogPost}', [AdminBlogController::class, 'destroy']);
        Route::post('/blog-posts/seed-starters', [AdminBlogController::class, 'seedStarters']);
    });
