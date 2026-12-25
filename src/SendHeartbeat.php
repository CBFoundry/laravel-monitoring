<?php

namespace CBFoundry\Monitoring;

use Illuminate\Console\Command;

class SendHeartbeat extends Command
{
    protected $signature = 'monitoring:heartbeat';

    protected $description = 'Report that the scheduler and the queue are running';

    public function handle(): int
    {
        Heartbeat::ping(config('monitoring.scheduler_heartbeat_url'));

        if (filled(config('monitoring.queue_heartbeat_url'))) {
            PingQueueHeartbeat::dispatch();
        }

        return self::SUCCESS;
    }
}
