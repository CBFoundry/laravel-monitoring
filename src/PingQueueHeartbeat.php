<?php

namespace CBFoundry\Monitoring;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Proves that a worker takes jobs from the default queue. */
class PingQueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Heartbeat::ping(config('monitoring.queue_heartbeat_url'));
    }
}
