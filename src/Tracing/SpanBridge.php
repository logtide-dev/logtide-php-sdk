<?php

declare(strict_types=1);

namespace LogTide\Tracing;

use LogTide\Enum\SpanStatus;

/**
 * Mirrors a span onto another tracing implementation (the OpenTelemetry SDK
 * when the preset is on). A bridged span is never exported by the LogTide
 * transport: the other implementation owns its lifecycle.
 *
 * @internal
 */
interface SpanBridge
{
    public function setAttribute(string $key, mixed $value): void;

    /** @param array<string, mixed> $attributes */
    public function addEvent(string $name, array $attributes, int $timeUnixNano): void;

    public function updateName(string $name): void;

    public function setStatus(SpanStatus $status, ?string $message): void;

    public function end(int $endTimeUnixNano): void;
}
