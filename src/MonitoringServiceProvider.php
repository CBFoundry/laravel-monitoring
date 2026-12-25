<?php

namespace CBFoundry\Monitoring;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class MonitoringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/monitoring.php', 'monitoring');

        // In register(), so that it is done before any provider boots and the Sentry client is built.
        config(['sentry' => $this->sentryConfig((array) config('sentry', []))]);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([__DIR__.'/../config/monitoring.php' => config_path('monitoring.php')], 'monitoring-config');
        $this->commands([SendHeartbeat::class]);

        // No withoutOverlapping(): a run takes seconds, and a stale lock would silence the heartbeat.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('monitoring:heartbeat')->everyFiveMinutes()
                ->when(fn (): bool => filled(config('monitoring.scheduler_heartbeat_url')) || filled(config('monitoring.queue_heartbeat_url')));
        });
    }

    /**
     * Fixed settings win over the app's own config/sentry.php, so an app cannot start sending personal data by accident.
     *
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     */
    private function sentryConfig(array $app): array
    {
        $defaults = [
            // A slow or unreachable server must not hold up a request.
            'http_connect_timeout' => 1,
            'http_timeout' => 2,
        ];

        $fixed = [
            'before_send' => [ScrubSentryEvent::class, 'beforeSend'],
            'send_default_pii' => false,
            // Any value here makes the Sentry package ignore send_default_pii.
            'data_collection' => null,
            'max_request_body_size' => 'never',

            // Errors only. Traces would also go out without the filter.
            'traces_sample_rate' => null,
            'traces_sampler' => null,
            'enable_tracing' => null,
            'profiles_sample_rate' => null,
            'enable_logs' => false,
            'enable_metrics' => false,

            'breadcrumbs' => [
                'logs' => false,
                'cache' => false,
                'livewire' => false,
                'sql_queries' => true,
                'sql_bindings' => false,
                'queue_info' => true,
                'command_info' => false,
                'http_client_requests' => false,
                'notifications' => false,
            ],

            // Without these the Sentry package still listens to every query, view and cache call, and adds trace
            // headers to every outgoing request, even though traces_sample_rate is null.
            'tracing' => [
                'queue_job_transactions' => false,
                'queue_jobs' => false,
                'sql_queries' => false,
                'sql_bindings' => false,
                'sql_origin' => false,
                'views' => false,
                'livewire' => false,
                'http_client_requests' => false,
                'cache' => false,
                'redis_commands' => false,
                'redis_origin' => false,
                'notifications' => false,
                'gen_ai' => false,
                'missing_routes' => false,
                'default_integrations' => false,
            ],
        ];

        // This provider usually registers before Sentry's, whose config file would read SENTRY_RELEASE, so read it here.
        $fixed['release'] = ($app['release'] ?? null) ?: env('SENTRY_RELEASE') ?: $this->release();

        return $fixed + $app + $defaults;
    }

    /** The deployed commit from a REVISION file written by the deploy, or the version in composer.json. */
    private function release(): ?string
    {
        if (is_file($file = base_path('REVISION'))) {
            return trim((string) file_get_contents($file)) ?: null;
        }

        return is_file($file = base_path('composer.json'))
            ? json_decode((string) file_get_contents($file), true)['version'] ?? null
            : null;
    }
}
