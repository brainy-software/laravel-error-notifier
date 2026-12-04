<?php

namespace Brainy\ErrorNotifier\Channels;

use Brainy\ErrorNotifier\Formatters\DiscordEmbedFormatter;
use Throwable;

class DiscordChannel extends WebhookChannel
{
    protected DiscordEmbedFormatter $formatter;

    /**
     * @param array<string, mixed> $config
     * @param DiscordEmbedFormatter|null $formatter
     */
    public function __construct(array $config, ?DiscordEmbedFormatter $formatter = null)
    {
        $this->config = $config;
        $this->formatter = $formatter ?? new DiscordEmbedFormatter();
    }

    protected function name(): string
    {
        return 'Discord';
    }

    protected function buildPayload(Throwable $exception, array $context): array
    {
        return $this->formatter->format($exception, $context, $this->config);
    }
}
