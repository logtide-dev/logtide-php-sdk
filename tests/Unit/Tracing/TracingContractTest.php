<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Tracing;

use LogTide\Client;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\HttpResponse;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Tracing\PropagationContext;
use LogTide\Tracing\Span;
use LogTide\Transport\OtlpHttpTransport;
use LogTide\Transport\TransportInterface;
use LogTide\Version;
use PHPUnit\Framework\TestCase;

final class TracingContractTest extends TestCase
{
    private const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const PARENT = '00f067aa0ba902b7';

    private function spy(): object
    {
        return new class implements TransportInterface {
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
    }

    private function hub(object $transport, array $config = []): Hub
    {
        $client = new Client(
            Options::fromArray(array_merge(['default_integrations' => false, 'service' => 'svc'], $config)),
            $transport,
        );

        return new Hub($client);
    }

    private function payload(array $spans, array $config = []): array
    {
        $http = new class implements HttpClientInterface {
            public ?string $body = null;

            public function post(string $url, array $headers, string $body): HttpResponse
            {
                $this->body = $body;
                return new HttpResponse(200);
            }
        };
        $options = Options::fromArray(array_merge(['api_url' => 'https://x.test', 'api_key' => 'k', 'service' => 'svc'], $config));
        (new OtlpHttpTransport('https://x.test', 'k', $http, $options))->sendSpans($spans);

        return json_decode((string) $http->body, true);
    }

    public function testEventAttributesAreAListOfTypedValues(): void
    {
        $span = new Span('op');
        $span->addEvent('cache.miss', ['key' => 'user:1', 'n' => 3, 'ratio' => 0.5, 'hit' => false]);
        $span->finish();

        $event = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['events'][0];

        $this->assertSame('cache.miss', $event['name']);
        $this->assertSame([
            ['key' => 'key', 'value' => ['stringValue' => 'user:1']],
            ['key' => 'n', 'value' => ['intValue' => '3']],
            ['key' => 'ratio', 'value' => ['doubleValue' => 0.5]],
            ['key' => 'hit', 'value' => ['boolValue' => false]],
        ], $event['attributes']);
        $this->assertMatchesRegularExpression('/^\d{19}$/', $event['timeUnixNano']);
    }

    public function testEventWithoutAttributesStillSerializesAsList(): void
    {
        $span = new Span('op');
        $span->addEvent('plain');
        $span->finish();

        $event = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['events'][0];

        $this->assertSame([], $event['attributes'] ?? []);
    }

    public function testArrayAttributesBecomeArrayValue(): void
    {
        $span = new Span('op');
        $span->setAttribute('tags', ['a', 'b']);
        $span->finish();

        $attrs = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['attributes'];

        $this->assertSame(
            ['arrayValue' => ['values' => [['stringValue' => 'a'], ['stringValue' => 'b']]]],
            $attrs[0]['value'],
        );
    }

    public function testNonFiniteFloatDoesNotBreakEncoding(): void
    {
        $span = new Span('op');
        $span->setAttribute('bad', NAN);
        $span->setAttribute('inf', INF);
        $span->finish();

        $payload = $this->payload([$span]);

        $this->assertCount(2, $payload['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['attributes']);
    }

    public function testRecordExceptionAddsExceptionEvent(): void
    {
        $span = new Span('op');
        $span->recordException(new \RuntimeException('boom'));
        $span->finish();

        $event = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['events'][0];
        $attrs = array_column($event['attributes'], 'value', 'key');

        $this->assertSame('exception', $event['name']);
        $this->assertSame('RuntimeException', $attrs['exception.type']['stringValue']);
        $this->assertSame('boom', $attrs['exception.message']['stringValue']);
        $this->assertStringContainsString('RuntimeException', $attrs['exception.stacktrace']['stringValue']);
    }

    public function testLinksAreSerialized(): void
    {
        $span = new Span('op', links: [['traceId' => self::TRACE, 'spanId' => self::PARENT, 'attributes' => ['k' => 'v']]]);
        $span->finish();

        $link = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['links'][0];

        $this->assertSame(self::TRACE, $link['traceId']);
        $this->assertSame(self::PARENT, $link['spanId']);
        $this->assertSame([['key' => 'k', 'value' => ['stringValue' => 'v']]], $link['attributes']);
    }

    public function testScopeCarriesRealSdkVersion(): void
    {
        $span = new Span('op');
        $span->finish();

        $scope = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['scope'];

        $this->assertSame(Version::SDK_NAME, $scope['name']);
        $this->assertSame(Version::SDK_VERSION, $scope['version']);
        $this->assertNotSame('1.0.0', $scope['version']);
    }

    public function testResourceCarriesVersionAndEnvironment(): void
    {
        $span = new Span('op');
        $span->finish();

        $payload = $this->payload([$span], ['release' => '2.1', 'environment' => 'prod']);
        $attrs = array_column($payload['resourceSpans'][0]['resource']['attributes'], 'value', 'key');

        $this->assertSame('svc', $attrs['service.name']['stringValue']);
        $this->assertSame('2.1', $attrs['service.version']['stringValue']);
        $this->assertSame('prod', $attrs['deployment.environment']['stringValue']);
    }

    public function testTraceStateAndRootHaveNoParent(): void
    {
        $span = new Span('op', traceState: 'ot=th:8');
        $span->finish();

        $otlp = $this->payload([$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0];

        $this->assertSame('ot=th:8', $otlp['traceState']);
        $this->assertArrayNotHasKey('parentSpanId', $otlp);
    }

    public function testFinishRestoresPreviousActiveSpan(): void
    {
        $hub = $this->hub($this->spy());

        $first = $hub->startSpan('first');
        $hub->finishSpan($first);
        $this->assertNull($hub->getScope()->getSpan());

        $second = $hub->startSpan('second');
        $this->assertNull($second->getParentSpanId());

        $child = $hub->startSpan('child');
        $this->assertSame($second->getSpanId(), $child->getParentSpanId());
        $hub->finishSpan($child);
        $this->assertSame($second, $hub->getScope()->getSpan());
    }

    public function testSequentialRootSpansWithFreshContextHaveOwnTraces(): void
    {
        $transport = $this->spy();
        $hub = $this->hub($transport);

        $traces = [];
        for ($i = 0; $i < 3; $i++) {
            $hub->withScope(function () use ($hub, &$traces): void {
                $hub->getScope()->setPropagationContext(PropagationContext::create());
                $span = $hub->startSpan('job', ['kind' => SpanKind::CONSUMER]);
                $traces[] = $span->getTraceId();
                $this->assertNull($span->getParentSpanId());
                $hub->finishSpan($span);
            });
        }

        $this->assertCount(3, array_unique($traces));
    }

    public function testInboundTraceparentParentsTheServerSpan(): void
    {
        $transport = $this->spy();
        $hub = $this->hub($transport);
        $hub->getScope()->setPropagationContext(
            PropagationContext::fromTraceparent('00-' . self::TRACE . '-' . self::PARENT . '-01'),
        );

        $span = $hub->startSpan('GET /x', ['kind' => SpanKind::SERVER]);

        $this->assertSame(self::TRACE, $span->getTraceId());
        $this->assertSame(self::PARENT, $span->getParentSpanId());
        $this->assertNotSame(self::PARENT, $span->getSpanId());
    }

    public function testInboundUnsampledFlagIsHonouredAndNothingExported(): void
    {
        $transport = $this->spy();
        $hub = $this->hub($transport);
        $hub->getScope()->setPropagationContext(
            PropagationContext::fromTraceparent('00-' . self::TRACE . '-' . self::PARENT . '-00'),
        );

        $span = $hub->startSpan('GET /x', ['kind' => SpanKind::SERVER]);
        $child = $hub->startSpan('db');
        $hub->finishSpan($child);
        $hub->finishSpan($span);

        $this->assertFalse($span->isSampled());
        $this->assertFalse($child->isSampled());
        $this->assertCount(0, $transport->spans);
    }

    public function testInboundSampledFlagWinsOverLocalRate(): void
    {
        $transport = $this->spy();
        $hub = $this->hub($transport, ['traces_sample_rate' => 0.0]);
        $hub->getScope()->setPropagationContext(
            PropagationContext::fromTraceparent('00-' . self::TRACE . '-' . self::PARENT . '-01', 'vendor=x'),
        );

        $span = $hub->startSpan('GET /x', ['kind' => SpanKind::SERVER]);
        $hub->finishSpan($span);

        $this->assertCount(1, $transport->spans);
        $this->assertSame('vendor=x', $transport->spans[0]->getTraceState());
    }

    public function testRootDecisionIsOncePerTraceAndChildrenFollow(): void
    {
        $transport = $this->spy();
        $hub = $this->hub($transport, ['traces_sample_rate' => 0.5]);

        $kept = 0;
        for ($i = 0; $i < 200; $i++) {
            $hub->withScope(function () use ($hub, &$kept): void {
                $hub->getScope()->setPropagationContext(PropagationContext::create());
                $root = $hub->startSpan('root');
                $child = $hub->startSpan('child');
                $this->assertSame($root->isSampled(), $child->isSampled());
                $hub->finishSpan($child);
                $hub->finishSpan($root);
                if ($root->isSampled()) {
                    $kept++;
                    $this->assertSame('ot=th:8', $root->getTraceState());
                    $this->assertSame('ot=th:8', $child->getTraceState());
                } else {
                    $this->assertNull($root->getTraceState());
                }
            });
        }

        $this->assertSame($kept * 2, count($transport->spans));
        $this->assertGreaterThan(40, $kept);
        $this->assertLessThan(160, $kept);
    }

    public function testFullRateAddsNoTraceState(): void
    {
        $hub = $this->hub($this->spy());
        $span = $hub->startSpan('root');

        $this->assertNull($span->getTraceState());
    }

    public function testSpanCanBeRenamedAndKindIsKept(): void
    {
        $span = new Span('GET', SpanKind::SERVER);
        $span->updateName('GET /users/{id}');

        $this->assertSame('GET /users/{id}', $span->getOperation());
        $this->assertSame(SpanKind::SERVER, $span->getKind());
    }

    public function testKnownDurationSpan(): void
    {
        $start = microtime(true) - 0.5;
        $span = new Span('SELECT', SpanKind::CLIENT, startTime: $start);
        $span->finish(SpanStatus::OK, null, $start + 0.25);

        $this->assertEqualsWithDelta(250.0, $span->getDurationMs(), 0.5);
        $this->assertMatchesRegularExpression('/^\d{19}$/', $span->getStartTimeUnixNano());
        $this->assertMatchesRegularExpression('/^\d{19}$/', (string) $span->getEndTimeUnixNano());
    }

    public function testClientSpanLinksOption(): void
    {
        $hub = $this->hub($this->spy());
        $span = $hub->startSpan('job', ['links' => [['traceId' => self::TRACE, 'spanId' => self::PARENT]]]);

        $this->assertSame(self::PARENT, $span->getLinks()[0]['spanId']);
    }

    public function testSpanIsExportedOnlyOnce(): void
    {
        $transport = $this->spy();
        $hub = $this->hub($transport);
        $span = $hub->startSpan('x');
        $hub->finishSpan($span);
        $hub->finishSpan($span);

        $this->assertCount(1, $transport->spans);
    }
}
