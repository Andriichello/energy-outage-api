<?php

namespace App\Helpers;

use App\Models\Chat;
use Bugsnag\BugsnagLaravel\Facades\Bugsnag;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramResponseException;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\Laravel\Facades\Telegram;
use Telegram\Bot\Objects\Message as TelegramMessage;

/**
 * Class TelegramSender.
 *
 * Sends messages via the (first configured) bot, like the webhook controller
 * and the updated information observer do.
 */
class TelegramSender
{
    /**
     * Telegram Bot API instance to send via.
     *
     * @var Api|null
     */
    protected ?Api $api = null;

    /**
     * Send the given message. Failures are reported to Bugsnag, and the chat
     * is deleted if the user blocked the bot.
     *
     * @param array $message
     *
     * @return TelegramMessage|null
     * @throws TelegramSDKException
     */
    public function send(array $message): ?TelegramMessage
    {
        try {
            return $this->api()->sendMessage($message);
        } catch (TelegramResponseException $e) {
            Bugsnag::leaveBreadcrumb('Sending Telegram message', 'manual', $message);
            Bugsnag::notifyException($e);

            if ($e->getMessage() === 'Forbidden: bot was blocked by the user') {
                Chat::query()
                    ->where('unique_id', $message['chat_id'])
                    ->delete();
            }
        }

        return null;
    }

    /**
     * Resolve Telegram Bot API instance to send via.
     *
     * @return Api
     * @throws TelegramSDKException
     */
    protected function api(): Api
    {
        return $this->api ??= Telegram::bot(array_key_first(BotHelper::botConfigs()));
    }
}
