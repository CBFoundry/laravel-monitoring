<?php

namespace CBFoundry\Monitoring\Tests;

use CBFoundry\Monitoring\MonitoringServiceProvider;
use CBFoundry\Monitoring\ScrubSentryEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Sentry\Laravel\ServiceProvider as SentryServiceProvider;
use Sentry\State\HubInterface;

class SettingsTest extends TestCase
{
    public function test_personal_data_settings_are_safe(): void
    {
        $this->assertSafe(config('sentry'));
    }

    public function test_the_running_client_uses_them(): void
    {
        $options = $this->app->make(HubInterface::class)->getClient()?->getOptions();

        $this->assertSame([ScrubSentryEvent::class, 'beforeSend'], $options?->getBeforeSendCallback());
        $this->assertFalse($options->shouldSendDefaultPii());
        $this->assertSame('never', $options->getMaxRequestBodySize());
        $this->assertSame([1.0, 2.0], [(float) $options->getHttpConnectTimeout(), (float) $options->getHttpTimeout()]);
        $this->assertFalse($options->isTracingEnabled());
    }

    /** @param list<class-string> $order */
    #[DataProvider('providerOrders')]
    public function test_an_app_cannot_weaken_them_by_accident(array $order): void
    {
        // What a published config/sentry.php would bring in.
        config(['sentry' => ['dsn' => null, 'send_default_pii' => true, 'max_request_body_size' => 'always', 'data_collection' => ['user' => true],
            'before_send' => null, 'breadcrumbs' => ['sql_bindings' => true, 'logs' => true], 'tracing' => ['views' => true], 'traces_sampler' => 'app_sampler', 'enable_tracing' => true]]);

        foreach ($order as $provider) {
            $instance = new $provider($this->app);
            $instance->register();
        }

        $this->assertSafe(config('sentry'));
    }

    /** @return array<string, array{list<class-string>}> */
    public static function providerOrders(): array
    {
        return [
            'Sentry first' => [[SentryServiceProvider::class, MonitoringServiceProvider::class]],
            'this package first' => [[MonitoringServiceProvider::class, SentryServiceProvider::class]],
        ];
    }

    public function test_config_can_be_cached(): void
    {
        // `config:cache` writes the array with var_export.
        $config = config('sentry');

        $this->assertEquals($config, eval('return '.var_export($config, true).';'));
    }

    public function test_release_comes_from_the_revision_file_then_composer(): void
    {
        $base = sys_get_temp_dir().'/monitoring-'.uniqid();
        mkdir($base);
        $this->app->setBasePath($base);

        $this->assertNull($this->releaseAfterRegistering());

        file_put_contents("{$base}/composer.json", '{"version": "1.2.3"}');
        $this->assertSame('1.2.3', $this->releaseAfterRegistering());

        file_put_contents("{$base}/REVISION", "abc1234\n");
        $this->assertSame('abc1234', $this->releaseAfterRegistering());

        $this->assertSame('from-env', $this->releaseAfterRegistering('from-env'));

        array_map(unlink(...), ["{$base}/composer.json", "{$base}/REVISION"]);
        rmdir($base);
    }

    /** @param list<class-string> $order */
    #[DataProvider('providerOrders')]
    public function test_release_from_the_environment_wins_in_either_order(array $order): void
    {
        $_ENV['SENTRY_RELEASE'] = 'abc1234';
        config(['sentry' => []]);

        try {
            foreach ($order as $provider) {
                $instance = new $provider($this->app);
                $instance->register();
            }
        } finally {
            unset($_ENV['SENTRY_RELEASE']);
        }

        $this->assertSame('abc1234', config('sentry.release'));
    }

    private function releaseAfterRegistering(?string $configured = null): ?string
    {
        config(['sentry.release' => $configured]);
        $provider = new MonitoringServiceProvider($this->app);
        $provider->register();

        return config('sentry.release');
    }

    /** @param array<string, mixed> $config */
    private function assertSafe(array $config): void
    {
        $this->assertSame([ScrubSentryEvent::class, 'beforeSend'], $config['before_send']);
        $this->assertFalse($config['send_default_pii']);
        $this->assertNull($config['data_collection']);
        $this->assertSame('never', $config['max_request_body_size']);
        $this->assertFalse($config['breadcrumbs']['sql_bindings']);
        $this->assertFalse($config['breadcrumbs']['logs']);
        // Tracing would add headers to every outgoing request.
        $this->assertNull($config['traces_sample_rate']);
        $this->assertNull($config['traces_sampler']);
        $this->assertNotTrue($config['enable_tracing'] ?? null);
        $this->assertSame([], array_filter($config['tracing']));
    }
}
