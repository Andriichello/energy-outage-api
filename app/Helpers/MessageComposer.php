<?php

namespace App\Helpers;

use App\Models\Chat;
use App\Models\ScheduleImage;
use App\Models\UpdatedInformation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Class MessageComposer.
 */
class MessageComposer
{
    /**
     * Reply keyboard button labels.
     */
    public const BUTTON_GROUPS = '⚙️ Обрати чергу';
    public const BUTTON_BOARD = '📋 Актуальна інформація';
    public const BUTTON_STATUS = '🪫 Подивитися увімк/вимк черги';
    public const BUTTON_SCHEDULE = '🗓 Графік відключень';
    public const BUTTON_REMINDERS = '⏰ Нагадування';

    /**
     * Reminder options: minutes before a scheduled outage => button label.
     */
    public const REMINDER_OPTIONS = [
        15 => '15 хв',
        30 => '30 хв',
        60 => '1 год',
    ];

    /**
     * Inline button labels of the notification sound toggle (in the groups menu).
     */
    public const BUTTON_SOUND_ON = '🔔 Сповіщення зараз зі звуком';
    public const BUTTON_SOUND_OFF = '🔕 Сповіщення зараз без звуку';

    /**
     * Emojis shown around group names in inline keyboards.
     */
    public const EMOJI_SELECTED = '✅';
    public const EMOJI_OFF = '🪫';
    public const EMOJI_ON = '💡';

    /**
     * Invisible filler (two Braille blanks) that takes roughly the width of an
     * emoji. Telegram trims regular spaces, but not this character.
     */
    public const EMOJI_SPACER = "\u{2800}\u{2800}";

    /**
     * Divider line between blocks of text (no MarkdownV2 special characters).
     */

    /**
     * Maximum length of a callback answer (popup) text allowed by Telegram.
     */
    public const POPUP_LIMIT = 200;

    /**
     * Get the persistent reply keyboard markup.
     *
     * @return array
     */
    public static function persistentKeyboard(): array
    {
        return [
            'keyboard' => [
                [
                    ['text' => self::BUTTON_GROUPS],
                    ['text' => self::BUTTON_REMINDERS],
                ],
                [
                    ['text' => self::BUTTON_STATUS],
                ],
                [
                    ['text' => self::BUTTON_SCHEDULE],
                    ['text' => self::BUTTON_BOARD],
                ],
            ],
            'resize_keyboard' => true,
            'persistent' => true,
        ];
    }

    /**
     * Compose an inline button label with optional emojis on both sides of the
     * group name. If only one side has an emoji, the other one gets a spacer of
     * similar width, so the group name stays centered.
     *
     * @param string $group
     * @param string|null $left
     * @param string|null $right
     *
     * @return string
     */
    public static function groupButtonText(string $group, ?string $left = null, ?string $right = null): string
    {
        if ($left === null && $right === null) {
            return $group;
        }

        return ($left ?? self::EMOJI_SPACER) . ' ' . $group . ' ' . ($right ?? self::EMOJI_SPACER);
    }
    /**
     * Escape special characters with a backslash.
     *
     * @param string|null $string
     * @param array|null $search
     * @param array|null $replace
     *
     * @return string|null
     */
    public static function escape(
        ?string $string,
        ?array $search = ['_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'],
        ?array $replace = ['\_', '\*', '\[', '\]', '\(', '\)', '\~', '\`', '\>', '\#', '\+', '\-', '\=', '\|', '\{', '\}', '\.', '\!']
    ): ?string {
        if (empty($string)) {
            return $string;
        }

        return (string) str_replace($search, $replace, $string);
    }

    /**
     * Unescape special characters by removing backslashes.
     *
     * @param string|null $string
     * @param array|null $search
     * @param array|null $replace
     *
     * @return string|null
     */
    public static function unescape(
        ?string $string,
        ?array $search = ['\_', '\*', '\[', '\]', '\(', '\)', '\~', '\`', '\>', '\#', '\+', '\-', '\=', '\|', '\{', '\}', '\.', '\!'],
        ?array $replace = ['_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!']
    ): ?string {
        if (empty($string)) {
            return $string;
        }

        return (string) str_replace($search, $replace, $string);
    }

