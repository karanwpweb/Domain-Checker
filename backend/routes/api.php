<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DomainCheckController;
use App\Http\Controllers\Api\ManualReviewController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);

    Route::get('/domain-checks', [DomainCheckController::class, 'index']);
    Route::get('/domain-checks/{domainCheck}', [DomainCheckController::class, 'show']);

    // spec §22: Viewer role has no check-creation or review rights.
    Route::middleware('role:Admin|SEO Team Member')->group(function () {
        Route::post('/domain-checks', [DomainCheckController::class, 'store']);

        Route::get('/review-queue', [ManualReviewController::class, 'index']);
        Route::post('/domain-checks/{domainCheck}/review', [ManualReviewController::class, 'store']);
    });
});
