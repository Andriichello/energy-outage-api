<?php

namespace Tests\Unit;

use App\Helpers\GroupHelper;
use App\Helpers\GroupTimeline;
use App\Helpers\MessageComposer;
use App\Helpers\ScheduleImageParser;
use App\Models\ScheduleImage;
use App\Models\UpdatedInformation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GroupTimelineTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Time in Kyiv on 2026-12-02 (or the given date).
     */
    protected function kyiv(string $time, string $date = '2026-12-02'): Carbon
    {
        return Carbon::parse("{$date} {$time}", GroupHelper::TIMEZONE);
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
     * A schedule image for the given date with the given slots by group
     * (others without outages).
     */
    protected function image(string $date, array $slots = [], string $status = 'parsed'): ScheduleImage
    {
        return new ScheduleImage([
            'provider' => 'Zakarpattia',
            'date' => $date,
            'status' => $status,
            'slots' => $status === 'parsed'
                ? array_merge(array_fill_keys(GroupHelper::AVAILABLE_GROUPS, $this->slots()), $slots)
                : null,
        ]);
    }

    /**
     * A board with the given directives, fetched at the given time.
     */
    protected function board(array $paragraphs, Carbon $fetchedAt): UpdatedInformation
    {
        // Stored in UTC, like the fetcher does (Eloquent ignores the timezone)
        return UpdatedInformation::make(
            'Zakarpattia',
            'https://example.com',
            implode("\n\n", $paragraphs),
            $fetchedAt->copy()->utc()
        );
    }

    /**
     * Today's plan for 4-2: off 08:00–10:00 and 19:00–21:00.
     */
    protected function plan(): ScheduleImage
    {
        return $this->image('2026-12-02', ['4-2' => $this->slots(['08:00', '10:00'], ['19:00', '21:00'])]);
    }

    public function test_schedule_alone_gives_the_planned_switches(): void
    {
        $timeline = GroupTimeline::build(null, [$this->plan()], $this->kyiv('09:00'));

        $this->assertTrue($timeline->hasData());
        $this->assertSame(['off' => true, 'since' => '08:00', 'day' => 0], $timeline->currentStatuses()['4-2']);
        $this->assertSame(['off' => false, 'since' => null, 'day' => null], $timeline->currentStatuses()['1-1']);
        $this->assertSame(
            [
                ['time' => '10:00', 'off' => false, 'day' => 0],
                ['time' => '19:00', 'off' => true, 'day' => 0],
                ['time' => '21:00', 'off' => false, 'day' => 0],
            ],
            $timeline->upcoming()['4-2']
        );
    }

    public function test_board_governs_its_span_and_the_plan_the_rest(): void
    {
        $board = $this->board([
            'В 08:20 відключаємо приєднання по ГПВ 4.2 чергу',
            'В 12:30 включаємо приєднання по ГПВ 4.2 чергу',
        ], $this->kyiv('12:31'));

        $timeline = GroupTimeline::build($board, [$this->plan()], $this->kyiv('13:00'));

        // The planned 08:00 is replaced by the board's 08:20, the planned 10:00 is inside the board's span
        $this->assertSame(
            [['time' => '08:20', 'off' => true, 'day' => 0], ['time' => '12:30', 'off' => false, 'day' => 0]],
            $timeline->history()['4-2']
        );
        $this->assertSame(
            [['time' => '19:00', 'off' => true, 'day' => 0], ['time' => '21:00', 'off' => false, 'day' => 0]],
            $timeline->upcoming()['4-2']
        );
    }

    public function test_plan_fills_in_until_the_board_posts_more(): void
    {
        $board = $this->board(['В 08:20 відключаємо приєднання по ГПВ 4.2 чергу'], $this->kyiv('08:21'));

        $timeline = GroupTimeline::build($board, [$this->plan()], $this->kyiv('09:00'));

        $this->assertSame(['off' => true, 'since' => '08:20', 'day' => 0], $timeline->currentStatuses()['4-2']);
        $this->assertSame(
            ['10:00', '19:00', '21:00'],
            array_column($timeline->upcoming()['4-2'], 'time')
        );

        $user = new User();
        $user->interested_groups = ['4-2'];

        $this->assertSame(
            "✅ Черга 4-2 🪫\n" .
            "Без світла з 08:20\n\n" .
            "Заплановано:\n" .
            "💡 10:00\n" .
            "🪫 19:00 → 💡 21:00\n\n" .
            "Історія:\n" .
            "🪫 08:20",
            MessageComposer::groupStatusText('4-2', $timeline, $user)
        );
    }

    public function test_directive_replaces_a_nearby_planned_switch_the_same_way(): void
    {
        // Turned on 9 minutes later than planned
        $board = $this->board(['В 10:09 включаємо приєднання по ГПВ 4.2 чергу'], $this->kyiv('10:09'));

        $timeline = GroupTimeline::build($board, [$this->plan()], $this->kyiv('10:30'));

        $this->assertSame(
            [['time' => '08:00', 'off' => true, 'day' => 0], ['time' => '10:09', 'off' => false, 'day' => 0]],
            $timeline->history()['4-2']
        );
    }

    public function test_nearby_planned_switch_the_other_way_is_kept(): void
    {
        $plan = $this->image('2026-12-02', ['1-1' => $this->slots(['06:00', '07:30'])]);
        $board = $this->board(['В 08:00 відключаємо приєднання по ГПВ 1.1 чергу'], $this->kyiv('08:00'));

        $timeline = GroupTimeline::build($board, [$plan], $this->kyiv('08:10'));

        $this->assertSame(['06:00', '07:30', '08:00'], array_column($timeline->history()['1-1'], 'time'));
        $this->assertTrue($timeline->currentStatuses()['1-1']['off']);
    }

    public function test_board_from_an_earlier_day_is_ignored(): void
    {
        $board = $this->board(['В 08:20 відключаємо приєднання по ГПВ 4.2 чергу'], $this->kyiv('08:21', '2026-11-29'));

        $timeline = GroupTimeline::build($board, [$this->plan()], $this->kyiv('09:00'));
        $this->assertSame(['off' => true, 'since' => '08:00', 'day' => 0], $timeline->currentStatuses()['4-2']);

        $timeline = GroupTimeline::build($board, [], $this->kyiv('09:00'));
        $this->assertFalse($timeline->hasData());
        $this->assertSame("Черга 4-2\nНемає даних", MessageComposer::groupStatusText('4-2', $timeline));
    }

    public function test_images_that_were_not_parsed_are_ignored(): void
    {
        $timeline = GroupTimeline::build(null, [$this->image('2026-12-02', status: 'failed')], $this->kyiv('09:00'));

        $this->assertFalse($timeline->hasData());
    }

    public function test_yesterdays_schedule_carries_over_midnight(): void
    {
        $yesterday = $this->image('2026-12-01', ['1-1' => $this->slots(['22:00', '24:00'])]);
        $today = $this->image('2026-12-02', ['1-1' => $this->slots(['00:00', '01:00'])]);

        $timeline = GroupTimeline::build(null, [$today, $yesterday], $this->kyiv('00:30'));

        $this->assertSame(['off' => true, 'since' => '22:00', 'day' => -1], $timeline->currentStatuses()['1-1']);
        $this->assertSame([['time' => '01:00', 'off' => false, 'day' => 0]], $timeline->upcoming()['1-1']);
    }

    public function test_popup_journal_pairs_outages_and_names_yesterday(): void
    {
        $yesterday = $this->image('2026-12-01', ['1-1' => $this->slots(['18:00', '19:00'], ['22:00', '24:00'])]);
        $today = $this->image('2026-12-02', ['1-1' => $this->slots(['00:00', '01:00'])]);

        $timeline = GroupTimeline::build(null, [$today, $yesterday], $this->kyiv('00:30'));

        // Newest first, yesterday's after its weekday (2026-12-01 is a Tuesday)
        $this->assertSame(
            MessageComposer::EMOJI_SPACER . " Черга 1-1 🪫\n" .
            "Без світла з 22:00\n\n" .
            "Заплановано:\n" .
            "💡 01:00\n\n" .
            "Історія:\n" .
            "(вівторок)\n" .
            "🪫 22:00\n" .
            "🪫 18:00 → 💡 19:00",
            MessageComposer::groupStatusText('1-1', $timeline)
        );
    }

    public function test_upcoming_includes_tomorrow_within_a_day(): void
    {
        $today = $this->image('2026-12-02', ['1-1' => $this->slots(['20:00', '21:00'])]);
        $tomorrow = $this->image('2026-12-03', ['1-1' => $this->slots(['00:00', '02:00'], ['23:00', '24:00'])]);

        $timeline = GroupTimeline::build(null, [$today, $tomorrow], $this->kyiv('22:00'));

        // Tomorrow's 23:00 is more than a day ahead
        $this->assertSame(
            [['time' => '00:00', 'off' => true, 'day' => 1], ['time' => '02:00', 'off' => false, 'day' => 1]],
            $timeline->upcoming()['1-1']
        );
    }

    public function test_quick_view_lists_switches_within_a_day(): void
    {
        $today = $this->image('2026-12-02', ['1-1' => $this->slots(['08:00', '10:00'], ['19:00', '21:00'])]);
        $tomorrow = $this->image('2026-12-03', ['1-1' => $this->slots(['06:00', '08:00'])]);

        $timeline = GroupTimeline::build(null, [$today, $tomorrow], $this->kyiv('09:00'));

        $this->assertSame(
            "`1-1  🪫 08:00 → 💡 10:00`\n" .
            "`     🪫 19:00 → 💡 21:00`\n" .
            "`     (четвер)`\n" .
            "`     🪫 06:00 → 💡 08:00`\n\n" .
            "`4-2  💡`",
            MessageComposer::statusLines(
                array_intersect_key($timeline->currentStatuses(), array_flip(['1-1', '4-2'])),
                $timeline->upcoming(),
                $timeline->today()
            )
        );
    }

    public function test_popup_never_ends_with_a_weekday_without_switches(): void
    {
        // An outage every other half an hour today and tomorrow
        $busy = array_map(fn (int $slot) => $slot % 2 === 0, range(0, ScheduleImageParser::SLOTS - 1));
        $today = $this->image('2026-12-02', ['1-1' => $busy]);
        $tomorrow = $this->image('2026-12-03', ['1-1' => $busy]);

        foreach (['18:10', '20:10', '21:40', '22:10', '23:10', '23:40'] as $time) {
            $text = MessageComposer::groupStatusText('1-1', GroupTimeline::build(null, [$today, $tomorrow], $this->kyiv($time)));
            $lines = explode("\n", $text);

            $this->assertLessThanOrEqual(MessageComposer::POPUP_LIMIT, intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2));
            $this->assertStringStartsNotWith('(', end($lines), "At {$time}");
        }
    }

    public function test_current_uses_the_latest_board_and_parsed_schedules(): void
    {
        Carbon::setTestNow($this->kyiv('09:00'));

        $plan = $this->plan();
        $plan->fill([
            'source_path' => '/media/a_GPV.png',
            'source_url' => 'https://example.com/media/a_GPV.png',
            'option_key' => 'pw_gpv_image_today',
            'storage_path' => 'schedules/a_GPV.png',
            'image_hash' => str_repeat('0', 64),
            'expected_date' => '2026-12-02',
            'fetched_at' => $this->kyiv('07:00')->utc(),
        ])->save();

        // A newer image of today that couldn't be parsed doesn't hide the schedule
        $failed = $this->image('2026-12-02', status: 'failed');
        $failed->fill([
            'source_path' => '/media/b_GPV.png',
            'source_url' => 'https://example.com/media/b_GPV.png',
            'option_key' => 'pw_gpv_image_today',
            'storage_path' => 'schedules/b_GPV.png',
            'image_hash' => str_repeat('1', 64),
            'expected_date' => '2026-12-02',
            'fetched_at' => $this->kyiv('08:30')->utc(),
        ])->save();

        $this->board(['В 08:20 відключаємо приєднання по ГПВ 4.2 чергу'], $this->kyiv('08:21'))->saveQuietly();

        $timeline = GroupTimeline::current();

        $this->assertSame(['off' => true, 'since' => '08:20', 'day' => 0], $timeline->currentStatuses()['4-2']);
        $this->assertSame('10:00', $timeline->upcoming()['4-2'][0]['time']);

        Carbon::setTestNow();
    }
}
