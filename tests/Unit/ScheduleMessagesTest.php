<?php

namespace Tests\Unit;

use App\Helpers\MessageComposer;
use App\Helpers\ScheduleImageParser;
use App\Helpers\ScheduleNotifier;
use App\Helpers\TelegramSender;
use App\Models\Chat;
use App\Models\ScheduleImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ScheduleMessagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Messages sent via the fake Telegram sender.
     *
     * @var array<int, array>
     */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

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
     * 2026-12-02 10:00 in Kyiv.
     */
    protected function now(): Carbon
    {
        return Carbon::parse('2026-12-02 08:00:00', 'UTC');
    }

    /**
     * Slots with the given off intervals, e.g. `['08:00', '10:00']`.
     */
    protected function slots(array ...$intervals): array
    {
        $slots = array_fill(0, ScheduleImageParser::SLOTS, false);

        foreach ($intervals as [$from, $to]) {
            $start = (int) substr($from, 0, 2) * 2 + (substr($from, 3) === '30' ? 1 : 0);
            $end = (int) substr($to, 0, 2) * 2 + (substr($to, 3) === '30' ? 1 : 0);

            for ($slot = $start; $slot < $end; $slot++) {
                $slots[$slot] = true;
            }
        }

        return $slots;
    }

    /**
     * Save a schedule image for the given date with the given slots by group
     * (others without outages).
     */
    protected function image(string $date, array $slots = [], string $status = 'parsed', ?Carbon $parsedAt = null): ScheduleImage
    {
        static $number = 0;
        $number++;

        $parsed = $status === 'parsed';

        return ScheduleImage::query()->create([
            'provider' => 'Zakarpattia',
            'source_path' => "/media/2026/12/image{$number}_GPV.png",
            'source_url' => "https://api-outage-zakarpat-energy.inneti.net/media/2026/12/image{$number}_GPV.png",
            'option_key' => 'pw_gpv_image_today',
            'storage_path' => "schedules/zakarpattia/2026/12/image{$number}_GPV.png",
            'image_hash' => str_repeat('0', 64),
            'status' => $status,
            'error' => $parsed ? null : 'Schedule image has 0 rows, expected at least 12.',
            'expected_date' => $date,
            'date' => $date,
            'slots' => $parsed
                ? array_merge(array_fill_keys(['1-1', '1-2', '2-1', '2-2', '3-1', '3-2', '4-1', '4-2', '5-1', '5-2', '6-1', '6-2'], $this->slots()), $slots)
                : null,
            'fetched_at' => $parsedAt ?? $this->now(),
            'parsed_at' => $parsed ? ($parsedAt ?? $this->now()) : null,
        ]);
    }

    /**
     * A user with the given groups and a chat with the bot.
     */
    protected function subscriber(array $groups, bool $silently = false, ?string $username = null): User
    {
        $user = User::factory()->create([
            'interested_groups' => $groups,
            'notify_silently' => $silently,
            ...($username ? ['username' => $username] : []),
        ]);

        Chat::factory()->create(['user_id' => $user->unique_id, 'type' => 'private']);

        return $user;
    }

    public function testNamesTheScheduleDay(): void
    {
        $today = Carbon::create(2026, 12, 2, 0, 0, 0, 'Europe/Kyiv');

        $this->assertSame('на сьогодні, 02.12 (середа)', MessageComposer::scheduleDay($today, $today));
        $this->assertSame('на завтра, 03.12 (четвер)', MessageComposer::scheduleDay($today->copy()->addDay(), $today));
        $this->assertSame('на 05.12 (субота)', MessageComposer::scheduleDay($today->copy()->addDays(3), $today));
        $this->assertSame('Завтра, 03.12 (четвер)', MessageComposer::scheduleDay($today->copy()->addDay(), $today, true));
    }

    public function testComposesAScheduleLine(): void
    {
        $this->assertSame(
            '✅ `1-1`  `08:00–10:00`, `17:30–24:00`',
            MessageComposer::scheduleLine('1-1', $this->slots(['08:00', '10:00'], ['17:30', '24:00']), '✅')
        );
        $this->assertSame('`3-2`  без відключень', MessageComposer::scheduleLine('3-2', $this->slots()));
    }

    public function testScheduleShowsOnlyTheUsersGroups(): void
    {
        $user = $this->subscriber(['3-1', '1-1', '8-1']);
        $today = $this->image('2026-12-02', ['1-1' => $this->slots(['08:00', '10:00'])]);

        $message = MessageComposer::schedule($user->chats()->first(), $user, $today, null, $this->now());
        $text = $message['text'];

        // A line per group in the schedule's order, without groups that aren't on the schedule
        $this->assertSame(
            "*🗓 Графік відключень для обраних черг*\n\n" .
            "*Сьогодні, 02\.12 \(середа\)*\n" .
            "`1-1  🪫 08:00`\n" .
            "`     💡 10:00`\n\n" .
            "`3-1  💡 без відключень`\n" .
            '[Зображення](' . $today->source_url . ')',
            $text
        );
        $this->assertStringNotContainsString('1-2', $text);
        $this->assertStringNotContainsString('8-1', $text);
        $this->assertStringNotContainsString('✅', $text);
        $this->assertStringNotContainsString('Прогнозований', $text);

        // Tomorrow isn't published yet, so it's left out
        $this->assertStringNotContainsString('Завтра', $text);
        $this->assertStringNotContainsString('Оберіть свої черги', $text);

        // Today's image is previewed while tomorrow's isn't published
        $this->assertSame(
            ['url' => $today->source_url, 'prefer_large_media' => true],
            json_decode($message['link_preview_options'], true)
        );
    }

    public function testScheduleTimesListSwitchesByGroup(): void
    {
        $image = $this->image('2026-12-02', [
            '1-1' => $this->slots(['08:00', '10:00'], ['22:00', '24:00']),
            '2-1' => $this->slots(['10:00', '12:00']),
        ]);

        // An outage until midnight ends at 24:00
        $this->assertSame(
            "`1-1  🪫 08:00`\n" .
            "`     💡 10:00`\n" .
            "`     🪫 22:00`\n" .
            "`     💡 24:00`\n\n" .
            "`2-1  🪫 10:00`\n" .
            "`     💡 12:00`\n\n" .
            "`3-1  💡 без відключень`\n\n" .
            "`4-2  💡 без відключень`",
            MessageComposer::scheduleTimes($image, ['1-1', '2-1', '3-1', '4-2'])
        );
        $this->assertSame('`3-1  💡 без відключень`', MessageComposer::scheduleTimes($image, ['3-1']));
    }

    public function testScheduleSaysWhenItWasChecked(): void
    {
        $user = $this->subscriber(['1-1']);
        $today = $this->image('2026-12-02');

        // 10:00 in Kyiv, checked at 09:48
        $text = MessageComposer::schedule(
            $user->chats()->first(),
            $user,
            $today,
            null,
            $this->now(),
            Carbon::parse('2026-12-02 07:48:30', 'UTC')
        )['text'];

        // At the bottom, right after the image link
        $this->assertStringEndsWith(
            '[Зображення](' . $today->source_url . ")\n\n_Перевірено о 09:48 \\(11 хв тому\\)_",
            $text
        );

        // Without a check, there's no such line
        $text = MessageComposer::schedule($user->chats()->first(), $user, $today, null, $this->now())['text'];
        $this->assertStringNotContainsString('Перевірено', $text);
        $this->assertStringEndsWith('[Зображення](' . $today->source_url . ')', $text);
    }

    public function testChecksAreToldHowLongAgo(): void
    {
        $now = Carbon::parse('2026-12-02 10:00', 'Europe/Kyiv');
        $at = fn (string $time) => Carbon::parse($time, 'Europe/Kyiv');

        $this->assertSame('Перевірено о 09:59 (щойно)', MessageComposer::checkedText($at('2026-12-02 09:59:30'), $now));
        $this->assertSame('Перевірено о 09:30 (30 хв тому)', MessageComposer::checkedText($at('2026-12-02 09:30'), $now));
        $this->assertSame('Перевірено о 07:15 (2 год тому)', MessageComposer::checkedText($at('2026-12-02 07:15'), $now));
        $this->assertSame('Перевірено 01.12 о 23:50 (10 хв тому)', MessageComposer::checkedText($at('2026-12-01 23:50'), $now->copy()->setTime(0, 0)));
        $this->assertSame('Перевірено 29.11 о 10:00 (3 дн тому)', MessageComposer::checkedText($at('2026-11-29 10:00'), $now));
    }

    public function testSchedulePreviewsTheFailedImageThenTomorrowsThenNone(): void
    {
        $user = $this->subscriber(['1-1']);
        $chat = $user->chats()->first();
        $today = $this->image('2026-12-02');
        $tomorrow = $this->image('2026-12-03');
        $failedToday = $this->image('2026-12-02', status: 'failed');

        $preview = fn (?ScheduleImage $today, ?ScheduleImage $tomorrow) => json_decode(
            MessageComposer::schedule($chat, $user, $today, $tomorrow, $this->now())['link_preview_options'],
            true
        );

        $this->assertSame(['url' => $failedToday->source_url, 'prefer_large_media' => true], $preview($failedToday, $tomorrow));
        $this->assertSame(['url' => $tomorrow->source_url, 'prefer_large_media' => true], $preview($today, $tomorrow));
        $this->assertSame(['is_disabled' => true], $preview(null, null));
    }

    public function testScheduleSaysAnImageCouldNotBeParsed(): void
    {
        $user = $this->subscriber([]);
        $today = $this->image('2026-12-02', ['1-1' => $this->slots(['08:00', '10:00'])]);
        $tomorrow = $this->image('2026-12-03', status: 'failed');

        $message = MessageComposer::schedule($user->chats()->first(), $user, $today, $tomorrow, $this->now());
        $text = $message['text'];

        // Without groups, all of them are shown unmarked, with a hint
        $this->assertStringStartsWith("*🗓 Графік відключень*\n\n", $text);
        $this->assertStringContainsString("\n`1-1`  `08:00–10:00`\n`1-2`  без відключень\n", $text);
        $this->assertStringContainsString("`6-2`  без відключень\n[Зображення]", $text);
        $this->assertStringContainsString('Оберіть свої черги', $text);

        // The image that couldn't be parsed is previewed
        $this->assertSame(
            ['url' => $tomorrow->source_url, 'prefer_large_media' => true],
            json_decode($message['link_preview_options'], true)
        );
        $this->assertStringContainsString(
            "*Завтра, 03\.12 \(четвер\)*\n⚠️ Графік опубліковано, але не вдалося його розпізнати\. " .
            'Перегляньте [зображення](' . $tomorrow->source_url . ')',
            $text
        );
    }

    public function testScheduleSaysTodayIsNotPublishedYet(): void
    {
        $user = $this->subscriber(['1-1']);

        $text = MessageComposer::schedule($user->chats()->first(), $user, null, null, $this->now())['text'];

        $this->assertStringContainsString("*Сьогодні, 02\.12 \(середа\)*\nЩе не опубліковано\.", $text);
        $this->assertStringNotContainsString('Завтра', $text);
    }

    public function testLatestImageOfADayIsShownEvenIfItFailed(): void
    {
        $this->image('2026-12-03', parsedAt: $this->now());
        $failed = $this->image('2026-12-03', status: 'failed', parsedAt: $this->now()->addHour());

        $latest = ScheduleImage::latestFor(Carbon::create(2026, 12, 3, 0, 0, 0, 'Europe/Kyiv'));

        $this->assertTrue($failed->is($latest));
    }

    public function testAlertsAdminsByUsernameOrChatId(): void
    {
        $admin = $this->subscriber([], username: 'Andriichello');
        $this->subscriber([], username: 'someone');

        config(['services.telegram.admins' => ['@andriichello', '424242', 'unknown']]);

        $this->assertSame(2, app(ScheduleNotifier::class)->alertAdmins('⚠️ Test'));
        $this->assertSame([$admin->chats()->first()->unique_id, 424242], array_column($this->sent, 'chat_id'));
        $this->assertSame('⚠️ Test', $this->sent[0]['text']);
        $this->assertArrayNotHasKey('parse_mode', $this->sent[0]);
    }

    public function testPreviewsTheImageInAdminAlerts(): void
    {
        config(['services.telegram.admins' => ['424242']]);
        $notifier = app(ScheduleNotifier::class);
        $url = 'https://example.com/media/2026/12/abc_GPV.png';

        $notifier->alertAdmins("⚠️ Test\n\n$url", $url);
        $notifier->alertAdmins('⚠️ Test');

        $this->assertSame(
            ['url' => $url, 'prefer_large_media' => true],
            json_decode($this->sent[0]['link_preview_options'], true)
        );
        $this->assertSame(['is_disabled' => true], json_decode($this->sent[1]['link_preview_options'], true));
    }

    public function testAlertsNobodyWithoutAdmins(): void
    {
        config(['services.telegram.admins' => []]);

        $this->assertSame(0, app(ScheduleNotifier::class)->alertAdmins('⚠️ Test'));
        $this->assertSame([], $this->sent);
    }
}
