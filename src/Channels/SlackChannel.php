<?php

namespace Brainy\ErrorNotifier\Channels;

use Brainy\ErrorNotifier\Formatters\SlackBlockKitFormatter;
use Throwable;

class SlackChannel extends WebhookChannel
{
    protected SlackBlockKitFormatter $formatter;

    /**
     * @param array<string, mixed> $config
     * @param SlackBlockKitFormatter|null $formatter
     */
    public function __construct(array $config, ?SlackBlockKitFormatter $formatter = null)
    {
        $this->config = $config;
        $this->formatter = $formatter ?? new SlackBlockKitFormatter();
    }

    protected function name(): string
    {
        return 'Slack';
    }

    protected function buildPayload(Throwable $exception, array $context): array
    {
        return $this->formatter->format($exception, $context, $this->config);
    }
}
