<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\OpenTelemetry;

use LogTide\Client;
use LogTide\Enum\LogLevel;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\Event;
use LogTide\LogtideSdk;
use LogTide\OpenTelemetry\Bridge;
use LogTide\OpenTelemetry\LogtideSampler;
use LogTide\OpenTelemetry\Preset;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Tracing\HttpServerSpan;
use LogTide\Transport\NullTransport;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span as OtelSpan;
use OpenTelemetry\API\Trace\SpanKind as OtelKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

final class PresetTest extends TestCase
{
    private const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const PARENT = '00f067aa0ba902b7';

    private InMemoryExporter $exporter;
    private ?ScopeInterface $globals = null;
    private Hub $hub;

    protected function setUp(): void
    {
        if (!class_exists(TracerProvider::class)) {
            $this->markTestSkipped('open-telemetry/sdk is not installed');
        }
        $this->useProvider(1.0);
        $this->hub = new Hub(new Client(Options::fromArray(['default_integrations' => false]), new NullTransport()));
        LogtideSdk::setCurrentHub($this->hub);
    }

    protected function tearDown(): void
    {
        $this->hub->finishOpenSpans();
        Bridge::disable();
        $this->globals?->detach();
        LogtideSdk::reset();
    }

    private function useProvider(float $rate): void
    {
        $this->globals?->detach();
        $this->exporter = new InMemoryExporter();
        $provider = new TracerProvider(
            [new SimpleSpanProcessor($this->exporter)],
            new ParentBased(new LogtideSampler($rate)),
        );
        $this->globals = \OpenTelemetry\SDK\Sdk::builder()->setTracerProvider($provider)->setAutoShutdown(false)->buildAndRegisterGlobal();
        Bridge::enable();
    }

    /** @return ImmutableSpan[] */
    private function exported(): array
    {
        /** @var ImmutableSpan[] $spans */
        $spans = $this->exporter->getSpans();

        return $spans;
    }

