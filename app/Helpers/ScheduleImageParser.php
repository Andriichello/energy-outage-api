<?php

namespace App\Helpers;

use GdImage;
use RuntimeException;

/**
 * Class ScheduleImageParser.
 *
 * Parses the provider's schedule image ("Прогнозовані години включення/відключення
 * електроенергії"): a table with a row per subgroup (1-1 … 6-2, top to bottom)
 * and a column per half-hour of the day, where a filled cell means the
 * subgroup is off.
 *
 * The grid is located by its lines rather than by fixed coordinates, so the
 * parser survives the image being resized or shifted a little:
 *  - rows are the bands between long horizontal lines (the last ones, below
 *    the header), all of about the same height;
 *  - columns are 25 evenly spaced vertical lines that cross the rows (the
 *    hour boundaries, since the body has no lines between half-hours).
 */
class ScheduleImageParser
{
    /**
     * Number of hours (columns between hour lines) in the schedule.
     *
     * @var int
     */
    public const HOURS = 24;

    /**
     * Number of half-hour slots in the schedule.
     *
     * @var int
     */
    public const SLOTS = self::HOURS * 2;

    /**
     * A pixel is part of a line (or text) if all its channels are below this.
     *
     * @var int
     */
    protected const DARK_MAX_CHANNEL = 100;

    /**
     * A pixel is blank (not filled) if all its channels are at least this.
     *
     * @var int
     */
    protected const WHITE_MIN_CHANNEL = 225;

    /**
     * Minimum share of the image's width a horizontal line has to span.
     *
     * @var float
     */
    protected const HORIZONTAL_LINE_COVERAGE = 0.5;

    /**
     * Minimum share of the rows' height a vertical line has to span.
     *
     * @var float
     */
    protected const VERTICAL_LINE_COVERAGE = 0.8;

    /**
     * Bands between horizontal lines lower than this are gaps, not rows
     * (e.g. the white space between two groups of rows).
     *
     * @var int
     */
    protected const MIN_ROW_HEIGHT = 12;

    /**
     * How much row heights and hour widths may differ from their median.
     *
     * @var float
     */
    protected const SPACING_TOLERANCE = 0.2;

    /**
     * Share of a cell (from each side) skipped when checking its fill, so the
     * borders and anti-aliasing don't count.
     *
     * @var float
     */
    protected const CELL_MARGIN = 0.25;

    /**
     * Minimum share of a cell's (inner) pixels that must be non-white for the
     * cell to count as filled.
     *
     * @var float
     */
    protected const FILLED_RATIO = 0.85;

    /**
     * Maximum share of a cell's (inner) pixels that may be non-white for the
     * cell to count as blank. Cells in between are partly filled, which the
     * schedule doesn't have (e.g. it switched to quarter-hours), so they fail
     * the parsing instead of being guessed.
     *
     * @var float
     */
    protected const BLANK_RATIO = 0.15;

    /**
     * How much (in any channel) a filled cell's color may differ from the color
     * of its subgroup's label. A cell of another color has a meaning the parser
     * doesn't know (e.g. a "possible outage" shade), so it fails the parsing.
     *
     * @var int
     */
    protected const CELL_COLOR_TOLERANCE = 60;

    /**
     * How much (in any channel) the labels of subgroups of the same group
     * (e.g. 1-1 and 1-2) may differ, since they're painted the same color.
     *
     * @var int
     */
    protected const LABEL_COLOR_TOLERANCE = 30;

    /**
     * How far (in pixels) left of the hour columns the labels' column is looked for.
     *
     * @var int
     */
    protected const LABEL_SEARCH_WIDTH = 60;

