<?php

declare(strict_types=1);

namespace LogTide\Tracing;

/**
 * Trace-id based sampling. A trace is kept when the last 56 bits of its id
 * (R) are at or above the threshold T = ceil((1 - rate) * 2^56). The same
 * decision is reached by every SDK that applies the rule, and the threshold
 * is carried in the `ot=th:` tracestate entry so the backend can scale counts.
 */
final class Sampler
{
    private const MAX = 72057594037927936; // 2^56

    private function __construct()
    {
    }

    /** T for a rate in (0, 1). Rates at or below 0 give 2^56 (nothing kept), at or above 1 give 0. */
    public static function threshold(float $rate): int
    {
        if ($rate >= 1.0) {
            return 0;
        }
        if ($rate <= 0.0) {
            return self::MAX;
        }

        $t = (int) ceil((1.0 - $rate) * (float) self::MAX);

        return min($t, self::MAX);
    }

    public static function shouldSample(string $traceId, float $rate): bool
    {
        if ($rate >= 1.0) {
            return true;
        }
        if ($rate <= 0.0) {
            return false;
        }

        $threshold = self::threshold($rate);
        if ($threshold >= self::MAX) {
            return false;
        }

        return self::randomness($traceId) >= $threshold;
    }

    /** The `ot=th:<T>` tracestate for a sampled root, null when the rate keeps everything or nothing. */
    public static function traceState(float $rate): ?string
    {
        if ($rate >= 1.0 || $rate <= 0.0) {
            return null;
        }

        $threshold = self::threshold($rate);
        if ($threshold <= 0 || $threshold >= self::MAX) {
            return null;
        }

        return 'ot=th:' . rtrim(sprintf('%014x', $threshold), '0');
    }

    private static function randomness(string $traceId): int
    {
        $tail = substr($traceId, -14);
        if (strlen($tail) === 14 && ctype_xdigit($tail)) {
            return (int) hexdec($tail);
        }

        // not a W3C trace id (only possible with hand-made ids): fall back to a random draw
        return random_int(0, self::MAX - 1);
    }
}
