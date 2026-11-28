<?php

namespace App\Helpers;

use Illuminate\Support\Carbon;

/**
 * Class GroupHelper.
 */
class GroupHelper
{
    /**
     * Timezone the provider's directive times are published in.
     *
     * @var string
     */
    public const TIMEZONE = 'Europe/Kyiv';

    /**
     * Number of minutes in a day.
     *
     * @var int
     */
    public const MINUTES_IN_DAY = 24 * 60;

    /**
     * How far back (in minutes) a directive's time has to be compared to the
     * previous directive on the board to be considered the next day's.
     *
     * @var int
     */
    public const DAY_ROLLOVER_GAP = 12 * 60;

    /**
     * Available electricity groups for users to subscribe to.
     *
     * @var array
     */
    public const AVAILABLE_GROUPS = [
        '1-1', '1-2',
        '2-1', '2-2',
        '3-1', '3-2',
        '4-1', '4-2',
        '5-1', '5-2',
        '6-1', '6-2',
    ];

    /**
     * Available electricity groups for users to subscribe to.
     *
     * @var array
     */
    public const GROUP_ALIASES = [
        '1.1' => '1-1',
        '1.2' => '1-2',
        '2.1' => '2-1',
        '2.2' => '2-2',
        '3.1' => '3-1',
        '3.2' => '3-2',
        '4.1' => '4-1',
        '4.2' => '4-2',
        '5.1' => '5-1',
        '5.2' => '5-2',
        '6.1' => '6-1',
        '6.2' => '6-2',
    ];

    /**
     * Extract electricity groups from a text paragraph.
     *
     * Groups are formatted as "X-Y" where X is the main group number
     * and Y is the subgroup number (e.g., "3-1", "5-2").
     *
     * @param string $text
     *
     * @return array
     */
    public static function extractGroups(string $text): array
    {
        // Match patterns like "3-1", "5-2", "10-3", etc.
        preg_match_all('/\b(\d+)-(\d+)\b/', $text, $matches);
        // Match patterns like "3.1", "5.2", "10.3", etc.
        preg_match_all('/\b(\d+)\.(\d+)\b/', $text, $aliasMatches);

        if (!empty($aliasMatches[0]) && is_array($aliasMatches[0])) {
            foreach ($aliasMatches[0] as $aliasMatch) {
                if (!isset(self::GROUP_ALIASES[$aliasMatch])) {
                    continue;
                }

                $matches[0][] = self::GROUP_ALIASES[$aliasMatch];
            }
        }

        if (empty($matches[0])) {
            return [];
        }

        // Return unique groups found in the text
        return array_unique($matches[0]);
    }

    /**
     * Check if any of the user's interested groups are mentioned in the text.
     *
     * @param string $text
     * @param array|null $interestedGroups
     *
     * @return bool
     */
    public static function containsInterestedGroups(string $text, ?array $interestedGroups): bool
    {
        if (empty($interestedGroups)) {
            return false;
        }

        $foundGroups = self::extractGroups($text);

        if (empty($foundGroups)) {
            return false;
        }

        // Check if any of the user's interested groups are in the found groups
        return !empty(array_intersect($interestedGroups, $foundGroups));
    }

    /**
     * Parse a directive paragraph from the provider's board, e.g.
     * "В 04:00 відключаємо приєднання по ГПВ 2-1, 4-1, 6-1, 6-2 чергу".
     *
     * Returns null for paragraphs that aren't on/off directives.
     *
     * @param string $paragraph
     *
     * @return array{time: string, off: bool, groups: string[]}|null
     */
    public static function parseDirective(string $paragraph): ?array
    {
        if (!preg_match('/(\d{1,2})[:.](\d{2})\s+(\S+)/u', $paragraph, $matches)) {
            return null;
        }

        $verb = mb_strtolower($matches[3]);

        // Check "off" verbs first, since "відключаємо" contains "ключаємо" too
        if (preg_match('/^(відключ|вимик|вимкн)/u', $verb)) {
            $off = true;
        } elseif (preg_match('/^(включ|вмик|увімкн|вімкн)/u', $verb)) {
            $off = false;
        } else {
            return null;
        }

        $groups = array_values(array_intersect(
            self::extractGroups($paragraph),
            self::AVAILABLE_GROUPS
        ));

        if (empty($groups)) {
            return null;
        }

        return [
            'time' => sprintf('%02d:%s', $matches[1], $matches[2]),
            'off' => $off,
            'groups' => $groups,
        ];
    }

    /**
     * Resolve the on/off history of every group by replaying the board's
     * directives (in chronological order, see `directives()`) up to the
     * current local time. `day` is the index of the board's day the switch
     * happened on (1 for directives past midnight, see `directives()`).
     *
     * Repeated directives that don't change a group's state (e.g. "turn off"
     * for a group that is already off) are skipped, so every entry is a switch.
     *
     * @param array $paragraphs
     * @param Carbon|null $now
     *
     * @return array<string, list<array{time: string, off: bool, day: int}>>
     */
    public static function history(array $paragraphs, ?Carbon $now = null): array
    {
        return self::replay($paragraphs, $now)['past'];
    }

    /**
     * Resolve the upcoming switches of every group: the board's directives
     * scheduled after the current local time (soonest first).
     *
     * Like in `history()`, directives that don't change a group's state are
     * skipped, taking the group's current state into account (e.g. "turn off"
     * at 22:15 for a group that is already off isn't an upcoming switch).
     *
     * @param array $paragraphs
     * @param Carbon|null $now
     *
     * @return array<string, list<array{time: string, off: bool, day: int}>>
     */
    public static function upcoming(array $paragraphs, ?Carbon $now = null): array
    {
        return self::replay($paragraphs, $now)['upcoming'];
    }

