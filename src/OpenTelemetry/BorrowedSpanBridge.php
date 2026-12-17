<?php

declare(strict_types=1);

namespace LogTide\OpenTelemetry;

use LogTide\Enum\SpanStatus;
use LogTide\Tracing\SpanBridge;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;

/**
 * Adds data to an OpenTelemetry span somebody else started and will end.
 *
 * @internal
 */
final class BorrowedSpanBridge implements SpanBridge
{
    public function __construct(
        private readonly SpanInterface $span,
    ) {
    }

    public function setAttribute(string $key, mixed $value): void
    {
        if ($key === '') {
            return;
        }
        $normalized = OtelSpanBridge::normalizeValue($value);
        if ($normalized !== null) {
            $this->span->setAttribute($key, $normalized);
        }
    }

    public function addEvent(string $name, array $attributes, int $timeUnixNano): void
    {
        $this->span->addEvent($name, OtelSpanBridge::normalizeAttributes($attributes), $timeUnixNano);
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
        // only failures are ours to report; the owner decides about the rest
        if ($status === SpanStatus::ERROR) {
            $this->span->setStatus(StatusCode::STATUS_ERROR, $message);
        }
    }

    public function end(int $endTimeUnixNano): void
    {
    }
}
