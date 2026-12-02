<?php

namespace App\Helpers;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Class ScheduleTitleReader.
 *
 * Reads the date from the title of a schedule image ("Прогнозовані години
 * включення/відключення електроенергії на 02.12.2026р.") with Tesseract OCR.
 *
 * Only English data is needed: the Cyrillic words come out as noise, but the
 * date is read fine.
 */
class ScheduleTitleReader
{
    /**
     * Read the date from the image's title.
     *
     * Returns null (and logs why) if the title can't be found or read, e.g.
     * when Tesseract isn't installed, so the caller can fall back to another
     * way of telling the date.
     *
     * @param string $binary Image contents.
     *
     * @return Carbon|null The date (at the start of the day in Kyiv).
     */
    public function date(string $binary): ?Carbon
    {
        try {
            $title = ScheduleImageParser::titleImage($binary);

            $result = Process::input($title)
                ->timeout(30)
                ->run([config('services.tesseract.binary'), 'stdin', 'stdout', '--psm', '7', '-l', 'eng']);
        } catch (Throwable $e) {
            Log::warning('Failed to read the schedule image title', ['exception' => $e->getMessage()]);

            return null;
        }

        if (!$result->successful()) {
            Log::warning('Failed to read the schedule image title', [
                'exit_code' => $result->exitCode(),
                'error' => $result->errorOutput(),
            ]);

            return null;
        }

        $date = self::parseDate($result->output());

        if ($date === null) {
            Log::warning('No date in the schedule image title', ['text' => $result->output()]);
        }

        return $date;
    }

    /**
     * Find a date formatted as "DD.MM.YYYY" in the text (the last one, since
     * the title ends with it).
     *
     * @param string $text
     *
     * @return Carbon|null
     */
    public static function parseDate(string $text): ?Carbon
    {
        if (!preg_match_all('/(?<!\d)(\d{2})[.,](\d{2})[.,](\d{4})(?!\d)/', $text, $matches, PREG_SET_ORDER)) {
            return null;
        }

        [, $day, $month, $year] = end($matches);

        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        return Carbon::create((int) $year, (int) $month, (int) $day, 0, 0, 0, GroupHelper::TIMEZONE);
    }
}
