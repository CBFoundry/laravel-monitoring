<?php

namespace CBFoundry\Monitoring\Tests;

use CBFoundry\Monitoring\PingQueueHeartbeat;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class HeartbeatTest extends TestCase
{
    private const SCHEDULER = 'https://uptime.test/api/push/scheduler';

    private const QUEUE = 'https://uptime.test/api/push/queue';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['monitoring.scheduler_heartbeat_url' => self::SCHEDULER, 'monitoring.queue_heartbeat_url' => self::QUEUE]);
    }

    public function test_command_calls_the_scheduler_address_and_queues_the_job(): void
    {
        Http::fake();
        Queue::fake();

        $this->artisan('monitoring:heartbeat')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SCHEDULER);
        Queue::assertPushed(PingQueueHeartbeat::class, 1);
    }

    public function test_job_calls_the_queue_address(): void
    {
        Http::fake();

        $job = new PingQueueHeartbeat;
        $job->handle();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::QUEUE);
    }

    public function test_nothing_happens_without_addresses(): void
    {
        config(['monitoring.scheduler_heartbeat_url' => null, 'monitoring.queue_heartbeat_url' => '']);
        Http::fake();
        Queue::fake();

        $this->artisan('monitoring:heartbeat')->assertSuccessful();
        $job = new PingQueueHeartbeat;
        $job->handle();

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_a_failing_address_is_ignored(): void
    {
        Http::fake([self::SCHEDULER => Http::response('', 500), self::QUEUE => Http::failedConnection()]);
        Queue::fake();

        $this->artisan('monitoring:heartbeat')->assertSuccessful();
        $job = new PingQueueHeartbeat;
        $job->handle();

        Queue::assertPushed(PingQueueHeartbeat::class, 1);
    }

    public function test_command_runs_every_five_minutes_when_an_address_is_set(): void
    {
        // The scheduler is filled when the console starts.
        Artisan::all();

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'monitoring:heartbeat'));

        $this->assertSame('*/5 * * * *', $event?->expression);
        $this->assertTrue($event->filtersPass($this->app));

        config(['monitoring.scheduler_heartbeat_url' => null]);
        $this->assertTrue($event->filtersPass($this->app));

        config(['monitoring.queue_heartbeat_url' => '']);
        $this->assertFalse($event->filtersPass($this->app));
    }
}
