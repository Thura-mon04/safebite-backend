<?php

use App\Http\Controllers\ReminderSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/healthz', function () {
    return response()->json(['status' => 'ok']);
})->name('healthz');

Route::get('/reminders/email/verify', [ReminderSubscriptionController::class, 'showEmailVerification'])
    ->middleware('reminder.throttle:verification')
    ->name('reminders.email-verification.show');

Route::post('/reminders/email/verify', [ReminderSubscriptionController::class, 'confirmEmailVerification'])
    ->middleware('reminder.throttle:verification')
    ->name('reminders.email-verification.confirm');

Route::get('/reminders/email/unsubscribe', [ReminderSubscriptionController::class, 'showEmailUnsubscribe'])
    ->middleware('reminder.throttle:verification')
    ->name('reminders.email-unsubscribe.show');

Route::post('/reminders/email/unsubscribe', [ReminderSubscriptionController::class, 'confirmEmailUnsubscribe'])
    ->middleware('reminder.throttle:verification')
    ->name('reminders.email-unsubscribe.confirm');
