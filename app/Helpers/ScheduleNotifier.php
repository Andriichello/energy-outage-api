<?php

namespace App\Helpers;

use App\Models\Chat;
use App\Models\ScheduleImage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Telegram\Bot\Exceptions\TelegramSDKException;

/**
 * Class ScheduleNotifier.
 *
 * Tells users about new schedules of their groups, and the admins (see the
 * `services.telegram.admins` config) about schedules that couldn't be parsed.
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
     * Send the parsed schedule to the users with selected groups.
     *
     * Schedules of past days aren't sent. A schedule replacing an earlier one
     * of the same day is sent only to the users whose groups it changes.
     * Users without groups get nothing (they can see all groups' schedule with
     * the bot's button).
     *
     * @param ScheduleImage $image
     * @param Carbon|null $now
     *
     * @return int Number of messages sent.
     * @throws TelegramSDKException
     */
    public function notifyUsers(ScheduleImage $image, ?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $today = $now->copy()->setTimezone(GroupHelper::TIMEZONE)->toDateString();

        if (!$image->isParsed() || $image->date->toDateString() < $today) {
            return 0;
        }

        $previous = $image->previousParsed();
        $messages = [];
        $sent = 0;

        User::query()
            ->whereNotNull('unique_id')
            ->whereHas('chats')
            ->each(function (User $user) use ($image, $previous, $now, &$messages, &$sent) {
                $groups = array_values(array_intersect(GroupHelper::AVAILABLE_GROUPS, $user->interested_groups ?? []));

                if (empty($groups)) {
                    return;
                }

                if ($previous && !$this->changes($image, $previous, $groups)) {
                    return;
                }

                /** @var Chat|null $chat */
                $chat = $user->chats()->latest()->first();

                $messages[$key = implode(',', $groups)] ??= MessageComposer::scheduleNotification(
                    $image,
                    $previous,
                    $groups,
                    $now
                );

                $this->sender->send([
                    ...$messages[$key],
                    'chat_id' => $chat->unique_id,
                    // Silent (no sound or vibration) if the user chose so
                    'disable_notification' => (bool) $user->notify_silently,
                ]);

                $sent++;
            });

        return $sent;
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

    /**
     * Check if the image changes the schedule of any of the given groups.
     *
     * @param ScheduleImage $image
     * @param ScheduleImage $previous
     * @param string[] $groups
     *
     * @return bool
     */
    protected function changes(ScheduleImage $image, ScheduleImage $previous, array $groups): bool
    {
        foreach ($groups as $group) {
            if (($image->slots[$group] ?? null) !== ($previous->slots[$group] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
