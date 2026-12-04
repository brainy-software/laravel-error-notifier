<?php

namespace Brainy\ErrorNotifier\Formatters;

use Throwable;

class DiscordEmbedFormatter
{
    protected int $maxTraceLines;
    protected TraceFormatter $trace;

    public function __construct(int $maxTraceLines = 12, ?TraceFormatter $trace = null)
    {
        $this->maxTraceLines = $maxTraceLines;
        $this->trace = $trace ?? new TraceFormatter();
    }

    /**
     * Format exception and context into Discord Webhook payload with Embeds.
     *
     * `$context['message']` (already sanitized by the manager) takes precedence
     * over the raw exception message.
     *
     * @param Throwable $exception
     * @param array<string, mixed> $context
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function format(Throwable $exception, array $context, array $config = []): array
    {
        $className = class_basename($exception);
        $message = $this->resolveMessage($exception, $context);
        $file = $this->trace->location($exception);
        $env = strtoupper((string) ($context['environment'] ?? 'UNKNOWN'));

        /** @var array<string, mixed> $messageConfig */
        $messageConfig = is_array($config['message'] ?? null) ? $config['message'] : [];
        /** @var array<string, bool> $fieldsConfig */
        $fieldsConfig = is_array($messageConfig['fields'] ?? null) ? $messageConfig['fields'] : [];
        $maxTraceLines = isset($config['max_trace_lines']) ? (int) $config['max_trace_lines'] : $this->maxTraceLines;

        $fields = [];

        if ($fieldsConfig['file'] ?? true) {
            $fields[] = [
                'name' => '📁 File',
                'value' => $this->inlineCode($file),
                'inline' => false,
            ];
        }

        if ($fieldsConfig['environment'] ?? true) {
            $fields[] = [
                'name' => '🌍 Environment',
                'value' => $this->inlineCode($env),
                'inline' => true,
            ];
        }

        if (($fieldsConfig['url'] ?? true) && !empty($context['url'])) {
            $method = (string) ($context['method'] ?? 'GET');
            $url = TraceFormatter::truncate((string) $context['url'], 500);
            $fields[] = [
                'name' => '🔗 Request',
                'value' => $this->inlineCode("{$method} {$url}"),
                'inline' => true,
            ];
        }

        if (($fieldsConfig['ip'] ?? true) && !empty($context['ip'])) {
            $fields[] = [
                'name' => '🖥️ Client IP',
                'value' => $this->inlineCode((string) $context['ip']),
                'inline' => true,
            ];
        }

        if (($fieldsConfig['user'] ?? true) && !empty($context['user'])) {
            $userInfo = is_array($context['user'])
                ? ($context['user']['id'] ?? json_encode($context['user']))
                : $context['user'];
            $fields[] = [
                'name' => '👤 User',
                'value' => $this->inlineCode((string) $userInfo),
                'inline' => true,
            ];
        }

        // Request Payload
        if (($fieldsConfig['payload'] ?? true) && !empty($context['payload']) && is_array($context['payload'])) {
            $jsonPayload = json_encode($context['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($jsonPayload && $jsonPayload !== '[]' && $jsonPayload !== '{}') {
                $fields[] = [
                    'name' => '📦 Request Data (Sanitized)',
                    'value' => $this->codeBlock(TraceFormatter::truncate($jsonPayload, 800), 'json'),
                    'inline' => false,
                ];
            }
        }

        // Stack Trace
        if ($fieldsConfig['trace'] ?? true) {
            $trace = $this->trace->appTrace($exception, $maxTraceLines);
            if (!empty($trace)) {
                $fields[] = [
                    'name' => '📜 Stack Trace (Application Code)',
                    'value' => $this->codeBlock(TraceFormatter::truncate($trace, 1000)),
                    'inline' => false,
                ];
            }
        }

        // Title customization
        $titleTemplate = $messageConfig['title'] ?? null;
        if (!empty($titleTemplate) && is_string($titleTemplate)) {
            $title = str_replace(
                ['{environment}', '{class}', '{message}'],
                [$env, $className, $message],
                $titleTemplate
            );
        } else {
            $title = "🚨 [{$env}] {$className}";
        }

        $embed = [
            'title' => TraceFormatter::truncate($title, 256),
            'description' => $this->codeBlock(TraceFormatter::truncate($message, 500)),
            'color' => 0xE02424, // Red
            'fields' => $fields,
            'timestamp' => date('c'),
            'footer' => [
                'text' => 'Powered by brainy/laravel-error-notifier',
            ],
        ];

        $mention = !empty($config['mention']) ? (string) $config['mention'] : '';

        $payload = [
            'embeds' => [$embed],
            // Only the configured mention may ping anyone; nothing derived from
            // the exception or request can trigger @everyone / role / user pings.
            'allowed_mentions' => $this->allowedMentions($mention),
        ];

        // Discord Mention (sent in content to trigger push notifications)
        if ($mention !== '') {
            $payload['content'] = $mention;
        }

        if (!empty($config['username'])) {
            $payload['username'] = $config['username'];
        }
        if (!empty($config['avatar_url'])) {
            $payload['avatar_url'] = $config['avatar_url'];
        }

        return $payload;
    }

    /**
     * Build the allowed_mentions object permitting only the configured mention.
     *
     * @return array<string, list<string>>
     */
    protected function allowedMentions(string $mention): array
    {
        $allowed = ['parse' => []];

        if ($mention === '') {
            return $allowed;
        }

        if (str_contains($mention, '@everyone') || str_contains($mention, '@here')) {
            $allowed['parse'][] = 'everyone';
        }

        if (preg_match_all('/<@&(\d+)>/', $mention, $roles)) {
            $allowed['roles'] = array_values(array_unique($roles[1]));
        }

        if (preg_match_all('/<@!?(\d+)>/', $mention, $users)) {
            $allowed['users'] = array_values(array_unique($users[1]));
        }

        return $allowed;
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function resolveMessage(Throwable $exception, array $context): string
    {
        $message = isset($context['message']) && is_string($context['message'])
            ? $context['message']
            : $exception->getMessage();

        return $message !== '' ? $message : '(No message)';
    }

    /**
     * Wrap untrusted text in a code block it cannot break out of.
     */
    protected function codeBlock(string $text, string $language = ''): string
    {
        // A zero-width space after every backtick that precedes another one
        // prevents "```" from ever appearing inside the block.
        $safe = (string) preg_replace('/`(?=`)/', "`\u{200B}", $text);

        return '```' . $language . "\n" . $safe . "\n```";
    }

    /**
     * Wrap untrusted text in an inline code span it cannot break out of.
     */
    protected function inlineCode(string $text): string
    {
        return '`' . str_replace('`', "\u{02CB}", $text) . '`';
    }
}
