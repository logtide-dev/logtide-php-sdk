<?php

declare(strict_types=1);

namespace LogTide\Util;

/**
 * JSON for data the application handed over, which may hold what JSON cannot.
 *
 * @internal
 */
final class Json
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private const MAX_DEPTH = 32;

    private const MAX_VALUES = 100_000;

    private function __construct()
    {
    }

    /** Null when the value cannot be written at all. Never throws. */
    public static function encode(mixed $value): ?string
    {
        try {
            return json_encode($value, self::FLAGS | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            try {
                $budget = self::MAX_VALUES;

                return json_encode(self::sanitize($value, [], $budget), self::FLAGS | JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return null;
            }
        }
    }

    /** A copy with cycles and unreadable values replaced by a note. */
    public static function clean(mixed $value): mixed
    {
        $budget = self::MAX_VALUES;

        return self::sanitize($value, [], $budget);
    }

    /** @param array<int, true> $seen the objects this value is inside of */
    private static function sanitize(mixed $value, array $seen, int &$budget, int $depth = 0): mixed
    {
        if ($budget-- <= 0) {
            return '[truncated]';
        }
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : (is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity'));
        }
        if ($depth >= self::MAX_DEPTH) {
            return '[circular]';
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::sanitize($item, $seen, $budget, $depth + 1);
            }

            return $result;
        }
        if (!is_object($value)) {
            return '[unreadable]';
        }
        if ($value instanceof \UnitEnum) {
            return $value instanceof \BackedEnum ? $value->value : $value->name;
        }
        $id = spl_object_id($value);
        if (isset($seen[$id])) {
            return '[circular]';
        }
        $seen[$id] = true;
        try {
            if ($value instanceof \JsonSerializable) {
                return self::sanitize($value->jsonSerialize(), $seen, $budget, $depth + 1);
            }
            $properties = get_object_vars($value);

            // an object stays an object, also when it has nothing to show
            return (object) self::sanitize($properties, $seen, $budget, $depth + 1);
        } catch (\Throwable) {
            return '[unreadable]';
        }
    }
}
