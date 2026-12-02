<?php

namespace App\Http\Controllers;

use App\Helpers\ReminderSender;
use Illuminate\Http\JsonResponse;
use Telegram\Bot\Exceptions\TelegramSDKException;

class ReminderController extends Controller
{
    /**
     * Send the reminders about scheduled outages that are due now (meant to
     * be called every minute by Cloud Scheduler).
     *
     * @param ReminderSender $sender
     *
     * @return JsonResponse
     * @throws TelegramSDKException
     */
    public function send(ReminderSender $sender): JsonResponse
    {
        return response()->json([
            'sent' => $sender->send(),
            'success' => true,
            'message' => 'OK',
        ]);
    }
}
