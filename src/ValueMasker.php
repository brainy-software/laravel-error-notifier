<?php

namespace Brainy\ErrorNotifier;

use Throwable;

class ValueMasker
{
    public const MASK = '********';

    /**
     * Patterns this short (or shorter) only match a whole key segment
     * (e.g. "pin" matches "pin_code" / "userPin" but not "shipping").
     * Longer patterns match anywhere in the key.
     */
    protected const SEGMENT_MATCH_MAX_LENGTH = 4;

    /**
     * @var list<string>
     */
    protected array $maskKeys;

    /**
     * @param list<string> $maskKeys
     */
    public function __construct(array $maskKeys = [])
    {
        $this->maskKeys = array_values(array_filter(array_map(
            fn ($key) => strtolower((string) $key),
            $maskKeys
        ), fn (string $key) => $key !== ''));
    }

    /**
     * Mask sensitive values in an array or scalar recursively.
     *
     * @param mixed $data
     * @return mixed
     */
    public function mask(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->shouldMaskKey($key)) {
                $result[$key] = self::MASK;
                continue;
            }

            $result[$key] = is_array($value) ? $this->mask($value) : $value;
        }

        return $result;
    }

    /**
     * Mask the values of sensitive query parameters in a URL.
     */
    public function maskUrl(string $url): string
    {
        $queryPos = strpos($url, '?');
        if ($queryPos === false) {
            return $url;
        }

        $base = substr($url, 0, $queryPos);
        $rest = substr($url, $queryPos + 1);

        $fragment = '';
        $hashPos = strpos($rest, '#');
        if ($hashPos !== false) {
            $fragment = substr($rest, $hashPos);
            $rest = substr($rest, 0, $hashPos);
        }

        $pairs = array_map(function (string $pair): string {
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                return $pair;
            }

            $name = urldecode(substr($pair, 0, $eqPos));
            // Strip array notation such as "token[]" or "auth[token]"
            $name = (string) preg_replace('/\[[^\]]*\]/', '_', $name);

            return $this->shouldMaskKey($name)
                ? substr($pair, 0, $eqPos + 1) . self::MASK
                : $pair;
        }, explode('&', $rest));

        return $base . '?' . implode('&', $pairs) . $fragment;
    }

    /**
     * Mask "key=value", "key: value" and "\"key\":\"value\"" occurrences in free text
     * whose key looks sensitive.
     */
    public function maskText(string $text): string
    {
        $pattern = '/(["\']?)([A-Za-z0-9_\-\.]+)\1(\s*[=:]\s*)(["\']?)([^\s"\'&,;)]+)/';

        return (string) preg_replace_callback($pattern, function (array $m): string {
            // Keep SQL placeholders ("password = ?") readable.
            if ($m[5] === '?' || !$this->shouldMaskKey($m[2])) {
                return $m[0];
            }

            return $m[1] . $m[2] . $m[1] . $m[3] . $m[4] . self::MASK;
        }, $text);
    }

    /**
     * Mask sensitive options in a CLI argument list
     * ("--password=secret" and "--password secret").
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public function maskArgv(array $argv): array
    {
        $result = [];
        $maskNext = false;

        foreach ($argv as $arg) {
            $arg = (string) $arg;

            if ($maskNext && !str_starts_with($arg, '-')) {
                $result[] = self::MASK;
                $maskNext = false;
                continue;
            }
            $maskNext = false;

            if (preg_match('/^(--?)([^=]+)=(.*)$/s', $arg, $m)) {
                $result[] = $this->shouldMaskKey($m[2]) ? $m[1] . $m[2] . '=' . self::MASK : $arg;
                continue;
            }

            if (preg_match('/^--?(.+)$/', $arg, $m) && $this->shouldMaskKey($m[1])) {
                $maskNext = true;
            }

            $result[] = $arg;
        }

        return $result;
    }

    /**
     * Produce a message for the exception that is safe to send to a third party.
     *
     * Database exceptions have the interpolated SQL replaced by the placeholder SQL
     * and binding values removed; sensitive "key=value" pairs are masked.
     */
    public function maskExceptionMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        if ($exception instanceof \Illuminate\Database\QueryException) {
            $message = $this->stripQueryBindings($exception, $message);
        }

        return $this->maskText($message);
    }

    protected function stripQueryBindings(\Illuminate\Database\QueryException $exception, string $message): string
    {
        $previous = $exception->getPrevious();
        $prefix = $previous !== null ? $previous->getMessage() : '';

        // Laravel formats the message as "<previous> (Connection: <name>..., SQL: <sql with bindings>)".
        if ($prefix !== '' && str_starts_with($message, $prefix)) {
            $suffix = substr($message, strlen($prefix));
            $sqlPos = strpos($suffix, ', SQL: ');
            $suffix = $sqlPos !== false
                ? substr($suffix, 0, $sqlPos) . ', SQL: ' . $exception->getSql() . ')'
                : '';
            $message = $prefix . $suffix;
        } else {
            $message = $prefix !== '' ? $prefix . ' (SQL: ' . $exception->getSql() . ')' : 'SQL: ' . $exception->getSql();
        }

        // The driver error itself may echo bound values (e.g. "Duplicate entry 'x'").
        $values = [];
        foreach ($exception->getBindings() as $binding) {
            if (is_string($binding) && mb_strlen($binding) >= 3) {
                $values[] = $binding;
            }
        }
        usort($values, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $values === [] ? $message : str_replace($values, self::MASK, $message);
    }

    /**
     * Determine if a given key name matches any sensitive mask pattern.
     */
    public function shouldMaskKey(string $key): bool
    {
        $normalized = strtolower($key);
        $compact = $this->compact($normalized);
        $segments = null;

        foreach ($this->maskKeys as $pattern) {
            if (strlen($pattern) > self::SEGMENT_MATCH_MAX_LENGTH) {
                if (str_contains($normalized, $pattern) || str_contains($compact, $this->compact($pattern))) {
                    return true;
                }
                continue;
            }

            $segments ??= $this->segments($key);
            if (in_array($pattern, $segments, true) || $normalized === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove separators so that "x-api-key", "apiKey" and "api_key" compare equal.
     */
    protected function compact(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($key));
    }

    /**
     * Split a key into lower-cased segments on non-alphanumerics and camelCase boundaries.
     *
     * @return list<string>
     */
    protected function segments(string $key): array
    {
        $spaced = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $key);
        $parts = preg_split('/[^A-Za-z0-9]+/', strtolower($spaced)) ?: [];

        return array_values(array_filter($parts, fn (string $p) => $p !== ''));
    }
}
