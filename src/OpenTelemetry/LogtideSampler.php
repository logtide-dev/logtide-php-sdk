<?php

declare(strict_types=1);

namespace LogTide\OpenTelemetry;

use LogTide\Tracing\Sampler;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;

/**
 * Root sampler: keeps a trace when the last 14 hex digits of its id are at or above the
 * threshold of the rate, and stamps `ot=th:<threshold>` on the tracestate of kept roots so the
 * backend can scale counts. Meant to sit under ParentBased.
 */
final class LogtideSampler implements SamplerInterface
{
    public function __construct(
        private readonly float $rate,
    ) {
    }

    /**
     * @param AttributesInterface $attributes @phpstan-ignore-next-line
     */
    public function shouldSample(
        ContextInterface $parentContext,
        string $traceId,
        string $spanName,
        int $spanKind,
        AttributesInterface $attributes,
        array $links,
    ): SamplingResult {
        if (!Sampler::shouldSample($traceId, $this->rate)) {
            return new SamplingResult(SamplingResult::DROP);
        }

        $traceState = Span::fromContext($parentContext)->getContext()->getTraceState();
        $threshold = Sampler::traceState($this->rate);
        if ($threshold !== null) {
            $traceState = ($traceState ?? new TraceState())->with('ot', substr($threshold, 3));
        }

        return new SamplingResult(SamplingResult::RECORD_AND_SAMPLE, [], $traceState);
    }

    public function getDescription(): string
    {
        return sprintf('LogtideSampler{%s}', $this->rate);
    }
}
