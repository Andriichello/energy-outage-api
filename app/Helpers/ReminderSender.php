<?php

namespace App\Helpers;

use App\Models\Chat;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Telegram\Bot\Exceptions\TelegramSDKException;

/**
 * Class ReminderSender.
 *
 * Reminds users about the scheduled outages of their groups (the upcoming
 * switches of `GroupTimeline`) the chosen number of minutes before them (see
 * `User::$reminders`). Meant to run every minute.
 */
class ReminderSender
{
    /**
     * How late (in minutes) a reminder may still be sent, e.g. if a run was
     * missed. Older reminders are skipped.
     *
     * @var int
     */
    public const GRACE = 5;

    /**
     * How long (in days) sent reminders are kept to avoid sending them again.
     *
     * @var int
     */
    public const KEEP_DAYS = 2;

    /**
     * @param TelegramSender $sender
     */
    public function __construct(protected TelegramSender $sender)
    {
        //
    }

    /**
     * Send the reminders that are due now: one message per user, reminder and
     * outage time (listing the user's groups turned off then).
     *
     * Each reminder is claimed in `sent_reminders` before it's sent, so
     * overlapping runs don't send it twice.
     *
     * @param Carbon|null $now
     *
     * @return int Number of messages sent.
     * @throws TelegramSDKException
     */
    public function send(?Carbon $now = null): int
    {
        $now = ($now ?? Carbon::now())->copy()->setTimezone(GroupHelper::TIMEZONE);

        DB::table('sent_reminders')
            ->where('created_at', '<', $now->copy()->subDays(self::KEEP_DAYS)->utc())
            ->delete();

        $outages = GroupTimeline::current($now)->upcomingOutages();

        if (empty(array_filter($outages))) {
            return 0;
        }

        $sent = 0;

        User::query()
            ->whereNotNull('unique_id')
            ->whereNotNull('reminders')
            ->whereHas('chats')
            ->each(function (User $user) use ($outages, $now, &$sent) {
                $groups = array_values(array_intersect(GroupHelper::AVAILABLE_GROUPS, $user->interested_groups ?? []));

                foreach ($this->due($user->reminders ?? [], $groups, $outages, $now) as $due) {
                    if (!$this->claim($user, $due['at'], $due['minutes'], $now)) {
                        continue;
                    }

                    /** @var Chat|null $chat */
                    $chat = $user->chats()->latest()->first();

                    // The time actually left, in case the reminder is late
                    $left = (int) ceil($now->diffInSeconds($due['at']) / 60);

                    $this->sender->send([
                        ...MessageComposer::reminder($left, $due['at'], $due['groups']),
                        'chat_id' => $chat->unique_id,
                        // Silent (no sound or vibration) if the user chose so
                        'disable_notification' => (bool) $user->notify_silently,
                    ]);

                    $sent++;
                }
            });

        return $sent;
    }

    /**
     * Find the reminders due now for the given groups: those whose time (the
     * outage time minus the reminder's minutes) has come within `GRACE`.
     *
     * @param int[] $reminders
     * @param string[] $groups
     * @param array<string, list<Carbon>> $outages
     * @param Carbon $now
     *
     * @return list<array{minutes: int, at: Carbon, groups: string[]}>
     */
    protected function due(array $reminders, array $groups, array $outages, Carbon $now): array
    {
        $due = [];

        foreach (array_keys(MessageComposer::REMINDER_OPTIONS) as $minutes) {
            if (!in_array($minutes, $reminders)) {
                continue;
            }

            foreach ($groups as $group) {
                foreach ($outages[$group] ?? [] as $at) {
                    $remindAt = $at->copy()->subMinutes($minutes);

                    if ($remindAt->lte($now) && $remindAt->gt($now->copy()->subMinutes(self::GRACE))) {
                        $key = $minutes . ' ' . $at->toIso8601String();

                        $due[$key] ??= ['minutes' => $minutes, 'at' => $at, 'groups' => []];
                        $due[$key]['groups'][] = $group;
                    }
                }
            }
        }

        return array_values($due);
    }

    /**
     * Claim the reminder, unless it was already sent.
     *
     * @param User $user
     * @param Carbon $at
     * @param int $minutes
     * @param Carbon $now
     *
     * @return bool True if it's claimed now (and should be sent).
     */
    protected function claim(User $user, Carbon $at, int $minutes, Carbon $now): bool
    {
        return DB::table('sent_reminders')->insertOrIgnore([
            'user_id' => $user->getKey(),
            'outage_at' => $at->copy()->utc()->format('Y-m-d H:i:s'),
            'minutes_before' => $minutes,
            'created_at' => $now->copy()->utc()->format('Y-m-d H:i:s'),
        ]) === 1;
    }
}
