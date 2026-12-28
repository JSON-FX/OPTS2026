<?php

use App\Http\Controllers\PlanningLocalController;
use App\Http\Middleware\AuthenticatePlanningLocal;
use Illuminate\Support\Facades\Route;

Route::prefix('planning-local')->middleware(AuthenticatePlanningLocal::class)->group(function () {
    Route::get('/options', [PlanningLocalController::class, 'options']);
    Route::post('/purchase-requests', [PlanningLocalController::class, 'store']);
    Route::post('/purchase-requests/{key}/reconcile', [PlanningLocalController::class, 'reconcile'])->whereUuid('key');
    Route::post('/purchase-requests/{key}/release', [PlanningLocalController::class, 'release'])->whereUuid('key');
    Route::get('/purchase-requests/{key}', [PlanningLocalController::class, 'show'])->whereUuid('key');
});
