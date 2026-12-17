<?php

declare(strict_types=1);

namespace LogTide\Middleware;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\LogtideSdk;
use LogTide\Tracing\HttpServerSpan;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class Psr15Middleware implements MiddlewareInterface
{
    /** @var string[] */
    private readonly array $skipPaths;

    /** @var (callable(ServerRequestInterface): ?string)|null */
    private $routeResolver;

    /**
     * @param string[] $skipPaths
     * @param (callable(ServerRequestInterface): ?string)|null $routeResolver Returns the route template of the request
     *     (for example `/users/{id}`) from whatever router the application uses, or null when unknown. It is
     *     asked again when the request ends, so a router that runs inside the handler can answer. Without it the
     *     span is named after the method only.
     */
    public function __construct(
        array $skipPaths = ['/health', '/healthz'],
        ?callable $routeResolver = null,
    ) {
        $this->skipPaths = $skipPaths;
        $this->routeResolver = $routeResolver;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        foreach ($this->skipPaths as $skip) {
            if (str_starts_with($path, $skip)) {
                return $handler->handle($request);
            }
        }

        $hub = LogtideSdk::getCurrentHub();

        return $hub->withScope(function () use ($request, $handler, $hub, $path) {
            $method = $request->getMethod();
            $startTime = microtime(true);

            $span = HttpServerSpan::start(
                $hub,
                $method,
                $request->getHeaderLine('traceparent'),
                $request->getHeaderLine('tracestate'),
                [
                    'http.url' => (string) $request->getUri(),
                    'http.target' => $path,
                ],
                $this->resolveRoute($request),
            );

            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::HTTP,
                "{$method} {$path}",
                category: 'http.request',
            ));

            try {
                $response = $handler->handle($request);
            } catch (\Throwable $e) {
                // captured while the span is still active, so the log carries its ids
                $hub->captureException($e);
                HttpServerSpan::fail($hub, $span, $e);
                throw $e;
            }

            $statusCode = $response->getStatusCode();
            HttpServerSpan::setRoute($span, $method, $this->resolveRoute($request));

            if ($statusCode >= 500) {
                $hub->captureLog(LogLevel::ERROR, "HTTP {$statusCode} {$method} {$path}", [
                    'http.status_code' => $statusCode,
                    'http.duration_ms' => round((microtime(true) - $startTime) * 1000, 2),
                ]);
            }

            HttpServerSpan::finish($hub, $span, $statusCode);

            return $response->withHeader('traceparent', HttpServerSpan::responseTraceparent($hub, $span));
        });
    }

    protected function resolveRoute(ServerRequestInterface $request): ?string
    {
        if ($this->routeResolver === null) {
            return null;
        }

        try {
            $route = ($this->routeResolver)($request);
        } catch (\Throwable) {
            return null;
        }

        return is_string($route) && $route !== '' ? $route : null;
    }
}