    /**
     * Compose a welcome message for the new user.
     *
     * @param Chat $chat
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function welcome(Chat $chat): array
    {
        $message = "\n*Привіт*\n" .
            "Натисніть *\"" . self::escape(self::BUTTON_GROUPS) . "\"* та відмічайте ваші черги, " .
            "щоб отримувати повідомлення зі змінами у розпорядженнях Закарпаттяобленерго " .
            "про вкл/виключення світла\.\n\n" .
            "Якщо немає обраних черг \- бот повідомлятиме лише про те що стосуються всіх черг\.\n\n" .
            "Інші кнопки:\n" .
            "*" . self::escape(self::BUTTON_BOARD) . "* — усі оголошення з сайту\n" .
            "*" . self::escape(self::BUTTON_STATUS) . "* — які черги зараз без світла\n" .
            "*" . self::escape(self::BUTTON_SCHEDULE) . "* — графік відключень на сьогодні та завтра";

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }

    /**
     * Compose a message about new paragraphs being added to updated information.
     *
     * If the user's interested groups are given, only the added paragraphs
     * relevant to them are included (see `GroupHelper::relevantParagraphs()`),
     * unless the whole board is new: then it's shown in full. An empty list of
     * groups (a user without groups) always keeps only general notices.
     *
     * @param UpdatedInformation $current
     * @param UpdatedInformation|null $previous
     * @param Chat|null $chat
     * @param bool $disableNotification
     * @param array|null $groups
     *
     * @return array{text: string, parse_mode: string, disable_notification?: bool}
     */
    public static function added(
        UpdatedInformation $current,
        ?UpdatedInformation $previous = null,
        ?Chat $chat = null,
        bool $disableNotification = false,
        ?array $groups = null
    ): array {
        $added = DiffHelper::added($current, $previous);

        Log::info('added: ', ['added' => $added]);

        $full = empty($previous) || count($current->paragraphs) === count($added);

        // A whole new board is shown in full, except to users without groups
        // (they only get general notices)
        if (!$full || $groups === []) {
            $added = GroupHelper::relevantParagraphs($added, $groups);
        }

        $content = join("\n\n", $added);

        $message = $full
            ? "\n*Актуальна інформація:*\n\n"
            : "";

        $message .= self::escape($content);

        $result = [
            'chat_id' => $chat?->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];

        if ($disableNotification) {
            $result['disable_notification'] = true;
        }

        return $result;
    }

