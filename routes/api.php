<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Each endpoint has its own rate limit (the last throttle argument): without
// it, all of them share one counter per IP, and Cloud Scheduler calls them all
// from the same IP

Route::get('/updated-information/fetch', [App\Http\Controllers\UpdatedInformationController::class, 'fetch'])
    ->middleware('throttle:1,1,updated-information');

Route::get('/schedule/fetch', [App\Http\Controllers\ScheduleController::class, 'fetch'])
    ->middleware('throttle:1,1,schedule');

// Called every minute, a little slack for the scheduler's jitter
Route::get('/reminders/send', [App\Http\Controllers\ReminderController::class, 'send'])
    ->middleware('throttle:2,1,reminders');

Route::post('/telegram/{token}/webhook', WebhookController::class)
    ->withoutMiddleware('throttle');
