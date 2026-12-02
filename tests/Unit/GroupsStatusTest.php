<?php

namespace Tests\Unit;

use App\Helpers\GroupHelper;
use App\Helpers\GroupTimeline;
use App\Helpers\MessageComposer;
use App\Models\Chat;
use App\Models\UpdatedInformation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GroupsStatusTest extends TestCase
{
    /**
     * A real board snapshot from 2026-01-20.
     */
    protected const BOARD = [
        'В 00:30 відключаємо приєднання по ГПВ 1-2, 3-1, 4-2, 5-2 чергу',
        'В 00:30 включаємо приєднання по ГПВ 4-1, 5-1, 6-1, 6-2 чергу',
        'В 02:30 відключаємо приєднання по ГПВ 3-2 чергу',
        'В 02:30 включаємо приєднання по ГПВ 2-1 чергу',
        'В 04:00 відключаємо приєднання по ГПВ 2-1, 4-1, 6-1, 6-2 чергу',
        'В 04:00 відключаємо приєднання по ГПВ 5-1 чергу',
        'В 04:00 включаємо приєднання по ГПВ 1-1, 1-2, 3-1, 5-2 чергу',
        'В 04:00 відключаємо приєднання по ГПВ 2-2 чергу',
        'В 04:00 включаємо приєднання по ГПВ 4-2 чергу',
        'В 06:00 відключаємо приєднання по ГПВ 1-2, 3-1 чергу',
        'В 06:00 включаємо приєднання по ГПВ 3-2 чергу',
        'В 07:30 відключаємо приєднання по ГПВ 1-1, 2-1, 4-2, 5-2 чергу',
        'В 07:30 включаємо приєднання по ГПВ 2-2, 4-1, 6-1, 6-2 чергу',
        'В 08:00 відключаємо приєднання по ГПВ 3-2 чергу',
        'В 08:00 включаємо приєднання по ГПВ 5-1 чергу',
        'В 09:30 відключаємо приєднання по ГПВ 2-2, 6-1, 6-2 чергу',
        'В 09:30 включаємо приєднання по ГПВ 1-1, 1-2, 3-1 чергу',
        'В 10:00 відключаємо приєднання по ГПВ 4-1 чергу',
        'В 10:09 включаємо приєднання по ГПВ 2-1, 2-2, 3-2, 4-1, 4-2, 5-2, 6-1, 6-2 чергу',
    ];

    protected function kyiv(string $time): Carbon
    {
        return Carbon::parse("2026-01-20 {$time}", GroupHelper::TIMEZONE);
    }

    /**
     * Build the timeline from the given board (paragraphs, or a board whose
     * content to use) fetched at the given time, without a schedule.
     */
    protected function timeline(array|UpdatedInformation $board, Carbon $now): GroupTimeline
    {
        $content = is_array($board) ? implode("\n\n", $board) : $board->content;

        // Stored in UTC, like the fetcher does (Eloquent ignores the timezone)
        $info = UpdatedInformation::make('Zakarpattia', 'https://example.com', $content, $now->copy()->utc());

        return GroupTimeline::build($info, [], $now);
    }

    protected function offGroups(array $statuses): array
    {
        return array_keys(array_filter($statuses, fn (array $status) => $status['off']));
    }

    public function test_parse_directive(): void
    {
        $this->assertSame(
            ['time' => '04:00', 'off' => true, 'groups' => ['2-1', '4-1', '6-1', '6-2']],
            GroupHelper::parseDirective(self::BOARD[4])
        );
        $this->assertSame(
            ['time' => '02:30', 'off' => false, 'groups' => ['2-1']],
            GroupHelper::parseDirective(self::BOARD[3])
        );
        $this->assertSame(
            ['time' => '07:05', 'off' => true, 'groups' => ['1-1', '1-2']],
            GroupHelper::parseDirective('О 7:05 вимикаємо черги 1.1 та 1.2')
        );
        $this->assertNull(GroupHelper::parseDirective('Шановні споживачі! Графік 1-1 уточнюється.'));
        $this->assertNull(GroupHelper::parseDirective('В 10:00 оновимо інформацію'));
    }

    public function test_all_groups_are_on_before_the_first_directive(): void
    {
        $this->assertSame([], $this->offGroups($this->timeline(self::BOARD, $this->kyiv('00:10'))->currentStatuses()));
    }

    public function test_directives_are_replayed_up_to_now(): void
    {
        $this->assertSame(
            ['1-2', '3-1', '4-2', '5-2'],
            $this->offGroups($this->timeline(self::BOARD, $this->kyiv('00:30'))->currentStatuses())
        );

        $statuses = $this->timeline(self::BOARD, $this->kyiv('05:15'))->currentStatuses();
        $this->assertSame(['2-1', '2-2', '3-2', '4-1', '5-1', '6-1', '6-2'], $this->offGroups($statuses));
        $this->assertSame(['off' => true, 'since' => '04:00', 'day' => 0], $statuses['2-1']);
        $this->assertSame(['off' => false, 'since' => '04:00', 'day' => 0], $statuses['1-1']);

        $this->assertSame(
            ['2-1', '2-2', '3-2', '4-1', '4-2', '5-2', '6-1', '6-2'],
            $this->offGroups($this->timeline(self::BOARD, $this->kyiv('10:05'))->currentStatuses())
        );

        $this->assertSame(
            [],
            $this->offGroups($this->timeline(self::BOARD, $this->kyiv('12:00'))->currentStatuses())
        );
    }

    public function test_now_is_converted_to_kyiv_time(): void
    {
        // 02:30 UTC is 04:30 in Kyiv (winter time)
        $utc = Carbon::parse('2026-01-20 02:30', 'UTC');

        $this->assertTrue($this->timeline(self::BOARD, $utc)->currentStatuses()['2-1']['off']);
    }

    public function test_history_skips_directives_that_do_not_change_the_state(): void
    {
        $board = [
            'В 08:00 відключаємо приєднання по ГПВ 1-1 чергу',
            'В 09:00 відключаємо приєднання по ГПВ 1-1, 2-1 чергу',
            'В 10:00 включаємо приєднання по ГПВ 1-1 чергу',
            'В 23:00 відключаємо приєднання по ГПВ 1-1 чергу',
        ];

        $history = $this->timeline($board, $this->kyiv('12:00'))->history();

        $this->assertSame([['time' => '08:00', 'off' => true, 'day' => 0], ['time' => '10:00', 'off' => false, 'day' => 0]], $history['1-1']);
        $this->assertSame([['time' => '09:00', 'off' => true, 'day' => 0]], $history['2-1']);
        $this->assertSame([], $history['3-1']);
    }

    public function test_upcoming_lists_switches_after_now(): void
    {
        $upcoming = $this->timeline(self::BOARD, $this->kyiv('08:10'))->upcoming();

        $this->assertSame([['time' => '09:30', 'off' => false, 'day' => 0]], $upcoming['1-1']);
        $this->assertSame(
            [['time' => '09:30', 'off' => true, 'day' => 0], ['time' => '10:09', 'off' => false, 'day' => 0]],
            $upcoming['2-2']
        );
        // 5-1 has no directives after 08:00
        $this->assertSame([], $upcoming['5-1']);

        // Nothing is upcoming once the last directive has passed
        $this->assertSame([], array_filter($this->timeline(self::BOARD, $this->kyiv('12:00'))->upcoming()));
    }

    public function test_upcoming_skips_directives_that_do_not_change_the_current_state(): void
    {
        $board = [
            'В 21:00 відключаємо приєднання по ГПВ 3-1 чергу',
            'В 22:15 відключаємо приєднання по ГПВ 3-1, 3-2 чергу',
            'В 23:00 включаємо приєднання по ГПВ 3-1 чергу',
        ];

        $upcoming = $this->timeline($board, $this->kyiv('22:00'))->upcoming();

        // 3-1 is already off since 21:00, so the 22:15 directive isn't a switch for it
        $this->assertSame([['time' => '23:00', 'off' => false, 'day' => 0]], $upcoming['3-1']);
        $this->assertSame([['time' => '22:15', 'off' => true, 'day' => 0]], $upcoming['3-2']);
        $this->assertSame([['time' => '21:00', 'off' => true, 'day' => 0]], $this->timeline($board, $this->kyiv('22:00'))->history()['3-1']);
    }

    public function test_group_status_text_shows_upcoming_switches(): void
    {
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));
        $user = new User();
        $user->interested_groups = ['3-2'];

        $this->assertSame(
            "✅ Черга 3-2 🪫\n" .
            "Без світла з 08:00\n\n" .
            "Заплановано:\n" .
            "💡 10:09 — увімкнуть\n\n" .
            "Історія:\n" .
            "🪫 08:00 — вимкнули\n" .
            "💡 06:00 — увімкнули\n" .
            "🪫 02:30 — вимкнули",
            MessageComposer::groupStatusText('3-2', $this->timeline($latest, $this->kyiv('08:10')), $user)
        );

        // Before any directive there is no journal, only the upcoming switches
        $this->assertSame(
            "Черга 1-2\n" .
            "Світло є\n\n" .
            "Заплановано:\n" .
            "🪫 00:30 — вимкнуть\n" .
            "💡 04:00 — увімкнуть\n" .
            "🪫 06:00 — вимкнуть",
            MessageComposer::groupStatusText('1-2', $this->timeline($latest, $this->kyiv('00:10')))
        );
    }

    public function test_group_status_text_fits_the_popup_limit(): void
    {
        // A group that switches every half an hour
        $board = [];
        foreach (range(0, 23) as $hour) {
            $board[] = sprintf('В %02d:00 відключаємо приєднання по ГПВ 1-1 чергу', $hour);
            $board[] = sprintf('В %02d:30 включаємо приєднання по ГПВ 1-1 чергу', $hour);
        }
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", $board));

        $text = MessageComposer::groupStatusText('1-1', $this->timeline($latest, $this->kyiv('12:10')), journalSize: 20, upcomingSize: 20);
        $length = intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);

        $this->assertLessThanOrEqual(MessageComposer::POPUP_LIMIT, $length);
        // The soonest upcoming switches and the latest journal entries are kept
        $this->assertStringContainsString("Заплановано:\n💡 12:30 — увімкнуть\n🪫 13:00 — вимкнуть", $text);
        $this->assertStringContainsString("Історія:\n🪫 12:00 — вимкнули\n💡 11:30 — увімкнули", $text);
        $this->assertStringNotContainsString('14:00', $text);
    }

    public function test_groups_status_lists_upcoming_switches_of_selected_groups(): void
    {
        $chat = new Chat();
        $chat->unique_id = 42;
        $user = new User();
        $user->interested_groups = ['1-1', '2-1', '3-2', '5-1'];
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));

        $message = MessageComposer::groupsStatus($chat, $user, $this->timeline($latest, $this->kyiv('08:10')));

        $this->assertStringEndsWith(
            "*Швидкий перегляд обраних черг:*\n\n" .
            "🪫 з `08:00`:`  3-2`\n" .
            "🪫 з `07:30`:`  1-1`\n" .
            "🪫 з `04:00`:`  2-1`\n" .
            MessageComposer::DIVIDER . "\n" .
            "💡 з `08:00`:`  5-1`\n\n" .
            "*Заплановано:*\n\n" .
            "💡 о `09:30`:`  1-1`\n" .
            "💡 о `10:09`:`  2-1  3-2`",
            $message['text']
        );

        // No planned section once nothing is upcoming for the selected groups
        $message = MessageComposer::groupsStatus($chat, $user, $this->timeline($latest, $this->kyiv('12:00')));
        $this->assertStringNotContainsString('Заплановано', $message['text']);
    }

    public function test_upcoming_times_puts_turning_off_first_at_the_same_time(): void
    {
        $this->assertSame(
            "🪫 о `22:15`:`  3-1`\n" .
            "💡 о `22:15`:`  1-1  3-2`\n" .
            "🪫 о `23:00`:`  1-1`",
            MessageComposer::upcomingTimes([
                '1-1' => [['time' => '22:15', 'off' => false, 'day' => 0], ['time' => '23:00', 'off' => true, 'day' => 0]],
                '3-1' => [['time' => '22:15', 'off' => true, 'day' => 0]],
                '3-2' => [['time' => '22:15', 'off' => false, 'day' => 0]],
            ])
        );
    }

    /**
     * The board from 2026-11-20 as it was at 23:55 (Kyiv), with the next day's
     * "00:00" directives at the bottom, and a directive slightly out of order
     * ("17:25" after "17:30").
     */
    protected const BOARD_PAST_MIDNIGHT = [
        'В 08:20 відключаємо приєднання по ГПВ 1.1, 1.2, 4.1, 4.2 чергу, у зв’язку із недостачею генеруючої потужності в ОЕС України по команді ЧД "НЕК Укренерго"',
        'В 10:30 відключаємо приєднання по ГПВ 2.1, 2.2 чергу',
        'В 11:30 відключаємо приєднання по ГПВ 5.1, 5.2 чергу',
        'В 11:30 включаємо приєднання по ГПВ 1.1, 1.2 чергу',
        'В 13:00 відключаємо приєднання по ГПВ 3.1, 3.2 чергу',
        'В 13:00 включаємо приєднання по ГПВ 4.1, 4.2 чергу',
        'В 14:30 відключаємо приєднання по ГПВ 6.1, 6.2 чергу',
        'В 14:30 включаємо приєднання по ГПВ 2.1, 2.2 чергу',
        'В 16:00 відключаємо приєднання по ГПВ 1.1, 1.2 чергу',
        'В 16:00 включаємо приєднання по ГПВ 5.1, 5.2 чергу',
        'В 17:10 включаємо приєднання по ГПВ 3.1 чергу',
        'В 17:30 відключаємо приєднання по ГПВ 4.1, 4.2 чергу',
        'В 17:25 включаємо приєднання по ГПВ 3.2, 6.1 чергу',
        'В 19:00 відключаємо приєднання по ГПВ 2.1 чергу',
        'В 19:00 включаємо приєднання по ГПВ 6.2 чергу',
        'В 20:30 відключаємо приєднання по ГПВ 2.2, 5.1, 5.2 чергу',
        'В 20:30 включаємо приєднання по ГПВ 1.1, 1.2, 4.2 чергу',
        'В 22:00 відключаємо приєднання по ГПВ 6.1 чергу',
        'В 22:00 включаємо приєднання по ГПВ 4.1 чергу',
        'В 23:30 відключаємо приєднання по ГПВ 3.1, 6.2 чергу',
        'В 23:30 включаємо приєднання по ГПВ 2.1, 2.2 чергу',
        'В 00:00 відключаємо приєднання по ГПВ 3.2, 4.1 чергу',
        'В 00:00 включаємо приєднання по ГПВ 5.1, 5.2 чергу',
    ];

    public function test_directives_past_midnight_belong_to_the_next_day(): void
    {
        $directives = GroupHelper::directives(self::BOARD_PAST_MIDNIGHT);
        $last = end($directives);

        $this->assertSame(['00:00', 1], [$last['time'], $last['day']]);
        // "17:25" after "17:30" is just out of order, not the next day
        $this->assertSame(
            ['17:10', '17:25', '17:30'],
            array_column(array_slice($directives, 10, 3), 'time')
        );
        $this->assertSame([0, 0, 0], array_column(array_slice($directives, 10, 3), 'day'));
    }

    public function test_upcoming_includes_directives_past_midnight(): void
    {
        // 21:55 UTC is 23:55 in Kyiv (winter time)
        $now = Carbon::parse('2026-11-20 21:55', 'UTC');

        $upcoming = $this->timeline(self::BOARD_PAST_MIDNIGHT, $now)->upcoming();
        $statuses = $this->timeline(self::BOARD_PAST_MIDNIGHT, $now)->currentStatuses();

        $this->assertSame([['time' => '00:00', 'off' => true, 'day' => 1]], $upcoming['3-2']);
        $this->assertSame([['time' => '00:00', 'off' => false, 'day' => 1]], $upcoming['5-1']);
        // Without the day rollover these would already be applied at 23:55
        $this->assertSame(['off' => false, 'since' => '17:25', 'day' => 0], $statuses['3-2']);
        $this->assertSame(['off' => true, 'since' => '20:30', 'day' => 0], $statuses['5-1']);
        $this->assertSame(['off' => false, 'since' => '22:00', 'day' => 0], $statuses['4-1']);
    }

    public function test_now_past_midnight_is_on_the_boards_next_day(): void
    {
        // The board isn't reset yet at 00:02 (Kyiv), so it's yesterday's
        $now = $this->kyiv('00:02')->addDay();

        $statuses = $this->timeline(self::BOARD_PAST_MIDNIGHT, $now)->currentStatuses();

        $this->assertSame([], array_filter($this->timeline(self::BOARD_PAST_MIDNIGHT, $now)->upcoming()));
        $this->assertSame(['off' => true, 'since' => '00:00', 'day' => 0], $statuses['3-2']);
        $this->assertSame(['off' => false, 'since' => '00:00', 'day' => 0], $statuses['5-1']);
        // Switches from the previous evening are still in the past
        $this->assertSame(['off' => true, 'since' => '23:30', 'day' => -1], $statuses['3-1']);
    }

    public function test_status_times_put_switches_past_midnight_first(): void
    {
        $statuses = $this->timeline(self::BOARD_PAST_MIDNIGHT, $this->kyiv('00:02')->addDay())->currentStatuses();

        $this->assertSame(
            "🪫 з `00:00`:`  3-2  4-1`\n" .
            "🪫 з `23:30`:`  3-1  6-2`\n" .
            "🪫 з `22:00`:`  6-1`\n" .
            MessageComposer::DIVIDER . "\n" .
            "💡 з `00:00`:`  5-1  5-2`\n" .
            "💡 з `23:30`:`  2-1  2-2`\n" .
            "💡 з `20:30`:`  1-1  1-2  4-2`",
            MessageComposer::statusTimes($statuses)
        );
    }

    public function test_groups_status_lists_switches_past_midnight_as_upcoming(): void
    {
        $chat = new Chat();
        $chat->unique_id = 42;
        $user = new User();
        $user->interested_groups = ['3-2', '5-1', '6-1'];
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD_PAST_MIDNIGHT));

        $message = MessageComposer::groupsStatus($chat, $user, $this->timeline($latest, $this->kyiv('23:55')));

        $this->assertStringEndsWith(
            "🪫 з `22:00`:`  6-1`\n" .
            "🪫 з `20:30`:`  5-1`\n" .
            MessageComposer::DIVIDER . "\n" .
            "💡 з `17:25`:`  3-2`\n\n" .
            "*Заплановано:*\n\n" .
            "🪫 о `00:00`:`  3-2`\n" .
            "💡 о `00:00`:`  5-1`",
            $message['text']
        );

        $this->assertSame(
            "✅ Черга 3-2 ⠀⠀\n" .
            "Світло є з 17:25\n\n" .
            "Заплановано:\n" .
            "🪫 00:00 — вимкнуть\n\n" .
            "Історія:\n" .
            "💡 17:25 — увімкнули\n" .
            "🪫 13:00 — вимкнули",
            MessageComposer::groupStatusText('3-2', $this->timeline($latest, $this->kyiv('23:55')), $user)
        );
    }

    public function test_board_without_directives_has_no_switches(): void
    {
        // The board is emptied right after midnight
        $this->assertSame([], array_filter($this->timeline([''], $this->kyiv('00:05'))->history()));
        $this->assertSame([], array_filter($this->timeline([''], $this->kyiv('00:05'))->upcoming()));
    }

    public function test_group_status_text_shows_header_status_and_journal(): void
    {
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertSame(
            "Черга 1-2\n" .
            "Світло є з 09:30\n\n" .
            "💡 09:30 — увімкнули\n" .
            "🪫 06:00 — вимкнули\n" .
            "💡 04:00 — увімкнули\n" .
            "🪫 00:30 — вимкнули",
            MessageComposer::groupStatusText('1-2', $this->timeline($latest, $this->kyiv('12:00')))
        );

        // 2-1 was turned off at 04:00 and again at 07:30, the repeat is skipped
        $user = new User();
        $user->interested_groups = ['2-1'];

        $this->assertSame(
            "✅ Черга 2-1 🪫\n" .
            "Без світла з 04:00\n\n" .
            "Заплановано:\n" .
            "💡 10:09 — увімкнуть\n\n" .
            "Історія:\n" .
            "🪫 04:00 — вимкнули\n" .
            "💡 02:30 — увімкнули",
            MessageComposer::groupStatusText('2-1', $this->timeline($latest, $this->kyiv('08:00')), $user)
        );

        $this->assertSame(
            "{$spacer} Черга 3-2 🪫\nБез світла з 02:30\n\n" .
            "Заплановано:\n💡 06:00 — увімкнуть\n🪫 08:00 — вимкнуть\n💡 10:09 — увімкнуть\n\n" .
            "Історія:\n🪫 02:30 — вимкнули",
            MessageComposer::groupStatusText('3-2', $this->timeline($latest, $this->kyiv('03:00')))
        );
    }

    public function test_group_status_text_without_history(): void
    {
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));
        $user = new User();
        $user->interested_groups = ['1-1'];
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertSame(
            "✅ Черга 1-1 {$spacer}\nСвітло є",
            MessageComposer::groupStatusText('1-1', $this->timeline($latest, $this->kyiv('01:00')), $user, upcomingSize: 0)
        );
        $this->assertSame("Черга 1-1\nНемає даних", MessageComposer::groupStatusText('1-1', null));
    }

    public function test_group_button_text_is_symmetric(): void
    {
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertSame('1-1', MessageComposer::groupButtonText('1-1'));
        $this->assertSame("✅ 1-1 {$spacer}", MessageComposer::groupButtonText('1-1', '✅'));
        $this->assertSame("{$spacer} 1-1 🪫", MessageComposer::groupButtonText('1-1', null, '🪫'));
        $this->assertSame('✅ 1-1 🪫', MessageComposer::groupButtonText('1-1', '✅', '🪫'));
    }

    public function test_groups_status_marks_selected_and_off_groups(): void
    {
        $chat = new Chat();
        $chat->unique_id = 42;
        $user = new User();
        $user->interested_groups = ['1-1', '2-1'];
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));

        $message = MessageComposer::groupsStatus($chat, $user, $this->timeline($latest, $this->kyiv('05:15')));
        $rows = json_decode($message['reply_markup'], true)['inline_keyboard'];
        $buttons = array_column(array_merge(...$rows), 'text', 'callback_data');
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertCount(4, $rows);
        $this->assertSame("✅ 1-1 {$spacer}", $buttons['group_status:1-1']);
        $this->assertSame('✅ 2-1 🪫', $buttons['group_status:2-1']);
        $this->assertSame("{$spacer} 2-2 🪫", $buttons['group_status:2-2']);
        $this->assertSame('1-2', $buttons['group_status:1-2']);
        $this->assertStringStartsWith('Дані взяті з графіка відключень', $message['text']);
        $this->assertStringContainsString(
            "*Швидкий перегляд обраних черг:*\n\n" .
            "🪫 з `04:00`:`  2-1`\n" .
            MessageComposer::DIVIDER . "\n" .
            "💡 з `04:00`:`  1-1`\n\n" .
            "*Заплановано:*",
            $message['text']
        );
    }

    public function test_groups_status_without_selected_groups_shows_a_hint(): void
    {
        $chat = new Chat();
        $chat->unique_id = 42;
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));

        $message = MessageComposer::groupsStatus($chat, new User(), $this->timeline($latest, $this->kyiv('05:15')));

        $this->assertStringNotContainsString('Швидкий перегляд', $message['text']);
        $this->assertStringEndsWith('щоб бачити тут їхній стан\\.', $message['text']);
    }

    public function test_status_times_groups_by_state_and_time(): void
    {
        $statuses = $this->timeline(self::BOARD, $this->kyiv('08:10'))->currentStatuses();

        $this->assertSame(
            "🪫 з `08:00`:`  3-2`\n" .
            "🪫 з `07:30`:`  1-1  4-2  5-2`\n" .
            "🪫 з `06:00`:`  1-2  3-1`\n" .
            "🪫 з `04:00`:`  2-1`\n" .
            MessageComposer::DIVIDER . "\n" .
            "💡 з `08:00`:`  5-1`\n" .
            "💡 з `07:30`:`  2-2  4-1  6-1  6-2`",
            MessageComposer::statusTimes($statuses)
        );

        // Groups that no directive mentioned yet are listed without a time
        $this->assertSame(
            "💡:`  1-1  1-2  2-1  2-2  3-1  3-2  4-1  4-2  5-1  5-2  6-1  6-2`",
            MessageComposer::statusTimes($this->timeline(self::BOARD, $this->kyiv('00:10'))->currentStatuses())
        );
    }

    public function test_persistent_keyboard_has_full_width_status_button(): void
    {
        $keyboard = MessageComposer::persistentKeyboard()['keyboard'];

        $this->assertCount(2, $keyboard[0]);
        $this->assertSame([['text' => MessageComposer::BUTTON_STATUS]], $keyboard[1]);
    }
}
