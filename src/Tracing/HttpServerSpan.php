<?php

declare(strict_types=1);

namespace LogTide\Tracing;

use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\State\HubInterface;

/**
 * The server span of one HTTP request, shared by the framework integrations.
 *
 * Call start() inside a pushed scope, then finish() or fail() when the request ends. The span is
 * named `{METHOD} {route template}`; until the route is known (often only at the end of the
 * request) it is just `{METHOD}`, never the raw path, which stays in `http.target`.
 */
final class HttpServerSpan
{
    private function __construct()
    {
    }

    public static function name(string $method, ?string $route): string
    {
        $method = strtoupper($method);

        return $route !== null && $route !== '' ? "{$method} {$route}" : $method;
    }

    /**
     * Applies the inbound trace context (or a fresh one, so requests handled by a long running worker
     * never share a trace) to the current scope and starts the server span.
     *
     * @param array<string, mixed> $attributes
     */
    public static function start(
        HubInterface $hub,
        string $method,
        ?string $traceparent,
        ?string $tracestate,
        array $attributes = [],
        ?string $route = null,
    ): ?Span {
        $scope = $hub->getScope();
        $context = $traceparent !== null && $traceparent !== ''
            ? PropagationContext::fromTraceparent($traceparent, $tracestate)
            : null;
        $scope->setPropagationContext($context ?? PropagationContext::create());
        // a server span is a root, or a child of the caller: never of what a worker has open around it
        $scope->setSpan(null);

        $attributes['http.method'] = strtoupper($method);
        if ($route !== null && $route !== '') {
            $attributes['http.route'] = $route;
        }

        $span = $hub->startSpan(self::name($method, $route), [
            'kind' => SpanKind::SERVER,
            'attributes' => $attributes,
        ]);

        return $span;
    }

    /** Sets name and `http.route` once the route template is known. */
    public static function setRoute(?Span $span, string $method, ?string $route): void
    {
        if ($span === null || $route === null || $route === '') {
            return;
        }

        $span->setAttribute('http.route', $route);
        $span->updateName(self::name($method, $route));
    }

    public static function finish(HubInterface $hub, ?Span $span, int $statusCode, ?\Throwable $exception = null): void
    {
        if ($span === null) {
            return;
        }

        $span->setAttribute('http.status_code', $statusCode);

        if ($statusCode >= 500) {
            if ($exception !== null) {
                $span->recordException($exception);
            }
            $span->setStatus(SpanStatus::ERROR, $exception?->getMessage());
        } else {
            $span->setStatus(SpanStatus::OK);
        }

        $hub->finishSpan($span);
    }

    /** The request ended with an error nobody turned into a response. */
    public static function fail(HubInterface $hub, ?Span $span, \Throwable $exception): void
    {
        if ($span === null) {
            return;
        }

        $span->recordException($exception);
        $clientError = self::clientErrorStatus($exception);
        if ($clientError !== null) {
            // a 404 or 403 thrown on purpose is an answer to the client, not a server error
            $span->setAttribute('http.status_code', $clientError);
            $span->setStatus(SpanStatus::OK);
        } else {
            $span->setStatus(SpanStatus::ERROR, $exception->getMessage());
        }
        $hub->finishSpan($span);
    }

    /** The 4xx status of an HTTP exception of Slim or Symfony (also used by Laravel), else null. */
    private static function clientErrorStatus(\Throwable $exception): ?int
    {
        $status = match (true) {
            $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface => $exception->getStatusCode(),
            $exception instanceof \Slim\Exception\HttpException => $exception->getCode(),
            default => null,
        };

        return is_int($status) && $status >= 400 && $status < 500 ? $status : null;
    }

    /** `traceparent` for the response: the server span's own id and its real sampled flag. */
    public static function responseTraceparent(HubInterface $hub, ?Span $span): string
    {
        if ($span !== null) {
            $flags = $span->isSampled() ? '01' : '00';

            return "00-{$span->getTraceId()}-{$span->getSpanId()}-{$flags}";
        }

        return $hub->getScope()->getPropagationContext()->toTraceparent();
    }
}
