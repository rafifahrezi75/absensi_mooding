<?php

use App\Http\Controllers\Api\AttendanceExportController;
use App\Http\Controllers\Api\FaceEngineProxyController;
use App\Http\Controllers\Api\HrdController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\Api\KioskController;
use App\Http\Controllers\Api\MasterDataController;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::any('/face-engine/{path?}', [FaceEngineProxyController::class, 'proxy'])->where('path', '.*');

Route::prefix('integrations/face-attendance')->middleware('hmac')->group(function () {
    Route::get('/heartbeat', [IntegrationController::class, 'heartbeat']);
    Route::get('/master-sync', [IntegrationController::class, 'masterSync']);
    Route::post('/events', [IntegrationController::class, 'events']);
});

Route::prefix('kiosk')->group(function () {
    Route::get('/master-status', [KioskController::class, 'masterStatus'])->middleware('throttle:30,1');
    Route::post('/master-sync', [KioskController::class, 'syncMaster'])->middleware('throttle:6,1');
    Route::get('/config', [KioskController::class, 'config']);
    Route::post('/auth-verify', [KioskController::class, 'verifyHrdPin'])
        ->middleware([StartSession::class, 'throttle:10,1']);
    Route::get('/employees-cache', [KioskController::class, 'employeesCache']);
    Route::post('/attendance-tap', [KioskController::class, 'recordTap']);
    Route::post('/fallback-tap', [KioskController::class, 'recordFallbackTap'])->middleware('throttle:10,1');
});

Route::prefix('hrd')->middleware([StartSession::class])->group(function () {
    Route::post('/login', [HrdController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('hrd.auth')->group(function () {
        Route::post('/logout', [HrdController::class, 'logout']);
        Route::get('/me', [HrdController::class, 'me']);
        Route::get('/dashboard', [HrdController::class, 'dashboard']);
        Route::get('/employees', [HrdController::class, 'employees']);
        Route::get('/employees/{id}', [HrdController::class, 'showEmployee']);
        Route::put('/employees/{employee}/assignment', [MasterDataController::class, 'assignEmployee']);
        Route::post('/employees/{id}/upload-profile-photo', [HrdController::class, 'uploadProfilePhoto']);
        Route::delete('/employees/{id}/profile-photo', [HrdController::class, 'deleteProfilePhoto']);
        Route::post('/employees/{id}/enroll-face', [HrdController::class, 'enrollFace']);
        Route::delete('/employees/{id}/face-embeddings/{embeddingId}', [HrdController::class, 'deleteFaceEmbedding']);
        Route::delete('/employees/{id}/face-packets', [HrdController::class, 'deleteFacePacket']);
        Route::post('/employees/{id}/reset-pin', [HrdController::class, 'resetPin']);
        Route::get('/logs', [HrdController::class, 'logs']);
        Route::get('/logs-export', AttendanceExportController::class);
        Route::get('/logs/{id}', [HrdController::class, 'showLog']);
        Route::post('/logs/{id}/retry', [HrdController::class, 'retrySync']);
        Route::post('/sync-queue', [HrdController::class, 'syncQueue']);
        Route::post('/sync-master', [HrdController::class, 'syncMaster']);
        Route::get('/settings', [HrdController::class, 'settings']);
        Route::match(['put', 'post'], '/settings', [HrdController::class, 'settings']);
        Route::get('/master-data', [MasterDataController::class, 'index']);
        Route::post('/master-data/shifts', [MasterDataController::class, 'storeShift']);
        Route::put('/master-data/shifts/{shiftSnapshot}', [MasterDataController::class, 'updateShift']);
        Route::delete('/master-data/shifts/{shiftSnapshot}', [MasterDataController::class, 'destroyShift']);
        Route::post('/master-data/entities', [MasterDataController::class, 'storeEntity']);
        Route::put('/master-data/entities/{businessEntity}', [MasterDataController::class, 'updateEntity']);
        Route::delete('/master-data/entities/{businessEntity}', [MasterDataController::class, 'destroyEntity']);
    });
});

Route::post('/integrations/face-attendance/master-changed', [\App\Http\Controllers\Api\MasterWebhookController::class, 'receive'])->middleware('throttle:120,1');
