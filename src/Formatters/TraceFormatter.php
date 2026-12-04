<?php

namespace Brainy\ErrorNotifier\Formatters;

use Throwable;

/**
 * Shared helpers for rendering file paths and application stack traces.
 */
class TraceFormatter
{
    protected ?string $basePath;

    /**
     * @param string|null $basePath Application root; defaults to Laravel's base_path().
     */
    public function __construct(?string $basePath = null)
    {
        $this->basePath = $basePath;
    }

    public function basePath(): ?string
    {
        if ($this->basePath !== null) {
            return $this->basePath;
        }

        if (function_exists('base_path')) {
            return base_path();
        }

        return null;
    }

    /**
     * Convert an absolute path inside the application root to a relative one.
     */
    public function relativePath(string $path): string
    {
        $basePath = $this->basePath();
        if ($basePath === null || $basePath === '') {
            return $path;
        }

        $basePath = rtrim($basePath, '/\\');
        if ($path === $basePath) {
            return '';
        }

        foreach (['/', '\\'] as $separator) {
            if (str_starts_with($path, $basePath . $separator)) {
                return substr($path, strlen($basePath) + 1);
            }
        }

        return $path;
    }

    /**
     * Render "file:line" for the exception's origin.
     */
    public function location(Throwable $exception): string
    {
        return $this->relativePath($exception->getFile()) . ':' . $exception->getLine();
    }

    /**
     * Extract stack trace focusing on application code (excluding vendor frames).
     * Falls back to the top raw frames if no application frame is found.
     */
    public function appTrace(Throwable $exception, int $limit): string
    {
        $trace = $exception->getTrace();
        $lines = [];

        foreach ($trace as $index => $frame) {
            $file = $this->relativePath($frame['file'] ?? '[internal]');

            if (str_starts_with($file, 'vendor/') || str_starts_with($file, 'vendor\\')) {
                continue;
            }

            $lines[] = $this->formatFrame($index, $file, $frame);

            if (count($lines) >= $limit) {
                break;
            }
        }

        if ($lines === []) {
            foreach (array_slice($trace, 0, $limit) as $index => $frame) {
                $lines[] = $this->formatFrame($index, $this->relativePath($frame['file'] ?? '[internal]'), $frame);
            }
        }

        return implode("\n", $lines);
    }

    public static function truncate(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, $limit - 3) . '...';
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function formatFrame(int $index, string $file, array $frame): string
    {
        $line = $frame['line'] ?? 0;
        $func = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');

        return "#{$index} {$file}:{$line} {$func}()";
    }
}
