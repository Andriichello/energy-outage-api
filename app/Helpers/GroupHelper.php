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
     * Check if the user should be notified about the given (newly added)
     * paragraphs of the board:
     * only if any paragraph mentions one of their groups, or mentions no group
     * at all (general notices can affect any group). So users without
     * interested groups get notified only about general notices.
     *
     * @param array $paragraphs
     * @param array|null $interestedGroups
     *
     * @return bool
     */
    public static function shouldNotify(array $paragraphs, ?array $interestedGroups): bool
    {
        return !empty(self::relevantParagraphs($paragraphs, $interestedGroups ?? []));
    }

    /**
     * Filter the given paragraphs down to the ones relevant to the user: those
     * that mention one of the user's interested groups, or no group at all
     * (general notices). An empty list of groups keeps only general notices,
     * while null means no filtering at all (all paragraphs are kept).
     *
     * @param array $paragraphs
     * @param array|null $interestedGroups
     *
     * @return string[]
     */
    public static function relevantParagraphs(array $paragraphs, ?array $interestedGroups): array
    {
        if ($interestedGroups === null) {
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
