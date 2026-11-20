<?php

namespace Tests\Unit;

use App\Helpers\GroupHelper;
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
        $this->assertSame([], $this->offGroups(GroupHelper::currentStatuses(self::BOARD, $this->kyiv('00:10'))));
    }

    public function test_directives_are_replayed_up_to_now(): void
    {
        $this->assertSame(
            ['1-2', '3-1', '4-2', '5-2'],
            $this->offGroups(GroupHelper::currentStatuses(self::BOARD, $this->kyiv('00:30')))
        );

        $statuses = GroupHelper::currentStatuses(self::BOARD, $this->kyiv('05:15'));
        $this->assertSame(['2-1', '2-2', '3-2', '4-1', '5-1', '6-1', '6-2'], $this->offGroups($statuses));
        $this->assertSame(['off' => true, 'since' => '04:00'], $statuses['2-1']);
        $this->assertSame(['off' => false, 'since' => '04:00'], $statuses['1-1']);

        $this->assertSame(
            ['2-1', '2-2', '3-2', '4-1', '4-2', '5-2', '6-1', '6-2'],
            $this->offGroups(GroupHelper::currentStatuses(self::BOARD, $this->kyiv('10:05')))
        );

        $this->assertSame(
            [],
            $this->offGroups(GroupHelper::currentStatuses(self::BOARD, $this->kyiv('12:00')))
        );
    }

    public function test_now_is_converted_to_kyiv_time(): void
    {
        // 02:30 UTC is 04:30 in Kyiv (winter time)
        $utc = Carbon::parse('2026-01-20 02:30', 'UTC');

        $this->assertTrue(GroupHelper::currentStatuses(self::BOARD, $utc)['2-1']['off']);
    }

    public function test_history_skips_directives_that_do_not_change_the_state(): void
    {
        $board = [
            'В 08:00 відключаємо приєднання по ГПВ 1-1 чергу',
            'В 09:00 відключаємо приєднання по ГПВ 1-1, 2-1 чергу',
            'В 10:00 включаємо приєднання по ГПВ 1-1 чергу',
            'В 23:00 відключаємо приєднання по ГПВ 1-1 чергу',
        ];

        $history = GroupHelper::history($board, $this->kyiv('12:00'));

        $this->assertSame([['time' => '08:00', 'off' => true], ['time' => '10:00', 'off' => false]], $history['1-1']);
        $this->assertSame([['time' => '09:00', 'off' => true]], $history['2-1']);
        $this->assertSame([], $history['3-1']);
    }

    public function test_group_status_text_shows_header_status_and_journal(): void
    {
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertSame(
            "Черга 1-2\n" .
            "Світло є з 09:30\n\n" .
            "💡 09:30 - увімкнули\n" .
            "🪫 06:00 - вимкнули\n" .
            "💡 04:00 - увімкнули\n" .
            "🪫 00:30 - вимкнули",
            MessageComposer::groupStatusText('1-2', $latest, now: $this->kyiv('12:00'))
        );

        // 2-1 was turned off at 04:00 and again at 07:30, the repeat is skipped
        $user = new User();
        $user->interested_groups = ['2-1'];

        $this->assertSame(
            "✅ Черга 2-1 🪫\n" .
            "Без світла з 04:00\n\n" .
            "🪫 04:00 - вимкнули\n" .
            "💡 02:30 - увімкнули",
            MessageComposer::groupStatusText('2-1', $latest, $user, $this->kyiv('08:00'))
        );

        $this->assertSame(
            "{$spacer} Черга 3-2 🪫\nБез світла з 02:30\n\n🪫 02:30 - вимкнули",
            MessageComposer::groupStatusText('3-2', $latest, now: $this->kyiv('03:00'))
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
            MessageComposer::groupStatusText('1-1', $latest, $user, $this->kyiv('01:00'))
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

        $message = MessageComposer::groupsStatus($chat, $user, $latest, $this->kyiv('05:15'));
        $rows = json_decode($message['reply_markup'], true)['inline_keyboard'];
        $buttons = array_column(array_merge(...$rows), 'text', 'callback_data');
        $spacer = MessageComposer::EMOJI_SPACER;

        $this->assertCount(4, $rows);
        $this->assertSame("✅ 1-1 {$spacer}", $buttons['group_status:1-1']);
        $this->assertSame('✅ 2-1 🪫', $buttons['group_status:2-1']);
        $this->assertSame("{$spacer} 2-2 🪫", $buttons['group_status:2-2']);
        $this->assertSame('1-2', $buttons['group_status:1-2']);
        $this->assertStringStartsWith('Дані взяті з розпоряджень', $message['text']);
        $this->assertStringEndsWith(
            "*Швидкий перегляд обраних черг:*\n\n" .
            "🪫 з `04:00`:`  2-1`\n" .
            MessageComposer::DIVIDER . "\n" .
            "💡 з `04:00`:`  1-1`",
            $message['text']
        );
    }

    public function test_groups_status_without_selected_groups_shows_a_hint(): void
    {
        $chat = new Chat();
        $chat->unique_id = 42;
        $latest = UpdatedInformation::make('Zakarpattia', 'https://example.com', implode("\n\n", self::BOARD));

        $message = MessageComposer::groupsStatus($chat, new User(), $latest, $this->kyiv('05:15'));

        $this->assertStringNotContainsString('Швидкий перегляд', $message['text']);
        $this->assertStringEndsWith('щоб бачити тут їхній стан\\.', $message['text']);
    }

    public function test_status_times_groups_by_state_and_time(): void
    {
        $statuses = GroupHelper::currentStatuses(self::BOARD, $this->kyiv('08:10'));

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
            MessageComposer::statusTimes(GroupHelper::currentStatuses(self::BOARD, $this->kyiv('00:10')))
        );
    }

    public function test_persistent_keyboard_has_full_width_status_button(): void
    {
        $keyboard = MessageComposer::persistentKeyboard()['keyboard'];

        $this->assertCount(2, $keyboard[0]);
        $this->assertSame([['text' => MessageComposer::BUTTON_STATUS]], $keyboard[1]);
    }
}
