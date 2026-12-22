<?php

declare(strict_types=1);

namespace LogTide\Util;

use LogTide\Serializer\ErrorSerializer;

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

    /** The largest integer a JSON reader in another language keeps exact. */
    private const MAX_SAFE_INTEGER = 9007199254740991;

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

    /** A copy in which everything JSON has no shape for is written as a string that says what it was. */
    public static function clean(mixed $value): mixed
    {
        $budget = self::MAX_VALUES;

        return self::sanitize($value, [], $budget);
    }

    /** A string, or what it was when it is not text. */
    public static function text(string $value): string
    {
        return preg_match('//u', $value) === 1 ? $value : '[binary, ' . strlen($value) . ' bytes]';
    }

    public static function function(\Closure $closure): string
    {
        $function = new \ReflectionFunction($closure);
        if (str_contains($function->getName(), '{closure')) {
            return "[function at {$function->getFileName()}:{$function->getStartLine()}]";
        }
        $class = $function->getClosureScopeClass()?->getName();

        return '[function ' . ($class === null ? '' : "{$class}::") . $function->getName() . ']';
    }

    /**
     * Whether the array a reference points to holds that same reference: it is inside itself.
     *
     * @param array<array-key, mixed> $array
     */
    private static function holds(array $array, string $reference): bool
    {
        foreach ($array as $key => $item) {
            if (\ReflectionReference::fromArrayElement($array, $key)?->getId() === $reference) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, true> $seen the objects this value is inside of
     * @param array<string, true> $references the array references it is inside of
     */
    private static function sanitize(mixed $value, array $seen, int &$budget, int $depth = 0, array $references = []): mixed
    {
        if ($budget-- <= 0) {
            return '[truncated]';
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value > self::MAX_SAFE_INTEGER || $value < -self::MAX_SAFE_INTEGER ? (string) $value : $value;
        }
        if (is_string($value)) {
            return self::text($value);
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
                $reference = is_array($item) ? \ReflectionReference::fromArrayElement($value, $key)?->getId() : null;
                if ($reference !== null && (isset($references[$reference]) || self::holds($item, $reference))) {
                    $result[$key] = '[circular]';
                    continue;
                }
                $inside = $reference === null ? $references : $references + [$reference => true];
                $result[$key] = self::sanitize($item, $seen, $budget, $depth + 1, $inside);
            }

            return $result;
        }
        if (!is_object($value)) {
            return '[unreadable]';
        }
        if ($value instanceof \UnitEnum) {
            return $value instanceof \BackedEnum ? $value->value : $value->name;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if ($value instanceof \Closure) {
            return self::function($value);
        }
        if ($value instanceof \Throwable) {
            return self::sanitize(ErrorSerializer::serialize($value), $seen, $budget, $depth);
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
