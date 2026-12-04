<?php

namespace Brainy\ErrorNotifier\Tests\Feature;

use Brainy\ErrorNotifier\ErrorNotifierManager;
use Brainy\ErrorNotifier\RateLimiter;
use Brainy\ErrorNotifier\Tests\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;

class SecurityHardeningTest extends TestCase
{
    private function manager(): ErrorNotifierManager
    {
        return $this->app->make(ErrorNotifierManager::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function sentPayload(): array
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded, 'Exactly one webhook call was expected.');

        /** @var ClientRequest $request */
        $request = $recorded[0][0];

        return $request->data();
    }

    private function toJson(mixed $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function queryException(): QueryException
    {
        return new QueryException(
            'mysql',
            'select * from users where email = ? and password = ?',
            ['alice@example.com', '$2y$10$secrethashvalue'],
            new PDOException("SQLSTATE[23000]: Integrity constraint violation: Duplicate entry 'alice@example.com' for key 'users_email_unique'")
        );
    }

    // 1. Exception messages are sanitized (QueryException bindings removed)

    public function test_query_exception_bindings_are_not_sent_to_slack(): void
    {
        Http::fake();
        $this->enableSlack();
        config()->set('error-notifier.message.title', '[{environment}] {message}');

        $this->manager()->notify($this->queryException());

        $json = $this->toJson($this->sentPayload());
        $this->assertStringNotContainsString('alice@example.com', $json);
        $this->assertStringNotContainsString('secrethashvalue', $json);
        $this->assertStringContainsString('where email = ? and password = ?', $json);
    }

    public function test_query_exception_bindings_are_not_sent_to_discord(): void
    {
        Http::fake();
        $this->enableDiscord();
        config()->set('error-notifier.message.title', '[{environment}] {message}');

        $this->manager()->notify($this->queryException());

        $json = $this->toJson($this->sentPayload());
        $this->assertStringNotContainsString('alice@example.com', $json);
        $this->assertStringNotContainsString('secrethashvalue', $json);
    }

    public function test_sensitive_key_value_pairs_in_exception_message_are_masked(): void
    {
        Http::fake();
        $this->enableSlack();

        $this->manager()->notify(new RuntimeException('Login failed for password=hunter2 api_key: sk_live_abc'));

        $json = $this->toJson($this->sentPayload());
        $this->assertStringNotContainsString('hunter2', $json);
        $this->assertStringNotContainsString('sk_live_abc', $json);
        $this->assertStringContainsString('Login failed', $json);
    }

    // 2. URL query strings are masked

    public function test_sensitive_query_parameters_in_url_are_masked(): void
    {
        Http::fake();
        $this->enableSlack();
        $this->simulateHttpRequest(Request::create('https://example.com/callback?token=abc123&signature=sig456&page=2'));

        $this->manager()->notify(new RuntimeException('boom'));
        $this->app->terminate();

        $json = $this->toJson($this->sentPayload());
        $this->assertStringNotContainsString('abc123', $json);
        $this->assertStringNotContainsString('sig456', $json);
        $this->assertStringContainsString('page=2', $json);
        $this->assertStringContainsString('https://example.com/callback', $json);
    }

    // 3. File paths are made relative to base_path()

    public function test_file_path_is_relative_to_base_path(): void
    {
        Http::fake();
        $this->enableSlack();

        $exception = new class ('boom') extends RuntimeException {
            public function __construct(string $message)
            {
                parent::__construct($message);
                $this->file = base_path('app/Http/Controllers/FooController.php');
                $this->line = 42;
            }
        };

        $this->manager()->notify($exception);

        $json = $this->toJson($this->sentPayload());
        $this->assertStringContainsString('`app/Http/Controllers/FooController.php:42`', $json);
        $this->assertStringNotContainsString(base_path(), $json);
    }

    // 4. Markdown injection

    public function test_slack_markdown_injection_is_neutralized(): void
    {
        Http::fake();
        $this->enableSlack();

        $this->manager()->notify(new RuntimeException("x```\n<!channel> <https://evil.example|Click here> & more"));

        $payload = $this->sentPayload();
        $json = $this->toJson($payload);
        $this->assertStringNotContainsString('<!channel>', $json);
        $this->assertStringNotContainsString('<https://evil.example', $json);

        $messageBlock = collect($payload['blocks'])->first(
            fn (array $b) => str_starts_with($b['text']['text'] ?? '', '*Message:*')
        );
        $this->assertNotNull($messageBlock);
        $this->assertSame(2, substr_count($messageBlock['text']['text'], '```'));
    }

    public function test_slack_inline_fields_cannot_break_out_of_code_spans(): void
    {
        Http::fake();
        $this->enableSlack();
        $this->simulateHttpRequest(Request::create('https://example.com/a?q=`<!here>`'));

        $this->manager()->notify(new RuntimeException('boom'));
        $this->app->terminate();

        $json = $this->toJson($this->sentPayload());
        $this->assertStringNotContainsString('<!here>', $json);
    }

    public function test_discord_markdown_injection_is_neutralized_and_mentions_are_restricted(): void
    {
        Http::fake();
        $this->enableDiscord();

        $this->manager()->notify(new RuntimeException("x```\n@everyone [Click](https://evil.example)"));

        $payload = $this->sentPayload();
        $this->assertSame(2, substr_count($payload['embeds'][0]['description'], '```'));
        $this->assertSame(['parse' => []], $payload['allowed_mentions']);
    }

    public function test_discord_allowed_mentions_only_include_configured_mention(): void
    {
        Http::fake();
        $this->enableDiscord();
        config()->set('error-notifier.channels.discord.mention', '<@&123456> <@789>');

        $this->manager()->notify(new RuntimeException('boom @everyone'));

        $payload = $this->sentPayload();
        $this->assertSame(
            ['parse' => [], 'roles' => ['123456'], 'users' => ['789']],
            $payload['allowed_mentions']
        );
    }

    public function test_discord_everyone_mention_is_allowed_when_configured(): void
    {
        Http::fake();
        $this->enableDiscord();
        config()->set('error-notifier.channels.discord.mention', '@here');

        $this->manager()->notify(new RuntimeException('boom'));

        $this->assertSame(['parse' => ['everyone']], $this->sentPayload()['allowed_mentions']);
    }

    // 5. Throttling ignores the message; HTTP sending is deferred until after the response

    public function test_same_exception_site_with_different_messages_is_throttled(): void
    {
        Http::fake();
        $this->enableSlack();

        foreach (['user 1 not found', 'user 2 not found', 'user 3 not found'] as $message) {
            $this->manager()->notify(new RuntimeException($message));
        }

        Http::assertSentCount(1);
    }

    public function test_http_notifications_are_sent_after_the_response(): void
    {
        Http::fake();
        $this->enableSlack();
        $this->simulateHttpRequest(Request::create('https://example.com/'));

        $this->manager()->notify(new RuntimeException('boom'));
        Http::assertNothingSent();

        $this->app->terminate();
        Http::assertSentCount(1);
    }

    public function test_http_notifications_are_sent_immediately_when_deferral_is_disabled(): void
    {
        Http::fake();
        $this->enableSlack();
        config()->set('error-notifier.defer', false);
        $this->simulateHttpRequest(Request::create('https://example.com/'));

        $this->manager()->notify(new RuntimeException('boom'));

        Http::assertSentCount(1);
    }

    // 7. Webhook URLs are not written to the log

    public function test_webhook_url_is_not_logged_when_sending_fails(): void
    {
        $webhook = 'https://hooks.slack.com/services/T000/B000/SUPERSECRETTOKEN';
        Http::fake(function () use ($webhook) {
            throw new ConnectionException("cURL error 28: Operation timed out for {$webhook}");
        });
        Log::spy();
        $this->enableSlack($webhook);

        $this->manager()->notify(new RuntimeException('boom'));

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message) => str_contains($message, 'ErrorNotifier')
                && !str_contains($message, 'SUPERSECRETTOKEN')
        )->once();
    }

    // 8. A broken cache must not break exception reporting

    public function test_notify_does_not_throw_and_still_reports_when_cache_is_unavailable(): void
    {
        Http::fake();
        $this->enableSlack();

        $brokenStore = new class extends ArrayStore {
            public function get($key)
            {
                throw new RuntimeException('Cache connection refused');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('Cache connection refused');
            }
        };
        $this->app->instance(RateLimiter::class, new RateLimiter(new Repository($brokenStore), true, 600));
        $this->app->forgetInstance(ErrorNotifierManager::class);

        // Same throw site twice: reported once (per-process fallback de-duplication)
        foreach (['first', 'second'] as $message) {
            $this->manager()->notify(new RuntimeException($message));
        }

        Http::assertSentCount(1);
    }

    // 9. CLI arguments are masked

    public function test_sensitive_cli_arguments_are_masked(): void
    {
        $original = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['artisan', 'user:create', '--password=hunter2', '--token', 'abc123', '--name=bob'];

        try {
            $context = $this->manager()->collectContext();
        } finally {
            $_SERVER['argv'] = $original;
        }

        $this->assertStringNotContainsString('hunter2', $context['url']);
        $this->assertStringNotContainsString('abc123', $context['url']);
        $this->assertStringContainsString('--name=bob', $context['url']);
        $this->assertStringContainsString('user:create', $context['url']);
    }
}
