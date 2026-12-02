<?php

namespace Tests\Unit;

use App\Helpers\GroupHelper;
use App\Helpers\MessageComposer;
use App\Helpers\ReminderSender;
use App\Helpers\ScheduleImageParser;
use App\Helpers\TelegramSender;
use App\Models\Chat;
use App\Models\ScheduleImage;
use App\Models\UpdatedInformation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RemindersTest extends TestCase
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

        // Today's schedule: 1-1 and 3-1 off 14:00–17:00, 2-1 off 19:00–21:00
        $slots = fn (int $from, int $to) => array_map(
            fn (int $slot) => $slot >= $from * 2 && $slot < $to * 2,
            range(0, ScheduleImageParser::SLOTS - 1)
        );

        ScheduleImage::query()->create([
            'provider' => 'Zakarpattia',
            'source_path' => '/media/2026/12/a_GPV.png',
            'source_url' => 'https://example.com/media/2026/12/a_GPV.png',
            'option_key' => 'pw_gpv_image_today',
            'storage_path' => 'schedules/a_GPV.png',
            'image_hash' => str_repeat('0', 64),
            'status' => 'parsed',
            'expected_date' => '2026-12-02',
            'date' => '2026-12-02',
            'slots' => array_merge(array_fill_keys(GroupHelper::AVAILABLE_GROUPS, $slots(0, 0)), [
                '1-1' => $slots(14, 17),
                '3-1' => $slots(14, 17),
                '2-1' => $slots(19, 21),
            ]),
            'fetched_at' => Carbon::parse('2026-12-02 06:00', 'UTC'),
            'parsed_at' => Carbon::parse('2026-12-02 06:00', 'UTC'),
        ]);
    }

    protected function kyiv(string $time): Carbon
    {
        return Carbon::parse("2026-12-02 {$time}", GroupHelper::TIMEZONE);
    }

    protected function subscriber(array $groups, ?array $reminders, bool $silently = false): User
    {
        $user = User::factory()->create([
            'interested_groups' => $groups,
            'reminders' => $reminders,
            'notify_silently' => $silently,
        ]);

        Chat::factory()->create(['user_id' => $user->unique_id, 'type' => 'private']);

        return $user;
    }

    protected function send(string $time): int
    {
        return app(ReminderSender::class)->send($this->kyiv($time));
    }

    public function test_menu_shows_the_options_in_one_row_with_the_chosen_ones_marked(): void
    {
        $user = new User();
        $user->interested_groups = ['1-1'];
        $user->reminders = [15, 60];

        $menu = MessageComposer::remindersMenuUpdate($user);
        $keyboard = json_decode($menu['reply_markup'], true)['inline_keyboard'];
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertCount(1, $keyboard);
        $this->assertSame(
            ['✅ 15 хв ' . $spacer, '30 хв', '✅ 1 год ' . $spacer],
            array_column($keyboard[0], 'text')
        );
        $this->assertSame(
            ['toggle_reminder:15', 'toggle_reminder:30', 'toggle_reminder:60'],
            array_column($keyboard[0], 'callback_data')
        );
        $this->assertStringContainsString('лише про обрані черги\.', $menu['text']);

        // Without groups, there's a hint to choose them
        $user->interested_groups = [];
        $this->assertStringContainsString('оберіть їх кнопкою', MessageComposer::remindersMenuUpdate($user)['text']);
    }

    public function test_keyboard_has_the_reminders_button_next_to_the_groups(): void
    {
        $keyboard = MessageComposer::persistentKeyboard()['keyboard'];

        $this->assertSame(
            [['text' => MessageComposer::BUTTON_GROUPS], ['text' => MessageComposer::BUTTON_REMINDERS]],
            $keyboard[0]
        );
        $this->assertSame(
            [['text' => MessageComposer::BUTTON_SCHEDULE], ['text' => MessageComposer::BUTTON_BOARD]],
            $keyboard[2]
        );
    }

    public function test_reminds_at_each_chosen_time_once(): void
    {
        $loud = $this->subscriber(['1-1', '3-1'], [15, 30, 60]);
        $silent = $this->subscriber(['3-1'], [15], silently: true);
        $this->subscriber(['1-1'], null);
        $this->subscriber([], [15]);

        $this->assertSame(0, $this->send('12:59'));

        // An hour before
        $this->assertSame(1, $this->send('13:00'));
        $this->assertSame($loud->chats()->first()->unique_id, $this->sent[0]['chat_id']);
        $this->assertSame(
            "*⏰ Через 1 год вимкнуть світло*\n🪫 о `14:00`:`  1-1  3-1`",
            $this->sent[0]['text']
        );
        $this->assertFalse($this->sent[0]['disable_notification']);

        // Not again on the next run
        $this->assertSame(0, $this->send('13:01'));

        $this->assertSame(1, $this->send('13:30'));
        $this->assertStringStartsWith('*⏰ Через 30 хв вимкнуть світло*', $this->sent[1]['text']);

        // Both subscribers get the 15 minutes one
        $this->assertSame(2, $this->send('13:45'));
        $this->assertSame(
            [$loud->chats()->first()->unique_id, $silent->chats()->first()->unique_id],
            array_column(array_slice($this->sent, 2), 'chat_id')
        );
        $this->assertSame("*⏰ Через 15 хв вимкнуть світло*\n🪫 о `14:00`:`  3-1`", $this->sent[3]['text']);
        $this->assertTrue($this->sent[3]['disable_notification']);

        $this->assertSame(0, $this->send('14:00'));
        $this->assertCount(4, $this->sent);
    }

    public function test_late_reminders_say_the_time_left_and_old_ones_are_skipped(): void
    {
        $this->subscriber(['1-1'], [15]);

        // A missed run: 3 minutes late is still sent
        $this->assertSame(1, $this->send('13:48:10'));
        $this->assertStringStartsWith('*⏰ Через 12 хв вимкнуть світло*', $this->sent[0]['text']);

        // More than 5 minutes late is skipped
        $this->subscriber(['3-1'], [30]);
        $this->assertSame(0, $this->send('13:50'));
    }

    public function test_reminders_follow_the_board(): void
    {
        $this->subscriber(['2-1'], [15]);

        // The board moves 2-1's outage from 19:00 to 19:30
        $board = UpdatedInformation::make(
            'Zakarpattia',
            'https://example.com',
            'В 19:30 відключаємо приєднання по ГПВ 2.1 чергу',
            $this->kyiv('18:00')->utc()
        );
        $board->saveQuietly();

        $this->assertSame(0, $this->send('18:45'));
        $this->assertSame(1, $this->send('19:15'));
        $this->assertStringContainsString('🪫 о `19:30`:`  2-1`', $this->sent[0]['text']);
    }

    public function test_old_sent_reminders_are_cleaned_up(): void
    {
        $user = $this->subscriber(['1-1'], [15]);

        DB::table('sent_reminders')->insert([
            'user_id' => $user->id,
            'outage_at' => '2026-11-28 12:00:00',
            'minutes_before' => 15,
            'created_at' => '2026-11-28 11:45:00',
        ]);

        $this->send('10:00');

        $this->assertSame(0, DB::table('sent_reminders')->count());
    }

    public function test_users_get_the_30_minutes_reminder_by_default(): void
    {
        $this->assertSame(User::DEFAULT_REMINDERS, (new User())->reminders);
        $this->assertSame(User::DEFAULT_REMINDERS, User::factory()->create()->fresh()->reminders);
    }

    public function test_reminder_names_hours_and_minutes(): void
    {
        $at = $this->kyiv('14:00');

        $this->assertStringStartsWith('*⏰ Через 1 год 5 хв вимкнуть', MessageComposer::reminder(65, $at, ['1-1'])['text']);
        $this->assertStringStartsWith('*⏰ Через 2 год вимкнуть', MessageComposer::reminder(120, $at, ['1-1'])['text']);
    }
}
