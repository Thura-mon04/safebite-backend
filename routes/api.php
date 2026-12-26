<?php

use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\FoodLabelController;
use App\Http\Controllers\ReminderSubscriptionController;
use App\Http\Controllers\ReminderTelegramWebhookController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', function (): JsonResponse {
    return response()->json(['status' => 'ok']);
})->name('api.health');

Route::post('/analyze-food-label', [FoodLabelController::class, 'analyze'])->middleware('throttle:food-label-analysis');

Route::post('/feedback', [FeedbackController::class, 'store'])
    ->middleware('throttle:feedback')
    ->name('api.feedback.store');

Route::prefix('reminders')->name('api.reminders.')->group(function (): void {
    Route::post('/subscriptions', [ReminderSubscriptionController::class, 'store'])
        ->middleware('reminder.throttle:create')
        ->name('subscriptions.store');

    Route::post('/telegram/webhook', ReminderTelegramWebhookController::class)
        ->middleware('reminder.throttle:telegram')
        ->name('telegram.webhook');

    Route::post('/email/unsubscribe', [ReminderSubscriptionController::class, 'unsubscribeOneClick'])
        ->middleware('reminder.throttle:verification')
        ->name('email-unsubscribe');

    Route::prefix('/subscriptions/current')
        ->name('subscriptions.current.')
        ->middleware(['reminder.throttle:device', 'reminder.device'])
        ->group(function (): void {
            Route::get('/', [ReminderSubscriptionController::class, 'current'])->name('show');
            Route::patch('/', [ReminderSubscriptionController::class, 'update'])->name('update');
            Route::delete('/', [ReminderSubscriptionController::class, 'destroy'])->name('destroy');
            Route::post('/intake-activity', [ReminderSubscriptionController::class, 'logIntake'])->name('intake-activity');
            Route::post('/verification', [ReminderSubscriptionController::class, 'resendVerification'])->name('verification');
            Route::post('/verification/confirm', [ReminderSubscriptionController::class, 'confirmEmailOtp'])->name('verification.confirm');
            Route::post('/channel', [ReminderSubscriptionController::class, 'changeChannel'])->name('channel');
        });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
