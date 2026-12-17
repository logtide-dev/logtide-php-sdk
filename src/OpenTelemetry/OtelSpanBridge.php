<?php

declare(strict_types=1);

namespace LogTide\OpenTelemetry;

use LogTide\Enum\SpanStatus;
use LogTide\Tracing\SpanBridge;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;

/**
 * A span the SDK started on the OpenTelemetry SDK. Ending it ends the OpenTelemetry span.
 *
 * @internal
 */
final class OtelSpanBridge implements SpanBridge
{
    public function __construct(
        private readonly SpanInterface $span,
        private readonly ?ScopeInterface $scope = null,
    ) {
    }

    public function setAttribute(string $key, mixed $value): void
    {
        if ($key === '') {
            return;
        }
        $normalized = self::normalizeValue($value);
        if ($normalized !== null) {
            $this->span->setAttribute($key, $normalized);
        }
    }

    public function addEvent(string $name, array $attributes, int $timeUnixNano): void
    {
        $this->span->addEvent($name, self::normalizeAttributes($attributes), $timeUnixNano);
    }

    public function updateName(string $name): void
    {
        if ($name === '') {
            return;
        }
        $this->span->updateName($name);
    }

    public function setStatus(SpanStatus $status, ?string $message): void
    {
        match ($status) {
            SpanStatus::ERROR => $this->span->setStatus(StatusCode::STATUS_ERROR, $message),
            SpanStatus::OK => $this->span->setStatus(StatusCode::STATUS_OK),
            SpanStatus::UNSET => null,
        };
    }

    public function end(int $endTimeUnixNano): void
    {
        try {
            $this->scope?->detach();
        } catch (\Throwable) {
            // an out of order detach only produces an OpenTelemetry warning
        }
        $this->span->end($endTimeUnixNano);
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @return array<string, bool|int|float|string|list<bool|int|float|string>>
     */
    public static function normalizeAttributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $value) {
            $normalized = self::normalizeValue($value);
            if ($normalized !== null) {
                $result[(string) $key] = $normalized;
            }
        }

        return $result;
    }

    /** @return bool|int|float|string|list<bool|int|float|string>|null */
    public static function normalizeValue(mixed $value): bool|int|float|string|array|null
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : (is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity'));
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_array($value) && array_is_list($value)) {
            $items = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $items[] = $item;
                }
            }

            return $items;
        }

        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? null : $json;
    }
}
