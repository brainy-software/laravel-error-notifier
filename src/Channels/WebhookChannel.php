<?php

namespace Brainy\ErrorNotifier\Channels;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared delivery logic for webhook based channels.
 */
abstract class WebhookChannel implements ChannelInterface
{
    /**
     * @var array<string, mixed>
     */
    protected array $config;

    /**
     * Human readable channel name used in log messages.
     */
    abstract protected function name(): string;

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    abstract protected function buildPayload(Throwable $exception, array $context): array;

    public function isEnabled(): bool
    {
        return !empty($this->config['enabled']) && !empty($this->config['webhook_url']);
    }

    public function send(Throwable $exception, array $context): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        try {
            $payload = $this->buildPayload($exception, $context);
            $response = Http::connectTimeout($this->connectTimeout())
                ->timeout($this->timeout())
                ->post((string) $this->config['webhook_url'], $payload);

            if (!$response->successful()) {
                Log::warning("ErrorNotifier: Failed to post to {$this->name()} webhook.", [
                    'status' => $response->status(),
                    'body' => $this->redact(mb_substr($response->body(), 0, 500)),
                ]);
                return false;
            }

            return true;
        } catch (Throwable $e) {
            // Never let notification failures break the main application flow.
            // HTTP client errors embed the request URL, i.e. the webhook secret.
            Log::warning("ErrorNotifier: Exception while sending {$this->name()} notification: " . $this->redact($e->getMessage()));
            return false;
        }
    }

    protected function timeout(): int
    {
        return max(1, (int) ($this->config['timeout'] ?? 3));
    }

    protected function connectTimeout(): int
    {
        return min($this->timeout(), 2);
    }

    /**
     * Remove webhook URLs (which act as credentials) from text destined for logs.
     */
    protected function redact(string $text): string
    {
        $url = (string) ($this->config['webhook_url'] ?? '');
        if ($url !== '') {
            $text = str_replace($url, '[webhook URL redacted]', $text);
        }

        return (string) preg_replace(
            '~https?://(?:hooks\.slack\.com|(?:[a-z]+\.)?discord(?:app)?\.com/api/webhooks)/\S+~i',
            '[webhook URL redacted]',
            $text
        );
    }
}
