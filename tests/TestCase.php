<?php

namespace Brainy\ErrorNotifier\Tests;

use Brainy\ErrorNotifier\ErrorNotifierServiceProvider;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase as Orchestra;
use ReflectionProperty;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            ErrorNotifierServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.env', 'production');
        $app['config']->set('cache.default', 'array');
    }

    /**
     * Make the application behave as if it were serving the given HTTP request
     * (tests run under the CLI SAPI, so runningInConsole() would be true otherwise).
     */
    protected function simulateHttpRequest(Request $request): void
    {
        $property = new ReflectionProperty($this->app, 'isRunningInConsole');
        $property->setValue($this->app, false);

        $this->app->instance('request', $request);
    }

    /**
     * Enable only the Slack channel with a fake webhook URL.
     */
    protected function enableSlack(string $webhook = 'https://hooks.slack.com/services/TEST/SLACK/WEBHOOK'): void
    {
        config()->set('error-notifier.enabled', true);
        config()->set('error-notifier.channels.slack.enabled', true);
        config()->set('error-notifier.channels.slack.webhook_url', $webhook);
        config()->set('error-notifier.channels.discord.enabled', false);
    }

    /**
     * Enable only the Discord channel with a fake webhook URL.
     */
    protected function enableDiscord(string $webhook = 'https://discord.com/api/webhooks/123/TEST_DISCORD_TOKEN'): void
    {
        config()->set('error-notifier.enabled', true);
        config()->set('error-notifier.channels.discord.enabled', true);
        config()->set('error-notifier.channels.discord.webhook_url', $webhook);
        config()->set('error-notifier.channels.slack.enabled', false);
    }
}
