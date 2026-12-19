<?php

use App\Http\Controllers\FoodLabelController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', function (): JsonResponse {
    return response()->json(['status' => 'ok']);
})->name('api.health');

Route::post('/analyze-food-label', [FoodLabelController::class, 'analyze'])->middleware('throttle:food-label-analysis');

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
