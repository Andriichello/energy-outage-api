<?php

namespace Tests\Unit;

use App\Helpers\GroupHelper;
use App\Helpers\MessageComposer;
use App\Models\UpdatedInformation;
use App\Models\User;
use Tests\TestCase;

class NotifyGroupsTest extends TestCase
{
    public function test_users_without_groups_are_notified_only_about_general_notices(): void
    {
        $directives = ['В 08:00 відключаємо приєднання по ГПВ 3-1 чергу'];
        $withNotice = [...$directives, 'Графіки можуть змінюватися протягом дня'];

        $this->assertFalse(GroupHelper::shouldNotify($directives, null));
        $this->assertFalse(GroupHelper::shouldNotify($directives, []));
        $this->assertTrue(GroupHelper::shouldNotify($withNotice, null));
        $this->assertTrue(GroupHelper::shouldNotify($withNotice, []));
    }

    public function test_added_message_for_users_without_groups_has_only_general_notices(): void
    {
        $previous = UpdatedInformation::make('Zakarpattia', 'demo', 'В 07:00 відключаємо приєднання по ГПВ 1-1 чергу');
        $paragraphs = [
            'В 08:00 відключаємо приєднання по ГПВ 4.2 чергу',
            'Графіки можуть змінюватися протягом дня',
        ];

        // Both when some paragraphs are added and when the whole board is new
        foreach ([[$previous->content, ...$paragraphs], $paragraphs] as $board) {
            $current = UpdatedInformation::make('Zakarpattia', 'demo', implode("\n\n", $board));
            $text = MessageComposer::added($current, $previous, groups: [])['text'];

            $this->assertStringContainsString('Графіки можуть змінюватися', $text);
            $this->assertStringNotContainsString('4\.2', $text);
        }
    }

    public function test_users_are_notified_when_their_group_is_mentioned(): void
    {
        $paragraphs = [
            'В 08:00 відключаємо приєднання по ГПВ 3-1, 4-2 чергу',
        ];

        $this->assertTrue(GroupHelper::shouldNotify($paragraphs, ['4-2']));
    }

    public function test_users_are_notified_when_their_group_is_mentioned_by_alias(): void
    {
        $paragraphs = ['В 10:30 відключаємо приєднання по ГПВ 2.1, 2.2 чергу'];

        $this->assertTrue(GroupHelper::shouldNotify($paragraphs, ['2-2']));
    }

    public function test_users_are_not_notified_about_other_groups(): void
    {
        $paragraphs = [
            'В 08:00 відключаємо приєднання по ГПВ 3-1, 4-2 чергу',
            'В 10:30 включаємо приєднання по ГПВ 5.1 чергу',
        ];

        $this->assertFalse(GroupHelper::shouldNotify($paragraphs, ['1-1', '6-2']));
    }

    public function test_users_are_notified_about_general_notices_without_groups(): void
    {
        $paragraphs = [
            'В 08:00 відключаємо приєднання по ГПВ 3-1 чергу',
            'Графіки погодинних відключень сьогодні не застосовуються',
        ];

        $this->assertTrue(GroupHelper::shouldNotify($paragraphs, ['1-1']));
    }

    public function test_numbers_that_are_not_groups_do_not_count_as_groups(): void
    {
        // "2026-11" and "28.11" look like groups, but aren't available ones
        $paragraphs = ['Оновлення від 2026-11-28 (28.11)'];

        $this->assertTrue(GroupHelper::shouldNotify($paragraphs, ['1-1']));
    }

    public function test_users_with_groups_are_not_notified_without_new_paragraphs(): void
    {
        $this->assertFalse(GroupHelper::shouldNotify([], ['1-1']));
    }

    public function test_relevant_paragraphs_keep_users_groups_and_general_notices(): void
    {
        $paragraphs = [
            'В 08:00 відключаємо приєднання по ГПВ 4.2 чергу',
            'В 08:30 відключаємо приєднання по ГПВ 5.1, 6.2 чергу',
            'Графіки можуть змінюватися протягом дня',
            'В 09:00 включаємо приєднання по ГПВ 1-1, 3-1 чергу',
        ];

        $this->assertSame(
            [$paragraphs[0], $paragraphs[2], $paragraphs[3]],
            GroupHelper::relevantParagraphs($paragraphs, ['3-1', '4-2'])
        );
        $this->assertSame([$paragraphs[2]], GroupHelper::relevantParagraphs($paragraphs, []));
        $this->assertSame($paragraphs, GroupHelper::relevantParagraphs($paragraphs, null));
    }

    public function test_added_message_only_has_paragraphs_relevant_to_users_groups(): void
    {
        $previous = UpdatedInformation::make('Zakarpattia', 'demo', 'В 07:00 відключаємо приєднання по ГПВ 1-1 чергу');
        $current = UpdatedInformation::make('Zakarpattia', 'demo', implode("\n\n", [
            'В 07:00 відключаємо приєднання по ГПВ 1-1 чергу',
            'В 08:00 відключаємо приєднання по ГПВ 4.2 чергу',
            'В 08:30 відключаємо приєднання по ГПВ 5.1, 6.2 чергу',
            'Графіки можуть змінюватися протягом дня',
        ]));

        $text = MessageComposer::added($current, $previous, groups: ['4-2'])['text'];

        $this->assertStringContainsString('4\.2', $text);
        $this->assertStringContainsString('Графіки можуть змінюватися', $text);
        $this->assertStringNotContainsString('5\.1', $text);

        // Without groups (e.g. the "Актуальна інформація" button) all new paragraphs are shown
        $this->assertStringContainsString('5\.1', MessageComposer::added($current, $previous)['text']);
    }

    public function test_groups_menu_has_a_sound_toggle_showing_the_current_mode(): void
    {
        $lastRow = fn (User $user) => last(json_decode(MessageComposer::groupsMenuUpdate($user)['reply_markup'], true)['inline_keyboard']);

        $this->assertSame(
            [['text' => MessageComposer::BUTTON_SOUND_ON, 'callback_data' => 'toggle_sound']],
            $lastRow(new User(['notify_silently' => false]))
        );
        $this->assertSame(
            [['text' => MessageComposer::BUTTON_SOUND_OFF, 'callback_data' => 'toggle_sound']],
            $lastRow(new User(['notify_silently' => true]))
        );
    }

    public function test_added_message_shows_a_whole_new_board_unfiltered(): void
    {
        $previous = UpdatedInformation::make('Zakarpattia', 'demo', 'В 07:00 відключаємо приєднання по ГПВ 1-1 чергу');
        $current = UpdatedInformation::make('Zakarpattia', 'demo', implode("\n\n", [
            'В 08:00 відключаємо приєднання по ГПВ 4.2 чергу',
            'В 08:30 відключаємо приєднання по ГПВ 5.1, 6.2 чергу',
        ]));

        $text = MessageComposer::added($current, $previous, groups: ['4-2'])['text'];

        $this->assertStringContainsString('Актуальна інформація', $text);
        $this->assertStringContainsString('4\.2', $text);
        $this->assertStringContainsString('5\.1', $text);
    }
}
