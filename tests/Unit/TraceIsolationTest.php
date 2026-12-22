<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit;

use LogTide\Client;
use LogTide\Event;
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

use function LogTide\continueTrace;
use function LogTide\getTraceparent;
use function LogTide\info;
use function LogTide\startAiCall;
use function LogTide\withConversation;

/** Which trace a log and a span belong to, above all in a process that serves many requests. */
final class TraceIsolationTest extends TestCase
{
    private object $sent;

    private Hub $hub;

    protected function setUp(): void
    {
        $this->sent = new class implements TransportInterface {
            /** @var Event[] */
            public array $logs = [];

            /** @var Span[] */
            public array $spans = [];

            public function sendLogs(array $events): void
            {
                array_push($this->logs, ...$events);
            }

            public function sendSpans(array $spans): void
            {
                array_push($this->spans, ...$spans);
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };
        $this->hub = new Hub(new Client(Options::fromArray(['default_integrations' => false]), $this->sent));
        LogtideSdk::setCurrentHub($this->hub);
    }

    protected function tearDown(): void
    {
        LogtideSdk::setCurrentHub(new Hub());
    }

    /** @return array{?string, ?string} */
    private function idsOfLastLog(): array
    {
        $log = $this->sent->logs[array_key_last($this->sent->logs)];

        return [$log->getTraceId(), $log->getSpanId()];
    }

    public function testALogOutsideASpanHasNoTraceAndNoSpan(): void
    {
        info('alone');
        $this->assertSame([null, null], $this->idsOfLastLog());
        $this->assertArrayNotHasKey('trace_id', $this->sent->logs[0]->toArray());

        $span = $this->hub->startSpan('work');
        info('inside');
        $this->assertSame([$span->getTraceId(), $span->getSpanId()], $this->idsOfLastLog());
        $this->hub->finishSpan($span);

        info('after');
        $this->assertSame([null, null], $this->idsOfLastLog());
    }

    public function testAnInboundTraceIsKeptWithoutInventingASpan(): void
    {
        continueTrace('00-' . str_repeat('a', 32) . '-' . str_repeat('b', 16) . '-01');

        info('inbound');

        $this->assertSame([str_repeat('a', 32), null], $this->idsOfLastLog());
    }

    public function testEveryRootSpanStartsItsOwnTrace(): void
    {
        $traces = [];
        foreach ([1, 2, 3] as $turn) {
            $root = $this->hub->startSpan("turn-{$turn}");
            $child = $this->hub->startSpan('child');
            $this->assertSame($root->getTraceId(), $child->getTraceId());
            withConversation('conversation', static function (): void {
                startAiCall(['model' => 'm'])->end();
            });
            $this->hub->finishSpan($child);
            $this->hub->finishSpan($root);
            $traces[] = $root->getTraceId();
        }
        startAiCall(['model' => 'alone'])->end();

        $this->assertCount(3, array_unique($traces));
        $this->assertNotContains($this->sent->spans[array_key_last($this->sent->spans)]->getTraceId(), $traces);
    }

    public function testOutgoingHeadersOutsideASpanDoNotShareATrace(): void
    {
        $this->assertNotSame(explode('-', getTraceparent())[1], explode('-', getTraceparent())[1]);
    }

    public function testAServerSpanIsNeverAChildOfWhatTheWorkerHasOpen(): void
    {
        $worker = $this->hub->startSpan('worker loop');
        $request = new \Slim\Psr7\Factory\ServerRequestFactory();
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                info('in request');
                \LogTide\LogtideSdk::getCurrentHub()->getScope()->setTag('user', 'first');

                return new \Slim\Psr7\Response(200);
            }
        };
        foreach ([1, 2] as $i) {
            (new Psr15Middleware())->process($request->createServerRequest('GET', 'http://app/x'), $handler);
        }

        [$first, $second] = $this->sent->spans;
        $this->assertNull($first->getParentSpanId());
        $this->assertNotSame($first->getTraceId(), $second->getTraceId());
        $this->assertNotSame($worker->getTraceId(), $second->getTraceId());
        $this->assertSame([], $this->hub->getScope()->getTags());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSwooleCoroutinesDoNotShareAScope(): void
    {
        require __DIR__ . '/Ai/Fixtures/swoole.php';
        $this->setUp();
        $this->hub->getScope()->setTag('app', 'shop');

        \Swoole\Coroutine::$current = 1;
        $this->hub->getScope()->setTag('user', 'one');
        $first = $this->hub->startSpan('request one');
        \Swoole\Coroutine::$current = 2;
        $this->assertSame(['app' => 'shop'], $this->hub->getScope()->getTags());
        info('two, before its span');
        $this->assertSame([null, null], $this->idsOfLastLog());
        $second = $this->hub->startSpan('request two');
        $this->assertNotSame($first->getTraceId(), $second->getTraceId());

        // a child coroutine works for the request of its parent
        \Swoole\Coroutine::$current = 3;
        info('child of one');
        $this->assertSame([$first->getTraceId(), $first->getSpanId()], $this->idsOfLastLog());
        $this->assertSame('one', $this->hub->getScope()->getTags()['user']);

        \Swoole\Coroutine::$current = 1;
        info('one again');
        $this->assertSame([$first->getTraceId(), $first->getSpanId()], $this->idsOfLastLog());

        \Swoole\Coroutine::$current = -1;
        $this->assertSame(['app' => 'shop'], $this->hub->getScope()->getTags());
    }
}