    public function testPresetIsAnOptionalDependencyWithAClearError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Preset::configureTracing(['service' => 'svc']);
    }

    public function testPresetRejectsABadRate(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Preset::configureTracing(['api_url' => 'https://x.test', 'api_key' => 'k', 'service' => 'svc', 'traces_sample_rate' => 1.5]);
    }

    public function testPresetBuildsAProviderWithoutRegisteringItWhenAsked(): void
    {
        $provider = Preset::configureTracing([
            'dsn' => 'https://lp_abc@logs.example.com',
            'service' => 'checkout',
            'environment' => 'production',
            'release' => '1.4.0',
            'traces_sample_rate' => 0.5,
            'set_global' => false,
        ]);

        $this->assertInstanceOf(TracerProvider::class, $provider);
        $this->assertTrue(Preset::isEnabled());
    }

    public function testSamplerKeepsByTraceIdAndStampsTheThreshold(): void
    {
        $this->useProvider(0.5);

        $kept = 0;
        for ($i = 0; $i < 200; $i++) {
            $span = Globals::tracerProvider()->getTracer('t')->spanBuilder('root')->startSpan();
            $span->end();
            if ($span->getContext()->isSampled()) {
                $kept++;
                $this->assertSame('th:8', $span->getContext()->getTraceState()?->get('ot'));
            }
        }

        $this->assertGreaterThan(50, $kept);
        $this->assertLessThan(150, $kept);
        $this->assertCount($kept, $this->exported());
    }

    public function testChildrenFollowTheParentDecision(): void
    {
        $this->useProvider(0.0);
        $tracer = Globals::tracerProvider()->getTracer('t');
        $root = $tracer->spanBuilder('root')->startSpan();
        $scope = $root->activate();
        $child = $tracer->spanBuilder('child')->startSpan();
        $child->end();
        $scope->detach();
        $root->end();

        $this->assertFalse($child->getContext()->isSampled());
        $this->assertCount(0, $this->exported());
    }

    public function testServerSpanAdoptsTheActiveOpenTelemetrySpan(): void
    {
        $tracer = Globals::tracerProvider()->getTracer('auto-instrumentation');
        $otelServer = $tracer->spanBuilder('GET')->setSpanKind(OtelKind::KIND_SERVER)->startSpan();
        $scope = $otelServer->activate();

        $span = HttpServerSpan::start($this->hub, 'GET', null, null, ['http.target' => '/users/7']);
        HttpServerSpan::setRoute($span, 'GET', '/users/{id}');
        HttpServerSpan::finish($this->hub, $span, 200);
        $scope->detach();
        $otelServer->end();

        $spans = $this->exported();
        $this->assertCount(1, $spans, 'no second server span');
        $this->assertSame('GET /users/{id}', $spans[0]->getName());
        $this->assertSame($otelServer->getContext()->getSpanId(), $spans[0]->getSpanId());
        $this->assertSame('/users/{id}', $spans[0]->getAttributes()->get('http.route'));
        $this->assertSame(200, $spans[0]->getAttributes()->get('http.status_code'));
    }

    public function testWithoutAnActiveSpanTheServerSpanIsStartedOnOpenTelemetryFromTheInboundParent(): void
    {
        $span = HttpServerSpan::start($this->hub, 'POST', '00-' . self::TRACE . '-' . self::PARENT . '-01', null);
        $this->assertSame(self::TRACE, $span->getTraceId());
        $this->assertSame(self::PARENT, $span->getParentSpanId());
        $this->assertSame($span->getSpanId(), OtelSpan::getCurrent()->getContext()->getSpanId());

        HttpServerSpan::finish($this->hub, $span, 503);

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame(OtelKind::KIND_SERVER, $spans[0]->getKind());
        $this->assertSame(self::PARENT, $spans[0]->getParentSpanId());
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $this->assertFalse(OtelSpan::getCurrent()->getContext()->isValid(), 'the context is restored');
    }

    public function testChildSpansAndKnownDurationQueriesGoThroughOpenTelemetry(): void
    {
        $server = HttpServerSpan::start($this->hub, 'GET', null, null);
        $end = microtime(true);
        \LogTide\Tracing\DatabaseSpan::record($this->hub, 'mysql', 'select 1', $end - 0.1, $end);
        HttpServerSpan::finish($this->hub, $server, 200);

        $spans = $this->exported();
        $this->assertCount(2, $spans);
        $this->assertSame(OtelKind::KIND_CLIENT, $spans[0]->getKind());
        $this->assertSame($server->getSpanId(), $spans[0]->getParentSpanId());
        $this->assertEqualsWithDelta(100.0, ($spans[0]->getEndEpochNanos() - $spans[0]->getStartEpochNanos()) / 1e6, 1.0);
        $this->assertSame('select 1', $spans[0]->getAttributes()->get('db.query.text'));
    }

    public function testExceptionEventsReachOpenTelemetry(): void
    {
        $span = $this->hub->startSpan('job', ['kind' => SpanKind::CONSUMER]);
        $span->recordException(new \RuntimeException('boom'));
        $span->setStatus(SpanStatus::ERROR, 'boom');
        $this->hub->finishSpan($span);

        $otel = $this->exported()[0];
        $this->assertSame(OtelKind::KIND_CONSUMER, $otel->getKind());
        $this->assertSame('exception', $otel->getEvents()[0]->getName());
        $this->assertSame('boom', $otel->getEvents()[0]->getAttributes()->get('exception.message'));
    }

    public function testLogsCarryTheActiveOpenTelemetrySpan(): void
    {
        $tracer = Globals::tracerProvider()->getTracer('t');
        $otel = $tracer->spanBuilder('GET')->startSpan();
        $scope = $otel->activate();

        $event = new Event(LogLevel::INFO, 'hello', 'svc');
        $this->hub->getScope()->applyToEvent($event);
        $scope->detach();
        $otel->end();

        $this->assertSame($otel->getContext()->getTraceId(), $event->getTraceId());
        $this->assertSame($otel->getContext()->getSpanId(), $event->getSpanId());
    }

    public function testMirroredSpanReportsOpenTelemetryIds(): void
    {
        $span = $this->hub->startSpan('x');
        $otelIds = OtelSpan::getCurrent()->getContext();

        $this->assertSame($otelIds->getTraceId(), $span->getTraceId());
        $this->assertSame($otelIds->getSpanId(), $span->getSpanId());
        $this->hub->finishSpan($span);
        $this->assertNull($this->hub->getScope()->getSpan());
    }
}
