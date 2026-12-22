<?php

declare(strict_types=1);

namespace LogTide\Serializer;

final class ErrorSerializer
{
    /** The server keeps this many frames of a trace, and this many causes of a chain. */
    private const MAX_FRAMES = 100;

    private const MAX_CAUSES = 10;

    public static function serialize(\Throwable $exception, int $depth = 0): array
    {
        $result = [
            'type' => get_class($exception),
            'message' => $exception->getMessage(),
            'language' => 'php',
            'code' => $exception->getCode(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'stacktrace' => self::parseStacktrace($exception),
        ];

        if ($depth < self::MAX_CAUSES && ($previous = $exception->getPrevious()) !== null) {
            $result['cause'] = self::serialize($previous, $depth + 1);
        }

        return $result;
    }

    public static function parseStacktrace(\Throwable $exception): array
    {
        $frames = [];

        foreach ($exception->getTrace() as $frame) {
            $entry = [];

            if (isset($frame['file'])) {
                $entry['file'] = $frame['file'];
            }
            if (isset($frame['line'])) {
                $entry['line'] = $frame['line'];
            }
            if (isset($frame['class'])) {
                $entry['class'] = $frame['class'];
            }
            if (isset($frame['function'])) {
                $entry['function'] = $frame['function'];
            }
            if (isset($frame['type'])) {
                $entry['type'] = $frame['type'];
            }

            $frames[] = $entry;
        }

        // innermost call first, as PHP lists them: the server groups errors by the first application
        // frames. PHP gives a frame the line of the call into the function; where the throw is in that
        // same file, the line of the throw says more, and changes no group (lines are not part of it).
        if (($frames[0]['file'] ?? null) === $exception->getFile()) {
            $frames[0]['line'] = $exception->getLine();
        }

        return array_slice($frames, 0, self::MAX_FRAMES);
    }

    public static function serializePhpError(int $severity, string $message, string $file, int $line): array
    {
        return [
            'type' => self::errorLevelToString($severity),
            'message' => $message,
            'language' => 'php',
            'file' => $file,
            'line' => $line,
        ];
    }

    private static function errorLevelToString(int $level): string
    {
        // E_STRICT is intentionally absent: the level was removed in PHP 8.0 and
        // the constant itself is deprecated since 8.4, so referencing it here
        // would emit a deprecation from inside the error handler.
        return match ($level) {
            E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR => 'E_ERROR',
            E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_USER_WARNING => 'E_WARNING',
            E_NOTICE, E_USER_NOTICE => 'E_NOTICE',
            E_DEPRECATED, E_USER_DEPRECATED => 'E_DEPRECATED',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            default => 'E_UNKNOWN',
        };
    }
}
