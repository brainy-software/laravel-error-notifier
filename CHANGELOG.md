# Changelog

All notable changes to `brainy/laravel-error-notifier` are documented in this file.
Releases before 1.0.3 are described on the [GitHub releases page](https://github.com/brainy-software/laravel-error-notifier/releases).

## [1.0.3] - 2026-12-XX

This is a **security release**. All users are encouraged to upgrade.

### Security

- **Exception messages are now sanitized before sending.** `QueryException` messages previously embedded the SQL with its binding values (e.g. e-mail addresses, password hashes); the bindings are now stripped and the placeholder SQL is sent instead. Sensitive `key=value` pairs in any exception message are masked. The `{message}` title placeholder uses the sanitized message.
- **URL query strings are masked.** Sensitive query parameters such as `?token=` or the `signature` of signed URLs were sent in plain text.
- **Absolute server paths no longer leak.** The base path was never detected (`defined('base_path')` instead of `function_exists('base_path')`), so file paths fell back to the working directory, exposing absolute paths and including `vendor/` frames in traces.
- **Slack / Discord markdown injection is neutralized.** Text from exceptions and requests could break out of code blocks and inject `<!channel>` mentions or fake links. Slack mrkdwn control characters (`&`, `<`, `>`) are escaped, backtick fences are defused, and Discord payloads now set `allowed_mentions` so only the configured mention can ping anyone.
- **Webhook URLs are no longer written to the application log** when a notification fails to send.
- **More keys are masked by default:** `passwd`, `pwd`, `otp`, `pin`, `cookie`, `session`, `private_key`, `credential`, `signature`. CLI options such as `--password=...` / `--token ...` are masked too.

### Changed

- **Throttling ignores the exception message.** The throttle key is now class + file + line. Previously a message containing request-specific values (IDs, input) made every occurrence unique, so throttling never kicked in.
- **During HTTP requests, notifications are sent after the response** (via the application's terminating callbacks), so a slow webhook no longer delays users. Console commands and queue workers still send immediately. Disable with `ERROR_NOTIFIER_DEFER=false`.
- Webhook timeout reduced from 5 to 3 seconds (configurable with `ERROR_NOTIFIER_TIMEOUT`).
- Mask keys of 4 characters or fewer (e.g. `pin`) only match whole words of a key (`pin_code`, `userPin`), so they do not mask unrelated keys like `shipping`. Longer keys keep matching anywhere in the key name.
- Fixed company links in `generator.html`.

### Fixed

- A failing cache store (e.g. Redis down) no longer makes the notifier throw from inside Laravel's exception reporting; it falls back to per-process de-duplication and still reports.

### Upgrading

No code changes are required. **If you have published `config/error-notifier.php`**, your `mask_keys` list is not updated automatically — add the new keys:

```php
'passwd', 'pwd', 'otp', 'pin', 'cookie', 'session', 'private_key', 'credential', 'signature',
```

The new `defer` and `timeout` options fall back to their defaults when absent from a published config.
