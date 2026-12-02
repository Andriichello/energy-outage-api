<?php

namespace App\Helpers;

use App\Models\ScheduleImage;
use Bugsnag\BugsnagLaravel\Facades\Bugsnag;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Throwable;

/**
 * Class ZakarpattiaScheduleFetcher.
 *
 * Keeps the outage schedules of all subgroups (for today and tomorrow) in sync
 * with the provider's.
 *
 * The provider publishes the schedule only as an image (shown at
 * https://outage.zakarpat.energy/schedule_queues and linked from
 * https://zakarpat.energy/customers/break-in-electricity-supply/schedule/).
 * Its path is kept in the `pw_gpv_image_today` / `pw_gpv_image_tomorrow`
 * options of the API, with an empty value while there's none (e.g. tomorrow's
 * schedule isn't published yet). Every new image gets a new path, so an image
 * is downloaded, stored and parsed only when its path isn't known yet.
 *
 * An image that can't be parsed is saved as `failed` (so users are told the
 * schedule couldn't be read), the admins are alerted, and the stored image is
 * parsed again on the next syncs, e.g. after the parser is fixed.
 *
 * The time of the last complete check is kept (see `checkedAt()`), so users
 * can see how fresh the schedule is.
 */
class ZakarpattiaScheduleFetcher
{
    /**
     * Provider the schedules are fetched for.
     *
     * @var string
     */
    public const PROVIDER = 'Zakarpattia';

    /**
     * Cache key of the time the schedules were last checked.
     *
     * @var string
     */
    public const CHECKED_AT_KEY = 'schedule_checked_at:' . self::PROVIDER;

    /**
     * Base URL of the provider's API (and of the images it links to).
     *
     * @var string
     */
    public const BASE_URL = 'https://api-outage-zakarpat-energy.inneti.net';

    /**
     * Option keys of the schedule images by the day's name and offset from today.
     *
     * @var array<string, array{0: string, 1: int}>
     */
    public const OPTIONS = [
        'today' => ['pw_gpv_image_today', 0],
        'tomorrow' => ['pw_gpv_image_tomorrow', 1],
    ];

    /**
     * Folder of the provider's images on the `schedule_images` disk.
     *
     * @var string
     */
    public const STORAGE_FOLDER = 'schedules/zakarpattia';

    /**
     * How many days the date read from the title may differ from the expected
     * one to be trusted (e.g. yesterday's image still shown as today's).
     *
     * @var int
     */
    public const MAX_TITLE_DATE_OFFSET = 1;

    /**
     * Status of a day whose image hasn't been published.
     *
     * @var string
     */
    public const MISSING = 'missing';

    /**
     * Status of a day whose image was already fetched (and parsed) before.
     *
     * @var string
     */
    public const UNCHANGED = 'unchanged';

    /**
     * Status of a day whose image was parsed just now.
     *
     * @var string
     */
    public const NEW = 'new';

    /**
     * Status of a day whose image couldn't be fetched or parsed.
     *
     * @var string
     */
    public const FAILED = 'failed';

    /**
     * @param ScheduleTitleReader $titleReader
     * @param ScheduleNotifier $notifier
     */
    public function __construct(
        protected ScheduleTitleReader $titleReader,
        protected ScheduleNotifier $notifier
    ) {
        //
    }

    /**
     * Check the images of today and tomorrow, fetch the new ones and retry
     * the ones that failed. A failure of one day doesn't stop the other one.
     *
     * @param Carbon|null $now
     *
     * @return array<string, array{status: string, image: ScheduleImage|null, error: string|null}>
     *     Keyed by the day's name (`today`, `tomorrow`).
     */
    public function sync(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $today = $now->copy()->setTimezone(GroupHelper::TIMEZONE)->startOfDay();
        $results = [];
        $checked = true;

        foreach (self::OPTIONS as $day => [$optionKey, $offset]) {
            try {
                $results[$day] = $this->syncOption($optionKey, $today->copy()->addDays($offset), $now);
            } catch (Throwable $e) {
                $checked = false;

                Log::error('Failed to sync the schedule image', [
                    'option_key' => $optionKey,
                    'exception' => $e->getMessage(),
                ]);

                Bugsnag::notifyException($e, function ($report) use ($optionKey) {
                    $report->setMetaData(['schedule' => ['option_key' => $optionKey]]);
                });

                $results[$day] = ['status' => self::FAILED, 'image' => null, 'error' => $e->getMessage()];
            }
        }

        // Checked even if an image couldn't be parsed, but not if the provider
        // (or the storage) couldn't be reached
        if ($checked) {
            Cache::forever(self::CHECKED_AT_KEY, $now->toIso8601String());
        }

        return $results;
    }

