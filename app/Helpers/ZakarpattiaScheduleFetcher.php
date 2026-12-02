<?php

namespace App\Helpers;

use App\Models\ScheduleImage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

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
     * Status of a day whose image was already fetched before.
     *
     * @var string
     */
    public const UNCHANGED = 'unchanged';

    /**
     * Status of a day whose image was fetched and parsed just now.
     *
     * @var string
     */
    public const NEW = 'new';

    /**
     * @param ScheduleTitleReader $titleReader
     */
    public function __construct(protected ScheduleTitleReader $titleReader)
    {
        //
    }

    /**
     * Check the images of today and tomorrow, and fetch the new ones.
     *
     * @param Carbon|null $now
     *
     * @return array<string, array{status: string, image: ScheduleImage|null}>
     *     Keyed by the day's name (`today`, `tomorrow`).
     *
     * @throws RequestException|RuntimeException
     */
    public function sync(?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now())->copy()->setTimezone(GroupHelper::TIMEZONE)->startOfDay();
        $results = [];

        foreach (self::OPTIONS as $day => [$optionKey, $offset]) {
            $results[$day] = $this->syncOption($optionKey, $today->copy()->addDays($offset));
        }

        return $results;
    }

    /**
     * Check the image of the given option, and fetch it if it's new.
     *
     * @param string $optionKey
     * @param Carbon $expectedDate The date the option's image should be for.
     *
     * @return array{status: string, image: ScheduleImage|null}
     *
     * @throws RequestException|RuntimeException
     */
    public function syncOption(string $optionKey, Carbon $expectedDate): array
    {
        $option = $this->option($optionKey);
        $path = $option['value'] ?? '';

        if (empty($path)) {
            return ['status' => self::MISSING, 'image' => null];
        }

        $existing = $this->find($path);

        if ($existing) {
            return ['status' => self::UNCHANGED, 'image' => $existing];
        }

        try {
            $image = $this->fetchImage($optionKey, $path, $expectedDate, $option['date'] ?? null);
        } catch (UniqueConstraintViolationException) {
            // Fetched by a concurrent sync in the meantime
            return ['status' => self::UNCHANGED, 'image' => $this->find($path)];
        }

        return ['status' => self::NEW, 'image' => $image];
    }

    /**
     * Download the image, store it, and parse its date and slots.
     *
     * The image is stored before it's parsed, so it can be looked into if
     * parsing fails (the record isn't created then, so the next sync retries).
     *
     * @param string $optionKey
     * @param string $path
     * @param Carbon $expectedDate
     * @param string|null $publishedAt
     *
     * @return ScheduleImage
     *
     * @throws RequestException|RuntimeException
     */
    protected function fetchImage(string $optionKey, string $path, Carbon $expectedDate, ?string $publishedAt): ScheduleImage
    {
        $url = self::BASE_URL . '/' . ltrim($path, '/');
        $binary = Http::timeout(30)->get($url)->throw()->body();

        $storagePath = self::STORAGE_FOLDER . '/' . ltrim(preg_replace('#^/?media/#', '', $path), '/');
        Storage::disk('schedule_images')->put($storagePath, $binary);

        $slots = ScheduleImageParser::parse($binary);
        $titleDate = $this->titleReader->date($binary);

        return ScheduleImage::query()->create([
            'provider' => self::PROVIDER,
            'source_path' => $path,
            'source_url' => $url,
            'option_key' => $optionKey,
            'storage_path' => $storagePath,
            'image_hash' => hash('sha256', $binary),
            'title_date' => $titleDate,
            'expected_date' => $expectedDate,
            'date' => $this->resolveDate($titleDate, $expectedDate, $url),
            'slots' => $slots,
            'published_at' => $publishedAt ? Carbon::parse($publishedAt) : null,
            'fetched_at' => Carbon::now(),
        ]);
    }

    /**
     * Decide which date the schedule is for: the one in the image's title if
     * it was read and is close to the expected one (from the option the image
     * was found in), otherwise the expected one.
     *
     * @param Carbon|null $titleDate
     * @param Carbon $expectedDate
     * @param string $url
     *
     * @return Carbon
     */
    protected function resolveDate(?Carbon $titleDate, Carbon $expectedDate, string $url): Carbon
    {
        if ($titleDate === null) {
            Log::warning('Schedule image date taken from its option', [
                'url' => $url,
                'expected_date' => $expectedDate->toDateString(),
            ]);

            return $expectedDate;
        }

        $context = [
            'url' => $url,
            'title_date' => $titleDate->toDateString(),
            'expected_date' => $expectedDate->toDateString(),
        ];

        if (abs($titleDate->diffInDays($expectedDate)) > self::MAX_TITLE_DATE_OFFSET) {
            Log::warning('Schedule image title date is too far from the expected one, ignored', $context);

            return $expectedDate;
        }

        if (!$titleDate->isSameDay($expectedDate)) {
            Log::warning('Schedule image title date differs from the expected one', $context);
        }

        return $titleDate;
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