    /**
     * Parse the image into the half-hour slots of each subgroup.
     *
     * @param string $binary Image contents (PNG, JPEG, …).
     * @param string[] $groups Subgroups in the order of the image's rows.
     *
     * @return array<string, bool[]> Subgroup => 48 slots (true if off),
     *     where slot `i` starts at `i * 30` minutes since midnight.
     *
     * @throws RuntimeException If the image can't be read or its grid isn't found.
     */
    public static function parse(string $binary, array $groups = GroupHelper::AVAILABLE_GROUPS): array
    {
        $image = self::load($binary);

        $groups = array_values($groups);
        $rows = self::rows($image, count($groups));
        $hours = self::hourLines($image, $rows);
        $labels = self::labelColors($image, $rows, $hours[0], $groups);

        $schedule = [];

        foreach ($groups as $index => $group) {
            [$top, $bottom] = $rows[$index];

            for ($slot = 0; $slot < self::SLOTS; $slot++) {
                $left = $hours[intdiv($slot, 2)];
                $right = $hours[intdiv($slot, 2) + 1];
                $middle = ($left + $right) / 2;

                [$ratio, $color] = $slot % 2 === 0
                    ? self::cellFill($image, $left, $middle, $top, $bottom)
                    : self::cellFill($image, $middle, $right, $top, $bottom);

                if ($ratio > self::BLANK_RATIO && $ratio < self::FILLED_RATIO) {
                    throw new RuntimeException(sprintf(
                        'Schedule image cell of %s at %s is partly filled (%d%%).',
                        $group, self::slotTime($slot), round($ratio * 100)
                    ));
                }

                $filled = $ratio >= self::FILLED_RATIO;

                if ($filled && self::colorDistance($color, $labels[$index]) > self::CELL_COLOR_TOLERANCE) {
                    throw new RuntimeException(sprintf(
                        'Schedule image cell of %s at %s has an unexpected color %s (the label is %s).',
                        $group, self::slotTime($slot), self::hex($color), self::hex($labels[$index])
                    ));
                }

                $schedule[$group][$slot] = $filled;
            }
        }

        return $schedule;
    }

    /**
     * Crop the title of the table ("Прогнозовані години … на 02.12.2026р."),
     * the topmost row above the hour columns, and scale it up for OCR.
     *
     * @param string $binary Image contents (PNG, JPEG, …).
     * @param int $scale How many times to enlarge the crop.
     * @param int $rowCount Number of subgroup rows in the table.
     *
     * @return string PNG contents.
     *
     * @throws RuntimeException If the image can't be read or its grid isn't found.
     */
    public static function titleImage(string $binary, int $scale = 3, int $rowCount = 12): string
    {
        $image = self::load($binary);

        $rows = self::rows($image, $rowCount);
        $hours = self::hourLines($image, $rows);
        [$top, $bottom] = self::bands($image)[0];

        if ($top >= $rows[0][0]) {
            throw new RuntimeException('Schedule image has no title above its rows.');
        }

        // Stay clear of the column's border lines
        $left = (int) ceil($hours[0]) + 2;
        $right = (int) floor($hours[self::HOURS]) - 2;
        $width = $right - $left + 1;
        $height = $bottom - $top + 1;

        $title = imagecreatetruecolor($width * $scale, $height * $scale);
        imagecopyresampled($title, $image, 0, 0, $left, $top, $width * $scale, $height * $scale, $width, $height);

        ob_start();
        imagepng($title);

        return ob_get_clean();
    }

    /**
     * Load the image as a true color one.
     *
     * @param string $binary
     *
     * @return GdImage
     *
     * @throws RuntimeException If the image can't be read.
     */
    protected static function load(string $binary): GdImage
    {
        $image = @imagecreatefromstring($binary);

        if ($image === false) {
            throw new RuntimeException('Schedule image can\'t be read.');
        }

        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $image;
    }

    /**
     * Turn half-hour slots into off intervals, e.g.
     * `[['from' => '08:00', 'to' => '10:00'], ['from' => '17:00', 'to' => '24:00']]`.
     *
     * @param bool[] $slots
     *
     * @return list<array{from: string, to: string}>
     */
    public static function intervals(array $slots): array
    {
        $intervals = [];
        $start = null;

        foreach (array_values($slots) as $slot => $off) {
            if ($off && $start === null) {
                $start = $slot;
            } elseif (!$off && $start !== null) {
                $intervals[] = ['from' => self::slotTime($start), 'to' => self::slotTime($slot)];
                $start = null;
            }
        }

        if ($start !== null) {
            $intervals[] = ['from' => self::slotTime($start), 'to' => self::slotTime(count($slots))];
        }

        return $intervals;
    }

