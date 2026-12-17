<?php

declare(strict_types=1);

namespace LogTide\Tracing;

use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;

final class Span
{
    private const MAX_STACKTRACE = 16384;

    private readonly string $traceId;
    private readonly string $spanId;
    private readonly int $startNs;
    private readonly int $startTick;
    private ?int $endNs = null;
    private SpanStatus $status = SpanStatus::UNSET;
    private ?string $statusMessage = null;
    private array $attributes = [];
    private array $events = [];
    private bool $finished = false;
    private bool $exported = false;
    private ?SpanBridge $bridge = null;

    /**
     * @param array<int, array{traceId: string, spanId: string, attributes?: array<string, mixed>}> $links
     * @param array<string, mixed> $attributes
     * @param float|null $startTime Unix time in seconds, for spans whose start already happened
     */
    public function __construct(
        private string $operation,
        private readonly SpanKind $kind = SpanKind::INTERNAL,
        private readonly ?string $parentSpanId = null,
        ?string $traceId = null,
        private readonly ?string $serviceName = null,
        private array $links = [],
        private readonly bool $sampled = true,
        private readonly ?string $traceState = null,
        ?float $startTime = null,
        array $attributes = [],
        ?string $spanId = null,
    ) {
        $this->traceId = $traceId ?? (string) TraceId::generate();
        $this->spanId = $spanId ?? (string) SpanId::generate();
        $this->attributes = $attributes;

        $nowNs = self::nowNs();
        $tick = hrtime(true);
        if ($startTime !== null) {
            $this->startNs = (int) round($startTime * 1_000_000_000);
            // keep event timestamps consistent with a start that lies in the past
            $tick -= max(0, $nowNs - $this->startNs);
        } else {
            $this->startNs = $nowNs;
        }
        $this->startTick = $tick;
    }

    public function finish(?SpanStatus $status = null, ?string $statusMessage = null, ?float $endTime = null): void
    {
        if ($this->finished) {
            return;
        }

        $this->endNs = $endTime !== null
            ? max($this->startNs, (int) round($endTime * 1_000_000_000))
            : $this->elapsedNs();
        $this->finished = true;

        if ($status !== null) {
            $this->status = $status;
        }
        if ($statusMessage !== null) {
            $this->statusMessage = $statusMessage;
        }

        if ($this->bridge !== null) {
            $this->bridge->setStatus($this->status, $this->statusMessage);
            $this->bridge->end($this->endNs);
        }
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
        $this->bridge?->setAttribute($key, $value);
    }

    public function setAttributes(array $attributes): void
    {
        $this->attributes = array_merge($this->attributes, $attributes);
        if ($this->bridge !== null) {
            foreach ($attributes as $key => $value) {
                $this->bridge->setAttribute((string) $key, $value);
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    public function addEvent(string $name, array $attributes = []): void
    {
        $time = $this->elapsedNs();
        $this->events[] = [
            'name' => $name,
            // OTLP requires a digit-only stringified uint64. A naive
            // `(string) ($float * 1e9)` would emit scientific notation.
            'timeUnixNano' => (string) $time,
            'attributes' => $attributes,
        ];
        $this->bridge?->addEvent($name, $attributes, $time);
    }

    /**
     * Adds an `exception` event. It does not change the status: call
     * setStatus(SpanStatus::ERROR, $message) as well when the unit failed.
     *
     * @param array<string, mixed> $attributes extra attributes for the event
     */
    public function recordException(\Throwable $exception, array $attributes = []): void
    {
        $stacktrace = (string) $exception;
        if (strlen($stacktrace) > self::MAX_STACKTRACE) {
            $stacktrace = substr($stacktrace, 0, self::MAX_STACKTRACE);
        }

        $this->addEvent('exception', array_merge([
            'exception.type' => get_class($exception),
            'exception.message' => $exception->getMessage(),
            'exception.stacktrace' => $stacktrace,
        ], $attributes));
    }

    /** @param array<string, mixed> $attributes */
    public function addLink(string $traceId, string $spanId, array $attributes = []): void
    {
        $this->links[] = ['traceId' => $traceId, 'spanId' => $spanId, 'attributes' => $attributes];
    }

    public function updateName(string $name): void
    {
        $this->operation = $name;
        $this->bridge?->updateName($name);
    }

    public function setStatus(SpanStatus $status, ?string $message = null): void
    {
        $this->status = $status;
        $this->statusMessage = $message;
        $this->bridge?->setStatus($status, $message);
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Mirrors this span onto another tracing implementation.
     *
     * @internal
     */
    public function attachBridge(SpanBridge $bridge): void
    {
        $this->bridge = $bridge;
    }

    public function isBridged(): bool
    {
        return $this->bridge !== null;
    }

    public function isSampled(): bool
    {
        return $this->sampled;
    }

    /**
     * Returns true the first time it is called, so a span that is finished
     * twice (or by two layers) is exported once.
     *
     * @internal
     */
    public function claimExport(): bool
    {
        if ($this->exported) {
            return false;
        }
        $this->exported = true;

        return true;
    }

    public function getTraceId(): string
    {
        return $this->traceId;
    }

    public function getSpanId(): string
    {
        return $this->spanId;
    }

    public function getParentSpanId(): ?string
    {
        return $this->parentSpanId;
    }

    public function getTraceState(): ?string
    {
        return $this->traceState;
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getKind(): SpanKind
    {
        return $this->kind;
    }

    public function getStartTime(): float
    {
        return $this->startNs / 1_000_000_000;
    }

    public function getEndTime(): ?float
    {
        return $this->endNs === null ? null : $this->endNs / 1_000_000_000;
    }

    /** Nanoseconds since the epoch, as a digit-only string. */
    public function getStartTimeUnixNano(): string
    {
        return (string) $this->startNs;
    }

    public function getEndTimeUnixNano(): ?string
    {
        return $this->endNs === null ? null : (string) $this->endNs;
    }

    public function getDurationMs(): ?float
    {
        if ($this->endNs === null) {
            return null;
        }
        return ($this->endNs - $this->startNs) / 1_000_000;
    }

    public function getStatus(): SpanStatus
    {
        return $this->status;
    }

    public function getStatusMessage(): ?string
    {
        return $this->statusMessage;
    }

    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getEvents(): array
    {
        return $this->events;
    }

    /** @return array<int, array{traceId: string, spanId: string, attributes?: array<string, mixed>}> */
    public function getLinks(): array
    {
        return $this->links;
    }

    public function getServiceName(): ?string
    {
        return $this->serviceName;
    }

    /** Wall clock with microsecond resolution, exact integer arithmetic. */
    private static function nowNs(): int
    {
        [$micro, $sec] = explode(' ', microtime());

        return (int) $sec * 1_000_000_000 + (int) round((float) $micro * 1_000_000) * 1_000;
    }

    /** Start time plus the monotonic time elapsed since, with nanosecond resolution. */
    private function elapsedNs(): int
    {
        return $this->startNs + (hrtime(true) - $this->startTick);
    }
}
