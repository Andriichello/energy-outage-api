<?php

namespace App\Helpers;

use App\Models\ScheduleImage;
use App\Models\UpdatedInformation;
use Illuminate\Support\Carbon;

/**
 * Class GroupTimeline.
 *
 * The on/off switches of every group: the planned schedule (the baseline)
 * with the board's directives (what is actually done) on top of it.
 *
 * For each group, the board governs from its first to its last directive for
 * the group: planned switches in between are dropped, and so are the planned
 * switches within `NEAR_BOARD` minutes before its first directive (or after
 * its last one) that switch the same way, since the directive is that switch
 * at its actual time. Elsewhere the plan applies, e.g. a planned "on" fills
 * in until the board posts when the group is actually turned on.
 *
 * Times are kept as minutes since the start of today in Kyiv (negative for
 * yesterday, past `GroupHelper::MINUTES_IN_DAY` for tomorrow), and every
 * entry has the `day` it's on relative to today (-1, 0 or 1).
 */
class GroupTimeline
{
    /**
     * How close (in minutes) a planned switch has to be to the board's first
     * or last directive for a group to be replaced by it.
     *
     * @var int
     */
    public const NEAR_BOARD = 60;

    /**
     * How far ahead (in minutes) upcoming switches are listed. Within a day,
     * a time without a date is never ambiguous.
     *
     * @var int
     */
    public const HORIZON = GroupHelper::MINUTES_IN_DAY;

    /**
     * Provider whose board and schedule are used.
     *
     * @var string
     */
    public const PROVIDER = 'Zakarpattia';

    /**
     * @param array<string, list<array{at: int, off: bool}>> $switches Every group's switches
     *     (chronological, each one changes the group's state).
     * @param int $nowAt Minutes since the start of today in Kyiv.
     * @param bool $hasData Whether there was a schedule or a board to build from.
     * @param Carbon|null $today Start of today in Kyiv (now's day if null).
     */
    public function __construct(
        protected array $switches,
        protected int $nowAt,
        protected bool $hasData,
        protected ?Carbon $today = null
    ) {
        //
    }

    /**
     * Build the timeline from the latest board and the latest parsed schedules
     * of yesterday, today and tomorrow.
     *
     * @param Carbon|null $now
     *
     * @return static
     */
    public static function current(?Carbon $now = null): static
    {
        $now ??= Carbon::now();
        $today = $now->copy()->setTimezone(GroupHelper::TIMEZONE)->startOfDay();

        $board = UpdatedInformation::query()
            ->where('provider', self::PROVIDER)
            ->latest()
            ->first();

        $images = array_map(
            fn (int $offset) => ScheduleImage::latestParsedFor($today->copy()->addDays($offset), self::PROVIDER),
            [-1, 0, 1]
        );

        return static::build($board, array_filter($images), $now);
    }

    /**
     * Build the timeline from the given board and schedule images.
     *
     * The board's directives have no date, so the board is taken to be of the
     * day it was fetched on (or the day before, if it runs past midnight and
     * was fetched before its first directive, see `GroupHelper::directives()`).
     * Boards older than yesterday are ignored, and so are images that weren't
     * parsed or aren't for yesterday, today or tomorrow.
     *
     * @param UpdatedInformation|null $board
     * @param ScheduleImage[] $images
     * @param Carbon|null $now
     *
     * @return static
     */
    public static function build(?UpdatedInformation $board, array $images, ?Carbon $now = null): static
    {
        $local = ($now ?? Carbon::now())->copy()->setTimezone(GroupHelper::TIMEZONE);
        $today = $local->copy()->startOfDay();

        $plans = [];

        foreach ($images as $image) {
            $offset = self::dayOffset($image->date, $today);

            if ($image->isParsed() && $offset >= -1 && $offset <= 1) {
                $plans[$offset] = $image;
            }
        }

        $planned = self::planned($plans);
        $actual = self::actual($board, $today);

        $switches = [];

        foreach (GroupHelper::AVAILABLE_GROUPS as $group) {
            $switches[$group] = self::merge($planned[$group], $actual[$group] ?? []);
        }

        return new static(
            $switches,
            $local->hour * 60 + $local->minute,
            !empty($plans) || $actual !== null,
            $today
        );
    }

