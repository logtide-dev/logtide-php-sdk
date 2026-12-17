<?php

declare(strict_types=1);

namespace LogTide\OpenTelemetry;

use LogTide\ClientInterface;
use LogTide\Enum\SpanKind;
use LogTide\State\Scope;
use LogTide\Tracing\Span;
use LogTide\Version;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface as OtelSpanInterface;
use OpenTelemetry\API\Trace\SpanKind as OtelSpanKind;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;

/**
 * Routes the SDK's spans to the OpenTelemetry SDK once the preset is on, so
 * the SDK never exports a second server span next to an OpenTelemetry one.
 *
 * Everything here that touches OpenTelemetry classes only runs when the
 * preset was enabled, which needs those packages.
 */
final class Bridge
{
    private static bool $enabled = false;

    private function __construct()
    {
    }

    public static function enable(): void
    {
        self::$enabled = true;
    }

    public static function disable(): void
    {
        self::$enabled = false;
    }

    public static function isEnabled(): bool
    {
        return self::$enabled;
    }

    /**
     * Trace and span id of the active OpenTelemetry span, when there is a valid one.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function activeContext(): ?array
    {
        if (!class_exists(\OpenTelemetry\API\Trace\Span::class)) {
            return null;
        }

        try {
            $context = \OpenTelemetry\API\Trace\Span::getCurrent()->getContext();
        } catch (\Throwable) {
            return null;
        }

        return $context->isValid() ? [$context->getTraceId(), $context->getSpanId()] : null;
    }

    /**
     * Starts the span on the OpenTelemetry SDK (or adopts the active server span) and returns the
     * LogTide span that mirrors it.
     *
     * @param array<string, mixed> $options
     */
    public static function startSpan(ClientInterface $client, string $operation, array $options, Scope $scope): ?Span
    {
        if (!interface_exists(OtelSpanInterface::class)) {
            return null;
        }

        $kind = $options['kind'] ?? SpanKind::INTERNAL;
        $current = \OpenTelemetry\API\Trace\Span::getCurrent();
        $currentContext = $current->getContext();

        // an OpenTelemetry server span (auto instrumentation, or ours from an earlier layer) is already
        // running: add to it instead of opening a second one
        if ($kind === SpanKind::SERVER && $currentContext->isValid() && !$currentContext->isRemote()) {
            return self::mirror($operation, $kind, $currentContext, null, $options, new BorrowedSpanBridge($current));
        }

        $tracer = Globals::tracerProvider()->getTracer(Version::SDK_NAME, Version::SDK_VERSION);
        $builder = $tracer->spanBuilder($operation !== '' ? $operation : 'unnamed')->setSpanKind(self::mapKind($kind));

        $parentSpanId = $currentContext->isValid() ? $currentContext->getSpanId() : null;
        if (!$currentContext->isValid()) {
            $propagation = $scope->getPropagationContext();
            if ($propagation->isRemote()) {
                $remote = SpanContext::createFromRemoteParent(
                    $propagation->getTraceId(),
                    (string) $propagation->getParentSpanId(),
                    $propagation->isSampled() ? TraceFlags::SAMPLED : TraceFlags::DEFAULT,
                    $propagation->getTraceState() !== null ? new \OpenTelemetry\API\Trace\TraceState($propagation->getTraceState()) : null,
                );
                $builder->setParent(\OpenTelemetry\API\Trace\Span::wrap($remote)->storeInContext(Context::getCurrent()));
                $parentSpanId = $propagation->getParentSpanId();
            }
        }

        if (isset($options['start_time'])) {
            $builder->setStartTimestamp((int) round((float) $options['start_time'] * 1_000_000_000));
        }
        foreach ($options['links'] ?? [] as $link) {
            try {
                $builder->addLink(
                    SpanContext::create((string) $link['traceId'], (string) $link['spanId']),
                    OtelSpanBridge::normalizeAttributes($link['attributes'] ?? []),
                );
            } catch (\Throwable) {
                // an invalid link is not worth losing the span
            }
        }
        $builder->setAttributes(OtelSpanBridge::normalizeAttributes($options['attributes'] ?? []));

        $otel = $builder->startSpan();
        $scopeHandle = $otel->activate();

        return self::mirror($operation, $kind, $otel->getContext(), $parentSpanId, $options, new OtelSpanBridge($otel, $scopeHandle));
    }

    /** @param array<string, mixed> $options */
    private static function mirror(
        string $operation,
        SpanKind $kind,
        SpanContextInterface $context,
        ?string $parentSpanId,
        array $options,
        \LogTide\Tracing\SpanBridge $bridge,
    ): Span {
        $traceState = (string) $context->getTraceState();

        $span = new Span(
            operation: $operation,
            kind: $kind,
            parentSpanId: $parentSpanId,
            traceId: $context->getTraceId(),
            links: is_array($options['links'] ?? null) ? $options['links'] : [],
            sampled: $context->isSampled(),
            traceState: $traceState === '' ? null : $traceState,
            startTime: isset($options['start_time']) ? (float) $options['start_time'] : null,
            attributes: is_array($options['attributes'] ?? null) ? $options['attributes'] : [],
            spanId: $context->getSpanId(),
        );
        $span->attachBridge($bridge);

        return $span;
    }

    /** @return 0|1|2|3|4 */
    private static function mapKind(SpanKind $kind): int
    {
        return match ($kind) {
            SpanKind::SERVER => OtelSpanKind::KIND_SERVER,
            SpanKind::CLIENT => OtelSpanKind::KIND_CLIENT,
            SpanKind::PRODUCER => OtelSpanKind::KIND_PRODUCER,
            SpanKind::CONSUMER => OtelSpanKind::KIND_CONSUMER,
            SpanKind::INTERNAL => OtelSpanKind::KIND_INTERNAL,
        };
    }
}