    /**
     * When the schedules were last checked completely (see `sync()`).
     *
     * @return Carbon|null
     */
    public static function checkedAt(): ?Carbon
    {
        $checkedAt = Cache::get(self::CHECKED_AT_KEY);

        return $checkedAt ? Carbon::parse($checkedAt) : null;
    }

    /**
     * Check the image of the given option: fetch it if it's new, or parse
     * it again if it failed before.
     *
     * @param string $optionKey
     * @param Carbon $expectedDate The date the option's image should be for.
     * @param Carbon $now
     *
     * @return array{status: string, image: ScheduleImage|null, error: string|null}
     *
     * @throws RequestException|TelegramSDKException
     */
    public function syncOption(string $optionKey, Carbon $expectedDate, Carbon $now): array
    {
        $option = $this->option($optionKey);
        $path = $option['value'] ?? '';

        if (empty($path)) {
            return ['status' => self::MISSING, 'image' => null, 'error' => null];
        }

        $image = $this->find($path);

        if ($image?->isParsed()) {
            return ['status' => self::UNCHANGED, 'image' => $image, 'error' => null];
        }

        if ($image) {
            return $this->retry($image, $now);
        }

        try {
            $image = $this->fetchImage($optionKey, $path, $expectedDate, $option['date'] ?? null, $now);
        } catch (UniqueConstraintViolationException) {
            // Fetched by a concurrent sync in the meantime
            $image = $this->find($path);

            return ['status' => self::UNCHANGED, 'image' => $image, 'error' => $image?->error];
        }

        return $this->result($image);
    }

    /**
     * Download the image, store it, parse it and save it (as `failed` if it
     * can't be parsed).
     *
     * The image is stored before it's parsed, so it can be looked into (and
     * parsed again) if parsing fails.
     *
     * @param string $optionKey
     * @param string $path
     * @param Carbon $expectedDate
     * @param string|null $publishedAt
     * @param Carbon $now
     *
     * @return ScheduleImage
     *
     * @throws RequestException|TelegramSDKException
     */
    protected function fetchImage(
        string $optionKey,
        string $path,
        Carbon $expectedDate,
        ?string $publishedAt,
        Carbon $now
    ): ScheduleImage {
        $url = self::BASE_URL . '/' . ltrim($path, '/');
        $binary = $this->download($url);

        $storagePath = self::STORAGE_FOLDER . '/' . ltrim(preg_replace('#^/?media/#', '', $path), '/');
        Storage::disk('schedule_images')->put($storagePath, $binary);

        $image = new ScheduleImage([
            'provider' => self::PROVIDER,
            'source_path' => $path,
            'source_url' => $url,
            'option_key' => $optionKey,
            'storage_path' => $storagePath,
            'image_hash' => hash('sha256', $binary),
            'expected_date' => $expectedDate,
            'date' => $expectedDate,
            'published_at' => $publishedAt ? Carbon::parse($publishedAt) : null,
            'fetched_at' => $now,
        ]);

        $this->parse($image, $binary, $now);
        $image->saveOrFail();

        if (!$image->isParsed()) {
            $this->reportFailure($image);
        }

        return $image;
    }

    /**
     * Parse a failed image again (from the stored copy).
     *
     * The admins are alerted again only if the error changes, and told when
     * the image is finally parsed.
     *
     * @param ScheduleImage $image
     * @param Carbon $now
     *
     * @return array{status: string, image: ScheduleImage|null, error: string|null}
     *
     * @throws RequestException|TelegramSDKException
     */
    protected function retry(ScheduleImage $image, Carbon $now): array
    {
        $disk = Storage::disk('schedule_images');

        $binary = $disk->exists($image->storage_path)
            ? $disk->get($image->storage_path)
            : $this->download($image->source_url);

        $previousError = $image->error;

        $this->parse($image, $binary, $now);
        $image->saveOrFail();

        if ($image->isParsed()) {
            $this->notifier->alertAdmins(sprintf(
                "✅ Графік Закарпаття на %s тепер розпізнано.\n\n%s",
                $image->date->format('d.m.Y'),
                $image->source_url
            ), $image->source_url);
        } elseif ($image->error !== $previousError) {
            $this->reportFailure($image);
        }

        return $this->result($image);
    }

    /**
     * Parse the image's slots and date into the model (not saved). If it
     * can't be parsed, the model gets the `failed` status and the error.
     *
     * @param ScheduleImage $image
     * @param string $binary
     * @param Carbon $now
     *
     * @return void
     * @throws TelegramSDKException
     */
    protected function parse(ScheduleImage $image, string $binary, Carbon $now): void
    {
        try {
            $slots = ScheduleImageParser::parse($binary);
        } catch (RuntimeException $e) {
            $image->fill([
                'status' => ScheduleImage::STATUS_FAILED,
                'error' => $e->getMessage(),
                'slots' => null,
                'parsed_at' => null,
            ]);

            return;
        }

        $titleDate = $this->titleReader->date($binary);

        $image->fill([
            'status' => ScheduleImage::STATUS_PARSED,
            'error' => null,
            'slots' => $slots,
            'title_date' => $titleDate,
            'date' => $this->resolveDate($titleDate, $image->expected_date, $image->source_url),
            'parsed_at' => $now,
        ]);
    }