    /**
     * Format the start time of a half-hour slot ("24:00" for the day's end).
     *
     * @param int $slot
     *
     * @return string
     */
    protected static function slotTime(int $slot): string
    {
        return sprintf('%02d:%02d', intdiv($slot, 2), ($slot % 2) * 30);
    }

    /**
     * Find the table's rows: the last `$count` bands between horizontal lines
     * that are high enough to be rows, which must all be about the same height.
     *
     * @param GdImage $image
     * @param int $count
     *
     * @return list<array{0: int, 1: int}> Top and bottom y of each row (inclusive).
     */
    protected static function rows(GdImage $image, int $count): array
    {
        $bands = self::bands($image);

        if (count($bands) < $count) {
            throw new RuntimeException(sprintf(
                'Schedule image has %d rows, expected at least %d.', count($bands), $count
            ));
        }

        $rows = array_slice($bands, -$count);
        $heights = array_map(fn (array $row) => $row[1] - $row[0], $rows);

        if (!self::evenlySpaced($heights)) {
            throw new RuntimeException('Schedule image rows have different heights.');
        }

        // The band above the rows (the header) must not look like a row too,
        // otherwise there are more subgroups than expected
        if (count($bands) > $count) {
            [$top, $bottom] = $bands[count($bands) - $count - 1];

            if (self::evenlySpaced([...$heights, $bottom - $top])) {
                throw new RuntimeException(sprintf('Schedule image has more than %d rows.', $count));
            }
        }

        return $rows;
    }

    /**
     * Find the color of each row's label (the subgroup's cell left of the hour
     * columns), and check that subgroups of the same group (e.g. 1-1 and 1-2)
     * share it, which tells the rows are matched to the right subgroups.
     *
     * @param GdImage $image
     * @param list<array{0: int, 1: int}> $rows
     * @param float $gridLeft The x of the first hour line.
     * @param list<string> $groups
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    protected static function labelColors(GdImage $image, array $rows, float $gridLeft, array $groups): array
    {
        $colors = [];

        foreach ($rows as $index => [$top, $bottom]) {
            $middle = intdiv($top + $bottom, 2);
            $edge = null;

            // The label's right edge: the first colored pixel left of the hour columns
            for ($x = (int) floor($gridLeft) - 1; $x >= max(0, $gridLeft - self::LABEL_SEARCH_WIDTH); $x--) {
                $color = self::rgb($image, $x, $middle);

                if (min($color) < self::WHITE_MIN_CHANNEL && max($color) >= self::DARK_MAX_CHANNEL) {
                    $edge = $x;
                    break;
                }
            }

            if ($edge === null) {
                throw new RuntimeException("Schedule image has no label for {$groups[$index]}.");
            }

            // Average a narrow strip along the edge, away from the label's text
            $colors[] = self::averageColor(
                $image,
                max(0, $edge - 8),
                $edge - 2,
                $top + (int) round(($bottom - $top) * self::CELL_MARGIN),
                $bottom - (int) round(($bottom - $top) * self::CELL_MARGIN)
            );
        }

        foreach ($groups as $index => $group) {
            $next = $groups[$index + 1] ?? null;

            if ($next !== null
                && strtok($group, '-') === strtok($next, '-')
                && self::colorDistance($colors[$index], $colors[$index + 1]) > self::LABEL_COLOR_TOLERANCE
            ) {
                throw new RuntimeException(sprintf(
                    'Schedule image labels of %s and %s have different colors (%s and %s).',
                    $group, $next, self::hex($colors[$index]), self::hex($colors[$index + 1])
                ));
            }
        }

        return $colors;
    }

    /**
     * Find the bands between long horizontal lines that are high enough to be
     * rows of the table (the title, the header and the subgroups' rows).
     *
     * @param GdImage $image
     *
     * @return list<array{0: int, 1: int}> Top and bottom y of each band (inclusive).
     */
    protected static function bands(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);

