<?php

namespace Brainy\ErrorNotifier;

use Brainy\ErrorNotifier\Channels\ChannelInterface;
use Brainy\ErrorNotifier\Channels\DiscordChannel;
use Brainy\ErrorNotifier\Channels\SlackChannel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ErrorNotifierManager
{
    protected Application $app;
    /**
     * @var array<string, mixed>
     */
    protected array $config;
    protected RateLimiter $rateLimiter;
    protected IgnoredExceptions $ignoredExceptions;
    protected ValueMasker $valueMasker;

    /**
     * @var array<string, ChannelInterface>
     */
    protected array $channels = [];

    /**
     * @param Application $app
     * @param array<string, mixed> $config
     * @param RateLimiter $rateLimiter
     * @param IgnoredExceptions $ignoredExceptions
     * @param ValueMasker $valueMasker
     */
    public function __construct(
        Application $app,
        array $config,
        RateLimiter $rateLimiter,
        IgnoredExceptions $ignoredExceptions,
        ValueMasker $valueMasker
    ) {
        $this->app = $app;
        $this->config = $config;
        $this->rateLimiter = $rateLimiter;
        $this->ignoredExceptions = $ignoredExceptions;
        $this->valueMasker = $valueMasker;

        $this->registerDefaultChannels();
    }

    /**
     * Notify configured channels about the exception if allowed.
     *
     * This method never throws: a failure inside the notifier must not interfere
     * with Laravel's own exception reporting.
     */
    public function notify(Throwable $exception): void
    {
        try {
            if (!$this->shouldNotify($exception)) {
                return;
            }

            // Context is collected now, while the request is still available.
            $context = $this->collectContext($exception);

            if ($this->shouldDefer()) {
                // Send after the response has been sent to the client so that a
                // slow webhook does not delay the user-facing response.
                $this->app->terminating(function () use ($exception, $context): void {
                    $this->dispatch($exception, $context);
                });
                return;
            }

            $this->dispatch($exception, $context);
        } catch (Throwable $e) {
            $this->reportInternalFailure($e);
        }
    }

    /**
     * Send the notification to every enabled channel.
     *
     * @param array<string, mixed> $context
     */
    protected function dispatch(Throwable $exception, array $context): void
    {
        foreach ($this->channels as $channel) {
            try {
                if ($channel->isEnabled()) {
                    $channel->send($exception, $context);
                }
            } catch (Throwable $e) {
                $this->reportInternalFailure($e);
            }
        }
    }

    /**
     * Whether sending should be postponed until the application terminates.
     *
     * Only HTTP requests are deferred: console commands and queue workers are
     * long-running or terminate without a response, so they send immediately.
     */
    protected function shouldDefer(): bool
    {
        return (bool) ($this->config['defer'] ?? true)
            && !$this->app->runningInConsole();
    }

    protected function reportInternalFailure(Throwable $e): void
    {
        try {
            Log::warning('ErrorNotifier: Failed to process notification: ' . get_class($e));
        } catch (Throwable) {
            // Logging is unavailable; give up silently.
        }
    }

    /**
     * Check if notifications are enabled and exception passes filters.
     */
    public function shouldNotify(Throwable $exception): bool
    {
        if (!$this->isMasterEnabled()) {
            return false;
        }

        if ($this->ignoredExceptions->shouldIgnore($exception)) {
            return false;
        }

        if (!$this->rateLimiter->shouldNotify($exception)) {
            return false;
        }

        return true;
    }

    /**
     * Determine if error notification is enabled based on config and environment.
     */
    public function isMasterEnabled(): bool
    {
        $explicit = $this->config['enabled'] ?? null;
        if ($explicit !== null) {
            return (bool) $explicit;
        }

        // Automatic mode: check environment and whether at least one channel has a webhook configured
        $env = $this->app->environment();
        $allowedEnvs = $this->config['environments'] ?? ['production', 'staging'];

        if (!in_array('*', $allowedEnvs, true) && !in_array($env, $allowedEnvs, true)) {
            return false;
        }

        foreach ($this->channels as $channel) {
            if ($channel->isEnabled()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect request and execution context safely.
     *
     * Everything returned here is masked and may be sent to third parties.
     *
     * @return array<string, mixed>
     */
    public function collectContext(?Throwable $exception = null): array
    {
        $context = [
            'environment' => $this->app->environment(),
        ];

        if ($exception !== null) {
            $context['message'] = $this->valueMasker->maskExceptionMessage($exception);
        }

        if ($this->app->runningInConsole()) {
            /** @var list<string> $argv */
            $argv = array_values(array_map('strval', (array) ($_SERVER['argv'] ?? ['artisan'])));
            $context['url'] = 'CLI: ' . implode(' ', $this->valueMasker->maskArgv($argv));
            return $context;
        }

        /** @var Request|null $request */
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        if (!$request instanceof Request) {
            return $context;
        }

        $context['url'] = $this->valueMasker->maskUrl($request->fullUrl());
        $context['method'] = $request->method();
        $context['ip'] = $request->ip();

        // Mask and collect request payload
        try {
            $input = $request->all();
            if (!empty($input)) {
                $context['payload'] = $this->valueMasker->mask($input);
            }
        } catch (Throwable) {
            // Ignore input collection error
        }

        // Collect authenticated user if available
        try {
            $user = $request->user();
            if (is_object($user)) {
                $userId = method_exists($user, 'getAuthIdentifier')
                    ? (string) $user->getAuthIdentifier()
                    : (string) ($user->id ?? 'unknown');
                $userEmail = isset($user->email) ? (string) $user->email : null;
                $context['user'] = [
                    'id' => $userId,
                    'email' => $userEmail,
                ];
            }
        } catch (Throwable) {
            // Ignore user resolution failure
        }

        return $context;
    }

    /**
     * Register a custom notification channel.
     */
    public function registerChannel(string $name, ChannelInterface $channel): self
    {
        $this->channels[$name] = $channel;
        return $this;
    }

    /**
     * Initialize default Slack and Discord channels.
     */
    protected function registerDefaultChannels(): void
    {
        $messageConfig = $this->config['message'] ?? [];
        $maxTraceLines = $this->config['max_trace_lines'] ?? 12;
        $timeout = $this->config['timeout'] ?? 3;

        /** @var array<string, mixed> $slackRaw */
        $slackRaw = $this->config['channels']['slack'] ?? [];
        $slackConfig = array_merge(
            ['message' => $messageConfig, 'max_trace_lines' => $maxTraceLines, 'timeout' => $timeout],
            $slackRaw
        );
        $this->channels['slack'] = new SlackChannel($slackConfig);

        /** @var array<string, mixed> $discordRaw */
        $discordRaw = $this->config['channels']['discord'] ?? [];
        $discordConfig = array_merge(
            ['message' => $messageConfig, 'max_trace_lines' => $maxTraceLines, 'timeout' => $timeout],
            $discordRaw
        );
        $this->channels['discord'] = new DiscordChannel($discordConfig);
    }
}
