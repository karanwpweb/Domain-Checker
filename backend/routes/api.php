<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BulkJobController;
use App\Http\Controllers\Api\DomainCheckController;
use App\Http\Controllers\Api\ManualReviewController;
use App\Http\Controllers\Api\RestrictedCategoryController;
use App\Http\Controllers\Api\SettingsController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);

    Route::get('/domain-checks', [DomainCheckController::class, 'index']);
    Route::get('/domain-checks/{domainCheck}', [DomainCheckController::class, 'show']);

    Route::get('/settings', [SettingsController::class, 'show']);
    Route::get('/bulk-jobs/sample', [BulkJobController::class, 'sample']);
    Route::get('/bulk-jobs', [BulkJobController::class, 'index']);
    Route::get('/bulk-jobs/{bulkJob}', [BulkJobController::class, 'show']);

    // spec §22: Viewer role has no check-creation or review rights.
    Route::middleware('role:Admin|SEO Team Member')->group(function () {
        Route::post('/domain-checks', [DomainCheckController::class, 'store']);

        Route::post('/bulk-jobs', [BulkJobController::class, 'store']);
        Route::post('/bulk-jobs/{bulkJob}/cancel', [BulkJobController::class, 'cancel']);

        Route::get('/review-queue', [ManualReviewController::class, 'index']);
        Route::post('/domain-checks/{domainCheck}/review', [ManualReviewController::class, 'store']);
    });

    // spec §22: Settings (thresholds, restricted categories, API keys) are Admin-only.
    Route::middleware('role:Admin')->group(function () {
        Route::put('/settings', [SettingsController::class, 'update']);
        Route::post('/settings/api-credits', [SettingsController::class, 'checkApiCredits']);

        // Restricted categories and their match terms (spec §11).
        Route::get('/restricted-categories', [RestrictedCategoryController::class, 'index']);
        Route::post('/restricted-categories', [RestrictedCategoryController::class, 'store']);
        Route::patch('/restricted-categories/{restrictedCategory}', [RestrictedCategoryController::class, 'update']);
        Route::delete('/restricted-categories/{restrictedCategory}', [RestrictedCategoryController::class, 'destroy']);
        Route::post('/restricted-categories/{restrictedCategory}/terms', [RestrictedCategoryController::class, 'storeKeyword']);
        Route::delete('/restricted-terms/{restrictedKeyword}', [RestrictedCategoryController::class, 'destroyKeyword']);
    });
});
