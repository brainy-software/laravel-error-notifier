<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Error Notifier Master Switch
    |--------------------------------------------------------------------------
    |
    | When set to null, the notifier automatically activates if at least one
    | webhook URL (Slack or Discord) is configured, typically in staging
    | or production environments. Set explicitly to true/false to override.
    |
    */
    'enabled' => env('ERROR_NOTIFIER_ENABLED', null),

    /*
    |--------------------------------------------------------------------------
    | Environments to Notify
    |--------------------------------------------------------------------------
    |
    | By default, notifications will only be triggered when running in
    | these environments. Use ['*'] to trigger in all environments.
    |
    */
    'environments' => [
        'production',
        'staging',
    ],

    /*
    |--------------------------------------------------------------------------
    | Notification Channels
    |--------------------------------------------------------------------------
    |
    | Configure destination webhooks. Multiple channels can be active simultaneously.
    |
    */
    'channels' => [
        'slack' => [
            'enabled' => env('ERROR_NOTIFIER_SLACK_ENABLED', true),
            'webhook_url' => env('ERROR_NOTIFIER_SLACK_WEBHOOK', null),
            'channel' => env('ERROR_NOTIFIER_SLACK_CHANNEL', null),
            'username' => env('ERROR_NOTIFIER_SLACK_USERNAME', 'Error Notifier'),
            'icon_emoji' => env('ERROR_NOTIFIER_SLACK_ICON', ':rotating_light:'),
            'mention' => env('ERROR_NOTIFIER_SLACK_MENTION', null), // e.g. '@channel', '<!here>', '<@U12345>'
        ],
        'discord' => [
            'enabled' => env('ERROR_NOTIFIER_DISCORD_ENABLED', true),
            'webhook_url' => env('ERROR_NOTIFIER_DISCORD_WEBHOOK', null),
            'username' => env('ERROR_NOTIFIER_DISCORD_USERNAME', 'Error Notifier'),
            'avatar_url' => env('ERROR_NOTIFIER_DISCORD_AVATAR', null),
            'mention' => env('ERROR_NOTIFIER_DISCORD_MENTION', null), // e.g. '@everyone', '@here', '<@&role_id>'
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Message Customization & Field Visibility
    |--------------------------------------------------------------------------
    |
    | Customize the notification header title and control which contextual
    | fields (file, url, client ip, authenticated user, payload, trace)
    | are included in the notification cards.
    |
    */
    'message' => [
        // Title template. Placeholders: {environment}, {class}, {message}
        // When null, defaults to: '🚨 [{environment}] {class}'
        'title' => env('ERROR_NOTIFIER_TITLE_TEMPLATE', null),

        // Toggle individual fields in the notification card
        'fields' => [
            'file' => (bool) env('ERROR_NOTIFIER_FIELD_FILE', true),
            'environment' => (bool) env('ERROR_NOTIFIER_FIELD_ENV', true),
            'url' => (bool) env('ERROR_NOTIFIER_FIELD_URL', true),
            'ip' => (bool) env('ERROR_NOTIFIER_FIELD_IP', true),
            'user' => (bool) env('ERROR_NOTIFIER_FIELD_USER', true),
            'payload' => (bool) env('ERROR_NOTIFIER_FIELD_PAYLOAD', true),
            'trace' => (bool) env('ERROR_NOTIFIER_FIELD_TRACE', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Throttling / Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Prevent notification spam when identical exceptions recur rapidly.
    | Identical exceptions within the period (in seconds) are suppressed.
    |
    */
    'throttle' => [
        'enabled' => env('ERROR_NOTIFIER_THROTTLE_ENABLED', true),
        'period' => (int) env('ERROR_NOTIFIER_THROTTLE_PERIOD', 600), // 10 minutes
        'cache_store' => env('ERROR_NOTIFIER_CACHE_STORE', null), // null uses default cache
    ],

    /*
    |--------------------------------------------------------------------------
    | Ignored Exceptions
    |--------------------------------------------------------------------------
    |
    | Exceptions in this list will never trigger notifications.
    |
    */
    'ignored_exceptions' => [
        \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
        \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class,
        \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class,
        \Illuminate\Validation\ValidationException::class,
        \Illuminate\Auth\AuthenticationException::class,
        \Illuminate\Session\TokenMismatchException::class,
        \Illuminate\Routing\Exceptions\InvalidSignatureException::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sensitive Parameter Masking
    |--------------------------------------------------------------------------
    |
    | Keys matching these patterns will be masked before sending out. This
    | applies to request input, URL query parameters, CLI options and
    | "key=value" pairs found in exception messages. Patterns of 4 characters
    | or fewer (e.g. "pin") only match a whole word of the key ("pin_code",
    | "userPin"), so that they do not hit unrelated keys such as "shipping".
    |
    */
    'mask_keys' => [
        'password',
        'password_confirmation',
        'current_password',
        'passwd',
        'pwd',
        'token',
        'secret',
        'api_key',
        'apikey',
        'access_token',
        'authorization',
        'credit_card',
        'card_number',
        'cvv',
        'ssn',
        'otp',
        'pin',
        'cookie',
        'session',
        'private_key',
        'credential',
        'signature',
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | defer:   During HTTP requests, send notifications after the response has
    |          been sent (via the application's terminating callbacks) so a slow
    |          webhook never delays the user. Console commands and queue workers
    |          always send immediately.
    | timeout: Maximum seconds to wait for each webhook.
    |
    */
    'defer' => (bool) env('ERROR_NOTIFIER_DEFER', true),
    'timeout' => (int) env('ERROR_NOTIFIER_TIMEOUT', 3),

    /*
    |--------------------------------------------------------------------------
    | Stack Trace Display Limit
    |--------------------------------------------------------------------------
    |
    | Maximum number of application-level trace frames to display in the message.
    |
    */
    'max_trace_lines' => 12,
];
