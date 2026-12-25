<?php

namespace CBFoundry\Monitoring;

use Illuminate\Support\Facades\Http;
use Throwable;

final class Heartbeat
{
    /** Report that something ran. Never throws: monitoring must not break the thing it watches. */
    public static function ping(?string $url): void
    {
        if (blank($url)) {
            return;
        }

        try {
            Http::timeout(5)->get($url);
        } catch (Throwable) {
            // The missing heartbeat is the alert.
        }
    }
}
