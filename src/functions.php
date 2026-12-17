<?php

declare(strict_types=1);

namespace LogTide;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\LogLevel;
use LogTide\State\HubInterface;
use LogTide\State\Scope;
use LogTide\Tracing\PropagationContext;
use LogTide\Tracing\Span;

function init(array $config): HubInterface
{
    return LogtideSdk::init($config);
}

function captureException(\Throwable $exception): ?string
{
    return LogtideSdk::getCurrentHub()->captureException($exception);
}

function captureEvent(Event $event, ?EventHint $hint = null): ?string
{
    return LogtideSdk::getCurrentHub()->captureEvent($event, $hint);
}

function captureLog(LogLevel $level, string $message, array $metadata = [], ?string $service = null): ?string
{
    return LogtideSdk::getCurrentHub()->captureLog($level, $message, $metadata, $service);
}

function debug(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::DEBUG, $message, $metadata, $service);
}

function info(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::INFO, $message, $metadata, $service);
}

function warn(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::WARN, $message, $metadata, $service);
}

function error(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::ERROR, $message, $metadata, $service);
}

function critical(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::CRITICAL, $message, $metadata, $service);
}

function addBreadcrumb(Breadcrumb $breadcrumb): void
{
    LogtideSdk::getCurrentHub()->addBreadcrumb($breadcrumb);
}

function withScope(callable $callback): mixed
{
    return LogtideSdk::getCurrentHub()->withScope($callback);
}

function configureScope(callable $callback): void
{
    LogtideSdk::getCurrentHub()->configureScope($callback);
}

function startSpan(string $operation, array $options = []): ?Span
{
    return LogtideSdk::getCurrentHub()->startSpan($operation, $options);
}

function finishSpan(Span $span): void
{
    LogtideSdk::getCurrentHub()->finishSpan($span);
}

function flush(): void
{
    LogtideSdk::getCurrentHub()->flush();
}

function getTraceparent(): string
{
    $scope = LogtideSdk::getCurrentHub()->getScope();
    $span = $scope->getSpan();

    if ($span !== null) {
        $flags = $span->isSampled() ? '01' : '00';
        return "00-{$span->getTraceId()}-{$span->getSpanId()}-{$flags}";
    }

    return $scope->getPropagationContext()->toTraceparent();
}

/** The `tracestate` to send along with getTraceparent(), when there is one. */
function getTracestate(): ?string
{
    $scope = LogtideSdk::getCurrentHub()->getScope();
    $span = $scope->getSpan();

    return $span !== null ? $span->getTraceState() : $scope->getPropagationContext()->getTraceState();
}

/**
 * Headers to put on an outgoing request so the next service continues the trace.
 *
 * @return array<string, string>
 */
function getTraceHeaders(): array
{
    $headers = ['traceparent' => getTraceparent()];
    $traceState = getTracestate();
    if ($traceState !== null) {
        $headers['tracestate'] = $traceState;
    }

    return $headers;
}

function continueTrace(string $traceparent, ?string $tracestate = null): void
{
    $context = PropagationContext::fromTraceparent($traceparent, $tracestate);
    if ($context !== null) {
        LogtideSdk::getCurrentHub()->getScope()->setPropagationContext($context);
    }
}

/**
 * Sets up the OpenTelemetry SDK to export traces to LogTide.
 *
 * @param array{dsn?: string|null, api_url?: string|null, api_key?: string|null, service: string, environment?: string|null,
 *     release?: string|null, traces_sample_rate?: float|int, set_global?: bool, timeout?: float} $config
 * @return \OpenTelemetry\SDK\Trace\TracerProvider
 */
function configureOpenTelemetry(array $config): object
{
    return OpenTelemetry\Preset::configureTracing($config);
}
