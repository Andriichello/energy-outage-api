<?php

namespace Tests\Unit;

use App\Helpers\ScheduleImageParser;
use App\Helpers\ScheduleTitleReader;
use App\Helpers\TelegramSender;
use App\Helpers\ZakarpattiaScheduleFetcher;
use App\Models\Chat;
use App\Models\ScheduleImage;
use App\Models\User;
use Bugsnag\BugsnagLaravel\Facades\Bugsnag;
use GdImage;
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
    public const FIXTURE = __DIR__ . '/../Fixtures/zakarpattia-schedule-2026-12-02.png';

    /**
     * The fixture's path at the provider.
     */
    protected const SOURCE_PATH = '/media/2026/12/6b0f1224c3c23_GPV.png';

    /**
     * Where the fixture is stored on the `schedule_images` disk.
     */
    protected const STORAGE_PATH = 'schedules/zakarpattia/2026/12/6b0f1224c3c23_GPV.png';

    /**
     * What Tesseract reads from the fixture's title (with English data only).
     */
    protected const OCR_OUTPUT = "MNporHozoBaHi rogMHU BKNIOYEeHHAIBIAKNIOYEHHA eneKkTpoeHeprii Ha 02.12.2026p.\n";

    /**
     * Off intervals of the fixture, as read from the image.
     */
    public const EXPECTED = [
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
     * Messages sent via the fake Telegram sender.
     *
     * @var array<int, array>
     */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Bugsnag::spy();
        Storage::fake('schedule_images');
        config(['services.telegram.admins' => ['111']]);

        $sent = &$this->sent;

        $this->app->instance(TelegramSender::class, new class ($sent) extends TelegramSender {
            public function __construct(protected array &$sent)
            {
                //
            }

            public function send(array $message): ?\Telegram\Bot\Objects\Message
            {
                $this->sent[] = $message;

                return null;
            }
        });
    }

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
    protected function png(GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    /**
     * The fixture with a box painted over (inclusive coordinates). In the
     * fixture, rows are at y 127–154 (1-1), 157–184 (1-2) … 487–514 (6-2), and
     * hour lines at x 202.5, 277.5 … 2008.5 (~75.25px apart).
     */
    protected function paint(int $x1, int $y1, int $x2, int $y2, array $rgb): string
    {
        $image = imagecreatefrompng(self::FIXTURE);
        imagefilledrectangle($image, $x1, $y1, $x2, $y2, imagecolorallocate($image, ...$rgb));

        return $this->png($image);
    }

    /**
     * A blank (white) image without the grid.
     */
    protected function blank(): string
    {
        $image = imagecreatetruecolor(2020, 530);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        return $this->png($image);
    }

    /**
     * Fake the provider's API: today's image (with the given contents) and no
     * image for tomorrow.
     */
    protected function fakeProvider(?string $image = null, int $optionStatus = 200): void
    {
        $base = ZakarpattiaScheduleFetcher::BASE_URL;

        Http::fake([
            "$base/api/options?option_key=pw_gpv_image_today" => Http::response(['hydra:member' => [[
                'option_key' => 'pw_gpv_image_today',
                'value' => self::SOURCE_PATH,
                'date' => '2026-12-01T20:08:57+00:00',
            ]]], $optionStatus),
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

    /**
     * Messages sent to the admin (chat 111).
     */
    protected function adminAlerts(): array
    {
        return array_values(array_map(
            fn (array $message) => $message['text'],
            array_filter($this->sent, fn (array $message) => $message['chat_id'] === 111)
        ));
    }

    /**
     * A user with the given groups and a chat with the bot.
     */
    protected function subscriber(array $groups): User
    {
        $user = User::factory()->create(['interested_groups' => $groups]);
        Chat::factory()->create(['user_id' => $user->unique_id, 'type' => 'private']);

        return $user;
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

        // Clear 09:30–10:00 of 1-1
        imagefilledrectangle($image, 919, 129, 953, 152, imagecolorallocate($image, 255, 255, 255));
        // Fill 23:30–24:00 of 6-2 with its color
        imagefilledrectangle($image, 1972, 489, 2006, 512, imagecolorallocate($image, 179, 126, 216));

        $schedule = ScheduleImageParser::parse($this->png($image));

        $this->assertSame(
            [...self::EXPECTED, '1-1' => ['08:00–09:30'], '6-2' => ['14:00–17:00', '23:30–24:00']],
            $this->intervals($schedule)
        );
    }

    public function testRejectsPartlyFilledCells(): void
    {
        // Half of 12:00–12:30 of 1-1 (as if the schedule had quarter-hours)
        $image = $this->paint(1107, 129, 1124, 152, [254, 255, 0]);

        $this->expectExceptionMessage('Schedule image cell of 1-1 at 12:00 is partly filled');

        ScheduleImageParser::parse($image);
    }

    public function testRejectsCellsOfAnUnexpectedColor(): void
    {
        // 12:00–13:00 of 1-1 in grey (e.g. a "possible outage" shade)
        $image = $this->paint(1107, 129, 1179, 152, [160, 160, 160]);

        $this->expectExceptionMessage('Schedule image cell of 1-1 at 12:00 has an unexpected color #a0a0a0');

        ScheduleImageParser::parse($image);
    }

    public function testRejectsRowsNotMatchingTheSubgroups(): void
    {
        // The label of 1-2 in the color of group 4, as if the rows were shifted
        $image = $this->paint(106, 159, 194, 182, [1, 176, 241]);

        $this->expectExceptionMessage('Schedule image labels of 1-1 and 1-2 have different colors');

        ScheduleImageParser::parse($image);
    }

    public function testRejectsImagesWithoutTheGrid(): void
    {
        $this->expectException(RuntimeException::class);

        ScheduleImageParser::parse($this->blank());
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
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);
        $this->fakeProvider();
        $this->subscriber(['1-1']);

        $results = app(ZakarpattiaScheduleFetcher::class)->sync($this->now());

        $this->assertSame(['status' => 'missing', 'image' => null, 'error' => null], $results['tomorrow']);
        $this->assertSame('new', $results['today']['status']);

        $image = $results['today']['image']->fresh();

        $this->assertSame('parsed', $image->status);
        $this->assertNull($image->error);
        $this->assertSame('Zakarpattia', $image->provider);
        $this->assertSame(self::SOURCE_PATH, $image->source_path);
        $this->assertSame('pw_gpv_image_today', $image->option_key);
        $this->assertSame('2026-12-02', $image->date->toDateString());
        $this->assertSame('2026-12-02', $image->title_date->toDateString());
        $this->assertSame('2026-12-02', $image->expected_date->toDateString());
        $this->assertSame(hash_file('sha256', self::FIXTURE), $image->image_hash);
        $this->assertSame(self::STORAGE_PATH, $image->storage_path);
        $this->assertSame(self::EXPECTED, $this->intervals($image->slots));

        Storage::disk('schedule_images')->assertExists(self::STORAGE_PATH);
        $this->assertSame(file_get_contents(self::FIXTURE), Storage::disk('schedule_images')->get(self::STORAGE_PATH));

        // The subscriber isn't notified (users look the schedule up), the admin isn't alerted
        $this->assertSame([], $this->sent);
        Bugsnag::shouldNotHaveReceived('notifyError');

        // The check is recorded for users to see
        $this->assertTrue($this->now()->eq(ZakarpattiaScheduleFetcher::checkedAt()));
    }

    public function testSkipsAnImageWithAKnownPath(): void
    {
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);
        $this->fakeProvider();
        $this->subscriber(['1-1']);

        $fetcher = app(ZakarpattiaScheduleFetcher::class);
        $first = $fetcher->sync($this->now())['today']['image'];

        $results = $fetcher->sync($this->now()->addMinutes(30));

        $this->assertSame('unchanged', $results['today']['status']);
        $this->assertTrue($first->is($results['today']['image']));
        $this->assertSame(1, $this->imageDownloads());
        $this->assertSame(1, ScheduleImage::query()->count());
        $this->assertSame([], $this->sent);
        Process::assertRanTimes(fn () => true, 1);

        // Checked again, even though nothing changed
        $this->assertTrue($this->now()->addMinutes(30)->eq(ZakarpattiaScheduleFetcher::checkedAt()));
    }

    public function testTrustsTheTitleDateCloseToTheExpectedOne(): void
    {
        // Yesterday's image still shown as today's
        Process::fake(['*' => Process::result('… Ha 01.12.2026p.')]);
        $this->fakeProvider();

        $image = app(ZakarpattiaScheduleFetcher::class)->sync($this->now())['today']['image'];

        $this->assertSame('2026-12-01', $image->date->toDateString());
        $this->assertSame('2026-12-01', $image->title_date->toDateString());
        $this->assertSame('2026-12-02', $image->expected_date->toDateString());
        $this->assertSame([], $this->adminAlerts());
    }

    public function testIgnoresATitleDateFarFromTheExpectedOne(): void
    {
        // A misread, e.g. "02" read as "08"
        Process::fake(['*' => Process::result('… Ha 08.12.2026p.')]);
        $this->fakeProvider();

        $image = app(ZakarpattiaScheduleFetcher::class)->sync($this->now())['today']['image'];

        $this->assertSame('2026-12-02', $image->date->toDateString());
        $this->assertSame('2026-12-08', $image->title_date->toDateString());

        $this->assertCount(1, $alerts = $this->adminAlerts());
        $this->assertStringContainsString('(прочитано 08.12.2026), взято дату 02.12.2026', $alerts[0]);
    }

    public function testFallsBackToTheExpectedDateWhenTheTitleIsUnreadable(): void
    {
        Process::fake(['*' => Process::result('', 'tesseract: not found', 127)]);
        $this->fakeProvider();

        $image = app(ZakarpattiaScheduleFetcher::class)->sync($this->now())['today']['image'];

        $this->assertSame('2026-12-02', $image->date->toDateString());
        $this->assertNull($image->title_date);

        $this->assertCount(1, $alerts = $this->adminAlerts());
        $this->assertStringContainsString('Не вдалося прочитати дату', $alerts[0]);
    }

    public function testSavesAFailedImageAlertsOnceAndRetriesItFromStorage(): void
    {
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);
        $this->fakeProvider($this->blank());
        $this->subscriber(['1-1']);

        $fetcher = app(ZakarpattiaScheduleFetcher::class);
        $results = $fetcher->sync($this->now());

        $this->assertSame('failed', $results['today']['status']);
        $this->assertSame('missing', $results['tomorrow']['status']);

        $image = $results['today']['image']->fresh();

        $this->assertSame('failed', $image->status);
        $this->assertNull($image->slots);
        $this->assertNotEmpty($image->error);
        $this->assertSame($results['today']['error'], $image->error);
        $this->assertSame('2026-12-02', $image->date->toDateString());
        Storage::disk('schedule_images')->assertExists(self::STORAGE_PATH);

        // The admin is alerted (and Bugsnag), the subscriber isn't notified
        $this->assertCount(1, $alerts = $this->adminAlerts());
        $this->assertStringContainsString('Не вдалося розпізнати графік Закарпаття на 02.12.2026', $alerts[0]);
        $this->assertStringContainsString($image->error, $alerts[0]);
        $this->assertCount(1, $this->sent);
        Bugsnag::shouldHaveReceived('notifyError')->once();

        // The next sync parses the stored copy again, without alerting again
        $results = $fetcher->sync($this->now()->addMinutes(30));

        $this->assertSame('failed', $results['today']['status']);
        $this->assertSame(1, $this->imageDownloads());
        $this->assertCount(1, $this->sent);

        // Once it can be parsed (e.g. the parser is fixed), the admin is told
        Storage::disk('schedule_images')->put(self::STORAGE_PATH, file_get_contents(self::FIXTURE));

        $results = $fetcher->sync($this->now()->addHour());

        $this->assertSame('new', $results['today']['status']);
        $this->assertSame('parsed', $image->fresh()->status);
        $this->assertNull($image->fresh()->error);
        $this->assertSame(1, ScheduleImage::query()->count());

        $this->assertCount(2, $alerts = $this->adminAlerts());
        $this->assertStringContainsString('тепер розпізнано', $alerts[1]);
        // The subscriber still isn't notified
        $this->assertCount(2, $this->sent);
    }

    public function testKeepsSyncingTheOtherDayWhenOneFails(): void
    {
        Process::fake(['*' => Process::result(self::OCR_OUTPUT)]);
        $this->fakeProvider(optionStatus: 500);

        $results = app(ZakarpattiaScheduleFetcher::class)->sync($this->now());

        $this->assertSame('failed', $results['today']['status']);
        $this->assertNull($results['today']['image']);
        $this->assertStringContainsString('500', $results['today']['error']);
        $this->assertSame('missing', $results['tomorrow']['status']);
        $this->assertSame(0, ScheduleImage::query()->count());
        Bugsnag::shouldHaveReceived('notifyException')->once();

        // Not a complete check, so it isn't recorded
        $this->assertNull(ZakarpattiaScheduleFetcher::checkedAt());
    }
}