    /**
     * Compose a message about updated information being changed.
     *
     * @param UpdatedInformation $current
     * @param UpdatedInformation|null $previous
     * @param Chat|null $chat
     *
     * @return array{text: string, parse_mode: string}
     */
    public static function changed(
        UpdatedInformation $current,
        ?UpdatedInformation $previous = null,
        ?Chat $chat = null
    ): array {
        $message = empty($previous)
            ? "\n*Актуальна інформація:*\n\n"
            : "\n*Оновлена інформація:*\n\n";

        $message .= self::escape($current->content);

//        if ($previous !== null) {
//            // Show a diff between previous and current
//            $diff = DiffHelper::highlightChanges($previous->content, $current->content);
//            $message .= $diff;
//        } else {
//            // No previous version, just show current content
//            $message .= self::escape($current->content);
//        }

        return [
            'chat_id' => $chat?->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }

    /**
     * Compose a groups selection message with inline keyboard.
     *
     * @param Chat $chat
     * @param User $user
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup: string}
     */
    public static function groupsMenu(Chat $chat, User $user): array
    {
        return [
            'chat_id' => $chat->unique_id,
            ...self::groupsMenuUpdate($user),
        ];
    }

    /**
     * Compose an updated groups selection message (for editing existing message).
     *
     * @param User $user
     *
     * @return array{text: string, parse_mode: string, reply_markup: string}
     */
    public static function groupsMenuUpdate(User $user): array
    {
        $userGroups = $user->interested_groups ?? [];
        $buttons = [];

        foreach (GroupHelper::AVAILABLE_GROUPS as $group) {
            $buttons[] = [
                'text' => self::groupButtonText(
                    $group,
                    in_array($group, $userGroups) ? self::EMOJI_SELECTED : null
                ),
                'callback_data' => 'toggle_group:' . $group
            ];
        }

        // Chunk buttons into rows of 3 for a clean grid, with the sound toggle
        // on a full-width row below
        $keyboard = [
            'inline_keyboard' => [
                ...array_chunk($buttons, 3),
                [
                    [
                        'text' => $user->notify_silently ? self::BUTTON_SOUND_OFF : self::BUTTON_SOUND_ON,
                        'callback_data' => 'toggle_sound',
                    ],
                ],
            ],
        ];

        $message = "*Оберіть свої черги*\n\n" .
            "Натисніть на чергу, щоб додати або прибрати її\. Обрані позначено " . self::EMOJI_SELECTED . "\.\n\n" .
            "Сповіщення приходитимуть *лише про обрані черги* та загальні оголошення\.\n\n" .
            "Нижня кнопка вмикає або вимикає *звук сповіщень*\.";

        return [
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode($keyboard),
        ];
    }

    /**
     * Compose a reminders menu message: when to remind the user about
     * scheduled outages of their groups.
     *
     * @param Chat $chat
     * @param User $user
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup: string}
     */
    public static function remindersMenu(Chat $chat, User $user): array
    {
        return [
            'chat_id' => $chat->unique_id,
            ...self::remindersMenuUpdate($user),
        ];
    }

    /**
     * Compose an updated reminders menu message (for editing the existing
     * message): a row of toggles, the chosen ones marked like selected groups.
     *
     * @param User $user
     *
     * @return array{text: string, parse_mode: string, reply_markup: string}
     */
    public static function remindersMenuUpdate(User $user): array
    {
        $reminders = $user->reminders ?? [];
        $buttons = [];

        foreach (self::REMINDER_OPTIONS as $minutes => $label) {
            $buttons[] = [
                'text' => self::groupButtonText($label, in_array($minutes, $reminders) ? self::EMOJI_SELECTED : null),
                'callback_data' => 'toggle_reminder:' . $minutes,
            ];
        }

        $message = "*Нагадування про відключення*\n\n" .
            "Оберіть, за скільки до вимкнення світла нагадувати про нього\. " .
            "Можна обрати кілька, обрані позначено " . self::EMOJI_SELECTED . "\.\n\n";

        $message .= empty(array_intersect(GroupHelper::AVAILABLE_GROUPS, $user->interested_groups ?? []))
            ? "Нагадування приходять лише про обрані черги, тож оберіть їх кнопкою *\"" .
                self::escape(self::BUTTON_GROUPS) . "\"*\."
            : "Нагадування приходять лише про обрані черги\.";

        return [
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(['inline_keyboard' => [$buttons]]),
        ];
    }

    /**
     * Compose a reminder about the scheduled outages of the given groups at
     * the given time, e.g. "⏰ Через 15 хв вимкнуть світло" and
     * "🪫 о `14:00`:`  3-1  4-2`".
     *
     * @param int $minutesLeft Minutes until the outage.
     * @param Carbon $outageAt
     * @param string[] $groups
     *
     * @return array{text: string, parse_mode: string, reply_markup: string}
     */
    public static function reminder(int $minutesLeft, Carbon $outageAt, array $groups): array
    {
        $hours = intdiv($minutesLeft, 60);
        $minutes = $minutesLeft % 60;

        $in = match (true) {
            $hours === 0 => "{$minutes} хв",
            $minutes === 0 => "{$hours} год",
            default => "{$hours} год {$minutes} хв",
        };

        $time = $outageAt->copy()->setTimezone(GroupHelper::TIMEZONE)->format('H:i');

        // Same layout as the upcoming switches in the groups status
        $message = '*⏰ ' . self::escape("Через {$in} вимкнуть світло") . "*\n" .
            self::upcomingTimes(array_fill_keys($groups, [['time' => $time, 'off' => true]]));

        return [
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }

    /**
     * Compose a message with the current on/off state of all groups (the
     * schedule updated with the board's directives, see `GroupTimeline`), with
     * the user's groups marked on the left and groups without power on the right.
     *
     * @param Chat $chat
     * @param User|null $user
     * @param GroupTimeline $timeline
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function groupsStatus(Chat $chat, ?User $user, GroupTimeline $timeline): array
    {
        if (!$timeline->hasData()) {
            return [
                'chat_id' => $chat->unique_id,
                'text' => 'Поки що немає даних про стан черг\.',
                'parse_mode' => 'MarkdownV2',
                'reply_markup' => json_encode(self::persistentKeyboard()),
            ];
        }

        $userGroups = $user?->interested_groups ?? [];
        $statuses = $timeline->currentStatuses();
        $buttons = [];

        foreach ($statuses as $group => $status) {
            $buttons[] = [
                'text' => self::groupButtonText(
                    $group,
                    in_array($group, $userGroups) ? self::EMOJI_SELECTED : null,
                    $status['off'] ? self::EMOJI_OFF : null
                ),
                'callback_data' => 'group_status:' . $group,
            ];
        }

        $message = self::EMOJI_SELECTED . " \- ваші черги\n" .
            self::EMOJI_OFF . " \- зараз *без світла*\n\n" .
            "Натисніть на чергу, щоб переглянути *історію та заплановані увімкнення і вимкнення*\.\n\n";

        // Quick preview of the user's selected groups only, at the bottom
        // (right above the buttons)
        $selected = array_intersect_key($statuses, array_flip($userGroups));

        if (empty($selected)) {
            $message .= "Оберіть свої черги кнопкою *\"" . self::BUTTON_GROUPS . "\"*, щоб бачити тут їхній стан\.";
        } else {
            $message .= "*Швидкий перегляд обраних черг:*\n\n" . self::statusLines($selected, $timeline->upcoming(), $timeline->today());
        }

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(['inline_keyboard' => array_chunk($buttons, 3)]),
        ];
    }

    /**
     * Compose (MarkdownV2) lines with each group's current status (the state
     * and the time it switched to it) and its upcoming switches below it,
     * an outage's turning off and on on the same row (see `switchRows()`), e.g.
     *
     *     1-1  🪫 08:00 → 💡 10:00
     *          🪫 19:00 → 💡 21:00
     *          (четвер)
     *          🪫 06:00 → 💡 08:00
     *
     * @param array<string, array{off: bool, since: string|null, day?: int|null}> $statuses
     * @param array<string, list<array{time: string, off: bool, day?: int}>> $upcoming
     * @param Carbon|null $today Start of today in Kyiv, that the switches' `day` is relative to.
     *
     * @return string
     */
    public static function statusLines(array $statuses, array $upcoming, ?Carbon $today = null): string
    {
        $lines = [];

        foreach ($statuses as $group => $status) {
            // The current status is the first switch, without a weekday (it's in the past)
            $rows = self::switchRows([
                ['time' => $status['since'], 'off' => $status['off'], 'day' => 0],
                ...$upcoming[$group] ?? [],
            ], $today);

            $lines[] = self::alignedLines($group, array_shift($rows), $rows);
        }

        // An empty line between the groups
        return implode("\n\n", $lines);
    }

    /**
     * Plain text rows of the given switches, an outage's turning off and on
     * on the same row, e.g. "🪫 08:00 → 💡 10:00" or "💡 21:00", and the
     * weekday on a row of its own before the first row that starts on a later
     * day (tomorrow), e.g. "(четвер)".
     *
     * @param list<array{time: string|null, off: bool, day?: int}> $switches
     * @param Carbon|null $today Start of today in Kyiv, that the switches' `day` is relative to.
     *
     * @return string[]
     */
    public static function switchRows(array $switches, ?Carbon $today = null): array
    {
        $today ??= Carbon::now(GroupHelper::TIMEZONE)->startOfDay();
        $rows = [];
        $lastDay = 0;

        foreach (self::pairSwitches($switches) as $pair) {
            $day = $pair[0]['day'] ?? 0;

            if ($day > $lastDay) {
                $rows[] = '(' . self::weekday($today->copy()->addDays($day)) . ')';
                $lastDay = $day;
            }

            $rows[] = self::pairText($pair);
        }

        return $rows;
    }

    /**
     * Plain text rows of the latest of the given past switches (oldest first),
     * like `switchRows()` but newest first, with the weekday on a row of its
     * own before the first row that starts on an earlier day (yesterday).
     *
     * @param list<array{time: string|null, off: bool, day?: int}> $switches
     * @param int $size Number of rows (outages or single switches) to keep.
     * @param Carbon|null $today Start of today in Kyiv, that the switches' `day` is relative to.
     *
     * @return string[]
     */
    public static function journalRows(array $switches, int $size, ?Carbon $today = null): array
    {
        $today ??= Carbon::now(GroupHelper::TIMEZONE)->startOfDay();
        $rows = [];
        $lastDay = 0;

        foreach (array_reverse(array_slice(self::pairSwitches($switches), -$size)) as $pair) {
            $day = $pair[0]['day'] ?? 0;

            if ($day < $lastDay) {
                $rows[] = '(' . self::weekday($today->copy()->addDays($day)) . ')';
                $lastDay = $day;
            }

            $rows[] = self::pairText($pair);
        }

        return $size > 0 ? $rows : [];
    }

    /**
     * Group the given switches (oldest first) into outages: turning off with
     * the turning on right after it, other switches on their own.
     *
     * @param list<array{time: string|null, off: bool, day?: int}> $switches
     *
     * @return list<list<array{time: string|null, off: bool, day?: int}>>
     */
    protected static function pairSwitches(array $switches): array
    {
        $switches = array_values($switches);
        $pairs = [];

        for ($i = 0; $i < count($switches); $i++) {
            $pair = [$switches[$i]];

            if ($switches[$i]['off'] && isset($switches[$i + 1]) && !$switches[$i + 1]['off']) {
                $pair[] = $switches[++$i];
            }

            $pairs[] = $pair;
        }

        return $pairs;
    }

    /**
     * Plain text of an outage or a single switch, e.g. "🪫 08:00 → 💡 10:00".
     *
     * @param list<array{time: string|null, off: bool}> $pair
     *
     * @return string
     */
    protected static function pairText(array $pair): string
    {
        return implode(' → ', array_map(
            fn (array $switch) => ($switch['off'] ? self::EMOJI_OFF : self::EMOJI_ON)
                . ($switch['time'] === null ? '' : " {$switch['time']}"),
            $pair
        ));
    }

    /**
     * Compose (MarkdownV2) monospace lines: the group and the first row, then
     * the other rows aligned with the first one, e.g.
     *
     *     1-1  🪫 08:00
     *          💡 10:00
     *
     * Each line is inline code, so the padding has the group's width (spaces
     * and digits have different widths otherwise). Inside inline code only "`"
     * and "\\" need escaping, groups, times and weekdays have neither.
     *
     * @param string $group
     * @param string $first
     * @param string[] $rows
     *
     * @return string
     */
    public static function alignedLines(string $group, string $first, array $rows): string
    {
        $pad = str_repeat(' ', mb_strlen($group) + 2);

        return implode("\n", [
            "`{$group}  {$first}`",
            ...array_map(fn (string $row) => "`{$pad}{$row}`", $rows),
        ]);
    }


    /**
     * The date's weekday in Ukrainian, e.g. "четвер".
     *
     * @param Carbon $date
     *
     * @return string
     */
    public static function weekday(Carbon $date): string
    {
        return $date->copy()->locale('uk')->isoFormat('dddd');
    }

    /**
     * Compose (MarkdownV2) lines with the upcoming switches of the given groups,
     * grouped by the time they are scheduled at (soonest first).
     *
     * @param array<string, list<array{time: string, off: bool, day?: int}>> $upcoming
     *
     * @return string
     */
    public static function upcomingTimes(array $upcoming): string
    {
        $byTime = [];

        foreach ($upcoming as $group => $entries) {
            foreach ($entries as $entry) {
                // Prefix with the board's day, so switches past midnight sort as the latest,
                // turning off goes first among the switches at the same time
                $byTime[($entry['day'] ?? 0) . ' ' . $entry['time'] . ($entry['off'] ? '0' : '1')][] = $group;
            }
        }

        ksort($byTime, SORT_STRING);

        $lines = [];

        foreach ($byTime as $key => $groups) {
            $off = str_ends_with($key, '0');

            // Monospace times and groups, so the lines stay aligned
            $lines[] = ($off ? self::EMOJI_OFF : self::EMOJI_ON)
                . ' о `' . substr($key, -6, 5) . '`'
                . ':`  ' . implode('  ', $groups) . '`';
        }

        return implode("\n", $lines);
    }

    /**
     * Compose a short (callback answer popup) text with the given group's
     * current status, all its upcoming switches (in the rows of `switchRows()`)
     * and a journal of its latest outages (see `journalRows()`). Telegram allows up to 200
     * characters there, so the schedule goes first: the oldest journal entries
     * are dropped until the text fits, then (on very busy days) the furthest
     * upcoming switches.
     *
     * @param string $group
     * @param GroupTimeline|null $timeline
     * @param User|null $user
     * @param int $journalSize Number of journal rows (outages).
     * @param int|null $upcomingSize All upcoming switches if null.
     *
     * @return string
     */
    public static function groupStatusText(
        string $group,
        ?GroupTimeline $timeline,
        ?User $user = null,
        int $journalSize = 4,
        ?int $upcomingSize = null
    ): string {
        $timeline = $timeline?->hasData() ? $timeline : null;
        $today = $timeline?->today();

        $entries = $timeline
            ? $timeline->history()[$group] ?? null
            : null;

        // Same rows as in the quick view: an outage per row, tomorrow's after its weekday
        $upcoming = $timeline
            ? self::switchRows(array_slice($timeline->upcoming()[$group] ?? [], 0, $upcomingSize), $today)
            : [];

        $current = $entries ? array_pop($entries) : null;

        // Same emojis as on the group's button in the status table
        $header = self::groupButtonText(
            "Черга {$group}",
            in_array($group, $user?->interested_groups ?? []) ? self::EMOJI_SELECTED : null,
            ($current['off'] ?? false) ? self::EMOJI_OFF : null
        );

        $status = match (true) {
            $entries === null => 'Немає даних',
            $current === null => 'Світло є',
            $current['off'] => "Без світла з {$current['time']}",
            default => "Світло є з {$current['time']}",
        };

        // Journal of the latest outages (including the current one), newest first
        $journal = self::journalRows([...$entries ?? [], ...($current ? [$current] : [])], $journalSize, $today);

        $compose = function () use ($header, $status, &$upcoming, &$journal): string {
            $text = $header . "\n" . $status;

            if (!empty($upcoming)) {
                $text .= "\n\nЗаплановано:\n" . implode("\n", $upcoming);
            }

            if (!empty($journal)) {
                $text .= "\n\nІсторія:\n" . implode("\n", $journal);
            }

            return $text;
        };

        $text = $compose();

        while (self::popupLength($text) > self::POPUP_LIMIT && (!empty($journal) || count($upcoming) > 1)) {
            // The schedule matters more: drop the journal first, then the furthest switches
            // (and a weekday left without switches after it)
            if (empty($journal)) {
                array_pop($upcoming);

                if (str_starts_with(end($upcoming) ?: '', '(')) {
                    array_pop($upcoming);
                }
            } else {
                array_pop($journal);

                if (str_starts_with(end($journal) ?: '', '(')) {
                    array_pop($journal);
                }
            }

            $text = $compose();
        }

        return $text;
    }

    /**
     * Compose a message with the schedule for today and tomorrow of the
     * user's groups (a line of switches per group, like in the groups status), or of
     * all groups (their off intervals) if the user hasn't selected any.
     *
     * A day whose image couldn't be parsed says so and links the image. Today
     * without an image says it isn't published yet, tomorrow without one is
     * left out. One image is
     * previewed below the message: the one that couldn't be parsed, otherwise
     * tomorrow's, otherwise today's.
     *
     * @param Chat $chat
     * @param User|null $user
     * @param ScheduleImage|null $today The latest image for today (see `ScheduleImage::latestFor()`).
     * @param ScheduleImage|null $tomorrow The latest image for tomorrow.
     * @param Carbon|null $now
     * @param Carbon|null $checkedAt When the schedules were last checked, shown at the bottom.
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup: string, link_preview_options: string}
     */
    public static function schedule(
        Chat $chat,
        ?User $user,
        ?ScheduleImage $today,
        ?ScheduleImage $tomorrow,
        ?Carbon $now = null,
        ?Carbon $checkedAt = null
    ): array {
        $moment = ($now ?? Carbon::now())->copy()->setTimezone(GroupHelper::TIMEZONE);
        $now = $moment->copy()->startOfDay();
        $userGroups = $user?->interested_groups ?? [];

        $selected = array_values(array_intersect(GroupHelper::AVAILABLE_GROUPS, $userGroups));
        $shown = empty($selected) ? GroupHelper::AVAILABLE_GROUPS : $selected;

        $message = empty($selected)
            ? "*🗓 Графік відключень*\n\n"
            : "*🗓 Графік відключень для обраних черг*\n\n";

        foreach ([[$now, $today], [$now->copy()->addDay(), $tomorrow]] as [$date, $image]) {
            if ($image === null && $date->isAfter($now)) {
                continue;
            }

            $message .= '*' . self::escape(self::scheduleDay($date, $now, true)) . "*\n";

            if ($image === null) {
                $message .= "Ще не опубліковано\.\n\n";
            } elseif (!$image->isParsed()) {
                $message .= "⚠️ Графік опубліковано, але не вдалося його розпізнати\. " .
                    "Перегляньте " . self::link('зображення', $image->source_url) . "\.\n\n";
            } elseif (empty($selected)) {
                foreach ($shown as $group) {
                    $message .= self::scheduleLine($group, $image->slots[$group] ?? []) . "\n";
                }

                $message .= self::link('Зображення', $image->source_url) . "\n\n";
            } else {
                $message .= self::scheduleTimes($image, $selected) . "\n";
                $message .= self::link('Зображення', $image->source_url) . "\n\n";
            }
        }

        $preview = collect([$today, $tomorrow])->first(fn (?ScheduleImage $image) => $image && !$image->isParsed())
            ?? $tomorrow
            ?? $today;

        if (empty($selected)) {
            $message .= "Оберіть свої черги кнопкою *\"" . self::escape(self::BUTTON_GROUPS) . "\"*, " .
                "щоб бачити тут лише їх\.\n\n";
        }

        if ($checkedAt !== null) {
            $message .= '_' . self::escape(self::checkedText($checkedAt, $moment)) . '_';
        }

        return [
            'chat_id' => $chat->unique_id,
            'text' => rtrim($message),
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
            'link_preview_options' => json_encode($preview === null
                ? ['is_disabled' => true]
                : ['url' => $preview->source_url, 'prefer_large_media' => true]),
        ];
    }

    /**
     * Compose a (MarkdownV2) line with a group's off intervals, e.g.
     * "✅ `1-1`  `08:00–10:00`, `17:00–19:00`".
     *
     * @param string $group
     * @param bool[] $slots
     * @param string|null $mark Emoji (or spacer) in front of the group.
     *
     * @return string
     */
    public static function scheduleLine(string $group, array $slots, ?string $mark = null): string
    {
        $intervals = ScheduleImageParser::intervals($slots);

        // Inside inline code only "`" and "\\" need escaping, times have neither
        $text = empty($intervals)
            ? 'без відключень'
            : implode(', ', array_map(fn (array $i) => "`{$i['from']}–{$i['to']}`", $intervals));

        return ($mark === null ? '' : $mark . ' ') . "`{$group}`  {$text}";
    }

    /**
     * Say (plain text) when the schedules were checked and how long ago, e.g.
     * "Перевірено о 17:32 (12 хв тому)", with the date if it wasn't today.
     *
     * @param Carbon $checkedAt
     * @param Carbon $now
     *
     * @return string
     */
    public static function checkedText(Carbon $checkedAt, Carbon $now): string
    {
        $checkedAt = $checkedAt->copy()->setTimezone(GroupHelper::TIMEZONE);
        $now = $now->copy()->setTimezone(GroupHelper::TIMEZONE);
        $minutes = max(0, (int) floor($checkedAt->diffInMinutes($now)));

        $ago = match (true) {
            $minutes < 1 => 'щойно',
            $minutes < 60 => "{$minutes} хв тому",
            $minutes < 24 * 60 => intdiv($minutes, 60) . ' год тому',
            default => intdiv($minutes, 24 * 60) . ' дн тому',
        };

        $when = $checkedAt->isSameDay($now)
            ? 'о ' . $checkedAt->format('H:i')
            : $checkedAt->format('d.m') . ' о ' . $checkedAt->format('H:i');

        return "Перевірено {$when} ({$ago})";
    }

    /**
     * Compose (MarkdownV2) lines with the planned switches of each of the given
     * groups, aligned below each other (see `alignedLines()`), an outage per row, e.g.
     *
     *     1-1  🪫 08:00 → 💡 10:00
     *          🪫 19:00 → 💡 21:00
     *
     *     3-1  💡 без відключень
     *
     * @param ScheduleImage $image
     * @param string[] $groups
     *
     * @return string
     */
    public static function scheduleTimes(ScheduleImage $image, array $groups): string
    {
        $lines = [];

        foreach ($groups as $group) {
            $switches = [];

            foreach (ScheduleImageParser::intervals($image->slots[$group] ?? []) as $interval) {
                $switches[] = ['time' => $interval['from'], 'off' => true];
                $switches[] = ['time' => $interval['to'], 'off' => false];
            }

            $rows = self::switchRows($switches);

            $lines[] = self::alignedLines($group, array_shift($rows) ?? self::EMOJI_ON . ' без відключень', $rows);
        }

        // An empty line between the groups
        return implode("\n\n", $lines);
    }

    /**
     * Plain text of a group's off intervals, e.g. "08:00–10:00, 17:00–19:00".
     *
     * @param bool[] $slots
     *
     * @return string
     */
    public static function intervalsText(array $slots): string
    {
        $intervals = ScheduleImageParser::intervals($slots);

        return empty($intervals)
            ? 'без відключень'
            : implode(', ', array_map(fn (array $i) => "{$i['from']}–{$i['to']}", $intervals));
    }

    /**
     * Name the schedule's day (plain text), e.g. "на завтра, 03.12 (четвер)",
     * or "Завтра, 03.12 (четвер)" as a heading.
     *
     * @param Carbon $date
     * @param Carbon $today
     * @param bool $heading
     *
     * @return string
     */
    public static function scheduleDay(Carbon $date, Carbon $today, bool $heading = false): string
    {
        $date = Carbon::create($date->year, $date->month, $date->day, 0, 0, 0, GroupHelper::TIMEZONE);
        $formatted = $date->format('d.m') . ' (' . self::weekday($date) . ')';

        $relative = match ($date->toDateString()) {
            $today->toDateString() => 'сьогодні',
            $today->copy()->addDay()->toDateString() => 'завтра',
            default => null,
        };

        if ($heading) {
            return $relative === null ? $formatted : mb_convert_case($relative, MB_CASE_TITLE) . ', ' . $formatted;
        }

        return $relative === null ? "на {$formatted}" : "на {$relative}, {$formatted}";
    }

    /**
     * Compose a (MarkdownV2) link.
     *
     * @param string $text
     * @param string $url
     *
     * @return string
     */
    public static function link(string $text, string $url): string
    {
        // Inside the URL part only ")" and "\\" need escaping
        return '[' . self::escape($text) . '](' . str_replace(['\\', ')'], ['\\\\', '\)'], $url) . ')';
    }

    /**
     * Length of a text the way Telegram counts it (in UTF-16 code units,
     * so most emojis take two).
     *
     * @param string $text
     *
     * @return int
     */
    protected static function popupLength(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Compose an announcement message about new features (sent on 08.02.2026).
     *
     * @param Chat $chat
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function announcement08022026(Chat $chat): array
    {
        $message = "\n*Оновлення бота*\n\n" .
            "Тепер вам доступні нові можливості:\n\n" .
            "*⚙️ Обрати чергу* \- оберіть черги, для яких ви хочете отримувати сповіщення зі звуком\. " .
            "Для інших черг сповіщення будуть приходити без звуку\.\n\n" .
            "*📋 Актуальна інформація* \- переглядайте актуальну інформацію про графіки відключень у будь\\-який момент\.\n\n" .
            "Скористайтеся кнопками нижче для швидкого доступу до цих функцій\!";

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }

    /**
     * Compose an announcement message about new features (sent on 20.11.2026).
     *
     * @param Chat $chat
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function announcement20112026(Chat $chat): array
    {
        $message = "\n*Оновлення бота*\n\n" .
            "*" . self::escape(self::BUTTON_STATUS) . "* \- нова кнопка, яка показує стан усіх черг просто зараз\.\n\n" .
            self::EMOJI_SELECTED . " позначає ваші черги, а " . self::EMOJI_OFF . " \- черги, які зараз без світла\.\n\n" .
            "Натиснувши на чергу, ви можете переглянути *історію її увімкнень і вимкнень*\.\n\n" .
            "Також там є *швидкий перегляд ваших обраних черг* \- щоб бачити одразу з котрої години в них є або немає світла\.\n\n" .
            "Щоб обрати черги, натисніть на кнопку *\"" . self::BUTTON_GROUPS . "\"*\.";

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }

    /**
     * Compose an announcement message about notifications only for the
     * selected groups (sent on 28.11.2026).
     *
     * @param Chat $chat
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function announcement28112026(Chat $chat): array
    {
        $message = "\n*Оновлення бота*\n\n" .
            "Тепер бот надсилає повідомлення *лише про обрані вами черги* та загальні оголошення\.\n\n" .
            "Усі оголошення з сайту, як і раніше, показує кнопка *" . self::escape(self::BUTTON_BOARD) . "*\.";

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }

    /**
     * Compose an announcement message about the outage schedule (written on
     * 02.12.2026). Sending it also shows the new schedule button to users,
     * since it comes with the updated keyboard.
     *
     * @param Chat $chat
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function announcement02122026(Chat $chat): array
    {
        $message = "\n*Оновлення бота*\n\n" .
            "*" . self::escape(self::BUTTON_SCHEDULE) . "* \- нова кнопка з графіком Закарпаттяобленерго " .
            "на сьогодні та завтра для *ваших черг* \(або для всіх, якщо черги не обрано\)\.\n\n" .
            "*" . self::escape(self::BUTTON_REMINDERS) . "* \- бот нагадає про вимкнення світла у ваших " .
            "чергах\. За замовчуванням \- за 30 хвилин, можна обрати 15 хв, 30 хв, 1 год, " .
            "або вимкнути нагадування\.";

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }
}
