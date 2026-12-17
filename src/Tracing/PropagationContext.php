<?php

declare(strict_types=1);

namespace LogTide\Tracing;

final class PropagationContext
{
    public function __construct(
        private readonly string $traceId,
        private readonly string $spanId,
        private readonly ?string $parentSpanId = null,
        private readonly bool $sampled = true,
        private readonly ?string $traceState = null,
    ) {
    }

    public static function create(): self
    {
        return new self(
            (string) TraceId::generate(),
            (string) SpanId::generate(),
        );
    }

    public static function fromTraceparent(string $traceparent, ?string $traceState = null): ?self
    {
        $parts = explode('-', trim($traceparent));
        if (count($parts) !== 4) {
            return null;
        }

        [$version, $traceId, $parentSpanId, $flags] = $parts;

        if ($version !== '00' || !preg_match('/^[0-9a-f]{2}$/', $flags)) {
            return null;
        }

        if (!preg_match('/^[0-9a-f]{32}$/', $traceId) || preg_match('/^0+$/', $traceId)) {
            return null;
        }

        if (!preg_match('/^[0-9a-f]{16}$/', $parentSpanId) || preg_match('/^0+$/', $parentSpanId)) {
            return null;
        }

        $traceState = $traceState !== null && trim($traceState) !== '' ? trim($traceState) : null;

        return new self(
            $traceId,
            (string) SpanId::generate(),
            $parentSpanId,
            (hexdec($flags) & 1) === 1,
            $traceState,
        );
    }

    public function toTraceparent(): string
    {
        $flags = $this->sampled ? '01' : '00';
        return "00-{$this->traceId}-{$this->spanId}-{$flags}";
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

    public function isSampled(): bool
    {
        return $this->sampled;
    }

    public function getTraceState(): ?string
    {
        return $this->traceState;
    }

    /** True when the context came from an inbound traceparent (a span id someone else owns is its parent). */
    public function isRemote(): bool
    {
        return $this->parentSpanId !== null;
    }
}
