<?php

namespace Brainy\ErrorNotifier\Formatters;

use Throwable;

class SlackBlockKitFormatter
{
    protected int $maxTraceLines;
    protected TraceFormatter $trace;

    public function __construct(int $maxTraceLines = 12, ?TraceFormatter $trace = null)
    {
        $this->maxTraceLines = $maxTraceLines;
        $this->trace = $trace ?? new TraceFormatter();
    }

    /**
     * Format exception and context into Slack Block Kit payload.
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

        $blocks = [];

        // 0. Optional Mention Block (trusted configuration value, sent as-is)
        if (!empty($config['mention'])) {
            $blocks[] = [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => (string) $config['mention'],
                ],
            ];
        }

        // 1. Header Block (plain_text: Slack does not parse mentions or links here)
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

        $blocks[] = [
            'type' => 'header',
            'text' => [
                'type' => 'plain_text',
                'text' => TraceFormatter::truncate($title, 150),
                'emoji' => true,
            ],
        ];

        // 2. Exception Message
        $blocks[] = [
            'type' => 'section',
            'text' => [
                'type' => 'mrkdwn',
                'text' => "*Message:*\n" . $this->codeBlock(TraceFormatter::truncate($message, 500)),
            ],
        ];

        // 3. Metadata Fields Grid (Toggled by config)
        $fields = [];

        if ($fieldsConfig['file'] ?? true) {
            $fields[] = [
                'type' => 'mrkdwn',
                'text' => "*File:*\n" . $this->inlineCode($file),
            ];
        }

        if ($fieldsConfig['environment'] ?? true) {
            $fields[] = [
                'type' => 'mrkdwn',
                'text' => "*Environment:*\n" . $this->inlineCode($env),
            ];
        }

        if (($fieldsConfig['url'] ?? true) && !empty($context['url'])) {
            $method = (string) ($context['method'] ?? 'GET');
            $url = TraceFormatter::truncate((string) $context['url'], 500);
            $fields[] = [
                'type' => 'mrkdwn',
                'text' => "*Request:*\n" . $this->inlineCode("{$method} {$url}"),
            ];
        }

        if (($fieldsConfig['ip'] ?? true) && !empty($context['ip'])) {
            $fields[] = [
                'type' => 'mrkdwn',
                'text' => "*Client IP:*\n" . $this->inlineCode((string) $context['ip']),
            ];
        }

        if (($fieldsConfig['user'] ?? true) && !empty($context['user'])) {
            $userInfo = is_array($context['user'])
                ? ($context['user']['id'] ?? json_encode($context['user']))
                : $context['user'];
            $fields[] = [
                'type' => 'mrkdwn',
                'text' => "*User:*\n" . $this->inlineCode((string) $userInfo),
            ];
        }

        if (!empty($fields)) {
            $blocks[] = [
                'type' => 'section',
                'fields' => $fields,
            ];
        }

        // 4. Request Payload (if enabled and present)
        if (($fieldsConfig['payload'] ?? true) && !empty($context['payload']) && is_array($context['payload'])) {
            $jsonPayload = json_encode($context['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($jsonPayload && $jsonPayload !== '[]' && $jsonPayload !== '{}') {
                $blocks[] = [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => "*Request Data (Sanitized):*\n" . $this->codeBlock(TraceFormatter::truncate($jsonPayload, 800), 'json'),
                    ],
                ];
            }
        }

        // 5. Stack Trace (App-focused, if enabled)
        if ($fieldsConfig['trace'] ?? true) {
            $trace = $this->trace->appTrace($exception, $maxTraceLines);
            if (!empty($trace)) {
                $blocks[] = [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => "*Stack Trace (Application Code):*\n" . $this->codeBlock(TraceFormatter::truncate($trace, 1200)),
                    ],
                ];
            }
        }

        // 6. Footer / Context
        $timestamp = date('Y-m-d H:i:s T');
        $blocks[] = [
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'mrkdwn',
                    'text' => "🕒 {$timestamp} | Powered by *brainy/laravel-error-notifier*",
                ],
            ],
        ];

        $payload = ['blocks' => $blocks];

        if (!empty($config['channel'])) {
            $payload['channel'] = $config['channel'];
        }
        if (!empty($config['username'])) {
            $payload['username'] = $config['username'];
        }
        if (!empty($config['icon_emoji'])) {
            $payload['icon_emoji'] = $config['icon_emoji'];
        }

        return $payload;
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
     * Escape the control characters of Slack mrkdwn (&, <, >) so that untrusted
     * text cannot create mentions (<!channel>) or links (<url|label>).
     */
    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Wrap untrusted text in a code block it cannot break out of.
     */
    protected function codeBlock(string $text, string $language = ''): string
    {
        // A zero-width space after every backtick that precedes another one
        // prevents "```" from ever appearing inside the block.
        $safe = (string) preg_replace('/`(?=`)/', "`\u{200B}", self::escape($text));

        return '```' . ($language !== '' ? $language : '') . "\n" . $safe . "\n```";
    }

    /**
     * Wrap untrusted text in an inline code span it cannot break out of.
     */
    protected function inlineCode(string $text): string
    {
        return '`' . str_replace('`', "\u{02CB}", self::escape($text)) . '`';
    }
}
