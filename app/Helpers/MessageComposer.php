<?php

namespace App\Helpers;

use App\Models\Chat;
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
    public const DIVIDER = '——————————';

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
                    ['text' => self::BUTTON_BOARD],
                ],
                [
                    ['text' => self::BUTTON_STATUS],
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
            "Цей бот надсилатиме повідомлення про *оновлення графіку відключень* " .
            "на сайті *Закарпаттяобленерго*\.\n\n" .
            "Щоб отримувати сповіщення, *оберіть свої черги* кнопкою \n*\"" . self::BUTTON_GROUPS . "\"*\. " .
            "Поки черги не обрані, бот не надсилатиме сповіщень\.\n\n" .
            "Щоб переглянути всю актуальну інформацію з сайту, " .
            "використовуйте кнопку \n*\"" . self::BUTTON_BOARD . "\"*\.\n\n" .
            "Щоб побачити, які черги зараз без світла, " .
            "використовуйте кнопку \n*\"" . self::escape(self::BUTTON_STATUS) . "\"*";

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
     * unless the whole board is new: then it's always shown in full.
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

        if (!$full) {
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

        $message = "*Оберіть черги, для яких ви хочете отримувати сповіщення:*\n\n" .
            "Натисніть на чергу, щоб увімкнути або вимкнути її\.\n\n" .
            "Ви отримуватимете сповіщення *тільки для обраних черг* та загальні оголошення\. " .
            "Поки не обрано жодної черги, бот не надсилатиме сповіщень\.\n\n" .
            "Кнопка внизу вмикає або вимикає *звук сповіщень*\.\n\n" .
            "Усю інформацію з сайту завжди можна переглянути кнопкою *\"" . self::BUTTON_BOARD . "\"*\.";

        return [
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode($keyboard),
        ];
    }

    /**
     * Compose a message with the current on/off state of all groups, with the
     * user's groups marked on the left and groups without power on the right.
     *
     * @param Chat $chat
     * @param User|null $user
     * @param UpdatedInformation|null $latest
     * @param Carbon|null $now
     *
     * @return array{chat_id: int, text: string, parse_mode: string, reply_markup?: string}
     */
    public static function groupsStatus(
        Chat $chat,
        ?User $user,
        ?UpdatedInformation $latest,
        ?Carbon $now = null
    ): array {
        if ($latest === null) {
            return [
                'chat_id' => $chat->unique_id,
                'text' => 'Поки що немає даних про стан черг\.',
                'parse_mode' => 'MarkdownV2',
                'reply_markup' => json_encode(self::persistentKeyboard()),
            ];
        }

        $now ??= Carbon::now();
        $userGroups = $user?->interested_groups ?? [];
        $statuses = GroupHelper::currentStatuses($latest->paragraphs, $now);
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

        $message = "Дані взяті з розпоряджень на дошці оголошень Закарпаттяобленерго\.\n\n" .
            self::EMOJI_SELECTED . " \- ваші черги\n" .
            self::EMOJI_OFF . " \- зараз *без світла*\n\n" .
            "Натисніть на чергу, щоб переглянути *історію та заплановані увімкнення і вимкнення*\.\n\n";

        // Quick preview of the user's selected groups only
        $selected = array_intersect_key($statuses, array_flip($userGroups));

        if (empty($selected)) {
            $message .= "Оберіть свої черги кнопкою *\"" . self::BUTTON_GROUPS . "\"*, щоб бачити тут їхній стан\.";
        } else {
            $message .= "*Швидкий перегляд обраних черг:*\n\n" . self::statusTimes($selected);

            $upcoming = array_intersect_key(
                GroupHelper::upcoming($latest->paragraphs, $now),
                array_flip($userGroups)
            );

            if (!empty(array_filter($upcoming))) {
                $message .= "\n\n*Заплановано:*\n\n" . self::upcomingTimes($upcoming);
            }
        }

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(['inline_keyboard' => array_chunk($buttons, 3)]),
        ];
    }

    /**
     * Compose (MarkdownV2) lines with groups grouped by their current status
     * and the time they switched to it: groups without power first, then
     * groups with power, the latest switches first in both.
     *
     * @param array<string, array{off: bool, since: string|null, day?: int|null}> $statuses
     *
     * @return string
     */
    public static function statusTimes(array $statuses): string
    {
        $blocks = [];

        foreach ([true, false] as $off) {
            $byTime = [];

            foreach ($statuses as $group => $status) {
                if ($status['off'] === $off) {
                    // Prefix with the board's day, so switches past midnight sort as the latest
                    $key = $status['since'] === null ? '' : ($status['day'] ?? 0) . ' ' . $status['since'];
                    $byTime[$key][] = $group;
                }
            }

            krsort($byTime, SORT_STRING);

            $lines = [];

            foreach ($byTime as $key => $groups) {
                $since = $key === '' ? '' : substr($key, -5);

                $lines[] = ($off ? self::EMOJI_OFF : self::EMOJI_ON)
                    // Monospace time, so the lines stay aligned (digits have different widths)
                    . ($since === '' ? '' : " з `{$since}`")
                    // Monospace group names too, each one after two spaces. Inside
                    // inline code only "`" and "\\" need escaping, group names have neither.
                    . ':`  ' . implode('  ', $groups) . '`';
            }

            if (!empty($lines)) {
                $blocks[] = implode("\n", $lines);
            }
        }

        // Divider between the groups without power and the groups with power
        return implode("\n" . self::DIVIDER . "\n", $blocks);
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

            // Same monospace layout as in `statusTimes()`
            $lines[] = ($off ? self::EMOJI_OFF : self::EMOJI_ON)
                . ' о `' . substr($key, -6, 5) . '`'
                . ':`  ' . implode('  ', $groups) . '`';
        }

        return implode("\n", $lines);
    }

    /**
     * Compose a short (callback answer popup) text with the given group's
     * current status, its upcoming switches and a journal of its latest
     * switches. Telegram allows up to 200 characters there, so the oldest
     * journal entries and the furthest upcoming ones are dropped (from the
     * longer list first) until the text fits.
     *
     * @param string $group
     * @param UpdatedInformation|null $latest
     * @param User|null $user
     * @param Carbon|null $now
     * @param int $journalSize
     * @param int $upcomingSize
     *
     * @return string
     */
    public static function groupStatusText(
        string $group,
        ?UpdatedInformation $latest,
        ?User $user = null,
        ?Carbon $now = null,
        int $journalSize = 4,
        int $upcomingSize = 3
    ): string {
        $entries = $latest
            ? GroupHelper::history($latest->paragraphs, $now)[$group] ?? null
            : null;

        $upcoming = $latest
            ? array_map(
                fn (array $entry) => $entry['off']
                    ? self::EMOJI_OFF . " {$entry['time']} - вимкнуть"
                    : self::EMOJI_ON . " {$entry['time']} - увімкнуть",
                array_slice(GroupHelper::upcoming($latest->paragraphs, $now)[$group] ?? [], 0, $upcomingSize)
            )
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

        // Journal of the latest switches (including the current one), newest first
        $journal = array_map(
            fn (array $entry) => $entry['off']
                ? self::EMOJI_OFF . " {$entry['time']} - вимкнули"
                : self::EMOJI_ON . " {$entry['time']} - увімкнули",
            array_slice(array_reverse([...$entries ?? [], ...($current ? [$current] : [])]), 0, $journalSize)
        );

        $compose = function () use ($header, $status, &$upcoming, &$journal): string {
            $text = $header . "\n" . $status;

            if (!empty($upcoming)) {
                $text .= "\n\nЗаплановано:\n" . implode("\n", $upcoming);
            }

            if (!empty($journal)) {
                // Label the journal only when it needs to be told apart from the upcoming switches
                $text .= "\n\n" . (empty($upcoming) ? '' : "Історія:\n") . implode("\n", $journal);
            }

            return $text;
        };

        $text = $compose();

        while (self::popupLength($text) > self::POPUP_LIMIT && (count($journal) > 1 || count($upcoming) > 1)) {
            // Trim the longer list, the journal first on a tie (upcoming switches matter more)
            count($journal) >= count($upcoming) && count($journal) > 1
                ? array_pop($journal)
                : array_pop($upcoming);

            $text = $compose();
        }

        return $text;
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
            "Тепер бот надсилає сповіщення *тільки для обраних вами черг*:\n\n" .
            "• у повідомленні будуть лише рядки про ваші черги;\n" .
            "• загальні оголошення без черг теж приходитимуть;\n" .
            "• оновлення лише про інші черги більше не надсилатимуться\.\n\n" .
            "*Якщо ви ще не обрали черги, сповіщення більше не приходитимуть*\. " .
            "Оберіть їх кнопкою *\"" . self::BUTTON_GROUPS . "\"*\.\n\n" .
            "Там же є кнопка *\"" . self::BUTTON_SOUND_ON . "\"*\. " .
            "Натисніть її, щоб сповіщення приходили *без звуку*\. За замовчуванням звук увімкнено\.\n\n" .
            "Усю інформацію з сайту Закарпаттяобленерго, як і раніше, можна переглянути кнопкою *\"" . self::BUTTON_BOARD . "\"*\.";

        return [
            'chat_id' => $chat->unique_id,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'reply_markup' => json_encode(self::persistentKeyboard()),
        ];
    }
}
