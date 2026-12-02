<?php

namespace App\Models;

use App\Helpers\ScheduleImageParser;
use App\Queries\Models\ScheduleImageQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as DatabaseBuilder;
use Illuminate\Support\Carbon;

/**
 * Class ScheduleImage.
 *
 * A provider's schedule image (stored on the `schedule_images` disk) and the
 * outage slots parsed from it.
 *
 * @property int $id
 * @property string $provider
 * @property string $source_path
 * @property string $source_url
 * @property string $option_key
 * @property string $storage_path
 * @property string $image_hash
 * @property string $status `parsed`, or `failed` if the image couldn't be parsed.
 * @property string|null $error Why the image couldn't be parsed.
 * @property Carbon|null $title_date The date read from the image's title.
 * @property Carbon $expected_date The date expected from the option it was found in.
 * @property Carbon $date The date the schedule is for (see `ZakarpattiaScheduleFetcher`).
 * @property array<string, bool[]>|null $slots Subgroup => 48 half-hour slots (true if off).
 * @property Carbon|null $published_at
 * @property Carbon $fetched_at
 * @property Carbon|null $parsed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @property-read array<string, list<array{from: string, to: string}>> $intervals
 *
 * @method static ScheduleImageQuery query()
 */
class ScheduleImage extends Model
{
    /**
     * Status of an image parsed successfully.
     *
     * @var string
     */
    public const STATUS_PARSED = 'parsed';

    /**
     * Status of an image that couldn't be parsed.
     *
     * @var string
     */
    public const STATUS_FAILED = 'failed';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'schedule_images';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'provider',
        'source_path',
        'source_url',
        'option_key',
        'storage_path',
        'image_hash',
        'status',
        'error',
        'title_date',
        'expected_date',
        'date',
        'slots',
        'published_at',
        'fetched_at',
        'parsed_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'title_date' => 'date',
        'expected_date' => 'date',
        'date' => 'date',
        'slots' => 'array',
        'published_at' => 'datetime',
        'fetched_at' => 'datetime',
        'parsed_at' => 'datetime',
    ];

    /**
     * Returns true if the image was parsed successfully.
     *
     * @return bool
     */
    public function isParsed(): bool
    {
        return $this->status === self::STATUS_PARSED;
    }

    /**
     * Returns the off intervals of each subgroup, e.g.
     * `['1-1' => [['from' => '08:00', 'to' => '10:00']], …]`.
     *
     * @return array<string, list<array{from: string, to: string}>>
     */
    public function getIntervalsAttribute(): array
    {
        return array_map([ScheduleImageParser::class, 'intervals'], $this->slots ?? []);
    }

    /**
     * Returns the parsed image of the same date that was parsed before this
     * one (the schedule this one replaces), if any.
     *
     * @return ScheduleImage|null
     */
    public function previousParsed(): ?ScheduleImage
    {
        return ScheduleImage::query()
            ->where('provider', $this->provider)
            ->whereDate('date', $this->date)
            ->where('status', self::STATUS_PARSED)
            ->whereKeyNot($this->getKey())
            ->where('parsed_at', '<=', $this->parsed_at ?? Carbon::now())
            ->orderByDesc('parsed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Returns the latest image (parsed or not) of the provider for the given
     * date: the one the provider shows now.
     *
     * @param Carbon $date
     * @param string $provider
     *
     * @return ScheduleImage|null
     */
    public static function latestFor(Carbon $date, string $provider = 'Zakarpattia'): ?ScheduleImage
    {
        return ScheduleImage::query()
            ->where('provider', $provider)
            ->whereDate('date', $date->toDateString())
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Returns the latest parsed image of the provider for the given date: the
     * latest schedule known for it, even if the provider's newer image
     * couldn't be parsed.
     *
     * @param Carbon $date
     * @param string $provider
     *
     * @return ScheduleImage|null
     */
    public static function latestParsedFor(Carbon $date, string $provider = 'Zakarpattia'): ?ScheduleImage
    {
        return ScheduleImage::query()
            ->where('provider', $provider)
            ->whereDate('date', $date->toDateString())
            ->where('status', self::STATUS_PARSED)
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Create a new Eloquent query builder for the model.
     *
     * @param DatabaseBuilder $query
     *
     * @return ScheduleImageQuery
     */
    public function newEloquentBuilder($query): ScheduleImageQuery
    {
        return new ScheduleImageQuery($query);
    }
}
