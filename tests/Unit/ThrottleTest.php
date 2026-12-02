<?php

namespace Tests\Unit;

use App\Helpers\ReminderSender;
use App\Helpers\ZakarpattiaScheduleFetcher;
use Tests\TestCase;

class ThrottleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(ZakarpattiaScheduleFetcher::class)->allows('sync')->andReturn([]);
        $this->mock(ReminderSender::class)->allows('send')->andReturn(0);
    }

    public function test_endpoints_called_from_the_same_ip_have_separate_limits(): void
    {
        // Cloud Scheduler calls every endpoint from the same IP
        $this->getJson('/api/reminders/send')->assertOk();
        $this->getJson('/api/reminders/send')->assertOk();

        $this->getJson('/api/schedule/fetch')->assertOk();
    }

    public function test_each_endpoint_is_still_limited(): void
    {
        $this->getJson('/api/schedule/fetch')->assertOk();
        $this->getJson('/api/schedule/fetch')->assertTooManyRequests();

        $this->getJson('/api/reminders/send')->assertOk();
        $this->getJson('/api/reminders/send')->assertOk();
        $this->getJson('/api/reminders/send')->assertTooManyRequests();
    }
}
