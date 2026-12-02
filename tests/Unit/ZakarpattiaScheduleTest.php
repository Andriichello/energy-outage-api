<?php

namespace Tests\Unit;

use App\Helpers\ScheduleImageParser;
use App\Helpers\ScheduleTitleReader;
use App\Helpers\ZakarpattiaScheduleFetcher;
use App\Models\ScheduleImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class ZakarpattiaScheduleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A real schedule image of 2026-12-02.
     */
    protected const FIXTURE = __DIR__ . '/../Fixtures/zakarpattia-schedule-2026-12-02.png';

    /**
     * The fixture's path at the provider.
     */
    protected const SOURCE_PATH = '/media/2026/12/6b0f1224c3c23_GPV.png';

    /**
     * What Tesseract reads from the fixture's title (with English data only).
     */
    protected const OCR_OUTPUT = "MNporHozoBaHi rogMHU BKNIOYEeHHAIBIAKNIOYEHHA eneKkTpoeHeprii Ha 02.12.2026p.\n";

    /**
     * Off intervals of the fixture, as read from the image.
     */
    protected const EXPECTED = [
        '1-1' => ['08:00–10:00'],
        '1-2' => ['14:00–17:00'],
        '2-1' => ['08:00–10:00', '17:00–19:00'],
        '2-2' => ['10:00–12:00'],
        '3-1' => ['14:00–17:00'],
        '3-2' => ['10:00–12:00', '19:00–21:00'],
        '4-1' => ['10:00–12:00', '19:00–21:00'],
        '4-2' => ['08:00–10:00', '19:00–21:00'],
        '5-1' => ['12:00–14:00', '17:00–19:00'],
        '5-2' => ['12:00–14:00'],
        '6-1' => ['12:00–14:00', '17:00–19:00'],
        '6-2' => ['14:00–17:00'],
    ];

    /**
     * 2026-12-02 00:30 in Kyiv.
     */
    protected function now(): Carbon
    {
        return Carbon::parse('2026-12-01 22:30:00', 'UTC');
    }

    /**
     * Format parsed slots like `EXPECTED`.
     */
    protected function intervals(array $schedule): array
    {
        return array_map(fn (array $slots) => array_map(
            fn (array $interval) => "{$interval['from']}–{$interval['to']}",
            ScheduleImageParser::intervals($slots)
        ), $schedule);
    }

    /**
     * Encode a GD image as PNG.
     */
    protected function png(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    /**
     * Fake the provider's API: today's image (with the given contents) and no
     * image for tomorrow.
     */
    protected function fakeProvider(?string $image = null): void
    {
        $base = ZakarpattiaScheduleFetcher::BASE_URL;

        Http::fake([
            "$base/api/options?option_key=pw_gpv_image_today" => Http::response(['hydra:member' => [[
                'option_key' => 'pw_gpv_image_today',
                'value' => self::SOURCE_PATH,
                'date' => '2026-12-01T20:08:57+00:00',
            ]]]),
            "$base/api/options?option_key=pw_gpv_image_tomorrow" => Http::response(['hydra:member' => [[
                'option_key' => 'pw_gpv_image_tomorrow',
                'value' => '',
                'date' => '2026-12-01T20:08:57+00:00',
            ]]]),
            $base . self::SOURCE_PATH => Http::response($image ?? file_get_contents(self::FIXTURE)),
        ]);
    }

    /**
     * Number of image downloads sent so far.
     */
    protected function imageDownloads(): int
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), '/media/'))->count();
    }

    public function testParsesAllSubgroupsFromTheImage(): void
    {
        $schedule = ScheduleImageParser::parse(file_get_contents(self::FIXTURE));

        $this->assertSame(self::EXPECTED, $this->intervals($schedule));

        foreach ($schedule as $slots) {
            $this->assertCount(ScheduleImageParser::SLOTS, $slots);
        }
    }

    public function testParsesHalfHourCells(): void
    {
        $image = imagecreatefrompng(self::FIXTURE);
        $white = imagecolorallocate($image, 255, 255, 255);
        $green = imagecolorallocate($image, 146, 208, 80);

        // Clear 09:30–10:00 of 1-1 (the 09:00 hour spans x 880–955, the row y 126–154)
        imagefilledrectangle($image, 919, 128, 953, 152, $white);
        // Fill 23:30–24:00 of 6-2 (the 23:00 hour spans x 1933–2008, the row y 488–515)
        imagefilledrectangle($image, 1972, 490, 2006, 513, $green);

        $schedule = ScheduleImageParser::parse($this->png($image));

        $this->assertSame(
            [...self::EXPECTED, '1-1' => ['08:00–09:30'], '6-2' => ['14:00–17:00', '23:30–24:00']],
            $this->intervals($schedule)
        );
    }

    public function testRejectsImagesWithoutTheGrid(): void
    {
        $image = imagecreatetruecolor(2020, 530);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        $this->expectException(RuntimeException::class);

        ScheduleImageParser::parse($this->png($image));
    }

    public function testRejectsNonImages(): void
    {
        $this->expectException(RuntimeException::class);

        ScheduleImageParser::parse('<html>Just a moment...</html>');
    }

    public function testCropsTheTitle(): void
    {
        $title = imagecreatefromstring(ScheduleImageParser::titleImage(file_get_contents(self::FIXTURE), 3));

        // The title row spans the hour columns (x 203–2008) and is ~37px high
        $this->assertEqualsWithDelta(1802 * 3, imagesx($title), 3 * 3);
        $this->assertEqualsWithDelta(37 * 3, imagesy($title), 3 * 3);
    }

    public function testParsesTheDateFromOcrText(): void
    {
        $this->assertSame('2026-12-02', ScheduleTitleReader::parseDate(self::OCR_OUTPUT)?->toDateString());
        $this->assertSame('2026-12-02', ScheduleTitleReader::parseDate('на 02,12.2026р.')?->toDateString());
        // A digit glued to the date makes it ambiguous ("123.12.2026" isn't the 23rd)
        $this->assertNull(ScheduleTitleReader::parseDate('на 123.12.2026р.'));
        $this->assertNull(ScheduleTitleReader::parseDate('на 31.02.2026р.'));
        $this->assertNull(ScheduleTitleReader::parseDate('Прогнозовані години'));
    }

    public function testReadsTheTitleDateWithTesseract(): void
    {
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);

        $date = (new ScheduleTitleReader())->date(file_get_contents(self::FIXTURE));

        $this->assertSame('2026-12-02', $date?->toDateString());
        $this->assertSame('Europe/Kyiv', $date?->timezoneName);

        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'tesseract'
            && str_starts_with($process->input, "\x89PNG"));
    }

    public function testReturnsNoTitleDateWhenTesseractFails(): void
    {
        Process::fake(['*' => Process::result('', 'tesseract: not found', 127)]);

        $this->assertNull((new ScheduleTitleReader())->date(file_get_contents(self::FIXTURE)));
    }

    public function testReadsTheTitleDateWithRealTesseract(): void
    {
        if ((new ExecutableFinder())->find(config('services.tesseract.binary')) === null) {
            $this->markTestSkipped('Tesseract isn\'t installed.');
        }

        $date = (new ScheduleTitleReader())->date(file_get_contents(self::FIXTURE));

        $this->assertSame('2026-12-02', $date?->toDateString());
    }

    public function testFetchesStoresAndParsesANewImage(): void
    {
        Storage::fake('schedule_images');
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);
        $this->fakeProvider();

        $results = app(ZakarpattiaScheduleFetcher::class)->sync($this->now());

        $this->assertSame(['status' => 'missing', 'image' => null], $results['tomorrow']);
        $this->assertSame('new', $results['today']['status']);

        $image = $results['today']['image']->fresh();
        $storagePath = 'schedules/zakarpattia/2026/12/6b0f1224c3c23_GPV.png';

        $this->assertSame('Zakarpattia', $image->provider);
        $this->assertSame(self::SOURCE_PATH, $image->source_path);
        $this->assertSame('pw_gpv_image_today', $image->option_key);
        $this->assertSame('2026-12-02', $image->date->toDateString());
        $this->assertSame('2026-12-02', $image->title_date->toDateString());
        $this->assertSame('2026-12-02', $image->expected_date->toDateString());
        $this->assertSame(hash_file('sha256', self::FIXTURE), $image->image_hash);
        $this->assertSame($storagePath, $image->storage_path);
        $this->assertSame(self::EXPECTED, array_map(
            fn (array $intervals) => array_map(fn (array $i) => "{$i['from']}–{$i['to']}", $intervals),
            $image->intervals
        ));

        Storage::disk('schedule_images')->assertExists($storagePath);
        $this->assertSame(file_get_contents(self::FIXTURE), Storage::disk('schedule_images')->get($storagePath));
    }

    public function testSkipsAnImageWithAKnownPath(): void
    {
        Storage::fake('schedule_images');
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);
        $this->fakeProvider();

        $fetcher = app(ZakarpattiaScheduleFetcher::class);
        $first = $fetcher->sync($this->now())['today']['image'];

        $results = $fetcher->sync($this->now()->addMinutes(30));

        $this->assertSame('unchanged', $results['today']['status']);
        $this->assertTrue($first->is($results['today']['image']));
        $this->assertSame(1, $this->imageDownloads());
        $this->assertSame(1, ScheduleImage::query()->count());
        Process::assertRanTimes(fn () => true, 1);
    }

    public function testTrustsTheTitleDateCloseToTheExpectedOne(): void
    {
        Storage::fake('schedule_images');
        // Yesterday's image still shown as today's
        Process::fake(['*' => Process::result('… Ha 01.12.2026p.')]);
        $this->fakeProvider();

        $image = app(ZakarpattiaScheduleFetcher::class)->sync($this->now())['today']['image'];

        $this->assertSame('2026-12-01', $image->date->toDateString());
        $this->assertSame('2026-12-01', $image->title_date->toDateString());
        $this->assertSame('2026-12-02', $image->expected_date->toDateString());
    }

    public function testIgnoresATitleDateFarFromTheExpectedOne(): void
    {
        Storage::fake('schedule_images');
        // A misread, e.g. "02" read as "08"
        Process::fake(['*' => Process::result('… Ha 08.12.2026p.')]);
        $this->fakeProvider();

        $image = app(ZakarpattiaScheduleFetcher::class)->sync($this->now())['today']['image'];

        $this->assertSame('2026-12-02', $image->date->toDateString());
        $this->assertSame('2026-12-08', $image->title_date->toDateString());
    }

    public function testFallsBackToTheExpectedDateWhenTheTitleIsUnreadable(): void
    {
        Storage::fake('schedule_images');
        Process::fake(['*' => Process::result('', 'tesseract: not found', 127)]);
        $this->fakeProvider();

        $image = app(ZakarpattiaScheduleFetcher::class)->sync($this->now())['today']['image'];

        $this->assertSame('2026-12-02', $image->date->toDateString());
        $this->assertNull($image->title_date);
    }

    public function testKeepsAnImageThatCantBeParsedAndRetriesItLater(): void
    {
        Storage::fake('schedule_images');
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);

        $blank = imagecreatetruecolor(2020, 530);
        imagefill($blank, 0, 0, imagecolorallocate($blank, 255, 255, 255));
        $this->fakeProvider($this->png($blank));

        $fetcher = app(ZakarpattiaScheduleFetcher::class);

        try {
            $fetcher->sync($this->now());
            $this->fail('Parsing a blank image should fail.');
        } catch (RuntimeException) {
            //
        }

        Storage::disk('schedule_images')->assertExists('schedules/zakarpattia/2026/12/6b0f1224c3c23_GPV.png');
        $this->assertSame(0, ScheduleImage::query()->count());

        $this->expectException(RuntimeException::class);

        try {
            $fetcher->sync($this->now()->addMinutes(30));
        } finally {
            $this->assertSame(2, $this->imageDownloads());
        }
    }
}