    /**
     * Whether there was a schedule or a board to build the timeline from.
     *
     * @return bool
     */
    public function hasData(): bool
    {
        return $this->hasData;
    }

    /**
     * Start of the timeline's today in Kyiv, that entries' `day` is relative to.
     *
     * @return Carbon
     */
    public function today(): Carbon
    {
        return ($this->today ?? Carbon::now(GroupHelper::TIMEZONE)->startOfDay())->copy();
    }

    /**
     * Every group's switches up to now (oldest first).
     *
     * @return array<string, list<array{time: string, off: bool, day: int}>>
     */
    public function history(): array
    {
        return array_map(
            fn (array $switches) => array_map(
                [self::class, 'entry'],
                array_values(array_filter($switches, fn (array $switch) => $switch['at'] <= $this->nowAt))
            ),
            $this->switches
        );
    }

    /**
     * Every group's switches after now, within `HORIZON` (soonest first).
     *
     * @return array<string, list<array{time: string, off: bool, day: int}>>
     */
    public function upcoming(): array
    {
        return array_map(
            fn (array $switches) => array_map(
                [self::class, 'entry'],
                array_values(array_filter(
                    $switches,
                    fn (array $switch) => $switch['at'] > $this->nowAt && $switch['at'] <= $this->nowAt + self::HORIZON
                ))
            ),
            $this->switches
        );
    }

    /**
     * The times every group is turned off at after now, within `HORIZON`
     * (soonest first, in Kyiv).
     *
     * @return array<string, list<Carbon>>
     */
    public function upcomingOutages(): array
    {
        $today = $this->today();

        return array_map(
            fn (array $entries) => array_values(array_map(
                function (array $entry) use ($today) {
                    [$hours, $minutes] = array_map('intval', explode(':', $entry['time']));

                    // By the wall clock, so days with a DST switch are right too
                    return $today->copy()->addDays($entry['day'])->setTime($hours, $minutes);
                },
                array_filter($entries, fn (array $entry) => $entry['off'])
            )),
            $this->upcoming()
        );
    }

    /**
     * Every group's current state and the time it switched to it. Groups
     * without past switches are considered to be on.
     *
     * @return array<string, array{off: bool, since: string|null, day: int|null}>
     */
    public function currentStatuses(): array
    {
        return array_map(function (array $entries) {
            $last = end($entries);

            return $last === false
                ? ['off' => false, 'since' => null, 'day' => null]
                : ['off' => $last['off'], 'since' => $last['time'], 'day' => $last['day']];
        }, $this->history());
    }

    /**
     * Turn the schedules (by day offset) into every group's planned switches.
     * Groups start as on, and a day without a schedule keeps the state the
     * previous day ended with.
     *
     * @param array<int, ScheduleImage> $plans
     *
     * @return array<string, list<array{at: int, off: bool}>>
     */
    protected static function planned(array $plans): array
    {
        ksort($plans);

        $minutesPerSlot = intdiv(GroupHelper::MINUTES_IN_DAY, ScheduleImageParser::SLOTS);
        $planned = [];

        foreach (GroupHelper::AVAILABLE_GROUPS as $group) {
            $planned[$group] = [];
            $state = false;

            foreach ($plans as $offset => $image) {
                foreach (array_values($image->slots[$group] ?? []) as $slot => $off) {
                    if ((bool) $off !== $state) {
                        $state = (bool) $off;
                        $planned[$group][] = [
                            'at' => $offset * GroupHelper::MINUTES_IN_DAY + $slot * $minutesPerSlot,
                            'off' => $state,
                        ];
                    }
                }
            }
        }

        return $planned;
    }

