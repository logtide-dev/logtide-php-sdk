<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Middleware;

use LogTide\Client;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\LogtideSdk;
use LogTide\Middleware\Psr15Middleware;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class Psr15MiddlewareTest extends TestCase
{
    private const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const PARENT = '00f067aa0ba902b7';

    private object $transport;

    protected function setUp(): void
    {
        $this->transport = new class implements TransportInterface {
            /** @var Span[] */
            public array $spans = [];

            public function sendLogs(array $events): void
            {
            }

            public function sendSpans(array $spans): void
            {
                $this->spans = array_merge($this->spans, $spans);
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };
        LogtideSdk::setCurrentHub(new Hub(new Client(
            Options::fromArray(['default_integrations' => false, 'service' => 'svc']),
            $this->transport,
        )));
    }

    protected function tearDown(): void
    {
        LogtideSdk::reset();
    }

    private function request(string $path, array $headers = []): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', "http://localhost{$path}");
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    private function handler(int $status = 200, ?\Throwable $throw = null): RequestHandlerInterface
    {
        return new class ($status, $throw) implements RequestHandlerInterface {
            public function __construct(private readonly int $status, private readonly ?\Throwable $throw)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if ($this->throw !== null) {
                    throw $this->throw;
                }

                return (new ResponseFactory())->createResponse($this->status);
            }
        };
    }

    public function testNameIsMethodOnlyWithoutRoute(): void
    {
        (new Psr15Middleware())->process($this->request('/users/42'), $this->handler());

        $span = $this->transport->spans[0];
        $this->assertSame('GET', $span->getOperation());
        $this->assertSame(SpanKind::SERVER, $span->getKind());
        $this->assertSame('/users/42', $span->getAttributes()['http.target']);
        $this->assertArrayNotHasKey('http.route', $span->getAttributes());
        $this->assertNull($span->getParentSpanId());
    }

    public function testNameUsesResolvedRouteTemplate(): void
    {
        $middleware = new Psr15Middleware(['/health'], fn () => '/users/{id}');
        $middleware->process($this->request('/users/42'), $this->handler());

        $span = $this->transport->spans[0];
        $this->assertSame('GET /users/{id}', $span->getOperation());
        $this->assertSame('/users/{id}', $span->getAttributes()['http.route']);
    }

    public function testInboundTraceparentIsTheParentAndResponseUsesSpanId(): void
    {
        $response = (new Psr15Middleware())->process(
            $this->request('/x', ['traceparent' => '00-' . self::TRACE . '-' . self::PARENT . '-01']),
            $this->handler(),
        );

        $span = $this->transport->spans[0];
        $this->assertSame(self::TRACE, $span->getTraceId());
        $this->assertSame(self::PARENT, $span->getParentSpanId());
        $this->assertSame("00-" . self::TRACE . "-{$span->getSpanId()}-01", $response->getHeaderLine('traceparent'));
    }

    public function testInboundUnsampledRequestIsNotExportedAndResponseSaysSo(): void
    {
        $response = (new Psr15Middleware())->process(
            $this->request('/x', ['traceparent' => '00-' . self::TRACE . '-' . self::PARENT . '-00']),
            $this->handler(),
        );

        $this->assertCount(0, $this->transport->spans);
        $this->assertStringEndsWith('-00', $response->getHeaderLine('traceparent'));
    }

    public function testAllZeroInboundIdsStartARootTrace(): void
    {
        (new Psr15Middleware())->process(
            $this->request('/x', ['traceparent' => '00-' . str_repeat('0', 32) . '-' . self::PARENT . '-01']),
            $this->handler(),
        );

        $span = $this->transport->spans[0];
        $this->assertNull($span->getParentSpanId());
        $this->assertNotSame(str_repeat('0', 32), $span->getTraceId());
    }

    public function testRequestsInOneWorkerHaveTheirOwnTraces(): void
    {
        $middleware = new Psr15Middleware();
        $middleware->process($this->request('/a'), $this->handler());
        $middleware->process($this->request('/b'), $this->handler());

        $this->assertNotSame($this->transport->spans[0]->getTraceId(), $this->transport->spans[1]->getTraceId());
        $this->assertNull($this->transport->spans[1]->getParentSpanId());
    }

    public function testServerErrorIsAnErrorSpan(): void
    {
        (new Psr15Middleware())->process($this->request('/x'), $this->handler(503));

        $span = $this->transport->spans[0];
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertSame(503, $span->getAttributes()['http.status_code']);
    }

    public function testClientErrorIsNotAnErrorSpan(): void
    {
        (new Psr15Middleware())->process($this->request('/x'), $this->handler(404));

        $this->assertSame(SpanStatus::OK, $this->transport->spans[0]->getStatus());
    }

    public function testEscapingExceptionIsRecordedOnTheSpan(): void
    {
        try {
            (new Psr15Middleware())->process($this->request('/x'), $this->handler(200, new \RuntimeException('boom')));
            $this->fail('expected exception');
        } catch (\RuntimeException) {
        }

        $span = $this->transport->spans[0];
        $this->assertSame(SpanStatus::ERROR, $span->getStatus());
        $this->assertSame('boom', $span->getStatusMessage());
        $this->assertSame('exception', $span->getEvents()[0]['name']);
        $this->assertSame('RuntimeException', $span->getEvents()[0]['attributes']['exception.type']);
    }

    public function testCapturedExceptionLogCarriesTheRequestSpan(): void
    {
        $logs = new class implements TransportInterface {
            /** @var \LogTide\Event[] */
            public array $events = [];
            /** @var Span[] */
            public array $spans = [];

            public function sendLogs(array $events): void
            {
                $this->events = array_merge($this->events, $events);
            }

            public function sendSpans(array $spans): void
            {
                $this->spans = array_merge($this->spans, $spans);
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };
        LogtideSdk::setCurrentHub(new Hub(new Client(Options::fromArray(['default_integrations' => false]), $logs)));

        try {
            (new Psr15Middleware())->process($this->request('/x'), $this->handler(200, new \RuntimeException('boom')));
        } catch (\RuntimeException) {
        }

        $this->assertSame($logs->spans[0]->getTraceId(), $logs->events[0]->getTraceId());
        $this->assertSame($logs->spans[0]->getSpanId(), $logs->events[0]->getSpanId());
    }

    public function testScopeIsRestoredAfterTheRequest(): void
    {
        (new Psr15Middleware())->process($this->request('/x'), $this->handler());

        $this->assertNull(LogtideSdk::getCurrentHub()->getScope()->getSpan());
    }

    public function testExceptionThatMeansAClientErrorIsNotASpanError(): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \Slim\Exception\HttpNotFoundException($request);
            }
        };

        try {
            (new Psr15Middleware())->process($this->request('/nope'), $handler);
            self::fail('the exception must reach the application');
        } catch (\Slim\Exception\HttpNotFoundException) {
        }

        $span = $this->transport->spans[0];
        self::assertSame(SpanStatus::OK, $span->getStatus());
        self::assertSame(404, $span->getAttributes()['http.status_code']);
        self::assertSame('exception', $span->getEvents()[0]['name']);
    }
}
