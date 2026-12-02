<?php

namespace App\Helpers;

use App\Models\User;
use Telegram\Bot\Exceptions\TelegramSDKException;

/**
 * Class ScheduleNotifier.
 *
 * Alerts the admins (see the `services.telegram.admins` config) about
 * schedules that couldn't be parsed. Users aren't notified about schedules,
 * they look them up with the bot's button (and get reminders, see
 * `ReminderSender`).
 */
class ScheduleNotifier
{
    /**
     * @param TelegramSender $sender
     */
    public function __construct(protected TelegramSender $sender)
    {
        //
    }

    /**
     * Send a plain text message to the admins, with a large preview of the
     * given image below it (otherwise without link previews).
     *
     * @param string $text
     * @param string|null $imageUrl
     *
     * @return int Number of messages sent.
     * @throws TelegramSDKException
     */
    public function alertAdmins(string $text, ?string $imageUrl = null): int
    {
        $chatIds = $this->adminChatIds();

        $preview = $imageUrl === null
            ? ['is_disabled' => true]
            : ['url' => $imageUrl, 'prefer_large_media' => true];

        foreach ($chatIds as $chatId) {
            $this->sender->send([
                'chat_id' => $chatId,
                'text' => $text,
                'link_preview_options' => json_encode($preview),
            ]);
        }

        return count($chatIds);
    }

    /**
     * Resolve the admins' chat ids from the `services.telegram.admins` config:
     * numeric chat ids as they are, usernames (with or without "@") through
     * the users who started the bot.
     *
     * @return int[]
     */
    public function adminChatIds(): array
    {
        $chatIds = [];

        foreach (config('services.telegram.admins', []) as $admin) {
            $admin = ltrim(trim($admin), '@');

            if ($admin === '') {
                continue;
            }

            if (ctype_digit($admin)) {
                $chatIds[] = (int) $admin;

                continue;
            }

            $user = User::query()
                ->whereRaw('lower(username) = ?', [mb_strtolower($admin)])
                ->whereHas('chats')
                ->first();

            $chatId = $user?->chats()->latest()->first()?->unique_id;

            if ($chatId !== null) {
                $chatIds[] = (int) $chatId;
            }
        }

        return array_values(array_unique($chatIds));
    }
}
