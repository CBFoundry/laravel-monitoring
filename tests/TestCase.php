<?php

namespace CBFoundry\Monitoring\Tests;

use CBFoundry\Monitoring\MonitoringServiceProvider;
use Orchestra\Testbench\TestCase as Testbench;
use Sentry\Laravel\ServiceProvider as SentryServiceProvider;

abstract class TestCase extends Testbench
{
    protected function getPackageProviders($app): array
    {
        return [SentryServiceProvider::class, MonitoringServiceProvider::class];
    }
}