    /**
     * Decide which date the schedule is for: the one in the image's title if
     * it was read and is close to the expected one (from the option the image
     * was found in), otherwise the expected one (and the admins are alerted).
     *
     * @param Carbon|null $titleDate
     * @param Carbon $expectedDate
     * @param string $url
     *
     * @return Carbon
     * @throws TelegramSDKException
     */
    protected function resolveDate(?Carbon $titleDate, Carbon $expectedDate, string $url): Carbon
    {
        $context = [
            'url' => $url,
            'title_date' => $titleDate?->toDateString(),
            'expected_date' => $expectedDate->toDateString(),
        ];

        // Compare calendar days, the dates may be in different timezones
        $offset = $titleDate === null
            ? null
            : abs(Carbon::parse($titleDate->toDateString())->diffInDays(Carbon::parse($expectedDate->toDateString())));

        if ($offset === null || $offset > self::MAX_TITLE_DATE_OFFSET) {
            Log::warning('Schedule image date taken from its option', $context);

            $this->notifier->alertAdmins(sprintf(
                "⚠️ Не вдалося прочитати дату із заголовка графіка Закарпаття%s, взято дату %s з опції.\n\n%s",
                $titleDate ? ' (прочитано ' . $titleDate->format('d.m.Y') . ')' : '',
                $expectedDate->format('d.m.Y'),
                $url
            ), $url);

            return $expectedDate;
        }

        if ($offset > 0) {
            Log::warning('Schedule image title date differs from the expected one', $context);
        }

        return $titleDate;
    }

    /**
     * Report an image that couldn't be parsed to Bugsnag and the admins.
     *
     * @param ScheduleImage $image
     *
     * @return void
     * @throws TelegramSDKException
     */
    protected function reportFailure(ScheduleImage $image): void
    {
        Log::error('Failed to parse the schedule image', [
            'url' => $image->source_url,
            'error' => $image->error,
        ]);

        Bugsnag::notifyError('ScheduleImageParsingFailed', $image->error ?? 'Unknown error', function ($report) use ($image) {
            $report->setMetaData(['schedule' => $image->only(['id', 'source_url', 'storage_path', 'option_key'])]);
        });

        $this->notifier->alertAdmins(sprintf(
            "⚠️ Не вдалося розпізнати графік Закарпаття на %s (%s).\n\n" .
            "Помилка: %s\n\n" .
            "Зображення: %s\n" .
            "Збережено: %s\n\n" .
            "Користувачі бачать, що графік не вдалося розпізнати. Спробую ще раз під час наступних перевірок.",
            $image->date->format('d.m.Y'),
            $image->option_key,
            $image->error,
            $image->source_url,
            $image->storage_path
        ), $image->source_url);
    }

    /**
     * Format the result of syncing an image.
     *
     * @param ScheduleImage $image
     *
     * @return array{status: string, image: ScheduleImage, error: string|null}
     */
    protected function result(ScheduleImage $image): array
    {
        return [
            'status' => $image->isParsed() ? self::NEW : self::FAILED,
            'image' => $image,
            'error' => $image->error,
        ];
    }

    /**
     * Download an image of the provider.
     *
     * @param string $url
     *
     * @return string
     * @throws RequestException
     */
    protected function download(string $url): string
    {
        return Http::timeout(30)->get($url)->throw()->body();
    }

    /**
     * Find the stored image with the given path at the provider.
     *
     * @param string $path
     *
     * @return ScheduleImage|null
     */
    protected function find(string $path): ?ScheduleImage
    {
        return ScheduleImage::query()
            ->where('provider', self::PROVIDER)
            ->where('source_path', $path)
            ->first();
    }

    /**
     * Fetch an option of the provider's API.
     *
     * @param string $key
     *
     * @return array|null
     *
     * @throws RequestException
     */
    protected function option(string $key): ?array
    {
        $response = Http::acceptJson()
            ->timeout(30)
            ->get(self::BASE_URL . '/api/options', ['option_key' => $key])
            ->throw();

        // Make sure it's the requested option, in case the filter is ignored
        $members = array_filter(
            $response->json('hydra:member') ?? [],
            fn ($member) => ($member['option_key'] ?? null) === $key
        );

        return array_values($members)[0] ?? null;
    }
}