    /**
     * Replay all the board's directives in chronological order and split each
     * group's switches into past ones (up to the current local time) and
     * upcoming ones (after it).
     *
     * @param array $paragraphs
     * @param Carbon|null $now
     *
     * @return array{
     *     past: array<string, list<array{time: string, off: bool, day: int}>>,
     *     upcoming: array<string, list<array{time: string, off: bool, day: int}>>
     * }
     */
    protected static function replay(array $paragraphs, ?Carbon $now = null): array
    {
        $past = array_fill_keys(self::AVAILABLE_GROUPS, []);
        $upcoming = array_fill_keys(self::AVAILABLE_GROUPS, []);
        $states = [];

        $directives = self::directives($paragraphs);

        if (empty($directives)) {
            return ['past' => $past, 'upcoming' => $upcoming];
        }

        $local = ($now ?? Carbon::now())->copy()->setTimezone(self::TIMEZONE);
        $nowAt = $local->hour * 60 + $local->minute;

        // If the board runs past midnight and the current time is earlier than
        // its first directive, then it's already the board's next day
        if (end($directives)['day'] > 0 && $nowAt < $directives[0]['at']) {
            $nowAt += self::MINUTES_IN_DAY;
        }

        foreach ($directives as $directive) {
            foreach ($directive['groups'] as $group) {
                if (($states[$group] ?? null) === $directive['off']) {
                    continue;
                }

                $states[$group] = $directive['off'];
                $entry = ['time' => $directive['time'], 'off' => $directive['off'], 'day' => $directive['day']];

                if ($directive['at'] > $nowAt) {
                    $upcoming[$group][] = $entry;
                } else {
                    $past[$group][] = $entry;
                }
            }
        }

        return ['past' => $past, 'upcoming' => $upcoming];
    }

    /**
     * Parse the board's directives and put them in chronological order.
     *
     * Directive times have no date, so the day is inferred from the board's
     * order: a directive whose time is far earlier (more than `DAY_ROLLOVER_GAP`
     * minutes) than the previous one's starts the next day, e.g. "00:30" after
     * "21:30" at the bottom of the board. Smaller steps back are treated as
     * out-of-order directives of the same day.
     *
     * @param array $paragraphs
     *
     * @return list<array{time: string, off: bool, groups: string[], day: int, at: int}>
     *     where `at` is the minutes since the start of the board's first day
     */
    public static function directives(array $paragraphs): array
    {
        $directives = [];
        $day = 0;
        $previous = null;

        foreach ($paragraphs as $paragraph) {
            $directive = self::parseDirective($paragraph);

            if ($directive === null) {
                continue;
            }

            [$hours, $minutes] = array_map('intval', explode(':', $directive['time']));
            $minute = $hours * 60 + $minutes;

            if ($previous !== null && $previous - $minute > self::DAY_ROLLOVER_GAP) {
                $day++;
            }

            $previous = $minute;
            $directives[] = [...$directive, 'day' => $day, 'at' => $day * self::MINUTES_IN_DAY + $minute];
        }

        // Stable sort, so directives with the same time keep the board's order
        usort($directives, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $directives;
    }

    /**
     * Resolve the current on/off state of every group (see `history()`).
     *
     * Groups that no past directive mentions are considered to be on.
     *
     * @param array $paragraphs
     * @param Carbon|null $now
     *
     * @return array<string, array{off: bool, since: string|null, day: int|null}>
     */
    public static function currentStatuses(array $paragraphs, ?Carbon $now = null): array
    {
        return array_map(function (array $entries) {
            $last = end($entries);

            return $last === false
                ? ['off' => false, 'since' => null, 'day' => null]
                : ['off' => $last['off'], 'since' => $last['time'], 'day' => $last['day']];
        }, self::history($paragraphs, $now));
    }

    /**
     * Check if the user should be notified about the given (newly added)
     * paragraphs of the board:
     * - users without interested groups don't get notified at all (they have
     *   to select groups first);
     * - others only if any paragraph mentions one of their groups, or mentions
     *   no group at all (general notices can affect any group).
     *
     * @param array $paragraphs
     * @param array|null $interestedGroups
     *
     * @return bool
     */
    public static function shouldNotify(array $paragraphs, ?array $interestedGroups): bool
    {
        if (empty($interestedGroups)) {
            return false;
        }

        return !empty(self::relevantParagraphs($paragraphs, $interestedGroups));
    }

    /**
     * Filter the given paragraphs down to the ones relevant to the user: those
     * that mention one of the user's interested groups, or no group at all
     * (general notices). Users without interested groups get all paragraphs.
     *
     * @param array $paragraphs
     * @param array|null $interestedGroups
     *
     * @return string[]
     */
    public static function relevantParagraphs(array $paragraphs, ?array $interestedGroups): array
    {
        if (empty($interestedGroups)) {
            return array_values($paragraphs);
        }

        return array_values(array_filter($paragraphs, function (string $paragraph) use ($interestedGroups) {
            $groups = array_intersect(self::extractGroups($paragraph), self::AVAILABLE_GROUPS);

            return empty($groups) || !empty(array_intersect($interestedGroups, $groups));
        }));
    }

    /**
     * Check if any paragraph in the array contains the user's interested groups.
     *
     * @param array $paragraphs
     * @param array|null $interestedGroups
     *
     * @return bool
     */
    public static function paragraphsContainInterestedGroups(array $paragraphs, ?array $interestedGroups): bool
    {
        if (empty($interestedGroups) || empty($paragraphs)) {
            return false;
        }

        foreach ($paragraphs as $paragraph) {
            if (self::containsInterestedGroups($paragraph, $interestedGroups)) {
                return true;
            }
        }

        return false;
    }
}