        $isLine = [];

        for ($y = 0; $y < $height; $y++) {
            $dark = 0;

            for ($x = 0; $x < $width; $x++) {
                $dark += (int) self::isDark($image, $x, $y);
            }

            $isLine[$y] = $dark >= $width * self::HORIZONTAL_LINE_COVERAGE;
        }

        $bands = [];

        foreach (self::runs($isLine, false) as [$top, $bottom]) {
            // Skip the space above the first line and below the last one
            if ($top === 0 || $bottom === $height - 1) {
                continue;
            }

            if ($bottom - $top + 1 >= self::MIN_ROW_HEIGHT) {
                $bands[] = [$top, $bottom];
            }
        }

        return $bands;
    }

    /**
     * Find the 25 hour lines of the table: evenly spaced vertical lines
     * crossing the rows (the labels' columns to the left are wider or
     * narrower, so they don't fit in).
     *
     * @param GdImage $image
     * @param list<array{0: int, 1: int}> $rows
     *
     * @return list<float> The x of each hour line, from 00:00 to 24:00.
     */
    protected static function hourLines(GdImage $image, array $rows): array
    {
        $width = imagesx($image);
        $total = array_sum(array_map(fn (array $row) => $row[1] - $row[0] + 1, $rows));

        $isLine = [];

        for ($x = 0; $x < $width; $x++) {
            $dark = 0;

            foreach ($rows as [$top, $bottom]) {
                for ($y = $top; $y <= $bottom; $y++) {
                    $dark += (int) self::isDark($image, $x, $y);
                }
            }

            $isLine[$x] = $dark >= $total * self::VERTICAL_LINE_COVERAGE;
        }

        $lines = array_map(
            fn (array $run) => ($run[0] + $run[1]) / 2,
            self::runs($isLine, true)
        );

        for ($start = 0; $start + self::HOURS < count($lines); $start++) {
            $window = array_slice($lines, $start, self::HOURS + 1);
            $gaps = [];

            for ($i = 0; $i < self::HOURS; $i++) {
                $gaps[] = $window[$i + 1] - $window[$i];
            }

            if (self::evenlySpaced($gaps)) {
                return $window;
            }
        }

        throw new RuntimeException('Schedule image has no 24 evenly spaced hour columns.');
    }

    /**
     * Measure how much of a cell (between the given lines) is filled: the
     * share of its inner pixels that aren't white, and their average color.
     *
     * @param GdImage $image
     * @param float $left
     * @param float $right
     * @param int $top
     * @param int $bottom
     *
     * @return array{0: float, 1: array{0: int, 1: int, 2: int}|null}
     */
    protected static function cellFill(GdImage $image, float $left, float $right, int $top, int $bottom): array
    {
        $marginX = ($right - $left) * self::CELL_MARGIN;
        $marginY = ($bottom - $top) * self::CELL_MARGIN;

        $sum = [0, 0, 0];
        $filled = 0;
        $total = 0;

        for ($x = (int) ceil($left + $marginX); $x <= (int) floor($right - $marginX); $x++) {
            for ($y = (int) ceil($top + $marginY); $y <= (int) floor($bottom - $marginY); $y++) {
                $color = self::rgb($image, $x, $y);
                $total++;

                if (min($color) < self::WHITE_MIN_CHANNEL) {
                    $filled++;
                    $sum = [$sum[0] + $color[0], $sum[1] + $color[1], $sum[2] + $color[2]];
                }
            }
        }

        if ($filled === 0) {
            return [0.0, null];
        }

        return [$filled / $total, array_map(fn (int $channel) => (int) round($channel / $filled), $sum)];
    }

    /**
     * Average color of the pixels in the given box (inclusive).
     *
     * @param GdImage $image
     * @param int $left
     * @param int $right
     * @param int $top
     * @param int $bottom
     *
     * @return array{0: int, 1: int, 2: int}
     */
    protected static function averageColor(GdImage $image, int $left, int $right, int $top, int $bottom): array
    {
        $sum = [0, 0, 0];
        $total = 0;

        for ($x = $left; $x <= $right; $x++) {
            for ($y = $top; $y <= $bottom; $y++) {
                $color = self::rgb($image, $x, $y);
                $sum = [$sum[0] + $color[0], $sum[1] + $color[1], $sum[2] + $color[2]];
                $total++;
            }
        }

        return array_map(fn (int $channel) => (int) round($channel / max(1, $total)), $sum);
    }

    /**
     * The largest difference between two colors in any channel.
     *
     * @param array{0: int, 1: int, 2: int}|null $a
     * @param array{0: int, 1: int, 2: int}|null $b
     *
     * @return int
     */
    protected static function colorDistance(?array $a, ?array $b): int
    {
        if ($a === null || $b === null) {
            return PHP_INT_MAX;
        }

        return max(abs($a[0] - $b[0]), abs($a[1] - $b[1]), abs($a[2] - $b[2]));
    }

    /**
     * Format a color as hex (for error messages).
     *
     * @param array{0: int, 1: int, 2: int}|null $color
     *
     * @return string
     */
    protected static function hex(?array $color): string
    {
        return $color === null ? 'none' : sprintf('#%02x%02x%02x', ...$color);
    }

    /**
     * Check if the values are all within the tolerance of their median.
     *
     * @param list<float|int> $values
     *
     * @return bool
     */
    protected static function evenlySpaced(array $values): bool
    {
        sort($values);
        $median = $values[intdiv(count($values), 2)];

        if ($median <= 0) {
            return false;
        }

        foreach ($values as $value) {
            if (abs($value - $median) > $median * self::SPACING_TOLERANCE) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find the runs of consecutive indexes with the given value.
     *
     * @param array<int, bool> $flags
     * @param bool $value
     *
     * @return list<array{0: int, 1: int}> First and last index of each run.
     */
    protected static function runs(array $flags, bool $value): array
    {
        $runs = [];
        $start = null;

        foreach ($flags as $index => $flag) {
            if ($flag === $value && $start === null) {
                $start = $index;
            } elseif ($flag !== $value && $start !== null) {
                $runs[] = [$start, $index - 1];
                $start = null;
            }
        }

        if ($start !== null) {
            $runs[] = [$start, array_key_last($flags)];
        }

        return $runs;
    }

    /**
     * Check if the pixel is dark (a line or text).
     *
     * @param GdImage $image
     * @param int $x
     * @param int $y
     *
     * @return bool
     */
    protected static function isDark(GdImage $image, int $x, int $y): bool
    {
        $color = imagecolorat($image, $x, $y);

        // Called for every pixel, so skip the blending for opaque ones
        if (($color >> 24) & 0x7F) {
            return max(self::rgb($image, $x, $y)) < self::DARK_MAX_CHANNEL;
        }

        return (($color >> 16) & 0xFF) < self::DARK_MAX_CHANNEL
            && (($color >> 8) & 0xFF) < self::DARK_MAX_CHANNEL
            && ($color & 0xFF) < self::DARK_MAX_CHANNEL;
    }

    /**
     * Get the pixel's color, blending transparency onto white.
     *
     * @param GdImage $image
     * @param int $x
     * @param int $y
     *
     * @return array{0: int, 1: int, 2: int}
     */
    protected static function rgb(GdImage $image, int $x, int $y): array
    {
        $color = imagecolorat($image, $x, $y);
        // GD's alpha goes from 0 (opaque) to 127 (transparent)
        $opacity = 1 - (($color >> 24) & 0x7F) / 127;

        return array_map(
            fn (int $channel) => (int) round($channel * $opacity + 255 * (1 - $opacity)),
            [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF]
        );
    }
}
