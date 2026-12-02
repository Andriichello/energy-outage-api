<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/updated-information/fetch', [App\Http\Controllers\UpdatedInformationController::class, 'fetch'])
    ->middleware('throttle:1,1');

Route::get('/schedule/fetch', [App\Http\Controllers\ScheduleController::class, 'fetch'])
    ->middleware('throttle:1,1');

// Called every minute, a little slack for the scheduler's jitter
Route::get('/reminders/send', [App\Http\Controllers\ReminderController::class, 'send'])
    ->middleware('throttle:2,1');

Route::post('/telegram/{token}/webhook', WebhookController::class)
    ->withoutMiddleware('throttle');