    /**
     * Turn the board's directives into every group's directives, timed
     * relative to today. Returns null if there's no board or it's too old.
     *
     * @param UpdatedInformation|null $board
     * @param Carbon $today Start of today in Kyiv.
     *
     * @return array<string, list<array{at: int, off: bool}>>|null
     */
    protected static function actual(?UpdatedInformation $board, Carbon $today): ?array
    {
        if ($board === null) {
            return null;
        }

        $directives = GroupHelper::directives($board->paragraphs);
        $fetched = ($board->fetched_at ?? Carbon::now())->copy()->setTimezone(GroupHelper::TIMEZONE);
        $day = $fetched->copy()->startOfDay();

        // Fetched past midnight, before the board's first directive: it's still
        // the previous day's board, with directives running into the next day
        if (!empty($directives) && end($directives)['day'] > 0
            && $fetched->hour * 60 + $fetched->minute < $directives[0]['at']) {
            $day->subDay();
        }

        $offset = self::dayOffset($day, $today);

        if ($offset < -1 || $offset > 0) {
            return null;
        }

        $actual = [];

        foreach ($directives as $directive) {
            foreach ($directive['groups'] as $group) {
                $actual[$group][] = [
                    'at' => $offset * GroupHelper::MINUTES_IN_DAY + $directive['at'],
                    'off' => $directive['off'],
                ];
            }
        }

        return $actual;
    }

    /**
     * Merge a group's planned switches with its directives (see the class
     * description), keeping only the switches that change the state.
     *
     * @param list<array{at: int, off: bool}> $planned
     * @param list<array{at: int, off: bool}> $directives Chronological.
     *
     * @return list<array{at: int, off: bool}>
     */
    protected static function merge(array $planned, array $directives): array
    {
        if (!empty($directives)) {
            $first = $directives[0];
            $last = end($directives);

            $planned = array_filter($planned, fn (array $switch) => !(
                ($switch['at'] >= $first['at'] && $switch['at'] <= $last['at'])
                || ($switch['at'] < $first['at'] && $switch['at'] >= $first['at'] - self::NEAR_BOARD
                    && $switch['off'] === $first['off'])
                || ($switch['at'] > $last['at'] && $switch['at'] <= $last['at'] + self::NEAR_BOARD
                    && $switch['off'] === $last['off'])
            ));
        }

        // Stable sort with the planned switches first, so a directive at the
        // same time as a planned switch wins
        $events = [...array_values($planned), ...$directives];
        usort($events, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        // The state before the first event is unknown, so a first "on" directive
        // is a switch too (the group was off before the board's day)
        $switches = [];
        $state = null;

        foreach ($events as $event) {
            if ($event['off'] !== $state) {
                $state = $event['off'];
                $switches[] = $event;
            }
        }

        return $switches;
    }

    /**
     * Turn a switch into an entry with its local time and day.
     *
     * @param array{at: int, off: bool} $switch
     *
     * @return array{time: string, off: bool, day: int}
     */
    protected static function entry(array $switch): array
    {
        $day = (int) floor($switch['at'] / GroupHelper::MINUTES_IN_DAY);
        $minute = $switch['at'] - $day * GroupHelper::MINUTES_IN_DAY;

        return [
            'time' => sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60),
            'off' => $switch['off'],
            'day' => $day,
        ];
    }

    /**
     * Number of calendar days from today to the given date (negative if it's
     * in the past).
     *
     * @param Carbon $date
     * @param Carbon $today
     *
     * @return int
     */
    protected static function dayOffset(Carbon $date, Carbon $today): int
    {
        return (int) round(
            Carbon::parse($today->toDateString(), 'UTC')->diffInDays(Carbon::parse($date->toDateString(), 'UTC'), false)
        );
    }
}
