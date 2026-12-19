<?php

use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\MembershipPlanController;
use App\Http\Controllers\Api\MidtransWebhookController;
use App\Http\Controllers\Api\V1\MahasiswaController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::apiResource('mahasiswa', MahasiswaController::class);
});

Route::get('/mahasiswa', [MembershipController::class, 'mahasiswaIndex']);
Route::get('/membership-plans', [MembershipPlanController::class, 'index']);
Route::post('/memberships', [MembershipController::class, 'store']);
Route::get('/memberships/{membership}', [MembershipController::class, 'show']);
Route::post('/memberships/{membership}/snap', [MembershipController::class, 'createSnapTransaction']);
Route::post('/webhooks/midtrans', [MidtransWebhookController::class, 'handle']);
